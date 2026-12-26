<?php
/**
 * Cohort retention calculator.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Cohort_Calculator
 *
 * Computes monthly cohort retention curves and the headline retention_90day metric.
 *
 * Invoked explicitly after every metrics run via the chain: sync → metrics → cohorts.
 * Called by SadAnalytics_Post_Sync (STAGE_COHORTS) and SadAnalytics_Recalc::recalc(). Writes one row per
 * (cohort_month, period_offset) pair into `wp_sadanalytics_cohorts`, then pools the latest
 * mature M3 cohorts into the `retention_90day` row in `wp_sadanalytics_metrics`.
 *
 * Locked invariants (audit 2026-05-20):
 *   - Sticky denominator: `subscribers_start` is written once and never overwritten.
 *     The UPSERT updates only `subscribers_retained`, `retention_rate`, `updated_at`.
 *   - Cohort scope: only customers whose first successful payment is in month M AND
 *     who have at least one subscription started by then count, FIRST_CHARGE_LEAD_DAYS
 *     of slack included. This excludes one-off product buyers who later subscribed.
 *   - A customer who subscribed before the stored history began is in no cohort: their
 *     first stored payment is not their first (@since 1.3.5).
 *   - Native + detected subscriptions both count (matches Phase 11 active_subscribers).
 *   - M0 retention is 100% by definition.
 *   - Future-period rows are inserted with NULL `subscribers_retained` and become
 *     real numbers on subsequent runs once the observation month elapses.
 *
 * Query budget per one-shot run (calculate_all()): the anchor+base
 * M3 conditional-aggregation read (fetch_cohort_matrix), the sticky-denominator
 * read (existing_cohort_starts), the multi-row cohort UPSERT, and the
 * retention_90day SELECT+UPSERT. The conditional-aggregation pattern in
 * fetch_cohort_matrix() collapses what would naively be 24 per-month lookups
 * + 96 per-(month,period) retention counts into set-based queries. This
 * budget is UNCHANGED by 1.2.31's resumable cohort_batch(): the matrix is
 * fetched once per run (carried across slices), not once per slice. A sliced
 * run pays a small additional (existing_cohort_starts + bulk_upsert) round
 * trip per EXTRA slice beyond the first -- see cohort_batch()'s docblock.
 * This is the calculation pipeline's own budget, separate from the Cohorts
 * admin page's <=3-query render budget (docs/reference.md), which reads only
 * the already-stored wp_sadanalytics_cohorts/wp_sadanalytics_metrics rows.
 *
 * revenue_retained (the former GRR/NRR dollar-retention pipeline, "Tier B")
 * was removed 1.2.33+review-implementation: nothing reads it after Tier A's
 * removal. The column stays in the schema (nullable) and new rows carry
 * SQL NULL; ON DUPLICATE KEY UPDATE no longer touches it, so a stored
 * historical value survives future re-touches instead of being nulled.
 *
 * @since 1.0.0
 */
class SadAnalytics_Cohort_Calculator {

	/**
	 * Cohort observation periods in months. M0 is definitional (always 100%);
	 * the remaining periods are the points where retention is materially measured.
	 *
	 * @since 1.0.0
	 */
	const RETENTION_PERIODS = array( 0, 1, 3, 6, 12 );

	/**
	 * How long before the subscription starts its first charge may be recorded, in days.
	 * Some membership plugins charge the card first and create the subscription next.
	 *
	 * @since 1.3.5
	 */
	const FIRST_CHARGE_LEAD_DAYS = 1;

	/**
	 * Which rule decides who is in a cohort: the plugin version that last changed it.
	 *
	 * A half-finished run stores its counts between slices (see cohort_batch()), and a
	 * stored cohort size is never overwritten. Change this with the rule, so that a run
	 * started before an update counts again instead of storing sizes by the old rule. That
	 * is all it does: the sizes already stored need clearing too, as migrate_1_20() in
	 * SadAnalytics_Activator does.
	 *
	 * @since 1.3.5
	 */
	const MEMBERSHIP_RULE = '1.3.5';

	/**
	 * Number of trailing months to compute cohorts for.
	 *
	 * @since 1.0.0
	 */
	const COHORT_WINDOW_MONTHS = 24;

	/**
	 * Period offset used as the basis for the retention_90day rollup metric.
	 *
	 * @since 1.0.0
	 */
	const RETENTION_90DAY_PERIOD = 3;

	/**
	 * Minimum mature cohort count required to publish a retention_90day value.
	 * Below this, the metric is written as SQL NULL with `insufficient_data: true`.
	 *
	 * @since 1.0.0
	 */
	const RETENTION_90DAY_MIN_COHORTS = 3;

	/**
	 * Minimum pooled subscriber count required to publish a retention_90day value.
	 * Below this, the metric is written as SQL NULL with `insufficient_data: true`.
	 * Lowered from 30 (1.2.30): the fixed 6-cohort lookback rarely supplied 30
	 * pooled subscribers on a real low-signup-rate site, showing a misleading
	 * "not enough history" message that would never self-resolve. 20 pairs with
	 * the new adaptive lookback (RETENTION_90DAY_MAX_MONTHS), which reaches
	 * further back for the sample instead of giving up after 6 cohorts.
	 *
	 * @since 1.0.0
	 */
	const RETENTION_90DAY_MIN_SUBSCRIBERS = 20;

	/**
	 * Maximum number of trailing months the adaptive retention_90day pooling
	 * will reach back to satisfy RETENTION_90DAY_MIN_SUBSCRIBERS. Bounds the
	 * lookback so a very old / very slow site does not pool across its entire
	 * history.
	 *
	 * @since 1.2.30
	 */
	const RETENTION_90DAY_MAX_MONTHS = 24;

	/**
	 * Metric key written to `wp_sadanalytics_metrics` for the pooled 90-day retention rate.
	 *
	 * @since 1.0.0
	 */
	const RETENTION_90DAY_METRIC_KEY = 'retention_90day';

	/**
	 * Hook registration entry point. Called once from SadAnalytics_Core::init_hooks().
	 *
	 * The sadanalytics_metrics_calculated auto-listener was removed when the cohort step
	 * was decoupled from the metrics hook (B7). Cohorts are now invoked
	 * explicitly by SadAnalytics_Post_Sync (STAGE_COHORTS) and by SadAnalytics_Recalc::recalc(),
	 * so they still run on every code path that needs them. Registration is kept
	 * as a no-op for registration symmetry (SadAnalytics_Core still calls init()).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function init(): void {
		// No-op: cohort calc is invoked explicitly by SadAnalytics_Post_Sync and
		// SadAnalytics_Recalc::recalc() rather than via the metrics hook.
	}

	/**
	 * Named static dispatcher for the sadanalytics_metrics_calculated action.
	 *
	 * Instantiating inside the dispatcher keeps the registered callback removable
	 * via remove_action() — anonymous closures with `new self()` inline cannot.
	 *
	 * @since 1.0.0
	 * @param int $provider_id Provider row ID passed by the metrics calculator.
	 * @return void
	 */
	public static function on_metrics_calculated( int $provider_id ): void {
		( new self() )->calculate_all( $provider_id );
	}

	/**
	 * Cohort months processed per resumable slice.
	 *
	 * @since 1.2.31
	 */
	const COHORT_BATCH = 12;

	/**
	 * Compute all cohort rows + retention_90day for a single provider.
	 *
	 * Idempotent — re-running produces the same rows except for `updated_at`
	 * (and `subscribers_retained` for periods that have newly matured between
	 * runs). `subscribers_start` is sticky; late-arriving data does NOT shift
	 * the original denominator.
	 *
	 * Thin wrapper over cohort_batch() + finalize_rollups() so a direct caller
	 * (SadAnalytics_Recalc::recalc(), this class's own tests) and the resumable
	 * SadAnalytics_Post_Sync::STAGE_COHORTS stage can never disagree about what a
	 * complete cohort run does.
	 *
	 * @since 1.0.0
	 * @since 1.2.31 Reimplemented on top of cohort_batch()/finalize_rollups()
	 *               (spec L4) instead of calling fetch_cohort_matrix() /
	 *               compute_cohort_revenue() / build_cohort_rows() /
	 *               bulk_upsert_cohorts() directly.
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	public function calculate_all( int $provider_id ): void {
		if ( $provider_id <= 0 ) {
			return;
		}

		$cursor = 0;
		$carry  = array();
		do {
			// PHP_INT_MAX: no deadline. This wrapper runs to completion for
			// direct callers and tests, mirroring SadAnalytics_Trial_Payment_Linker::
			// link_all()'s use of the same sentinel. The post-sync stage uses
			// cohort_batch() with a real budget deadline instead.
			$res    = $this->cohort_batch( $provider_id, $cursor, PHP_INT_MAX, $carry );
			$cursor = (int) $res['cursor'];
			$carry  = (array) $res['carry'];
		} while ( empty( $res['done'] ) );

		$this->finalize_rollups( $provider_id );
	}

	/**
	 * Process one bounded slice of this provider's cohort months.
	 *
	 * The matrix is fetched ONCE, on the first slice, and carried. It is a
	 * whole-window operation: fetch_cohort_matrix() is one set-based GROUP BY
	 * over ALL months, and does not get cheaper when narrowed to a slice.
	 * Re-running it per slice would defeat the whole point of slicing:
	 * consuming 12 of its ~24 possible rows costs exactly what consuming all
	 * of them costs. So it is computed once here, against the FULL month
	 * list, and narrowed to each slice's months with no further queries.
	 *
	 * Partial writes are safe here, unlike the metrics stage: bulk_upsert_cohorts()
	 * is an idempotent upsert and subscribers_start is sticky, so a replayed slice
	 * converges.
	 *
	 * @since 1.2.31
	 * @since 1.3.5 A run whose carried counts were made by another MEMBERSHIP_RULE
	 *               starts again from the first month.
	 * @param int   $provider_id Provider row id.
	 * @param int   $cursor      Index into the carried month list (0 to start).
	 * @param float $deadline    microtime(true) wall-clock deadline.
	 * @param array $carry       Running state from the previous slice.
	 * @return array{done:bool,cursor:int,carry:array}
	 */
	public function cohort_batch( int $provider_id, int $cursor, $deadline, array $carry ): array {
		// FIRST SLICE ONLY (or a run carried over from another MEMBERSHIP_RULE;
		// 1.3.4 stored true here): resolve the matrix and freeze the run's clock.
		// $today / $now must also be carried -- build_cohort_rows() takes
		// them, and a run that straddled midnight would otherwise mature a
		// period halfway through and produce rows a one-shot run never would.
		if ( self::MEMBERSHIP_RULE !== ( $carry['captured'] ?? null ) ) {
			$cursor      = 0;
			$matrix_rows = $this->fetch_cohort_matrix( $provider_id );
			// fetch_cohort_matrix() returns a plain, month-ORDERED list, NOT
			// keyed by cohort_month (its docblock was corrected to say so --
			// every existing caller extracts cohort_month from each row instead
			// of relying on the array key). Re-key it here, once, so this
			// method's per-slice narrowing below can look a month up in O(1)
			// by its real 'Y-m' string instead of a numeric list index.
			$months = array_column( $matrix_rows, 'cohort_month' );
			$matrix = array_combine( $months, $matrix_rows );
			$carry  = array(
				'captured' => self::MEMBERSHIP_RULE,
				'matrix'   => $matrix,
				'months'   => $months,
				'today'    => gmdate( 'Y-m-d' ),
				'now'      => sadanalytics_now_utc(),
			);
		}

		$months = (array) $carry['months'];
		$total  = count( $months );
		if ( 0 === $total ) {
			return array( 'done' => true, 'cursor' => 0, 'carry' => $carry );
		}

		/**
		 * Cohort months processed per resumable slice.
		 *
		 * @since 1.2.31
		 * @param int $limit Default self::COHORT_BATCH.
		 */
		$limit = max( 1, (int) apply_filters( 'sadanalytics_cohorts_batch', self::COHORT_BATCH ) );

		do {
			$slice_months = array_slice( $months, $cursor, $limit );
			if ( empty( $slice_months ) ) {
				return array( 'done' => true, 'cursor' => $cursor, 'carry' => $carry );
			}

			// Narrow the CARRIED matrix to this slice. No new queries.
			$slice_matrix = array();
			foreach ( $slice_months as $month ) {
				if ( isset( $carry['matrix'][ $month ] ) ) {
					$slice_matrix[ $month ] = $carry['matrix'][ $month ];
				}
			}

			$rows = $this->build_cohort_rows(
				$provider_id,
				$slice_matrix,
				(string) $carry['today'],
				(string) $carry['now']
			);
			$this->bulk_upsert_cohorts( $rows );

			$cursor += count( $slice_months );
			if ( $cursor >= $total ) {
				return array( 'done' => true, 'cursor' => $cursor, 'carry' => $carry );
			}
		} while ( microtime( true ) < $deadline );

		return array( 'done' => false, 'cursor' => $cursor, 'carry' => $carry );
	}

	/**
	 * The whole-set rollup plus the completion hook. Runs ONCE, after the
	 * final cohort slice -- the rollup reads back stored cohort rows, so
	 * running it mid-walk would compute retention_90day from an incomplete set.
	 *
	 * Shared by SadAnalytics_Post_Sync::STAGE_COHORTS and calculate_all() so the two can
	 * never disagree about what "done" means.
	 *
	 * @since 1.2.31
	 * @param int $provider_id Provider row id.
	 * @return void
	 */
	public function finalize_rollups( int $provider_id ): void {
		$this->calculate_retention_90day( $provider_id );

		/**
		 * Fires after every cohort row + the retention_90day metric for a
		 * provider have been written.
		 *
		 * REGISTER THIS AT ARITY 2. The payload is intentionally empty — every
		 * piece of information this hook carries is $provider_id, the SECOND
		 * argument. WordPress defaults add_action() to arity 1, so a listener
		 * that does not ask for two arguments receives array() and can reach
		 * nothing at all, silently.
		 *
		 * @since 1.0.0
		 * @since 1.2.33 Gained the (empty) leading array payload for contract
		 *                consistency; $provider_id moved from first to second.
		 * @param array $payload     Empty; reserved for future fields.
		 * @param int   $provider_id Provider row ID.
		 */
		do_action( 'sadanalytics_cohorts_calculated', array(), $provider_id );
	}

	// -------------------------------------------------------------------------
	// Cohort matrix — single mega-query
	// -------------------------------------------------------------------------

	/**
	 * Fetch the cohort matrix for the window in a single set-based query.
	 *
	 * Conditional aggregation produces, per cohort_month: the cohort size plus
	 * the retained-customer count at each of the four measured periods
	 * (M1/M3/M6/M12). The inner derived table identifies cohort customers
	 * via the locked rule — first successful payment in window AND a
	 * subscription started by then (FIRST_CHARGE_LEAD_DAYS of slack included),
	 * leaving out customers who subscribed before the stored history began.
	 *
	 * The EXISTS subquery lives inside HAVING so it can reference
	 * MIN(p.payment_date) from the outer aggregation; MySQL evaluates HAVING
	 * after GROUP BY aggregates resolve. provider_id is bound as a literal in
	 * that subquery (not correlated as p.provider_id): after GROUP BY
	 * p.customer_id only grouped or aggregated columns are resolvable in
	 * HAVING, so the raw p.provider_id raises "Unknown column" on MySQL 8.
	 *
	 * Revenue (rev_base/rev_N) is NOT computed here; the dollar-retention
	 * reconstruction ("Tier B") that used to populate it was removed
	 * 1.2.33+review-implementation (nothing read it after Tier A's removal).
	 *
	 * @since 1.0.0
	 * @since 1.2.27 Removed the rev_* SUM columns (superseded by the now-removed compute_cohort_revenue()).
	 * @since 1.2.31 Corrected this docblock: the return is NOT keyed by
	 *               cohort_month, despite what it used to say here. It is a
	 *               plain, sequential, month-ORDERED list (ORDER BY
	 *               a.anchor_month) -- every existing caller (build_cohort_rows())
	 *               already reads `cohort_month` from each row's own value,
	 *               never from the array key. A caller that genuinely needs a
	 *               cohort_month => row map must build it itself, e.g.
	 *               `array_combine( array_column( $rows, 'cohort_month' ), $rows )`
	 *               (see SadAnalytics_Cohort_Calculator::cohort_batch()). The old
	 *               "keyed by cohort_month" claim was never true and cost real
	 *               time: it is what led cohort_batch()'s carry to be built on
	 *               array_keys() instead, which silently zeroed
	 *               revenue_retained until a pre-existing test caught it.
	 * @since 1.3.5  Leaves out customers older than the stored history, and counts
	 *               one whose first charge came just before their subscription.
	 * @param int $provider_id Provider row ID.
	 * @return array<int, array<string, string>> Sequential list of rows, ordered by cohort_month ascending. NOT keyed by cohort_month.
	 */
	private function fetch_cohort_matrix( int $provider_id ): array {
		global $wpdb;

		$earliest       = $this->earliest_cohort_month();
		$before_history = SadAnalytics_List_Sql::started_before_history_subquery();

		// The derived table `a` (the cohort anchor, the rule in the docblock) came from
		// cohort_anchor_derived_sql() until 1.3.2, which had this statement as its only
		// caller (a static SQL check cannot see inside SQL a method returns). Its
		// placeholders, in order: the payments table, the provider id, the succeeded
		// status, the earliest month, the subscriptions table, the provider id and the
		// lead days; then the outer join's subscriptions table and provider id. Pinned by
		// Test_SQL_Seams_Readers::test_the_cohort_matrix_binds_each_placeholder_to_its_value().
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$before_history} is SadAnalytics_List_Sql::started_before_history_subquery(), the shared rule for who was already a customer, kept as one definition; the statement's own tables and values are placeholders.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.anchor_month AS cohort_month,
				        COUNT( DISTINCT a.customer_id ) AS cohort_size,
				        COUNT( DISTINCT CASE
				            WHEN s.started_at <= DATE_ADD( STR_TO_DATE( CONCAT( a.anchor_month, '-01' ), '%%Y-%%m-%%d' ), INTERVAL 1 MONTH )
				             AND ( s.cancelled_at IS NULL OR s.cancelled_at > DATE_ADD( STR_TO_DATE( CONCAT( a.anchor_month, '-01' ), '%%Y-%%m-%%d' ), INTERVAL 1 MONTH ) )
				            THEN s.customer_id END ) AS r_1,
				        COUNT( DISTINCT CASE
				            WHEN s.started_at <= DATE_ADD( STR_TO_DATE( CONCAT( a.anchor_month, '-01' ), '%%Y-%%m-%%d' ), INTERVAL 3 MONTH )
				             AND ( s.cancelled_at IS NULL OR s.cancelled_at > DATE_ADD( STR_TO_DATE( CONCAT( a.anchor_month, '-01' ), '%%Y-%%m-%%d' ), INTERVAL 3 MONTH ) )
				            THEN s.customer_id END ) AS r_3,
				        COUNT( DISTINCT CASE
				            WHEN s.started_at <= DATE_ADD( STR_TO_DATE( CONCAT( a.anchor_month, '-01' ), '%%Y-%%m-%%d' ), INTERVAL 6 MONTH )
				             AND ( s.cancelled_at IS NULL OR s.cancelled_at > DATE_ADD( STR_TO_DATE( CONCAT( a.anchor_month, '-01' ), '%%Y-%%m-%%d' ), INTERVAL 6 MONTH ) )
				            THEN s.customer_id END ) AS r_6,
				        COUNT( DISTINCT CASE
				            WHEN s.started_at <= DATE_ADD( STR_TO_DATE( CONCAT( a.anchor_month, '-01' ), '%%Y-%%m-%%d' ), INTERVAL 12 MONTH )
				             AND ( s.cancelled_at IS NULL OR s.cancelled_at > DATE_ADD( STR_TO_DATE( CONCAT( a.anchor_month, '-01' ), '%%Y-%%m-%%d' ), INTERVAL 12 MONTH ) )
				            THEN s.customer_id END ) AS r_12
				 FROM ( SELECT p.customer_id, DATE_FORMAT( MIN( p.payment_date ), '%%Y-%%m' ) AS anchor_month
			     FROM %i p
			     WHERE p.provider_id = %d AND p.customer_id IS NOT NULL
			       AND p.is_refunded = 0 AND p.status = %s
			       AND p.customer_id NOT IN ( SELECT bh.customer_id FROM {$before_history} bh )
			     GROUP BY p.customer_id
			     HAVING DATE_FORMAT( MIN( p.payment_date ), '%%Y-%%m' ) >= %s
			        AND EXISTS (
			            SELECT 1 FROM %i s
			            WHERE s.customer_id = p.customer_id AND s.provider_id = %d
			              AND s.started_at <= DATE_ADD( MIN( p.payment_date ), INTERVAL %d DAY )
			        )
			 ) a
				 INNER JOIN %i s
				     ON s.customer_id = a.customer_id
				    AND s.provider_id = %d
				 GROUP BY a.anchor_month
				 ORDER BY a.anchor_month",
				SadAnalytics_DB_Helper::table( 'payments' ),
				$provider_id,
				SadAnalytics_Payment_Status::SUCCEEDED,
				$earliest,
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id,
				self::FIRST_CHARGE_LEAD_DAYS,
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// get_results() returns null on DB error; array_column() on null would
		// TypeError under PHP 8, so coalesce to an empty array here.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Earliest cohort month (YYYY-MM) inside the configured window.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function earliest_cohort_month(): string {
		$dt = new DateTime( 'now', new DateTimeZone( 'UTC' ) );
		$dt->modify( '-' . ( self::COHORT_WINDOW_MONTHS - 1 ) . ' month' );
		return $dt->format( 'Y-m' );
	}

	/**
	 * First day of the month $period_months after $cohort_month, as 'YYYY-MM-DD'.
	 *
	 * The observation date is the start-of-month boundary at which retention is
	 * evaluated — NOT today, NOT a daily timestamp.
	 *
	 * @since 1.0.0
	 * @param string $cohort_month  'YYYY-MM' format.
	 * @param int    $period_months Number of months to add.
	 * @return string 'YYYY-MM-DD' format (always the first of the month).
	 */
	private function observation_date( string $cohort_month, int $period_months ): string {
		$dt = new DateTime( $cohort_month . '-01', new DateTimeZone( 'UTC' ) );
		$dt->modify( '+' . $period_months . ' month' );
		return $dt->format( 'Y-m-01' );
	}

	// -------------------------------------------------------------------------
	// Row building + bulk upsert
	// -------------------------------------------------------------------------

	/**
	 * Frozen cohort denominators: cohort_month => subscribers_start, read from the
	 * already-stored M0 rows. Empty on the first run for a provider. Used to keep the
	 * sticky denominator (locked, phase12) authoritative when re-computing after a
	 * backfill of first-payers.
	 *
	 * @since 1.2.12
	 * @param int $provider_id Provider row ID.
	 * @return array<string,int>
	 */
	private function existing_cohort_starts( int $provider_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cohort_month, subscribers_start
				 FROM %i
				 WHERE provider_id = %d AND period_offset = 0",
				SadAnalytics_DB_Helper::table( 'cohorts' ),
				$provider_id
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['cohort_month'] ] = (int) $r['subscribers_start'];
		}
		return $out;
	}

	/**
	 * Expand the per-month matrix into the per-(month, period) row list that
	 * `wp_sadanalytics_cohorts` stores. Future periods (observation date still in the
	 * future) get NULL `subscribers_retained`; the dashboard renders these as
	 * pending slots.
	 *
	 * `revenue_retained` is always written as SQL NULL: the dollar-retention
	 * reconstruction ("Tier B") that used to populate it was removed
	 * 1.2.33+review-implementation, since nothing reads the column after
	 * Tier A's removal. bulk_upsert_cohorts() no longer includes the column
	 * in its ON DUPLICATE KEY UPDATE, so this NULL only ever applies to a
	 * row's first INSERT and never overwrites a value stored before this
	 * pipeline was removed.
	 *
	 * @since 1.0.0
	 * @since 1.2.33+review-implementation Revenue reconstruction ("Tier B")
	 *               removed; `revenue_retained` is now always literal null.
	 * @param int                                $provider_id Provider row ID.
	 * @param array<int, array<string, string>>  $matrix      Output of fetch_cohort_matrix().
	 * @param string                             $today       gmdate('Y-m-d') captured once.
	 * @param string                             $now         sadanalytics_now_utc() captured once.
	 * @return array<int, array<string, mixed>> Row tuples ready for bulk upsert.
	 */
	private function build_cohort_rows( int $provider_id, array $matrix, string $today, string $now ): array {
		$rows = array();

		// Sticky denominator (locked decision, phase12): once a cohort is first
		// written its subscribers_start is frozen. Read that frozen size and compute
		// BOTH the retained count (capped at it) and the rate against it, so a later
		// backfill of first-payers can never make the stored row self-inconsistent
		// (retention_rate != retained/start) or push retention above 100%.
		$frozen = $this->existing_cohort_starts( $provider_id );

		foreach ( $matrix as $matrix_row ) {
			$month      = (string) $matrix_row['cohort_month'];
			$fresh_size = (int) $matrix_row['cohort_size'];

			if ( $fresh_size <= 0 ) {
				continue;
			}

			$size = isset( $frozen[ $month ] ) ? $frozen[ $month ] : $fresh_size;

			foreach ( self::RETENTION_PERIODS as $period ) {
				if ( 0 === $period ) {
					// M0 is 100% by definition — every cohort member is, by
					// definition, present at the start of their own cohort month.
					$retained = $size;
				} else {
					$obs_date = $this->observation_date( $month, $period );
					if ( $obs_date > $today ) {
						$retained = null;
					} else {
						$retained = min( (int) ( $matrix_row[ 'r_' . $period ] ?? 0 ), $size );
					}
				}

				// Divisor floor (binding standard: max(1,…) on any divisor). The
				// $fresh_size <= 0 guard above covers only the FRESH branch, while
				// $size prefers the FROZEN value read back from wp_sadanalytics_cohorts —
				// which that guard never sees, and which on PHP 8 makes this a
				// fatal DivisionByZeroError rather than a degraded number.
				//
				// Floored at the DIVISOR, not on $size, deliberately: flooring
				// $size would also store subscribers_start = 1 and M0 retained = 1,
				// inventing a subscriber and reporting 100% for an empty cohort.
				$rate = ( null !== $retained ) ? round( $retained / max( 1, $size ) * 100, 4 ) : 0.0;

				$rows[] = array(
					'provider_id'          => $provider_id,
					'cohort_month'         => $month,
					'period_offset'        => $period,
					'subscribers_start'    => $size,
					'subscribers_retained' => $retained,
					'revenue_retained'     => null,
					// DECIMAL(10,4) — rendered fixed-precision so MySQL never sees locale separators.
					'retention_rate'       => number_format( $rate, 4, '.', '' ),
					'updated_at'           => $now,
				);
			}
		}

		return $rows;
	}

	/**
	 * Multi-row INSERT … ON DUPLICATE KEY UPDATE into `wp_sadanalytics_cohorts`.
	 *
	 * NULL values are inlined as the SQL `NULL` literal; non-null values use
	 * %d (int) or %s (everything else) and pass through `$wpdb->prepare()`.
	 * The SET clause is restricted to `subscribers_retained` + `retention_rate`
	 * + `updated_at` so `subscribers_start` stays sticky (locked rule).
	 *
	 * @since 1.0.0
	 * @param array<int, array<string, mixed>> $rows Pre-built row tuples.
	 * @return void
	 */
	private function bulk_upsert_cohorts( array $rows ): void {
		if ( empty( $rows ) ) {
			return;
		}

		global $wpdb;

		$columns = array(
			'provider_id',
			'cohort_month',
			'period_offset',
			'subscribers_start',
			'subscribers_retained',
			'revenue_retained',
			'retention_rate',
			'updated_at',
		);

		$tuples = array();
		$values = array();

		foreach ( $rows as $row ) {
			$tuple = array();
			foreach ( $columns as $col ) {
				$val = $row[ $col ] ?? null;
				if ( null === $val ) {
					$tuple[] = 'NULL';
				} else {
					$tuple[] = is_int( $val ) ? '%d' : '%s';
					$values[] = $val;
				}
			}
			$tuples[] = '(' . implode( ', ', $tuple ) . ')';
		}

		$val_list = implode( ', ', $tuples );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$val_list} is the VALUES groups, built above per row from %d, %s and a literal NULL, which prepare() cannot bind; the table and the columns are %i placeholders and every value is a placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the replacements are passed as one array, and the column list's %i and each VALUES tuple's %d and %s are built one per column and one per non-null value, so the sniff cannot count them.
				"INSERT INTO %i (" . implode( ', ', array_fill( 0, count( $columns ), '%i' ) ) . ") VALUES {$val_list}
				 ON DUPLICATE KEY UPDATE
				    subscribers_retained = VALUES(subscribers_retained),
				    retention_rate       = VALUES(retention_rate),
				    updated_at           = VALUES(updated_at)",
				array_merge( array( SadAnalytics_DB_Helper::table( 'cohorts' ) ), $columns, $values )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	// -------------------------------------------------------------------------
	// Headline metric: retention_90day
	// -------------------------------------------------------------------------

	/**
	 * Pool mature cohorts newest-first, reaching back only as far as needed to
	 * hit the minimum sample (adaptive lookback). Rows are consumed in the
	 * given order and pooling stops once BOTH the cohort-count gate and the
	 * sample gate are met -- a dataset that CAN publish always publishes,
	 * rather than stopping the moment either gate alone is satisfied.
	 *
	 * @since 1.2.30
	 * @param array $rows        Newest-first rows: { cohort_month:'Y-m', ss:int, sr:int }.
	 * @param int   $min_subs    Minimum pooled subscribers_start to publish.
	 * @param int   $min_cohorts Minimum pooled cohort count to publish.
	 * @return array{cohort_count:int,total_start:int,total_retained:int,window_months:int,insufficient:bool,rate_bps:?int}
	 */
	public static function pool_adaptive( array $rows, int $min_subs, int $min_cohorts ): array {
		$count    = 0;
		$start    = 0;
		$retained = 0;
		$newest   = null;
		$oldest   = null;
		foreach ( $rows as $r ) {
			if ( $count >= $min_cohorts && $start >= $min_subs ) {
				break;
			}
			$count++;
			$start    += (int) $r['ss'];
			$retained += (int) $r['sr'];
			$month     = isset( $r['cohort_month'] ) ? (string) $r['cohort_month'] : '';
			$oldest    = $month;
			if ( null === $newest ) {
				$newest = $month;
			}
		}
		$insufficient = ( $count < $min_cohorts || $start < $min_subs );
		$months       = 0;
		if ( ! empty( $newest ) && ! empty( $oldest ) ) {
			$n      = array_map( 'intval', explode( '-', $newest ) );
			$o      = array_map( 'intval', explode( '-', $oldest ) );
			$months = ( $n[0] * 12 + $n[1] ) - ( $o[0] * 12 + $o[1] ) + 1;
		}
		return array(
			'cohort_count'   => $count,
			'total_start'    => $start,
			'total_retained' => $retained,
			'window_months'  => $months,
			'insufficient'   => $insufficient,
			'rate_bps'       => ( ! $insufficient && $start > 0 ) ? (int) round( $retained / $start * 10000 ) : null,
		);
	}

	/**
	 * The earliest cohort_month ('Y-m') a retention_90day pool may reach back
	 * to: RETENTION_90DAY_MAX_MONTHS trailing months, month-start anchored
	 * (matches gmdate('Y-m-01'), not "N*30 days ago", so the boundary lands on
	 * a calendar month regardless of today's day-of-month). Single source for
	 * the retention pooling window's lower bound -- BOTH
	 * calculate_retention_90day() (this class) and
	 * SadAnalytics_Metrics_Reader::get_combined_retention_90day() consume it, so the
	 * cap cannot silently diverge between the per-provider and combined paths.
	 *
	 * @since 1.2.30
	 * @return string 'Y-m'.
	 */
	public static function retention_window_start_month(): string {
		return gmdate( 'Y-m', strtotime( '-' . ( self::RETENTION_90DAY_MAX_MONTHS - 1 ) . ' months', strtotime( gmdate( 'Y-m-01' ) ) ) );
	}

	/**
	 * Pool mature M3 cohorts into a single weighted retention rate and write it
	 * to `wp_sadanalytics_metrics` as basis points (10000 = 100%). Pools adaptively
	 * (pool_adaptive()): reaches back up to RETENTION_90DAY_MAX_MONTHS trailing
	 * months, stopping as soon as both the cohort-count gate and the sample
	 * gate are met, rather than a fixed recent-cohort lookback -- a site with a
	 * low signup rate can still publish once enough history exists.
	 *
	 * Writes SQL NULL when either gate fails: fewer than RETENTION_90DAY_MIN_COHORTS
	 * mature cohorts, or fewer than RETENTION_90DAY_MIN_SUBSCRIBERS pooled
	 * subscribers across them. The metadata payload always carries the inputs
	 * (cohort_count, pooled_subscribers, pooled_retained, window_months) plus a
	 * thresholds snapshot, so the dashboard can explain why a NULL is showing.
	 *
	 * @since 1.0.0
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	private function calculate_retention_90day( int $provider_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cohort_month, subscribers_start AS ss, subscribers_retained AS sr
				 FROM %i
				 WHERE provider_id          = %d
				   AND period_offset        = %d
				   AND subscribers_retained IS NOT NULL
				   AND cohort_month         >= %s
				 ORDER BY cohort_month DESC",
				SadAnalytics_DB_Helper::table( 'cohorts' ),
				$provider_id,
				self::RETENTION_90DAY_PERIOD,
				self::retention_window_start_month()
			),
			ARRAY_A
		);
		// get_results() returns null on DB error; pool_adaptive()'s foreach on
		// null would TypeError under PHP 8, so coalesce to an empty array here.
		$rows = is_array( $rows ) ? $rows : array();
		$pool = self::pool_adaptive( $rows, self::RETENTION_90DAY_MIN_SUBSCRIBERS, self::RETENTION_90DAY_MIN_COHORTS );

		$meta = array(
			'cohort_count'         => $pool['cohort_count'],
			'pooled_subscribers'   => $pool['total_start'],
			'pooled_retained'      => $pool['total_retained'],
			'window_months'        => $pool['window_months'],
			'min_cohort_threshold' => self::RETENTION_90DAY_MIN_COHORTS,
			'min_sample_threshold' => self::RETENTION_90DAY_MIN_SUBSCRIBERS,
		);
		if ( $pool['insufficient'] ) {
			$meta['insufficient_data'] = true;
		}

		SadAnalytics_Metrics_Calculator::upsert_metric_with_meta(
			array( 'provider_id' => $provider_id, 'currency' => sadanalytics_get_majority_currency() ),
			self::RETENTION_90DAY_METRIC_KEY,
			gmdate( 'Y-m-01' ),
			$pool['rate_bps'],
			(string) wp_json_encode( $meta )
		);
	}
}
