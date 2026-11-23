<?php
/**
 * Metrics calculator.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Metrics_Calculator
 *
 * Computes every dashboard metric from `wp_sadanalytics_*` source tables and writes the
 * results into `wp_sadanalytics_metrics`. Invoked once per sync by the post-sync
 * orchestrator (`SadAnalytics_Post_Sync`, the `metrics` stage).
 *
 * This class is the consolidation of Phase 11 + 11a + 11b + 11c specs.
 * `docs/reference.md` is authoritative for metric semantics (the data-accuracy
 * rules) — do not change calculations here without updating it. The original
 * per-phase HTML specs are archived at `docs/archived/roadmap/`.
 *
 * Hook firing order at end of calculate_all():
 *   1. sadanalytics_trial_conversion_calculated
 *   2. sadanalytics_ltv_calculated
 *   3. sadanalytics_one_off_breakdown_calculated
 *   4. sadanalytics_metrics_calculated (last, extensibility hook — the cohort calculator
 *      is invoked explicitly by the post-sync orchestrator, not via this hook)
 *
 * @since 1.0.0
 */
class SadAnalytics_Metrics_Calculator {

	/**
	 * Statuses considered "active subscribers" for MRR / count purposes.
	 */
	const ACTIVE_STATUSES = array(
		SadAnalytics_Subscription_Status::ACTIVE,
		SadAnalytics_Subscription_Status::TRIALING,
		SadAnalytics_Subscription_Status::PAST_DUE,
		SadAnalytics_Subscription_Status::PAUSED,
	);

	/**
	 * Statuses that contribute to MRR (B4). Trialing is $0; paused is excluded
	 * (surfaced as the separate mrr_paused metric). Matches the common
	 * subscription-analytics convention.
	 *
	 * @since 1.1.0
	 */
	const MRR_STATUSES = array( SadAnalytics_Subscription_Status::ACTIVE, SadAnalytics_Subscription_Status::PAST_DUE );

	/**
	 * Statuses counted as headline subscribers (B4). Includes trialing (an active
	 * trial subscription at $0), excludes paused.
	 *
	 * @since 1.1.0
	 */
	const SUBSCRIBER_STATUSES = array(
		SadAnalytics_Subscription_Status::ACTIVE,
		SadAnalytics_Subscription_Status::TRIALING,
		SadAnalytics_Subscription_Status::PAST_DUE,
	);

	/**
	 * Dunning statuses: subscriptions whose payment has failed but are not yet
	 * cancelled. Drives both the At-risk MRR metric and the Subscriptions report's
	 * "Past due" bucket, so the two reconcile exactly.
	 *
	 * @since 1.2.1
	 * @var string[]
	 */
	const DUNNING_STATUSES = array( SadAnalytics_Subscription_Status::PAST_DUE, SadAnalytics_Subscription_Status::UNPAID );

	/**
	 * Quoted, esc_sql'd SQL IN-list of the active statuses, for embedding in a
	 * CASE/WHERE. No user input. Single source for the report/dashboard call sites
	 * that filter "active" subscriptions in SQL.
	 *
	 * @since 1.1.0
	 * @return string e.g. "'active','trialing','past_due','paused'"
	 */
	public static function active_statuses_in_sql() {
		return "'" . implode( "','", array_map( 'esc_sql', self::ACTIVE_STATUSES ) ) . "'";
	}

	/**
	 * Quoted, esc_sql'd SQL IN-list of the MRR statuses (active + past_due). For
	 * embedding in a CASE/WHERE that sums MRR / revenue dollars. No user input.
	 *
	 * @since 1.1.0
	 * @return string e.g. "'active','past_due'"
	 */
	public static function mrr_statuses_in_sql() {
		return "'" . implode( "','", array_map( 'esc_sql', self::MRR_STATUSES ) ) . "'";
	}

	/**
	 * Quoted, esc_sql'd SQL IN-list of the headline-subscriber statuses
	 * (active + trialing + past_due). For embedding in a CASE/WHERE that counts
	 * subscribers / active customers. No user input.
	 *
	 * Kept as public API; no shipped query uses it. The wordpress.org review flags
	 * any value our own method returns inside SQL text, so since 1.3.2 the
	 * statements that used it write one %s per status and bind SUBSCRIBER_STATUSES;
	 * the last, SadAnalytics_Report_Subscriptions::status_where_clause()'s CURRENT
	 * branch, moved in 1.3.2's second review round.
	 *
	 * @since 1.1.0
	 * @since 1.3.2 Its call sites bind SUBSCRIBER_STATUSES instead.
	 * @return string e.g. "'active','trialing','past_due'"
	 */
	public static function subscriber_statuses_in_sql() {
		return "'" . implode( "','", array_map( 'esc_sql', self::SUBSCRIBER_STATUSES ) ) . "'";
	}

	/**
	 * Canonical day-count for a billing cadence, aligned to the label bands in
	 * SadAnalytics_Pattern_Detector::format_interval_label(). day=1, week=7, month=30,
	 * year=365; a whole number of months divisible by 12 is treated as years so
	 * month*12 and year*1 both bucket as Annual.
	 *
	 * Intentionally distinct from interval_days()/interval_days_sql() below: those
	 * use a safe-overestimate 31/366-day convention for grace-period/paid-coverage
	 * math, which would push month*3 to 93 days (outside QUARTERLY_MAX 92) and break
	 * bucketing. This uses 30/365 precisely so 90/180/365 land inside the label bands.
	 * Do NOT consolidate the two.
	 *
	 * @since 1.2.28
	 * @param string $interval_unit  'day' | 'week' | 'month' | 'year' (empty -> monthly).
	 * @param int    $interval_count Units per billing cycle.
	 * @return int Canonical interval in days.
	 */
	public static function billing_period_days( string $interval_unit, int $interval_count ): int {
		$count = max( 1, $interval_count );
		switch ( $interval_unit ) {
			case 'year':
				return 365 * $count;
			case 'week':
				return 7 * $count;
			case 'day':
				return 1 * $count;
			case 'month':
				if ( 0 === $count % 12 ) {
					return 365 * intdiv( $count, 12 );
				}
				return 30 * $count;
			default:
				return 30 * $count;
		}
	}

	/**
	 * Merge raw per-(unit,count) cadence rows into labelled buckets, summing MRR
	 * and count per label, ordered by MRR desc then canonical days asc.
	 *
	 * @since 1.2.28
	 * @param array $rows Each: interval_unit, interval_count, mrr (majority cents), count.
	 * @return array Ordered list of { label, days, mrr, count }.
	 */
	public static function bucketize_billing_rows( array $rows ): array {
		$buckets = array();
		foreach ( $rows as $row ) {
			$unit  = isset( $row['interval_unit'] ) ? (string) $row['interval_unit'] : '';
			$cnt   = isset( $row['interval_count'] ) ? (int) $row['interval_count'] : 1;
			$days  = self::billing_period_days( $unit, $cnt );
			$label = SadAnalytics_Pattern_Detector::format_interval_label( $days );
			if ( ! isset( $buckets[ $label ] ) ) {
				$buckets[ $label ] = array(
					'label' => $label,
					'days'  => $days,
					'mrr'   => 0,
					'count' => 0,
				);
			}
			$buckets[ $label ]['mrr']   += isset( $row['mrr'] ) ? (int) $row['mrr'] : 0;
			$buckets[ $label ]['count'] += isset( $row['count'] ) ? (int) $row['count'] : 0;
			// First-seen 'days' is the bucket representative; it is only the secondary
			// sort tiebreak, and all rows merged into one label band have near-identical
			// canonical days, so tracking a min would never change ordering.
		}
		$out = array_values( $buckets );
		usort(
			$out,
			static function ( $a, $b ) {
				if ( $a['mrr'] !== $b['mrr'] ) {
					return $b['mrr'] - $a['mrr'];
				}
				return $a['days'] - $b['days'];
			}
		);
		return $out;
	}

	/**
	 * Quoted, esc_sql'd IN-list of the dunning statuses (past_due + unpaid). Used
	 * by involuntary_cancellation_sql(), the shared involuntary-churn rule. The
	 * At-risk MRR query, compute_failed_payment_revenue(), binds DUNNING_STATUSES
	 * through prepare() since 1.3.2 and no longer calls it.
	 *
	 * Named for its first consumer, but the SET is DUNNING_STATUSES -- so this
	 * is the single source of the quoted IN-list text for that set, not only for
	 * the at-risk queries; a query that binds the set through prepare() reads the
	 * constant itself. Read it that way before adding a sibling: a phase-5 pass
	 * very nearly shipped a byte-identical dunning_statuses_in_sql() next to it, in
	 * a task whose whole purpose was removing duplication.
	 *
	 * History: involuntary_cancellation_sql() became its third consumer in 1.2.33
	 * (it matches the set against the status_changed events' to_value); since
	 * 1.3.2 it is the only caller in the plugin and the add-on. Stated as prose,
	 * not as an @since line: this function has not changed since 1.2.1; a CALLER
	 * did, and @since documents the element it sits on.
	 *
	 * @since 1.2.1
	 * @return string e.g. "'past_due','unpaid'"
	 */
	public static function at_risk_statuses_in_sql() {
		return "'" . implode( "','", array_map( 'esc_sql', self::DUNNING_STATUSES ) ) . "'";
	}

	/**
	 * Quoted IN-list of MRR statuses plus 'unpaid', used by the Subscriptions
	 * report's MRR summary card only. Equals active + past_due in any view without
	 * unpaid rows (so headline / current / per-provider MRR drill-downs stay
	 * byte-identical), and equals past_due + unpaid in the dunning bucket (so the
	 * card matches the At-risk MRR figure).
	 *
	 * @since 1.2.1
	 * @return string e.g. "'active','past_due','unpaid'"
	 */
	public static function report_mrr_statuses_in_sql() {
		// MRR_STATUSES (active + past_due) plus the dunning statuses (adds unpaid),
		// derived so this set stays in sync if either constant changes.
		$statuses = array_unique( array_merge( self::MRR_STATUSES, self::DUNNING_STATUSES ) );
		return "'" . implode( "','", array_map( 'esc_sql', $statuses ) ) . "'";
	}

	/**
	 * A SQL boolean expression for "this subscription row contributes to MRR at the
	 * anchor": status in the given base list, OR trialing with a succeeded, non-refunded
	 * payment within one billing interval (interval_days_sql()) ending at $anchor_sql,
	 * widened by the grace. Uses pure DAY arithmetic so it matches the PHP paid_covering()
	 * window exactly (mrr_contributing_at + paid_covering + interval_days). The
	 * sadanalytics_mrr_contributing filter governs the PHP metrics/history paths; report cards
	 * mirror the default rule.
	 *
	 * SECURITY: this is public API. $alias MUST be a trusted table-alias literal (never
	 * user input); $base_status_in_sql MUST be an already-esc_sql'd IN-list (the output
	 * of mrr_statuses_in_sql() / report_mrr_statuses_in_sql()); $anchor_sql MUST be a
	 * trusted SQL expression ('UTC_TIMESTAMP()' or a '%s' placeholder the caller binds).
	 * The fragment contains a '%' only when $anchor_sql is '%s' (the caller must then bind
	 * it TWICE, once per DATE_SUB/DATE_ADD); with the default it is placeholder-free.
	 *
	 * @since 1.2.27
	 * @param string $alias              Subscriptions table alias (e.g. 's').
	 * @param string $base_status_in_sql Quoted IN-list of always-contributing statuses.
	 * @param string $anchor_sql         Anchor SQL expression; default 'UTC_TIMESTAMP()'.
	 * @return string
	 */
	public static function mrr_contributing_sql( string $alias, string $base_status_in_sql, string $anchor_sql = 'UTC_TIMESTAMP()' ): string {
		$grace = (int) ( self::trialing_paid_grace_seconds() / DAY_IN_SECONDS );
		$pay   = SadAnalytics_DB_Helper::table( 'payments' );
		$days  = self::interval_days_sql( $alias );
		return "( {$alias}.status IN ( {$base_status_in_sql} )
			OR ( {$alias}.status = '" . SadAnalytics_Subscription_Status::TRIALING . "' AND EXISTS (
				SELECT 1 FROM {$pay} pcov
				WHERE pcov.subscription_id = {$alias}.id
				  AND pcov.status = '" . SadAnalytics_Payment_Status::SUCCEEDED . "' AND pcov.is_refunded = 0
				  AND pcov.payment_date >= DATE_SUB( {$anchor_sql}, INTERVAL ( ( {$days} ) + {$grace} ) DAY )
				  AND pcov.payment_date <= DATE_ADD( {$anchor_sql}, INTERVAL {$grace} DAY )
			) ) )";
	}

	/**
	 * SQL predicate (no user input) classifying a cancelled subscription as
	 * INVOLUNTARY: a payment-failure reason, OR a past_due/unpaid status event in
	 * the 30 days before cancellation. Single source shared by compute_churn_counts()
	 * and the dashboard churn band, so the definition can never drift between layers.
	 *
	 * @since 1.1.0
	 * @param string $alias Subscriptions table alias (exposes provider_id,
	 *                      provider_subscription_id, cancellation_reason, cancelled_at).
	 * @return string
	 */
	public static function involuntary_cancellation_sql( $alias = 's' ) {
		$events    = SadAnalytics_DB_Helper::table( 'subscription_events' );
		$pf        = esc_sql( SadAnalytics_Subscription_Status::REASON_PAYMENT_FAILED );
		$pd        = esc_sql( SadAnalytics_Subscription_Status::REASON_PAYMENT_DISPUTED );
		// The dunning set, via the builder that has owned it since 1.2.1.
		$dunning   = self::at_risk_statuses_in_sql();
		return "( {$alias}.cancellation_reason IN ( '{$pf}', '{$pd}' )
			OR EXISTS (
				SELECT 1 FROM {$events} e
				WHERE e.provider_id = {$alias}.provider_id
				  AND e.provider_subscription_id = {$alias}.provider_subscription_id
				  AND JSON_UNQUOTE( JSON_EXTRACT( e.metadata, '$.to_value' ) ) IN ( {$dunning} )
				  AND e.occurred_at >= DATE_SUB( {$alias}.cancelled_at, INTERVAL 30 DAY )
				  AND e.occurred_at <  {$alias}.cancelled_at
			) )";
	}

	/**
	 * Option key for the per-provider count of SUBSCRIPTIONS excluded from MRR by
	 * an unconvertible currency, written after every calculate_all() run.
	 *
	 * Holds a provider_id => count map, not a scalar. Read it through
	 * mrr_excluded_subscriptions(), which sums it.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 Per-provider map (was a single site-wide scalar).
	 */
	const OPTION_MRR_EXCLUDED_COUNT = 'sadanalytics_mrr_excluded_count';

	/**
	 * Option key for the unpriceable-subscription count written after every calculate_all() run.
	 *
	 * Holds a provider_id => count map, not a scalar. Read it through
	 * unpriceable_count(), which sums it.
	 *
	 * @since 1.1.0
	 * @since 1.2.34 Per-provider map (was a single site-wide scalar).
	 */
	const OPTION_UNPRICEABLE_COUNT = 'sadanalytics_unpriceable_count';

	/**
	 * Min sample threshold for small-sample warnings on LTV / tenure metadata.
	 */
	const SMALL_SAMPLE_THRESHOLD = 30;

	/**
	 * Min denominator before conversion-rate metrics return NULL instead of a value.
	 */
	const MIN_CONVERSION_DENOMINATOR = 10;

	/**
	 * Days of as-of-today rows to retain before pruning.
	 */
	const AS_OF_TODAY_RETENTION_DAYS = 90;

	/**
	 * Skip the WP-signup conversion scan above this user count. The scan
	 * filters wp_users by user_registered (unindexed in core), so it degrades
	 * on large user tables. Filterable for hosts that can afford it.
	 *
	 * @since 1.1.0
	 * @var int
	 */
	const WP_SIGNUP_SCAN_MAX_USERS = 50000;

	/**
	 * Sentinel provider_id used to store cross-provider combined dashboard values
	 * (no real wp_sadanalytics_providers row ever has id 0, so this can never collide with
	 * a per-provider metric row or violate uk_metric).
	 *
	 * @since 1.2.7
	 */
	const PROVIDER_ID_COMBINED = 0;

	/**
	 * Metric key: combined (cross-provider) trial-conversion rate, stored under
	 * the sentinel provider_id 0 by publish_combined_dashboard_metrics().
	 *
	 * @since 1.2.7
	 */
	const METRIC_TRIAL_CONV_COMBINED = 'trial_conversion_bps_combined';

	/**
	 * Metric key: combined (cross-provider) WordPress-signup conversion rate,
	 * stored under the sentinel provider_id 0 by publish_combined_dashboard_metrics().
	 *
	 * @since 1.2.7
	 */
	const METRIC_WP_SIGNUP_COMBINED = 'wp_signup_conversion_bps_combined';

	/**
	 * Metric key: total customer count across all active providers, stored under
	 * the sentinel provider_id 0 by publish_combined_dashboard_metrics().
	 *
	 * @since 1.2.7
	 */
	const METRIC_CUSTOMER_COUNT = 'customer_count';

	/**
	 * Metric key: combined MRR + subscription-count breakdown by billing cadence,
	 * stored under the sentinel provider_id 0 by publish_combined_dashboard_metrics().
	 * Payload lives in the metric row's metadata JSON (see compute_billing_period_breakdown()).
	 *
	 * @since 1.2.28
	 */
	const METRIC_BILLING_PERIODS = 'mrr_by_billing_period';

	/**
	 * Combined MRR and customer count by admin-assigned referral source.
	 *
	 * Payload (both unit rankings plus coverage) lives in the metric row's
	 * metadata JSON. Deliberately NOT in as_of_today_keys(), matching
	 * METRIC_BILLING_PERIODS: it is read through get_combined_dashboard_extras(),
	 * not the daily-keys branch, and it is not pruned.
	 *
	 * @since 1.2.32
	 */
	const METRIC_REFERRAL_SOURCES = 'mrr_by_referral_source';

	/** Real slices shown before the remainder is merged into "Other". @since 1.2.32 */
	const REFERRAL_MAX_SLICES = 6;

	/**
	 * Running count of conversion ATTEMPTS abandoned for want of an exchange rate.
	 *
	 * ⚠ ATTEMPTS, NOT ROWS. SadAnalytics_Currency_Converter increments per call; only its
	 * sibling $excluded_currencies is a keyed set. Adjudication:
	 * count_unconvertible_contributing().
	 *
	 * Reset at the start of every calculate_all(). Mutated by per-metric loops via
	 * helper methods.
	 *
	 * ⚠ INTERNAL DIAGNOSTIC ONLY SINCE 1.2.34 — NOT PERSISTED. The admin notice is
	 * built from count_unconvertible_contributing(), a ROW count. This property is
	 * what used to be written to sadanalytics_mrr_excluded_count, and reporting it as a
	 * subscription count is the defect task 50c removed. No production code reads
	 * it. Test_Currency_Exclusion_Split_DB pins this PROPERTY via ReflectionProperty
	 * only because nothing else asserts it at all — ⚠ NOT because it makes the
	 * pie-builder split observable. That file says in terms that the behavioural
	 * tests CANNOT distinguish the split; ReflectionMethod::isStatic() on the two
	 * pie builders is what enforces THE SPLIT.
	 *
	 * @var int
	 */
	private $excluded_count = 0;

	/**
	 * The majority currency at calculation time (uppercase ISO 4217).
	 *
	 * Cached as a property so child methods can access without re-reading the option.
	 *
	 * @var string
	 */
	private $majority_currency = 'USD';

	/**
	 * Shared currency converter for this run. Rebuilt at the start of every
	 * calculate_all() call so it always uses the current rate table.
	 *
	 * @var SadAnalytics_Currency_Converter|null
	 */
	private $converter = null;

	/**
	 * Per-run buffer of metric rows awaiting a single batched write (B3.1).
	 *
	 * write_monthly()/write_today() append here instead of issuing an
	 * immediate wpdb->query(); flush_metric_buffer() writes every buffered
	 * row in one SadAnalytics_DB_Helper::bulk_insert() call and empties the buffer.
	 * Each row shape matches the wp_sadanalytics_metrics columns exactly:
	 * { provider_id, metric_key, period_start, currency, value, metadata, calculated_at }.
	 *
	 * @since 1.2.13
	 * @var array[]
	 */
	private $metric_buffer = array();

	/**
	 * Single UTC timestamp shared by every row buffered during one
	 * calculate_all() run (B3.1). Captured once so a batched write cannot
	 * produce 76 slightly different calculated_at values the way 76
	 * sequential upsert_metric_with_meta() calls each calling sadanalytics_now_utc()
	 * independently could.
	 *
	 * @since 1.2.13
	 * @var string
	 */
	private $run_now = '';

	// -------------------------------------------------------------------------
	// Hook registration (Phase 15: write-back recalculation listeners).
	// -------------------------------------------------------------------------

	/**
	 * Register the listeners that keep metrics consistent with admin edits made
	 * outside a full sync cycle.
	 *
	 * Called from SadAnalytics_Core during plugin boot. Two of these are the Phase 15
	 * write-backs (confirming or dismissing a detected subscription), which
	 * defer a FULL recalculation. The third is neither Phase 15 nor a
	 * write-back: a referral tag change republishes ONE metric, synchronously.
	 * ⚠ No count is written here on purpose -- this docblock said "the two
	 * Phase 15 hooks" and was falsified by the commit that added the third.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 Added the referral listener; see on_referral_changed().
	 * @return void
	 */
	public static function init() {
		add_action( 'sadanalytics_subscription_source_changed', array( __CLASS__, 'on_source_changed' ), 10, 2 );
		add_action( 'sadanalytics_subscription_deleted',        array( __CLASS__, 'on_subscription_deleted' ), 10, 2 );
		add_action( 'sadanalytics_customer_referral_changed',   array( __CLASS__, 'on_referral_changed' ), 10, 1 );
	}

	/**
	 * Recalculate metrics when a subscription's source is changed.
	 *
	 * Triggered by sadanalytics_subscription_source_changed (e.g. Confirm as subscription).
	 *
	 * Deferred (B3.2): a source flip fires per-row, so a batch of rapid confirms
	 * previously ran calculate_all() inline on every single click (~103 queries
	 * each). Delegating to SadAnalytics_Recalc::enqueue_recalc() moves that work off
	 * the request thread (the AJAX click returns immediately instead of blocking
	 * on ~103 queries), async via Action Scheduler, falling back to a synchronous
	 * call when AS is unavailable — the same deferred pattern manual entry
	 * mutations already use. Each click still enqueues its own background recalc
	 * job; there is no dedup (see SadAnalytics_Recalc::enqueue_recalc()), but
	 * recalc() is idempotent so duplicate jobs are a cost concern, not a
	 * correctness one. recalc() is a superset of the old inline behavior
	 * (match_all + calculate_all + cohorts + report-cache bump), which is
	 * correct here: a source flip also changes cohort membership.
	 *
	 * @since 1.0.0
	 * @param array $payload     { subscription_id, from_source, to_source, customer_id }
	 * @param int   $provider_id Provider ID.
	 * @return void
	 */
	public static function on_source_changed( array $payload, $provider_id ) {
		SadAnalytics_Recalc::enqueue_recalc( (int) $provider_id );
	}

	/**
	 * Recalculate metrics when a subscription row is deleted.
	 *
	 * Triggered by sadanalytics_subscription_deleted (e.g. Mark as one-time).
	 *
	 * Deferred (B3.2) for the same reason as on_source_changed() above — see
	 * that method's docblock.
	 *
	 * @since 1.0.0
	 * @param array $payload     { subscription_id, customer_id, reason }
	 * @param int   $provider_id Provider ID.
	 * @return void
	 */
	public static function on_subscription_deleted( array $payload, $provider_id ) {
		SadAnalytics_Recalc::enqueue_recalc( (int) $provider_id );
	}

	/**
	 * Republish the referral-source pie when a customer's tag changes.
	 *
	 * Triggered by sadanalytics_customer_referral_changed, which SadAnalytics_Referral_Source::
	 * assign() fires on its success path only.
	 *
	 * ⚠ THE DASHBOARD PIE DOES NOT READ CUSTOMER ROWS. It reads the stored
	 * METRIC_REFERRAL_SOURCES row, which only a metrics run writes. Before this
	 * listener the save path bumped the report cache and stopped -- correct for
	 * the Customers report, which does read that cache, and inert for the pie,
	 * which does not. The pie therefore kept showing the previous sync's slices
	 * until the next sync happened to run.
	 *
	 * Synchronous and narrow, unlike its two siblings above -- see
	 * publish_referral_source_metric() for why a deferred full recalc is the
	 * wrong instrument here. $payload is unused: the metric is recomputed from
	 * the table rather than patched from the event, so WHICH customer changed
	 * does not matter, and recomputing is what keeps this path and the sync
	 * path in agreement.
	 *
	 * @since 1.2.34
	 * @param array $payload { customer_id, referral_source }
	 * @return void
	 */
	public static function on_referral_changed( array $payload ) {
		self::publish_referral_source_metric( sadanalytics_get_majority_currency() );
	}

	/**
	 * Whether to skip the WP-signup conversion scan for a given user count.
	 *
	 * The scan filters wp_users by user_registered (unindexed in WP core), which
	 * degrades to a full table scan on large PMPro/WooCommerce sites (50k+ users).
	 * Returns true when the user count exceeds the filterable ceiling constant.
	 *
	 * @since 1.1.0
	 * @param int $user_count Total rows in wp_users.
	 * @return bool
	 */
	public static function should_skip_wp_signup_scan( int $user_count ): bool {
		/**
		 * Filters the user-count ceiling above which the WP-signup conversion
		 * scan is skipped (metric written null + skipped_large_site).
		 *
		 * @since 1.1.0
		 * @param int $max Default ceiling.
		 */
		$max = (int) apply_filters( 'sadanalytics_wp_signup_scan_max_users', self::WP_SIGNUP_SCAN_MAX_USERS );
		return $user_count > max( 1, $max );
	}

	/**
	 * Site-wide count of SUBSCRIPTIONS excluded from MRR by an unconvertible
	 * currency, summed over every provider that has reported any.
	 *
	 * calculate_all() runs once per provider and each run knows only its own
	 * figure, so the site total exists only here.
	 *
	 * ⚠ Named for its unit on purpose. The private $excluded_count is a different
	 * quantity — conversion ATTEMPTS — and the two sat under near-identical names
	 * while one was persisted as the other. Do not reintroduce a name that hides
	 * which is which. Adjudication: count_unconvertible_contributing().
	 *
	 * @since 1.2.34
	 * @return int Zero when no provider is excluding anything.
	 */
	public static function mrr_excluded_subscriptions(): int {
		return self::sum_provider_counts( self::OPTION_MRR_EXCLUDED_COUNT );
	}

	/**
	 * Site-wide count of active subscription ROWS whose price table could not be
	 * read, summed over every provider.
	 *
	 * Summed for the same reason as mrr_excluded_subscriptions(), but note the unit
	 * differs: step 13b's COUNT(*) counts rows.
	 *
	 * @since 1.2.34
	 * @return int Zero when no provider has an unpriceable subscription.
	 */
	public static function unpriceable_count(): int {
		return self::sum_provider_counts( self::OPTION_UNPRICEABLE_COUNT );
	}

	/**
	 * Total of a per-provider counter map.
	 *
	 * A value that is not an array is a pre-1.2.34 scalar left by an older
	 * release. It is read as zero rather than credited to a provider: it is the
	 * previous SITE total, not any one provider's share, so there is no honest
	 * way to fold it into a map. write_provider_count() replaces it on the next
	 * metrics run, which is every sync. Fix-forward, no migration (D8).
	 *
	 * @since 1.2.34
	 * @param string $option Option name holding the map.
	 * @return int
	 */
	private static function sum_provider_counts( string $option ): int {
		$map = get_option( $option, array() );
		if ( ! is_array( $map ) ) {
			return 0;
		}
		return (int) array_sum( array_map( 'intval', $map ) );
	}

	/**
	 * Provider row IDs currently active, for pruning counter maps.
	 *
	 * ⚠ ACTIVE ROWS, read straight from the providers table. That is NOT the
	 * population SadAnalytics_Ajax_Handler::active_provider_ids() returns under the same
	 * name: this one includes an active row whose provider_type has no
	 * registered class, and is blind to the `sadanalytics_active_providers` filter. Rows
	 * are the right set here, because the maps being pruned are keyed by row id.
	 *
	 * @since 1.2.34
	 * @return int[]
	 */
	private static function active_provider_ids(): array {
		global $wpdb;

		// The active-provider subquery the seven IN(...) sites write, used standalone
		// rather than embedded, so it is deliberately NOT added to
		// tests/integration/test-active-provider-subquery-db.php — that test pins
		// the "IN ( ... )" embedding shape. This site is pinned behaviourally
		// instead, by the disconnected-provider test, and its shape by
		// Test_DB_Helper_Placeholders::test_every_active_provider_subquery_is_written_inline().
		// Why it is written inline: SadAnalytics_Provider_Manager::ids_with_status_sql().
		$ids = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT id FROM %i WHERE status = %s',
			SadAnalytics_DB_Helper::table( 'providers' ),
			SadAnalytics_Provider_Base::STATUS_ACTIVE
		) );

		// ⚠ An empty result means EITHER the query failed OR every provider row is
		// inactive, and get_col() returns array() for both — they are
		// indistinguishable here. The caller treats empty as "prune nothing",
		// which is the fail-safe direction: a stale term overstates the notice,
		// whereas pruning against an empty set would wipe every other provider's
		// real count. ⚠ An earlier draft claimed at least one provider is "active
		// by construction, since one is mid-calculation". That is FALSE and the
		// docblock below says why -- calculate_all() is reachable for an INACTIVE
		// provider, so an all-inactive site is a legitimate empty result.
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Record one provider's contribution to a counter map.
	 *
	 * Replaces that provider's own term and leaves every other provider's
	 * alone, so the counter can fall as well as rise without a provider that
	 * has nothing to report destroying a provider that has.
	 *
	 * ⚠ EVERY OTHER PROVIDER'S, BUT ONLY WHILE IT IS STILL ACTIVE. Disconnecting
	 * a provider marks its row inactive and never deletes it, so without the
	 * prune a disconnected provider's term would be summed forever, while its
	 * subscriptions had already dropped out of MRR (every dashboard read scopes
	 * to status = active). The old scalar cleared that case by accident, as a
	 * side effect of the very erasure bug this replaces; the prune restores it
	 * deliberately. It runs on the sync path, never on the admin read path.
	 *
	 * ⚠ The sync pipeline only reaches ACTIVE providers, but it is not the only
	 * caller. SadAnalytics_Recalc::enqueue_recalc() -> recalc() -> calculate_all() is
	 * reached from manual mutations, the CSV importer, AND the detector
	 * write-backs (on_source_changed() / on_subscription_deleted()), for whatever
	 * provider id the hook carried, with no status filter anywhere on the path —
	 * SadAnalytics_Provider_Base::get_provider_record() selects on provider_type alone. So
	 * an INACTIVE provider of ANY type can re-enter this method and re-insert its
	 * own term; prune-then-write means it survives until any other provider
	 * writes. Narrow and self-correcting, but stated rather than implied: two
	 * earlier drafts of this paragraph were wrong, first asserting calculate_all()
	 * "only ever runs for a provider that still syncs", then narrowing the
	 * exception to the manual provider alone.
	 *
	 * A zero UNSETS the provider's key, and an emptied map DELETES the option, so
	 * the healthy case leaves no stray row behind — matching what the scalar
	 * writes did. The delete is skipped when the option is already absent, which
	 * saves the unconditional SELECT delete_option() opens with. ⚠ That is the
	 * ONLY query saved here, and only the excluded-count call site ever had a
	 * `$stored > 0` guard — step 13b's delete was unconditional. The rest of that
	 * guard was redundant: update_option() returns without writing when the value
	 * is unchanged. $autoload is passed explicitly because omitting it makes
	 * update_option() run an extra SELECT to re-derive the autoload heuristic,
	 * and both counters must stay autoloaded — the admin notice reads them on
	 * every SadAnalytics page load.
	 *
	 * ⚠ THE PRUNE IS PAID FOR ONLY WHEN THERE IS SOMETHING TO PRUNE. The active-id
	 * lookup is a query and this method has TWO call sites (the excluded and the
	 * unpriceable counter), so resolving the active set unconditionally cost TWO
	 * queries per calculate_all(). That method's query count is pinned by an
	 * integration test whose fixture is a SINGLE provider — where the map can
	 * only ever hold the provider being written, so no other provider can have
	 * gone stale. The unconditional version cost two more.
	 *
	 * The lookup runs only when the map already holds a key other than
	 * $provider_id, which on a single-provider install is never.
	 *
	 * ⚠ DO NOT NAME THE GUARDING TEST OR ITS NUMBER HERE. Both were named here
	 * before and both rotted.
	 *
	 * @since 1.2.34
	 * @param string $option      Option name holding the map.
	 * @param int    $provider_id Provider row ID.
	 * @param int    $count       That provider's count for this run.
	 * @return void
	 */
	private static function write_provider_count( string $option, int $provider_id, int $count ): void {
		$raw = get_option( $option, false );
		$map = is_array( $raw ) ? $raw : array();

		// Prune first, then write: the provider being calculated is authoritative
		// for its own term whatever the prune thinks.
		$foreign = array_diff( array_map( 'intval', array_keys( $map ) ), array( $provider_id ) );
		if ( $foreign ) {
			$active = self::active_provider_ids();
			// Empty means the lookup FAILED **or** every provider is inactive —
			// indistinguishable here, and both are real states. Prune nothing
			// either way: a stale term overstates the notice, while pruning
			// against an empty set would delete every other provider's real
			// count. Pinned by test_an_empty_active_set_prunes_nothing_*.
			if ( $active ) {
				$map = array_intersect_key( $map, array_flip( $active ) );
			}
		}

		if ( $count > 0 ) {
			$map[ $provider_id ] = $count;
		} else {
			unset( $map[ $provider_id ] );
		}

		if ( empty( $map ) ) {
			if ( false !== $raw ) {
				delete_option( $option );
			}
			return;
		}

		update_option( $option, $map, true );
	}

	// -------------------------------------------------------------------------
	// Public API
	// -------------------------------------------------------------------------

	/**
	 * Calculate every dashboard metric for a single provider and write to wp_sadanalytics_metrics.
	 *
	 * Idempotent — running twice produces identical rows via ON DUPLICATE KEY UPDATE.
	 *
	 * Not cursor-resumable, by decision rather than omission (Phase 3, spec
	 * L4/task 21). Measured directly on the seeded dev site (256 customers, 36 months of data,
	 * the largest dataset in the dev fleet — 164 "active-ish" subscription
	 * rows, the population fetch_active_subscriptions() loads in one shot):
	 * 0.135s-0.244s wall time against the stage's 10-20s execution budget, and
	 * ~2 MB peak memory against a ~205 MB threshold. Linear extrapolation puts
	 * failure at 6,700-16,800 active-ish subscriptions, 40x-100x beyond
	 * anything this product has been measured against (PDW production is
	 * ~231 customers total). Building a resumable slicing layer on the file
	 * where money correctness matters most, for a threshold this far out, is
	 * pure cost. Only the `fetch_active_subscriptions()`-derived metrics
	 * (mrr, arr, active_subscribers/subscriptions, paying_subscribers, arpu,
	 * mrr_paused, mrr_trial, trial_count, paused_count, plan_mix,
	 * plan_breakdown) even scale with row count; churn, cash flow, refund
	 * rates, movement, the acquisition funnel and the 12-month history series
	 * are already O(1)-per-provider SQL aggregates. This stays a single
	 * one-shot call and self-heals on retry, like `history` and `match`. See
	 * docs/reference.md for the recorded decision.
	 *
	 * ⚠ THE NUMBERED BLOCKS BELOW SKIP 5-8 AND 13/13b ON PURPOSE. Those six
	 * blocks are extracted to five private write_*() methods further down the class
	 * (see the "calculate_all() phase blocks" banner there), so the body reads
	 * 4 -> four bare calls -> 9, and `// 13c` sits below a call rather than
	 * below a `// 13`. The numbering is the original pipeline order and is left
	 * intact rather than renumbered, because renumbering would rewrite comments
	 * the extraction proof requires to be byte-identical.
	 *
	 * @since 1.0.0
	 * @since 1.2.31 Docblock records why this stage stayed one-shot.
	 * @since 1.2.34 Phase-blocks 5, 6, 7, 8 and 13+13b extracted to private methods.
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	public function calculate_all( int $provider_id ): void {
		if ( $provider_id <= 0 ) {
			return;
		}

		// Reset per-run state.
		$this->excluded_count    = 0;
		$this->majority_currency = $this->ensure_majority_currency();
		$this->converter         = new SadAnalytics_Currency_Converter( $this->majority_currency );
		$this->metric_buffer     = array();
		$this->run_now           = sadanalytics_now_utc();

		$month_start = gmdate( 'Y-m-01' );

		// 1. Base aggregates — computed once, reused across multiple metrics.
		$active_data        = $this->fetch_active_subscriptions( $provider_id );
		$this->annotate_mrr_contribution( $active_data, $provider_id );
		// B4: headline subscriber count includes trialing (at $0), excludes paused.
		$active_subscribers = $this->count_distinct_customers_for( $active_data, self::SUBSCRIBER_STATUSES );
		// Drill-down contract: subscription-row count (active + trialing + past_due),
		// the figure the dashboard "Subscriptions" headline shows and the
		// Subscriptions report reproduces under status=current.
		$active_subscriptions = self::count_rows_for( $active_data, self::SUBSCRIBER_STATUSES );
		// Revenue-consistency: MRR includes active + past_due + paid-trialing.
		$mrr_cents          = $this->sum_converted_monthly_contributing( $active_data );
		$paying_subscribers = $this->count_distinct_customers_contributing( $active_data );
		$mrr_paused_cents   = $this->sum_converted_monthly_amounts( $active_data, array( SadAnalytics_Subscription_Status::PAUSED ) );
		// mrr_trial now means UNPAID trialing only (paid-trialing is in mrr_cents above).
		$mrr_trial_cents    = $this->sum_converted_unpaid_trialing( $active_data );
		$trial_count        = $this->count_distinct_customers_for( $active_data, array( SadAnalytics_Subscription_Status::TRIALING ) );
		$paused_count       = $this->count_distinct_customers_for( $active_data, array( SadAnalytics_Subscription_Status::PAUSED ) );

		// 2. Headline metrics (monthly period_start).
		// B4: ARPU denominator is paying subscribers (not all subscribers incl. trialing).
		$arpu_cents = ( $paying_subscribers > 0 )
			? (int) round( $mrr_cents / $paying_subscribers )
			: null;
		$this->write_monthly( $provider_id, 'mrr', $month_start, $mrr_cents );
		$this->write_monthly( $provider_id, 'arr', $month_start, $mrr_cents * 12 );
		$this->write_monthly(
			$provider_id,
			'active_subscribers',
			$month_start,
			$active_subscribers,
			array( 'distinct_customers' => $active_subscribers )
		);
		$this->write_monthly(
			$provider_id,
			'active_subscriptions',
			$month_start,
			$active_subscriptions,
			array( 'rows' => $active_subscriptions )
		);
		$this->write_monthly(
			$provider_id,
			'paying_subscribers',
			$month_start,
			$paying_subscribers,
			array( 'distinct_customers' => $paying_subscribers )
		);
		$this->write_monthly(
			$provider_id,
			'arpu',
			$month_start,
			$arpu_cents,
			array( 'mrr_cents' => $mrr_cents, 'paying_subscribers' => $paying_subscribers )
		);
		$this->write_monthly(
			$provider_id,
			'mrr_paused',
			$month_start,
			$mrr_paused_cents,
			array( 'paused_subscriber_count' => $this->count_subs_with_status( $active_data, SadAnalytics_Subscription_Status::PAUSED ) )
		);
		$this->write_monthly(
			$provider_id,
			'mrr_trial',
			$month_start,
			$mrr_trial_cents,
			array( 'trial_count' => $trial_count )
		);
		$this->write_monthly(
			$provider_id,
			'trial_count',
			$month_start,
			$trial_count,
			array( 'distinct_customers' => $trial_count )
		);
		$this->write_monthly(
			$provider_id,
			'paused_count',
			$month_start,
			$paused_count,
			array( 'distinct_customers' => $paused_count )
		);

		// 3. Churn metrics (as-of-today). EXISTS classification for involuntary.
		$churn = $this->compute_churn_counts( $provider_id );
		$this->write_today( $provider_id, 'involuntary_churn_bps', $churn['involuntary_bps'], $churn['meta_involuntary'] );
		$this->write_today( $provider_id, 'voluntary_churn_bps',   $churn['voluntary_bps'],   $churn['meta_voluntary'] );

		$combined_bps = $churn['voluntary_bps_raw'] + $churn['involuntary_bps_raw'];

		// 4. Derived from #3.
		$ltv_cents = $this->compute_ltv( $arpu_cents, $combined_bps );
		$tenure    = $this->compute_tenure( $combined_bps );
		$small     = ( $active_subscribers < self::SMALL_SAMPLE_THRESHOLD );

		$this->write_today(
			$provider_id,
			'ltv',
			$ltv_cents,
			array_filter(
				array(
					'arpu_cents'           => $arpu_cents,
					'combined_churn_bps'   => $combined_bps,
					'derivation'           => 'arpu / (combined_churn_bps / 10000)',
					'small_sample_warning' => $small ? true : null,
				),
				static function ( $v ) {
					return null !== $v;
				}
			)
		);
		$this->write_today(
			$provider_id,
			'avg_customer_tenure_months',
			$tenure,
			array_filter(
				array(
					'combined_churn_bps'   => $combined_bps,
					'derivation'           => '10000 / combined_churn_bps',
					'small_sample_warning' => $small ? true : null,
				),
				static function ( $v ) {
					return null !== $v;
				}
			)
		);

		$this->write_cash_flow_metrics( $provider_id, $month_start );

		$this->write_refund_rate_metrics( $provider_id );

		$this->write_forward_looking_metrics( $provider_id );

		$this->write_movement_metrics( $provider_id, $month_start );

		// 9. Acquisition funnel (Phase 11a).
		$trial = $this->compute_trial_conversion( $provider_id );
		$this->write_today( $provider_id, 'trial_conversion_bps', $trial['rate_bps'], $trial['meta'] );

		$wp_signup = $this->compute_wp_signup_conversion( $provider_id );
		$this->write_today( $provider_id, 'wp_signup_conversion_bps', $wp_signup['rate_bps'], $wp_signup['meta'] );

		// 10. Mix / breakdown.
		// plan_mix value column carries interval-unit count (meaningful integer);
		// the JSON breakdown lives in metadata.
		$plan_mix = $this->compute_plan_mix( $active_data );
		$this->write_today( $provider_id, 'plan_mix', count( $plan_mix ), $plan_mix );

		$plan_breakdown = $this->compute_plan_breakdown( $active_data );
		$this->write_today( $provider_id, 'plan_breakdown', count( $plan_breakdown ), array( 'plans' => $plan_breakdown ) );

		$one_off = $this->compute_one_off_product_breakdown( $provider_id );
		$this->write_today(
			$provider_id,
			'one_off_product_breakdown',
			$one_off['value_cents'],
			$one_off['meta']
		);
		$this->write_today( $provider_id, 'one_off_count_30d', $one_off['count_30d'] );
		$this->write_today( $provider_id, 'one_off_refund_count_30d', $one_off['refund_count_30d'] );
		$this->write_today( $provider_id, 'one_off_refund_amount_30d', $one_off['refund_amount_30d'] );

		// 11. History series (12 monthly rows each).
		// All three 12-month history series share their underlying data via 3 queries
		// instead of 48 (was 12 per series × 3 series + duplicate per-month fetches).
		$this->compute_and_write_all_history( $provider_id );

		// 12. Prune old as-of-today rows BEFORE family hooks fire so listeners
		// observe a clean retention window.
		$this->prune_old_as_of_today_rows( $provider_id );

		$this->write_visibility_counters( $provider_id, $active_data );

		// One-shot: spend THIS provider's pricing-recompute suppression now that its
		// rows have been recomputed under the new pricing logic.
		// ⚠ PER PROVIDER SINCE 1.2.34, AND THE GLOBAL VERSION WAS A LIVE BUG.
		// WHY is adjudicated once, on SadAnalytics_Model_Subscription::amount_events_suppressed(),
		// which owns the option; it is not restated here, because this account
		// stood in both places and two copies drift one at a time.
		// The one fact that belongs at this call site: the guard is inside
		// clear_recompute_suppression(), which skips the write entirely when
		// nothing is armed, so calling it unconditionally here is safe.
		SadAnalytics_Model_Subscription::clear_recompute_suppression( $provider_id );

		// 13c (B3.1): flush any metric rows not already flushed by
		// compute_and_write_all_history() — a no-op in the current code path
		// since every write_monthly()/write_today() call happens before or
		// inside that method, kept here as a defensive final flush before the
		// family hooks fire so listeners always observe committed data.
		$this->flush_metric_buffer();

		// 14. Hooks fire in documented order: trial_conversion → ltv → one_off_breakdown → metrics_calculated.
		// See class docblock + phase11.html "Hook Firing Sequence".
		// Payload shape (@since 1.2.33): assoc array first, $provider_id second.
		// These four previously passed $provider_id FIRST, inverting the binding
		// convention every other SadAnalytics action follows.
		do_action(
			'sadanalytics_trial_conversion_calculated',
			array(
				'trial'     => $trial,
				'wp_signup' => $wp_signup,
			),
			$provider_id
		);
		do_action(
			'sadanalytics_ltv_calculated',
			array(
				'ltv_cents' => $ltv_cents,
				'tenure'    => $tenure,
			),
			$provider_id
		);
		do_action(
			'sadanalytics_one_off_breakdown_calculated',
			array( 'meta' => $one_off['meta'] ),
			$provider_id
		);
		do_action( 'sadanalytics_metrics_calculated', array(), $provider_id );
	}

	// -------------------------------------------------------------------------
	// calculate_all() phase blocks
	//
	// Assigning no local that a later block reads is what makes a block `void`,
	// and `void` is what makes the extraction provable: sub-phase 5c's binding
	// proof inlines each body back at its call site and requires the result to
	// be byte-identical to the pre-extraction body.
	//
	// ⚠ THAT PROPERTY IS NECESSARY, NOT SUFFICIENT. TEN of the sixteen numbered
	// blocks are void -- 5, 6, 7, 8, 11, 12, 13, 13b, 13c and 14. SIX of those
	// ten are extracted here, as FIVE methods: 5, 6, 7 and 8 one apiece, and
	// 13 + 13b together, because they are two halves of one counter. Of the
	// remaining four, 11, 12 and 13c are already a single call each -- wrapping
	// one call in another method is indirection, not extraction -- and 14
	// consumes five locals produced by THREE earlier blocks (4, 9 and 10), so
	// extracting it would need a six-parameter signature, which is exactly what
	// task 59's parameter-tail census exists to remove.
	//
	// Each block moved with its own comments, so every note still sits beside
	// the code it describes. ⚠ ONE STATEMENT DELIBERATELY DID NOT MOVE:
	// clear_recompute_suppression() falls inside block 13b's comment region but
	// is a different concern from counting, so it stayed in the orchestrator.
	// "Each block moved whole" would therefore be false, and an earlier draft
	// of this banner said exactly that.
	//
	// ⚠ The block count above was wrong twice before it was measured. The
	// retraction, and the instrument bug behind it, are recorded ONCE -- in
	// tests/integration/test-calculate-all-seam-db.php, not restated here.
	// -------------------------------------------------------------------------

	/**
	 * Phase-block 5: cash collected for the current month, split by kind.
	 *
	 * @since 1.2.34
	 * @param int    $provider_id Provider row ID.
	 * @param string $month_start Y-m-01 for the current month.
	 * @return void
	 */
	private function write_cash_flow_metrics( int $provider_id, string $month_start ): void {
		// 5. Cash flow (monthly).
		$cash = $this->compute_cash_collected( $provider_id, $month_start );
		$this->write_monthly( $provider_id, 'cash_collected',           $month_start, $cash['total'] );
		$this->write_monthly( $provider_id, 'cash_collected_recurring', $month_start, $cash['recurring'] );
		$this->write_monthly( $provider_id, 'cash_collected_oneoff',    $month_start, $cash['oneoff'] );
	}

	/**
	 * Phase-block 6: the two split 30-day refund rates.
	 *
	 * @since 1.2.34
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	private function write_refund_rate_metrics( int $provider_id ): void {
		// 6. Refund metrics (split — Phase 11c). B3.3: both rates come from one
		// GROUP BY (currency, is_subscription_payment) query instead of two.
		$refund_rates = $this->compute_refund_rates( $provider_id );
		$refund_sub   = $refund_rates['subscription'];
		$refund_one   = $refund_rates['one_off'];
		$this->write_today(
			$provider_id,
			'subscription_refund_rate_30d_bps',
			$refund_sub['rate_bps'],
			array( 'refunded_cents' => $refund_sub['refunded'], 'gross_cents' => $refund_sub['gross'], 'window_days' => 30 )
		);
		$this->write_today(
			$provider_id,
			'one_off_refund_rate_30d_bps',
			$refund_one['rate_bps'],
			array( 'refunded_cents' => $refund_one['refunded'], 'gross_cents' => $refund_one['gross'], 'window_days' => 30 )
		);
	}

	/**
	 * Phase-block 7: revenue at risk, recovery, upcoming renewals and pending
	 * cancellations.
	 *
	 * @since 1.2.34
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	private function write_forward_looking_metrics( int $provider_id ): void {
		// 7. Forward-looking.
		$this->write_today(
			$provider_id,
			'failed_payment_revenue_at_risk',
			$this->compute_failed_payment_revenue( $provider_id )
		);
		$recovery = $this->compute_recovery( $provider_id );
		$this->write_today(
			$provider_id,
			'recovery_rate_bps',
			$recovery['rate_bps'],
			array(
				'recovered_count' => $recovery['recovered'],
				'total_failed'    => $recovery['total'],
				'window_days'     => 90,
			)
		);
		$this->write_today( $provider_id, 'recovered_revenue', $recovery['recovered_amount'], array( 'window_days' => 90 ) );
		$upcoming = $this->compute_upcoming_renewals( $provider_id );
		$this->write_today(
			$provider_id,
			'upcoming_renewals_30d',
			$upcoming['amount'],
			array(
				'subscription_count' => $upcoming['count'],
				'earliest_renewal'   => $upcoming['earliest'],
				'latest_renewal'     => $upcoming['latest'],
			)
		);
		$pending = $this->compute_pending_cancellations( $provider_id );
		$this->write_today( $provider_id, 'pending_cancellations_count', $pending['count'], $pending['meta'] );
		$this->write_today( $provider_id, 'pending_cancellations_mrr',   $pending['mrr'],   $pending['meta'] );
	}

	/**
	 * Phase-block 8: 7- and 30-day movement counts, plus net new MRR.
	 *
	 * ⚠ net_new_mrr is the one row here with a MONTHLY period_start, which is
	 * why this block needs $month_start while the six movement rows do not.
	 *
	 * @since 1.2.34
	 * @param int    $provider_id Provider row ID.
	 * @param string $month_start Y-m-01 for the current month.
	 * @return void
	 */
	private function write_movement_metrics( int $provider_id, string $month_start ): void {
		// 8. Movement (as-of-today).
		$movement = $this->compute_movement_counts( $provider_id );
		$this->write_today( $provider_id, 'new_subscribers_7d',   $movement['new_7d'] );
		$this->write_today( $provider_id, 'cancellations_7d',     $movement['cancelled_7d'] );
		$this->write_today( $provider_id, 'new_subscribers_30d',  $movement['new_30d'] );
		$this->write_today( $provider_id, 'cancellations_30d',    $movement['cancelled_30d'] );
		$this->write_today(
			$provider_id,
			'net_new_subscribers_7d',
			$movement['new_7d'] - $movement['cancelled_7d'],
			array( 'new' => $movement['new_7d'], 'cancelled' => $movement['cancelled_7d'] )
		);
		$this->write_today(
			$provider_id,
			'net_new_subscribers_30d',
			$movement['new_30d'] - $movement['cancelled_30d'],
			array( 'new' => $movement['new_30d'], 'cancelled' => $movement['cancelled_30d'] )
		);

		// net_new_mrr (monthly).
		$net_new_mrr = $this->compute_net_new_mrr( $provider_id, $month_start );
		$this->write_monthly(
			$provider_id,
			'net_new_mrr',
			$month_start,
			$net_new_mrr['net'],
			array( 'new_mrr_cents' => $net_new_mrr['new'], 'churned_mrr_cents' => $net_new_mrr['churned'] )
		);
	}

	/**
	 * Phase-blocks 13 and 13b: the two per-provider visibility counters behind
	 * the MRR-excluded admin notice.
	 *
	 * ⚠ THESE DO NOT TRAVEL ON THE METRICS TABLE. Both are written through
	 * write_provider_count(), which calls update_option()/delete_option(). A
	 * test reading wp_sadanalytics_metrics cannot observe this method at all, so its
	 * coverage in Test_Calculate_All_Seam_DB asserts the OPTIONS instead --
	 * and on a fixture where both counts are non-zero, because a zero unsets
	 * the key and an emptied map deletes the option, which is exactly what
	 * deleting this call would produce.
	 *
	 * @since 1.2.34
	 * @param int   $provider_id Provider row ID.
	 * @param array $active_data Rows already loaded by phase-block 1.
	 * @return void
	 */
	private function write_visibility_counters( int $provider_id, array $active_data ): void {
		// 13. Persist THIS provider's excluded-SUBSCRIPTION count for the admin
		// notice. Stored under this provider's own key and summed on read — a
		// provider that excludes nothing must not speak for one that does.
		// ⚠ NOT $this->excluded_count — that counts conversion ATTEMPTS, and the
		// notice reports whatever is stored here as a subscription count. See
		// count_unconvertible_contributing().
		self::write_provider_count(
			self::OPTION_MRR_EXCLUDED_COUNT,
			$provider_id,
			$this->count_unconvertible_contributing( $active_data )
		);

		// 13b. Count unpriceable active subs (tiered price with inaccessible tier table,
		// so monthly_amount = 0 and they contribute $0 to MRR silently). A coarse
		// LIKE on the JSON text is deliberate — no JSON_EXTRACT dependency, and
		// this is a visibility counter, not a financial aggregate.
		// NOTE: the metadata LIKE triggers a full table scan; acceptable at typical
		// subscription volumes. A dedicated boolean column would be the fix if this
		// ever shows up in slow-query logs on a large dataset.
		global $wpdb;
		$unpriceable = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT COUNT(*) FROM %i
			 WHERE provider_id = %d
			   AND status IN ( " . implode( ',', array_fill( 0, count( self::MRR_STATUSES ), '%s' ) ) . " )
			   AND metadata LIKE %s",
			array_merge(
				array( SadAnalytics_DB_Helper::table( 'subscriptions' ), $provider_id ),
				self::MRR_STATUSES,
				array( '%' . $wpdb->esc_like( '"unpriceable":true' ) . '%' )
			)
		) );
		// Stored per provider and summed on read, like the exclusion count above:
		// the COUNT(*) is already scoped to $provider_id, so a single global
		// option made every provider overwrite the last — and the else-branch
		// made a provider with none DELETE the notice for one that had some.
		self::write_provider_count( self::OPTION_UNPRICEABLE_COUNT, $provider_id, $unpriceable );
	}

	// -------------------------------------------------------------------------
	// Static helpers
	// -------------------------------------------------------------------------

	/**
	 * Write or update a single metric row including optional metadata.
	 *
	 * Two literal statements, one per value shape: an insufficient-data row
	 * (`$value` null) writes a literal `NULL`, because prepare() cannot bind NULL,
	 * and every other row binds a `%d`. Until 1.3.2 one statement interpolated the
	 * chosen fragment; the wordpress.org review flags any interpolated fragment.
	 *
	 * ⚠ `$stamp` IS NOT THE SAME SHAPE AS SadAnalytics_Comparable_History::row()'s, DESPITE
	 * THE SHARED NAME. That one carries a `now` because it is a pure row builder
	 * handed its timestamp; this method calls sadanalytics_now_utc() itself, so a `now`
	 * passed here would be silently ignored. Two keys, not three.
	 *
	 * ⚠ AND ITS KEYS ARE CAST HERE WHILE row()'s ARE NOT -- deliberately, not by
	 * oversight. This method is PUBLIC and has a cross-class caller
	 * (SadAnalytics_Cohort_Calculator), so its bundle arrives from outside the file;
	 * row() is private with eight call sites in its own file, all passing a
	 * builder-made stamp. Same shape, different trust boundary.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 Provider id and currency are taken as one `$stamp` array
	 *               rather than two positional parameters straddling the varying
	 *               ones (phase-5 task 59).
	 * @since 1.3.2  One literal statement per value shape (wordpress.org review).
	 * @param array    $stamp        Per-run invariants: { provider_id: int,
	 *                               currency: string (uppercased internally) }.
	 * @param string   $metric_key   Metric key (e.g. 'mrr', 'voluntary_churn_bps').
	 * @param string   $period_start Y-m-d string (first of month or today).
	 * @param int|null $value        Integer value (cents/count/basis points), or null for insufficient-data rows.
	 * @param string   $metadata     JSON string; pass '' for no metadata.
	 * @return void
	 */
	public static function upsert_metric_with_meta(
		array $stamp,
		string $metric_key,
		string $period_start,
		?int $value,
		string $metadata = ''
	): void {
		global $wpdb;

		$provider_id = (int) $stamp['provider_id'];
		$now         = sadanalytics_now_utc();
		$meta_arg    = ( '' !== $metadata ) ? $metadata : null;
		$currency    = strtoupper( (string) $stamp['currency'] );
		$table       = SadAnalytics_DB_Helper::table( 'metrics' );

		if ( null === $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i
						(provider_id, metric_key, period_start, currency, value, metadata, calculated_at)
					 VALUES (%d, %s, %s, %s, NULL, %s, %s)
					 ON DUPLICATE KEY UPDATE
					   value         = NULL,
					   metadata      = VALUES(metadata),
					   calculated_at = VALUES(calculated_at)",
					$table,
					$provider_id,
					$metric_key,
					$period_start,
					$currency,
					$meta_arg,
					$now
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i
						(provider_id, metric_key, period_start, currency, value, metadata, calculated_at)
					 VALUES (%d, %s, %s, %s, %d, %s, %s)
					 ON DUPLICATE KEY UPDATE
					   value         = VALUES(value),
					   metadata      = VALUES(metadata),
					   calculated_at = VALUES(calculated_at)",
					$table,
					$provider_id,
					$metric_key,
					$period_start,
					$currency,
					$value,
					$meta_arg,
					$now
				)
			);
		}
	}

	// -------------------------------------------------------------------------
	// Currency conversion
	// -------------------------------------------------------------------------

	/**
	 * Convert a cents amount to the majority currency.
	 *
	 * Returns null when no exchange rate is available. On null return, this method
	 * automatically increments $this->excluded_count — callers must NOT increment
	 * themselves. This makes the exclusion-tracking contract impossible to forget:
	 * any code path that calls this helper participates in the exclusion count
	 * by construction.
	 *
	 * @since 1.0.0
	 * @param int    $cents         Amount in $from_currency cents.
	 * @param string $from_currency ISO 4217.
	 * @return int|null Converted cents, or null when unconvertible (excluded_count is bumped).
	 */
	private function convert_to_majority( int $cents, string $from_currency ): ?int {
		if ( null === $this->converter ) {
			$this->converter = new SadAnalytics_Currency_Converter( $this->majority_currency );
		}
		$before = $this->converter->excluded_count();
		$result = $this->converter->to_majority( $cents, $from_currency );
		$this->excluded_count += ( $this->converter->excluded_count() - $before );
		return $result;
	}

	/**
	 * Convert an amount to the majority currency, or 0 when unconvertible.
	 *
	 * Replaces TWELVE copies of
	 *
	 *     $c = $this->convert_to_majority( $amount, $currency );
	 *     if ( null !== $c ) { $accumulator += $c; }
	 *
	 * written in three spellings -- the null-check above, a `null === … continue`
	 * guard, and an assignment into a zero-initialised variable. Callers now read
	 * `$accumulator += $this->converted_or_zero( … );`, which keeps the
	 * accumulation visible at the call site.
	 *
	 * ⚠ THE COUNT HERE IS CALL SITES OF THIS METHOD, AND NOTHING ELSE. It read
	 * "thirteen" from 8ccb0a3 until 2026-08-16, conflating this method's callers
	 * with task 44's whole population. They are not the same set, and the
	 * difference is the entire lesson of that task.
	 *
	 * NINETEEN sites in this class convert and then accumulate. The shape is one
	 * base converter with TWO SIBLING WRAPPERS over it -- not a chain:
	 *
	 *     convert_to_majority()                  the base; counts exclusions
	 *       |- converted_or_zero()               <- 12 accumulating sites
	 *       `- point_in_time_converted_amount()  <-  2 accumulating sites
	 *
	 *   12  call this method                                } route through a
	 *  + 2  call its sibling wrapper                        } wrapper: 14
	 *  + 3  call convert_to_majority() directly, behind a guard that ALSO skips
	 *       other work, so they must stay inline
	 *  + 2  static pie builders holding a LOCAL converter, by design
	 *  = 19
	 *
	 * The plan said 4. Successive scans said 9, 11, 13, then 15.
	 * compute_cash_collected() was found last, at the task-44 pinning round, in
	 * the one place a scan keyed on the new spelling could never look: a site
	 * still written the old way. Every count in that progression was produced by
	 * a scan that agreed with whatever spelling had already been found.
	 *
	 * ⚠ THE THREE GUARDED SITES ARE NOT MEMBERS; THEIR METHODS ARE. Each of
	 * compute_refund_rates(), compute_one_off_product_breakdown() and
	 * compute_and_write_all_history() holds a converted site AND a separate
	 * guarded one, so all three methods are pinned in CONVERTED_SITES while these
	 * particular sites are excluded. Each guard skips further work -- a second
	 * conversion, or a row/plan count -- so folding it in would change
	 * excluded_count or start counting unconvertible rows.
	 * compute_cash_collected()'s guard skipped nothing but three accumulations of
	 * the same value, which is why `+= 0` there is provably behaviour-neutral.
	 *
	 * ⚠ RETURNS A VALUE RATHER THAN TAKING THE ACCUMULATOR BY REFERENCE. The first
	 * draft did the latter, and by-reference hid the write from the call site: a
	 * loop in which nothing visibly assigns the accumulator. It also gets a real
	 * `: int`, which the integer-cents rule wants and which by-reference could only
	 * document. (An earlier version of this block also argued that by-reference
	 * suppresses `Undefined array key` diagnostics. True of PHP, but irrelevant
	 * here on both counts: the integration suite that runs this code sets neither
	 * failOnWarning nor convertWarningsToExceptions, and all three array-slot
	 * accumulators pre-initialise their key on the line above, so the inline form
	 * could not have raised one either.)
	 *
	 * ⚠ INSTANCE METHOD, DELIBERATELY. It routes through convert_to_majority(), so
	 * every use participates in the internal exclusion-ATTEMPT counter. ⚠ Since
	 * 1.2.34 the admin notice is NOT built from that counter -- it is built from
	 * count_unconvertible_contributing(), a row count -- so the contract below is
	 * about keeping a diagnostic honest, not about protecting a user-facing figure.
	 * Two conversion loops in this class --
	 * compute_billing_period_breakdown() and compute_referral_source_breakdown() --
	 * must NOT use it. They re-read subscriptions the main MRR path has already
	 * counted, so routing them here would DOUBLE-COUNT exclusions; and they are
	 * static, which is what actually prevents it today. That contract is pinned by
	 * tests/integration/test-currency-exclusion-split-db.php, which asserts their
	 * staticness rather than trusting it.
	 *
	 * @since 1.2.33
	 * @param int    $cents    Amount in $currency cents.
	 * @param string $currency ISO 4217.
	 * @return int Converted cents, or 0 when no rate is available.
	 */
	private function converted_or_zero( int $cents, string $currency ): int {
		$converted = $this->convert_to_majority( $cents, $currency );

		return ( null === $converted ) ? 0 : $converted;
	}

	/**
	 * Resolve the majority currency for this run, self-healing a blank setting.
	 *
	 * If the stored majority_currency is empty (detection never ran, or was
	 * skipped because its 24h transient was stamped before data landed), derive
	 * the dominant currency from the actual data and persist it. This guarantees
	 * a single-currency site is never mass-excluded by defaulting to a foreign
	 * currency (the AUD-site MRR-$0 bug).
	 *
	 * @since 1.1.0
	 * @return string Uppercase ISO 4217 code.
	 */
	private function ensure_majority_currency(): string {
		$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		$current  = isset( $settings['majority_currency'] ) ? trim( (string) $settings['majority_currency'] ) : '';
		if ( '' !== $current ) {
			return sadanalytics_normalize_currency( $current );
		}

		$resolved = $this->detect_dominant_currency_from_data();
		if ( '' !== $resolved ) {
			$settings['majority_currency'] = $resolved;
			update_option( SadAnalytics_Core::OPTION_SETTINGS, $settings );
			return $resolved;
		}

		// No currency data anywhere yet — genuine fallback.
		return sadanalytics_get_majority_currency();
	}

	/**
	 * Most common currency across synced subscriptions + payments.
	 *
	 * @since 1.1.0
	 * @return string Uppercase ISO 4217 code, or '' when no currency data exists.
	 */
	private function detect_dominant_currency_from_data(): string {
		global $wpdb;

		$counts = array();
		// Short names WITHOUT the sadanalytics_ segment: SadAnalytics_DB_Helper::table() adds it.
		foreach ( array( 'subscriptions', 'payments' ) as $short ) {
			$table = SadAnalytics_DB_Helper::table( $short );
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( "SELECT currency, COUNT(*) AS cnt FROM %i WHERE currency != '' GROUP BY currency", $table ),
				ARRAY_A
			);
			if ( ! $rows ) {
				continue;
			}
			foreach ( $rows as $r ) {
				$code            = sadanalytics_normalize_currency( $r['currency'] );
				$counts[ $code ] = ( isset( $counts[ $code ] ) ? $counts[ $code ] : 0 ) + (int) $r['cnt'];
			}
		}

		return self::dominant_currency( $counts );
	}

	/**
	 * Pure: pick the currency with the highest count from a { code => count } map.
	 *
	 * @since 1.1.0
	 * @param array<string,int> $counts Currency code => row count.
	 * @return string The dominant code, or '' for an empty map.
	 */
	public static function dominant_currency( array $counts ): string {
		$best = '';
		$max  = -1;
		foreach ( $counts as $code => $cnt ) {
			if ( (int) $cnt > $max ) {
				$max  = (int) $cnt;
				$best = (string) $code;
			}
		}
		return $best;
	}

	/**
	 * Sum the converted majority-currency value of `monthly_amount` across rows.
	 *
	 * Rows whose currency lacks a rate are silently dropped — but
	 * convert_to_majority() has already incremented $excluded_count for each.
	 *
	 * @since 1.0.0
	 * @param array  $rows Rows with `monthly_amount` and `currency` keys.
	 * @return int Sum in majority-currency cents.
	 */
	private function sum_converted_monthly( array $rows ): int {
		$total = 0;
		foreach ( $rows as $row ) {
			$total += $this->converted_or_zero( (int) $row['monthly_amount'], (string) ( $row['currency'] ?? '' ) );
		}
		return $total;
	}

	// -------------------------------------------------------------------------
	// Writers (convenience wrappers)
	// -------------------------------------------------------------------------

	/**
	 * Write a monthly metric row (period_start = first-of-month) in majority currency.
	 *
	 * B3.1: appends to the per-run buffer instead of writing immediately;
	 * flush_metric_buffer() performs the actual batched write.
	 *
	 * @param int        $provider_id  Provider row ID.
	 * @param string     $metric_key   Metric key.
	 * @param string     $month_start  Y-m-01 string.
	 * @param int|null   $value        Integer value.
	 * @param array|null $metadata     Optional metadata (encoded as JSON).
	 * @return void
	 */
	private function write_monthly( int $provider_id, string $metric_key, string $month_start, ?int $value, array $metadata = array() ): void {
		$this->buffer_metric(
			$provider_id,
			$metric_key,
			$month_start,
			$value,
			empty( $metadata ) ? '' : (string) wp_json_encode( $metadata )
		);
	}

	/**
	 * Write an as-of-today metric row (period_start = today) in majority currency.
	 *
	 * B3.1: appends to the per-run buffer instead of writing immediately;
	 * flush_metric_buffer() performs the actual batched write.
	 *
	 * @since 1.0.0
	 * @since 1.2.33 period_start is now derived once from $run_now instead of a
	 *               fresh gmdate( 'Y-m-d' ) read per call — a run whose wall-clock
	 *               crosses UTC midnight used to scatter one run's as-of-today rows
	 *               across two different date keys, the same class of bug $run_now
	 *               was introduced to prevent for calculated_at.
	 * @param int        $provider_id Provider row ID.
	 * @param string     $metric_key  Metric key.
	 * @param int|null   $value       Integer value.
	 * @param array|null $metadata    Optional metadata.
	 * @return void
	 */
	private function write_today( int $provider_id, string $metric_key, ?int $value, array $metadata = array() ): void {
		$this->buffer_metric(
			$provider_id,
			$metric_key,
			substr( $this->run_now, 0, 10 ),
			$value,
			empty( $metadata ) ? '' : (string) wp_json_encode( $metadata )
		);
	}

	/**
	 * Append one metric row to the per-run buffer (B3.1).
	 *
	 * `metadata` is ALWAYS a string ('' for "no metadata"), never PHP null.
	 * SadAnalytics_DB_Helper::bulk_insert() treats a PHP-null column value as a
	 * literal SQL NULL, but the pre-batching upsert_metric_with_meta() path
	 * turned an empty `''` metadata argument into a PHP-null $wpdb->prepare()
	 * argument for a `%s` placeholder — and wpdb::_real_escape( null )
	 * returns `''`, so the column was actually stored as an empty string, not
	 * SQL NULL. Buffering PHP null here instead of '' would silently change
	 * stored metadata to real NULL and break the byte-identical
	 * reconciliation harness. `value`, by contrast, DOES use PHP null on
	 * purpose (insufficient-data rows) because the pre-batching code emitted
	 * a literal `NULL` SQL token for a null value — matching bulk_insert()'s
	 * own null-value handling exactly.
	 *
	 * @since 1.2.13
	 * @param int      $provider_id  Provider row ID.
	 * @param string   $metric_key   Metric key.
	 * @param string   $period_start Y-m-d string (first of month or today).
	 * @param int|null $value        Integer value, or null for insufficient-data rows.
	 * @param string   $metadata     JSON string; '' for no metadata.
	 * @return void
	 */
	private function buffer_metric( int $provider_id, string $metric_key, string $period_start, ?int $value, string $metadata ): void {
		// $this->majority_currency is already normalized/uppercase by every
		// path that sets it (ensure_majority_currency() routes through
		// sadanalytics_normalize_currency() / dominant_currency() / sadanalytics_get_majority_currency(),
		// all of which uppercase), so no per-row strtoupper() is needed here.
		$this->metric_buffer[] = array(
			'provider_id'   => $provider_id,
			'metric_key'    => $metric_key,
			'period_start'  => $period_start,
			'currency'      => $this->majority_currency,
			'value'         => $value,
			'metadata'      => $metadata,
			'calculated_at' => $this->run_now,
		);
	}

	/**
	 * Flush every buffered metric row (B3.1) in one
	 * SadAnalytics_DB_Helper::bulk_upsert() call (the natural key is uk_metric:
	 * provider_id/metric_key/period_start/currency, so the update-set is
	 * derived automatically as value/metadata/calculated_at — the same set
	 * upsert_metric_with_meta() maintained by hand). Safe to call more than
	 * once per run — a no-op once the buffer is empty (called at the end of
	 * both compute_and_write_all_history() and calculate_all() so a metric
	 * write added after the history step in a future change is still flushed
	 * without code needing to hunt for the one true call site).
	 *
	 * @since 1.2.13
	 * @return void
	 */
	private function flush_metric_buffer(): void {
		if ( empty( $this->metric_buffer ) ) {
			return;
		}
		$result = SadAnalytics_DB_Helper::bulk_upsert(
			$this->metric_buffer,
			SadAnalytics_DB_Helper::table( 'metrics' ),
			array( 'provider_id', 'metric_key', 'period_start', 'currency' )
		);
		if ( is_wp_error( $result ) ) {
			sadanalytics_debug_log( sprintf( 'bulk_upsert failed for sadanalytics_metrics (%d rows): %s', count( $this->metric_buffer ), $result->get_error_message() ) );
		}
		$this->metric_buffer = array();
	}

	// -------------------------------------------------------------------------
	// Base data fetchers
	// -------------------------------------------------------------------------

	/**
	 * Fetch all active subscription rows with the columns needed for headline metrics.
	 *
	 * @param int $provider_id Provider row ID.
	 * @return array[] Each row has: id, customer_id, status, source, plan_id, plan_name,
	 *                interval_unit, interval_count, monthly_amount, currency.
	 */
	private function fetch_active_subscriptions( int $provider_id ): array {
		global $wpdb;
		// ACTIVE_STATUSES, all four — universe for the trial/paused split.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, customer_id, status, source, plan_id, plan_name, interval_unit, interval_count, monthly_amount, currency
				 FROM %i
				 WHERE provider_id = %d
				   AND status IN ( " . implode( ',', array_fill( 0, count( self::ACTIVE_STATUSES ), '%s' ) ) . " )",
				array_merge( array( SadAnalytics_DB_Helper::table( 'subscriptions' ), $provider_id ), self::ACTIVE_STATUSES )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * COUNT(DISTINCT customer_id) for rows whose status is in the allowed set (B4).
	 *
	 * Used to produce separate paying-subscriber (MRR_STATUSES) and headline
	 * subscriber (SUBSCRIBER_STATUSES) counts from the same fetched data set.
	 *
	 * @since 1.1.0
	 * @param array    $rows             Rows with `customer_id` and `status` keys.
	 * @param string[] $allowed_statuses Status values to include.
	 * @return int
	 */
	private function count_distinct_customers_for( array $rows, array $allowed_statuses ): int {
		$ids = array();
		foreach ( $rows as $row ) {
			$status = (string) ( $row['status'] ?? '' );
			if ( ! in_array( $status, $allowed_statuses, true ) ) {
				continue;
			}
			$cid = (int) ( $row['customer_id'] ?? 0 );
			if ( $cid > 0 ) {
				$ids[ $cid ] = true;
			}
		}
		return count( $ids );
	}

	/**
	 * Count subscription ROWS whose status is in the allowlist. Unlike
	 * count_distinct_customers_for(), this counts contracts not people, so it is
	 * inherently per-provider and sums cleanly across providers. Powers the
	 * active_subscriptions metric (the dashboard's "Subscriptions" headline).
	 *
	 * @since 1.2.1
	 * @param array $rows    Subscription rows with a 'status' key.
	 * @param array $allowed Allowed status slugs.
	 * @return int
	 */
	public static function count_rows_for( array $rows, array $allowed ) {
		$n = 0;
		foreach ( $rows as $r ) {
			if ( isset( $r['status'] ) && in_array( $r['status'], $allowed, true ) ) {
				$n++;
			}
		}
		return $n;
	}

	/**
	 * Sum monthly_amount across rows whose status is in the allowed set,
	 * converting each to the majority currency via convert_to_majority()
	 * (which auto-increments $this->excluded_count for unconvertible rows).
	 *
	 * @param array    $rows
	 * @param string[] $allowed_statuses
	 * @return int Cents.
	 */
	private function sum_converted_monthly_amounts( array $rows, array $allowed_statuses ): int {
		$total = 0;
		foreach ( $rows as $row ) {
			$status = (string) ( $row['status'] ?? '' );
			if ( ! in_array( $status, $allowed_statuses, true ) ) {
				continue;
			}
			$amount   = (int) ( $row['monthly_amount'] ?? 0 );
			$currency = (string) ( $row['currency'] ?? '' );
			$total += $this->converted_or_zero( $amount, $currency );
		}
		return $total;
	}

	/**
	 * Annotate active rows in place with `_trialing_paid` (bool) and `_mrr_contributes`
	 * (bool) per the point-in-time definition, evaluated at $now. One batched payments
	 * query for the trialing subs only (active/past_due never need a paid check).
	 *
	 * @since 1.2.27
	 * @param array $rows        Active subscription rows (by reference).
	 * @param int   $provider_id Provider id.
	 * @return void
	 */
	private function annotate_mrr_contribution( array &$rows, int $provider_id ): void {
		global $wpdb;

		$trialing_ids = array();
		foreach ( $rows as $row ) {
			if ( SadAnalytics_Subscription_Status::TRIALING === (string) ( $row['status'] ?? '' ) ) {
				$sid = (int) ( $row['id'] ?? 0 );
				if ( $sid > 0 ) {
					$trialing_ids[] = $sid;
				}
			}
		}

		$paid_ts = array(); // sub_id => [unix ts, ...]
		if ( ! empty( $trialing_ids ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$pay = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT subscription_id, payment_date FROM %i
					 WHERE provider_id = %d AND status = %s AND is_refunded = 0
					   AND subscription_id IN (" . implode( ', ', array_fill( 0, count( $trialing_ids ), '%s' ) ) . ')',
					array_merge( array( SadAnalytics_DB_Helper::table( 'payments' ), $provider_id, SadAnalytics_Payment_Status::SUCCEEDED ), $trialing_ids )
				),
				ARRAY_A
			);
			foreach ( (array) $pay as $p ) {
				$sid = (int) $p['subscription_id'];
				$paid_ts[ $sid ][] = strtotime( (string) $p['payment_date'] . ' UTC' );
			}
		}

		$now_ts = strtotime( $this->run_now . ' UTC' );
		$grace  = self::trialing_paid_grace_seconds();

		foreach ( $rows as &$row ) {
			$status        = (string) ( $row['status'] ?? '' );
			$trialing_paid = false;
			if ( SadAnalytics_Subscription_Status::TRIALING === $status ) {
				$sid  = (int) ( $row['id'] ?? 0 );
				$days = self::interval_days( (string) ( $row['interval_unit'] ?? '' ), (int) ( $row['interval_count'] ?? 1 ) );
				$list = isset( $paid_ts[ $sid ] ) ? $paid_ts[ $sid ] : array();
				$trialing_paid = self::paid_covering( $list, $days, $now_ts, $grace );
			}
			$row['_trialing_paid'] = $trialing_paid;
			/**
			 * Filter the per-subscription "counts toward MRR" decision for the LIVE
			 * headline path only. NOTE: this governs the PHP live metrics; the history
			 * (history_mrr_contributes), cohort, live-NRR, and SQL report-card paths
			 * mirror the DEFAULT rule and are NOT re-filtered here, so overriding this
			 * shifts the headline away from those surfaces. Prefer the default unless
			 * you intend a headline-only adjustment.
			 *
			 * @since 1.2.27
			 * @param bool   $contributes   Default decision from mrr_contributing_at().
			 * @param string $status        Subscription status at now.
			 * @param bool   $trialing_paid Whether a trialing sub's current period is paid.
			 */
			$row['_mrr_contributes'] = (bool) apply_filters(
				'sadanalytics_mrr_contributing',
				self::mrr_contributing_at( $status, $trialing_paid ),
				$status,
				$trialing_paid
			);
		}
		unset( $row );
	}

	/**
	 * Sum converted monthly_amount over rows flagged `_mrr_contributes`.
	 *
	 * @since 1.2.27
	 * @param array $rows Annotated rows.
	 * @return int Cents.
	 */
	private function sum_converted_monthly_contributing( array $rows ): int {
		$total = 0;
		foreach ( $rows as $row ) {
			if ( empty( $row['_mrr_contributes'] ) ) {
				continue;
			}
			$total += $this->converted_or_zero( (int) ( $row['monthly_amount'] ?? 0 ), (string) ( $row['currency'] ?? '' ) );
		}
		return $total;
	}

	/**
	 * Count rows that WOULD have reached MRR but whose currency has no rate.
	 *
	 * ⚠ THIS DOCBLOCK IS THE SINGLE ADJUDICATION OF ONE QUESTION: what this term
	 * counts, ATTEMPTS vs ROWS. Every PRODUCTION site points here for that; the
	 * three test-file headers restate it for their own readers, deliberately. An
	 * earlier round restated the ATTEMPTS-vs-ROWS account across the calculator,
	 * the admin class and three test files, and one of those copies had already
	 * gone wrong by the next review — the standing rule (adjudicate once, point
	 * at it) proving itself the hard way.
	 *
	 * This is the figure the notice reports, and it counts SUBSCRIPTIONS — which is
	 * what the notice says. The attempt counter ($excluded_count) cannot serve that
	 * purpose: SadAnalytics_Currency_Converter increments per CALL, and the calculator
	 * converts a row once per metric AND once per month of the trailing TWELVE-month
	 * history window it was active in, so the overstatement scaled with tenure up to
	 * a twelve-month ceiling. ⚠ Do not restate a multiplier:
	 * the "fifteen" earlier prose quoted is a property of ONE long-lived test
	 * fixture, not a law. Test_Currency_Exclusion_Split_DB owns that absolute.
	 *
	 * Counts only `_mrr_contributes` rows. A PAUSED unconvertible subscription is
	 * excluded from MRR by its STATUS and appears in `paused_count`, so counting
	 * it here would blame the currency for an exclusion the currency did not
	 * cause. (Its AMOUNT is silently zero inside `mrr_paused`, which converts the
	 * same way, so `mrr_paused` can be understated with no notice at all: a
	 * separate gap this counter does not claim to cover.)
	 *
	 * ⚠ SCOPE, STATED BECAUSE IT NARROWED. The attempt counter was bumped by every
	 * converting site in the class; this sees only $active_data, so unconvertible
	 * amounts in payments, refunds, cash flow and the history of CANCELLED
	 * subscriptions no longer raise this notice. Deliberate — the notice says
	 * "excluded from MRR", and those are not MRR. Report surfaces keep their own
	 * `SadAnalytics_Currency_Converter::excluded_note()`.
	 *
	 * Since 1.3.0 the admin notice reports this count in its own sentence
	 * (SadAnalytics_Admin::mrr_excluded_message()), not summed with unpriceable_count(),
	 * so a row both counters see is named once by each.
	 *
	 * Costs no query: $active_data is already loaded, and has_rate() is the
	 * converter's own predicate rather than a re-derivation of the rule.
	 *
	 * @since 1.2.34
	 * @param array $rows Annotated rows.
	 * @return int
	 */
	private function count_unconvertible_contributing( array $rows ): int {
		$count = 0;
		foreach ( $rows as $row ) {
			if ( empty( $row['_mrr_contributes'] ) ) {
				continue;
			}
			// ⚠ ZERO IS CONVERTED, NOT EXCLUDED. to_majority() returns 0 for zero
			// cents BEFORE it looks at the rate, so a $0 row is never dropped from
			// MRR and never records an exclusion. Counting it here would raise the
			// notice on a site with nothing excluded — and every UNPRICEABLE row is
			// $0 in the common case, so it would double-count each row that is both
			// unpriceable and unconvertible. ⚠ The zero rule NARROWS that overlap and
			// does not close it: a non-zero row that is both is named by both of
			// the notice's sentences (SadAnalytics_Admin::mrr_excluded_message(), 1.3.0).
			if ( 0 === (int) ( $row['monthly_amount'] ?? 0 ) ) {
				continue;
			}
			if ( ! $this->converter->has_rate( (string) ( $row['currency'] ?? '' ) ) ) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * Distinct customers over rows flagged `_mrr_contributes` (the ARPU/LTV denominator).
	 *
	 * @since 1.2.27
	 * @param array $rows Annotated rows.
	 * @return int
	 */
	private function count_distinct_customers_contributing( array $rows ): int {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( empty( $row['_mrr_contributes'] ) ) {
				continue;
			}
			$cid = (int) ( $row['customer_id'] ?? 0 );
			if ( $cid > 0 ) {
				$ids[ $cid ] = true;
			}
		}
		return count( $ids );
	}

	/**
	 * Sum converted monthly_amount over UNPAID trialing rows (the adjusted mrr_trial).
	 *
	 * @since 1.2.27
	 * @param array $rows Annotated rows.
	 * @return int Cents.
	 */
	private function sum_converted_unpaid_trialing( array $rows ): int {
		$total = 0;
		foreach ( $rows as $row ) {
			if ( SadAnalytics_Subscription_Status::TRIALING !== (string) ( $row['status'] ?? '' ) || ! empty( $row['_trialing_paid'] ) ) {
				continue;
			}
			$total += $this->converted_or_zero( (int) ( $row['monthly_amount'] ?? 0 ), (string) ( $row['currency'] ?? '' ) );
		}
		return $total;
	}

	/**
	 * Count rows with a specific status.
	 *
	 * @param array  $rows
	 * @param string $status
	 * @return int
	 */
	private function count_subs_with_status( array $rows, string $status ): int {
		$n = 0;
		foreach ( $rows as $row ) {
			if ( ( $row['status'] ?? '' ) === $status ) {
				++$n;
			}
		}
		return $n;
	}

	// -------------------------------------------------------------------------
	// Churn
	// -------------------------------------------------------------------------

	/**
	 * Compute voluntary and involuntary churn counts/rates using event-history EXISTS classification.
	 *
	 * Involuntary cancellation = cancellation_reason in (payment_failed, payment_disputed)
	 *   OR exists a past_due/unpaid status_changed event within 30 days before cancelled_at.
	 * Voluntary = total cancellations - involuntary.
	 *
	 * @since 1.2.33 Numerator's cancelled_at boundary changed from `>=` to `>`
	 *               so it exactly matches the denominator's `> T-30d` boundary;
	 *               a row cancelled at exactly T-30d was previously counted in
	 *               the numerator without ever being in the denominator (Task 11).
	 * @param int $provider_id
	 * @return array {
	 *   @type int $voluntary_bps_raw       Voluntary rate in bps before NULL-on-small-denominator.
	 *   @type int $involuntary_bps_raw     Involuntary rate in bps before NULL.
	 *   @type ?int $voluntary_bps          Final value (null when denom too small).
	 *   @type ?int $involuntary_bps        Final value.
	 *   @type array $meta_voluntary
	 *   @type array $meta_involuntary
	 * }
	 */
	private function compute_churn_counts( int $provider_id ): array {
		global $wpdb;

		// Denominator: all-source subscriptions active 30 days ago (native + detected + manual).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$denominator = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE provider_id = %d
				   AND started_at <= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY )
				   AND ( cancelled_at IS NULL OR cancelled_at > DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY ) )",
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id
			)
		);

		// Total + involuntary cancellations in one pass. The involuntary predicate
		// (payment-related reason OR a past_due/unpaid event in the 30 days before
		// cancellation) is the single shared definition so it can't drift from the
		// dashboard churn band.
		// Numerator: all-source subs cancelled in the window that also STARTED before
		// the window (classic starting-cohort restriction so rate cannot exceed 100%).
		// cancelled_at uses the same strict `>` boundary as the denominator's
		// `> T-30d` above (Task 11): a row cancelled at exactly T-30d is not part
		// of the denominator's active-at-T-30d cohort, so it must not be counted
		// here either -- a prior `>=` let it into the numerator without ever
		// being in the denominator.
		$involuntary = self::involuntary_cancellation_sql( 's' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$involuntary} is involuntary_cancellation_sql(), the shared involuntary-churn rule (the events table from SadAnalytics_DB_Helper::table(), the payment-failure reasons and the dunning statuses from class constants), kept as one definition; it carries no placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
				   COUNT(*) AS total_cancellations,
				   SUM( CASE WHEN {$involuntary} THEN 1 ELSE 0 END ) AS involuntary_count
				 FROM %i s
				 WHERE s.provider_id = %d
				   AND s.cancelled_at > DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY )
				   AND s.started_at <= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY )",
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$total_cancellations = is_array( $row ) ? (int) $row['total_cancellations'] : 0;
		$involuntary_count   = is_array( $row ) ? (int) $row['involuntary_count'] : 0;
		$voluntary_count     = max( 0, $total_cancellations - $involuntary_count );

		$voluntary_bps_raw   = ( $denominator > 0 ) ? (int) round( $voluntary_count   / $denominator * 10000 ) : 0;
		$involuntary_bps_raw = ( $denominator > 0 ) ? (int) round( $involuntary_count / $denominator * 10000 ) : 0;

		$insufficient = ( $denominator < self::MIN_CONVERSION_DENOMINATOR );

		$meta_voluntary = array(
			'numerator'           => $voluntary_count,
			'denominator'         => $denominator,
			'window_days'         => 30,
		);
		$meta_involuntary = array(
			'numerator'           => $involuntary_count,
			'denominator'         => $denominator,
			'window_days'         => 30,
		);
		if ( $insufficient ) {
			$meta_voluntary['insufficient_data']   = true;
			$meta_involuntary['insufficient_data'] = true;
		}

		return array(
			'voluntary_bps_raw'   => $voluntary_bps_raw,
			'involuntary_bps_raw' => $involuntary_bps_raw,
			'voluntary_bps'       => $insufficient ? null : $voluntary_bps_raw,
			'involuntary_bps'     => $insufficient ? null : $involuntary_bps_raw,
			'meta_voluntary'      => $meta_voluntary,
			'meta_involuntary'    => $meta_involuntary,
		);
	}

	// -------------------------------------------------------------------------
	// LTV / tenure
	// -------------------------------------------------------------------------

	/**
	 * LTV = ARPU × (1 / monthly_churn_rate). Math: arpu_cents × 10000 / combined_churn_bps.
	 *
	 * @param int|null $arpu_cents
	 * @param int      $combined_churn_bps
	 * @return int|null Null only when ARPU is null OR combined churn is zero (division by zero).
	 */
	private function compute_ltv( ?int $arpu_cents, int $combined_churn_bps ): ?int {
		if ( null === $arpu_cents || $combined_churn_bps <= 0 ) {
			return null;
		}
		return (int) round( $arpu_cents * 10000 / $combined_churn_bps );
	}

	/**
	 * Average tenure in months = 1 / monthly_churn_rate = 10000 / combined_bps.
	 *
	 * @param int $combined_churn_bps
	 * @return int|null
	 */
	private function compute_tenure( int $combined_churn_bps ): ?int {
		if ( $combined_churn_bps <= 0 ) {
			return null;
		}
		return (int) round( 10000 / $combined_churn_bps );
	}

	// -------------------------------------------------------------------------
	// Cash flow
	// -------------------------------------------------------------------------

	/**
	 * Compute cash_collected, cash_collected_recurring, cash_collected_oneoff for current month.
	 *
	 * Per-row: amount - COALESCE(refunded_amount, 0), then convert to majority currency.
	 * Net of refunds correctly: $100 charge - $20 refund = $80.
	 *
	 * @param int    $provider_id
	 * @param string $month_start Y-m-01.
	 * @return array { total: int, recurring: int, oneoff: int }
	 */
	private function compute_cash_collected( int $provider_id, string $month_start ): array {
		global $wpdb;

		// Range comparison instead of DATE_FORMAT() so the payment_date index can be used.
		$next_month = gmdate( 'Y-m-01', strtotime( $month_start . ' +1 month' ) );

		// GROUP BY (currency, is_subscription_payment) keeps the result set small even
		// when the underlying table has 100k+ rows — typically ≤ 6 result rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					currency,
					is_subscription_payment,
					SUM( amount )                            AS gross_native,
					SUM( COALESCE( refunded_amount, 0 ) )    AS refunded_native
				 FROM %i
				 WHERE provider_id = %d
				   AND status = %s
				   AND payment_date >= %s
				   AND payment_date <  %s
				 GROUP BY currency, is_subscription_payment",
				SadAnalytics_DB_Helper::table( 'payments' ),
				$provider_id,
				SadAnalytics_Payment_Status::SUCCEEDED,
				$month_start . ' 00:00:00',
				$next_month  . ' 00:00:00'
			),
			ARRAY_A
		);

		$total = 0;
		$recur = 0;
		$one   = 0;
		foreach ( (array) $rows as $row ) {
			$net_native = (int) $row['gross_native'] - (int) $row['refunded_native'];
			$converted  = $this->converted_or_zero( $net_native, (string) $row['currency'] );
			$total     += $converted;
			if ( ! empty( $row['is_subscription_payment'] ) ) {
				$recur += $converted;
			} else {
				$one += $converted;
			}
		}

		return array( 'total' => $total, 'recurring' => $recur, 'oneoff' => $one );
	}

	// -------------------------------------------------------------------------
	// Refund rates
	// -------------------------------------------------------------------------

	/**
	 * Compute refund_rate_30d for BOTH subscription (is_subscription_payment=1)
	 * and one-off (0) payments in a single query.
	 *
	 * Numerator: SUM(refunded_amount) converted to majority. Denominator: SUM(amount) converted.
	 * Rate = (int) round( refunded / gross × 10000 ). NULL when gross == 0.
	 *
	 * B3.3: was two separate calls (one per is_subscription_payment value),
	 * each with its own WHERE-filtered GROUP BY currency query. is_subscription_payment
	 * is a NOT NULL TINYINT (0/1 only — see SadAnalytics_Activator::create_tables()), so
	 * folding it into the GROUP BY and splitting the two totals in PHP produces
	 * byte-identical per-side gross/refunded/rate_bps values from one query.
	 *
	 * @since 1.2.8
	 * @param int $provider_id
	 * @return array { subscription: {rate_bps,refunded,gross}, one_off: {rate_bps,refunded,gross} }.
	 */
	private function compute_refund_rates( int $provider_id ): array {
		global $wpdb;
		// GROUP BY currency, is_subscription_payment keeps the result set tiny on high-volume sites.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					currency,
					is_subscription_payment,
					SUM( amount )                         AS gross_native,
					SUM( COALESCE( refunded_amount, 0 ) ) AS refunded_native
				 FROM %i
				 WHERE provider_id = %d
				   AND status = %s
				   AND payment_date >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY )
				 GROUP BY currency, is_subscription_payment",
				SadAnalytics_DB_Helper::table( 'payments' ),
				$provider_id,
				SadAnalytics_Payment_Status::SUCCEEDED
			),
			ARRAY_A
		);

		// Named buckets (not the raw 1/0 column value) to match the sibling
		// compute_cash_collected()'s 'recurring'/'oneoff' convention just above.
		$totals = array(
			'subscription' => array( 'gross' => 0, 'refunded' => 0 ),
			'one_off'      => array( 'gross' => 0, 'refunded' => 0 ),
		);
		foreach ( (array) $rows as $row ) {
			$bucket           = ( (int) $row['is_subscription_payment'] ) ? 'subscription' : 'one_off';
			$currency         = (string) $row['currency'];
			$gross_converted  = $this->convert_to_majority( (int) $row['gross_native'], $currency );
			if ( null === $gross_converted ) {
				continue;
			}
			$totals[ $bucket ]['gross'] += $gross_converted;
			$refund_native = (int) $row['refunded_native'];
			if ( $refund_native > 0 ) {
				$totals[ $bucket ]['refunded'] += $this->converted_or_zero( $refund_native, $currency );
			}
		}

		$result = array();
		foreach ( array( 'subscription', 'one_off' ) as $bucket ) {
			$gross    = $totals[ $bucket ]['gross'];
			$refunded = $totals[ $bucket ]['refunded'];
			$result[ $bucket ] = array(
				'rate_bps' => ( $gross > 0 ) ? (int) round( $refunded / $gross * 10000 ) : null,
				'refunded' => $refunded,
				'gross'    => $gross,
			);
		}
		return $result;
	}

	// -------------------------------------------------------------------------
	// Forward-looking metrics
	// -------------------------------------------------------------------------

	/**
	 * SUM(monthly_amount) for past_due / unpaid subs across ALL sources. Matches the
	 * Subscriptions report "Past due" bucket so At-risk MRR reconciles on click.
	 *
	 * @param int $provider_id
	 * @return int
	 */
	private function compute_failed_payment_revenue( int $provider_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT monthly_amount, currency FROM %i
				 WHERE provider_id = %d
				   AND status IN ( " . implode( ',', array_fill( 0, count( self::DUNNING_STATUSES ), '%s' ) ) . " )",
				array_merge( array( SadAnalytics_DB_Helper::table( 'subscriptions' ), $provider_id ), self::DUNNING_STATUSES )
			),
			ARRAY_A
		);
		return $this->sum_converted_monthly( (array) $rows );
	}

	/**
	 * Failed-payment recovery over the trailing 90 days for a provider.
	 *
	 * Population: invoices with attempt_count > 1 and invoice_date within 90 days.
	 * Rate = recovered (payment_recovered = 1) / total_failed, via the shared
	 * SadAnalytics_Report_Recovery::recovery_rate_bps(). Recovered revenue (amount_paid on
	 * recovered invoices) is converted to the majority currency per row group.
	 *
	 * @since 1.1.0
	 * @param int $provider_id Provider row ID.
	 * @return array { rate_bps: ?int, recovered: int, total: int, recovered_amount: int }
	 */
	private function compute_recovery( int $provider_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$counts = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS total_failed,
					SUM(CASE WHEN payment_recovered = 1 THEN 1 ELSE 0 END) AS recovered_count
				 FROM %i
				 WHERE provider_id = %d
				   AND attempt_count > 1
				   AND invoice_date >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 90 DAY )",
				SadAnalytics_DB_Helper::table( 'invoices' ),
				$provider_id
			),
			ARRAY_A
		);
		$total     = is_array( $counts ) ? (int) $counts['total_failed'] : 0;
		$recovered = is_array( $counts ) ? (int) $counts['recovered_count'] : 0;

		// Recovered revenue, grouped by currency for majority conversion.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rev_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT currency, COALESCE(SUM(amount_paid),0) AS recovered_native
				 FROM %i
				 WHERE provider_id = %d
				   AND attempt_count > 1
				   AND payment_recovered = 1
				   AND invoice_date >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 90 DAY )
				 GROUP BY currency",
				SadAnalytics_DB_Helper::table( 'invoices' ),
				$provider_id
			),
			ARRAY_A
		);
		$recovered_amount = 0;
		foreach ( (array) $rev_rows as $r ) {
			$recovered_amount += $this->converted_or_zero( (int) $r['recovered_native'], (string) $r['currency'] );
		}

		return array(
			'rate_bps'         => SadAnalytics_Report_Recovery::recovery_rate_bps( $recovered, $total ),
			'recovered'        => $recovered,
			'total'            => $total,
			'recovered_amount' => $recovered_amount,
		);
	}

	/**
	 * Upcoming renewals in next 30 days.
	 *
	 * @param int $provider_id
	 * @return array { amount: int, count: int, earliest: ?string, latest: ?string }
	 */
	private function compute_upcoming_renewals( int $provider_id ): array {
		global $wpdb;

		// Allow plugins to restrict to "imminent" renewals.
		$threshold_days = (int) apply_filters( 'sadanalytics_upcoming_renewals_threshold', 30 );
		if ( $threshold_days <= 0 ) {
			$threshold_days = 30;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT amount, currency, current_period_end
				 FROM %i
				 WHERE provider_id = %d
				   AND status IN ( " . implode( ',', array_fill( 0, count( self::SUBSCRIBER_STATUSES ), '%s' ) ) . " )
				   AND cancel_at_period_end = 0
				   AND current_period_end IS NOT NULL
				   AND current_period_end >= UTC_TIMESTAMP()
				   AND current_period_end <= DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d DAY )",
				array_merge( array( SadAnalytics_DB_Helper::table( 'subscriptions' ), $provider_id ), self::SUBSCRIBER_STATUSES, array( $threshold_days ) )
			),
			ARRAY_A
		);

		$amount   = 0;
		$count    = 0;
		$earliest = null;
		$latest   = null;
		foreach ( (array) $rows as $row ) {
			// Count every upcoming renewal regardless of currency-convertibility.
			// Amount sums only convertible rows (excluded_count is bumped by convert_to_majority).
			++$count;
			$amount += $this->converted_or_zero( (int) $row['amount'], (string) $row['currency'] );
			$ts = (string) $row['current_period_end'];
			if ( null === $earliest || $ts < $earliest ) {
				$earliest = $ts;
			}
			if ( null === $latest || $ts > $latest ) {
				$latest = $ts;
			}
		}

		return array(
			'amount'   => $amount,
			'count'    => $count,
			'earliest' => $earliest,
			'latest'   => $latest,
		);
	}

	/**
	 * Pending cancellations (cancel_at_period_end = 1, status active/trialing/past_due, native).
	 *
	 * @param int $provider_id
	 * @return array { count: int, mrr: int, meta: array }
	 */
	private function compute_pending_cancellations( int $provider_id ): array {
		global $wpdb;

		$threshold_days = (int) apply_filters( 'sadanalytics_pending_cancellation_threshold', 0 );

		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );

		// One literal statement per shape; the optional cancel_at bound is the only
		// difference between them.
		if ( $threshold_days > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT monthly_amount, currency, cancel_at
					        FROM %i
					        WHERE provider_id = %d
					          AND source = 'native'
					          AND cancel_at_period_end = 1
					          AND status IN ( " . implode( ',', array_fill( 0, count( self::SUBSCRIBER_STATUSES ), '%s' ) ) . ' ) AND cancel_at IS NOT NULL AND cancel_at <= DATE_ADD( UTC_TIMESTAMP(), INTERVAL %d DAY )',
					array_merge( array( $subs, $provider_id ), self::SUBSCRIBER_STATUSES, array( $threshold_days ) )
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT monthly_amount, currency, cancel_at
					        FROM %i
					        WHERE provider_id = %d
					          AND source = 'native'
					          AND cancel_at_period_end = 1
					          AND status IN ( " . implode( ',', array_fill( 0, count( self::SUBSCRIBER_STATUSES ), '%s' ) ) . ' )',
					array_merge( array( $subs, $provider_id ), self::SUBSCRIBER_STATUSES )
				),
				ARRAY_A
			);
		}

		$count    = 0;
		$mrr      = 0;
		$earliest = null;
		$latest   = null;
		foreach ( (array) $rows as $row ) {
			// Count every pending cancellation regardless of currency-convertibility.
			// MRR adds only convertible rows (excluded_count is bumped by convert_to_majority).
			++$count;
			$mrr += $this->converted_or_zero( (int) $row['monthly_amount'], (string) $row['currency'] );
			$ts   = $row['cancel_at'] ?? null;
			if ( null !== $ts ) {
				if ( null === $earliest || $ts < $earliest ) {
					$earliest = $ts;
				}
				if ( null === $latest || $ts > $latest ) {
					$latest = $ts;
				}
			}
		}

		return array(
			'count' => $count,
			'mrr'   => $mrr,
			'meta'  => array(
				'earliest_cancel_at' => $earliest,
				'latest_cancel_at'   => $latest,
			),
		);
	}

	// -------------------------------------------------------------------------
	// Movement (7d / 30d counts)
	// -------------------------------------------------------------------------

	/**
	 * Compute new / cancelled counts in the 7d and 30d windows.
	 *
	 * @param int $provider_id
	 * @return array
	 */
	private function compute_movement_counts( int $provider_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM( CASE WHEN started_at   >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 7  DAY ) THEN 1 ELSE 0 END ) AS new_7d,
					SUM( CASE WHEN cancelled_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 7  DAY ) THEN 1 ELSE 0 END ) AS cancelled_7d,
					SUM( CASE WHEN started_at   >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY ) THEN 1 ELSE 0 END ) AS new_30d,
					SUM( CASE WHEN cancelled_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY ) THEN 1 ELSE 0 END ) AS cancelled_30d
				FROM %i
				WHERE provider_id = %d",
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id
			),
			ARRAY_A
		);

		return array(
			'new_7d'        => (int) ( $row['new_7d']        ?? 0 ),
			'cancelled_7d'  => (int) ( $row['cancelled_7d']  ?? 0 ),
			'new_30d'       => (int) ( $row['new_30d']       ?? 0 ),
			'cancelled_30d' => (int) ( $row['cancelled_30d'] ?? 0 ),
		);
	}

	/**
	 * Net new MRR for current month = new MRR - churned MRR.
	 *
	 * @param int    $provider_id
	 * @param string $month_start Y-m-01.
	 * @return array { net: int, new: int, churned: int }
	 */
	private function compute_net_new_mrr( int $provider_id, string $month_start ): array {
		$month_end = gmdate( 'Y-m-t', strtotime( $month_start ) );
		$pair      = $this->fetch_new_and_churned_rows( $provider_id, $month_start, $month_end );

		$new_mrr     = $this->sum_converted_monthly( $pair['new'] );
		$churned_mrr = $this->sum_converted_monthly( $pair['churned'] );

		return array(
			'net'     => $new_mrr - $churned_mrr,
			'new'     => $new_mrr,
			'churned' => $churned_mrr,
		);
	}

	/**
	 * Fetch the new-this-window and churned-this-window subscription rows in two queries.
	 *
	 * Shared by compute_net_new_mrr() and the history series so the same SQL pattern
	 * isn't repeated for each month of the 12-month series.
	 *
	 * @param int    $provider_id
	 * @param string $start_date Y-m-d.
	 * @param string $end_date   Y-m-d.
	 * @return array{new: array, churned: array}
	 * @since 1.2.33 Churned side gained an `started_at < window start` bound
	 *               (Task 11): a paying subscription that starts AND
	 *               cancels inside the same window was previously booked as
	 *               churned at full monthly_amount with no offsetting
	 *               "new" entry (the new side already excludes it once its
	 *               final status leaves mrr_statuses), biasing net_new_mrr
	 *               negative. Such a row now lands in neither side and nets
	 *               to 0. DECISION (boundary-review Minor 1): `started_at`
	 *               is `DATETIME DEFAULT NULL` (imported / PMPro-sourced
	 *               rows can genuinely lack it). `started_at < %s` is false
	 *               for a NULL value, so a cancelled row with no known
	 *               start is now EXCLUDED from the churned side -- a
	 *               deliberate choice, not an accident: with no known start
	 *               there is no way to place the row in the pre-window
	 *               cohort the churned side requires, so it is left out of
	 *               both sides rather than guessed into one. This matches
	 *               the new side above, which already excludes a NULL
	 *               `started_at` the same way (its own `started_at >= %s
	 *               AND started_at <= %s` is false for NULL) -- the two
	 *               sides are symmetric on this point both before and after
	 *               this fix.
	 */
	private function fetch_new_and_churned_rows( int $provider_id, string $start_date, string $end_date ): array {
		global $wpdb;
		$start  = $start_date . ' 00:00:00';
		$end    = $end_date   . ' 23:59:59';

		// New MRR counts only subs that currently contribute MRR (active + past_due):
		// a trialing/paused sub started this window contributes $0, so it must not be
		// booked as new MRR (A7). Churned MRR (below) is bounded to subs that started
		// before this window: a sub that starts and cancels inside the SAME window
		// must not be counted as churned with no offsetting "new" entry (Task 11);
		// a never-activated trial that cancels inside the window (monthly_amount
		// typically $0) is excluded by the same bound, which is immaterial to MRR.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$new_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT monthly_amount, currency FROM %i
				 WHERE provider_id = %d
				   AND started_at >= %s AND started_at <= %s
				   AND status IN (" . implode( ',', array_fill( 0, count( self::MRR_STATUSES ), '%s' ) ) . ')',
				array_merge( array( SadAnalytics_DB_Helper::table( 'subscriptions' ), $provider_id, $start, $end ), self::MRR_STATUSES )
			),
			ARRAY_A
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$churned_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT monthly_amount, currency FROM %i
				 WHERE provider_id = %d
				   AND cancelled_at >= %s AND cancelled_at <= %s
				   AND started_at < %s",
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id,
				$start,
				$end,
				$start
			),
			ARRAY_A
		);

		return array(
			'new'     => is_array( $new_rows )     ? $new_rows     : array(),
			'churned' => is_array( $churned_rows ) ? $churned_rows : array(),
		);
	}

	// -------------------------------------------------------------------------
	// Acquisition funnel — trial conversion (Phase 11a)
	// -------------------------------------------------------------------------

	/**
	 * Count trial subscriptions and the converted subset. Single source of the
	 * trial-conversion DEFINITION (a native subscription with a trial_end;
	 * converted = a 'succeeded' payment dated strictly after trial_end). The
	 * caller supplies the window/scope as $where_sql (literal SQL + %s/%d
	 * placeholders ONLY, never raw request input) plus its $args, appended after
	 * the fixed source/trial_end predicate. Shared by compute_trial_conversion()
	 * (rolling 30-day window) and SadAnalytics_Report_Conversions::provider_rate_in_range()
	 * (selected range + optional plan), so the definition cannot drift.
	 *
	 * @since 1.1.0
	 * @since 1.3.2 Always prepared, even with no `$args`: write a literal `%` in
	 *              `$where_sql` as `%%`. `$args` is bound as a list, so its keys
	 *              never decide which placeholder is an identifier. Plain
	 *              placeholders only, never numbered: a `%1$d` in `$where_sql` now
	 *              indexes the statement's own fixed values, not `$args`.
	 * @param string $where_sql Window/scope predicate (placeholders only).
	 * @param array  $args      Bound args for the placeholders in $where_sql.
	 * @return array{total:int,converted:int}
	 */
	public static function trial_conversion_counts( string $where_sql, array $args ): array {
		global $wpdb;
		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$pay  = SadAnalytics_DB_Helper::table( 'payments' );

		// Always prepared, even when the caller binds nothing (the cross-provider
		// rate's placeholder-free window): the tables and the two fixed values are
		// placeholders, so there are always arguments, and a raw query would send
		// MySQL a literal %i. Until 1.3.2 a no-arguments call skipped prepare().
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- {$where_sql} is the caller's window predicate (literal SQL and placeholders only, bound by $args), so the trial-conversion definition stays in one place; the replacements are one array, the four fixed values followed by $args, which the sniff counts as one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT s.id) AS total,
			       COUNT(DISTINCT CASE WHEN p.id IS NOT NULL THEN s.id END) AS converted
			FROM %i s
			LEFT JOIN %i p
			  ON p.subscription_id = s.id
			  AND p.status = %s
			  AND p.payment_date > s.trial_end
			WHERE s.source = %s
			  AND s.trial_end IS NOT NULL
			  AND ( {$where_sql} )",
				// A list, because prepare() picks the %i arguments by key: a keyed $args
				// would hand a placeholder in $where_sql the wrong escaping.
				array_values( array_merge( array( $subs, $pay, SadAnalytics_Payment_Status::SUCCEEDED, SadAnalytics_Subscription_Source::NATIVE ), $args ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return array(
			'total'     => is_array( $row ) ? (int) $row['total'] : 0,
			'converted' => is_array( $row ) ? (int) $row['converted'] : 0,
		);
	}

	/**
	 * Count trial-role WP signups and the converted subset. Single source of the
	 * WP-signup conversion DEFINITION (a user in a trial role, matched to a
	 * customer with a 'succeeded' payment dated on/after registration). The caller
	 * supplies the role-match clause (from sadanalytics_trial_role_like_clause()), an
	 * optional customer-join scope, and the registration-window predicate (all
	 * literal SQL + placeholders, never raw request input), plus $args ordered as:
	 * role like-params, then customer-scope args, then window args. The
	 * capabilities meta_key arg is owned here. Shared by
	 * compute_wp_signup_conversion() and SadAnalytics_Report_Conversions::wp_rate_in_range().
	 *
	 * @since 1.1.0
	 * @param string $role_condition Parenthesised OR-of-LIKEs against um.meta_value.
	 * @param string $cust_scope_sql '' or an extra ON predicate for the customers join.
	 * @param string $where_sql      Registration-window predicate.
	 * @param array  $args           Role like-params, then customer-scope args, then window args.
	 * @return array{total:int,converted:int}
	 */
	public static function wp_signup_conversion_counts( string $role_condition, string $cust_scope_sql, string $where_sql, array $args ): array {
		global $wpdb;
		$customers = SadAnalytics_DB_Helper::table( 'customers' );
		$pay       = SadAnalytics_DB_Helper::table( 'payments' );
		$succeeded = esc_sql( SadAnalytics_Payment_Status::SUCCEEDED );
		$meta_key  = $wpdb->prefix . 'capabilities';

		// The meta key comes before $role_condition, whose placeholder count is the
		// caller's, so only it can be a placeholder; the customers and payments
		// tables and the status follow it and stay interpolated, or a placeholder
		// there would bind the caller's arguments. WordPress's two user tables stay
		// interpolated too: a site may name them with a database in front
		// (CUSTOM_USER_TABLE), which %i would quote as one identifier.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$role_condition}, {$cust_scope_sql} and {$where_sql} are the callers' predicates (literal SQL and placeholders only, bound by $args), so the WP-signup conversion definition stays in one place; {$customers} and {$pay} come from SadAnalytics_DB_Helper::table() and '{$succeeded}' from a class constant, after the first caller predicate ({$role_condition}), whose placeholder count is the caller's.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT u.ID) AS total,
			       COUNT(DISTINCT CASE WHEN p.id IS NOT NULL THEN u.ID END) AS converted
			FROM {$wpdb->users} u
			INNER JOIN {$wpdb->usermeta} um
			        ON um.user_id  = u.ID
			       AND um.meta_key = %s
			       AND {$role_condition}
			LEFT JOIN {$customers} c
			        ON c.wp_user_id = u.ID {$cust_scope_sql}
			LEFT JOIN {$pay} p
			        ON p.customer_id = c.id
			       AND p.status      = '{$succeeded}'
			       AND p.payment_date >= u.user_registered
			WHERE {$where_sql}",
				array_merge( array( $meta_key ), $args )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array(
			'total'     => is_array( $row ) ? (int) $row['total'] : 0,
			'converted' => is_array( $row ) ? (int) $row['converted'] : 0,
		);
	}

	/**
	 * Cross-provider provider-trial conversion rate (basis points) over the rolling
	 * 30-day trial_end window. Mirrors compute_trial_conversion() WITHOUT a provider
	 * filter, so the dashboard panel reflects every provider. Returns null when there
	 * are no native trials in the window.
	 *
	 * @since 1.2.0
	 * @return int|null
	 */
	public static function trial_conversion_bps_combined(): ?int {
		$counts = self::trial_conversion_counts(
			's.trial_end >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY )
			   AND s.trial_end <= UTC_TIMESTAMP()',
			array()
		);
		return self::conversion_bps( (int) $counts['converted'], (int) $counts['total'] );
	}

	/**
	 * Cross-provider WordPress-signup conversion over the 30-90 day matured window.
	 * Mirrors compute_wp_signup_conversion() WITHOUT a provider filter, matching the
	 * ungated definition the Conversions report uses. Returns { rate_bps, meta } so
	 * the dashboard card keeps its "x of y" + trial-role detail. rate_bps is null
	 * when no trial role is configured, the large-site scan is skipped, or there are
	 * no signups in the window.
	 *
	 * @since 1.2.0
	 * @return array{ rate_bps: int|null, meta: array }
	 */
	public static function wp_signup_conversion_combined(): array {
		global $wpdb;
		$roles = sadanalytics_get_trial_roles();
		if ( empty( $roles ) ) {
			return array( 'rate_bps' => null, 'meta' => array( 'trial_roles' => array(), 'insufficient_data' => true ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$user_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
		if ( self::should_skip_wp_signup_scan( $user_count ) ) {
			return array(
				'rate_bps' => null,
				'meta'     => array( 'trial_roles' => array_values( $roles ), 'skipped_large_site' => true, 'insufficient_data' => true ),
			);
		}
		list( $role_condition, $like_params ) = sadanalytics_trial_role_like_clause();
		$counts = self::wp_signup_conversion_counts(
			$role_condition,
			'',
			'u.user_registered >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 90 DAY )
			   AND u.user_registered <= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY )',
			$like_params
		);
		$total     = (int) $counts['total'];
		$converted = (int) $counts['converted'];
		$rate_bps  = self::conversion_bps( $converted, $total );

		return array(
			'rate_bps' => $rate_bps,
			'meta'     => array(
				'numerator'         => $converted,
				'denominator'       => $total,
				'trial_roles'       => array_values( $roles ),
				'insufficient_data' => ( null === $rate_bps ),
			),
		);
	}

	/**
	 * Combined MRR + subscription-count breakdown by billing cadence across active
	 * providers. MRR over MRR_STATUSES plus paid-trialing (mrr_contributing_sql(),
	 * majority-currency converted, excluded currencies dropped from MRR only);
	 * count over SUBSCRIBER_STATUSES (all currencies), matching the hero headline
	 * subscriber count. No DB queries on the dashboard render path itself.
	 * ⚠ But not "only from the post-sync metrics stage", as this said until
	 * 1.2.34: publish_combined_dashboard_metrics() is also reached from
	 * SadAnalytics_Recalc::recalc(), so every manual-record mutation and both
	 * detected-subscription write-backs run this too, via enqueue_recalc().
	 * (Its twin on compute_referral_source_breakdown() carried the identical
	 * wrong sentence and was corrected first; this one was missed because the
	 * sweep matched the twin's exact phrasing.)
	 *
	 * @since 1.2.28
	 * @param string $currency Majority currency.
	 * @return array Ordered buckets { label, days, mrr, count }.
	 */
	public static function compute_billing_period_breakdown( string $currency ): array {
		global $wpdb;
		$subs    = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$contrib = self::mrr_contributing_sql( 's', self::mrr_statuses_in_sql() ); // placeholder-free (default anchor)

		// ONE grouped query: MRR over the contributing (paid-trialing-aware) set via
		// conditional aggregation; COUNT over the subscriber-status superset. Scoped to
		// active providers. Bound: the subscriptions table, the subscriber statuses,
		// then the providers table and STATUS_ACTIVE for the active-provider subquery
		// (written inline: SadAnalytics_Provider_Manager::ids_with_status_sql() says why).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$contrib} is mrr_contributing_sql(), the shared MRR-contribution rule (placeholder-free with its default anchor), kept as one definition.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.interval_unit, s.interval_count, s.currency,
				        SUM( CASE WHEN {$contrib} THEN s.monthly_amount ELSE 0 END ) AS mrr,
				        COUNT(*) AS cnt
				 FROM %i s
				 WHERE s.status IN ( " . implode( ',', array_fill( 0, count( self::SUBSCRIBER_STATUSES ), '%s' ) ) . " )
				   AND s.provider_id IN ( SELECT id FROM %i WHERE status = %s )
				 GROUP BY s.interval_unit, s.interval_count, s.currency",
				array_merge( array( $subs ), self::SUBSCRIBER_STATUSES, array( SadAnalytics_DB_Helper::table( 'providers' ), SadAnalytics_Provider_Base::STATUS_ACTIVE ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$converter = new SadAnalytics_Currency_Converter( $currency );
		$acc       = array(); // key "unit|count" => array( interval_unit, interval_count, mrr, count ).

		foreach ( (array) $rows as $r ) {
			$k = (string) $r['interval_unit'] . '|' . (int) $r['interval_count'];
			if ( ! isset( $acc[ $k ] ) ) {
				$acc[ $k ] = array(
					'interval_unit'  => (string) $r['interval_unit'],
					'interval_count' => (int) $r['interval_count'],
					'mrr'            => 0,
					'count'          => 0,
				);
			}
			// Count is currency-agnostic (matches the hero subscriber count).
			$acc[ $k ]['count'] += (int) $r['cnt'];
			// MRR converts to majority; a no-rate currency is dropped from MRR only.
			$conv = $converter->to_majority( (int) $r['mrr'], (string) $r['currency'] );
			if ( null !== $conv ) {
				$acc[ $k ]['mrr'] += (int) $conv;
			}
		}

		$buckets = self::bucketize_billing_rows( array_values( $acc ) );

		/**
		 * Filter the MRR-by-billing-period bucket list before it is stored/rendered.
		 *
		 * @since 1.2.28
		 * @param array  $buckets  Ordered { label, days, mrr, count }.
		 * @param string $currency Majority currency.
		 */
		return apply_filters( 'sadanalytics_mrr_billing_period_breakdown', $buckets, $currency );
	}

	/**
	 * MRR and customer count by referral source, ranked for both units.
	 *
	 * MRR is gated by mrr_contributing_sql() so the pie reconciles to the hero
	 * MRR. Slices count DISTINCT CUSTOMERS (the tag lives on the customer), over
	 * SUBSCRIBER_STATUSES, matching the hero's headline subscriber population.
	 * Tagged customers with no qualifying subscription are excluded from the
	 * slices and reported as tagged_without_subscription, so the caption's
	 * numerator always equals the sum of the slice counts.
	 *
	 * ⚠ "QUALIFYING" MEANS ACTIVE-PROVIDER TOO, NOT JUST AN ACTIVE STATUS, and
	 * any caller wording a sentence around this number must say so. Both
	 * queries scope `provider_id IN ( active providers )`, so a customer with a
	 * live subscription on a DISCONNECTED provider is counted as having none --
	 * disconnecting flips the provider row to inactive and deletes nothing. The
	 * Customers report applies no such filter, so it lists that customer as
	 * Active. splits-band.php's caption says "from a connected source" for
	 * exactly this reason; it did not always, and the two pages disagreed.
	 *
	 * Never on the render path. ⚠ But no longer only at sync time either: since
	 * 1.2.34 this also runs inside a live AJAX request, once per successful
	 * sadanalytics_save_customer_referral, via on_referral_changed(). Its 2 queries are
	 * part of that endpoint's documented cost -- see docs/reference.md 9.5.
	 *
	 * @since 1.2.32
	 * @since 1.2.34 Its caller MOVED to publish_referral_source_metric(); there
	 *               is still exactly one. (An earlier line here said "second
	 *               caller", sending readers to look for a call site that has
	 *               never existed.)
	 * @param string $currency Majority currency.
	 * @return array { by_mrr: array, by_count: array, tagged_in_pie: int, tagged_without_subscription: int }
	 */
	public static function compute_referral_source_breakdown( string $currency ): array {
		global $wpdb;
		$subs    = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$cust    = SadAnalytics_DB_Helper::table( 'customers' );
		$contrib = self::mrr_contributing_sql( 's', self::mrr_statuses_in_sql() ); // placeholder-free (default anchor)

		// Query 1 - the slices. NOT served by idx_referral_source: the join and
		// GROUP BY drive this from the subscriptions side, not a customer lookup.
		// KNOWN LIMITATION: grouped per currency, so a customer holding
		// subscriptions in two currencies would contribute a row per currency and
		// be double-counted by COUNT( DISTINCT s.customer_id ) on merge. Not a
		// case this dataset produces; fixing it properly needs a second grouping
		// pass keyed on customer only.
		// Both queries write the active-provider subquery inline:
		// SadAnalytics_Provider_Manager::ids_with_status_sql() says why.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$contrib} is mrr_contributing_sql(), the shared MRR-contribution rule (placeholder-free with its default anchor), kept as one definition.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.referral_source AS label, s.currency,
				        SUM( CASE WHEN {$contrib} THEN s.monthly_amount ELSE 0 END ) AS mrr,
				        COUNT( DISTINCT s.customer_id ) AS cnt
				 FROM %i s
				 INNER JOIN %i c ON c.id = s.customer_id
				 WHERE s.status IN ( " . implode( ',', array_fill( 0, count( self::SUBSCRIBER_STATUSES ), '%s' ) ) . " )
				   AND s.provider_id IN ( SELECT id FROM %i WHERE status = %s )
				   AND c.referral_source IS NOT NULL
				   AND c.referral_source <> ''
				 GROUP BY c.referral_source, s.currency",
				array_merge( array( $subs, $cust ), self::SUBSCRIBER_STATUSES, array( SadAnalytics_DB_Helper::table( 'providers' ), SadAnalytics_Provider_Base::STATUS_ACTIVE ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Query 2 - tagged customers with NO qualifying subscription. A
		// subscriptions-driven join cannot produce this by construction.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$orphans = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i c
				 WHERE c.referral_source IS NOT NULL
				   AND c.referral_source <> ''
				   AND NOT EXISTS (
				       SELECT 1 FROM %i s
				       WHERE s.customer_id = c.id
				         AND s.status IN ( " . implode( ',', array_fill( 0, count( self::SUBSCRIBER_STATUSES ), '%s' ) ) . " )
				         AND s.provider_id IN ( SELECT id FROM %i WHERE status = %s )
				   )",
				array_merge( array( $cust, $subs ), self::SUBSCRIBER_STATUSES, array( SadAnalytics_DB_Helper::table( 'providers' ), SadAnalytics_Provider_Base::STATUS_ACTIVE ) )
			)
		);

		$converter = new SadAnalytics_Currency_Converter( $currency );
		$acc       = array();

		foreach ( (array) $rows as $r ) {
			$label = (string) $r['label'];
			if ( ! isset( $acc[ $label ] ) ) {
				$acc[ $label ] = array(
					'label' => $label,
					'mrr'   => 0,
					'count' => 0,
				);
			}
			$acc[ $label ]['count'] += (int) $r['cnt'];
			$conv                    = $converter->to_majority( (int) $r['mrr'], (string) $r['currency'] );
			if ( null !== $conv ) {
				$acc[ $label ]['mrr'] += (int) $conv;
			}
		}

		$raw   = array_values( $acc );
		$other = __( 'Other', 'sad-subscription-analytics' );

		$tagged_in_pie = 0;
		foreach ( $raw as $r ) {
			$tagged_in_pie += (int) $r['count'];
		}

		$out = array(
			'by_mrr'                      => self::rank_and_merge_sources( $raw, 'mrr', self::REFERRAL_MAX_SLICES, $other ),
			'by_count'                    => self::rank_and_merge_sources( $raw, 'count', self::REFERRAL_MAX_SLICES, $other ),
			'tagged_in_pie'               => $tagged_in_pie,
			'tagged_without_subscription' => $orphans,
		);

		/**
		 * Filter the referral-source breakdown before it is stored or rendered.
		 *
		 * NOTE: unlike sadanalytics_mrr_billing_period_breakdown, which filters a bucket
		 * list, this filters the WHOLE payload wrapper (both rankings plus the
		 * coverage counts).
		 *
		 * @since 1.2.32
		 * @param array  $out      Both rankings plus coverage counts.
		 * @param string $currency Majority currency.
		 */
		return apply_filters( 'sadanalytics_mrr_referral_source_breakdown', $out, $currency );
	}

	/**
	 * Rank raw source rows by a unit, merge the tail into "Other", assign colours.
	 *
	 * Ranking is per unit because the pie's slice membership must follow the
	 * active toggle. Both rankings are precomputed server-side so the legend
	 * stays server-rendered (JS never builds legend DOM).
	 *
	 * Colour is a stable hash of the LABEL, then a deterministic linear probe to
	 * the next free index among the visible slices, walked in rank order. So no
	 * two visible slices collide, and a label keeps its colour unless the visible
	 * set changes in a way that forces a probe. "Other" bypasses hashing entirely.
	 *
	 * color_index contract: a real slice always carries 0..(palette_size-1), a
	 * valid PERIOD_COLORS index. "Other" always carries the sentinel -1, meaning
	 * "not a palette lookup, render the reserved muted colour". -1 is used instead
	 * of palette_size (e.g. 10) because the renderer resolves colours via
	 * `PERIOD_COLORS[ i % PERIOD_COLORS.length ]`; a would-be one-past-the-end
	 * index silently wraps to 0 under modulo and collides with whichever real
	 * slice hashed there, whereas a negative index can never be produced by the
	 * hash-and-probe path and so can never collide.
	 *
	 * @since 1.2.32
	 * @param array  $rows        Raw rows { label, mrr, count }.
	 * @param string $unit        'mrr' or 'count'.
	 * @param int    $max         Real slices to keep before merging.
	 * @param string $other_label Localised "Other" label.
	 * @return array Slices { label, mrr, count, color_index, is_other }. Real
	 *               slices carry color_index 0..(palette_size-1); "Other" carries -1.
	 */
	public static function rank_and_merge_sources( array $rows, string $unit, int $max, string $other_label ): array {
		$unit = ( 'count' === $unit ) ? 'count' : 'mrr';
		$max  = max( 1, $max );

		usort(
			$rows,
			static function ( $a, $b ) use ( $unit ) {
				if ( (int) $a[ $unit ] === (int) $b[ $unit ] ) {
					return strcmp( (string) $a['label'], (string) $b['label'] );
				}
				return ( (int) $a[ $unit ] < (int) $b[ $unit ] ) ? 1 : -1;
			}
		);

		$slices = array();
		$other  = array(
			'label' => $other_label,
			'mrr'   => 0,
			'count' => 0,
		);
		$has_other = false;

		foreach ( $rows as $i => $r ) {
			if ( $i < $max ) {
				$slices[] = array(
					'label' => (string) $r['label'],
					'mrr'   => (int) $r['mrr'],
					'count' => (int) $r['count'],
				);
				continue;
			}
			$has_other      = true;
			$other['mrr']   += (int) $r['mrr'];
			$other['count'] += (int) $r['count'];
		}

		$palette_size = self::referral_palette_size();
		$used         = array();

		foreach ( $slices as $k => $slice ) {
			$idx = self::label_color_index( $slice['label'], $palette_size );
			$try = 0;
			while ( isset( $used[ $idx ] ) && $try < $palette_size ) {
				$idx = ( $idx + 1 ) % $palette_size;
				$try++;
			}
			$used[ $idx ]                = true;
			$slices[ $k ]['color_index'] = $idx;
			$slices[ $k ]['is_other']    = false;
		}

		if ( $has_other ) {
			// Sentinel, not a palette lookup. palette_size (e.g. 10) would wrap to 0
			// under the renderer's `PERIOD_COLORS[ i % length ]` and collide with
			// whichever real slice hashed to bucket 0; -1 cannot be produced by the
			// hash-and-probe path above, so it can never collide with a real slice.
			$other['color_index'] = -1;
			$other['is_other']    = true;
			$slices[]             = $other;
		}

		return $slices;
	}

	/**
	 * Palette size available to real (non-Other) slices.
	 *
	 * ⚠ COUPLED TO THE JS PALETTE. PERIOD_COLORS in assets/js/admin-dashboard.js
	 * has 10 entries and periodColor() resolves an index against it. PHP emits a
	 * color_index only and never a hex value, so the colour list stays
	 * single-sourced in JS. If PERIOD_COLORS changes length, change this constant
	 * and the test that pins it.
	 *
	 * @since 1.2.32
	 * @return int
	 */
	private static function referral_palette_size(): int {
		return 10;
	}

	/**
	 * Stable palette index for a label (FNV-1a), before collision probing.
	 *
	 * @since 1.2.32
	 * @param string $label        Source label.
	 * @param int    $palette_size Palette size.
	 * @return int
	 */
	private static function label_color_index( string $label, int $palette_size ): int {
		$h = 2166136261;
		$n = strlen( $label );
		for ( $i = 0; $i < $n; $i++ ) {
			$h ^= ord( $label[ $i ] );
			$h  = ( $h * 16777619 ) & 0xFFFFFFFF;
		}
		return (int) ( $h % max( 1, $palette_size ) );
	}

	/**
	 * Publish combined (cross-provider) dashboard values as stored metrics under
	 * the sentinel provider_id 0, so the dashboard reads them instead of
	 * recomputing three live aggregates (incl. a full wp_users scan) per view.
	 *
	 * Called once per provider's post-sync metrics stage (SadAnalytics_Post_Sync) and from
	 * SadAnalytics_Recalc::recalc(). Each call recomputes the true cross-provider
	 * combined figures at call time and overwrites the sentinel row (idempotent
	 * upsert), so it is safe to call after every provider's own calculate_all()
	 * in a multi-provider sync — the stored value always reflects the latest
	 * combined truth regardless of call order or how many providers fired it.
	 *
	 * @since 1.2.7
	 * @param string $currency Majority currency.
	 * @return void
	 */
	public static function publish_combined_dashboard_metrics( string $currency ): void {
		$today = gmdate( 'Y-m-d' );

		$trial = self::trial_conversion_bps_combined();
		self::upsert_metric_with_meta(
			array( 'provider_id' => self::PROVIDER_ID_COMBINED, 'currency' => $currency ),
			self::METRIC_TRIAL_CONV_COMBINED,
			$today,
			$trial,
			''
		);

		$wp = self::wp_signup_conversion_combined();
		self::upsert_metric_with_meta(
			array( 'provider_id' => self::PROVIDER_ID_COMBINED, 'currency' => $currency ),
			self::METRIC_WP_SIGNUP_COMBINED,
			$today,
			$wp['rate_bps'],
			(string) wp_json_encode( $wp['meta'] )
		);

		$count = ( new SadAnalytics_Metrics_Reader() )->count_customers_total();
		self::upsert_metric_with_meta(
			array( 'provider_id' => self::PROVIDER_ID_COMBINED, 'currency' => $currency ),
			self::METRIC_CUSTOMER_COUNT,
			$today,
			$count,
			''
		);

		$breakdown = self::compute_billing_period_breakdown( $currency );
		$total_mrr = 0;
		foreach ( $breakdown as $b ) {
			$total_mrr += (int) $b['mrr'];
		}
		// sadanalytics_encode_metadata() returns null for an empty array; $metadata is a
		// non-nullable string, so coerce (a null here would TypeError-abort the sync).
		$bp_meta = sadanalytics_encode_metadata( $breakdown );
		self::upsert_metric_with_meta(
			array( 'provider_id' => self::PROVIDER_ID_COMBINED, 'currency' => $currency ),
			self::METRIC_BILLING_PERIODS,
			$today,
			$total_mrr,
			is_string( $bp_meta ) ? $bp_meta : ''
		);

		// $today, not a fresh gmdate() inside: all five rows this method writes
		// must land on one period_start.
		self::publish_referral_source_metric( $currency, $today );
	}

	/**
	 * Publish ONLY the referral-source breakdown metric.
	 *
	 * Split out of publish_combined_dashboard_metrics() (@since 1.2.34) so that
	 * tagging one customer can refresh the dashboard pie without recomputing
	 * every other combined figure. Both callers reach the same code, so the
	 * value a tag-change writes cannot drift from the value a sync writes --
	 * which is the whole reason this is an extraction rather than a second
	 * implementation next to the first.
	 *
	 * Two queries, both inside compute_referral_source_breakdown(), plus the
	 * upsert. Deliberately SYNCHRONOUS, unlike on_source_changed()'s deferred
	 * enqueue_recalc(): that path recalculates everything (~103 queries) and so
	 * has to leave the request, while this one is small enough to finish inline
	 * and immediacy is the point -- a deferred job would leave the pie stale for
	 * exactly the window the fix exists to close.
	 *
	 * Idempotent, last-writer-wins, same as its parent: it recomputes from the
	 * customers table at call time and overwrites today's sentinel row.
	 *
	 * ⚠ TAKE THE CALLER'S DATE WHEN THERE IS ONE. publish_combined_dashboard_metrics()
	 * computes $today ONCE so its five rows share a period_start; the first
	 * draft of this extraction called gmdate() again, which across a UTC
	 * midnight would file this row a day apart from its four siblings. Traced
	 * and found harmless -- get_combined_dashboard_extras() resolves MAX(period_start)
	 * per metric_key, so the keys never have to agree, and this key is outside
	 * as_of_today_keys() so nothing prunes it by date. Parameterised anyway,
	 * because "harmless" here rests on a reader's query shape that could change,
	 * and this class already carries $run_now for exactly this reason.
	 *
	 * @since 1.2.34
	 * @param string $currency     Majority currency.
	 * @param string $period_start Caller's date, 'Y-m-d'. Empty means "now",
	 *                             which is correct for the standalone AJAX path
	 *                             where there are no sibling rows to match.
	 * @return void
	 */
	public static function publish_referral_source_metric( string $currency, string $period_start = '' ): void {
		$period_start = ( '' !== $period_start ) ? $period_start : gmdate( 'Y-m-d' );
		$breakdown    = self::compute_referral_source_breakdown( $currency );
		$total        = 0;
		foreach ( $breakdown['by_mrr'] as $slice ) {
			$total += (int) $slice['mrr'];
		}
		// sadanalytics_encode_metadata() returns null only for an empty value and
		// $metadata is non-nullable, so coerce. This payload is a four-key
		// wrapper and can never be empty, so the guard is defensive rather than
		// load-bearing -- kept because it costs nothing and its twin (the
		// billing block above, which stores a bare bucket array) needs it.
		$meta = sadanalytics_encode_metadata( $breakdown );
		self::upsert_metric_with_meta(
			array( 'provider_id' => self::PROVIDER_ID_COMBINED, 'currency' => $currency ),
			self::METRIC_REFERRAL_SOURCES,
			$period_start,
			$total,
			is_string( $meta ) ? $meta : ''
		);
	}

	/**
	 * Provider-native trial conversion in last 30 days. "Native" is
	 * SadAnalytics_Subscription_Source::NATIVE — as opposed to detected or manual — so
	 * every provider's trials count, not one vendor's.
	 *
	 * Cohort: subscriptions where trial_end is in the last 30 days.
	 * Converted: subscription has at least one successful payment after trial_end.
	 *
	 * @param int $provider_id
	 * @return array { rate_bps: ?int, meta: array }
	 */
	private function compute_trial_conversion( int $provider_id ): array {
		// Shared counts helper — single source of the trial-conversion definition;
		// SadAnalytics_Report_Conversions::provider_rate_in_range() calls the same. Rolling
		// 30-day window: trials whose trial_end fell in the last 30 days.
		$counts = self::trial_conversion_counts(
			's.provider_id = %d
			   AND s.trial_end >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY )
			   AND s.trial_end <= UTC_TIMESTAMP()',
			array( $provider_id )
		);

		return $this->format_conversion_rate( $counts['converted'], $counts['total'], array( 'window_days' => 30 ) );
	}

	/**
	 * WordPress signup conversion in 30-90 day cohort window.
	 *
	 * @param int $provider_id
	 * @return array { rate_bps: ?int, meta: array }
	 */
	private function compute_wp_signup_conversion( int $provider_id ): array {
		global $wpdb;

		$roles = sadanalytics_get_trial_roles();

		// No trial role selected -> nothing to measure.
		if ( empty( $roles ) ) {
			return $this->format_conversion_rate(
				0,
				0,
				array(
					'window_days' => array( 30, 90 ),
					'trial_roles' => array(),
				)
			);
		}

		// Cheap indexed pre-check: skip the unindexed user_registered scan on
		// large user tables (PMPro/Woo sites routinely have 50k+ users).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$user_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
		if ( self::should_skip_wp_signup_scan( $user_count ) ) {
			return $this->format_conversion_rate(
				0,
				0,
				array(
					'window_days'        => array( 30, 90 ),
					'trial_roles'        => array_values( $roles ),
					'skipped_large_site' => true,
					'user_count'         => $user_count,
				)
			);
		}

		// One LIKE per selected role, OR'd together (a user in ANY selected role
		// counts). Shared builder so this and SadAnalytics_Report_Conversions stay in step.
		list( $role_condition, $like_params ) = sadanalytics_trial_role_like_clause();

		// Shared counts helper — single source of the WP-signup conversion
		// definition; SadAnalytics_Report_Conversions::wp_rate_in_range() calls the same.
		$counts = self::wp_signup_conversion_counts(
			$role_condition,
			'AND c.provider_id = %d',
			'u.user_registered >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 90 DAY )
			   AND u.user_registered <= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY )',
			array_merge( $like_params, array( $provider_id ) )
		);

		$total     = $counts['total'];
		$converted = $counts['converted'];

		return $this->format_conversion_rate(
			$converted,
			$total,
			array(
				'window_days' => array( 30, 90 ),
				'trial_roles' => array_values( $roles ),
			)
		);
	}

	/**
	 * Shared formatting for conversion-rate metrics.
	 *
	 * @param int   $numerator
	 * @param int   $denominator
	 * @param array $extra_meta
	 * @return array
	 */
	private function format_conversion_rate( int $numerator, int $denominator, array $extra_meta ): array {
		$meta = array_merge(
			array(
				'numerator'             => $numerator,
				'denominator'           => $denominator,
				'min_sample_threshold'  => self::MIN_CONVERSION_DENOMINATOR,
			),
			$extra_meta
		);

		$rate_bps = self::conversion_bps( $numerator, $denominator );
		if ( null === $rate_bps ) {
			$meta['insufficient_data'] = true;
		}
		return array( 'rate_bps' => $rate_bps, 'meta' => $meta );
	}

	/**
	 * Conversion rate in basis points, gated by the small-sample floor
	 * (MIN_CONVERSION_DENOMINATOR). Single source for the per-provider rate AND the
	 * combined dashboard rates, so none can publish 100% off a single trial.
	 *
	 * @since 1.2.12
	 * @param int $converted Numerator.
	 * @param int $total     Denominator.
	 * @return int|null Basis points, or null below the small-sample floor.
	 */
	private static function conversion_bps( int $converted, int $total ): ?int {
		if ( $total < self::MIN_CONVERSION_DENOMINATOR ) {
			return null;
		}
		return (int) round( $converted / $total * 10000 );
	}

	// -------------------------------------------------------------------------
	// Mix / breakdown
	// -------------------------------------------------------------------------

	/**
	 * Plan mix by interval_unit. Returns JSON-ready structure.
	 *
	 * @param array $active_rows
	 * @return array
	 */
	private function compute_plan_mix( array $active_rows ): array {
		$mix = array();
		foreach ( $active_rows as $row ) {
			$unit = (string) ( $row['interval_unit'] ?? '' );
			if ( '' === $unit ) {
				continue;
			}
			if ( ! isset( $mix[ $unit ] ) ) {
				$mix[ $unit ] = array( 'count' => 0, 'mrr' => 0 );
			}
			++$mix[ $unit ]['count'];
			$mix[ $unit ]['mrr'] += $this->converted_or_zero( (int) $row['monthly_amount'], (string) ( $row['currency'] ?? '' ) );
		}
		return $mix;
	}

	/**
	 * Per-plan breakdown sorted by MRR DESC.
	 *
	 * @param array $active_rows
	 * @return array
	 */
	private function compute_plan_breakdown( array $active_rows ): array {
		$by_plan = array();
		foreach ( $active_rows as $row ) {
			$plan_id = (string) ( $row['plan_id'] ?? '' );
			if ( '' === $plan_id ) {
				continue;
			}
			if ( ! isset( $by_plan[ $plan_id ] ) ) {
				$by_plan[ $plan_id ] = array(
					'plan_id'   => $plan_id,
					'plan_name' => (string) ( $row['plan_name'] ?? '' ),
					'count'     => 0,
					'mrr'       => 0,
				);
			}
			++$by_plan[ $plan_id ]['count'];
			$by_plan[ $plan_id ]['mrr'] += $this->converted_or_zero( (int) $row['monthly_amount'], (string) ( $row['currency'] ?? '' ) );
		}
		$list = array_values( $by_plan );
		usort(
			$list,
			static function ( $a, $b ) {
				return ( $b['mrr'] <=> $a['mrr'] );
			}
		);
		return $list;
	}

	/**
	 * One-off product breakdown over last 30 days. Top 10 + "other" bucket + "untitled" bucket.
	 *
	 * @param int $provider_id
	 * @return array
	 */
	private function compute_one_off_product_breakdown( int $provider_id ): array {
		global $wpdb;
		$top_n = (int) apply_filters( 'sadanalytics_product_breakdown_top_n', 10 );
		$top_n = max( 1, $top_n );

		// GROUP BY (bucket, currency) — preserves grouping granularity while keeping
		// the result set tiny (one row per product × currency combination, typically
		// dozens of rows even on high-volume sites). Multi-currency conversion happens
		// in PHP from the pre-aggregated sums.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					COALESCE( product_label, '__UNTITLED__' ) AS bucket,
					currency,
					COUNT(*)                                                    AS sales,
					SUM( amount )                                               AS gross_native,
					SUM( CASE WHEN is_refunded = 1 THEN 1 ELSE 0 END )          AS refund_count,
					SUM( COALESCE( refunded_amount, 0 ) )                       AS refunded_native
				 FROM %i
				 WHERE provider_id = %d
				   AND is_subscription_payment = 0
				   AND status = %s
				   AND payment_date >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 30 DAY )
				 GROUP BY bucket, currency",
				SadAnalytics_DB_Helper::table( 'payments' ),
				$provider_id,
				SadAnalytics_Payment_Status::SUCCEEDED
			),
			ARRAY_A
		);

		// Aggregate per bucket across currencies with conversion.
		$buckets           = array();
		$count_30d         = 0;
		$refund_count_30d  = 0;
		$refund_amount_30d = 0;
		foreach ( (array) $rows as $row ) {
			$bucket   = (string) $row['bucket'];
			$currency = (string) $row['currency'];
			$sales    = (int) $row['sales'];
			$gross_c  = $this->convert_to_majority( (int) $row['gross_native'], $currency );
			if ( null === $gross_c ) {
				continue;
			}
			$refund_native    = (int) $row['refunded_native'];
			$refund_count     = (int) $row['refund_count'];
			$refund_converted = 0;
			if ( $refund_native > 0 ) {
				$refund_converted = $this->converted_or_zero( $refund_native, $currency );
			}

			if ( ! isset( $buckets[ $bucket ] ) ) {
				$buckets[ $bucket ] = array(
					'label'               => ( '__UNTITLED__' === $bucket ) ? null : $bucket,
					'sales'               => 0,
					'gross_revenue_cents' => 0,
					'refund_count'        => 0,
					'refunded_cents'      => 0,
				);
			}
			$buckets[ $bucket ]['sales']               += $sales;
			$buckets[ $bucket ]['gross_revenue_cents'] += $gross_c;
			$buckets[ $bucket ]['refund_count']        += $refund_count;
			$buckets[ $bucket ]['refunded_cents']      += $refund_converted;
			$count_30d                                  += $sales;
			$refund_count_30d                           += $refund_count;
			$refund_amount_30d                          += $refund_converted;
		}

		// Split off "Untitled" and partition the rest into top-N + other.
		$untitled = isset( $buckets['__UNTITLED__'] )
			? array(
				'sales'               => $buckets['__UNTITLED__']['sales'],
				'gross_revenue_cents' => $buckets['__UNTITLED__']['gross_revenue_cents'],
				'refund_count'        => $buckets['__UNTITLED__']['refund_count'],
				'refunded_cents'      => $buckets['__UNTITLED__']['refunded_cents'],
			)
			: array( 'sales' => 0, 'gross_revenue_cents' => 0, 'refund_count' => 0, 'refunded_cents' => 0 );
		unset( $buckets['__UNTITLED__'] );

		// Sort the remaining buckets by gross_revenue_cents DESC.
		usort(
			$buckets,
			static function ( $a, $b ) {
				return ( $b['gross_revenue_cents'] <=> $a['gross_revenue_cents'] );
			}
		);

		$top   = array_slice( $buckets, 0, $top_n );
		$tail  = array_slice( $buckets, $top_n );
		$other = array(
			'product_count'       => count( $tail ),
			'sales'               => 0,
			'gross_revenue_cents' => 0,
			'refund_count'        => 0,
			'refunded_cents'      => 0,
		);
		foreach ( $tail as $entry ) {
			$other['sales']               += $entry['sales'];
			$other['gross_revenue_cents'] += $entry['gross_revenue_cents'];
			$other['refund_count']        += $entry['refund_count'];
			$other['refunded_cents']      += $entry['refunded_cents'];
		}

		// Total gross = sum of all buckets (top + other + untitled).
		$total_gross = $other['gross_revenue_cents'] + $untitled['gross_revenue_cents'];
		foreach ( $top as $entry ) {
			$total_gross += $entry['gross_revenue_cents'];
		}

		$meta = array(
			'window_days' => 30,
			'top_n_limit' => $top_n,
			'products'    => $top,
			'other'       => $other,
			'untitled'    => $untitled,
		);

		return array(
			'value_cents'        => $total_gross,
			'count_30d'          => $count_30d,
			'refund_count_30d'   => $refund_count_30d,
			'refund_amount_30d'  => $refund_amount_30d,
			'meta'               => $meta,
		);
	}

	// -------------------------------------------------------------------------
	// History series (12 monthly rows × 3 series, but only 3 underlying queries)
	// -------------------------------------------------------------------------

	/**
	 * Compute and write all three history series (mrr_history_12m,
	 * new_vs_churned_history_12m, plan_mrr_history_12m) in a small fixed number
	 * of queries — not 12 per series.
	 *
	 * Strategy:
	 *   - 1 query: every subscription with started_at <= last month-end (the universe
	 *     of subs that could have been active in any of the 12 months). Used by
	 *     mrr_history + plan_mrr_history by bucketing in PHP.
	 *   - 1 query: every sub with started_at in the 12-month window. Used by
	 *     new_vs_churned_history's "new" side.
	 *   - 1 query: every sub with cancelled_at in the 12-month window. Used by
	 *     new_vs_churned_history's "churned" side.
	 *   - In PHP, bucket each row into the months it touches and aggregate.
	 *
	 * Total: 3 queries for the entire history series — replaces 48 in the original
	 * per-month implementation.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 Query 2/3's new_mrr / churned_mrr now resolve each row's
	 *               point-in-time amount via amount_at_month() (anchored at the
	 *               bucket month's end, the same convention Query 1's loop uses
	 *               for mrr_history_12m / plan_mrr_history_12m), instead of the
	 *               row's CURRENT monthly_amount -- a subscription that changed
	 *               price after starting/churning used to book today's amount
	 *               against a past month.
	 * @since 1.2.34 The three window queries and the plan-MRR month write are
	 *               private seams; $wpdb is passed to the fetchers rather than
	 *               re-declared, so this method's own `global` stays live.
	 * @param int $provider_id
	 * @return void
	 */
	private function compute_and_write_all_history( int $provider_id ): void {
		global $wpdb;

		$months              = $this->trailing_12_months();
		$first_month         = $months[0];
		$last_month_end      = $months[ count( $months ) - 1 ]['end'];
		$current_month_start = $months[ count( $months ) - 1 ]['start'];

		$active_universe = self::fetch_history_active_universe( $wpdb, $provider_id, $first_month, $last_month_end );

		$new_dated   = self::fetch_history_new_dated( $wpdb, $provider_id, $first_month, $last_month_end );
		$churn_dated = self::fetch_history_churn_dated( $wpdb, $provider_id, $first_month, $last_month_end );

		// Query 4 — change events (plan_changed + amount_changed) for point-in-time
		// MRR reconstruction (B6). Loaded once per run; grouped in PHP by sub id.
		$change_events = self::load_change_events_for_history( $provider_id );

		// Status + payment maps for the uniform mrr_history_12m contribution rule
		// (@since 1.2.27). Loaded once per run, mirroring $change_events above.
		$status_events = self::load_status_events_for_history( $provider_id );
		$paid_events   = self::load_succeeded_payments_for_history( $provider_id );
		$grace         = self::trialing_paid_grace_seconds();
		$now_ts        = strtotime( $this->run_now . ' UTC' );

		// Per-month buckets indexed by 'YYYY-MM-01'.
		$mrr_by_month        = array();
		$plans_by_month      = array();
		$new_by_month        = array();
		$churn_by_month      = array();
		$new_mrr_by_month    = array();
		$churn_mrr_by_month  = array();
		$month_end_ts        = array(); // B6: the 12 fixed month-end timestamps, parsed once (not per sub).
		foreach ( $months as $m ) {
			$mrr_by_month[ $m['start'] ]       = 0;
			$plans_by_month[ $m['start'] ]     = array();
			$new_by_month[ $m['start'] ]       = 0;
			$churn_by_month[ $m['start'] ]     = 0;
			$new_mrr_by_month[ $m['start'] ]   = 0;
			$churn_mrr_by_month[ $m['start'] ] = 0;
			$month_end_ts[ $m['start'] ]       = strtotime( $m['end'] . ' 23:59:59 UTC' );
		}

		// Bucket active universe into mrr_history + plan_mrr_history.
		foreach ( (array) $active_universe as $row ) {
			$sub_id  = (int) $row['id'];
			$evs     = isset( $change_events[ $sub_id ] ) ? $change_events[ $sub_id ] : array();
			$current = (int) $row['monthly_amount'];

			// Assembled once per SUBSCRIPTION, not per (subscription x month):
			// every value keys off $sub_id and none off $m, while the inner loop
			// runs up to twelve times per sub. Same shape as compute_live_nrr()'s
			// $hist_ctx, and the same reason as $evs hoisted just above.
			$hist_ctx = array(
				'statuses' => isset( $status_events[ $sub_id ] ) ? $status_events[ $sub_id ] : array(),
				'payments' => isset( $paid_events[ $sub_id ] ) ? $paid_events[ $sub_id ] : array(),
				'grace'    => $grace,
			);

			foreach ( $months as $m ) {
				if ( ! self::sub_active_at( $row, $m['end'] ) ) {
					continue;
				}
				// The uniform point-in-time contribution rule (@since 1.2.27), applied to
				// EVERY month, not just the current one: a sub contributes when its
				// reconstructed status at the anchor is active/past_due, or it is
				// trialing with a paid current period. For the current month the anchor
				// is the real "now" (reconciles with the live headline exactly); closed
				// months anchor at their month-end. The differentiated event-less
				// fallback inside history_mrr_contributes() preserves the prior
				// date-based inclusion for past months, so this is Batch-B-safe.
				$is_cur    = ( $m['start'] === $current_month_start );
				$anchor_ts = $is_cur ? $now_ts : $month_end_ts[ $m['start'] ];
				if ( ! self::history_mrr_contributes( $row, $anchor_ts, $is_cur, $hist_ctx ) ) {
					continue;
				}
				$pit_amount = self::amount_at_month( $evs, $month_end_ts[ $m['start'] ], $current );
				$converted  = $this->convert_to_majority( $pit_amount, (string) $row['currency'] );
				if ( null === $converted ) {
					continue;
				}
				$mrr_by_month[ $m['start'] ] += $converted;

				$plan_id = (string) ( $row['plan_id'] ?? '' );
				if ( '' === $plan_id ) {
					continue;
				}
				if ( ! isset( $plans_by_month[ $m['start'] ][ $plan_id ] ) ) {
					$plans_by_month[ $m['start'] ][ $plan_id ] = array(
						'plan_id'      => $plan_id,
						'plan_name'    => (string) ( $row['plan_name'] ?? '' ),
						'mrr_cents'    => 0,
						'active_count' => 0,
					);
				}
				$plans_by_month[ $m['start'] ][ $plan_id ]['mrr_cents']    += $converted;
				$plans_by_month[ $m['start'] ][ $plan_id ]['active_count'] += 1;
			}
		}

		// Bucket new + churned into new_vs_churned_history. Amount is resolved
		// point-in-time (B6, amount_at_month() -- same convention Query 1's loop
		// above uses for mrr_history_12m / plan_mrr_history_12m, anchored at the
		// END of the bucket month) rather than the row's CURRENT monthly_amount:
		// otherwise a subscription that later changed price would book its
		// TODAY amount against the month it started/churned in, not the amount
		// that was actually in effect back then.
		foreach ( (array) $new_dated as $row ) {
			$key = $this->month_bucket_key( (string) $row['started_at'] );
			if ( ! isset( $new_by_month[ $key ] ) ) {
				continue;
			}
			$new_by_month[ $key ] += 1;
			$new_mrr_by_month[ $key ] += (int) $this->point_in_time_converted_amount( $row, $change_events, $month_end_ts[ $key ] );
		}
		foreach ( (array) $churn_dated as $row ) {
			$key = $this->month_bucket_key( (string) $row['cancelled_at'] );
			if ( ! isset( $churn_by_month[ $key ] ) ) {
				continue;
			}
			$churn_by_month[ $key ] += 1;
			$churn_mrr_by_month[ $key ] += (int) $this->point_in_time_converted_amount( $row, $change_events, $month_end_ts[ $key ] );
		}

		// Write all three series.
		foreach ( $months as $m ) {
			$this->write_monthly( $provider_id, 'mrr_history_12m', $m['start'], $mrr_by_month[ $m['start'] ] );

			$this->write_monthly(
				$provider_id,
				'new_vs_churned_history_12m',
				$m['start'],
				$new_by_month[ $m['start'] ] - $churn_by_month[ $m['start'] ],
				array(
					'new_count'     => $new_by_month[ $m['start'] ],
					'churned_count' => $churn_by_month[ $m['start'] ],
					'new_mrr'       => $new_mrr_by_month[ $m['start'] ],
					'churned_mrr'   => $churn_mrr_by_month[ $m['start'] ],
				)
			);

			$this->write_plan_mrr_history_month( $provider_id, $plans_by_month, $m, $mrr_by_month );
		}

		// B3.1: flush here so the ~57 headline + history rows buffered so far
		// (this method runs mid-way through calculate_all(), after every
		// other write_monthly()/write_today() call) land in one bulk_insert.
		// The matching call at the end of calculate_all() is then a no-op.
		$this->flush_metric_buffer();
	}

	/**
	 * Query 1: every subscription that could have been active in any of the
	 * twelve trailing months.
	 *
	 * Feeds both mrr_history_12m and plan_mrr_history_12m by bucketing in PHP:
	 * one query for the whole twelve-month universe rather than one per month per
	 * series. ⚠ NO TOTAL IS QUOTED HERE ON PURPOSE. The parent's own "3 queries"
	 * figure predates the three point-in-time event loaders it now also calls, so
	 * a count copied into this block would be stale on arrival.
	 *
	 * ⚠ NO `: array` RETURN DECLARATION, DELIBERATELY. `$wpdb->get_results()`
	 * returns NULL when its query is falsy -- which is what `prepare()` hands
	 * back on a placeholder/argument mismatch. (A failed QUERY returns an empty
	 * array, not null; an earlier draft of this line said otherwise.) Before
	 * this extraction that null landed in the parent's
	 * `foreach ( (array) $active_universe … )` and produced an empty universe
	 * silently. A declaration would turn it into a TypeError -- arguably
	 * better, but this task's contract is that nothing observable moves, and
	 * the byte-identity proof compares BODIES, not SIGNATURES, so it is
	 * structurally blind to that delta.
	 *
	 * @since 1.2.34
	 * @param wpdb   $wpdb            WordPress database handle.
	 * @param int    $provider_id     Provider row ID.
	 * @param array  $first_month     First trailing month, as trailing_12_months() shapes it.
	 * @param string $last_month_end  Last month-end, 'Y-m-d'.
	 * @return array|null Rows as associative arrays; get_results() can return
	 *                    null, which the caller casts.
	 */
	private static function fetch_history_active_universe( $wpdb, int $provider_id, array $first_month, string $last_month_end ) {
		// Query 1 — all subs that started on or before the latest month-end. Each
		// row contributes to every month [max(started_month, $first), min(cancelled_month-1, $last)].
		// id is required for point-in-time amount resolution (B6).
		// B3.3: a sub cancelled before the FIRST history month even started can
		// never satisfy sub_active_at()'s "cancelled_at IS NULL OR cancelled_at >
		// month_end" test for ANY of the 12 months the PARENT buckets into
		// (cancelled_at is a fixed past date < first_month.start <= every
		// month's cutoff), so it always
		// contributes zero to every bucket. Excluding it here is result-neutral
		// and shrinks the parent's PHP-side bucketing loop on long-lived sites; a sub
		// cancelled ON/AFTER the first month's start is still fetched (it may
		// have been active for part of the window). The driving index stays
		// idx_provider_started (provider_id, started_at) as before; the added
		// cancelled_at bound is a row-count-reducing filter, not a claimed
		// index-merge with idx_provider_cancelled — MySQL applies it as a
		// post-filter over rows already narrowed by started_at.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$active_universe = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, status, monthly_amount, currency, interval_unit, interval_count, plan_id, plan_name, started_at, cancelled_at
				 FROM %i
				 WHERE provider_id = %d
				   AND started_at <= %s
				   AND ( cancelled_at IS NULL OR cancelled_at >= %s )",
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id,
				$last_month_end . ' 23:59:59',
				$first_month['start'] . ' 00:00:00'
			),
			ARRAY_A
		);

		return $active_universe;
	}

	/**
	 * Query 2: subscriptions that STARTED inside the twelve-month window.
	 *
	 * The "new" side of new_vs_churned_history_12m. No `: array` declaration --
	 * see fetch_history_active_universe() for why, and note the @return below
	 * must match that reasoning rather than contradict it.
	 *
	 * @since 1.2.34
	 * @param wpdb   $wpdb            WordPress database handle.
	 * @param int    $provider_id     Provider row ID.
	 * @param array  $first_month     First trailing month, as trailing_12_months() shapes it.
	 * @param string $last_month_end  Last month-end, 'Y-m-d'.
	 * @return array|null Rows as associative arrays; get_results() can return
	 *                    null, which the caller casts.
	 */
	private static function fetch_history_new_dated( $wpdb, int $provider_id, array $first_month, string $last_month_end ) {
		// Query 2 — new subscriptions in the 12-month window (with started_at for bucketing).
		// id is required for point-in-time amount resolution (B6), same as Query 1.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$new_dated = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, monthly_amount, currency, started_at FROM %i
				 WHERE provider_id = %d
				   AND started_at >= %s AND started_at <= %s",
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id,
				$first_month['start'] . ' 00:00:00',
				$last_month_end       . ' 23:59:59'
			),
			ARRAY_A
		);

		return $new_dated;
	}

	/**
	 * Query 3: subscriptions that CANCELLED inside the twelve-month window.
	 *
	 * The "churned" side of new_vs_churned_history_12m. No `: array` declaration
	 * -- see fetch_history_active_universe() for why, and note the @return below
	 * must match that reasoning rather than contradict it.
	 *
	 * @since 1.2.34
	 * @param wpdb   $wpdb            WordPress database handle.
	 * @param int    $provider_id     Provider row ID.
	 * @param array  $first_month     First trailing month, as trailing_12_months() shapes it.
	 * @param string $last_month_end  Last month-end, 'Y-m-d'.
	 * @return array|null Rows as associative arrays; get_results() can return
	 *                    null, which the caller casts.
	 */
	private static function fetch_history_churn_dated( $wpdb, int $provider_id, array $first_month, string $last_month_end ) {
		// Query 3 — churned subscriptions in the 12-month window (with cancelled_at for bucketing).
		// id is required for point-in-time amount resolution (B6), same as Query 1.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$churn_dated = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, monthly_amount, currency, cancelled_at FROM %i
				 WHERE provider_id = %d
				   AND cancelled_at >= %s AND cancelled_at <= %s",
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id,
				$first_month['start'] . ' 00:00:00',
				$last_month_end       . ' 23:59:59'
			),
			ARRAY_A
		);

		return $churn_dated;
	}

	/**
	 * Write one month of plan_mrr_history_12m, plans ordered by MRR desc.
	 *
	 * The sort is the reason this is a seam rather than a third write_monthly()
	 * call, and the reason is NOT a rendered screen: measured, plan_mrr_history_12m
	 * has no production reader at all -- no view, no partial, no JS, and none of
	 * the reader classes list the key. What pins the order is
	 * tests/integration/reconciliation/fixtures/golden.json, which carries
	 * multi-plan months in descending mrr_cents, so an unordered write moves a
	 * golden while every total still agrees.
	 *
	 * @since 1.2.34
	 * @param int   $provider_id    Provider row ID.
	 * @param array $plans_by_month Per-month plan buckets, keyed 'YYYY-MM-01'.
	 * @param array $m              The month being written, as trailing_12_months() shapes it.
	 * @param array $mrr_by_month   Per-month MRR totals, keyed 'YYYY-MM-01'.
	 * @return void
	 */
	private function write_plan_mrr_history_month( int $provider_id, array $plans_by_month, array $m, array $mrr_by_month ): void {
		$plans_list = array_values( $plans_by_month[ $m['start'] ] );
		usort(
			$plans_list,
			static function ( $a, $b ) {
				return ( $b['mrr_cents'] <=> $a['mrr_cents'] );
			}
		);
		$this->write_monthly(
			$provider_id,
			'plan_mrr_history_12m',
			$m['start'],
			$mrr_by_month[ $m['start'] ],
			array( 'plans' => $plans_list )
		);
	}

	/**
	 * Resolve a subscription row's point-in-time amount at the given anchor
	 * (B6, amount_at_month()) and convert it to majority currency. Shared by
	 * compute_and_write_all_history()'s Query 2/3 new/churned MRR bucketing
	 * loops so they cannot drift on how the point-in-time lookup is performed.
	 *
	 * @since 1.2.33
	 * @param array $row           Subscription row; must carry `id`, `monthly_amount`, `currency`.
	 * @param array $change_events sub_id => events, from load_change_events_for_history().
	 * @param int   $anchor_ts     Anchor timestamp (the bucket month's end).
	 * @return int|null Converted majority-currency cents, or null if unconvertible.
	 */
	private function point_in_time_converted_amount( array $row, array $change_events, int $anchor_ts ): ?int {
		$sub_id     = (int) $row['id'];
		$evs        = isset( $change_events[ $sub_id ] ) ? $change_events[ $sub_id ] : array();
		$pit_amount = self::amount_at_month( $evs, $anchor_ts, (int) $row['monthly_amount'] );
		return $this->convert_to_majority( $pit_amount, (string) $row['currency'] );
	}

	/**
	 * Load plan_changed + amount_changed events for all subscriptions belonging to
	 * a provider, keyed by subscription id (B6).
	 *
	 * Returns [ sub_id => [ ['occurred_ts'=>int,'from_amount'=>int,'to_amount'=>int], ... ] ]
	 * ordered ascending by the SQL's own ORDER BY on occurred_at.
	 * JSON_EXTRACT results arrive as strings (possibly null); cast to int (null → 0).
	 *
	 * @since 1.1.0
	 * @since 1.2.24 Promoted to public static for reuse by SadAnalytics_Comparable_History.
	 * @since 1.2.34 Corrected the documented key: the rows carry `occurred_ts`, a
	 *               pre-parsed Unix timestamp.
	 * @param int $provider_id
	 * @return array<int,array<int,array{occurred_ts:int,from_amount:int,to_amount:int}>>
	 */
	public static function load_change_events_for_history( int $provider_id ): array {
		global $wpdb;

		$events_table = SadAnalytics_DB_Helper::table( 'subscription_events' );

		// The event types are bound from SadAnalytics_Event_Type so the read set cannot drift from the writers.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT se.subscription_id,
				        se.occurred_at,
				        CAST( JSON_UNQUOTE( JSON_EXTRACT( se.metadata, '$.from_amount' ) ) AS SIGNED ) AS from_amount,
				        CAST( JSON_UNQUOTE( JSON_EXTRACT( se.metadata, '$.to_amount' ) )   AS SIGNED ) AS to_amount
				 FROM %i se
				 WHERE se.provider_id = %d
				   AND se.event_type IN ( " . implode( ',', array_fill( 0, count( SadAnalytics_Event_Type::VALUE_CHANGE_TYPES ), '%s' ) ) . " )
				 ORDER BY se.subscription_id, se.occurred_at ASC",
				array_merge( array( $events_table, $provider_id ), SadAnalytics_Event_Type::VALUE_CHANGE_TYPES )
			),
			ARRAY_A
		);

		$grouped = array();
		foreach ( (array) $rows as $r ) {
			$sub_id = (int) $r['subscription_id'];
			// B3.3: parsed once per event here, not once per (event, month) inside
			// amount_at_month()'s hot loop (up to 12x per sub) — same ' UTC'-suffixed
			// strtotime() call as before, just hoisted. 'occurred_at' itself is not
			// carried into the grouped row: this is the sole caller of
			// amount_at_month() that supplies 'occurred_ts', so its string fallback
			// branch never runs for these events and the raw string would sit unused
			// in memory for the whole history computation.
			$grouped[ $sub_id ][] = array(
				'occurred_ts' => strtotime( (string) $r['occurred_at'] . ' UTC' ),
				'from_amount' => (int) $r['from_amount'],
				'to_amount'   => (int) $r['to_amount'],
			);
		}
		return $grouped;
	}

	/**
	 * Load the lifecycle events (SadAnalytics_Event_Type::LIFECYCLE_TYPES: created,
	 * status_changed and cancelled) per subscription for point-in-time status
	 * reconstruction, keyed by subscription id, ascending by occurred_at. to_status is
	 * read from metadata.$.to_value.
	 *
	 * @since 1.2.27
	 * @since 1.3.0 This docblock named only created + status_changed; the query
	 *              reads cancelled events too.
	 * @param int $provider_id Provider id.
	 * @return array<int,array<int,array{occurred_ts:int,to_status:string}>>
	 */
	public static function load_status_events_for_history( int $provider_id ): array {
		global $wpdb;
		$events_table = SadAnalytics_DB_Helper::table( 'subscription_events' );
		// The event types are bound from SadAnalytics_Event_Type so the read set cannot drift from the writers.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT se.subscription_id, se.occurred_at,
				        JSON_UNQUOTE( JSON_EXTRACT( se.metadata, '$.to_value' ) ) AS to_status
				 FROM %i se
				 WHERE se.provider_id = %d
				   AND se.event_type IN ( " . implode( ',', array_fill( 0, count( SadAnalytics_Event_Type::LIFECYCLE_TYPES ), '%s' ) ) . " )
				 ORDER BY se.subscription_id, se.occurred_at ASC",
				array_merge( array( $events_table, $provider_id ), SadAnalytics_Event_Type::LIFECYCLE_TYPES )
			),
			ARRAY_A
		);
		$grouped = array();
		foreach ( (array) $rows as $r ) {
			$sid = (int) $r['subscription_id'];
			if ( $sid <= 0 ) {
				continue;
			}
			$grouped[ $sid ][] = array(
				'occurred_ts' => (int) strtotime( (string) $r['occurred_at'] . ' UTC' ),
				'to_status'   => (string) $r['to_status'],
			);
		}
		return $grouped;
	}

	/**
	 * Load succeeded, non-refunded payment timestamps per subscription (for paid_covering).
	 *
	 * @since 1.2.27
	 * @param int $provider_id Provider id.
	 * @return array<int,int[]>
	 */
	public static function load_succeeded_payments_for_history( int $provider_id ): array {
		global $wpdb;
		$payments_table = SadAnalytics_DB_Helper::table( 'payments' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT subscription_id, payment_date FROM %i
				 WHERE provider_id = %d AND status = %s AND is_refunded = 0
				   AND subscription_id IS NOT NULL AND subscription_id > 0",
				$payments_table,
				$provider_id,
				SadAnalytics_Payment_Status::SUCCEEDED
			),
			ARRAY_A
		);
		$grouped = array();
		foreach ( (array) $rows as $r ) {
			$sid = (int) $r['subscription_id'];
			$grouped[ $sid ][] = (int) strtotime( (string) $r['payment_date'] . ' UTC' );
		}
		return $grouped;
	}

	/**
	 * The shared point-in-time STATUS RESOLUTION for the history + cohort + live-NRR
	 * paths. Differentiated fallback so it is both correct for now-terminal subs AND
	 * non-regressive vs the prior date-based history:
	 *   - sub HAS status events -> strict rule (reconstructed status at the anchor);
	 *   - no events, CURRENT month -> current row status is authoritative "now";
	 *   - no events, PAST month -> null, telling the caller to preserve prior
	 *     date-based inclusion (the caller has already applied the date-active
	 *     guard, sub_active_at()), so a now-terminal event-less sub is still
	 *     counted in the months it was active. Pure.
	 *
	 * Single source for history_mrr_contributes()'s MRR gate AND
	 * SadAnalytics_Comparable_History::reconstruct_range()'s subscriptions_history
	 * subscriber count, so the two callers cannot drift on how a status-less
	 * past month is treated. Calling status_at_month() directly at either call
	 * site is INCORRECT: it returns its $birth_status argument whenever a sub
	 * has no status event at or before the month end, and the only value either
	 * caller has to pass there is the sub's status TODAY -- an event-less
	 * subscription would then be treated as having held today's status in
	 * EVERY past month, dropping it from months it was genuinely active in.
	 * Callers that special-case null (rather than passing it into an IN-list
	 * test) MUST treat it as "counts" / "contributes" (review-implementation
	 * Task 12, Fix 2).
	 *
	 * @since 1.2.33
	 * @param array $row              Sub row with 'status'.
	 * @param int   $anchor_ts        Unix ts of the evaluation instant (month-end for closed
	 *                                months; the real "now" for the current month / live NRR).
	 * @param bool  $is_current_month Whether the anchor is the current calendar month.
	 * @param array $status_events    load_status_events_for_history()[sub_id] or [].
	 * @return string|null Resolved status, or null meaning "preserve date-based inclusion"
	 *                     (no events, past month).
	 */
	public static function resolve_history_status( array $row, int $anchor_ts, bool $is_current_month, array $status_events ): ?string {
		$current = (string) ( $row['status'] ?? '' );
		if ( ! empty( $status_events ) ) {
			return self::status_at_month( $status_events, $anchor_ts, $current );
		}
		if ( $is_current_month ) {
			return $current;
		}
		// No events, past month: the caller has already applied the date-active
		// guard, so null tells it to preserve that inclusion rather than infer a
		// status this row never recorded.
		return null;
	}

	/**
	 * The shared point-in-time contribution decision for the history + cohort + live-NRR
	 * paths. Resolves the sub's status via resolve_history_status() (see its docblock
	 * for the three-way fallback) and treats a null resolution -- no status events, a
	 * past month -- as CONTRIBUTING, preserving the prior date-based history (the caller
	 * has already applied the date-active guard).
	 *
	 * Perf: status is resolved FIRST; paid_covering() (a strtotime-free day-window scan of
	 * the sub's payments) runs ONLY when the resolved status is 'trialing' -- active/
	 * past_due short-circuit to true, paused/cancelled to false, so the ~99% non-trialing
	 * rows never pay for the payment scan in the hottest N x months loop.
	 *
	 * @since 1.2.27
	 * @since 1.2.33 Status resolution extracted into resolve_history_status() (shared
	 *               with SadAnalytics_Comparable_History::reconstruct_range()'s subscriber count).
	 * @since 1.2.34 The three per-subscription history inputs are taken as one
	 *               `$events` array rather than three trailing parameters
	 *               (phase-5 task 59). Its keys deliberately reuse
	 *               load_history_inputs()'s own vocabulary -- `statuses`,
	 *               `payments`, `grace` -- so a caller slices that return rather
	 *               than inventing a second set of names for the same data.
	 * ⚠ THE NAMES MATCH; THE VALUE SHAPES DO NOT. These are the PER-SUBSCRIPTION
	 *               slices -- `$inputs['statuses'][ $sub_id ]`, never
	 *               `$inputs['statuses']`, which is a `sub_id => events[]` map.
	 *               Passing `$inputs` whole TYPE-CHECKS (both callees declare
	 *               plain `array`) and returns a silently wrong boolean into an
	 *               MRR history figure, with `grace` correct enough to look right.
	 * @param array $row              Sub row with status/interval_unit/interval_count.
	 * @param int   $anchor_ts        Unix ts of the evaluation instant (month-end for closed
	 *                                months; the real "now" for the current month / live NRR).
	 * @param bool  $is_current_month Whether the anchor is the current calendar month.
	 * @param array $events           Per-subscription history inputs: {
	 *                                statuses: load_status_events_for_history()[sub_id] or [],
	 *                                payments: load_succeeded_payments_for_history()[sub_id] or [],
	 *                                grace:    trialing_paid_grace_seconds() }.
	 * @return bool
	 */
	public static function history_mrr_contributes( array $row, int $anchor_ts, bool $is_current_month, array $events ): bool {
		$status_m = self::resolve_history_status( $row, $anchor_ts, $is_current_month, $events['statuses'] );
		if ( null === $status_m ) {
			// No events, past month: the row already passed the date-active guard, so
			// preserve prior date-based history (keeps Batch B byte-identical).
			return true;
		}
		if ( in_array( $status_m, self::MRR_STATUSES, true ) ) {
			return true;
		}
		if ( SadAnalytics_Subscription_Status::TRIALING !== $status_m ) {
			return false;
		}
		$days = self::interval_days( (string) ( $row['interval_unit'] ?? '' ), (int) ( $row['interval_count'] ?? 1 ) );
		// No cast on grace: paid_covering() declares `int $grace_seconds`, so a
		// malformed value raises. `(int) 'abc'` would be 0 -- and 0 grace is a
		// real behavioural value, so the cast would remove a guard, not add one.
		return self::paid_covering( $events['payments'], $days, $anchor_ts, $events['grace'] );
	}

	/**
	 * Load the three per-provider history maps + the grace, once, so a single post-sync
	 * request that needs them at more than one call site (the history stage runs both
	 * reconstruct_range() and compute_live_nrr()) does not re-scan the same tables.
	 *
	 * @since 1.2.27
	 * @param int $provider_id Provider id.
	 * @return array{statuses:array,payments:array,amounts:array,grace:int}
	 */
	public static function load_history_inputs( int $provider_id ): array {
		return array(
			'statuses' => self::load_status_events_for_history( $provider_id ),
			'payments' => self::load_succeeded_payments_for_history( $provider_id ),
			'amounts'  => self::load_change_events_for_history( $provider_id ),
			'grace'    => self::trialing_paid_grace_seconds(),
		);
	}

	/**
	 * Point-in-time monthly amount (cents) for a sub at a given month-end (B6).
	 *
	 * Walks change events (plan_changed + amount_changed) ordered by occurred_at:
	 *   - latest event with occurred_at <= month_end => its to_amount;
	 *   - else the earliest event's from_amount (pre-first-change baseline);
	 *   - else the current monthly amount (no change events at all).
	 * Pure.
	 *
	 * @since 1.1.0
	 * @param array $events    [ ['occurred_at'?=>str,'occurred_ts'?=>int,'from_amount'=>int,'to_amount'=>int], ... ] ordered ASC.
	 *                         B3.3: a pre-parsed 'occurred_ts' (Unix timestamp) is used when present
	 *                         (load_change_events_for_history() supplies 'occurred_ts' only, no 'occurred_at',
	 *                         since it is this method's sole caller with a pre-parsed value) so this loop,
	 *                         which runs once per (sub, month) — up to 12x per subscription — never
	 *                         re-parses the same timestamp string. Falls back to strtotime('occurred_at')
	 *                         when 'occurred_ts' is absent (existing pure-test callers pass bare events
	 *                         carrying only 'occurred_at').
	 * @param int   $month_end Unix ts of month end.
	 * @param int   $current   Current monthly amount cents (fallback).
	 * @return int
	 */
	public static function amount_at_month( array $events, $month_end, $current ) {
		if ( empty( $events ) ) {
			return (int) $current;
		}
		$result   = null;
		$baseline = null;
		foreach ( $events as $e ) {
			$ts = isset( $e['occurred_ts'] ) ? (int) $e['occurred_ts'] : strtotime( $e['occurred_at'] . ' UTC' );
			if ( null === $baseline ) {
				$baseline = (int) $e['from_amount'];
			}
			if ( $ts <= (int) $month_end ) {
				$result = (int) $e['to_amount'];
			}
		}
		return ( null !== $result ) ? $result : (int) $baseline;
	}

	/**
	 * Was this subscription row active at the given end-of-month (date-range logic).
	 *
	 * Mirrors the original SQL: started_at <= month_end AND (cancelled_at IS NULL OR cancelled_at > month_end).
	 *
	 * @since 1.1.0
	 * @since 1.2.24 Promoted to public static for reuse by SadAnalytics_Comparable_History.
	 * @param array  $row       Sub row with started_at and cancelled_at.
	 * @param string $month_end Y-m-d.
	 * @return bool
	 */
	public static function sub_active_at( array $row, string $month_end ): bool {
		$cutoff   = $month_end . ' 23:59:59';
		$started  = (string) ( $row['started_at']   ?? '' );
		$cancelled = $row['cancelled_at'] ?? null;
		if ( '' === $started || $started > $cutoff ) {
			return false;
		}
		if ( null === $cancelled || $cancelled > $cutoff ) {
			return true;
		}
		return false;
	}

	/**
	 * The revenue-contribution boolean (single source of truth). A subscription
	 * contributes to MRR at a moment T when its status is active/past_due, OR it is
	 * trialing and its current billing period is paid.
	 *
	 * Pure. Callers that want the developer override apply the `sadanalytics_mrr_contributing`
	 * filter to the result (SQL paths mirror the default rule; see mrr_contributing_sql()).
	 *
	 * @since 1.2.27
	 * @param string $status        Subscription status at T.
	 * @param bool   $trialing_paid Whether a trialing sub's current period is paid (from paid_covering()).
	 * @return bool
	 */
	public static function mrr_contributing_at( string $status, bool $trialing_paid ): bool {
		if ( in_array( $status, self::MRR_STATUSES, true ) ) {
			return true;
		}
		return ( SadAnalytics_Subscription_Status::TRIALING === $status && $trialing_paid );
	}

	/**
	 * Billing interval length in whole DAYS, floored at 1. The day mapping is coarse
	 * (year=366, month=31, week=7, day=1, else 31) on purpose: it must be expressible
	 * identically in SQL (see interval_days_sql()) with pure day arithmetic, so the
	 * PHP live path and the SQL report/opening paths compute the exact same
	 * paid-coverage window (calendar-month subtraction diverges: PHP strtotime rolls a
	 * month-end forward, MySQL DATE_SUB INTERVAL MONTH clamps). This is NOT a pricing
	 * scale; do not "align" it with sadanalytics_monthly_amount()'s 365/52 basis.
	 *
	 * @since 1.2.27
	 * @param string $unit  interval_unit ('year','month','week','day', or '').
	 * @param int    $count interval_count.
	 * @return int
	 */
	public static function interval_days( string $unit, int $count ): int {
		$count = max( 1, $count );
		switch ( $unit ) {
			case 'year':
				return 366 * $count;
			case 'week':
				return 7 * $count;
			case 'day':
				return $count;
			case 'month':
			default:
				return 31 * $count;
		}
	}

	/**
	 * The SQL twin of interval_days(): a CASE expression yielding the billing interval
	 * in days for the given (trusted-literal) table alias. Single source for the SQL
	 * paths; pinned to interval_days() by an integration parity test.
	 *
	 * @since 1.2.27
	 * @param string $alias Trusted table-alias literal (never user input).
	 * @return string
	 */
	public static function interval_days_sql( string $alias ): string {
		return "CASE {$alias}.interval_unit
			WHEN 'year'  THEN 366 * GREATEST({$alias}.interval_count, 1)
			WHEN 'week'  THEN 7 * GREATEST({$alias}.interval_count, 1)
			WHEN 'day'   THEN GREATEST({$alias}.interval_count, 1)
			ELSE 31 * GREATEST({$alias}.interval_count, 1) END";
	}

	/**
	 * The SQL twin of billing_period_days(): a CASE expression yielding the CANONICAL
	 * cadence in days (30/90/180/365 basis) for the given (trusted-literal) alias, so
	 * 90/180/365 land inside SadAnalytics_Pattern_Detector::format_interval_label()'s bands.
	 *
	 * Intentionally distinct from interval_days_sql() (31/366 grace-math for paid-coverage
	 * windows, which pushes month*3 to 93 days, outside QUARTERLY_MAX). Do NOT consolidate
	 * the two. Pinned to billing_period_days() by an integration parity test.
	 *
	 * @since 1.2.29
	 * @param string $alias Trusted table-alias literal (never user input).
	 * @return string
	 */
	public static function billing_period_days_sql( string $alias ): string {
		return "CASE {$alias}.interval_unit
			WHEN 'year'  THEN 365 * GREATEST({$alias}.interval_count, 1)
			WHEN 'week'  THEN 7 * GREATEST({$alias}.interval_count, 1)
			WHEN 'day'   THEN GREATEST({$alias}.interval_count, 1)
			WHEN 'month' THEN CASE WHEN MOD(GREATEST({$alias}.interval_count, 1), 12) = 0
				THEN 365 * (GREATEST({$alias}.interval_count, 1) DIV 12)
				ELSE 30 * GREATEST({$alias}.interval_count, 1) END
			ELSE 30 * GREATEST({$alias}.interval_count, 1) END";
	}

	/**
	 * Whether a succeeded payment covers the billing period ending at T: any payment
	 * timestamp within [T - interval_days, T], widened by a grace on both ends to
	 * absorb the charge-precedes-period-start artifact. Pure DAY arithmetic so it
	 * matches the SQL DATE_SUB(anchor, INTERVAL (days + grace) DAY) exactly.
	 *
	 * @since 1.2.27
	 * @param int[] $payment_ts    Unix timestamps of succeeded, non-refunded payments for the sub.
	 * @param int   $interval_days One billing interval in days (from interval_days()).
	 * @param int   $at_ts         Unix timestamp of T (the moment of evaluation).
	 * @param int   $grace_seconds Grace window in seconds (from trialing_paid_grace_seconds()).
	 * @return bool
	 */
	public static function paid_covering( array $payment_ts, int $interval_days, int $at_ts, int $grace_seconds ): bool {
		$grace = max( 0, $grace_seconds );
		$lower = $at_ts - ( max( 1, $interval_days ) * DAY_IN_SECONDS ) - $grace;
		$upper = $at_ts + $grace;
		foreach ( $payment_ts as $ts ) {
			$ts = (int) $ts;
			if ( $ts >= $lower && $ts <= $upper ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reconstruct a subscription's status at a month-end from its lifecycle events, as
	 * load_status_events_for_history() loads them (last transition with occurred_ts <=
	 * month_end); falls back to $birth_status when no event precedes the month-end, or
	 * when the last one carries no status. Mirrors amount_at_month(). Pure.
	 *
	 * Despite its name, $birth_status is NOT necessarily the sub's status at creation.
	 * Its sole production call site (resolve_history_status(), used by both
	 * history_mrr_contributes() and SadAnalytics_Comparable_History::reconstruct_range()'s
	 * subscriber count) passes the row's CURRENT status today, not any status recorded
	 * at birth. That fallback is only reached when $status_events is non-empty (the
	 * caller's own guard), so it means "no event precedes this particular month-end,
	 * fall back to what the row is NOW" -- for a month at or after the sub's own
	 * creation this is normally moot (the created event itself precedes month_end), but
	 * for a month-end that precedes even the earliest recorded event, it is the caller's
	 * deliberate choice, not a claim about birth. Do NOT rename the parameter: it is a
	 * public static signature, owned by a later phase (review-implementation Task 12,
	 * Fix 3 -- the docblock/code mismatch is exactly the "landmine" pattern this
	 * codebase has been bitten by before).
	 *
	 * @since 1.2.27
	 * @since 1.2.33 Corrected: $birth_status documented as the fallback value the CALLER
	 *               supplies, not a stored birth status. Parameter name left unchanged.
	 * @since 1.3.0  Corrected: this docblock named only created + status_changed
	 *               events, and did not say a last event with no status falls back.
	 * @param array  $status_events [ ['occurred_ts'=>int,'to_status'=>string], ... ] ascending by occurred_ts.
	 * @param int    $month_end_ts  Unix ts of the month-end.
	 * @param string $birth_status  Fallback status to use when no event precedes the
	 *                              month-end; the caller's only production call site
	 *                              passes the row's CURRENT status, not a birth status.
	 * @return string
	 */
	public static function status_at_month( array $status_events, int $month_end_ts, string $birth_status ): string {
		$result = null;
		// $status_events is ascending by occurred_ts (documented contract), so once a
		// transition is past the month-end, no later one can qualify either: break.
		foreach ( $status_events as $e ) {
			$ts = (int) ( $e['occurred_ts'] ?? 0 );
			if ( $ts > $month_end_ts ) {
				break;
			}
			$result = (string) ( $e['to_status'] ?? '' );
		}
		return ( null !== $result && '' !== $result ) ? $result : $birth_status;
	}

	/**
	 * Grace window (seconds) for the trialing-paid check. Filterable via
	 * sadanalytics_mrr_trialing_paid_grace_days (default 3 days).
	 *
	 * @since 1.2.27
	 * @return int
	 */
	public static function trialing_paid_grace_seconds(): int {
		/**
		 * Filter the grace window (in whole days) that widens the trialing paid-coverage
		 * check on BOTH ends, absorbing the charge-precedes-period-start artifact. Applies
		 * uniformly to the PHP and SQL contribution paths (the SQL twin casts this to an
		 * int day count), so both windows stay identical.
		 *
		 * @since 1.2.27
		 * @param int $days Grace window in days. Default 3.
		 */
		$days = (int) apply_filters( 'sadanalytics_mrr_trialing_paid_grace_days', 3 );
		return max( 0, $days ) * DAY_IN_SECONDS;
	}

	/**
	 * Convert a datetime string to its "YYYY-MM-01" bucket key.
	 *
	 * @param string $datetime
	 * @return string
	 */
	private function month_bucket_key( string $datetime ): string {
		return substr( $datetime, 0, 7 ) . '-01';
	}

	/**
	 * Last 12 months as ['start' => 'YYYY-MM-01', 'end' => 'YYYY-MM-DD'] pairs.
	 *
	 * @return array
	 */
	private function trailing_12_months(): array {
		$out  = array();
		$base = strtotime( 'first day of this month 00:00:00 UTC' );
		for ( $i = 11; $i >= 0; $i-- ) {
			$ts    = strtotime( "-{$i} months", $base );
			$start = gmdate( 'Y-m-01', $ts );
			$end   = gmdate( 'Y-m-t', $ts );
			$out[] = array( 'start' => $start, 'end' => $end );
		}
		return $out;
	}

	// -------------------------------------------------------------------------
	// Pruning
	// -------------------------------------------------------------------------

	/**
	 * Delete rows for as-of-today metrics older than AS_OF_TODAY_RETENTION_DAYS.
	 *
	 * Never include history metrics — those use first-of-month period_start and
	 * must be retained for the 12-month chart.
	 *
	 * @param int $provider_id
	 * @return void
	 */
	private function prune_old_as_of_today_rows( int $provider_id ): void {
		global $wpdb;

		$as_of_today_keys = self::as_of_today_keys();
		if ( empty( $as_of_today_keys ) ) {
			return;
		}
		$cutoff = gmdate( 'Y-m-d', strtotime( '-' . self::AS_OF_TODAY_RETENTION_DAYS . ' days' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i
				 WHERE period_start < %s
				   AND provider_id  = %d
				   AND metric_key   IN (" . implode( ', ', array_fill( 0, count( $as_of_today_keys ), '%s' ) ) . ')',
				array_merge( array( SadAnalytics_DB_Helper::table( 'metrics' ), $cutoff, $provider_id ), $as_of_today_keys )
			)
		);
	}

	/**
	 * Canonical list of as-of-today metric keys. Reused by the prune step and
	 * by SadAnalytics_Metrics_Reader::get_snapshot()'s daily-keys branch.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function as_of_today_keys(): array {
		return array(
			// Phase 11 originals
			'failed_payment_revenue_at_risk',
			'voluntary_churn_bps',
			'involuntary_churn_bps',
			'plan_mix',
			'plan_breakdown',
			'new_subscribers_7d',
			'cancellations_7d',
			'new_subscribers_30d',
			'cancellations_30d',
			// Phase 11a (renamed in Phase 13)
			'trial_conversion_bps',
			'wp_signup_conversion_bps',
			// Phase 11b
			'ltv',
			'avg_customer_tenure_months',
			'net_new_subscribers_7d',
			'net_new_subscribers_30d',
			'upcoming_renewals_30d',
			'pending_cancellations_count',
			'pending_cancellations_mrr',
			// Phase 11c
			'one_off_product_breakdown',
			'one_off_count_30d',
			'one_off_refund_count_30d',
			'one_off_refund_amount_30d',
			'subscription_refund_rate_30d_bps',
			'one_off_refund_rate_30d_bps',
		);
	}

	/**
	 * Canonical list of monthly metric keys (period_start = first-of-month).
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function monthly_keys(): array {
		return array(
			'mrr',
			'arr',
			'net_new_mrr',
			'active_subscribers',
			'active_subscriptions', // subscription-row count (contracts, not distinct customers).
			'paying_subscribers', // B4: distinct customers with status in MRR_STATUSES (active + past_due).
			'arpu',
			'mrr_paused',
			'mrr_trial',   // B4: monthly amount for trialing subs (usually $0 on a standard provider trial).
			'trial_count', // B4: distinct trialing customers.
			'paused_count', // B4: distinct paused customers.
			'cash_collected',
			'cash_collected_recurring',
			'cash_collected_oneoff',
			'retention_90day', // written by Phase 12; included so get_snapshot() returns it once available.
		);
	}
}
