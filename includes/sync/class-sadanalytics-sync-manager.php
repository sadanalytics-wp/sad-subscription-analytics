<?php
/**
 * Sync engine orchestrator.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Sync_Manager
 *
 * Orchestrates all sync operations across every active provider.
 *
 * Provider-agnostic: start_full_sync() loops every active provider via
 * SadAnalytics_Provider_Manager::get_active_providers(). Adding a new provider
 * requires zero changes here.
 *
 * Sync chain per provider (Phase 7):
 *   customers → subscriptions → payments → invoices → complete
 *
 * @since 1.0.0
 */
class SadAnalytics_Sync_Manager {

	/**
	 * Total batch steps in the sync chain.
	 */
	const TOTAL_STEPS = 4;

	/**
	 * Incremental re-fetch window (days) for charges + invoices, so late refunds/recoveries reconcile.
	 * This intentionally widens the incremental charge/invoice fetch window (a volume cost on
	 * high-traffic sites) to ensure late refunds and dunning recoveries are captured on re-sync.
	 */
	const LOOKBACK_DAYS = 90;

	/**
	 * Default retention window (days) for terminal sync_jobs rows. See sweep_old_jobs().
	 *
	 * @since 1.2.7
	 */
	const JOBS_RETENTION_DAYS = 90;

	/**
	 * Minimum number of newest sync_jobs rows kept per provider regardless of age.
	 * See sweep_old_jobs().
	 *
	 * @since 1.2.7
	 */
	const JOBS_KEEP_PER_PROVIDER = 50;

	/**
	 * Maximum attempts for acquire_reconciler_lock_briefly()'s bounded retry.
	 *
	 * @since 1.2.33
	 */
	const RECONCILER_LOCK_RETRY_ATTEMPTS = 3;

	/**
	 * Delay (microseconds) between acquire_reconciler_lock_briefly() retry
	 * attempts. 3 attempts x 20ms = 60ms worst case -- far below the
	 * reconciler's own 60s LOCK_TTL, since the lock is only ever held for a
	 * handful of DB round trips during a heal.
	 *
	 * @since 1.2.33
	 */
	const RECONCILER_LOCK_RETRY_DELAY_US = 20000;

	/**
	 * Transient holding a hash of the exchange-rate API key whose last fetch
	 * failed. While it matches the saved key, the sync does not try again; it
	 * expires after a day when the service rejected the key, and after an hour
	 * for anything else (unreachable, an HTTP error, a bad reply), which is
	 * usually brief. Saving a key fetches at once, whatever it holds.
	 *
	 * @since 1.3.0
	 */
	const RATES_RETRY_TRANSIENT = 'sadanalytics_exchange_rates_retry';

	/**
	 * WP_Error code for an exchange-rate fetch the service refused because of
	 * the API key. note_rates_result() waits a day after it, not an hour.
	 *
	 * @since 1.3.0
	 */
	const RATES_ERROR_KEY_REJECTED = 'sadanalytics_rates_key_rejected';

	/**
	 * @var SadAnalytics_Sync_Customers
	 */
	private $sync_customers;

	/**
	 * @var SadAnalytics_Sync_Subscriptions
	 */
	private $sync_subscriptions;

	/**
	 * @var SadAnalytics_Sync_Payments
	 */
	private $sync_payments;

	/**
	 * @var SadAnalytics_Sync_Invoices
	 */
	private $sync_invoices;

	// -------------------------------------------------------------------------
	// Pure helpers
	// -------------------------------------------------------------------------

	/**
	 * Resolve the effective sync type. An incremental is promoted to a full sync
	 * when no completed full sync exists yet, so metrics never publish from a
	 * partially-populated database.
	 *
	 * @since 1.0.0
	 * @param string $requested          Requested type: SadAnalytics_Sync_Job::TYPE_FULL | TYPE_INCREMENTAL.
	 * @param bool   $has_completed_full Whether a completed full sync exists for the provider.
	 * @return string SadAnalytics_Sync_Job::TYPE_FULL | TYPE_INCREMENTAL.
	 */
	public static function resolve_sync_type( string $requested, bool $has_completed_full ): string {
		if ( SadAnalytics_Sync_Job::TYPE_INCREMENTAL === $requested && ! $has_completed_full ) {
			return SadAnalytics_Sync_Job::TYPE_FULL;
		}
		return $requested;
	}

	/**
	 * Effective created_after for a resource on a given sync type.
	 * Full: base anchor. Incremental: customers/subscriptions re-scan fully (0);
	 * charges/invoices clamp to min(anchor, now - LOOKBACK_DAYS).
	 *
	 * @since 1.1.0
	 * @param int    $base_anchor Base anchor timestamp (the incremental anchor or full-window start).
	 * @param string $resource    'customers' | 'subscriptions' | 'charges' | 'invoices'.
	 * @param string $type        SadAnalytics_Sync_Job::TYPE_FULL | TYPE_INCREMENTAL.
	 * @param int    $now         Current UNIX timestamp.
	 * @return int
	 */
	public static function effective_created_after( int $base_anchor, string $resource, string $type, int $now ): int {
		if ( SadAnalytics_Sync_Job::TYPE_FULL === $type ) {
			return $base_anchor;
		}
		if ( 'customers' === $resource || 'subscriptions' === $resource ) {
			return 0;
		}
		$lookback_days = (int) apply_filters( 'sadanalytics_incremental_lookback_days', self::LOOKBACK_DAYS );
		$lookback_ts   = $now - ( $lookback_days * DAY_IN_SECONDS );
		return min( $base_anchor, $lookback_ts );
	}

	// -------------------------------------------------------------------------
	// Initialisation
	// -------------------------------------------------------------------------

	/**
	 * Register Action Scheduler hooks for the fetch batch steps and the async
	 * post-sync pipeline.
	 *
	 * Fetch-batch hooks (customers/subscriptions/payments/invoices) dispatch each
	 * resource page as a separate AS action. When the final invoice batch fires
	 * sadanalytics_sync_fetch_completed, SadAnalytics_Post_Sync::start_from_hook() kicks off the staged
	 * derive chain (detect -> link -> match -> metrics -> cohorts -> history), which
	 * then fires sadanalytics_sync_completed when fully done.
	 *
	 * The report-cache bump on sadanalytics_sync_completed (priority 30) lives in
	 * SadAnalytics_Core::init_hooks() and is left untouched here.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function init(): void {
		$this->sync_customers     = new SadAnalytics_Sync_Customers();
		$this->sync_subscriptions = new SadAnalytics_Sync_Subscriptions();
		$this->sync_payments      = new SadAnalytics_Sync_Payments();
		$this->sync_invoices      = new SadAnalytics_Sync_Invoices();

		add_action( SadAnalytics_Sync_Customers::HOOK,     array( $this, 'dispatch_customers_batch' ),     10, 1 );
		add_action( SadAnalytics_Sync_Subscriptions::HOOK, array( $this, 'dispatch_subscriptions_batch' ), 10, 1 );
		add_action( SadAnalytics_Sync_Payments::HOOK,      array( $this, 'dispatch_payments_batch' ),      10, 1 );
		add_action( SadAnalytics_Sync_Invoices::HOOK,      array( $this, 'dispatch_invoices_batch' ),      10, 1 );

		// Async post-sync pipeline: fetch completion kicks off the staged chain.
		add_action( 'sadanalytics_sync_fetch_completed', array( 'SadAnalytics_Post_Sync', 'start_from_hook' ), 10, 2 );
		add_action( SadAnalytics_Post_Sync::HOOK,        array( 'SadAnalytics_Post_Sync', 'run_stage' ), 10, 1 );
	}

	// -------------------------------------------------------------------------
	// Action Scheduler dispatch handlers
	// -------------------------------------------------------------------------

	/**
	 * Guard + lock wrapper shared by all four AS dispatch handlers.
	 *
	 * Checks for stale AS redeliveries (pointer already past this page) and
	 * serializes with advance() via the global lock so only one data-fetch page
	 * runs site-wide at a time. $processor is nullable so that the two early-return
	 * guards can be evaluated before the manager is fully initialised (e.g. in the
	 * pure test suite, where sync_* properties are null but run() is never reached).
	 *
	 * @since 1.2.1
	 * @param string                   $step      One of SadAnalytics_Sync_Reconciler::STEP_*.
	 * @param SadAnalytics_Batch_Processor|null $processor The matching sync-step instance.
	 * @param array                    $params    { job_id, provider_id, cursor, created_after, type }
	 * @return void
	 */
	private function run_guarded_batch( string $step, $processor, array $params ): void {
		$provider_id = (int) ( isset( $params['provider_id'] ) ? $params['provider_id'] : 0 );
		$pointer     = SadAnalytics_Sync_Reconciler::read_pointer( $provider_id );
		// Stale AS redelivery: advance() already moved past this exact page — no-op.
		if ( null !== $pointer && ! SadAnalytics_Sync_Reconciler::params_match( $params, $pointer, $step ) ) {
			return;
		}
		// Serialize with advance() and the other AS handlers (one page site-wide).
		if ( ! SadAnalytics_Sync_Reconciler::acquire_lock() ) {
			return; // advance() or another AS action is mid-page.
		}
		try {
			if ( $processor ) {
				$processor->run( (int) $params['job_id'], $params );
			}
		} finally {
			SadAnalytics_Sync_Reconciler::release_lock();
		}
	}

	/**
	 * AS handler for sadanalytics_sync_customers_batch.
	 *
	 * Guards against stale AS redeliveries (pointer advanced past this page) and
	 * serializes with advance() via the global lock so only one worker runs a
	 * data-fetch page at a time. When run_first_batch_inline() calls this method,
	 * it runs under the same lock — no nested lock acquire is possible because
	 * run() only SCHEDULES the next AS action (chain_to) and never recurses.
	 *
	 * @since 1.0.0
	 * @param array $params { job_id, provider_id, cursor, created_after, type }
	 * @return void
	 */
	public function dispatch_customers_batch( array $params ): void {
		$this->run_guarded_batch( SadAnalytics_Sync_Reconciler::STEP_CUSTOMERS, $this->sync_customers, $params );
	}

	/**
	 * AS handler for sadanalytics_sync_subscriptions_batch.
	 *
	 * Guards against stale AS redeliveries and serializes with advance() via the
	 * global lock.
	 *
	 * @since 1.0.0
	 * @param array $params { job_id, provider_id, cursor, created_after, type }
	 * @return void
	 */
	public function dispatch_subscriptions_batch( array $params ): void {
		$this->run_guarded_batch( SadAnalytics_Sync_Reconciler::STEP_SUBSCRIPTIONS, $this->sync_subscriptions, $params );
	}

	/**
	 * AS handler for sadanalytics_sync_payments_batch.
	 *
	 * Guards against stale AS redeliveries and serializes with advance() via the
	 * global lock.
	 *
	 * @since 1.0.0
	 * @param array $params { job_id, provider_id, cursor, created_after, type }
	 * @return void
	 */
	public function dispatch_payments_batch( array $params ): void {
		$this->run_guarded_batch( SadAnalytics_Sync_Reconciler::STEP_PAYMENTS, $this->sync_payments, $params );
	}

	/**
	 * AS handler for sadanalytics_sync_invoices_batch.
	 *
	 * Guards against stale AS redeliveries and serializes with advance() via the
	 * global lock.
	 *
	 * @since 1.0.0
	 * @param array $params { job_id, provider_id, cursor, created_after, type }
	 * @return void
	 */
	public function dispatch_invoices_batch( array $params ): void {
		$this->run_guarded_batch( SadAnalytics_Sync_Reconciler::STEP_INVOICES, $this->sync_invoices, $params );
	}

	/**
	 * Public inline dispatcher: run ONE page for $step via the matching private
	 * batch processor. Used by SadAnalytics_Sync_Reconciler (which cannot reach the private
	 * sync_* properties).
	 *
	 * @since 1.2.1
	 * @param string $step   One of SadAnalytics_Sync_Reconciler::STEP_CUSTOMERS|STEP_SUBSCRIPTIONS|STEP_PAYMENTS|STEP_INVOICES.
	 * @param array  $params Batch params { job_id, provider_id, cursor, created_after, type }.
	 * @return array run_inline() result: { ok:bool, error:string, fatal?:bool }.
	 */
	public function run_step_inline( string $step, array $params ): array {
		if ( null === $this->sync_customers ) {
			return array( 'ok' => false, 'error' => 'sync manager not initialised' );
		}
		$map = array(
			SadAnalytics_Sync_Reconciler::STEP_CUSTOMERS     => $this->sync_customers,
			SadAnalytics_Sync_Reconciler::STEP_SUBSCRIPTIONS => $this->sync_subscriptions,
			SadAnalytics_Sync_Reconciler::STEP_PAYMENTS      => $this->sync_payments,
			SadAnalytics_Sync_Reconciler::STEP_INVOICES      => $this->sync_invoices,
		);
		if ( ! isset( $map[ $step ] ) ) {
			return array( 'ok' => false, 'error' => 'unknown step' );
		}
		return $map[ $step ]->run_inline( (int) $params['job_id'], $params );
	}

	// -------------------------------------------------------------------------
	// Public API
	// -------------------------------------------------------------------------

	/**
	 * Start a full sync for every currently active provider.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 Documented $kick_inline, which had no @param.
	 * @param bool $kick_inline Run the first batch inline rather than waiting for
	 *                          Action Scheduler to pick it up.
	 * @return array Map of provider_type → job_id for each job created.
	 *               Empty array when no active providers are found.
	 */
	public function start_full_sync( bool $kick_inline = true ): array {
		return $this->start_sync_for_all_active( SadAnalytics_Sync_Job::TYPE_FULL, $kick_inline );
	}

	/**
	 * Run an incremental sync for every currently active provider.
	 *
	 * Called by SadAnalytics_Core::run_scheduled_sync() on every sadanalytics_daily_sync cron fire.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function run_daily_sync(): void {
		// Skip when a sync is already active: a daily incremental that starts a SECOND
		// run while another sync is in progress splits providers across runs and
		// confuses the status poller (the immediate-cron collision on a fresh install).
		// The next scheduled fire runs normally.
		if ( SadAnalytics_Sync_Reconciler::sync_is_active() ) {
			return;
		}
		// Cron context: no UI is waiting, so keep the first batch fully async.
		$this->start_sync_for_all_active( SadAnalytics_Sync_Job::TYPE_INCREMENTAL, false );
	}

	/**
	 * Create a sync job for a single provider and schedule the first batch action.
	 *
	 * @since 1.0.0
	 * @param int    $provider_id DB row ID from wp_sadanalytics_providers.
	 * @param string $type        SadAnalytics_Sync_Job::TYPE_FULL | TYPE_INCREMENTAL.
	 * @param bool   $kick_inline Whether to run the first batch inline for a faster UI start.
	 * @param string $run_id      Shared run token for a multi-provider run.
	 * @return int|WP_Error New job ID on success, WP_Error on failure.
	 */
	public function start_sync( int $provider_id, string $type = SadAnalytics_Sync_Job::TYPE_FULL, bool $kick_inline = false, string $run_id = '' ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return new WP_Error(
				'sadanalytics_action_scheduler_missing',
				__( 'Action Scheduler is required for syncing. Please install WooCommerce or the standalone Action Scheduler plugin.', 'sad-subscription-analytics' )
			);
		}

		// Arm the one-shot amount_changed suppression if this sync crosses a
		// pricing-logic version boundary. No-op for fresh installs and installs
		// already on the current version. Must run before the duplicate-job guard
		// so it fires even when a parallel sync is already queued (rare race).
		SadAnalytics_Model_Subscription::maybe_arm_recompute( $provider_id );

		// Refuse a duplicate job — unless the active one is stalled. A stage
		// action lost to AS cleanup/crash would otherwise deadlock all future
		// syncs (including the daily cron); supersede a job whose heartbeat is
		// older than STALE_ACTIVE_SECONDS.
		$active = SadAnalytics_Sync_Job::find_active_state_for_provider( $provider_id );
		if ( null !== $active ) {
			$updated  = isset( $active['updated_at'] ) ? sadanalytics_parse_utc_datetime( (string) $active['updated_at'] ) : null;
			$age_secs = $updated ? ( time() - $updated->getTimestamp() ) : PHP_INT_MAX;
			if ( $age_secs < SadAnalytics_Sync_Job::STALE_ACTIVE_SECONDS ) {
				return new WP_Error(
					'sadanalytics_sync_already_running',
					__( 'A sync is already running or queued for this provider.', 'sad-subscription-analytics' )
				);
			}
			// Stalled (or unparseable heartbeat) — supersede it so this sync can proceed.
			// Shown to the owner as "Sync failed: ...", so a plain cause, not a log tag.
			SadAnalytics_Sync_Job::fail( (int) $active['id'], 'The sync stalled and a newer sync replaced it.' );
			SadAnalytics_Post_Sync::cancel_pending( (int) $active['id'], $provider_id );
		}

		// Promote an incremental to a full sync when no completed full sync exists
		// yet, so metrics are never published from a partially-populated database.
		$type = self::resolve_sync_type( $type, SadAnalytics_Sync_Job::has_completed_full( $provider_id ) );

		$job_id = SadAnalytics_Sync_Job::create( $provider_id, $type, self::TOTAL_STEPS, $run_id );

		if ( false === $job_id ) {
			return new WP_Error(
				'sadanalytics_job_create_failed',
				__( 'Failed to create sync job.', 'sad-subscription-analytics' )
			);
		}

		$created_after = $this->get_created_after( $provider_id, $type );

		$params = array(
			'job_id'        => $job_id,
			'provider_id'   => $provider_id,
			'cursor'        => null,
			'created_after' => $created_after,
			'type'          => $type,
		);

		// Seed the durable resume pointer + the cheap autoloaded active flag so the
		// reconciler can drive/heal this sync from any trigger. Briefly serialized
		// with the reconciler's global advance lock (Task 14 fix-round, Minor 3):
		// SadAnalytics_Sync_Reconciler::heal_pointerless_job() reads OPTION_RESUME then
		// conditionally deletes OPTION_ACTIVE under that SAME lock, so without
		// this call also taking it, a concurrent heal of a DIFFERENT provider's
		// pointerless job could delete the flag this call is about to set, out
		// from under a brand-new, fully legitimate sync. See
		// acquire_reconciler_lock_briefly()'s own docblock for why the wait is
		// bounded rather than unbounded.
		$locked = $this->acquire_reconciler_lock_briefly();
		SadAnalytics_Sync_Reconciler::write_pointer(
			$provider_id,
			array(
				'job_id'        => (int) $job_id,
				'provider_id'   => (int) $provider_id,
				'step'          => SadAnalytics_Sync_Reconciler::STEP_CUSTOMERS,
				'cursor'        => null,
				'created_after' => (int) $created_after,
				'type'          => $type,
				'fail_count'    => 0,
			)
		);
		update_option( SadAnalytics_Sync_Reconciler::OPTION_ACTIVE, 1, true ); // autoloaded; set ONCE per start.
		if ( $locked ) {
			SadAnalytics_Sync_Reconciler::release_lock(); // Released BEFORE the inline batch below, which can be slow (real API calls).
		}

		// For UI-initiated syncs, run the first batch in-process so the wizard shows
		// progress immediately instead of waiting for Action Scheduler's loopback.
		// On any inline failure (or when disabled) fall back to the async enqueue.
		$ran_inline = $kick_inline && $this->run_first_batch_inline( $params );
		if ( ! $ran_inline ) {
			$action_id = $this->enqueue_first_batch( SadAnalytics_Sync_Customers::HOOK, $params );
			if ( 0 === (int) $action_id ) {
				sadanalytics_debug_log( sprintf( 'Failed to schedule initial customers batch for job %d.', $job_id ) );
			}
		}

		/**
		 * Fires after a sync job is created and its first batch action is scheduled.
		 *
		 * @since 1.0.0
		 * @since 1.2.33 Payload reshaped from ( int, int, string ) to an assoc
		 *                array plus $provider_id, so the arity drops 3 -> 2.
		 * @param array $payload {
		 *     @type int    $job_id The new job ID.
		 *     @type string $type   Sync type.
		 * }
		 * @param int   $provider_id The provider row ID.
		 */
		do_action(
			'sadanalytics_sync_started',
			array(
				'job_id' => $job_id,
				'type'   => $type,
			),
			$provider_id
		);

		return $job_id;
	}

	/**
	 * Best-effort, briefly-bounded acquire of the reconciler's global advance
	 * lock, used ONLY to serialize start_sync()'s pointer + active-flag write
	 * with SadAnalytics_Sync_Reconciler::heal_pointerless_job()'s read-then-delete of
	 * the same two options (Task 14 fix-round, Minor 3).
	 *
	 * A FEW short attempts, never an unbounded wait: the lock is held for at
	 * most a handful of DB round trips during a heal (nothing close to its
	 * own 60s LOCK_TTL), so a genuinely stuck lock must never block a sync
	 * from starting. Proceeding without the lock after the budget is spent only
	 * reopens the SAME already-narrow pre-existing window this call exists to
	 * narrow further -- never anything worse than not having called this at
	 * all.
	 *
	 * @since 1.2.33
	 * @return bool True when the lock was acquired (caller must release it).
	 */
	private function acquire_reconciler_lock_briefly(): bool {
		for ( $attempt = 0; $attempt < self::RECONCILER_LOCK_RETRY_ATTEMPTS; $attempt++ ) {
			if ( SadAnalytics_Sync_Reconciler::acquire_lock() ) {
				return true;
			}
			usleep( self::RECONCILER_LOCK_RETRY_DELAY_US );
		}
		return false;
	}

	/**
	 * Cancel a running or queued sync job.
	 *
	 * @since 1.0.0
	 * @param int $job_id Job row ID.
	 * @return bool
	 */
	public function cancel_sync( int $job_id ): bool {
		// Single atomic UPDATE … WHERE status IN (pending, running, processing)
		// so a job racing from RUNNING to PROCESSING between checks cannot be
		// missed, and a completed/failed job is never overwritten.
		$cancelled_job = SadAnalytics_Sync_Job::find( $job_id );
		if ( ! SadAnalytics_Sync_Job::cancel( $job_id ) ) {
			return false;
		}

		$cancelled_provider_id = $cancelled_job && isset( $cancelled_job['provider_id'] ) ? (int) $cancelled_job['provider_id'] : 0;
		if ( $cancelled_provider_id > 0 ) {
			SadAnalytics_Sync_Reconciler::clear_pointer( $cancelled_provider_id );
		}

		SadAnalytics_Post_Sync::cancel_pending( $job_id, $cancelled_provider_id );
		/**
		 * Fires after a sync job is cancelled.
		 *
		 * @since 1.0.0
		 * @since 1.2.33 Payload reshaped from a bare int to an assoc array.
		 * @param array $payload {
		 *     @type int $job_id The cancelled job ID.
		 * }
		 */
		do_action( 'sadanalytics_sync_cancelled', array( 'job_id' => $job_id ) );
		return true;
	}

	/**
	 * Return the current status of a single sync job.
	 *
	 * @since 1.0.0
	 * @param int $job_id Job row ID.
	 * @return array { ..., job_id:int } -- see class docblock note on the job_id key.
	 */
	public function get_sync_status( int $job_id ): array {
		$job = SadAnalytics_Sync_Job::find( $job_id );

		if ( ! $job ) {
			return array(
				'providers'        => array(),
				'overall_progress' => 0,
				'is_complete'      => false,
				'status'           => 'not_found',
				'items_processed'  => 0,
				'job_id'           => 0,
			);
		}

		$entry = self::provider_progress_entry( $job );

		$terminal    = array(
			SadAnalytics_Sync_Job::STATUS_COMPLETED,
			SadAnalytics_Sync_Job::STATUS_FAILED,
			SadAnalytics_Sync_Job::STATUS_CANCELLED,
		);
		$is_complete = in_array( $job['status'], $terminal, true );

		$providers     = array();
		$provider_inst = sadanalytics()->provider_manager->get_provider_instance( (int) $job['provider_id'] );
		if ( $provider_inst ) {
			$providers[ $provider_inst->get_provider_type() ] = $entry;
		}

		return array(
			'providers'        => $providers,
			'overall_progress' => $entry['percent'],
			'is_complete'      => $is_complete,
			'status'           => $job['status'],
			'items_processed'  => (int) $job['items_processed'],
			'items_failed'     => (int) ( isset( $job['items_failed'] ) ? $job['items_failed'] : 0 ),
			'error_message'    => SadAnalytics_Sync_Job::failure_reason( $job ),
			// This job is a legacy row with no run token (see the '' === $run_id
			// fallback in get_run_status() below) -- terminal-state restart
			// detection only exists for run-tokened jobs, so this path always
			// echoes back the id it was asked about.
			'job_id'           => $job_id,
		);
	}

	/**
	 * Combined status for the whole sync RUN that $any_job_id belongs to.
	 *
	 * Resolves the job's run token and aggregates all its sibling jobs (summed
	 * records, run-wide percent, complete only when every job is terminal).
	 * Falls back to the single-job get_sync_status() for a missing job or a
	 * legacy job that carries no run token.
	 *
	 * @since 1.2.3
	 * @param int $any_job_id Any job id in the run (e.g. the latest).
	 * @return array Combined status with the same keys get_sync_status() returns, plus 'providers' and 'job_id'.
	 */
	public function get_run_status( int $any_job_id ): array {
		$job = SadAnalytics_Sync_Job::find( $any_job_id );
		if ( ! $job ) {
			return $this->get_sync_status( $any_job_id );
		}
		$run_id = SadAnalytics_Sync_Job::run_id_of( $job );
		if ( '' === $run_id ) {
			return $this->get_sync_status( $any_job_id );
		}
		$jobs = SadAnalytics_Sync_Job::find_by_run_id( $run_id );
		if ( empty( $jobs ) ) {
			return $this->get_sync_status( $any_job_id );
		}

		$combined  = SadAnalytics_Sync_Job::combine_run_status( $jobs );
		$providers = array();
		foreach ( $jobs as $j ) {
			$inst = sadanalytics()->provider_manager->get_provider_instance( (int) $j['provider_id'] );
			if ( ! $inst ) {
				continue;
			}
			$providers[ $inst->get_provider_type() ] = self::provider_progress_entry( $j );
		}
		$combined['providers'] = $providers;

		// Echo the CURRENT job id so a poller can keep sadanalyticsSettings.activeJobId
		// fresh (Task 23 fix round, Minor: Cancel could target a stale job id).
		// While this run is still active, that is $any_job_id itself -- no extra
		// query needed. Once it goes terminal, a NEWER run may already exist for
		// these SAME providers (daily cron, another admin tab):
		// find_latest_for_providers(), scoped to exactly the provider_ids
		// in $jobs, catches that so the client's next Cancel targets the run
		// actually in flight. Deliberately NOT the unscoped find_latest_per_provider()
		// -- that would hand back whichever provider anywhere on the site last
		// synced, and a Cancel on that id would cancel an unrelated run. Paid for
		// only on the one poll tick where the tracked run completes, not on every
		// 3s tick of a healthy running sync.
		$combined['job_id'] = $combined['is_complete']
			? self::highest_job_id( SadAnalytics_Sync_Job::find_latest_for_providers( wp_list_pluck( $jobs, 'provider_id' ) ) )
			: $any_job_id;

		return $combined;
	}

	/**
	 * The highest `id` among a set of job rows (0 for an empty set).
	 *
	 * Pure: no DB. Used to pick a single representative "current job id" out of
	 * a one-row-per-provider result, from either find_latest_per_provider() or
	 * find_latest_for_providers().
	 *
	 * @since 1.2.33
	 * @param array<int,array> $jobs Job rows (same shape as find()).
	 * @return int
	 */
	private static function highest_job_id( array $jobs ): int {
		$max = 0;
		foreach ( $jobs as $j ) {
			$id  = (int) ( isset( $j['id'] ) ? $j['id'] : 0 );
			$max = $id > $max ? $id : $max;
		}
		return $max;
	}

	/**
	 * The combined status of the CURRENT sync activity, aggregated across the
	 * latest job of EVERY provider (regardless of run id).
	 *
	 * Used by the no-job-id pollers (onboarding modal, header pill). Unlike
	 * get_run_status() — correct when a single job id is polled — this stays
	 * correct when a sync splits across runs (e.g. the immediate daily cron
	 * restarting a fast provider in a new run while a slow provider is still in
	 * the onboarding run); following the newest run alone would hide the other.
	 * Returns an idle shape when no job exists yet.
	 *
	 * @since 1.2.4
	 * @return array Combined status with the same keys get_run_status() returns, plus 'providers' and 'job_id'.
	 */
	public function get_current_sync_status(): array {
		$jobs = SadAnalytics_Sync_Job::find_latest_per_provider();
		if ( empty( $jobs ) ) {
			return array(
				'providers'        => array(),
				'overall_progress' => 0,
				'is_complete'      => false,
				'status'           => 'idle',
				'items_processed'  => 0,
				'items_failed'     => 0,
				'error_message'    => null,
				'job_id'           => 0,
			);
		}
		$combined  = SadAnalytics_Sync_Job::combine_run_status( $jobs );
		$providers = array();
		foreach ( $jobs as $j ) {
			$inst = sadanalytics()->provider_manager->get_provider_instance( (int) $j['provider_id'] );
			if ( $inst ) {
				$providers[ $inst->get_provider_type() ] = self::provider_progress_entry( $j );
			}
		}
		$combined['providers'] = $providers;
		// $jobs is already "latest per provider" -- the highest id among them IS
		// the current job id, no extra query needed (see the matching note on
		// get_run_status()).
		$combined['job_id']    = self::highest_job_id( $jobs );
		return $combined;
	}

	/**
	 * Build the per-provider progress entry (status + percent + current step) for
	 * one job row. Single source for get_sync_status() and get_run_status().
	 *
	 * @since 1.2.3
	 * @param array $job Job row.
	 * @return array { status:string, percent:int, current_step:string }
	 */
	private static function provider_progress_entry( array $job ): array {
		$total = max( 1, (int) $job['total_steps'] );
		return array(
			'status'       => (string) $job['status'],
			'percent'      => min( 100, (int) round( (int) $job['completed_steps'] / $total * 100 ) ),
			'current_step' => isset( $job['current_step'] ) ? $job['current_step'] : '',
		);
	}

	/**
	 * Cancel every job in the run that $any_job_id belongs to.
	 *
	 * Reuses cancel_sync() per sibling (which CAS-cancels the job, clears its
	 * reconciler pointer, cancels pending post-sync work, and fires
	 * sadanalytics_sync_cancelled). Falls back to cancelling the single job when it has
	 * no run token.
	 *
	 * @since 1.2.3
	 * @param int $any_job_id Any job id in the run.
	 * @return int Number of jobs actually cancelled.
	 */
	public function cancel_run( int $any_job_id ): int {
		$job    = SadAnalytics_Sync_Job::find( $any_job_id );
		$run_id = $job ? SadAnalytics_Sync_Job::run_id_of( $job ) : '';
		if ( '' === $run_id ) {
			return $this->cancel_sync( $any_job_id ) ? 1 : 0;
		}
		$cancelled = 0;
		foreach ( SadAnalytics_Sync_Job::find_by_run_id( $run_id ) as $j ) {
			if ( $this->cancel_sync( (int) $j['id'] ) ) {
				$cancelled++;
			}
		}
		return $cancelled;
	}

	// -------------------------------------------------------------------------
	// Post-sync helpers
	// -------------------------------------------------------------------------

	/**
	 * Post-fetch pre-steps, run synchronously by SadAnalytics_Post_Sync::start() before
	 * the staged chain begins: stamp last sync, purge exempted accounts,
	 * (re)detect currency, refresh exchange rates. The rate refresh is the one
	 * step that can make a request (up to a 15-second wait). It waits a day
	 * after a success (unless the majority currency changes) or a rejected key,
	 * and an hour after any other failure; see maybe_fetch_exchange_rates().
	 *
	 * @since 1.1.0
	 * @since 1.2.38 Purges exempted accounts.
	 * @since 1.3.0 Refreshes exchange rates.
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	public function run_post_sync_prelude( int $provider_id ): void {
		if ( $provider_id <= 0 ) {
			return;
		}
		$this->update_provider_last_sync( $provider_id );

		// Exempted accounts (1.2.38): remove any listed customer the fetch just
		// pulled in, BEFORE the detect, link and metrics stages run, so no live
		// report, count or MRR figure sees them. The comparable-history
		// snapshot series (LTV, at-risk, retention) are forward-only and are
		// not rebuilt here. purge() is a no-op on an empty list.
		$purged = SadAnalytics_Exempt_Accounts::purge( $provider_id );
		if ( is_wp_error( $purged ) ) {
			sadanalytics_debug_log( 'SadAnalytics_Sync_Manager: exempt-account purge failed: ' . $purged->get_error_message() );
		}

		$this->detect_majority_currency();
		$this->maybe_fetch_exchange_rates();
	}

	// -------------------------------------------------------------------------
	// Retention
	// -------------------------------------------------------------------------

	/**
	 * Delete terminal sync-job rows that are both older than $days AND beyond the
	 * newest $keep_per_provider for their provider. In-flight jobs are never touched.
	 * Runs in the daily cron so the jobs table cannot grow without bound.
	 *
	 * @since 1.2.7
	 * @param int $keep_per_provider Keep at least this many newest jobs per provider.
	 * @param int $days              Age threshold in days.
	 * @return int Rows deleted.
	 */
	public function sweep_old_jobs( int $keep_per_provider = self::JOBS_KEEP_PER_PROVIDER, int $days = self::JOBS_RETENTION_DAYS ): int {
		global $wpdb;
		$keep_per_provider = max( 1, $keep_per_provider );
		$days              = max( 1, $days );
		$jobs              = SadAnalytics_DB_Helper::table( 'sync_jobs' );
		$cutoff            = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		// Build the keep-set with a PHP two-step (NO window functions — the DB floor
		// is MySQL 5.7, which has no ROW_NUMBER(); a window-function query would be a
		// syntax error there, returning an EMPTY keep-set and deleting the newest-50
		// the rule promises to keep — a data-loss bug). Loop providers, take newest N.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$provider_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT provider_id FROM %i', $jobs ) );
		// A query error here (not a genuinely empty table) must abort immediately.
		// Reading it as "table empty" would fall through with $keep_ids also empty
		// and run the DELETE below with NO NOT-IN guard at all, wiping every
		// terminal >$days job for every provider regardless of the keep window.
		if ( '' !== $wpdb->last_error ) {
			return 0;
		}
		$keep_ids = array();
		foreach ( (array) $provider_ids as $pid ) {
			// provider_id is nullable; one query per bucket (NULL vs a real id),
			// each its own literal statement, written inside the prepare() call.
			if ( null === $pid ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$ids = $wpdb->get_col(
					$wpdb->prepare( 'SELECT id FROM %i WHERE provider_id IS NULL ORDER BY id DESC LIMIT %d', $jobs, $keep_per_provider )
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$ids = $wpdb->get_col(
					$wpdb->prepare( 'SELECT id FROM %i WHERE provider_id = %d ORDER BY id DESC LIMIT %d', $jobs, (int) $pid, $keep_per_provider )
				);
			}
			// Same reasoning per-provider: a failed keep-set query must never be
			// treated as "this provider keeps nothing" and silently fall through
			// to a DELETE with an incomplete keep-set. Abort the whole sweep.
			if ( '' !== $wpdb->last_error ) {
				return 0;
			}
			foreach ( (array) $ids as $id ) {
				$keep_ids[] = (int) $id;
			}
		}

		// Fail-safe: if the table has rows but we somehow computed an empty keep-set
		// (e.g. every keep-set query above ran clean but returned nothing, which
		// shouldn't happen given DISTINCT provider_id came from those same rows),
		// abort rather than run a DELETE with no NOT-IN guard. empty( $provider_ids )
		// is equivalent to "table has zero rows" here (DISTINCT can't surface a
		// provider_id value, including NULL, that doesn't back at least one row),
		// so this reuses the query already run above instead of a fresh COUNT(*).
		if ( ! empty( $provider_ids ) && empty( $keep_ids ) ) {
			return 0;
		}

		$terminal = SadAnalytics_Sync_Job::TERMINAL_STATUSES;

		// Two statements, with and without the NOT IN keep-set guard, each a literal
		// for prepare(). Every argument list is built from this function's own
		// values (the table, the class constant, the cutoff, the kept ids), so it is
		// a list by construction.
		if ( empty( $keep_ids ) ) {
			$args = array_merge( array( $jobs ), $terminal, array( $cutoff ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE status IN (' . implode( ', ', array_fill( 0, count( $terminal ), '%s' ) ) . ') AND created_at < %s', $args ) );
		} else {
			$keep_ids = array_values( array_unique( $keep_ids ) );
			$args     = array_merge( array( $jobs ), $terminal, array( $cutoff ), $keep_ids );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE status IN (' . implode( ', ', array_fill( 0, count( $terminal ), '%s' ) ) . ') AND created_at < %s AND id NOT IN (' . implode( ', ', array_fill( 0, count( $keep_ids ), '%d' ) ) . ')', $args ) );
		}
		return ( false === $deleted ) ? 0 : (int) $deleted;
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Loop every active provider and call start_sync() for each.
	 *
	 * Uses the provider instance's own get_provider_id() rather than re-querying
	 * the providers table — saves one DB query per provider per sync.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 Documented $kick_inline, which had no @param, and dropped a
	 *               "(or job_id only — caller decides)" alternative the body
	 *               never produces. ⚠ Note this defaults to FALSE while
	 *               start_full_sync() defaults to TRUE.
	 * @param string $type        SadAnalytics_Sync_Job::TYPE_FULL | TYPE_INCREMENTAL.
	 * @param bool   $kick_inline Run each provider's first batch inline rather
	 *                            than waiting for Action Scheduler.
	 * @return array Map of provider_type => job_id.
	 */
	private function start_sync_for_all_active( string $type, bool $kick_inline = false ): array {
		$job_ids = array();

		$active = sadanalytics()->provider_manager->get_active_providers();
		if ( is_wp_error( $active ) || empty( $active ) ) {
			return $job_ids;
		}

		// One run token stamps every provider job started together, so the status
		// endpoint can aggregate them as a single run.
		$run_id = wp_generate_uuid4();

		foreach ( $active as $provider_type => $provider ) {
			if ( ! ( $provider instanceof SadAnalytics_Provider_Base ) ) {
				continue;
			}
			$provider_id = (int) $provider->get_provider_id();
			if ( $provider_id <= 0 ) {
				continue;
			}
			$result = $this->start_sync( $provider_id, $type, $kick_inline, $run_id );
			if ( is_wp_error( $result ) ) {
				// Log so admins see the reason in debug mode: the WP_Error goes
				// no further, since the caller receives only job ids.
				sadanalytics_debug_log( sprintf(
					'start_sync(%s) failed: %s (%s)',
					$provider_type,
					$result->get_error_message(),
					$result->get_error_code()
				) );
				continue;
			}
			$job_ids[ $provider_type ] = $result;
		}

		return $job_ids;
	}

	/**
	 * Enqueue the first batch action so the chain starts draining promptly.
	 *
	 * Uses as_enqueue_async_action() when available so Action Scheduler dispatches
	 * an async loopback right after this request, kicking the sync off immediately
	 * instead of leaving the first action idle until the next queue trigger (a
	 * page visit or the minute cron). On low-traffic sites this is the difference
	 * between "starts now" and "starts whenever someone next hits the site". Falls
	 * back to a time()-scheduled single action when the async API is unavailable.
	 *
	 * @since 1.1.0
	 * @param string $hook   Action Scheduler hook for the first batch step.
	 * @param array  $params Batch params payload.
	 * @return int Action ID, or 0 on failure.
	 */
	private function enqueue_first_batch( string $hook, array $params ): int {
		/**
		 * Filter whether the first sync batch is dispatched as an async action
		 * (an immediate loopback "kick"). Return false to force the legacy
		 * time()-scheduled dispatch, e.g. on hosts where loopback requests are
		 * blocked and a real server cron drains the queue instead.
		 *
		 * @since 1.1.0
		 * @param bool $use_async Whether to use the async kick. Default true.
		 */
		$use_async = (bool) apply_filters( 'sadanalytics_sync_async_kick', true );

		if ( $use_async && function_exists( 'as_enqueue_async_action' ) ) {
			return (int) as_enqueue_async_action( $hook, array( $params ), SadAnalytics_Batch_Processor::AS_GROUP );
		}

		return (int) as_schedule_single_action( time(), $hook, array( $params ), SadAnalytics_Batch_Processor::AS_GROUP );
	}

	/**
	 * Best-effort: run the first customers batch in-process so a UI-initiated sync
	 * shows progress immediately instead of waiting for Action Scheduler's loopback.
	 * The batch's normal chaining schedules the rest async. Returns false on any
	 * error so the caller falls back to the async enqueue (never worse than today).
	 * Gated by the sadanalytics_sync_kick_inline filter (default true).
	 *
	 * @since 1.0.0
	 * @param array $params First-batch params (job_id, provider_id, cursor, created_after, type).
	 * @return bool True if the inline batch ran without throwing; false to fall back to async.
	 */
	private function run_first_batch_inline( array $params ): bool {
		/**
		 * Filter whether a UI-initiated sync runs its first batch in-process.
		 * Return false to keep the legacy fully-async start (e.g. if inline work
		 * is undesirable on a given host).
		 *
		 * @since 1.0.0
		 * @param bool $enabled Whether to run the first batch inline. Default true.
		 */
		if ( ! (bool) apply_filters( 'sadanalytics_sync_kick_inline', true ) ) {
			return false;
		}
		try {
			$this->dispatch_customers_batch( $params );
			return true;
		} catch ( \Throwable $e ) {
			sadanalytics_debug_log( sprintf( 'Inline first batch failed for job %d: %s. Falling back to async.', (int) $params['job_id'], $e->getMessage() ) );
			return false;
		}
	}

	/**
	 * Determine the created_after Unix timestamp for a sync run.
	 *
	 * Full sync: read historical_sync_months from settings (0 = all time).
	 * Incremental: read started_at from the most recent completed sync_jobs row;
	 * fall back to 30 days if there's no prior sync.
	 *
	 * @since 1.0.0
	 * @param int    $provider_id
	 * @param string $type SadAnalytics_Sync_Job::TYPE_FULL | TYPE_INCREMENTAL.
	 * @return int Unix timestamp, or 0 for no lower bound.
	 */
	private function get_created_after( int $provider_id, string $type ): int {
		if ( SadAnalytics_Sync_Job::TYPE_FULL === $type ) {
			$months = SadAnalytics_Sync_Settings::get_historical_months();

			return $months > 0 ? (int) strtotime( "-{$months} months", time() ) : 0;
		}

		// Incremental — anchor to when the last completed fetch began.
		global $wpdb;
		$last_sync = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT started_at FROM %i
				 WHERE provider_id = %d AND status = %s
				 ORDER BY id DESC LIMIT 1",
				SadAnalytics_DB_Helper::table( 'sync_jobs' ),
				$provider_id,
				SadAnalytics_Sync_Job::STATUS_COMPLETED
			)
		);

		$dt = sadanalytics_parse_utc_datetime( $last_sync );
		if ( $dt ) {
			return (int) $dt->getTimestamp();
		}

		return (int) strtotime( '-30 days', time() );
	}

	/**
	 * Stamp last_sync_at on the provider row after a successful sync.
	 *
	 * Both branches route through SadAnalytics_Provider_Base::stamp_last_sync_row(), so
	 * the UPDATE genuinely lives in one place. ⚠ This docblock made that claim
	 * before it was true: the fallback below used to hand-write the same
	 * three-column UPDATE again, and the two copies had drifted -- only the
	 * instance path logged a failed write.
	 *
	 * The instance branch is preferred where an instance exists, because it also
	 * busts the provider's cached record. The fallback runs when the provider was
	 * disconnected during the sync chain and there is no object left to ask; the
	 * row must still reflect the run.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 The fallback stamps through the shared row writer instead of
	 *               duplicating the UPDATE.
	 * @param int $provider_id
	 * @return void
	 */
	private function update_provider_last_sync( int $provider_id ): void {
		$provider = sadanalytics()->provider_manager->get_provider_instance( $provider_id );
		if ( $provider instanceof SadAnalytics_Provider_Base ) {
			$provider->stamp_last_sync( 'success' );
			return;
		}

		// Disconnected mid-sync — stamp by id so the row still reflects the run.
		SadAnalytics_Provider_Base::stamp_last_sync_row( $provider_id, 'success' );
	}

	/**
	 * Detect the majority currency from wp_sadanalytics_payments and update settings.
	 *
	 * Re-runs at most once per 24 hours via the `sadanalytics_majority_currency_checked`
	 * transient. This still catches single→multi transitions on the next sync
	 * after the transient expires, while avoiding a GROUP BY scan on every sync.
	 * Only writes sadanalytics_settings when a value actually changed.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function detect_majority_currency(): void {
		global $wpdb;

		// Daily-bounded re-detection. Catches new currencies arriving on the
		// merchant's account without rescanning the payments table on every sync.
		if ( get_transient( 'sadanalytics_majority_currency_checked' ) ) {
			return;
		}

		$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );

		// LIMIT 2 is sufficient to decide single-vs-multi without scanning further.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT currency, COUNT(*) AS cnt FROM %i WHERE currency != '' GROUP BY currency ORDER BY cnt DESC LIMIT 2",
				SadAnalytics_DB_Helper::table( 'payments' )
			),
			ARRAY_A
		);

		// Fall back to subscriptions — a site can have subscriptions synced before
		// any payment row carries a currency (or have no payments at all).
		if ( empty( $rows ) ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT currency, COUNT(*) AS cnt FROM %i WHERE currency != '' GROUP BY currency ORDER BY cnt DESC LIMIT 2",
					SadAnalytics_DB_Helper::table( 'subscriptions' )
				),
				ARRAY_A
			);
		}

		// Only stamp the "checked" transient once we actually have currency data.
		// Stamping on an empty result poisons re-detection for 24h when this runs
		// before the first sync's data lands (the AUD-site MRR-$0 bug).
		if ( empty( $rows ) ) {
			return;
		}
		set_transient( 'sadanalytics_majority_currency_checked', 1, DAY_IN_SECONDS );

		$new_majority = sadanalytics_normalize_currency( $rows[0]['currency'] );
		$is_multi     = count( $rows ) > 1;

		$old_majority = isset( $settings['majority_currency'] ) ? $settings['majority_currency'] : '';
		$old_multi    = ! empty( $settings['multi_currency_detected'] );

		if ( $new_majority !== $old_majority || $is_multi !== $old_multi ) {
			$settings['majority_currency']       = $new_majority;
			$settings['multi_currency_detected'] = $is_multi;
			update_option( SadAnalytics_Core::OPTION_SETTINGS, $settings );
		}
	}

	/**
	 * Refresh the cached exchange rates when the site has more than one currency
	 * and an exchange-rate API key is saved.
	 *
	 * Runs on every sync, outside detect_majority_currency()'s once-a-day check,
	 * so a key saved after that check is used by the next sync rather than a day
	 * later. A success is cached for a day by fetch_exchange_rates(), and a
	 * failure for the same key waits too (RATES_RETRY_TRANSIENT: a day for a
	 * rejected key, an hour otherwise), so a bad key or an outage does not cost a
	 * request, and up to a 15-second wait, on every sync of every provider.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	private function maybe_fetch_exchange_rates(): void {
		$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		if ( empty( $settings['multi_currency_detected'] ) || empty( $settings['freecurrencyapi_key'] ) ) {
			return;
		}
		$key = (string) $settings['freecurrencyapi_key'];
		if ( get_transient( self::RATES_RETRY_TRANSIENT ) === md5( $key ) ) {
			return;
		}
		$this->note_rates_result(
			$key,
			$this->fetch_exchange_rates( (string) ( $settings['majority_currency'] ?? '' ), $key )
		);
	}

	/**
	 * Fetch exchange rates now, skipping the one-day cache and the failure wait,
	 * and report whether it worked. Used when the owner saves a new
	 * exchange-rate API key, so a key the service rejects is reported in the
	 * save message.
	 *
	 * @since 1.3.0
	 * @return true|WP_Error True when fresh rates were stored; otherwise a
	 *                       WP_Error whose message the owner can read.
	 */
	public function refresh_exchange_rates() {
		$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		$key      = (string) ( $settings['freecurrencyapi_key'] ?? '' );
		$result   = $this->fetch_exchange_rates( (string) ( $settings['majority_currency'] ?? '' ), $key, true );
		$this->note_rates_result( $key, $result );
		return $result;
	}

	/**
	 * Remember a failed fetch for this key (a day for a rejected key, an hour
	 * for any other failure), or forget an earlier failure once a fetch works.
	 *
	 * @since 1.3.0
	 * @param string        $key    The stored (encrypted) API key the fetch used.
	 * @param true|WP_Error $result fetch_exchange_rates()'s result.
	 * @return void
	 */
	private function note_rates_result( string $key, $result ): void {
		if ( is_wp_error( $result ) ) {
			$wait = ( self::RATES_ERROR_KEY_REJECTED === $result->get_error_code() ) ? DAY_IN_SECONDS : HOUR_IN_SECONDS;
			set_transient( self::RATES_RETRY_TRANSIENT, md5( $key ), $wait );
			return;
		}
		delete_transient( self::RATES_RETRY_TRANSIENT );
	}

	/**
	 * Fetch latest exchange rates from freecurrencyapi.com and cache them.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Returns true or a WP_Error, and takes $skip_cache.
	 * @param string $base_currency Majority currency code (uppercase).
	 * @param string $api_key       freecurrencyapi.com API key (encrypted at rest).
	 * @param bool   $skip_cache    Fetch even when rates for this base are under a day old.
	 * @return true|WP_Error True when rates are stored and fresh; otherwise why not.
	 */
	private function fetch_exchange_rates( string $base_currency, string $api_key, bool $skip_cache = false ) {
		$decrypted = sadanalytics()->encryption->decrypt( $api_key );
		if ( ! is_wp_error( $decrypted ) && '' !== $decrypted ) {
			$api_key = $decrypted;
		}

		if ( ! preg_match( '/^[A-Z]{3}$/', $base_currency ) || '' === $api_key ) {
			return new WP_Error( 'sadanalytics_rates_not_configured', __( 'No exchange-rate API key or majority currency is set.', 'sad-subscription-analytics' ) );
		}

		// 24-hour TTL on cached rates. Same-day repeat syncs reuse the cached set
		// rather than hitting the API again. freecurrencyapi rates only refresh
		// once per day on their end, so sub-daily refresh has no value.
		$cached = get_option( SadAnalytics_Core::OPTION_EXCHANGE_RATES );
		if ( ! $skip_cache
			&& is_array( $cached )
			&& ! empty( $cached['updated_at'] )
			&& ( isset( $cached['base'] ) ? $cached['base'] : '' ) === $base_currency
			&& ( time() - strtotime( $cached['updated_at'] . ' UTC' ) ) < DAY_IN_SECONDS
		) {
			return true;
		}

		// API key is sent via header, not in the URL, to keep it out of server logs.
		$url = add_query_arg(
			array( 'base_currency' => $base_currency ),
			'https://api.freecurrencyapi.com/v1/latest'
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array( 'apikey' => $api_key ),
			)
		);

		if ( is_wp_error( $response ) ) {
			sadanalytics_debug_log( 'Exchange-rate fetch failed: ' . $response->get_error_message() );
			return new WP_Error( 'sadanalytics_rates_unreachable', __( 'The exchange-rate service could not be reached.', 'sad-subscription-analytics' ) );
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			sadanalytics_debug_log( sprintf( 'Exchange-rate API returned HTTP %d.', $status_code ) );
			if ( 401 === $status_code || 403 === $status_code ) {
				return new WP_Error( self::RATES_ERROR_KEY_REJECTED, __( 'The exchange-rate service rejected the API key.', 'sad-subscription-analytics' ) );
			}
			return new WP_Error(
				'sadanalytics_rates_http',
				/* translators: %d: HTTP status code */
				sprintf( __( 'The exchange-rate service returned HTTP %d.', 'sad-subscription-analytics' ), $status_code )
			);
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( ! is_array( $data ) || empty( $data['data'] ) || ! is_array( $data['data'] ) ) {
			sadanalytics_debug_log( 'Exchange-rate API returned unexpected payload.' );
			return new WP_Error( 'sadanalytics_rates_bad_payload', __( 'The exchange-rate service returned an unexpected response.', 'sad-subscription-analytics' ) );
		}

		// 2-arg update_option (no explicit autoload arg): this fires roughly
		// daily (the TTL check above), so forcing autoload=false here would
		// silently undo the one-time upgrade flip in
		// SadAnalytics_Activator::flip_hot_options_autoload() (audit B1.4) on the very
		// next refresh. 2-arg preserves whatever autoload the row already has.
		update_option( SadAnalytics_Core::OPTION_EXCHANGE_RATES, array(
			'rates'      => $data['data'],
			'base'       => $base_currency,
			'updated_at' => sadanalytics_now_utc(),
		) );
		return true;
	}
}
