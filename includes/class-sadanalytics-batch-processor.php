<?php
/**
 * Abstract batch processor base class.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Batch_Processor
 *
 * Abstract base for all sync batch steps.
 * Provides time/memory guards, cursor persistence, retry with exponential backoff,
 * and status transitions. Concrete subclasses implement process_batch() and
 * get_action_hook(); they may also override on_complete() to chain to the next step.
 *
 * Shared hosting resilience:
 * - Execution is time-aware: each item loop checks is_time_safe() and is_memory_safe(),
 *   stopping and rescheduling cleanly before PHP's hard timeout fires.
 * - Batch size is a hard ceiling (sadanalytics_sync_batch_size filter, default 100) that complements
 *   the time guard — the time guard is the primary throttle on slow servers.
 */
abstract class SadAnalytics_Batch_Processor {

	use SadAnalytics_Execution_Budget;

	/**
	 * Action Scheduler group used for every batch step the plugin schedules.
	 * Centralised so a single change adjusts the group label everywhere.
	 *
	 * @since 1.0.0
	 */
	const AS_GROUP = 'sadanalytics-sync';

	/**
	 * Pipeline step name. Concrete subclasses override with their own step string
	 * (e.g. 'customers'); the base default ensures late-static-binding is safe
	 * without a defined() guard in step_name().
	 *
	 * @since 1.2.1
	 */
	const STEP = '';

	/**
	 * Cached provider instance for the duration of this AS action.
	 * Populated by resolve_provider() on first call per request.
	 *
	 * @var SadAnalytics_Provider_Interface|null
	 */
	protected $cached_provider = null;

	/**
	 * Provider ID for which $cached_provider was resolved.
	 *
	 * @var int
	 */
	protected $cached_provider_id = 0;

	// -------------------------------------------------------------------------
	// Abstract methods — implemented by each concrete sync class
	// -------------------------------------------------------------------------

	/**
	 * Return the Action Scheduler hook name for this batch step.
	 *
	 * e.g. 'sadanalytics_sync_customers_batch'
	 *
	 * @since 1.0.0
	 * @return string
	 */
	abstract protected function get_action_hook(): string;

	/**
	 * Process one page of data and return pagination state.
	 *
	 * Implementations MUST call is_time_safe() and is_memory_safe() inside
	 * their item loop and break early when either returns false, returning
	 * has_more = true with the cursor of the last successfully processed item.
	 *
	 * @since 1.0.0
	 * @param array $params {
	 *     @type int         $job_id        Sync job row ID.
	 *     @type int         $provider_id   Provider row ID from wp_sadanalytics_providers.
	 *     @type string|null $cursor        Opaque pagination cursor from a prior run.
	 *     @type int         $created_after Unix timestamp lower bound (0 = no limit).
	 * }
	 * @return array {
	 *     @type string|null $cursor   Cursor for the next page, or null when exhausted.
	 *     @type bool        $has_more True when another page exists or early exit triggered.
	 *     @type int         $count    Items successfully processed in this call.
	 * }
	 */
	abstract protected function process_batch( array $params ): array;

	// -------------------------------------------------------------------------
	// Public entry point — called by Action Scheduler
	// -------------------------------------------------------------------------

	/**
	 * Execute one batch page for the given job.
	 *
	 * This method is the fixed algorithm. It must not be overridden.
	 *
	 * Algorithm:
	 *  1. Load job; bail if terminal or cancelled.
	 *  2. Set status → running; initialise time/memory guards.
	 *  3. Call process_batch().
	 *  4. Persist cursor; increment progress counters.
	 *  5a. has_more = true  → reschedule same action immediately.
	 *  5b. has_more = false → call on_complete() to hand off or finish.
	 *  6. On exception     → increment error_count; exponential backoff retry.
	 *                         After max_retries → status = failed.
	 *
	 * @since 1.0.0
	 * @param int   $job_id Job row ID.
	 * @param array $params Forwarded to process_batch().
	 * @return void
	 */
	final public function run( int $job_id, array $params ): void {
		$job = SadAnalytics_Sync_Job::find( $job_id );

		if ( ! $job ) {
			return;
		}

		if ( in_array( $job['status'], array( SadAnalytics_Sync_Job::STATUS_CANCELLED, SadAnalytics_Sync_Job::STATUS_FAILED, SadAnalytics_Sync_Job::STATUS_COMPLETED ), true ) ) {
			return;
		}

		// Stage 2.3 — outer Throwable guard: capture any error from the step body
		// (including the pending→running transition) and re-throw so Action
		// Scheduler's retry/backoff still fires. The two early-return guards above
		// stay OUTSIDE this try intentionally.
		try {
			if ( ! $this->claim_running( $job_id, $job ) ) {
				return;
			}

			$this->begin_budget();

			try {
				$result = $this->process_batch( $params );
				self::clear_reconnect_required( $params );

				SadAnalytics_Sync_Job::save_cursor( $job_id, $result['cursor'] );
				SadAnalytics_Sync_Job::increment_progress( $job_id, (int) $result['count'] );

				if ( $result['has_more'] ) {
					$next_params           = $params;
					$next_params['cursor'] = $result['cursor'];
					$this->write_step_pointer( $job_id, $params, true, $result['cursor'] );
					$this->schedule_next( $job_id, $next_params );
				} else {
					SadAnalytics_Sync_Job::save_cursor( $job_id, null );
					$this->write_step_pointer( $job_id, $params, false, null );
					$this->on_complete( $job_id, $params );
				}
			} catch ( SadAnalytics_Sync_Fatal_Exception $e ) {
				self::fail_fatally( $job_id, $params, $e );
			} catch ( \Exception $e ) {
				$sanitized_message = sanitize_text_field( $e->getMessage() );
				SadAnalytics_Sync_Job::increment_errors( $job_id, $sanitized_message );

				// Re-fetch to get the updated error_count.
				$job = SadAnalytics_Sync_Job::find( $job_id );

				if ( $job && (int) $job['error_count'] >= (int) $job['max_retries'] ) {
					// I1: fail_job() also clears the durable resume pointer so it does not
					// leak on the AS path, and fires sadanalytics_sync_failed.
					SadAnalytics_Sync_Reconciler::fail_job( $job_id, (int) ( isset( $params['provider_id'] ) ? $params['provider_id'] : 0 ), $sanitized_message );
				} else {
					// Exponential backoff: 60 s × 2^(error_count − 1).
					$error_count = $job ? (int) $job['error_count'] : 1;
					$delay       = 60 * (int) pow( 2, max( 0, $error_count - 1 ) );
					$this->schedule_next( $job_id, $params, $delay );
				}
			}
		} catch ( \Throwable $e ) {
			if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
				SadAnalytics_Error_Handler::capture( $e, array( 'context' => 'sync_batch', 'job_id' => $job_id, 'step' => static::class ) );
			}
			throw $e; // Let Action Scheduler retry/backoff handle the failure.
		}
	}

	// -------------------------------------------------------------------------
	// Helpers shared by run() and run_inline()
	// -------------------------------------------------------------------------

	/**
	 * Fail a job on a fatal provider error (auth, permission or invalid request),
	 * on either path. An auth or permission failure also flags the provider for a
	 * reconnect; an invalid request does not, because reconnecting cannot fix it.
	 * The flag is set before SadAnalytics_Sync_Reconciler::fail_job() fires
	 * sadanalytics_sync_failed, so the hook's listeners see it.
	 *
	 * @since 1.3.0 Extracted from run() so run_inline() handles it the same way.
	 * @param int                      $job_id Job id.
	 * @param array                    $params Batch params (provider_id read).
	 * @param SadAnalytics_Sync_Fatal_Exception $e      The fatal error.
	 * @return string The sanitized message written to the job.
	 */
	private static function fail_fatally( int $job_id, array $params, SadAnalytics_Sync_Fatal_Exception $e ): string {
		$sanitized_message = sanitize_text_field( $e->getMessage() );
		$provider_id       = (int) ( isset( $params['provider_id'] ) ? $params['provider_id'] : 0 );
		if ( $e->needs_reconnect() ) {
			update_option( SadAnalytics_Core::OPTION_PROVIDER_RECONNECT_REQUIRED, $provider_id );
		}
		// I1: fail_job() also clears the durable resume pointer so it does not leak.
		SadAnalytics_Sync_Reconciler::fail_job( $job_id, $provider_id, $sanitized_message );
		return $sanitized_message;
	}

	/**
	 * A fetch step that succeeded suggests the provider's credentials work
	 * again, so a "reconnect required" flag an earlier fatal failure raised for
	 * THIS provider is cleared; a later fatal step sets it again. (A step can
	 * succeed without calling the provider at all, when no key is stored.)
	 * Another provider's flag is left alone; the option holds one provider id,
	 * so a newer flag can replace an older provider's. The flag used to be
	 * cleared only by a manual reconnect or disconnect.
	 *
	 * @since 1.3.0
	 * @param array $params Batch params (provider_id read).
	 * @return void
	 */
	private static function clear_reconnect_required( array $params ): void {
		$provider_id = (int) ( isset( $params['provider_id'] ) ? $params['provider_id'] : 0 );
		if ( $provider_id > 0 && (int) get_option( SadAnalytics_Core::OPTION_PROVIDER_RECONNECT_REQUIRED ) === $provider_id ) {
			delete_option( SadAnalytics_Core::OPTION_PROVIDER_RECONNECT_REQUIRED );
		}
	}

	/**
	 * Atomically claim a pending job as running. No-op if already running.
	 * Extracted so both run() (AS path) and run_inline() share one CAS.
	 *
	 * Returns false when the caller should abort (job cancelled or disappeared
	 * under us). Returns true when it is safe to proceed with process_batch().
	 * Throws \RuntimeException on a DB-level failure so the outer try/catch
	 * in run() re-throws it to Action Scheduler for retry/backoff.
	 *
	 * Accepts an optional already-loaded $job row (audit B5.2) so a caller that
	 * just fetched the job (run() does, immediately above) does not pay for a
	 * second identical SELECT a few lines later. This is safe ONLY because the
	 * happy-path branch below re-validates via the atomic conditional UPDATE
	 * (not the passed-in PHP array), and the CONTENTION branch (the UPDATE
	 * matching zero rows) always performs a fresh SELECT regardless of whether
	 * $job was pre-loaded — a stale pre-loaded array can therefore never cause
	 * an incorrect proceed/abort decision, only skip a redundant fetch on the
	 * common case. When $job is null, OR is missing the 'status' key (e.g. a
	 * caller ever passes a partial row shape), a fresh find() is performed —
	 * the pre-load is trusted only when it demonstrably carries the field this
	 * method reads. run_inline()'s call site has no pre-loaded row to share, so
	 * its behaviour is unchanged: one SELECT.
	 *
	 * @since 1.2.1
	 * @param int        $job_id Job id.
	 * @param array|null $job    Pre-loaded job row (as returned by find()), or null
	 *                           to fetch it here.
	 * @return bool True to proceed; false to abort without error.
	 */
	protected function claim_running( int $job_id, ?array $job = null ): bool {
		if ( null === $job || ! isset( $job['status'] ) ) {
			$job = SadAnalytics_Sync_Job::find( $job_id );
		}
		if ( ! $job ) {
			return false;
		}
		// Transition pending → running atomically. The conditional UPDATE only
		// matches when status is still pending; if cancel_sync() ran between the
		// find() above and this query, the UPDATE matches zero rows and we bail
		// without overwriting the cancellation. Already-running rows (a prior
		// batch on the same job) match zero rows too — we proceed in that case.
		if ( SadAnalytics_Sync_Job::STATUS_PENDING === $job['status'] ) {
			global $wpdb;
			$now     = sadanalytics_now_utc();
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name comes from SadAnalytics_DB_Helper::table(); every value is a $wpdb->prepare() placeholder.
			$updated = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				"UPDATE " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 SET status = %s,
				     started_at = CASE WHEN started_at IS NULL THEN %s ELSE started_at END,
				     updated_at = %s
				 WHERE id = %d AND status = %s",
				SadAnalytics_Sync_Job::STATUS_RUNNING,
				$now,
				$now,
				$job_id,
				SadAnalytics_Sync_Job::STATUS_PENDING
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

			if ( false === $updated ) {
				throw new \RuntimeException(
					sprintf( 'SadAnalytics: DB error transitioning job %d from pending to running.', (int) $job_id )
				);
			}

			if ( 0 === (int) $updated ) {
				// Status changed under us — likely cancelled. Re-read and bail
				// unless someone moved it to running concurrently.
				$current = SadAnalytics_Sync_Job::find( $job_id );
				if ( ! $current || SadAnalytics_Sync_Job::STATUS_RUNNING !== $current['status'] ) {
					return false;
				}
			}
		}
		return true;
	}

	// -------------------------------------------------------------------------
	// Inline runner — no AS chaining, structured result
	// -------------------------------------------------------------------------

	/**
	 * Run ONE page inline and return a structured result. Unlike run(), this does
	 * NOT swallow-and-reschedule and does NOT chain the next AS action — the
	 * reconciler owns next-step + failure decisions from the returned result.
	 * The exception is a fatal provider error (SadAnalytics_Sync_Fatal_Exception: an
	 * auth, permission or invalid-request error), which fails the job here
	 * exactly as run() does and comes back with fatal = true, so the reconciler
	 * does not retry it.
	 *
	 * @since 1.2.1
	 * @since 1.3.0 Fails the job on a fatal provider error; returns 'fatal'.
	 * @param int   $job_id Job id.
	 * @param array $params { job_id, provider_id, cursor, created_after, type }.
	 * @return array { ok:bool, error:string, fatal?:bool }
	 */
	final public function run_inline( int $job_id, array $params ): array {
		try {
			if ( ! $this->claim_running( $job_id ) ) {
				return array( 'ok' => false, 'error' => 'The sync was cancelled or taken over by another run.' );
			}
			// Initialise the wall-clock + memory budget for this inline page, exactly
			// as run() does after claiming. Without it $this->deadline stays at its
			// 0.0 default, is_time_safe() is false on the first mid-page check, and
			// every fetch step commits only ONE record per call — which makes the
			// self-healing sync crawl one item per heartbeat on hosts where Action
			// Scheduler's loopback never fires.
			$this->begin_budget();
			SadAnalytics_Sync_Job::touch( $job_id );
			$result = $this->process_batch( $params );
			self::clear_reconnect_required( $params );
			$cursor = isset( $result['cursor'] ) ? $result['cursor'] : null;
			$more   = ! empty( $result['has_more'] );
			SadAnalytics_Sync_Job::save_cursor( $job_id, $more ? $cursor : null );
			if ( isset( $result['count'] ) && (int) $result['count'] > 0 ) {
				SadAnalytics_Sync_Job::increment_progress( $job_id, (int) $result['count'] );
			}
			// I2: when the step is exhausted inline, advance completed_steps so
			// overall_progress moves (on_complete() is skipped on the inline path).
			// Double-count is not possible: write_step_pointer() below advances the
			// pointer to the next step, so any stale AS action for this step is
			// rejected by the dispatch_*_batch() params_match guard before reaching
			// run() and on_complete(), meaning this increment fires exactly once.
			if ( ! $more ) {
				SadAnalytics_Sync_Job::increment_completed_step( $job_id );
			}
			$this->write_step_pointer( $job_id, $params, $more, $cursor );
			return array( 'ok' => true, 'error' => '' );
		} catch ( SadAnalytics_Sync_Fatal_Exception $e ) {
			// An auth, permission or invalid-request error: retrying cannot help, so
			// fail now, as run() does. 'fatal' tells the reconciler not to retry it.
			return array( 'ok' => false, 'fatal' => true, 'error' => self::fail_fatally( $job_id, $params, $e ) );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
				SadAnalytics_Error_Handler::capture_message( 'sync_run_inline_failed: ' . $e->getMessage(), array( 'job_id' => $job_id ) );
			}
			return array( 'ok' => false, 'error' => $e->getMessage() );
		}
	}

	// -------------------------------------------------------------------------
	// Extension point — override in subclasses to chain to the next step
	// -------------------------------------------------------------------------

	/**
	 * Called when all pages of the terminal batch step (SadAnalytics_Sync_Invoices) have
	 * been processed. Hands off to the async post-sync pipeline by moving the job
	 * from 'running' to 'processing' and firing sadanalytics_sync_fetch_completed.
	 *
	 * Non-terminal steps (customers, subscriptions, payments) override this method
	 * to chain to the next fetch step via chain_to() — they never reach this base.
	 *
	 * @since 1.0.0
	 * @param int   $job_id Job row ID.
	 * @param array $params Params active when this step finished.
	 * @return void
	 */
	protected function on_complete( int $job_id, array $params ): void {
		SadAnalytics_Sync_Job::increment_completed_step( $job_id );

		// Fetch is done. Hand off to the async derived pipeline: move to
		// 'processing' ONLY if still running (a cancel mid-flight wins).
		$moved = SadAnalytics_Sync_Job::transition( $job_id, SadAnalytics_Sync_Job::STATUS_RUNNING, SadAnalytics_Sync_Job::STATUS_PROCESSING );
		if ( ! $moved ) {
			return; // Cancelled/altered under us — do not start post-sync.
		}

		$provider_id = isset( $params['provider_id'] ) ? (int) $params['provider_id'] : 0;

		/**
		 * Fires when all FETCH batch steps finish (data is in the DB). The
		 * post-sync orchestrator hooks here to run derived calculations. The
		 * job is in 'processing'; sadanalytics_sync_completed fires later, at true end.
		 *
		 * @since 1.1.0
		 * @since 1.2.33 First argument reshaped from int $job_id to an assoc array.
		 * @param array $payload {
		 *     @type int $job_id The job ID (now 'processing').
		 * }
		 * @param int   $provider_id The provider row ID.
		 */
		do_action(
			'sadanalytics_sync_fetch_completed',
			array( 'job_id' => $job_id ),
			$provider_id
		);
	}

	// -------------------------------------------------------------------------
	// Resume pointer helpers
	// -------------------------------------------------------------------------

	/**
	 * Pipeline step name for the resume pointer. Concrete subclasses override
	 * `const STEP`; late static binding returns their value. The base constant
	 * is '' so the base-class return is safe without a defined() guard.
	 *
	 * @since 1.2.1
	 * @return string
	 */
	protected function step_name(): string {
		return static::STEP;
	}

	/**
	 * Persist the durable resume pointer for the reconciler. Shared by the AS run()
	 * path and the inline run_inline() path so the two cannot drift. cursor mirrors
	 * SadAnalytics_Sync_Job::save_cursor (kept so a resume reads one cheap option).
	 *
	 * @since 1.2.1
	 * @param int         $job_id   Job id.
	 * @param array       $params   Batch params { provider_id, created_after, type, ... }.
	 * @param bool        $has_more Whether this step has more pages.
	 * @param string|null $cursor   Cursor of the last processed page (when $has_more).
	 * @return void
	 */
	protected function write_step_pointer( int $job_id, array $params, bool $has_more, ?string $cursor ): void {
		$step = $has_more ? $this->step_name() : SadAnalytics_Sync_Reconciler::next_step( $this->step_name() );
		if ( null === $step || '' === $step ) {
			return;
		}
		SadAnalytics_Sync_Reconciler::write_pointer(
			(int) ( isset( $params['provider_id'] ) ? $params['provider_id'] : 0 ),
			array(
				'job_id'        => $job_id,
				'provider_id'   => (int) ( isset( $params['provider_id'] ) ? $params['provider_id'] : 0 ),
				'step'          => $step,
				'cursor'        => $has_more ? $cursor : null,
				'created_after' => (int) ( isset( $params['created_after'] ) ? $params['created_after'] : 0 ),
				'type'          => (string) ( isset( $params['type'] ) ? $params['type'] : SadAnalytics_Sync_Job::TYPE_FULL ),
				'fail_count'    => 0,
			)
		);
	}

	// -------------------------------------------------------------------------
	// Provider resolution — shared across all sync steps
	// -------------------------------------------------------------------------

	/**
	 * Resolve a provider instance with credentials for the given DB row ID.
	 *
	 * Cached for the lifetime of this PHP request (one AS action = one request),
	 * so pagination loops never repeat the lookup. Delegates the id→instance
	 * resolution to SadAnalytics_Provider_Manager::get_provider_instance() which uses
	 * the already-populated active-providers cache (no DB query on the hot path).
	 *
	 * @since 1.0.0
	 * @param int $provider_id Row ID from wp_sadanalytics_providers.
	 * @return SadAnalytics_Provider_Interface|null
	 */
	protected function resolve_provider( int $provider_id ): ?SadAnalytics_Provider_Interface {
		if ( $this->cached_provider_id === $provider_id && null !== $this->cached_provider ) {
			return $this->cached_provider;
		}

		$instance = sadanalytics()->provider_manager->get_provider_instance( $provider_id );
		if ( $instance ) {
			$this->cached_provider_id = $provider_id;
			$this->cached_provider    = $instance;
		}
		return $instance;
	}

	/**
	 * Backfill customers from a page of normalized records, then strip the transient
	 * `customer` sub-array so the per-record blob doesn't ride through the batch.
	 *
	 * Records carry a `customer` array only when the provider expanded the customer
	 * object; upserting those first lets the subsequent record upsert resolve
	 * customer_id instead of orphaning to 0 (customers created before the
	 * customer-sync window are otherwise never synced). Shared by the subscription
	 * and payment sync so the harvest-then-strip contract lives in one place.
	 *
	 * @since 1.0.0
	 * @param int                            $provider_id Provider row id.
	 * @param array<int,array<string,mixed>> $records     Normalized records (modified in place).
	 * @return void
	 */
	protected function backfill_customers( int $provider_id, array &$records ): void {
		SadAnalytics_Model_Customer::upsert_from_records( $provider_id, $records );
		foreach ( $records as &$record ) {
			unset( $record['customer'] );
		}
		unset( $record );
	}

	// -------------------------------------------------------------------------
	// Schedule helper
	// -------------------------------------------------------------------------

	/**
	 * Schedule the next Action Scheduler action for this batch step.
	 *
	 * Args are wrapped in an outer array so the AS handler receives the full
	 * params map as a single argument (standard AS arg-passing pattern).
	 *
	 * @since 1.0.0
	 * @param int   $job_id Job row ID.
	 * @param array $params Params to pass to the next run.
	 * @param int   $delay  Seconds from now. 0 = run immediately.
	 * @return void
	 */
	protected function schedule_next( int $job_id, array $params, int $delay = 0 ): void {
		$action_id = as_schedule_single_action(
			time() + $delay,
			$this->get_action_hook(),
			array( $params ),
			self::AS_GROUP
		);

		if ( 0 === (int) $action_id ) {
			sadanalytics_debug_log( sprintf( 'as_schedule_single_action returned 0 for job %d, hook %s — next batch may be lost.', $job_id, $this->get_action_hook() ) );
		}
	}

	// -------------------------------------------------------------------------
	// Configuration helpers
	// -------------------------------------------------------------------------

	/**
	 * Maximum records to fetch per batch page.
	 *
	 * The time guard is the primary throttle on slow servers; this is a hard
	 * upper bound on record count per page.
	 *
	 * @since 1.0.0
	 * @return int
	 */
	protected function get_batch_size(): int {
		/**
		 * Filters the maximum number of records fetched per batch page.
		 *
		 * Lower this on shared hosting with tight resource limits. The time-aware
		 * guard in SadAnalytics_Batch_Processor::run() handles slow servers automatically;
		 * this filter is useful when you need to cap memory per page explicitly.
		 *
		 * @since 1.0.0
		 * @param int $size Default batch size.
		 */
		return (int) apply_filters( 'sadanalytics_sync_batch_size', 100 );
	}

	/**
	 * Schedule a follow-on batch step with the standard payload shape.
	 *
	 * Centralises the chain pattern used by every non-terminal sync step
	 * (customers → subscriptions → payments → invoices).
	 *
	 * @since 1.0.0
	 * @param string $next_hook   Action Scheduler hook for the next step (e.g. SadAnalytics_Sync_Subscriptions::HOOK).
	 * @param int    $job_id      Sync job ID.
	 * @param array  $params      Current params (provider_id, created_after, and type carried forward).
	 * @return void
	 */
	protected function chain_to( string $next_hook, int $job_id, array $params ): void {
		$next_params = array(
			'job_id'        => $job_id,
			'provider_id'   => isset( $params['provider_id'] ) ? $params['provider_id'] : 0,
			'cursor'        => null,
			'created_after' => isset( $params['created_after'] ) ? $params['created_after'] : 0,
			'type'          => isset( $params['type'] ) ? $params['type'] : SadAnalytics_Sync_Job::TYPE_FULL,
		);

		$action_id = as_schedule_single_action( time(), $next_hook, array( $next_params ), self::AS_GROUP );
		if ( 0 === (int) $action_id ) {
			sadanalytics_debug_log( sprintf( 'Failed to schedule next batch (%s) for job %d.', $next_hook, $job_id ) );
		}
	}
}
