<?php
/**
 * Post-sync pipeline orchestrator.
 *
 * Runs the derived post-fetch work (detect -> link -> user-match -> metrics ->
 * cohorts -> history) as a chain of independently-budgeted, retryable
 * Action Scheduler actions, so no single action blows shared-hosting
 * max_execution_time.
 *
 * Resumability: the per-job state carries a 'payload' scratch key
 * (default_state()) for stages that accumulate partial results across
 * slices, reset on every stage advance. detect, link and cohorts are
 * resumable (see SadAnalytics_Pattern_Detector::detect_batch(), SadAnalytics_Trial_Payment_
 * Linker::link_batch() and SadAnalytics_Cohort_Calculator::cohort_batch()); each
 * nests its running state under 'payload' — link's under a 'linked' key,
 * cohorts' under its whole carried matrix/revenue/month-list state. Link
 * and cohorts return their per-slice delta under a `carry` key, which
 * run_one() merges into (or replaces) the carried 'payload' for the next
 * slice; the detector predates that convention and returns its delta under
 * `stats` instead, which run_one() merges via SadAnalytics_Pattern_Detector::
 * merge_stats(). Same shape, different key name per stage -- see each
 * method's docblock and run_one()'s STAGE_DETECT/STAGE_LINK/STAGE_COHORTS
 * cases for exactly how each is bridged. metrics was measured (task 21) at
 * 0.135-0.244s against a 10-20s budget and CUT rather than sliced -- it
 * stays one-shot by decision, not oversight. history and match are
 * likewise one-shot by decision (slicing them measured slower).
 *
 * ⚠ Any stage added here MUST implement its batch entry point and be handled
 * in BOTH runners -- run_stage() (Action Scheduler) and run_next_inline() (the
 * self-healing reconciler). They independently implement the same
 * continue/advance/finalize logic. A stage handled in only one resumes under
 * that path and stalls under the other, which surfaces only on a site large
 * enough to need resumability at all.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Post_Sync
 *
 * @since 1.1.0
 */
class SadAnalytics_Post_Sync {

	use SadAnalytics_Execution_Budget;

	/** AS dispatch hook for every post-sync stage action. @since 1.1.0 */
	const HOOK = 'sadanalytics_post_sync_stage';

	/** Stage slugs. @since 1.1.0 */
	const STAGE_DETECT  = 'detect';
	/** @since 1.2.27 */
	const STAGE_LINK    = 'link';
	const STAGE_METRICS = 'metrics';
	const STAGE_COHORTS = 'cohorts';
	/** @since 1.2.24 */
	const STAGE_HISTORY = 'history';
	const STAGE_MATCH   = 'match';

	/**
	 * Ordered stage list.
	 *
	 * @since 1.1.0
	 * @since 1.2.27 STAGE_LINK inserted between STAGE_DETECT and STAGE_METRICS
	 *               (the trial-payment-linkage repair must run before METRICS
	 *               reads subscription_id).
	 * @since 1.3.5  STAGE_MATCH moved from last to just before STAGE_METRICS: the
	 *               WordPress signup rate METRICS stores finds customers through
	 *               wp_user_id, which only MATCH fills, so a first sync stored 0%.
	 */
	const STAGES = array( self::STAGE_DETECT, self::STAGE_LINK, self::STAGE_MATCH, self::STAGE_METRICS, self::STAGE_COHORTS, self::STAGE_HISTORY );

	/**
	 * Attempt CAP per stage before the best-effort skip -- NOT a retry count.
	 *
	 * ⚠ `attempt` starts at 1 (default_state()) and BOTH runners guard
	 * `$attempt < self::MAX_ATTEMPTS_PER_STAGE`, so a stage runs 3 times in a row
	 * before it degrades: 1 attempt + 2 retries. The cap counts CONSECUTIVE
	 * failures: a successful slice resets `attempt` to 1 (run_stage() and
	 * run_next_inline() both), so a resumable stage can execute far more than 3
	 * times over a run.
	 *
	 * ⚠⚠ THE ADJUDICATION FOR ALL THREE RETRY BOUNDS LIVES HERE. Three classes
	 * bound a failing operation with the value 3 and NO TWO OF THEM MEAN THE SAME
	 * THING. A reader who learns one meaning and carries it to the next is wrong
	 * every time. Read the guard, never the name:
	 *
	 *   SadAnalytics_Post_Sync::MAX_ATTEMPTS_PER_STAGE = 3
	 *     guard   `$attempt < CAP` -- retry while true; counter starts at 1
	 *     means   3 executions of one stage = 1 attempt + 2 retries
	 *     scope   per stage, CONSECUTIVE; any successful slice resets it to 1
	 *
	 *   SadAnalytics_Email_Digest::MAX_RETRIES = 3
	 *     guard   `$attempts > MAX` -- give up while true; counter starts at 0
	 *             and is pre-incremented, so it counts sends that have FAILED
	 *     means   4 sends of one digest = 1 send + 3 retries. The name is
	 *             accurate; it is the SEND total that surprises, and nothing in
	 *             either suite pins it
	 *     scope   per weekly digest, held in a transient, cleared on success
	 *
	 *   SadAnalytics_Sync_Job::MAX_RETRIES = 3
	 *     guard   `error_count >= max_retries` -- fail while true; lives in
	 *             SadAnalytics_Batch_Processor, and compares the per-row `max_retries`
	 *             COLUMN, for which this constant is only the create() default
	 *     means   the 3rd RECOVERABLE exception in the job is fatal: at most 2
	 *             retries in TOTAL, not 2 per step. RECOVERABLE is load-bearing
	 *             and "ANYWHERE" was the wrong word for it
	 *     scope   CUMULATIVE over the whole job and NEVER reset
	 *     ⚠ WHY "RECOVERABLE" is the right word (which catch arm counts, and
	 *       which one does not), and the writer census behind "NEVER reset",
	 *       are adjudicated on SadAnalytics_Sync_Job::MAX_RETRIES and are deliberately
	 *       NOT restated here. They stood in both places for one commit, which
	 *       is the two-copy arrangement whose drift produced the wording this
	 *       row replaced.
	 *
	 * ⚠ THE ADJUDICATION SHIPS ONLY HERE. docs/reference.md's
	 * `sadanalytics_post_sync_stage` row carries its own copy and is the document the
	 * session loop updates first when a constant's spec changes, but `docs/` is
	 * gitignored (.gitignore) and excluded from bin/build-release.sh, so a fresh
	 * clone does not have that file and an installed plugin never did. A
	 * production docblock that delegates its whole answer there is addressed to a
	 * reader who cannot follow it.
	 *
	 * @since 1.1.0
	 * @since 1.2.34 Renamed from MAX_RETRIES. Naming only: the value and both
	 *               guard expressions are otherwise untouched, so the degraded
	 *               path fires on exactly the attempt it always did. The old
	 *               name asserted a retry count this bound has never been.
	 */
	const MAX_ATTEMPTS_PER_STAGE = 3;

	/** Degraded-run flag option. @since 1.1.0 */
	const OPTION_INCOMPLETE = 'sadanalytics_post_sync_incomplete';

	/** State transient prefix (per job). @since 1.1.0 */
	const STATE_PREFIX = 'sadanalytics_post_sync_state_';

	/** State transient TTL (seconds). @since 1.1.0 */
	const STATE_TTL = 21600; // 6 hours.

	/**
	 * Next stage after $current, or null when last/unknown.
	 *
	 * @since 1.1.0
	 * @param string $current Stage slug.
	 * @return string|null
	 */
	public static function next_stage( string $current ): ?string {
		$i = array_search( $current, self::STAGES, true );
		if ( false === $i || ! isset( self::STAGES[ $i + 1 ] ) ) {
			return null;
		}
		return self::STAGES[ $i + 1 ];
	}

	/**
	 * Exponential backoff for a retry attempt: 60 * 2^(attempt-1).
	 *
	 * @since 1.1.0
	 * @param int $attempt 1-based attempt number.
	 * @return int Seconds.
	 */
	public static function retry_delay( int $attempt ): int {
		return 60 * (int) pow( 2, max( 0, $attempt - 1 ) );
	}

	/**
	 * Default per-job state.
	 *
	 * @since 1.1.0
	 * @since 1.2.31 Replaced the old detector-only leaking scratch key with
	 *               `payload` (every resumable stage, reset on every advance).
	 *               One key, one rule.
	 * @param int $provider_id Provider row ID.
	 * @return array
	 */
	private static function default_state( int $provider_id ): array {
		return array(
			'provider_id' => $provider_id,
			'stage'       => self::STAGE_DETECT,
			'cursor'      => 0,
			'attempt'     => 1,
			'incomplete'  => false,
			// Per-stage scratch space for stages that accumulate partial results
			// across slices: the detector's running stats, link's running count,
			// cohorts' carried matrix/revenue/month-list state. Reset to array()
			// on EVERY stage advance in BOTH run_stage() and run_next_inline() --
			// it must never leak from one stage into the next.
			'payload'     => array(),
		);
	}

	/**
	 * Read the per-job state transient.
	 *
	 * @since 1.1.0
	 * @param int $job_id Job row ID.
	 * @return array|null
	 */
	private static function get_state( int $job_id ): ?array {
		$state = get_transient( self::STATE_PREFIX . $job_id );
		return is_array( $state ) ? $state : null;
	}

	/**
	 * Persist the per-job state transient.
	 *
	 * @since 1.1.0
	 * @param int   $job_id Job row ID.
	 * @param array $state  State map.
	 * @return void
	 */
	private static function put_state( int $job_id, array $state ): void {
		set_transient( self::STATE_PREFIX . $job_id, $state, self::STATE_TTL );
	}

	/**
	 * Normalize a stored OPTION_INCOMPLETE value to a clean int list. A non-array
	 * (the pre-A6 scalar 1, or the unset-option default false) reads as empty so
	 * the global notice clears on the first new write. Pure — unit-tested.
	 *
	 * @since 1.1.0
	 * @param mixed $value Raw option value.
	 * @return int[]
	 */
	private static function normalize_provider_list( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( 'intval', $value ) ) ) );
	}

	/**
	 * Provider IDs whose post-sync pipeline permanently skipped a derived stage.
	 *
	 * @since 1.1.0
	 * @return int[]
	 */
	public static function incomplete_providers(): array {
		return self::normalize_provider_list( get_option( self::OPTION_INCOMPLETE ) );
	}

	/**
	 * Whether any provider is flagged as having an incomplete post-sync pipeline.
	 *
	 * @since 1.1.0
	 * @return bool True when any provider is flagged incomplete.
	 */
	public static function has_incomplete(): bool {
		return array() !== self::incomplete_providers();
	}

	/**
	 * Flag one provider's pipeline as incomplete (additive — never clobbers
	 * another provider's flag).
	 *
	 * @since 1.1.0
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	public static function mark_provider_incomplete( int $provider_id ): void {
		if ( $provider_id <= 0 ) {
			return;
		}
		$list   = self::incomplete_providers();
		$list[] = $provider_id;
		update_option( self::OPTION_INCOMPLETE, self::normalize_provider_list( $list ), false );
	}

	/**
	 * Clear one provider's incomplete flag, deleting the option when none remain.
	 *
	 * @since 1.1.0
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	public static function clear_provider_incomplete( int $provider_id ): void {
		$list = array_values( array_diff( self::incomplete_providers(), array( $provider_id ) ) );
		if ( array() === $list ) {
			delete_option( self::OPTION_INCOMPLETE );
		} else {
			update_option( self::OPTION_INCOMPLETE, $list, false );
		}
	}

	/**
	 * Kick off the post-sync chain.
	 *
	 * NOT hooked on anything. `sadanalytics_sync_fetch_completed` reaches the chain
	 * through start_from_hook() below; this is the direct, typed entry point its
	 * eight callers use.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 No longer the registered listener for sadanalytics_sync_fetch_completed.
	 * @param int $job_id      Job row ID (now in 'processing').
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	public static function start( int $job_id, int $provider_id = 0 ): void {
		if ( $provider_id <= 0 ) {
			$provider_id = self::resolve_provider_id_from_job( $job_id );
		}
		if ( $provider_id <= 0 ) {
			return;
		}

		self::clear_provider_incomplete( $provider_id );

		if ( sadanalytics()->sync_manager ) {
			sadanalytics()->sync_manager->run_post_sync_prelude( $provider_id );
		}

		self::put_state( $job_id, self::default_state( $provider_id ) );
		self::schedule( $job_id, self::STAGE_DETECT );
	}

	/**
	 * Hook adapter for `sadanalytics_sync_fetch_completed`.
	 *
	 * WHY AN ADAPTER RATHER THAN RETYPING start(). Phase 4 reshaped every action
	 * payload to "assoc array first, $provider_id second". This hook was the one
	 * genuinely dangerous case in the whole phase: its callback, start(), has a
	 * TYPED `int $job_id` first parameter, so handing it an array is an immediate
	 * fatal TypeError in the sync pipeline rather than a silent misread — and
	 * start() also has EIGHT direct callers (production, the seeder, and three
	 * test files) that legitimately pass ints.
	 *
	 * Retyping start() would have made this a 13-site atomic edit with a fatal
	 * failure mode. Adapting instead keeps start() a clean, directly-callable,
	 * typed API with all eight callers untouched, and confines the payload
	 * contract to this one method. It is a NAMED method, not a closure, so a
	 * third party can still remove_action() it.
	 *
	 * It unwraps and delegates to start() directly. An earlier cut routed both
	 * through a private start_body(); that third method had no reason to exist
	 * once start() kept its signature, and was removed in the phase-4 fix round.
	 *
	 * @since 1.2.33
	 * @param array $payload     Hook payload; 'job_id' int.
	 * @param int   $provider_id Provider row ID.
	 * @return void
	 */
	public static function start_from_hook( array $payload, int $provider_id = 0 ): void {
		$job_id = isset( $payload['job_id'] ) ? (int) $payload['job_id'] : 0;
		if ( $job_id <= 0 ) {
			return;
		}
		self::start( $job_id, $provider_id );
	}

	/**
	 * Schedule one stage action.
	 *
	 * provider_id is intentionally NOT included in the scheduled args: run_stage()
	 * reads it from the state transient, so carrying it in the AS args is dead
	 * weight and would require a transient read here just to populate it. The args
	 * shape {job_id, stage} is also what cancel_pending() matches against.
	 *
	 * NOTE: the AS $unique flag is intentionally NOT used. Before Action Scheduler
	 * 4.0 (SadAnalytics bundled 3.9.3 until November 2026) uniqueness was scoped to hook +
	 * group only (NOT args), so because every stage shares this one hook,
	 * scheduling the next stage from inside the currently-running stage action was
	 * silently refused and the chain stalled after the first stage. 4.0 made
	 * uniqueness args-aware, and the flag still stays off: duplicate-protection
	 * against AS at-least-once redelivery is handled by the args-aware stale-duplicate bail in
	 * run_stage() (payload stage must equal the state-transient stage); a redelivered
	 * action that schedules an extra next-stage is absorbed there as a no-op, and the
	 * derived stages are idempotent recomputes.
	 *
	 * @since 1.1.0
	 * @param int    $job_id Job row ID.
	 * @param string $stage  Stage slug.
	 * @param int    $delay  Seconds from now.
	 * @return void
	 */
	private static function schedule( int $job_id, string $stage, int $delay = 0 ): void {
		$args = array( array( 'job_id' => $job_id, 'stage' => $stage ) );
		as_schedule_single_action( time() + $delay, self::HOOK, $args, SadAnalytics_Batch_Processor::AS_GROUP );
	}

	/**
	 * AS handler for sadanalytics_post_sync_stage. Runs one stage within a budget.
	 *
	 * @since 1.1.0
	 * @param array $args { job_id, stage } — provider_id is read from the state transient.
	 * @return void
	 */
	public static function run_stage( array $args ): void {
		$job_id = isset( $args['job_id'] ) ? (int) $args['job_id'] : 0;
		$stage  = isset( $args['stage'] ) ? (string) $args['stage'] : '';
		if ( $job_id <= 0 ) {
			return;
		}

		$job = SadAnalytics_Sync_Job::find( $job_id );
		if ( ! $job || in_array( $job['status'], array(
			SadAnalytics_Sync_Job::STATUS_CANCELLED,
			SadAnalytics_Sync_Job::STATUS_FAILED,
			SadAnalytics_Sync_Job::STATUS_COMPLETED,
		), true ) ) {
			return;
		}

		$state = self::get_state( $job_id );
		if ( null === $state ) {
			return;
		}

		if ( $stage !== $state['stage'] ) {
			return;
		}

		SadAnalytics_Sync_Job::touch( $job_id );

		$provider_id = (int) $state['provider_id'];

		$instance = new self();
		$instance->begin_budget();

		try {
			$result = $instance->run_one( $stage, $provider_id, $state );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
				SadAnalytics_Error_Handler::capture( $e, array( 'context' => 'post_sync', 'job_id' => $job_id, 'stage' => $stage ) );
			}

			$attempt = (int) $state['attempt'];
			if ( $attempt < self::MAX_ATTEMPTS_PER_STAGE ) {
				$state['attempt'] = $attempt + 1;
				self::put_state( $job_id, $state );
				self::schedule( $job_id, $stage, self::retry_delay( $attempt ) );
				return;
			}

			$state['incomplete'] = true;
			$result              = array( 'status' => 'continue_next' );
		}

		if ( isset( $result['continue'] ) && $result['continue'] ) {
			$state['cursor']  = (int) $result['cursor'];
			$state['attempt'] = 1;
			if ( isset( $result['payload'] ) ) {
				$state['payload'] = (array) $result['payload'];
			}
			self::put_state( $job_id, $state );
			self::schedule( $job_id, $stage );
			return;
		}

		do_action(
			'sadanalytics_post_sync_stage_completed',
			array(
				'stage'  => $stage,
				'job_id' => $job_id,
			),
			$provider_id
		);

		$next = self::next_stage( $stage );
		if ( null === $next ) {
			self::finalize( $job_id, $provider_id, (bool) $state['incomplete'] );
			return;
		}

		$state['stage']   = $next;
		$state['cursor']  = 0;
		$state['attempt'] = 1;
		$state['payload'] = array(); // Scratch space is per-stage; never leak it forward.
		self::put_state( $job_id, $state );
		self::schedule( $job_id, $next );
	}

	/**
	 * Drive ONE post-sync stage INLINE (no Action Scheduler), advancing the
	 * per-job state transient. Used by the self-healing reconciler's tick loop so
	 * a sync can complete end-to-end without depending on AS dispatch.
	 *
	 * Returns true while stages remain (the caller should call again on the next
	 * tick), false once the pipeline is finalized (or cannot be run).
	 *
	 * Handles two entry conditions:
	 *  (a) normal inline entry — the job is still `running` (the inline fetch path
	 *      never CAS-transitions to `processing` or starts post-sync) and no state
	 *      transient exists yet: this method transitions the job to `processing`
	 *      and calls start() to initialise the state;
	 *  (b) eviction recovery — the job is `processing` but the state transient was
	 *      evicted: start() re-initialises it from `detect` (stages are idempotent).
	 *
	 * Behaviour parity with the AS handler run_stage(): same continue/advance/
	 * finalize logic and the same per-stage MAX_ATTEMPTS_PER_STAGE degraded path,
	 * but errors are retried INLINE (no AS reschedule) and this method NEVER
	 * throws to its caller and NEVER schedules AS actions of its own (start() may
	 * schedule a redundant detect action; the AS stale-args bail + idempotent
	 * stages absorb it).
	 *
	 * @since 1.2.1
	 * @param int $job_id      Job row ID.
	 * @param int $provider_id Provider row ID.
	 * @return bool True while post-sync stages remain; false once finalized or unrunnable.
	 */
	public static function run_next_inline( int $job_id, int $provider_id ): bool {
		if ( $job_id <= 0 ) {
			return false;
		}

		// Heartbeat first so a slow stage is never judged stalled (M3).
		SadAnalytics_Sync_Job::touch( $job_id );

		// Bail on a job that no longer exists or has reached a terminal state.
		$job = SadAnalytics_Sync_Job::find( $job_id );
		if ( ! $job || in_array( $job['status'], array(
			SadAnalytics_Sync_Job::STATUS_CANCELLED,
			SadAnalytics_Sync_Job::STATUS_FAILED,
			SadAnalytics_Sync_Job::STATUS_COMPLETED,
		), true ) ) {
			return false;
		}

		$state = self::get_state( $job_id );

		// Entry (running, never started) OR eviction recovery (processing, state gone).
		if ( null === $state ) {
			// Best-effort: move a still-running job into processing so finalize()'s
			// processing -> completed CAS can succeed. Ignore the bool — if it is
			// already processing, that is fine.
			SadAnalytics_Sync_Job::transition( $job_id, SadAnalytics_Sync_Job::STATUS_RUNNING, SadAnalytics_Sync_Job::STATUS_PROCESSING );

			if ( $provider_id <= 0 ) {
				$provider_id = (int) $job['provider_id'];
			}

			// Honour the fetch-completed hook contract on the self-heal path: the
			// normal path fires this from SadAnalytics_Batch_Processor::on_complete(), but a
			// self-healed job skipped it, so listeners (incl. any third-party) never
			// saw it. Its registered listener SadAnalytics_Post_Sync::start_from_hook also runs here; the
			// explicit self::start() below is a safety net for the case where the hook
			// is not registered. The resulting duplicate `detect` schedule is absorbed
			// by run_stage()'s stale-args bail, so re-running start() is safe.
			do_action(
				'sadanalytics_sync_fetch_completed',
				array( 'job_id' => $job_id ),
				$provider_id
			);

			// Initialise the state transient (restart from `detect`).
			self::start( $job_id, $provider_id );

			$state = self::get_state( $job_id );
			if ( null === $state ) {
				return false; // Cannot proceed (e.g. provider id unresolved).
			}
		}

		$stage       = (string) $state['stage'];
		$provider_id = (int) $state['provider_id'];

		$instance = new self();
		$instance->begin_budget();

		try {
			$result = $instance->run_one( $stage, $provider_id, $state );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
				SadAnalytics_Error_Handler::capture( $e, array( 'context' => 'post_sync_inline', 'job_id' => $job_id, 'stage' => $stage ) );
			}

			$attempt = (int) $state['attempt'];
			if ( $attempt < self::MAX_ATTEMPTS_PER_STAGE ) {
				// Retry the SAME stage on the next tick — no AS reschedule.
				$state['attempt'] = $attempt + 1;
				self::put_state( $job_id, $state );
				return true;
			}

			// Retry cap hit: degrade — skip this stage and carry on (parity with
			// run_stage()'s best-effort skip), flagging the run incomplete.
			$state['incomplete'] = true;
			$result              = array();
		}

		// Detector mid-run: same stage, advanced cursor — persist and re-run next tick.
		if ( isset( $result['continue'] ) && $result['continue'] ) {
			$state['cursor']  = (int) $result['cursor'];
			$state['attempt'] = 1;
			if ( isset( $result['payload'] ) ) {
				$state['payload'] = (array) $result['payload'];
			}
			self::put_state( $job_id, $state );
			return true;
		}

		do_action(
			'sadanalytics_post_sync_stage_completed',
			array(
				'stage'  => $stage,
				'job_id' => $job_id,
			),
			$provider_id
		);

		$next = self::next_stage( $stage );
		if ( null === $next ) {
			self::finalize( $job_id, $provider_id, ! empty( $state['incomplete'] ) );
			return false;
		}

		// Advance to the next stage (reset cursor/attempt) and persist BEFORE
		// returning, so a redelivered AS action for the old stage hits run_stage()'s
		// stale-args bail.
		$state['stage']   = $next;
		$state['cursor']  = 0;
		$state['attempt'] = 1;
		$state['payload'] = array(); // Scratch space is per-stage; never leak it forward.
		self::put_state( $job_id, $state );
		return true;
	}

	/**
	 * Execute a single stage. Returns { continue:bool, cursor:int, payload:array }
	 * while a resumable stage has more work, or an empty array when the stage
	 * is done.
	 *
	 * @since 1.1.0
	 * @since 1.2.31 STAGE_DETECT's continue shape now returns `payload` instead
	 *               of `totals` (the two-key ambiguity was removed; see
	 *               default_state()). `payload` carries per-stage scratch
	 *               across slices and is reset by the caller on stage advance.
	 * @since 1.2.31 STAGE_LINK is now resumable via SadAnalytics_Trial_Payment_Linker::
	 *               link_batch(); the accumulated link count is carried across
	 *               slices under `payload['linked']` and sadanalytics_trial_payments_linked
	 *               fires once, only once the whole run is done.
	 * @since 1.2.31 STAGE_COHORTS is now resumable via SadAnalytics_Cohort_Calculator::
	 *               cohort_batch(); the carried matrix/revenue/month-list state
	 *               is carried across slices under `payload`, and the
	 *               retention_90day rollup plus sadanalytics_cohorts_calculated run
	 *               once, only after the final slice, via the shared
	 *               finalize_rollups().
	 * @param string $stage       Stage slug.
	 * @param int    $provider_id Provider row ID.
	 * @param array  $state       Current state.
	 * @return array
	 */
	private function run_one( string $stage, int $provider_id, array $state ): array {
		switch ( $stage ) {
			case self::STAGE_DETECT:
				$carried_stats = isset( $state['payload'] ) ? (array) $state['payload'] : array();
				$res           = SadAnalytics_Pattern_Detector::detect_batch( $provider_id, (int) $state['cursor'], $this->deadline );
				if ( is_wp_error( $res ) ) {
					throw new \RuntimeException( $res->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed: run_one()'s callers (run_stage(), run_next_inline()) catch it and pass it to SadAnalytics_Error_Handler::capture(); the Diagnostics tab esc_html()s stored messages.
				}
				if ( empty( $res['done'] ) ) {
					return array(
						'continue' => true,
						'cursor'   => (int) $res['cursor'],
						'payload'  => SadAnalytics_Pattern_Detector::merge_stats( $carried_stats, $res['stats'] ),
					);
				}
				// Final batch reached. Match detect_all()'s finalize contract:
				// skip the lapse sweep + hook normalization when detection is disabled.
				$stats = $res['stats'];
				if ( isset( $stats['status'] ) && 'disabled' === $stats['status'] ) {
					do_action( 'sadanalytics_pattern_detection_completed', $stats, $provider_id );
					return array();
				}
				SadAnalytics_Pattern_Detector::sweep_lapsed( $provider_id );
				$stats = SadAnalytics_Pattern_Detector::merge_stats( $carried_stats, $stats );
				do_action( 'sadanalytics_pattern_detection_completed', $stats, $provider_id );
				return array();

			case self::STAGE_LINK:
				if ( ! apply_filters( 'sadanalytics_trial_link_enabled', true ) ) {
					return array();
				}
				$res    = SadAnalytics_Trial_Payment_Linker::link_batch( $provider_id, (int) $state['cursor'], $this->deadline );
				$linked = (int) ( isset( $state['payload']['linked'] ) ? $state['payload']['linked'] : 0 ) + (int) $res['carry']['linked'];
				if ( empty( $res['done'] ) ) {
					return array(
						'continue' => true,
						'cursor'   => (int) $res['cursor'],
						'payload'  => array( 'linked' => $linked ),
					);
				}
				do_action(
					'sadanalytics_trial_payments_linked',
					array( 'linked' => $linked ),
					$provider_id
				);
				return array();

			case self::STAGE_METRICS:
				// Remove no-activity customer rows before the count is computed.
				SadAnalytics_Model_Customer::prune_no_activity( $provider_id );
				( new SadAnalytics_Metrics_Calculator() )->calculate_all( $provider_id );
				// Republish the cross-provider combined dashboard values (B1.1).
				// Recomputed live at call time, so it is safe/idempotent to call
				// after every provider's own metrics stage, not just "the last one".
				SadAnalytics_Metrics_Calculator::publish_combined_dashboard_metrics( sadanalytics_get_majority_currency() );
				return array();

			case self::STAGE_COHORTS:
				// cohort_batch() and finalize_rollups() are INSTANCE methods --
				// everything they wrap (fetch_cohort_matrix(), build_cohort_rows(),
				// bulk_upsert_cohorts(), calculate_retention_90day()) is
				// non-static, so they must be called on an instance, never
				// statically from here (no compatible $this exists).
				$calc  = new SadAnalytics_Cohort_Calculator();
				$carry = isset( $state['payload'] ) ? (array) $state['payload'] : array();
				$res   = $calc->cohort_batch( $provider_id, (int) $state['cursor'], $this->deadline, $carry );
				if ( empty( $res['done'] ) ) {
					return array( 'continue' => true, 'cursor' => (int) $res['cursor'], 'payload' => $res['carry'] );
				}
				// Final slice only: the rollup reads back stored cohort rows,
				// so running it mid-walk would compute retention_90day from an
				// incomplete cohort set.
				$calc->finalize_rollups( $provider_id );
				return array();

			case self::STAGE_HISTORY:
				SadAnalytics_Comparable_History::run_stage( $provider_id );
				return array();

			case self::STAGE_MATCH:
				( new SadAnalytics_User_Matcher() )->match_all( $provider_id );
				return array();
		}
		return array();
	}

	/**
	 * Finalize: CAS processing -> completed, fire sadanalytics_sync_completed, clean up.
	 *
	 * @since 1.1.0
	 * @param int  $job_id      Job row ID.
	 * @param int  $provider_id Provider row ID.
	 * @param bool $incomplete  Whether any stage was skipped after retries.
	 * @return void
	 */
	private static function finalize( int $job_id, int $provider_id, bool $incomplete ): void {
		if ( $incomplete ) {
			self::mark_provider_incomplete( $provider_id );
		} else {
			self::clear_provider_incomplete( $provider_id );
		}

		$ok = SadAnalytics_Sync_Job::transition( $job_id, SadAnalytics_Sync_Job::STATUS_PROCESSING, SadAnalytics_Sync_Job::STATUS_COMPLETED );
		delete_transient( self::STATE_PREFIX . $job_id );
		SadAnalytics_Sync_Reconciler::clear_pointer( $provider_id );

		/**
		 * Fires at a sync run's terminal point so providers can drop their own
		 * run-scoped caches instead of leaving them to expire on a TTL.
		 *
		 * This orchestrator previously called
		 * SadAnalytics_Provider_Stripe::delete_run_map_transients() by name behind a
		 * class_exists() guard. The guard made it survivable, not correct: a
		 * generic orchestrator had no business knowing Stripe keeps tier-price
		 * and product-name maps.
		 *
		 * @since 1.2.33
		 * @param array $payload     Hook payload; 'job_id' int.
		 * @param int   $provider_id Provider row ID.
		 */
		do_action( 'sadanalytics_sync_run_cleanup', array( 'job_id' => $job_id ), $provider_id );

		if ( ! $ok ) {
			return;
		}

		/**
		 * Fires when a sync job is fully complete, including derived data.
		 *
		 * @since 1.0.0
		 * @since 1.2.33 First argument reshaped from int $job_id to an assoc array.
		 * @param array $payload {
		 *     @type int $job_id The completed job ID.
		 * }
		 * @param int   $provider_id The provider row ID.
		 */
		do_action(
			'sadanalytics_sync_completed',
			array( 'job_id' => $job_id ),
			$provider_id
		);
	}

	/**
	 * Resolve a job's provider_id from its DB row. Shared job-row fallback used
	 * by both start() (no provider_id argument given) and cancel_pending()
	 * (state transient already gone or never existed).
	 *
	 * @since 1.2.19
	 * @param int $job_id Job row ID.
	 * @return int 0 when the job row doesn't exist.
	 */
	private static function resolve_provider_id_from_job( int $job_id ): int {
		$job = SadAnalytics_Sync_Job::find( $job_id );
		return $job ? (int) $job['provider_id'] : 0;
	}

	/**
	 * Unschedule any pending post-sync stage actions for a job (on cancel).
	 *
	 * Loops every stage so the args match exactly what schedule() enqueues
	 * ({job_id, stage}), giving AS the precise match it needs. The terminal-bail
	 * guard in run_stage() remains the backstop for any race window.
	 *
	 * @since 1.1.0
	 * @since 1.2.19 Also deletes the Stripe run-map transients (B5.3). Pass
	 *               $provider_id when the caller already has it (both current
	 *               call sites do) to skip the state-transient/job-row lookup;
	 *               omitted, it resolves from the state transient, then the job row.
	 * @since 1.2.33 That 1.2.19 behaviour is gone: this method no longer knows any
	 *               provider's cache shape. It fires the provider-agnostic
	 *               `sadanalytics_sync_run_cleanup` action and each provider clears its own
	 *               (see SadAnalytics_Provider_Stripe::on_run_cleanup()). The 1.2.19 line
	 *               above is left describing what 1.2.19 actually did — @since
	 *               entries are history, not a description of current behaviour.
	 * @param int $job_id      Job row ID.
	 * @param int $provider_id Provider row ID, if already known by the caller (0 = resolve it).
	 * @return void
	 */
	public static function cancel_pending( int $job_id, int $provider_id = 0 ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( self::STAGES as $stage ) {
				as_unschedule_all_actions(
					self::HOOK,
					array( array( 'job_id' => $job_id, 'stage' => $stage ) ),
					SadAnalytics_Batch_Processor::AS_GROUP
				);
			}
		}

		// Same provider-agnostic cleanup as the terminal path above. The provider
		// id is resolved lazily here because this path can be reached without one.
		if ( $provider_id <= 0 ) {
			$state       = self::get_state( $job_id );
			$provider_id = $state && isset( $state['provider_id'] ) ? (int) $state['provider_id'] : 0;
		}
		if ( $provider_id <= 0 ) {
			$provider_id = self::resolve_provider_id_from_job( $job_id );
		}
		if ( $provider_id > 0 ) {
			/** This action is documented in includes/class-sadanalytics-post-sync.php */
			do_action( 'sadanalytics_sync_run_cleanup', array( 'job_id' => $job_id ), $provider_id );
		}

		delete_transient( self::STATE_PREFIX . $job_id );
	}
}
