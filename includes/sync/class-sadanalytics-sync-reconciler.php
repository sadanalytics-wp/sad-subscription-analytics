<?php
/**
 * Self-healing sync reconciler.
 *
 * Holds the durable resume pointer for the self-healing async sync mechanism
 * and provides pure helper methods used by the advance/tick pipeline.
 *
 * Fully implemented: constants, pure helpers, the option-backed pointer
 * read/write/clear methods, the lock, and advance().
 *
 * @package SAD_Subscription_Analytics
 * @since   1.2.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Sync_Reconciler
 *
 * @since 1.2.1
 */
class SadAnalytics_Sync_Reconciler {

	// -------------------------------------------------------------------------
	// Options / lock.
	// -------------------------------------------------------------------------

	/**
	 * Option key for the durable resume pointer (non-autoloaded; written
	 * frequently during a sync so must not thrash alloptions).
	 *
	 * @since 1.2.1
	 * @var string
	 */
	const OPTION_RESUME = 'sadanalytics_sync_resume';

	/**
	 * Autoloaded flag set while a sync is active; the cheap idle gate.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	const OPTION_ACTIVE = 'sadanalytics_sync_active';

	/**
	 * Transient key used as the advance-lock mutex.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	const LOCK_KEY = 'sadanalytics_sync_advance_lock';

	/**
	 * Lock TTL in seconds. Chosen to exceed the longest expected chunk run.
	 *
	 * @since 1.2.1
	 * @var int
	 */
	const LOCK_TTL = 60;

	// -------------------------------------------------------------------------
	// Time budgets (seconds).
	// -------------------------------------------------------------------------

	/**
	 * Time budget (seconds) for a single tick/cron callback.
	 *
	 * @since 1.2.1
	 * @var int
	 */
	const TICK_BUDGET = 20;

	// -------------------------------------------------------------------------
	// Cron tick.
	// -------------------------------------------------------------------------

	/**
	 * WordPress cron hook name for the reconciler tick.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	const TICK_HOOK = 'sadanalytics_sync_tick';

	/**
	 * WordPress cron schedule name for the reconciler tick.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	const TICK_SCHEDULE = 'sadanalytics_every_minute';

	// -------------------------------------------------------------------------
	// Step failure gate.
	// -------------------------------------------------------------------------

	/**
	 * Maximum consecutive step failures before the sync is failed.
	 *
	 * @since 1.2.1
	 * @var int
	 */
	const MAX_STEP_FAILURES = 5;

	/**
	 * Seconds to wait before retrying a step after its first failure; each
	 * further consecutive failure doubles it, up to RETRY_MAX_SECONDS.
	 *
	 * @since 1.3.0
	 * @var int
	 */
	const RETRY_BASE_SECONDS = 5;

	/**
	 * Longest wait before retrying a failed step.
	 *
	 * @since 1.3.0
	 * @var int
	 */
	const RETRY_MAX_SECONDS = 60;

	// -------------------------------------------------------------------------
	// Step name constants.
	// -------------------------------------------------------------------------

	/**
	 * Step identifier for the customers fetch.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	const STEP_CUSTOMERS = 'customers';

	/**
	 * Step identifier for the subscriptions fetch.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	const STEP_SUBSCRIPTIONS = 'subscriptions';

	/**
	 * Step identifier for the payments fetch.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	const STEP_PAYMENTS = 'payments';

	/**
	 * Step identifier for the invoices fetch.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	const STEP_INVOICES = 'invoices';

	/**
	 * Step identifier for the post-sync derived-work stage.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	const STEP_POST_SYNC = 'post_sync';

	/**
	 * Ordered list of fetch steps (customers → invoices).
	 *
	 * Built from the reconciler's own STEP_* constants to keep the pure-test
	 * harness isolated from loading the sync step classes.
	 *
	 * @since 1.2.1
	 * @var string[]
	 */
	const FETCH_STEPS = array(
		self::STEP_CUSTOMERS,
		self::STEP_SUBSCRIPTIONS,
		self::STEP_PAYMENTS,
		self::STEP_INVOICES,
	);

	// =========================================================================
	// Pure helper methods (no DB, no WP functions).
	// =========================================================================

	/**
	 * Return the step that follows $step in the sync pipeline, or null when
	 * $step is the last step (post_sync) or unknown.
	 *
	 * The sequence is:
	 *   customers → subscriptions → payments → invoices → post_sync → (null)
	 *
	 * @since 1.2.1
	 *
	 * @param string $step Current step identifier.
	 * @return string|null Next step identifier, or null when there is no next step.
	 */
	public static function next_step( $step ) {
		$idx = array_search( $step, self::FETCH_STEPS, true );
		if ( false !== $idx ) {
			$next_idx = $idx + 1;
			if ( $next_idx < count( self::FETCH_STEPS ) ) {
				return self::FETCH_STEPS[ $next_idx ];
			}
			// Last fetch step transitions to post_sync.
			return self::STEP_POST_SYNC;
		}
		// post_sync is terminal; anything unknown returns null.
		return null;
	}

	/**
	 * Return true when the fail count has reached the maximum and the sync
	 * should be failed.
	 *
	 * @since 1.2.1
	 *
	 * @param int $fail_count Number of consecutive step failures recorded.
	 * @return bool True when the sync should be marked as failed.
	 */
	public static function should_fail( $fail_count ) {
		return $fail_count >= self::MAX_STEP_FAILURES;
	}

	/**
	 * Seconds to wait before retrying a step that has failed $fail_count times
	 * in a row: RETRY_BASE_SECONDS, doubled per further failure, capped at
	 * RETRY_MAX_SECONDS. With MAX_STEP_FAILURES at 5 the waits used are 5, 10,
	 * 20 and 40 seconds (the fifth failure ends the sync before any wait), so
	 * the cap only matters if that limit is raised.
	 *
	 * @since 1.3.0
	 *
	 * @param int $fail_count Consecutive failures so far (1 or more).
	 * @return int Seconds.
	 */
	public static function retry_delay( $fail_count ) {
		$doublings = max( 0, (int) $fail_count - 1 );
		return (int) min( self::RETRY_MAX_SECONDS, self::RETRY_BASE_SECONDS * ( 2 ** $doublings ) );
	}

	/**
	 * Whether a pointer's failed step is still inside its wait at $now.
	 *
	 * @since 1.3.0
	 *
	 * @param array $pointer Resume pointer.
	 * @param int   $now     Unix time.
	 * @return bool
	 */
	public static function is_waiting( array $pointer, $now ) {
		return isset( $pointer['retry_at'] ) && (int) $now < (int) $pointer['retry_at'];
	}

	/**
	 * Return true when an AS action's $action_params still match the current
	 * resume pointer's job + step + cursor (i.e. the action is still the live
	 * driver and has not been superseded).
	 *
	 * Returns false when $pointer is not an array (no pointer stored yet or
	 * already cleared).
	 *
	 * @since 1.2.1
	 *
	 * @param array      $action_params Params from the dispatched AS action
	 *                                  (must contain 'job_id' and 'cursor').
	 * @param array|null $pointer       Current resume pointer, or null.
	 * @param string     $step          Expected step name.
	 * @return bool
	 */
	public static function params_match( array $action_params, $pointer, $step ) {
		if ( ! is_array( $pointer ) ) {
			return false;
		}
		return (int) $action_params['job_id'] === (int) $pointer['job_id']
			&& $step === $pointer['step']
			&& $action_params['cursor'] === $pointer['cursor'];
	}

	// =========================================================================
	// Durable resume pointer (DB / WP option).
	// =========================================================================

	/**
	 * Read the resume pointer for $provider_id from the non-autoloaded
	 * sadanalytics_sync_resume option, or return null when none is stored.
	 *
	 * Pointer shape: {
	 *   job_id:int, provider_id:int, step:string, cursor:?string,
	 *   created_after:int, type:string, fail_count:int, retry_at?:int
	 * }
	 * retry_at (1.3.0) is set only after a failed fetch step: advance() leaves
	 * the step alone until then. A successful step writes a fresh pointer
	 * without it.
	 *
	 * @since 1.2.1
	 *
	 * @param int $provider_id Provider row ID.
	 * @return array|null Pointer array, or null when absent.
	 */
	public static function read_pointer( $provider_id ) {
		$all = get_option( self::OPTION_RESUME, array() );
		$key = (int) $provider_id;
		return ( is_array( $all ) && isset( $all[ $key ] ) && is_array( $all[ $key ] ) ) ? $all[ $key ] : null;
	}

	/**
	 * Persist the resume pointer for $provider_id.
	 *
	 * Written to the non-autoloaded OPTION_RESUME option so that frequent
	 * mid-sync writes do not thrash the alloptions cache.
	 *
	 * `cursor` deliberately mirrors SadAnalytics_Sync_Job::save_cursor() so a resume
	 * can pick up exactly where the last chunk ended with one cheap option read.
	 * `created_after` and `type` are stored (not recomputed) so a resume is
	 * stable even if time() advances or defaults change mid-sync.
	 *
	 * @since 1.2.1
	 *
	 * @param int   $provider_id Provider row ID.
	 * @param array $pointer     Pointer array matching the canonical shape.
	 * @return void
	 */
	public static function write_pointer( $provider_id, array $pointer ) {
		$all = get_option( self::OPTION_RESUME, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$all[ (int) $provider_id ] = $pointer;
		update_option( self::OPTION_RESUME, $all, false );
	}

	/**
	 * Remove the resume pointer for $provider_id.
	 *
	 * When the LAST active pointer is gone the cheap autoloaded sadanalytics_sync_active
	 * flag is also deleted so idle gates become free (served from alloptions
	 * cache without a dedicated DB query).
	 *
	 * @since 1.2.1
	 *
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	public static function clear_pointer( $provider_id ) {
		$all = get_option( self::OPTION_RESUME, array() );
		if ( ! is_array( $all ) || ! isset( $all[ (int) $provider_id ] ) ) {
			return;
		}
		unset( $all[ (int) $provider_id ] );
		update_option( self::OPTION_RESUME, $all, false );
		// S2: when the LAST active pointer is gone, drop the cheap active flag.
		if ( empty( $all ) ) {
			delete_option( self::OPTION_ACTIVE );
		}
	}

	/**
	 * Cheap idle gate: return true when a sync is currently active.
	 *
	 * Reads the autoloaded sadanalytics_sync_active option which is served from the
	 * alloptions cache on every admin page — effectively free. The flag is set
	 * once in start_sync() and deleted by clear_pointer() when the last pointer
	 * is removed.
	 *
	 * @since 1.2.1
	 *
	 * @return bool True when a sync is active.
	 */
	public static function sync_is_active() {
		return (bool) get_option( self::OPTION_ACTIVE, false );
	}

	// =========================================================================
	// Lock (transient-based mutex).
	// =========================================================================

	/**
	 * Acquire the global advance lock.
	 *
	 * Uses a transient as a mutex so only one worker runs advance() at a time.
	 * Mirrors the pattern used by SadAnalytics_Email_Digest::LOCK_TRANSIENT.
	 *
	 * @since 1.2.1
	 *
	 * @return bool True when the lock was acquired, false when already held.
	 */
	public static function acquire_lock() {
		// Note: the get/set check is not atomic on non-persistent-cache sites
		// (mirrors SadAnalytics_Email_Digest::LOCK_TRANSIENT). The LOCK_TTL (60s) + the
		// inline budget keep the collision window small, and cursor-keyed
		// idempotent upserts make a rare double-page harmless.
		if ( false !== get_transient( self::LOCK_KEY ) ) {
			return false;
		}
		set_transient( self::LOCK_KEY, 1, self::LOCK_TTL );
		return true;
	}

	/**
	 * Release the global advance lock.
	 *
	 * @since 1.2.1
	 *
	 * @return void
	 */
	public static function release_lock() {
		delete_transient( self::LOCK_KEY );
	}

	// =========================================================================
	// Failing a sync (writes the job row and the pointer option, fires a hook).
	// =========================================================================

	/**
	 * Fail a sync job for good: mark it failed, clear its provider's resume
	 * pointer, and fire sadanalytics_sync_failed. The one place a fetch step's failure
	 * ends a sync, shared by SadAnalytics_Batch_Processor's fatal and retry-exhaustion
	 * branches and this class's step-failure cap (advance_fetch()).
	 *
	 * @since 1.3.0
	 *
	 * @param int    $job_id      Job id.
	 * @param int    $provider_id Provider whose resume pointer is cleared.
	 * @param string $message     Sanitized reason, written to the job row.
	 * @return void
	 */
	public static function fail_job( $job_id, $provider_id, $message ) {
		SadAnalytics_Sync_Job::fail( (int) $job_id, (string) $message );
		self::clear_pointer( (int) $provider_id );

		/**
		 * Fires when a sync job fails for good: a fatal provider error, or a
		 * step that kept failing past its retries.
		 *
		 * `message` is the SANITIZED text — the same value written to the
		 * job row by SadAnalytics_Sync_Job::fail() — not the raw exception string.
		 * A provider SDK can put request context into an exception
		 * message, and this hook is a public surface a third party may
		 * log or display.
		 *
		 * @since 1.0.0
		 * @since 1.2.33 Payload reshaped from ( int, string ) to an assoc array.
		 * @since 1.3.0 Also fires when the reconciler's step-failure cap fails a job.
		 * @param array $payload {
		 *     @type int    $job_id  The failed job ID.
		 *     @type string $message The failure message, sanitized.
		 * }
		 */
		do_action( 'sadanalytics_sync_failed', array(
			'job_id'  => (int) $job_id,
			'message' => (string) $message,
		) );
	}

	// =========================================================================
	// advance() — core driver.
	// =========================================================================

	/**
	 * Run one forward page of the active sync, inline, under the global lock.
	 *
	 * Stateless per call: re-reads the durable pointer (which write_step_pointer
	 * just advanced), runs ONE page, and returns. Callers (cron tick / browser)
	 * call it repeatedly; each call re-reads the freshly-advanced pointer.
	 *
	 * @since 1.2.1
	 *
	 * @param string $source poller|cron|as (label only).
	 * @return array { active:bool, worked:bool, job_id?:int } job_id present only when worked=true.
	 */
	public static function advance( $source = '' ) {
		$idle = array( 'active' => false, 'worked' => false );
		// Active but no work done this call: another worker holds the lock, or a
		// failed step is waiting before its retry.
		$busy = array( 'active' => true, 'worked' => false );

		// S2: cheapest possible idle gate — autoloaded option, served from cache.
		if ( ! self::sync_is_active() ) {
			return $idle;
		}

		// Acquire lock FIRST before any DB queries.
		if ( ! self::acquire_lock() ) {
			return $busy; // Another worker holds the lock.
		}

		try {
			$job_id = SadAnalytics_Sync_Job::find_active_any(); // 1 query.
			if ( 0 === $job_id ) {
				delete_option( self::OPTION_ACTIVE ); // self-heal: flag set but nothing active.
				return $idle;
			}

			$job = SadAnalytics_Sync_Job::find( $job_id ); // 1 query -> full row incl. provider_id.
			if ( ! $job ) {
				return $idle;
			}

			$provider_id = (int) $job['provider_id'];
			$pointer     = self::read_pointer( $provider_id );
			if ( null === $pointer ) {
				self::heal_pointerless_job( $job_id, $provider_id );
				return $idle;
			}

			// A failed step waits before its retry; until then there is nothing to do.
			if ( self::is_waiting( $pointer, time() ) ) {
				return $busy;
			}

			if ( self::STEP_POST_SYNC === $pointer['step'] ) {
				self::advance_post_sync( $pointer );
			} else {
				self::advance_fetch( $provider_id, $pointer );
			}

			return array( 'active' => true, 'worked' => true, 'job_id' => $job_id );
		} finally {
			self::release_lock();
		}
	}

	// =========================================================================
	// heal_pointerless_job() — self-heal an active job with no resume pointer.
	// =========================================================================

	/**
	 * Self-heal an active job row that has lost its resume pointer.
	 *
	 * A pointer is only ever removed by clear_pointer(), and only ever
	 * (re)written by start_sync() before the job is even eligible to be
	 * found by find_active_any() — so an active job with no pointer for its
	 * own provider is not a legitimate transient state; it can never
	 * advance again. Left alone, sync_is_active() would keep returning true
	 * forever (nothing else clears OPTION_ACTIVE), so the minute tick and
	 * every heartbeat on a SadAnalytics page would fire no-op advance() calls indefinitely
	 * and run_daily_sync() would skip every future daily sync.
	 *
	 * clear_pointer( $provider_id ) is deliberately NOT called here: it is a
	 * no-op when the provider's key is already absent from OPTION_RESUME
	 * (exactly this case), so it cannot be relied on to drop OPTION_ACTIVE.
	 * The job is failed directly instead — removing it from
	 * find_active_any()'s result set — and OPTION_ACTIVE is cleared only
	 * when no OTHER provider still holds a live pointer, mirroring the
	 * job_id === 0 self-heal branch in advance() above.
	 *
	 * @since 1.2.33
	 *
	 * @param int $job_id      Active job row ID with no matching resume pointer.
	 * @param int $provider_id Provider row ID read from the job row.
	 * @return void
	 */
	private static function heal_pointerless_job( $job_id, $provider_id ) {
		// Shown to the owner as "Sync failed: ...", so a plain cause, not a log tag.
		SadAnalytics_Sync_Job::fail( (int) $job_id, 'The sync lost its place and was stopped.' );
		SadAnalytics_Post_Sync::cancel_pending( (int) $job_id, (int) $provider_id );

		$resume = get_option( self::OPTION_RESUME, array() );
		if ( empty( $resume ) ) {
			delete_option( self::OPTION_ACTIVE );
		}
	}

	// =========================================================================
	// advance_fetch() — run one inline fetch page + result-based failure cap.
	// =========================================================================

	/**
	 * Run one inline fetch page; cap consecutive failures from the RESULT (not a throw).
	 *
	 * @since 1.2.1
	 *
	 * @param int   $provider_id Provider row ID.
	 * @param array $pointer     Resume pointer.
	 * @return void
	 */
	private static function advance_fetch( $provider_id, array $pointer ) {
		$mgr = sadanalytics()->sync_manager;
		if ( ! $mgr ) {
			return; // B4: null-check — sync_manager may not be initialised.
		}

		$params = array(
			'job_id'        => (int) $pointer['job_id'],
			'provider_id'   => (int) $provider_id,
			'cursor'        => $pointer['cursor'],
			'created_after' => (int) $pointer['created_after'],
			'type'          => (string) $pointer['type'],
		);

		$res = $mgr->run_step_inline( (string) $pointer['step'], $params );

		if ( ! empty( $res['ok'] ) ) {
			// run_step_inline already advanced the pointer + reset fail_count to 0.
			return;
		}

		// A fatal provider error (auth, permission or invalid request) already failed
		// the job and cleared the pointer; writing the pointer back would resurrect
		// a failed sync.
		if ( ! empty( $res['fatal'] ) ) {
			return;
		}

		// C3: failure detected from the RESULT, not from a thrown exception.
		$fail = (int) $pointer['fail_count'] + 1;

		if ( self::should_fail( $fail ) ) {
			// Shown as "Sync failed: The customers step kept failing: <cause>.", or
			// without the colon when the step reported no cause.
			$cause  = sanitize_text_field( isset( $res['error'] ) ? (string) $res['error'] : '' );
			$reason = '' === $cause
				? sprintf( 'The %s step kept failing', $pointer['step'] )
				: sprintf( 'The %s step kept failing: %s', $pointer['step'], $cause );
			self::fail_job( (int) $pointer['job_id'], $provider_id, sanitize_text_field( $reason ) );
			return;
		}

		// Wait before the retry. The cron tick loops advance() with no gap and the
		// admin driver calls it again 500 ms after each reply
		// (sadanalytics_sync_foreground_gap_ms), so
		// without this a step's five attempts could all be spent within seconds,
		// and a rate limit that clears in seconds failed the whole sync.
		$pointer['fail_count'] = $fail;
		$pointer['retry_at']   = time() + self::retry_delay( $fail );
		self::write_pointer( $provider_id, $pointer );
	}

	// =========================================================================
	// advance_post_sync()
	// =========================================================================

	/**
	 * Run one step of the post-sync derived-work pipeline INLINE.
	 *
	 * Delegates to SadAnalytics_Post_Sync::run_next_inline(), which drives a single
	 * derived stage (detect -> link -> match -> metrics -> cohorts -> history) with
	 * no Action Scheduler and never throws. When it reports no stages remain (finalized,
	 * or the job is no longer runnable), the resume pointer is dropped so the
	 * reconciler stops ticking this provider.
	 *
	 * @since 1.2.1
	 *
	 * @param array $pointer Resume pointer positioned at STEP_POST_SYNC.
	 * @return void
	 */
	private static function advance_post_sync( array $pointer ) {
		$pid  = (int) $pointer['provider_id'];
		$more = SadAnalytics_Post_Sync::run_next_inline( (int) $pointer['job_id'], $pid );
		if ( ! $more ) {
			self::clear_pointer( $pid ); // Finalized (or unrunnable) — drop the pointer.
		}
	}

	// =========================================================================
	// Heartbeat signal + cron tick.
	// =========================================================================

	/**
	 * WordPress Heartbeat: SIGNAL ONLY. Capability-gated; tells the browser whether
	 * a sync is active so its JS can fire sadanalytics_sync_advance. Does NO batch work here
	 * (a 15s batch in a heartbeat request would block autosave / risk the timeout).
	 *
	 * @since 1.2.1
	 *
	 * @param array  $response  Heartbeat response.
	 * @param array  $data      Client data (unused).
	 * @param string $screen_id Screen id (unused).
	 * @return array
	 */
	public static function on_heartbeat( $response, $data, $screen_id ) {
		if ( ! SadAnalytics_Access::current_user_can_manage() ) {
			return $response;
		}
		$response['sadanalytics_sync'] = array( 'active' => self::sync_is_active() );
		return $response;
	}

	/**
	 * Cron tick: loop advance() until the job completes or the budget is spent.
	 * Bails the moment advance() does no work (the lock is held by another
	 * worker, or a failed step is waiting before its retry) — no spin.
	 *
	 * @since 1.2.1
	 * @return void
	 */
	public static function tick() {
		if ( ! self::sync_is_active() ) {
			return;
		}
		$deadline = time() + (int) apply_filters( 'sadanalytics_sync_tick_budget', self::TICK_BUDGET );
		while ( time() < $deadline ) {
			$res = self::advance( 'cron' );
			if ( ! $res['active'] ) {
				return; // done.
			}
			if ( empty( $res['worked'] ) ) {
				return; // lock held elsewhere, or a retry wait — bail, do not spin.
			}
		}
	}
}
