<?php
/**
 * Sync job model.
 *
 * @package Sad_Subscription_Analytics
 */
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL here interpolates only table names (SadAnalytics_DB_Helper::table() and core tables, from $wpdb->prefix) and fixed fragments built from class constants; every value is a $wpdb->prepare() placeholder.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- a sync job row's status and progress change from request to request while the job runs (some status changes are compare-and-swap UPDATEs: ... WHERE status = ...), so reads go to the database, never the object cache, and no write has a cache entry to clear.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Sync_Job
 *
 * Static read/write model for wp_sadanalytics_sync_jobs rows.
 * No business logic lives here — only raw DB operations.
 *
 * @since 1.0.0
 */
class SadAnalytics_Sync_Job {

	/**
	 * Job has been created but not yet picked up by Action Scheduler.
	 */
	const STATUS_PENDING = 'pending';

	/**
	 * Action Scheduler has started executing the job.
	 */
	const STATUS_RUNNING = 'running';

	/**
	 * All batch steps completed successfully.
	 */
	const STATUS_COMPLETED = 'completed';

	/**
	 * error_count reached max_retries; no further attempts will be made.
	 */
	const STATUS_FAILED = 'failed';

	/**
	 * Cancelled by the admin before completion.
	 */
	const STATUS_CANCELLED = 'cancelled';

	/**
	 * Default ceiling on a job's CUMULATIVE error_count, not a per-step retry
	 * budget. Named for the `max_retries` column it seeds, not for its semantics.
	 *
	 * Overridable per row via the max_retries column; this constant is the
	 * value written by create() so the policy lives in one place. create() writes
	 * `error_count => 0` in the same row.
	 *
	 * ⚠ THE GUARD IS NOT IN THIS CLASS AND IT DOES NOT COUNT RETRIES.
	 * SadAnalytics_Batch_Processor increments error_count on each exception that reaches
	 * its general `catch ( \Exception )`, then fails the job when
	 * `error_count >= max_retries`. At 3 that makes the THIRD such exception
	 * fatal, so the job gets at most 2 retries in TOTAL -- not 3, and not 2 per
	 * step.
	 *
	 * ⚠ AND NOT EVERY EXCEPTION REACHES THAT CATCH. An earlier
	 * `catch ( SadAnalytics_Sync_Fatal_Exception )` on the same try fails the job through
	 * fail_fatally() and SadAnalytics_Sync_Reconciler::fail_job() (1.3.0), which call
	 * SadAnalytics_Sync_Job::fail() and never touch error_count, so a fatal
	 * ends the job outright and spends none of this budget. The count therefore
	 * measures RECOVERABLE failures only.
	 *
	 * ⚠ And error_count is only ever set by create() and incremented by
	 * increment_errors() -- nothing resets it on success -- so the ceiling is
	 * cumulative across the WHOLE job and every step in it. Three unrelated
	 * single failures in three different steps exhaust it just as surely as
	 * three consecutive failures in one.
	 *
	 * ⚠ THIS IS ONE OF THREE CLASSES THAT BOUND A FAILING OPERATION WITH THE
	 * VALUE 3, AND NO TWO OF THEM MEAN THE SAME THING. What the other two mean
	 * is deliberately NOT restated here: the side-by-side adjudication of all
	 * three is the docblock on SadAnalytics_Post_Sync::MAX_ATTEMPTS_PER_STAGE, which is
	 * production code, so a reader of an installed plugin can follow the
	 * pointer. A summary here would be a fourth copy of a fact that already
	 * exists in two places, and copies drift one at a time. Read the guard,
	 * never the name.
	 *
	 * @since 1.0.0
	 */
	const MAX_RETRIES = 3;

	/**
	 * `sync_type` value for a full (historical-window-bound) sync.
	 *
	 * @since 1.0.0
	 */
	const TYPE_FULL = 'full';

	/**
	 * `sync_type` value for an incremental (since-last-sync) sync.
	 *
	 * @since 1.0.0
	 */
	const TYPE_INCREMENTAL = 'incremental';

	/**
	 * Fetch finished; derived post-sync work (detect/metrics/cohorts/match) is running.
	 *
	 * @since 1.1.0
	 */
	const STATUS_PROCESSING = 'processing';

	/**
	 * An active (pending/running/processing) job whose updated_at is older than
	 * this is considered stalled and may be superseded by a new sync start.
	 *
	 * @since 1.1.0
	 */
	const STALE_ACTIVE_SECONDS = 7200; // 2 hours.

	/**
	 * Metadata JSON key holding the shared run token that groups the per-provider
	 * jobs of one multi-provider sync. As of DB v1.12 the run token is stored
	 * primarily in the indexed `run_id` column (written by create(), queried
	 * directly by find_by_run_id()); the metadata JSON copy under this key is
	 * a transitional fallback, read only by run_id_of() for rows written
	 * before the column existed (or selected via a partial column list that
	 * omits run_id).
	 *
	 * @since 1.2.3
	 * @var string
	 */
	const META_KEY_RUN_ID = 'run_id';

	/**
	 * The 3 statuses that satisfy "an initial sync has run": mid-flight or
	 * finished, but not merely queued/failed/cancelled. Single source shared
	 * by has_run() (its SQL WHERE IN) and has_run_from_row() (its in_array
	 * check), so the two can never drift out of sync with each other.
	 *
	 * @since 1.2.9
	 * @var string[]
	 */
	const HAS_RUN_STATUSES = array( self::STATUS_RUNNING, self::STATUS_COMPLETED, self::STATUS_PROCESSING );

	/**
	 * The 3 statuses that mean "this job will never change again": finished
	 * (success or otherwise) or cancelled -- never pending/running/processing.
	 * Single source shared by combine_run_status()'s rollup check, the jobs-
	 * retention sweep's DELETE candidate filter, and the dashboard/cohorts
	 * footer "last synced" guards, so the triple can never drift out of sync.
	 *
	 * @since 1.2.16
	 * @var string[]
	 */
	const TERMINAL_STATUSES = array( self::STATUS_COMPLETED, self::STATUS_FAILED, self::STATUS_CANCELLED );

	/**
	 * The 3 statuses that mean "a sync is happening right now": queued, fetching,
	 * or running the derived post-sync work. The exact complement of
	 * TERMINAL_STATUSES over the six -- declared as its pair so a seventh status
	 * cannot be added to one list and forgotten in the other, which is what
	 * Test_Sync_Status_Single_Source asserts by set algebra as well as by value.
	 *
	 * ⚠ THAT PAIRING PROPERTY BINDS THE TWO CONSTANTS, NOT EVERY SITE THAT USES
	 * THE TRIPLE. This constant single-sourced the JS side, which is what it was
	 * added for; the queries in THIS class that select the same three statuses
	 * still bind them one placeholder at a time and are not derived from it.
	 * They are the exact same three members in the same order, but nothing
	 * mechanically holds them to that -- unlike TERMINAL_STATUSES, which is read
	 * at every one of its sites. Grep `STATUS_PENDING,` in this file to find
	 * them before adding a seventh status.
	 *
	 * ⚠ NOT HAS_RUN_STATUSES, which is a different set answering a different
	 * question: it contains STATUS_COMPLETED and omits STATUS_PENDING, because
	 * it means "has an initial sync ever run". Using it here would make a
	 * finished sync read as in-progress forever.
	 *
	 * Reaches the browser through SadAnalytics_Admin::sync_status_vocabulary() as
	 * sadanalyticsSettings.syncStatus.IN_PROGRESS. Before that, and stated exactly rather
	 * than rounded up: all three of admin-settings.js, admin-onboarding.js and
	 * admin-shell.js typed the individual status spellings out; TWO of them
	 * (settings and onboarding) additionally grouped this triple by hand, and
	 * ONE (onboarding) grouped the terminal triple. The shell had neither group,
	 * only per-status switch cases. With no JS test runner in this project
	 * nothing could see any of it drift.
	 *
	 * @since 1.2.34
	 * @var string[]
	 */
	const IN_PROGRESS_STATUSES = array( self::STATUS_PENDING, self::STATUS_RUNNING, self::STATUS_PROCESSING );

	/**
	 * Request-scoped memo for find_latest_state(): whether the query has run yet.
	 * A declared static property (not a function-local static) so tests can
	 * reset it via ReflectionProperty between assertions.
	 *
	 * @since 1.2.10
	 * @var bool
	 */
	private static $latest_state_fetched = false;

	/**
	 * Request-scoped memo for find_latest_state(): the cached row (or null).
	 *
	 * @since 1.2.10
	 * @var array|null
	 */
	private static $latest_state_row = null;

	/**
	 * Request-scoped memo for has_run(): null = not yet resolved this request.
	 *
	 * @since 1.2.10
	 * @var bool|null
	 */
	private static $has_run_cache = null;

	// -------------------------------------------------------------------------
	// Write methods
	// -------------------------------------------------------------------------

	/**
	 * Insert a new sync job row and return its ID.
	 *
	 * @since 1.0.0
	 * @param int    $provider_id  Provider row ID from wp_sadanalytics_providers.
	 * @param string $sync_type    'full' or 'incremental'.
	 * @param int    $total_steps  Total batch steps in the sync chain.
	 * @param string $run_id       Shared run token for a multi-provider run; '' for a standalone job.
	 * @return int|false New job ID on success, false on failure.
	 */
	public static function create( int $provider_id, string $sync_type, int $total_steps = 1, string $run_id = '' ) {
		global $wpdb;

		$now      = sadanalytics_now_utc();
		// Transitional belt-and-suspenders: the run_id column (below) is now the
		// primary read path (find_by_run_id()); this JSON copy is kept for
		// run_id_of()'s fallback on rows/selects that lack the column. Do not remove.
		$metadata = sadanalytics_encode_metadata( '' !== $run_id ? array( self::META_KEY_RUN_ID => $run_id ) : null );

		$result = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			SadAnalytics_DB_Helper::table( 'sync_jobs' ),
			array(
				'provider_id'     => $provider_id,
				'sync_type'       => $sync_type,
				'status'          => self::STATUS_PENDING,
				'total_steps'     => $total_steps,
				'completed_steps' => 0,
				'items_processed' => 0,
				'items_failed'    => 0,
				'error_count'     => 0,
				'max_retries'     => self::MAX_RETRIES,
				'metadata'        => $metadata,
				'run_id'          => ( '' !== $run_id ) ? $run_id : null,
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' )
		);

		return false !== $result ? (int) $wpdb->insert_id : false;
	}

	/**
	 * The run token for a job row, or '' when absent/invalid.
	 *
	 * Pure: no DB. Prefers the indexed `run_id` column (written by create() since
	 * DB v1.12); falls back to the metadata JSON copy so a row selected before the
	 * v1.12 backfill (or with an explicit partial column list omitting run_id)
	 * still resolves. Used to group the per-provider jobs of one multi-provider sync.
	 *
	 * @since 1.2.3
	 * @param array $job Job row (as returned by find()).
	 * @return string
	 */
	public static function run_id_of( array $job ): string {
		if ( ! empty( $job['run_id'] ) ) {
			return (string) $job['run_id'];
		}
		$meta = isset( $job['metadata'] ) ? sadanalytics_decode_metadata( $job['metadata'] ) : array();
		return ( is_array( $meta ) && isset( $meta[ self::META_KEY_RUN_ID ] ) ) ? (string) $meta[ self::META_KEY_RUN_ID ] : '';
	}

	/**
	 * All job rows belonging to a sync run, by its run token.
	 *
	 * @since 1.2.3
	 * @param string $run_id Run token.
	 * @return array<int,array> Job rows (same columns as find()); empty for a blank id or no match.
	 */
	public static function find_by_run_id( string $run_id ): array {
		global $wpdb;
		if ( '' === $run_id ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, provider_id, sync_type, status, started_at, completed_at,
				        items_processed, items_failed, error_message,
				        total_steps, completed_steps, current_step, step_cursor,
				        error_count, max_retries, metadata, run_id, created_at, updated_at
				 FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 WHERE run_id = %s
				 ORDER BY id ASC",
				$run_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The newest job row for each provider (one row per provider_id, highest id).
	 *
	 * Used by the no-job-id status poller to show the CURRENT sync across all
	 * providers even when their jobs span different runs (e.g. a slow provider
	 * still in the onboarding full run while a fast one was restarted by the daily
	 * cron in a newer run). Aggregating the latest job per provider is robust to
	 * that overlap, whereas following a single run id (the newest job's run) hides
	 * the providers in the other run.
	 *
	 * @since 1.2.4
	 * @since 1.2.34 Corrected the documented shape: these rows do NOT carry
	 *               `run_id`, which find() selects. Use run_id_of() if you need it.
	 * @return array<int,array> One job row per provider — find()'s columns EXCEPT `run_id`.
	 */
	public static function find_latest_per_provider(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT id, provider_id, sync_type, status, started_at, completed_at,
			        items_processed, items_failed, error_message,
			        total_steps, completed_steps, current_step, step_cursor,
			        error_count, max_retries, metadata, created_at, updated_at
			 FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
			 WHERE id IN ( SELECT MAX(id) FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . " GROUP BY provider_id )
			 ORDER BY id ASC",
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The newest job row for each of the given providers (one row per
	 * provider_id, highest id). Same shape and purpose as
	 * find_latest_per_provider(), scoped to a known provider_id set.
	 *
	 * Used by get_run_status()'s terminal-run restart check: it must only ever
	 * look at whether THESE providers (the ones in the polled run) have moved
	 * on to a newer job, never an unrelated provider's more recent activity --
	 * the unscoped find_latest_per_provider() could otherwise hand back a job
	 * id belonging to a completely different run, and a client Cancel on that
	 * id would cancel the wrong sync.
	 *
	 * @since 1.2.33
	 * @since 1.2.34 Corrected the documented shape: like find_latest_per_provider(),
	 *               these rows do NOT carry `run_id`.
	 * @param array<int,int> $provider_ids Provider ids to scope to.
	 * @return array<int,array> One job row per provider — find()'s columns EXCEPT `run_id`; empty for an empty/invalid set.
	 */
	public static function find_latest_for_providers( array $provider_ids ): array {
		global $wpdb;
		$provider_ids = array_values( array_unique( array_map( 'intval', $provider_ids ) ) );
		if ( empty( $provider_ids ) ) {
			return array();
		}
		$placeholders = SadAnalytics_DB_Helper::placeholders( count( $provider_ids ), '%d' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, provider_id, sync_type, status, started_at, completed_at,
				        items_processed, items_failed, error_message,
				        total_steps, completed_steps, current_step, step_cursor,
				        error_count, max_retries, metadata, created_at, updated_at
				 FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 WHERE provider_id IN ({$placeholders})
				   AND id IN ( SELECT MAX(id) FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . " WHERE provider_id IN ({$placeholders}) GROUP BY provider_id )
				 ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- both IN lists' placeholders come from SadAnalytics_DB_Helper::placeholders(), one per provider ID (the IDs are bound once per list), so the sniff cannot see them.
				array_merge( $provider_ids, $provider_ids )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * A job row's failure reason: its error text when it FAILED, else null.
	 *
	 * A job that failed a step and then recovered keeps that step's error text
	 * in its row; reporting it for a finished run showed a stale "An unknown
	 * error occurred" after a success. Pure: no DB.
	 *
	 * @since 1.3.0
	 * @param array $job Job row (status, error_message).
	 * @return string|null
	 */
	public static function failure_reason( array $job ): ?string {
		if ( ! isset( $job['status'] ) || self::STATUS_FAILED !== $job['status'] || empty( $job['error_message'] ) ) {
			return null;
		}
		return (string) $job['error_message'];
	}

	/**
	 * Aggregate a run's per-provider job rows into one combined status.
	 *
	 * Pure: no DB. Sums items, combines the step totals into one percent, and
	 * reports is_complete only when EVERY job is terminal. Status rollup
	 * precedence: pending/running -> running; else processing; else failed;
	 * else cancelled; else completed.
	 *
	 * @since 1.2.3
	 * @param array<int,array> $jobs Job rows.
	 * @return array { status:string, overall_progress:int, is_complete:bool, items_processed:int, items_failed:int, error_message:?string }
	 */
	public static function combine_run_status( array $jobs ): array {
		$terminal       = self::TERMINAL_STATUSES;
		$items          = 0;
		$failed         = 0;
		$done           = 0;
		$total          = 0;
		$all_terminal   = true;
		$any_running    = false;
		$any_processing = false;
		$any_failed     = false;
		$any_cancelled  = false;
		$error          = null;

		foreach ( $jobs as $j ) {
			$items  += (int) ( isset( $j['items_processed'] ) ? $j['items_processed'] : 0 );
			$failed += (int) ( isset( $j['items_failed'] ) ? $j['items_failed'] : 0 );
			$done   += (int) ( isset( $j['completed_steps'] ) ? $j['completed_steps'] : 0 );
			$total  += max( 1, (int) ( isset( $j['total_steps'] ) ? $j['total_steps'] : 1 ) );

			$st = isset( $j['status'] ) ? (string) $j['status'] : '';
			if ( ! in_array( $st, $terminal, true ) ) {
				$all_terminal = false;
			}
			if ( self::STATUS_PENDING === $st || self::STATUS_RUNNING === $st ) {
				$any_running = true;
			} elseif ( self::STATUS_PROCESSING === $st ) {
				$any_processing = true;
			} elseif ( self::STATUS_FAILED === $st ) {
				$any_failed = true;
			} elseif ( self::STATUS_CANCELLED === $st ) {
				$any_cancelled = true;
			}
			if ( null === $error ) {
				$error = self::failure_reason( $j );
			}
		}

		$count = count( $jobs );
		if ( $any_running ) {
			$status = self::STATUS_RUNNING;
		} elseif ( $any_processing ) {
			$status = self::STATUS_PROCESSING;
		} elseif ( $any_failed ) {
			$status = self::STATUS_FAILED;
		} elseif ( $any_cancelled ) {
			$status = self::STATUS_CANCELLED;
		} else {
			$status = self::STATUS_COMPLETED;
		}

		return array(
			'status'           => $count > 0 ? $status : 'not_found',
			'overall_progress' => $total > 0 ? min( 100, (int) round( $done / $total * 100 ) ) : 0,
			'is_complete'      => $count > 0 && $all_terminal,
			'items_processed'  => $items,
			'items_failed'     => $failed,
			'error_message'    => $error,
		);
	}

	/**
	 * Fetch a job row by ID.
	 *
	 * @since 1.0.0
	 * @param int $job_id
	 * @return array|null Associative row array, or null if not found.
	 */
	public static function find( int $job_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prepare(
				"SELECT id, provider_id, sync_type, status, started_at, completed_at,
				        items_processed, items_failed, error_message,
				        total_steps, completed_steps, current_step, step_cursor,
				        error_count, max_retries, metadata, run_id, created_at, updated_at
				 FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 WHERE id = %d
				 LIMIT 1",
				$job_id
			),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * Update job status and optionally record started_at.
	 *
	 * For STATUS_RUNNING transitions, started_at is set with CASE WHEN so the
	 * existing value (if any) is preserved in one query rather than a SELECT
	 * followed by an UPDATE.
	 *
	 * @since 1.0.0
	 * @param int    $job_id
	 * @param string $status One of the STATUS_* constants.
	 * @return bool
	 */
	public static function update_status( int $job_id, string $status ): bool {
		global $wpdb;

		$now = sadanalytics_now_utc();

		if ( self::STATUS_RUNNING === $status ) {
			return false !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->prepare(
					"UPDATE " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
					 SET status = %s,
					     started_at = CASE WHEN started_at IS NULL THEN %s ELSE started_at END,
					     updated_at = %s
					 WHERE id = %d",
					$status,
					$now,
					$now,
					$job_id
				)
			);
		}

		return false !== $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			SadAnalytics_DB_Helper::table( 'sync_jobs' ),
			array(
				'status'     => $status,
				'updated_at' => $now,
			),
			array( 'id' => $job_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Return the ID of the currently active (pending or running) job for a provider, if any.
	 *
	 * @since 1.0.0
	 * @param int $provider_id Provider row ID.
	 * @return int|null Job ID, or null when none active.
	 */
	public static function find_active_for_provider( int $provider_id ) {
		global $wpdb;

		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT id FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 WHERE provider_id = %d AND status IN (%s, %s, %s)
				 ORDER BY id DESC
				 LIMIT 1",
				$provider_id,
				self::STATUS_PENDING,
				self::STATUS_RUNNING,
				self::STATUS_PROCESSING
			)
		);

		return $id ? (int) $id : null;
	}

	/**
	 * Latest active (pending/running/processing) sync job id across ALL providers,
	 * or 0 when none is active. Used by the header sync pill so a sync on any
	 * provider (not just the primary) is reflected live.
	 *
	 * @since 1.2.0
	 * @return int
	 */
	public static function find_active_any(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 WHERE status IN (%s, %s, %s)
				 ORDER BY id DESC
				 LIMIT 1",
				self::STATUS_PENDING,
				self::STATUS_RUNNING,
				self::STATUS_PROCESSING
			)
		);

		return $id ? (int) $id : 0;
	}

	/**
	 * Whether an initial sync has ever started.
	 *
	 * True when at least one job has reached 'running' or 'completed' — a sync
	 * that was kicked off (mid-flight or finished) counts. A never-run history,
	 * or one with only failed/cancelled jobs, returns false. Used by the
	 * onboarding wizard to decide whether the Sync step is satisfied.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function has_run(): bool {
		// Request-scoped memo: the onboarding render path calls this up to 3×
		// per page (should_render → is_complete, step_progress, current_step).
		// The result is stable within a request (a sync only starts in a
		// separate AJAX request), so one query suffices.
		if ( null !== self::$has_run_cache ) {
			return self::$has_run_cache;
		}

		// Consult the memoized find_latest_state() row first. On a SadAnalytics admin
		// page render the header already fetched it for the sync pill, so this
		// answers the common case (newest job running/completed/processing)
		// for FREE -- one sync_jobs query serves both the pill and the
		// onboarding gate instead of two. When find_latest_state() has not
		// been called yet this request, it runs its own query here, same
		// query count as before.
		if ( self::has_run_from_row( self::find_latest_state() ) ) {
			self::$has_run_cache = true;
			return self::$has_run_cache;
		}

		// Fallback: the newest job is pending/failed/cancelled, but an OLDER
		// job may have completed. has_run_from_row() only inspects the newest
		// row, so its false does not mean no job has ever run -- re-check
		// across ALL jobs to preserve has_run()'s original semantics.
		global $wpdb;
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the three statuses are spread from self::HAS_RUN_STATUSES, which the sniff counts as one.
				"SELECT 1 FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . " WHERE status IN (%s, %s, %s) LIMIT 1",
				...self::HAS_RUN_STATUSES
			)
		);

		self::$has_run_cache = (bool) $found;
		return self::$has_run_cache;
	}

	/**
	 * Whether the provider has at least one completed FULL sync.
	 *
	 * Used by SadAnalytics_Sync_Manager::resolve_sync_type() to promote an incremental
	 * request to a full sync on a fresh install so metrics are never published
	 * from a partially-populated database.
	 *
	 * @since 1.0.0
	 * @param int $provider_id Provider row ID from wp_sadanalytics_providers.
	 * @return bool
	 */
	public static function has_completed_full( int $provider_id ): bool {
		global $wpdb;
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT id FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 WHERE provider_id = %d AND status = %s AND sync_type = %s
				 LIMIT 1",
				$provider_id,
				self::STATUS_COMPLETED,
				self::TYPE_FULL
			)
		);
		return null !== $found;
	}

	/**
	 * Pure: whether the given latest-job row already satisfies has_run().
	 *
	 * Lets a caller that already fetched find_latest_state() (the SadAnalytics admin
	 * header, for the sync pill) answer the has-run question for the common
	 * case (newest job running/completed/processing) without a second query.
	 * No DB access here -- callers MUST fall back to has_run() when this
	 * returns false, to preserve has_run()'s exact semantics: has_run()
	 * matches ANY job in running/completed/processing, not just the newest,
	 * so a newest job that is pending/failed/cancelled while an OLDER job
	 * completed would otherwise be missed.
	 *
	 * @since 1.2.9
	 * @param array|null $row Latest job row (must carry a 'status' key), or null.
	 * @return bool
	 */
	public static function has_run_from_row( ?array $row ): bool {
		if ( empty( $row['status'] ) ) {
			return false;
		}
		return in_array( (string) $row['status'], self::HAS_RUN_STATUSES, true );
	}

	/**
	 * Return the latest sync job as a slim row (id, status, completed_at).
	 *
	 * Used by the persistent SadAnalytics header partial to render the sync pill in ONE
	 * query (previously find_latest_id() + find($id) = 2 queries). The same
	 * row also feeds the Dashboard/Cohorts footer "Last synced" caption when
	 * the job is in a terminal state, and is reused by has_run() (see there)
	 * so an admin page render can share ONE query between the pill and the
	 * onboarding gate instead of firing it twice.
	 *
	 * Request-scoped memo: the newest job cannot change within a single page
	 * render -- a sync only starts in a separate (AJAX) request -- so the
	 * first call's row is reused for every subsequent call this request.
	 *
	 * @since 1.0.0
	 * @return array|null { id:int, status:string, completed_at:?string } or null.
	 */
	public static function find_latest_state(): ?array {
		if ( self::$latest_state_fetched ) {
			return self::$latest_state_row;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_row(
			"SELECT id, status, completed_at
			 FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
			 ORDER BY id DESC LIMIT 1",
			ARRAY_A
		);

		self::$latest_state_row     = $found ?: null;
		self::$latest_state_fetched = true;

		return self::$latest_state_row;
	}

	/**
	 * Return the most recent job in any terminal state (completed/failed/cancelled).
	 *
	 * Used by the settings page bootstrap to render the "last sync" panel
	 * without two separate queries for the pending-and-terminal cases.
	 *
	 * @since 1.0.0
	 * @return array|null Subset of columns relevant to the UI, or null when none exist.
	 */
	public static function find_latest_terminal(): ?array {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT id, status, started_at, completed_at, items_processed, error_message
				 FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 WHERE status IN (%s, %s, %s)
				 ORDER BY id DESC LIMIT 1",
				self::STATUS_COMPLETED,
				self::STATUS_FAILED,
				self::STATUS_CANCELLED
			),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * Persist the pagination cursor after each batch page.
	 *
	 * @since 1.0.0
	 * @param int         $job_id
	 * @param string|null $cursor Opaque cursor, or null when the step is exhausted.
	 * @return bool
	 */
	public static function save_cursor( int $job_id, ?string $cursor ): bool {
		global $wpdb;

		return false !== $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			SadAnalytics_DB_Helper::table( 'sync_jobs' ),
			array(
				'step_cursor' => $cursor,
				'updated_at'  => sadanalytics_now_utc(),
			),
			array( 'id' => $job_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Write the human-readable current step label for display in the UI.
	 *
	 * Guarded to only UPDATE when the value actually changes (audit B5.2) — the
	 * 4 fetch sync classes call this at the top of every process_batch() page,
	 * so on a resumed same-step page (the common case) this is now a genuine
	 * no-op: zero rows affected, no write. A changed value still updates
	 * current_step + updated_at exactly as before. Returns true either way
	 * (idempotent success) — 0 rows affected because the value already matches
	 * is not a failure.
	 *
	 * @since 1.0.0
	 * @param int    $job_id
	 * @param string $step e.g. 'customers', 'subscriptions'.
	 * @return bool
	 */
	public static function set_current_step( int $job_id, string $step ): bool {
		global $wpdb;

		return false !== $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			"UPDATE " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
			 SET current_step = %s,
			     updated_at = %s
			 WHERE id = %d AND ( current_step IS NULL OR current_step <> %s )",
			$step,
			sadanalytics_now_utc(),
			$job_id,
			$step
		) );
	}

	/**
	 * Increment items_processed after each batch page.
	 *
	 * Uses a single UPDATE with arithmetic to avoid race conditions if two AS
	 * workers ever ran concurrently (which AS prevents by design, but extra safety).
	 *
	 * @since 1.0.0
	 * @since 1.2.34 Corrected: this touches `items_processed` and `updated_at`
	 *               only. `completed_steps` is advanced by
	 *               increment_completed_step() below, once per STEP rather than
	 *               once per page.
	 * @param int $job_id
	 * @param int $items_count Items successfully processed in this page.
	 * @return bool
	 */
	public static function increment_progress( int $job_id, int $items_count ): bool {
		global $wpdb;

		return false !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prepare(
				"UPDATE " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 SET items_processed = items_processed + %d,
				     updated_at = %s
				 WHERE id = %d",
				$items_count,
				sadanalytics_now_utc(),
				$job_id
			)
		);
	}

	/**
	 * Increment completed_steps by one when a batch step finishes all its pages.
	 *
	 * Called once per step in on_complete(), not per batch page.
	 *
	 * @since 1.0.0
	 * @param int $job_id
	 * @return bool
	 */
	public static function increment_completed_step( int $job_id ): bool {
		global $wpdb;

		return false !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prepare(
				"UPDATE " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 SET completed_steps = completed_steps + 1,
				     updated_at = %s
				 WHERE id = %d",
				sadanalytics_now_utc(),
				$job_id
			)
		);
	}

	/**
	 * Increment error_count and record the latest error message.
	 *
	 * @since 1.0.0
	 * @param int    $job_id
	 * @param string $message Exception message from the failed batch.
	 * @return bool
	 */
	public static function increment_errors( int $job_id, string $message = '' ): bool {
		global $wpdb;

		return false !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prepare(
				"UPDATE " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 SET error_count   = error_count + 1,
				     error_message = %s,
				     updated_at    = %s
				 WHERE id = %d",
				$message,
				sadanalytics_now_utc(),
				$job_id
			)
		);
	}

	/**
	 * Compare-and-swap status transition. Sets $to only when the row is still
	 * in $from, so a concurrently-cancelled job cannot be resurrected. Mirrors
	 * the optimistic-lock pattern in SadAnalytics_Batch_Processor::run().
	 *
	 * @since 1.1.0
	 * @param int    $job_id Job row ID.
	 * @param string $from   Required current status.
	 * @param string $to     New status.
	 * @return bool True when exactly one row matched and was updated.
	 */
	public static function transition( int $job_id, string $from, string $to ): bool {
		global $wpdb;
		$now = sadanalytics_now_utc();

		if ( self::STATUS_COMPLETED === $to ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$updated = $wpdb->query( $wpdb->prepare(
				"UPDATE " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 SET status = %s, completed_at = %s, updated_at = %s
				 WHERE id = %d AND status = %s",
				$to, $now, $now, $job_id, $from
			) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$updated = $wpdb->query( $wpdb->prepare(
				"UPDATE " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 SET status = %s, updated_at = %s
				 WHERE id = %d AND status = %s",
				$to, $now, $job_id, $from
			) );
		}

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Atomically cancel a job if it is still in a non-terminal state.
	 *
	 * Issues a single UPDATE … WHERE status IN (pending, running, processing)
	 * so a job that races from RUNNING to PROCESSING between iterations cannot
	 * be missed, and a job already in a terminal state (completed/failed/
	 * cancelled) is never overwritten.
	 *
	 * @since 1.1.0
	 * @param int $job_id Job row ID.
	 * @return bool True when exactly one row was actually cancelled.
	 */
	public static function cancel( int $job_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 SET status = %s, updated_at = %s
				 WHERE id = %d AND status IN (%s, %s, %s)",
				self::STATUS_CANCELLED,
				sadanalytics_now_utc(),
				$job_id,
				self::STATUS_PENDING,
				self::STATUS_RUNNING,
				self::STATUS_PROCESSING
			)
		);
		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Bump updated_at to now — the watchdog heartbeat. Called by every
	 * post-sync stage action so a live-but-slow job is not judged stalled.
	 *
	 * @since 1.1.0
	 * @param int $job_id Job row ID.
	 * @return void
	 */
	public static function touch( int $job_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update(
			SadAnalytics_DB_Helper::table( 'sync_jobs' ),
			array( 'updated_at' => sadanalytics_now_utc() ),
			array( 'id' => $job_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Return { id, updated_at } for the active (pending/running/processing) job
	 * of a provider, or null. Used by the sync-start watchdog to detect and
	 * supersede a stalled job.
	 *
	 * @since 1.1.0
	 * @param int $provider_id Provider row ID.
	 * @return array|null
	 */
	public static function find_active_state_for_provider( int $provider_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, updated_at FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 WHERE provider_id = %d AND status IN (%s, %s, %s)
				 ORDER BY id DESC LIMIT 1",
				$provider_id,
				self::STATUS_PENDING,
				self::STATUS_RUNNING,
				self::STATUS_PROCESSING
			),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Mark the job as failed, recording the terminal error message and completion time.
	 *
	 * Prefer this over a bare update_status( STATUS_FAILED ) call so that
	 * error_message and completed_at are always written together atomically.
	 *
	 * @since 1.0.0
	 * @param int    $job_id        Job row ID.
	 * @param string $error_message Human-readable reason for failure.
	 * @return void
	 */
	public static function fail( int $job_id, string $error_message = '' ): void {
		global $wpdb;

		$now = sadanalytics_now_utc();

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			SadAnalytics_DB_Helper::table( 'sync_jobs' ),
			array(
				'status'        => self::STATUS_FAILED,
				'error_message' => $error_message,
				'completed_at'  => $now,
				'updated_at'    => $now,
			),
			array( 'id' => $job_id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

}
