<?php
/**
 * Revenue / MRR movement report: one row per month with the MRR waterfall
 * (new, reactivation, expansion, contraction, churn, net new, ending MRR) plus
 * one-off cash. Movement is monthly-grained and computed in PHP from
 * wp_sadanalytics_subscriptions (the locked decision), so this report overrides the
 * generic SELECT path via produces_rows() = false + compute_rows().
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Revenue
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Revenue extends SadAnalytics_Report {

	/** Most months one table shows. A longer range, "All time" included, shows its last ones. */
	const MAX_MONTHS = 120;

	/**
	 * The monthly MRR snapshot. In the current month it is the headline MRR.
	 *
	 * @since 1.3.5
	 */
	const SNAPSHOT_MRR = 'mrr';

	/**
	 * The stored series a past month's Ending MRR is taken from, the first that has the
	 * month: the one the Dashboard's MRR chart plots, then the comparison's, then the
	 * snapshot a sync left in that month.
	 *
	 * @since 1.3.5
	 * @var string[]
	 */
	const ENDING_MRR_SERIES = array( SadAnalytics_Metrics_Calculator::METRIC_MRR_HISTORY_12M, SadAnalytics_Comparable_History::KEY_MRR, self::SNAPSHOT_MRR );

	/**
	 * Whether every row in the last compute_rows() run had a zero residual, in
	 * which case columns() drops the Adjustments column entirely.
	 *
	 * Defaults to FALSE (show) so any caller that reaches columns() without
	 * compute_rows() having run gets the full column set.
	 *
	 * PROTECTED, not private, following the SadAnalytics_Report::$last_excluded
	 * precedent, declared `protected $last_excluded = array();` on the base
	 * class: same shape -- set inside
	 * compute_rows(), read through a public accessor, pinned by an integration
	 * test that runs the real path rather than by Reflection.
	 *
	 * @since 1.2.31
	 * @var bool
	 */
	protected $hide_adjustments = false;

	/**
	 * Net new MRR = new + reactivation + expansion - contraction - churn (cents).
	 *
	 * @since 1.1.0
	 * @param int $new         New MRR cents.
	 * @param int $reactivation Reactivation MRR cents.
	 * @param int $expansion    Expansion MRR cents.
	 * @param int $contraction  Contraction MRR cents.
	 * @param int $churn        Churned MRR cents.
	 * @return int
	 */
	public static function net_new( $new, $reactivation, $expansion, $contraction, $churn ) {
		return (int) $new + (int) $reactivation + (int) $expansion - (int) $contraction - (int) $churn;
	}

	/**
	 * A sub started at $started_at is a reactivation when the customer had a
	 * subscription cancelled strictly before that start.
	 *
	 * Pure PHP twin of the reactivation SQL used by the movement engine; kept
	 * deliberately as the unit-test oracle that pins the SQL classification (the
	 * suite has no way to unit-test the raw SQL branch directly).
	 *
	 * @since 1.1.0
	 * @param string      $started_at         New sub start 'Y-m-d H:i:s'.
	 * @param string|null $prior_cancelled_at Earliest prior cancellation, or null.
	 * @return bool
	 */
	public static function is_reactivation( $started_at, $prior_cancelled_at ) {
		if ( null === $prior_cancelled_at || '' === (string) $prior_cancelled_at ) {
			return false;
		}
		return strtotime( $prior_cancelled_at . ' UTC' ) < strtotime( $started_at . ' UTC' );
	}

	/**
	 * Aggregate plan-change amount deltas into monthly expansion / contraction.
	 *
	 * Each event row carries `ym` ('Y-m') and `from_amount` / `to_amount`
	 * (monthly cents). Positive deltas accrue to expansion; negative deltas
	 * accrue to contraction (as a positive magnitude). Rows without a `ym`
	 * are skipped. Pure — no I/O.
	 *
	 * @since 1.1.0
	 * @param array<int,array<string,mixed>> $events Event rows.
	 * @return array<string,array{expansion:int,contraction:int}>
	 */
	public static function expansion_contraction_map( array $events ) {
		$map = array();
		foreach ( $events as $e ) {
			$ym = isset( $e['ym'] ) ? (string) $e['ym'] : '';
			if ( '' === $ym ) {
				continue;
			}
			if ( ! isset( $map[ $ym ] ) ) {
				$map[ $ym ] = array(
					'expansion'   => 0,
					'contraction' => 0,
				);
			}
			$delta = ( isset( $e['to_amount'] ) ? (int) $e['to_amount'] : 0 ) - ( isset( $e['from_amount'] ) ? (int) $e['from_amount'] : 0 );
			if ( $delta > 0 ) {
				$map[ $ym ]['expansion'] += $delta;
			} elseif ( $delta < 0 ) {
				$map[ $ym ]['contraction'] += -$delta;
			}
		}
		return $map;
	}

	/**
	 * Reconciliation residual for a month: the part of the MRR change not
	 * explained by the attributed buckets. Equals
	 * ending_mrr - prev_ending_mrr - net_new. In a month with no stored MRR it is 0
	 * by construction, because the ending is then the previous one plus net new.
	 *
	 * What it holds: subscriptions paused, resumed or gone unpaid, a cancellation
	 * between the request (Churn) and the end of the paid period (MRR), trials that
	 * have not paid (New counts them, MRR does not), and price changes made before
	 * their amounts were recorded.
	 *
	 * @since 1.1.0
	 * @param int $ending      This month's ending MRR (cents).
	 * @param int $prev_ending Previous month's ending MRR (cents).
	 * @param int $net_new     This month's net-new MRR (cents).
	 * @return int
	 */
	public static function unattributed( $ending, $prev_ending, $net_new ) {
		return (int) $ending - (int) $prev_ending - (int) $net_new;
	}

	/**
	 * Sum the movement buckets across compute_rows() output for a period.
	 * Flow buckets (new/reactivation/expansion/contraction/churn/net_new/
	 * unattributed/one_off) are summed; ending_mrr is a level, so the LAST row's
	 * value is taken. Pure.
	 *
	 * @since 1.1.0
	 * @param array<int,array<string,mixed>> $rows compute_rows() output.
	 * @return array<string,int>
	 */
	public static function sum_movement( array $rows ) {
		$totals = array(
			'new_mrr'      => 0,
			'reactivation' => 0,
			'expansion'    => 0,
			'contraction'  => 0,
			'churn'        => 0,
			'net_new'      => 0,
			'unattributed' => 0,
			'one_off'      => 0,
			'ending_mrr'   => 0,
		);
		foreach ( $rows as $r ) {
			foreach ( array( 'new_mrr', 'reactivation', 'expansion', 'contraction', 'churn', 'net_new', 'unattributed', 'one_off' ) as $k ) {
				$totals[ $k ] += isset( $r[ $k ] ) ? (int) $r[ $k ] : 0;
			}
			if ( isset( $r['ending_mrr'] ) ) {
				$totals['ending_mrr'] = (int) $r['ending_mrr'];
			}
		}
		return $totals;
	}

	/**
	 * The leading "Opening balance" display row. Ending MRR carries the pre-window
	 * base; every movement column is null so the cell renderer shows the empty glyph
	 * and the table totals (which cast to int) count it as 0. Pure.
	 *
	 * @since 1.1.0
	 * @param int $opening Opening MRR cents.
	 * @return array<string,mixed>
	 */
	public static function opening_row( $opening ) {
		return array(
			'month'        => __( 'Opening balance', 'sad-subscription-analytics' ),
			'new_mrr'      => null,
			'reactivation' => null,
			'expansion'    => null,
			'contraction'  => null,
			'churn'        => null,
			'net_new'      => null,
			'ending_mrr'   => (int) $opening,
			'unattributed' => null,
			'one_off'      => null,
		);
	}

	/**
	 * Shared SQL fragment: does the customer of $outer hold ANOTHER subscription that
	 * was active at $outer's started_at? This is the reactivation gate used by BOTH
	 * this report's Q1 (as SELECT EXISTS(...)) and SadAnalytics_Report_Reactivation (as
	 * AND NOT EXISTS(...)), so the two reactivation classifications can never drift.
	 *
	 * @since 1.2.12
	 * @param string $subs_table Subscriptions table name.
	 * @param string $outer      Alias of the outer subscription row (default 's').
	 * @return string Inner SELECT (caller wraps it in EXISTS / NOT EXISTS).
	 */
	public static function has_active_overlap_sql( $subs_table, $outer = 's' ) {
		return "SELECT 1 FROM {$subs_table} o
			WHERE o.customer_id = {$outer}.customer_id AND o.id <> {$outer}.id
			  AND o.started_at <= {$outer}.started_at
			  AND ( o.cancelled_at IS NULL OR o.cancelled_at > {$outer}.started_at )";
	}

	/**
	 * Derived table of each customer's EARLIEST cancellation.
	 *
	 * Single-sourced because the same subquery is needed by the movement engine
	 * and by the Reactivation report, and because the PHP twin of this rule
	 * (SadAnalytics_Customer_Insights::reactivation_gaps()) silently used the LATEST
	 * cancellation for a full version while nothing forced the three to agree.
	 *
	 * The caller supplies the JOIN type and the ON clause: the movement engine
	 * LEFT JOINs it, the Reactivation report INNER JOINs it and adds its own
	 * predicates.
	 *
	 * @since 1.2.31
	 * @param string $subs_table Subscriptions table name.
	 * @return string Inner SELECT (caller wraps it in a JOIN and names it `prior`).
	 */
	public static function prior_cancellation_sql( $subs_table ) {
		return "SELECT customer_id, MIN(cancelled_at) AS min_cancel
			FROM {$subs_table}
			WHERE cancelled_at IS NOT NULL
			GROUP BY customer_id";
	}

	/**
	 * Stable report id (also the page slug + URL `report` value + cache namespace).
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function id() {
		return SadAnalytics_Admin_Pages::SLUG_REVENUE;
	}

	/**
	 * Page title + caption + sub-line. The sub-line flags the expansion/contraction
	 * limitation (honest: they need amount-change events, which the sync does not
	 * yet populate reliably).
	 *
	 * @since 1.1.0
	 * @return array { title: string, caption: string, sub: string }
	 */
	public function labels() {
		return array(
			'title'   => __( 'Revenue and MRR', 'sad-subscription-analytics' ),
			'caption' => __( 'REVENUE', 'sad-subscription-analytics' ),
			'sub'     => __( 'Monthly MRR movement (new, reactivation, expansion, contraction, churn) plus one-off cash. Expansion and contraction are captured from plan changes going forward.', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Column definitions. Summable movement columns carry sum => true; Ending MRR
	 * is a level (not summed). The Adjustments column is dropped on screen when
	 * the last compute_rows() run found every visible row's residual to be zero.
	 *
	 * @since 1.1.0
	 * @since 1.2.31 Renamed Unattributed to Adjustments, added its tip, and hid
	 *               it when $hide_adjustments is set.
	 * @return array<string,array>
	 */
	public function columns() {
		$cols = array(
			'month'        => array( 'label' => __( 'Month', 'sad-subscription-analytics' ), 'type' => 'text' ),
			'new_mrr'      => array( 'label' => __( 'New', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'reactivation' => array( 'label' => __( 'Reactivation', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'expansion'    => array( 'label' => __( 'Expansion', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'contraction'  => array( 'label' => __( 'Contraction', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'churn'        => array( 'label' => __( 'Churn', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'net_new'      => array( 'label' => __( 'Net new MRR', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'ending_mrr'   => array( 'label' => __( 'Ending MRR', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right' ),
			// The ARRAY KEY stays `unattributed`: it feeds sum_movement(),
			// SadAnalytics_Dashboard_Flow's mv_unattributed and the reconciliation
			// golden. Only the LABEL changes. "Unattributed" read to a business
			// user as "SadAnalytics lost some of your money"; this is a reconciling
			// entry, which is what a bookkeeper calls an adjustment.
			'unattributed' => array( 'label' => __( 'Adjustments', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'tip' => 'revenue-adjustments' ),
			'one_off'      => array( 'label' => __( 'One-off', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
		);

		// Hide an all-zero Adjustments column ON SCREEN only. Both render paths
		// were traced in the code, not assumed: report-page.php resolves ONE
		// instance, passes it to query_report() (which runs compute_rows() for
		// produces_rows()===false reports), then includes the table partial,
		// which calls columns() on that same instance; and
		// SadAnalytics_Ajax_Handler::send_report_response() re-renders through the SAME
		// partials with the same instance, and rows_html includes the <thead>,
		// so a range change re-evaluates this in the same response.
		//
		// A caller that calls columns() BEFORE compute_rows() finds the flag still
		// false, so it always gets the Adjustments column.
		if ( $this->hide_adjustments ) {
			unset( $cols['unattributed'] );
		}

		return $cols;
	}

	/**
	 * This report computes its rows in PHP (monthly movement), not via the generic
	 * row-per-record SELECT.
	 *
	 * @since 1.1.0
	 * @return bool
	 */
	public function produces_rows() {
		return false;
	}

	/**
	 * Revenue rows are movement aggregates with no per-customer cell, so the
	 * report opts out of the customer drawer the base class now defaults to.
	 *
	 * @since 1.2.30
	 * @return bool
	 */
	public function uses_customer_drawer() {
		return false;
	}

	/**
	 * Range basis is unused (movement is computed monthly across the range).
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function range_basis() {
		return '';
	}

	/**
	 * No filter chips.
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	public function filter_keys() {
		return array();
	}

	/**
	 * No group-by dropdown: rows are inherently one-per-month.
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	public function group_fields() {
		return array();
	}

	/**
	 * Unused (produces_rows() is false) but required by the abstract base.
	 *
	 * @since 1.1.0
	 * @return array<string,string>
	 */
	public function select_expressions() {
		return array( 'id' => '0' );
	}

	/**
	 * Unused (produces_rows() is false) but required by the abstract base.
	 *
	 * @since 1.1.0
	 * @param string $group_dimension Resolved group dimension.
	 * @return string
	 */
	public function from_sql( $group_dimension ) {
		return '';
	}

	/**
	 * Unused (produces_rows() is false) but required by the abstract base.
	 *
	 * @since 1.1.0
	 * @param array  $filters Sanitised filters.
	 * @param string $start   Range start.
	 * @param string $end     Range end.
	 * @return array [ string, array ]
	 */
	public function build_where( array $filters, $start, $end ) {
		return array( '', array() );
	}

	/**
	 * Compute the monthly movement rows for [$start, $end].
	 *
	 * Per month M (all aggregates across all providers):
	 *   - new          = SUM(start_amount) of subs started in M that are NOT
	 *                    reactivations. Not monthly_amount: start_amount is the
	 *                    amount at start, and the Q1 comment in the body
	 *                    adjudicates how it is reconstructed and why.
	 *   - reactivation = SUM(start_amount) of subs started in M whose customer had
	 *                    FULLY lapsed. BOTH conditions are required: a prior
	 *                    cancellation AND no other subscription of that customer
	 *                    still active at this sub's start. Adjudicated at Q1.
	 *   - churn        = SUM(monthly_amount) of subs cancelled in M.
	 *   - expansion / contraction = folded from Q4's value-change events. Not
	 *                    zero, and not best-effort in the sense this block once
	 *                    claimed: it is FORWARD-ONLY, because only events
	 *                    carrying from_amount/to_amount are attributable and the
	 *                    residual lands in `unattributed`. Adjudicated at Q4.
	 *   - net new      = new + reactivation + expansion - contraction - churn.
	 *   - ending MRR   = the stored MRR of the month (ending_mrr_map()), else the
	 *                    month before it plus net new. Whatever the two disagree by
	 *                    is the month's `unattributed`, so every row adds up.
	 *   - one-off      = SUM(signed amount) of SUCCEEDED non-subscription
	 *                    payments in M. Adjudicated at Q3.
	 *
	 * All money amounts are converted to the site's majority currency before summing.
	 * Subscriptions / payments with an unrecognised currency are excluded and surfaced
	 * via $this->last_excluded so excluded_note() can display a warning. Also sets
	 * $this->hide_adjustments, read back by columns(), so an all-zero Adjustments
	 * column is hidden on screen.
	 *
	 * @since 1.1.0
	 * @since 1.2.8 Converts all movement buckets to majority currency.
	 * @since 1.2.31 Sets $hide_adjustments when every visible row's residual is zero.
	 * @since 1.2.34 Each query's statement and each row fold are private seams;
	 *               the four get_results() calls stay here, which is what keeps
	 *               this method's own `global $wpdb;` live.
	 * @since 1.3.2  Q1 and Q4 run in their own seams, fetch_new_reactivation_rows()
	 *               and fetch_value_change_rows(), so their SQL sits inside
	 *               prepare(); Q2 and Q3 still run here.
	 * @since 1.3.5  Past months end on the Dashboard chart's figure, a range that starts
	 *               inside a month opens on that day, and "All time" has rows: from the
	 *               first month with any data, MAX_MONTHS at most.
	 * @param array  $filters Sanitised filters (unused in v1).
	 * @param string $start   Range start 'Y-m-d'.
	 * @param string $end     Range end 'Y-m-d'.
	 * @param string $group   Resolved group dimension (unused).
	 * @return array<int,array<string,mixed>>
	 */
	public function compute_rows( array $filters, $start, $end, $group ) {
		global $wpdb;

		$all_time = SadAnalytics_Report_Range::starts_at_floor( $start );
		$months   = $this->enumerate_months( $start, $end );
		if ( empty( $months ) ) {
			return array();
		}
		$start = max( $start, $months[0] . '-01' ); // Later when MAX_MONTHS cut the range.

		$subs       = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$pays       = SadAnalytics_DB_Helper::table( 'payments' );
		$events_tbl = SadAnalytics_DB_Helper::table( 'subscription_events' );
		$s_lo       = $start . ' 00:00:00';
		$s_hi       = $end . ' 23:59:59';

		$converter = new SadAnalytics_Currency_Converter( sadanalytics_get_majority_currency() );
		$majority  = $converter->majority();

		// Q1 — new + reactivation by start month, grouped by currency for conversion.
		// The New/Reactivation amount is the subscription's amount AT START, not its
		// current monthly_amount: the start_amount COALESCE reconstructs it from the
		// earliest amount-change event's from_amount (falling back to monthly_amount
		// when the sub never changed price, and mirroring
		// SadAnalytics_Metrics_Calculator::amount_at_month()), so a later upgrade is booked
		// ONCE as expansion in Q4, never double-counted here.
		// Reactivation requires the customer to have FULLY lapsed: a prior cancellation
		// AND no other subscription still active at this sub's start (x.has_overlap = 0).
		// A customer who merely cancels one subscription while keeping another active
		// is NOT reactivating; that new sub is New.
		$new_react = array();
		$rows1     = self::fetch_new_reactivation_rows( $events_tbl, $subs, $s_lo, $s_hi );
		$new_react = self::fold_new_reactivation( $new_react, $rows1, $converter );

		// Q2 — churn by cancel month, grouped by currency for conversion.
		$churn = array();
		$rows2 = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT DATE_FORMAT(cancelled_at, '%%Y-%%m') AS ym, currency AS cur, SUM(monthly_amount) AS churn
			FROM %i WHERE cancelled_at BETWEEN %s AND %s GROUP BY ym, currency",
			$subs,
			$s_lo,
			$s_hi
		), ARRAY_A );
		$churn = self::fold_churn_by_month( $churn, $rows2, $converter );

		// Q3 — one-off cash by payment month (signed for refunds), grouped by
		// currency. Restricted to succeeded payments only -- without this,
		// a declined ('failed') one-off charge counted as cash collected,
		// disagreeing with SadAnalytics_Dashboard_Flow's Q2 cash query (which already
		// carries this same restriction). Mirrors Q2's `status = %s` filter
		// exactly so the two surfaces cannot disagree on which payments are
		// cash (@since 1.2.33).
		$oneoff = array();
		// Unqualified column names: Q3 runs against the payments table with no alias, so
		// a qualified literal (e.g. 'p.refunded_amount' or 'p.status') would
		// reference a nonexistent alias and silently zero every month (@since 1.2.33).
		$signed = SadAnalytics_Payment_Status::signed_amount_sql( 'amount', 'refunded_amount' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $signed is SadAnalytics_Payment_Status::signed_amount_sql() over fixed column names, the shared refund-netting rule, kept as one definition.
		$rows3 = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT DATE_FORMAT(payment_date, '%%Y-%%m') AS ym, currency AS cur, SUM({$signed}) AS one_off
			FROM %i WHERE is_subscription_payment = 0 AND status = %s AND payment_date BETWEEN %s AND %s GROUP BY ym, currency",
			$pays,
			SadAnalytics_Payment_Status::SUCCEEDED,
			$s_lo,
			$s_hi
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$oneoff = self::fold_oneoff_by_month( $oneoff, $rows3, $converter );

		// Q4 — expansion / contraction by plan-change month. Forward-only: only
		// plan_changed / amount_changed events written since the from_amount/to_amount
		// enhancement carry amounts; older events are absent and fall into `unattributed`.
		// Currency comes from the parent subscription via a LEFT JOIN (subscription_events
		// has no currency column); empty cur (orphaned event) treats stored amounts as
		// already-majority (pre-change fallback).
		$rows4     = self::fetch_value_change_rows( $events_tbl, $subs, $s_lo, $s_hi );
		$converted = self::convert_value_change_rows( $rows4, $converter );
		$ec_map = self::expansion_contraction_map( $converted );

		$ending_map = $this->ending_mrr_map( $end );
		$movements  = array();
		foreach ( $months as $ym ) {
			$movements[ $ym ] = self::month_movement( $ym, $new_react, $ec_map, $churn );
		}

		// The MRR that already existed when the window opened, so that it is not booked
		// into the first month as a change.
		$opening = $this->opening_balance( $start, $ending_map, $movements[ $months[0] ]['net_new'], $converter );

		$rows = array();
		if ( $opening > 0 ) {
			$open_row             = self::opening_row( $opening );
			$open_row['currency'] = $majority;
			$rows[]               = $open_row;
		} elseif ( $all_time ) {
			$months = self::from_first_data( $months, $new_react + $churn + $oneoff + $ec_map + array_filter( $ending_map ) );
		}
		$prev_ending = $opening;
		foreach ( $months as $ym ) {
			$net         = $movements[ $ym ]['net_new'];
			$ending      = $ending_map[ $ym ] ?? ( $prev_ending + $net );
			$unattr      = self::unattributed( $ending, $prev_ending, $net );
			$prev_ending = $ending;

			$rows[] = array_merge(
				array( 'month' => date_i18n( 'F Y', strtotime( $ym . '-01 00:00:00 UTC' ) ) ),
				$movements[ $ym ],
				array(
					'ending_mrr'   => $ending,
					'unattributed' => $unattr,
					'one_off'      => $oneoff[ $ym ] ?? 0,
					'currency'     => $majority,
				)
			);
		}

		$this->last_excluded = $converter->excluded_currencies();

		$this->hide_adjustments_when_all_zero( $rows );

		return $rows;
	}

	/**
	 * One month's movement columns.
	 *
	 * @since 1.3.5 Out of compute_rows()'s loop.
	 * @param string $ym        Month 'Y-m'.
	 * @param array  $new_react fold_new_reactivation() output.
	 * @param array  $ec_map    expansion_contraction_map() output.
	 * @param array  $churn     fold_churn_by_month() output.
	 * @return array<string,int> Cents by column key, net_new last.
	 */
	private static function month_movement( $ym, array $new_react, array $ec_map, array $churn ): array {
		$new   = $new_react[ $ym ]['new'] ?? 0;
		$react = $new_react[ $ym ]['react'] ?? 0;
		$exp   = $ec_map[ $ym ]['expansion'] ?? 0;
		$con   = $ec_map[ $ym ]['contraction'] ?? 0;
		$chn   = $churn[ $ym ] ?? 0;
		return array(
			'new_mrr'      => $new,
			'reactivation' => $react,
			'expansion'    => $exp,
			'contraction'  => $con,
			'churn'        => $chn,
			'net_new'      => self::net_new( $new, $react, $exp, $con, $chn ),
		);
	}

	/**
	 * The months from the first one with any data; none when there is no data.
	 *
	 * @since 1.3.5
	 * @param string[] $months Ordered 'Y-m' months.
	 * @param array    $data   Anything keyed by the 'Y-m' months that have data, other months too.
	 * @return string[]
	 */
	private static function from_first_data( array $months, array $data ): array {
		foreach ( $months as $i => $ym ) {
			if ( isset( $data[ $ym ] ) ) {
				return array_slice( $months, $i );
			}
		}
		return array();
	}

	/**
	 * Q1: new and reactivation MRR by start month, per currency.
	 *
	 * The reactivation and start_amount rules are adjudicated at the Q1 comment in
	 * compute_rows(); they are not restated here.
	 *
	 * The two shared rules, has_active_overlap_sql() and prior_cancellation_sql(),
	 * are also SadAnalytics_Report_Reactivation::from_sql()'s, so the two reports
	 * classify a win-back alike; they stay interpolated, written once. Neither
	 * carries a `%` (Test_SQL_Seams_Reports pins it), so the placeholders after
	 * them keep their positions.
	 *
	 * @since 1.2.34 As new_reactivation_sql(), which returned this statement for
	 *               compute_rows() to run.
	 * @since 1.3.2  Runs the statement itself, so its SQL sits inside prepare(): the
	 *               two tables and the value-change event types are placeholders.
	 * @since 1.3.5  Of two price changes in one second, the first stored is the first.
	 * @param string $events_tbl Subscription-events table name.
	 * @param string $subs       Subscriptions table name.
	 * @param string $s_lo       Range start, 'Y-m-d H:i:s'.
	 * @param string $s_hi       Range end, 'Y-m-d H:i:s'.
	 * @return array|null The rows; get_results() can return null.
	 */
	private static function fetch_new_reactivation_rows( $events_tbl, $subs, $s_lo, $s_hi ) {
		global $wpdb;
		$overlap      = self::has_active_overlap_sql( $subs, 's' );
		$prior_cancel = self::prior_cancellation_sql( $subs );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $overlap and $prior_cancel are has_active_overlap_sql() and prior_cancellation_sql(), the shared reactivation rules (also the Reactivation report's), kept as one definition; the tables, the value-change event types and the range are $wpdb->prepare() placeholders.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT DATE_FORMAT(x.started_at, '%%Y-%%m') AS ym, x.cur AS cur,
			SUM(CASE WHEN x.min_cancel IS NOT NULL AND x.min_cancel < x.started_at AND x.has_overlap = 0 THEN x.start_amount ELSE 0 END) AS reactivation,
			SUM(CASE WHEN x.min_cancel IS NULL OR x.min_cancel >= x.started_at OR x.has_overlap = 1 THEN x.start_amount ELSE 0 END) AS new_mrr
			FROM (
				SELECT s.started_at AS started_at, s.currency AS cur, prior.min_cancel AS min_cancel,
					( SELECT EXISTS ( {$overlap} ) ) AS has_overlap,
					COALESCE(
						( SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.from_amount')) AS SIGNED)
						  FROM %i e
						  WHERE e.subscription_id = s.id
						    AND e.event_type IN (" . implode( ',', array_fill( 0, count( SadAnalytics_Event_Type::VALUE_CHANGE_TYPES ), '%s' ) ) . ")
						    AND JSON_EXTRACT(e.metadata, '$.from_amount') IS NOT NULL
						  ORDER BY e.occurred_at ASC, e.id ASC LIMIT 1 ),
						s.monthly_amount
					) AS start_amount
				FROM %i s
				LEFT JOIN ( {$prior_cancel} ) prior
					ON prior.customer_id = s.customer_id
				WHERE s.started_at BETWEEN %s AND %s
			) x
			GROUP BY ym, x.cur",
				array_merge( array( $events_tbl ), SadAnalytics_Event_Type::VALUE_CHANGE_TYPES, array( $subs, $s_lo, $s_hi ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $rows;
	}

	/**
	 * Fold Q1's rows into per-month new / reactivation totals, converting each
	 * currency to majority.
	 *
	 * An unconvertible currency is RECORDED and its amounts skipped, rather
	 * than being summed at face value -- excluded_note() surfaces it.
	 *
	 * @since 1.2.34
	 * @param array                  $new_react Accumulator, keyed 'YYYY-MM'.
	 * @param array|null             $rows1     Q1 result rows; get_results() can
	 *                                          return null, which the body casts.
	 * @param SadAnalytics_Currency_Converter $converter Majority-currency converter.
	 * @return array The accumulator.
	 */
	private static function fold_new_reactivation( array $new_react, $rows1, SadAnalytics_Currency_Converter $converter ): array {
		foreach ( (array) $rows1 as $r ) {
			$ym  = (string) $r['ym'];
			$cur = (string) $r['cur'];
			if ( ! isset( $new_react[ $ym ] ) ) {
				$new_react[ $ym ] = array( 'new' => 0, 'react' => 0 );
			}
			if ( $converter->has_rate( $cur ) ) {
				$new_react[ $ym ]['new']   += (int) $converter->to_majority( (int) $r['new_mrr'], $cur );
				$new_react[ $ym ]['react'] += (int) $converter->to_majority( (int) $r['reactivation'], $cur );
			} else {
				// Record the unconvertible currency once; real amounts are skipped.
				$converter->record_excluded( $cur );
			}
		}

		return $new_react;
	}

	/**
	 * Fold Q2's rows into per-month churned MRR, converting to majority.
	 *
	 * @since 1.2.34
	 * @param array                  $churn     Accumulator, keyed 'YYYY-MM'.
	 * @param array|null             $rows2     Q2 result rows; get_results() can
	 *                                          return null, which the body casts.
	 * @param SadAnalytics_Currency_Converter $converter Majority-currency converter.
	 * @return array The accumulator.
	 */
	private static function fold_churn_by_month( array $churn, $rows2, SadAnalytics_Currency_Converter $converter ): array {
		foreach ( (array) $rows2 as $r ) {
			$ym   = (string) $r['ym'];
			$cur  = (string) $r['cur'];
			$conv = $converter->to_majority( (int) $r['churn'], $cur );
			if ( null !== $conv ) {
				$churn[ $ym ] = ( isset( $churn[ $ym ] ) ? $churn[ $ym ] : 0 ) + $conv;
			}
		}

		return $churn;
	}

	/**
	 * Fold Q3's rows into per-month one-off cash, converting to majority.
	 *
	 * @since 1.2.34
	 * @param array                  $oneoff    Accumulator, keyed 'YYYY-MM'.
	 * @param array|null             $rows3     Q3 result rows; get_results() can
	 *                                          return null, which the body casts.
	 * @param SadAnalytics_Currency_Converter $converter Majority-currency converter.
	 * @return array The accumulator.
	 */
	private static function fold_oneoff_by_month( array $oneoff, $rows3, SadAnalytics_Currency_Converter $converter ): array {
		foreach ( (array) $rows3 as $r ) {
			$ym   = (string) $r['ym'];
			$cur  = (string) $r['cur'];
			$conv = $converter->to_majority( (int) $r['one_off'], $cur );
			if ( null !== $conv ) {
				$oneoff[ $ym ] = ( isset( $oneoff[ $ym ] ) ? $oneoff[ $ym ] : 0 ) + $conv;
			}
		}

		return $oneoff;
	}

	/**
	 * Q4: the value-change events in the range, with their from/to amounts.
	 *
	 * The LEFT JOIN and the orphaned-event rule are adjudicated at the Q4 comment
	 * in compute_rows(); they are not restated here.
	 *
	 * @since 1.2.34 As expansion_contraction_sql(), which returned this statement
	 *               for compute_rows() to run.
	 * @since 1.3.2  Runs the statement itself, so its SQL sits inside prepare(): the
	 *               two tables and the value-change event types are placeholders.
	 * @param string $events_tbl Subscription-events table name.
	 * @param string $subs       Subscriptions table name.
	 * @param string $s_lo       Range start, 'Y-m-d H:i:s'.
	 * @param string $s_hi       Range end, 'Y-m-d H:i:s'.
	 * @return array|null The rows; get_results() can return null.
	 */
	private static function fetch_value_change_rows( $events_tbl, $subs, $s_lo, $s_hi ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE_FORMAT(e.occurred_at, '%%Y-%%m') AS ym,
			COALESCE(s2.currency, '') AS cur,
			CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.from_amount')) AS SIGNED) AS from_amount,
			CAST(JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.to_amount')) AS SIGNED) AS to_amount
			FROM %i e
			LEFT JOIN %i s2 ON s2.id = e.subscription_id
			WHERE e.event_type IN (" . implode( ',', array_fill( 0, count( SadAnalytics_Event_Type::VALUE_CHANGE_TYPES ), '%s' ) ) . ")
			  AND e.occurred_at BETWEEN %s AND %s
			  AND JSON_EXTRACT(e.metadata, '$.to_amount') IS NOT NULL",
				array_merge( array( $events_tbl, $subs ), SadAnalytics_Event_Type::VALUE_CHANGE_TYPES, array( $s_lo, $s_hi ) )
			),
			ARRAY_A
		);
	}

	/**
	 * Convert Q4's from/to amounts to majority currency, row by row.
	 *
	 * Three outcomes per row and they are not interchangeable: an empty currency
	 * is an orphaned event whose stored amounts are already majority and passes
	 * through; an unconvertible currency is recorded once and the row DROPPED;
	 * everything else converts.
	 *
	 * @since 1.2.34
	 * @param array|null             $rows4     Q4 result rows; get_results() can
	 *                                          return null, which the body casts.
	 * @param SadAnalytics_Currency_Converter $converter Majority-currency converter.
	 * @return array Rows of ym / from_amount / to_amount in majority currency.
	 */
	private static function convert_value_change_rows( $rows4, SadAnalytics_Currency_Converter $converter ): array {
		$converted = array();
		foreach ( (array) $rows4 as $r ) {
			$cur = (string) $r['cur'];
			if ( '' === $cur ) {
				// Orphaned event (no linked sub) — treat stored amounts as majority.
				$converted[] = array(
					'ym'          => (string) $r['ym'],
					'from_amount' => (int) $r['from_amount'],
					'to_amount'   => (int) $r['to_amount'],
				);
				continue;
			}
			if ( ! $converter->has_rate( $cur ) ) {
				// Record the unconvertible currency once; skip this event row.
				$converter->record_excluded( $cur );
				continue;
			}
			$converted[] = array(
				'ym'          => (string) $r['ym'],
				'from_amount' => (int) $converter->to_majority( (int) $r['from_amount'], $cur ),
				'to_amount'   => (int) $converter->to_majority( (int) $r['to_amount'], $cur ),
			);
		}

		return $converted;
	}

	/**
	 * Decide whether the Adjustments column is hidden on screen.
	 *
	 * Presentation only. When the flag takes effect is stated where columns()
	 * reads it; it is not restated here.
	 *
	 * @since 1.2.34
	 * @param array $rows The computed rows.
	 * @return void
	 */
	private function hide_adjustments_when_all_zero( array $rows ): void {
		// Presentation only: an all-zero residual column is pure noise. The
		// opening-balance row is excluded from the test -- it carries null
		// movement columns by construction, not a computed zero.
		$this->hide_adjustments = true;
		foreach ( $rows as $sadanalytics_row ) {
			if ( ! array_key_exists( 'unattributed', $sadanalytics_row ) || null === $sadanalytics_row['unattributed'] ) {
				continue;
			}
			if ( 0 !== (int) $sadanalytics_row['unattributed'] ) {
				$this->hide_adjustments = false;
				break;
			}
		}
	}

	/**
	 * Summary KPI cards: range totals + latest ending MRR. Sums compute_rows()
	 * output so the strip can never drift from the table.
	 *
	 * $rows lets a caller that already ran compute_rows() (e.g.
	 * SadAnalytics_Ajax_Handler::query_report(), which needs the same rows for the rows
	 * payload) pass them straight in, so the monthly movement engine runs once
	 * per render instead of twice. When omitted, compute_rows() still runs
	 * internally so every other caller is unaffected.
	 *
	 * @since 1.1.0
	 * @since 1.2.15 Accepts optional pre-computed $rows (B4.1).
	 * @param array      $filters Sanitised filters.
	 * @param string     $start   Range start 'Y-m-d'.
	 * @param string     $end     Range end 'Y-m-d'.
	 * @param array|null $rows    Pre-computed compute_rows() output, or null to compute it here.
	 * @return array<int,array>
	 */
	public function summary( array $filters, $start, $end, ?array $rows = null ) {
		if ( null === $rows ) {
			$rows = $this->compute_rows( $filters, $start, $end, '' );
		}
		$cur = sadanalytics_get_majority_currency();

		$net    = 0;
		$chn    = 0;
		$one    = 0;
		$ending = 0;
		foreach ( $rows as $r ) {
			$net    += (int) $r['net_new'];
			$chn    += (int) $r['churn'];
			$one    += (int) $r['one_off'];
			$ending  = (int) $r['ending_mrr'];
		}

		return array(
			array( 'label' => __( 'Net new MRR', 'sad-subscription-analytics' ), 'tip' => 'net-new-mrr', 'value' => sadanalytics_format_currency( $net, $cur ) ),
			array( 'label' => __( 'Churned MRR', 'sad-subscription-analytics' ), 'tip' => 'churned-mrr', 'value' => sadanalytics_format_currency( $chn, $cur ) ),
			array( 'label' => __( 'One-off revenue', 'sad-subscription-analytics' ), 'tip' => 'one-off-revenue', 'value' => sadanalytics_format_currency( $one, $cur ) ),
			array( 'label' => __( 'Ending MRR', 'sad-subscription-analytics' ), 'tip' => 'ending-mrr', 'value' => sadanalytics_format_currency( $ending, $cur ) ),
		);
	}

	/**
	 * The MRR the window opens with, in line with the stored figures where there are any.
	 *
	 * From the first of a month it is the month before's Ending MRR. From inside a month
	 * it is that month's Ending MRR less its movements, so what happened earlier in the
	 * month is not booked as an adjustment. With no stored figure it is opening_mrr(),
	 * which runs either way because it also notes the currencies that have no rate.
	 *
	 * @since 1.3.5
	 * @param string                          $start      Window start 'Y-m-d'.
	 * @param array<string,int>               $ending_map ending_mrr_map() output.
	 * @param int                             $net        Net new MRR of the first month.
	 * @param SadAnalytics_Currency_Converter $converter  Shared converter instance.
	 * @return int Cents (>= 0) in majority currency.
	 */
	private function opening_balance( $start, array $ending_map, $net, SadAnalytics_Currency_Converter $converter ): int {
		$counted = $this->opening_mrr( $start, $converter );
		$month   = substr( $start, 0, 7 );
		if ( $month . '-01' === $start ) {
			return $ending_map[ gmdate( 'Y-m', strtotime( $start . ' -1 month UTC' ) ) ] ?? $counted;
		}
		// New counts a trial that has not paid and Ending MRR does not, so the
		// difference can be below zero.
		return isset( $ending_map[ $month ] ) ? max( 0, $ending_map[ $month ] - $net ) : $counted;
	}

	/**
	 * MRR (cents) carried into the window, converted to majority currency.
	 *
	 * SUM(monthly_amount) per currency of subscriptions that started before the
	 * window and were not cancelled before it. Each currency group is
	 * converted to majority via $converter; unrated currencies are excluded
	 * (recorded in the converter's excluded tally).
	 *
	 * The date predicate alone already proves a row was IN the base at the anchor
	 * for any row cancelled on or after it (that is what "not cancelled before
	 * it" means); {$contributing} tests the row's CURRENT status, which for such
	 * a row has since moved to 'cancelled' and would wrongly drop it. So the
	 * status test is applied ONLY to never-cancelled rows (cancelled_at IS
	 * NULL); a row whose cancelled_at is on/after the anchor is admitted by date
	 * activity alone, matching the churn this same window later books against
	 * it (review-implementation Task 12, Fix 1).
	 *
	 * @since 1.1.0
	 * @since 1.2.8 Accepts converter to convert per-currency groups to majority.
	 * @since 1.2.27 Carries in paid-trialing subs via mrr_contributing_sql(), anchored at window start.
	 * @since 1.2.33 Status test scoped to never-cancelled rows; a row cancelled on/after
	 *               the anchor is admitted by date activity alone, not its current status.
	 * @since 1.3.5  Anchored at the day the window starts, not the first of that month.
	 * @param string               $start      Window start 'Y-m-d'.
	 * @param SadAnalytics_Currency_Converter $converter  Shared converter instance.
	 * @return int Cents (>= 0) in majority currency.
	 */
	private function opening_mrr( $start, SadAnalytics_Currency_Converter $converter ) {
		global $wpdb;
		$subs   = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$start .= ' 00:00:00';
		$mrr_in = SadAnalytics_Metrics_Calculator::mrr_statuses_in_sql();
		// A7 + revenue-consistency: opening balance is MRR carried into the window,
		// scoped to the contribution rule (active/past_due, plus trialing whose current
		// period is paid as of the window START). The '%s' anchor inside the fragment is
		// bound TWICE (DATE_SUB + DATE_ADD); with the two outer-WHERE %s that is 4 binds
		// of $start, in SQL order.
		$contributing = SadAnalytics_Metrics_Calculator::mrr_contributing_sql( 's', $mrr_in, '%s' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $contributing is SadAnalytics_Metrics_Calculator::mrr_contributing_sql(), the shared MRR contribution rule, kept as one definition; its grace in days is an (int) cast, and its anchor is two %s the sniff cannot count, bound here as the last two $start.
		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT s.currency AS cur, SUM(s.monthly_amount) AS amt FROM %i s
			WHERE s.started_at < %s AND ( s.cancelled_at IS NULL OR s.cancelled_at >= %s )
			  AND ( s.cancelled_at IS NOT NULL OR {$contributing} )
			GROUP BY s.currency",
			$subs,
			$start,
			$start,
			$start,
			$start
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$total = 0;
		foreach ( (array) $rows as $r ) {
			$conv = $converter->to_majority( (int) $r['amt'], (string) $r['cur'] );
			if ( null !== $conv ) {
				$total += $conv;
			}
		}
		return $total;
	}

	/**
	 * The stored Ending MRR of every month that has one, summed across active providers.
	 *
	 * For a past month, the first of ENDING_MRR_SERIES that has it, so wherever the
	 * Dashboard's MRR chart has a figure it is that one. For the current month, the
	 * headline MRR only. A month with no figure is not an error: compute_rows() then adds
	 * the month's net new to the month before.
	 *
	 * A past month's figure is the MRR at its end, and the headline is today's. So a month
	 * the window ends inside, on a day before today, has none.
	 *
	 * @since 1.1.0
	 * @since 1.3.5 Reads the rebuilt history before the snapshot, and takes the window's
	 *              end instead of its months.
	 * @param string $end Window end 'Y-m-d'.
	 * @return array<string,int> Cents by 'Y-m'.
	 */
	private function ending_mrr_map( $end ) {
		$series  = ( new SadAnalytics_Metrics_Reader() )->get_aggregate_histories( self::ENDING_MRR_SERIES, sadanalytics_get_majority_currency() );
		$current = gmdate( 'Y-m' );
		$map     = array();
		foreach ( self::ENDING_MRR_SERIES as $key ) {
			foreach ( $series[ $key ] as $point ) {
				$ym = substr( $point['period_start'], 0, 7 );
				if ( ! isset( $map[ $ym ] ) && ( $ym !== $current || self::SNAPSHOT_MRR === $key ) ) {
					$map[ $ym ] = $point['value'];
				}
			}
		}
		if ( $end < min( gmdate( 'Y-m-t', strtotime( $end . ' UTC' ) ), gmdate( 'Y-m-d' ) ) ) {
			unset( $map[ substr( $end, 0, 7 ) ] );
		}
		return $map;
	}

	/**
	 * Enumerate the 'Y-m' months spanning [$start, $end] inclusive, the last MAX_MONTHS
	 * of them at most.
	 *
	 * @since 1.1.0
	 * @since 1.3.5 Accepts 1970-01-01, whose timestamp is 0, and drops the first months
	 *              of a range that is too long rather than the last.
	 * @param string $start 'Y-m-d'.
	 * @param string $end   'Y-m-d'.
	 * @return string[]
	 */
	private function enumerate_months( $start, $end ) {
		$out = array();
		$cur = strtotime( substr( (string) $start, 0, 7 ) . '-01 00:00:00 UTC' );
		$lim = strtotime( substr( (string) $end, 0, 7 ) . '-01 00:00:00 UTC' );
		if ( false === $cur || false === $lim ) {
			return $out;
		}
		$cur = max( $cur, strtotime( '-' . ( self::MAX_MONTHS - 1 ) . ' months', $lim ) );
		while ( $cur <= $lim ) {
			$out[] = gmdate( 'Y-m', $cur );
			$cur   = strtotime( '+1 month', $cur );
		}
		return $out;
	}
}
