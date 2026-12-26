<?php
/**
 * Dashboard flow band: cached live aggregates for the "What changed", "Churn and
 * retention", and "Renewals coming up" bands (Stage 1.5.1). All numbers combine
 * ALL active sources (no provider filter), so card + manual data are included.
 *
 * Each method is cached via SadAnalytics_Report_Cache (transient keyed by range + the
 * sync-bumped cache version). upcoming() runs 1 query, churn() runs 2, and
 * flow() runs 14 — all on a cache miss; 0 warm. flow()'s 14 are its own 2 plus
 * the full Revenue movement engine's 6, twice (the period, then the comparison
 * window for the New Customers MRR card, since 1.3.0): SadAnalytics_Report_Revenue::
 * compute_rows()'s 4 (started/reactivation, churned, one-off, amount-change
 * events) PLUS opening_mrr() and ending_mrr_map()'s
 * SadAnalytics_Metrics_Reader::get_aggregate_histories().
 * This is a documented dashboard-flow exception to the per-AJAX query budget.
 * The flow + churn bands compute the range AND a comparison window (default:
 * the equal-length previous period; overridable via an optional $compare
 * argument, since 1.2.24) in one pass for delta captions.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 * @since 1.2.33 Query counts corrected from "compute_rows(), 4 queries — 6
 *               queries cold": that total omitted opening_mrr() and
 *               ending_mrr_map()'s aggregate read, so flow() has always cost 8,
 *               not 6. Re-measured by capturing the emitted SQL, and now pinned
 *               with zero slack by
 *               tests/integration/test-band-fragment-ajax-db.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Dashboard_Flow
 *
 * @since 1.1.0
 */
class SadAnalytics_Dashboard_Flow {

	/**
	 * Movement for [$start,$end] plus a comparison window (default: the previous
	 * equal-length period).
	 *
	 * @since 1.1.0
	 * @since 1.2.24 Accepts an optional $compare window ({start,end,basis}) so the
	 *               prior period can be any basis (previous / year-ago / custom),
	 *               not just the contiguous previous_period(). An empty $compare
	 *               is byte-identical to the pre-1.2.24 behavior. The cache key is
	 *               built from the RESOLVED prior window bounds, not 'basis' --
	 *               two callers sharing basis 'previous' (e.g. the legacy
	 *               previous_period() default vs. the partial-period-aware
	 *               comparison_window(CMP_PREVIOUS) default) resolve to different
	 *               prior windows and must not collide on one cache slot.
	 * @since 1.2.33 Dropped `net_new_mrr` from BOTH `current` and `prior` (it
	 *               disagreed with `mv_net_new`, the movement-decomposition
	 *               figure rendered in the same panel; see
	 *               assemble_flow_period()). `current` and `prior` are NOT the
	 *               same shape: only `current` carries the `mv_*` movement
	 *               keys, since the movement decomposition is only computed
	 *               for [$start,$end], never for the comparison window.
	 * @since 1.3.0 `prior` carries `mv_new` too, from a second run of the
	 *              movement engine over the comparison window, so the New
	 *              Customers MRR card can compare. The other `mv_*` keys stay
	 *              current-only. This adds the engine's queries to a cache miss.
	 * @since 1.3.5 `new_customers` and `cash_new` leave out a customer who subscribed
	 *              before the stored history began, unless the window reaches back to
	 *              that subscription; their cash counts as returning.
	 * @param string $start   Range start 'Y-m-d'.
	 * @param string $end     Range end 'Y-m-d'.
	 * @param array  $compare Optional comparison window {start:'Y-m-d', end:'Y-m-d',
	 *                         basis:SadAnalytics_Report_Range::CMP_*}. Empty = the default
	 *                         contiguous previous_period().
	 * @return array {
	 *     @type array $current { new_customers, cancellations_voluntary,
	 *                            cancellations_involuntary, cash_new, cash_returning,
	 *                            cash_total, mv_new, mv_reactivation, mv_expansion,
	 *                            mv_contraction, mv_churn, mv_net_new, mv_unattributed }
	 *     @type array $prior   { new_customers, cancellations_voluntary,
	 *                            cancellations_involuntary, cash_new, cash_returning,
	 *                            cash_total, mv_new } -- NOT the same shape as
	 *                            $current: of the mv_* keys only mv_new, which the
	 *                            New Customers MRR card compares with.
	 * }
	 */
	public function flow( $start, $end, array $compare = array() ) {
		// Resolve the prior window BEFORE the cache read and key the cache on its
		// bounds, not on 'basis' alone: two different callers can both carry
		// basis 'previous' (the legacy contiguous previous_period() default and
		// the partial-period-aware comparison_window(CMP_PREVIOUS) default) yet
		// resolve to DIFFERENT prior windows -- keying on 'basis' would let them
		// collide on one cache slot and silently serve each other's stale prior
		// window. The computed result is unaffected; only the cache identity is.
		$prior = ( isset( $compare['start'], $compare['end'] ) )
			? array( 'start' => $compare['start'], 'end' => $compare['end'] )
			: SadAnalytics_Report_Range::previous_period( $start, $end );
		$key_parts = array( 's' => $start, 'e' => $end, 'ps' => $prior['start'], 'pe' => $prior['end'] );

		$cached = SadAnalytics_Report_Cache::get( 'dash:flow', $key_parts );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$pays = SadAnalytics_DB_Helper::table( 'payments' );

		list( $cur_lo, $cur_hi ) = SadAnalytics_Report_Range::day_bounds( $start, $end );
		list( $pr_lo, $pr_hi )   = SadAnalytics_Report_Range::day_bounds( $prior['start'], $prior['end'] );
		$invol    = $this->involuntary_case();
		$majority = sadanalytics_get_majority_currency();

		// Q1 — cancellation split (voluntary/involuntary count), current + prior
		// in one scan bounded to the union of both windows. All-currency: no
		// currency-filtered revenue SUM survives here (see the 1.2.33 note
		// below), so there is nothing left to restrict to majority currency.
		// @since 1.2.33 Dropped the started/churned MRR SUMs (cur_started_mrr,
		//               cur_churned_mrr, pr_started_mrr, pr_churned_mrr) --
		//               assemble_flow_period() stopped reading them when its
		//               net_new_mrr key was deleted (see that method's
		//               docblock), leaving them computed on every dashboard
		//               load and consumed by nothing. The WHERE prefilter's
		//               s.started_at terms existed only to admit rows those
		//               SUMs needed, so they are dropped too -- the surviving
		//               columns (*_total_cancel, *_invol) only ever test
		//               s.cancelled_at.
		// Arguments in the placeholders' textual order, one group per line (see Q2's note).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$invol} is SadAnalytics_Metrics_Calculator::involuntary_cancellation_sql(), the shared involuntary-cancellation rule, kept as one definition; the table and every value are placeholders.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$r1 = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
			SUM( CASE WHEN s.cancelled_at BETWEEN %s AND %s THEN 1 ELSE 0 END ) AS cur_total_cancel,
			SUM( CASE WHEN s.cancelled_at BETWEEN %s AND %s AND {$invol} THEN 1 ELSE 0 END ) AS cur_invol,
			SUM( CASE WHEN s.cancelled_at BETWEEN %s AND %s THEN 1 ELSE 0 END ) AS pr_total_cancel,
			SUM( CASE WHEN s.cancelled_at BETWEEN %s AND %s AND {$invol} THEN 1 ELSE 0 END ) AS pr_invol
			FROM %i s
			WHERE ( s.cancelled_at BETWEEN %s AND %s ) OR ( s.cancelled_at BETWEEN %s AND %s )",
				$cur_lo, $cur_hi,                  // cur_total_cancel
				$cur_lo, $cur_hi,                  // cur_invol
				$pr_lo, $pr_hi,                    // pr_total_cancel
				$pr_lo, $pr_hi,                    // pr_invol
				$subs,                             // FROM
				$cur_lo, $cur_hi, $pr_lo, $pr_hi   // WHERE cancelled_at prefilter
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Q2 — cash (new vs returning by first *successful*-payment date) + new
		// customers, current + prior in one scan. `p.status = %s` restricts the
		// whole scan to succeeded charges -- without it, a declined ('failed')
		// charge counted as cash collected. The `fp` derived
		// table gets the SAME filter so it means first *successful* payment,
		// not first payment of any status -- otherwise a customer whose first
		// charge declined is classified (new vs returning) by a payment that
		// never actually succeeded.
		// A customer who subscribed before the stored history began is dated by that
		// subscription, because their first stored payment is not their first (@since 1.3.5).
		// Revenue (SUM) expressions filter to majority currency; COUNT DISTINCT is all-currency.
		$signed         = SadAnalytics_Payment_Status::signed_amount_sql( 'p.amount', 'p.refunded_amount' );
		$succeeded      = SadAnalytics_Payment_Status::SUCCEEDED;
		$before_history = SadAnalytics_List_Sql::started_before_history_subquery();
		// Positional, matched to the placeholders below IN TEXTUAL ORDER (not
		// logical grouping) -- $wpdb->prepare() has no named-placeholder form, so
		// a misordered argument silently binds to the wrong column. One
		// trailing comment per SELECT-expression / clause group exists so a
		// future edit can check its insertion point without re-deriving the
		// whole mapping by hand.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$signed} is SadAnalytics_Payment_Status::signed_amount_sql(), the shared net-of-refund amount, and {$before_history} is SadAnalytics_List_Sql::started_before_history_subquery(), the shared rule for who was already a customer, each kept as one definition; the statement's own tables and values are placeholders.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$r2 = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
			SUM( CASE WHEN p.payment_date BETWEEN %s AND %s AND fp.first_dt BETWEEN %s AND %s AND p.currency = %s THEN {$signed} ELSE 0 END ) AS cur_cash_new,
			SUM( CASE WHEN p.payment_date BETWEEN %s AND %s AND ( fp.first_dt < %s OR fp.first_dt IS NULL ) AND p.currency = %s THEN {$signed} ELSE 0 END ) AS cur_cash_ret,
			COUNT( DISTINCT CASE WHEN p.payment_date BETWEEN %s AND %s AND fp.first_dt BETWEEN %s AND %s THEN p.customer_id END ) AS cur_new_cust,
			SUM( CASE WHEN p.payment_date BETWEEN %s AND %s AND fp.first_dt BETWEEN %s AND %s AND p.currency = %s THEN {$signed} ELSE 0 END ) AS pr_cash_new,
			SUM( CASE WHEN p.payment_date BETWEEN %s AND %s AND ( fp.first_dt < %s OR fp.first_dt IS NULL ) AND p.currency = %s THEN {$signed} ELSE 0 END ) AS pr_cash_ret,
			COUNT( DISTINCT CASE WHEN p.payment_date BETWEEN %s AND %s AND fp.first_dt BETWEEN %s AND %s THEN p.customer_id END ) AS pr_new_cust
			FROM %i p
			LEFT JOIN (
				SELECT paid.customer_id, COALESCE( bh.first_start, paid.first_paid ) AS first_dt
				FROM ( SELECT customer_id, MIN(payment_date) AS first_paid FROM %i WHERE status = %s GROUP BY customer_id ) paid
				LEFT JOIN {$before_history} bh ON bh.customer_id = paid.customer_id
			) fp ON fp.customer_id = p.customer_id
			WHERE ( ( p.payment_date BETWEEN %s AND %s ) OR ( p.payment_date BETWEEN %s AND %s ) )
			  AND p.status = %s",
				$cur_lo, $cur_hi, $cur_lo, $cur_hi, $majority,             // cur_cash_new
				$cur_lo, $cur_hi, $cur_lo, $majority,                      // cur_cash_ret
				$cur_lo, $cur_hi, $cur_lo, $cur_hi,                        // cur_new_cust
				$pr_lo, $pr_hi, $pr_lo, $pr_hi, $majority,                 // pr_cash_new
				$pr_lo, $pr_hi, $pr_lo, $majority,                         // pr_cash_ret
				$pr_lo, $pr_hi, $pr_lo, $pr_hi,                            // pr_new_cust
				$pays,                                                     // FROM
				$pays, $succeeded,                                         // fp subquery: first SUCCEEDED payment only
				$cur_lo, $cur_hi, $pr_lo, $pr_hi,                          // WHERE date-range prefilter
				$succeeded                                                 // WHERE p.status: whole scan restricted to succeeded
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$out = array(
			'current' => $this->assemble_flow_period( $r1, $r2, 'cur' ),
			'prior'   => $this->assemble_flow_period( $r1, $r2, 'pr' ),
		);

		// Merge the MRR-movement breakdown (new/reactivation/expansion/contraction/
		// churn/net_new/unattributed) into the current period so the combined
		// "What changed" panel renders both rows from one period-reactive, cached
		// source. Reuses the Revenue report's movement decomposition (DRY).
		$mv = SadAnalytics_Report_Revenue::sum_movement(
			( new SadAnalytics_Report_Revenue() )->compute_rows( array(), $start, $end, '' )
		);
		$out['current']['mv_new']          = (int) $mv['new_mrr'];
		$out['current']['mv_reactivation'] = (int) $mv['reactivation'];
		$out['current']['mv_expansion']    = (int) $mv['expansion'];
		$out['current']['mv_contraction']  = (int) $mv['contraction'];
		$out['current']['mv_churn']        = (int) $mv['churn'];
		$out['current']['mv_net_new']      = (int) $mv['net_new'];
		$out['current']['mv_unattributed'] = (int) $mv['unattributed'];

		// The New Customers MRR card compares with the comparison window, like
		// the other three top cards (1.3.0), so the prior window needs its own
		// new-customer MRR from the same engine. Without it the card compared
		// with 0 and showed every period's new MRR as pure growth.
		$mv_prior = SadAnalytics_Report_Revenue::sum_movement(
			( new SadAnalytics_Report_Revenue() )->compute_rows( array(), $prior['start'], $prior['end'], '' )
		);
		$out['prior']['mv_new'] = (int) $mv_prior['new_mrr'];

		SadAnalytics_Report_Cache::set( 'dash:flow', $key_parts, $out );
		return $out;
	}

	/**
	 * Churn rates for [$start,$end]: voluntary / involuntary subscriber churn and
	 * MRR churn, all over the denominator of subscriptions active at the range
	 * start. Rates are null when the denominator is zero (insufficient data).
	 *
	 * @since 1.1.0
	 * @since 1.2.24 Accepts an optional $compare window for signature parity
	 *               with flow(); churn()'s own queries are current-window-only
	 *               and never read $compare, so its result -- and therefore its
	 *               cache key -- is basis-independent (see the note below).
	 * @since 1.2.33 Q2's cancellation count and churned_mrr are now restricted
	 *               to the same range-start cohort as Q1's denominator
	 *               (started_at <= range start), mirroring
	 *               SadAnalytics_Metrics_Calculator::compute_churn_counts(). A
	 *               subscription that started AND cancelled inside the range
	 *               was previously counted as a cancellation without ever
	 *               being counted in the denominator, letting the rate
	 *               exceed 100% (review-implementation Task 11).
	 * @param string $start   Range start 'Y-m-d'.
	 * @param string $end     Range end 'Y-m-d'.
	 * @param array  $compare Optional comparison window {start,end,basis}; accepted
	 *                         for parity with flow() but intentionally unused --
	 *                         churn()'s result never varies by basis.
	 * @return array { voluntary_rate_bps:?int, involuntary_rate_bps:?int, mrr_churn_bps:?int,
	 *                 denominator:int, cancellations:int }
	 */
	public function churn( $start, $end, array $compare = array() ) {
		// $compare is deliberately NOT folded into the cache key: churn()'s two
		// queries are current-window-only and never read $compare's bounds or
		// basis, so its result is basis-independent. Keying by basis would only
		// force a cache miss (2 wasted queries) every time the flow-band compare
		// basis toggles, for a byte-identical result.
		$cached = SadAnalytics_Report_Cache::get( 'dash:churn', array( 's' => $start, 'e' => $end ) );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );
		list( $lo, $hi ) = SadAnalytics_Report_Range::day_bounds( $start, $end );
		$invol    = $this->involuntary_case();
		$majority = sadanalytics_get_majority_currency();

		// Q1 — denominator: subscriptions active at the range start.
		// COUNT is all-currency; MRR sum filters to majority currency.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$base = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS denom,
				        COALESCE(SUM( CASE WHEN s.currency = %s THEN monthly_amount ELSE 0 END ),0) AS mrr_start
				 FROM %i s
				 WHERE s.started_at <= %s AND ( s.cancelled_at IS NULL OR s.cancelled_at >= %s )",
				$majority,
				$subs,
				$lo,
				$lo
			),
			ARRAY_A
		);
		$denom     = is_array( $base ) ? (int) $base['denom'] : 0;
		$mrr_start = is_array( $base ) ? (int) $base['mrr_start'] : 0;

		// Q2 — cancellations in range, split + churned MRR. Restricted to the
		// same range-start cohort as Q1's denominator (started_at <= $lo):
		// a subscription that starts AND cancels inside the range was never
		// part of that cohort, so counting it here without also counting it
		// in Q1 let the rate exceed 100% (@since 1.2.33).
		// COUNT total/invol are all-currency; churned_mrr filters to majority currency.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$invol} is SadAnalytics_Metrics_Calculator::involuntary_cancellation_sql(), the shared involuntary-cancellation rule, kept as one definition; the table and every value are placeholders.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$canc = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total,
					SUM( CASE WHEN {$invol} THEN 1 ELSE 0 END ) AS invol,
					COALESCE(SUM( CASE WHEN s.currency = %s THEN s.monthly_amount ELSE 0 END ),0) AS churned_mrr
				 FROM %i s
				 WHERE s.cancelled_at BETWEEN %s AND %s
				   AND s.started_at <= %s",
				$majority,
				$subs,
				$lo,
				$hi,
				$lo
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total       = is_array( $canc ) ? (int) $canc['total'] : 0;
		$invol_count = is_array( $canc ) ? (int) $canc['invol'] : 0;
		$vol_count   = max( 0, $total - $invol_count );
		$churned_mrr = is_array( $canc ) ? (int) $canc['churned_mrr'] : 0;

		$out = array(
			'voluntary_rate_bps'   => $denom > 0 ? (int) round( $vol_count / $denom * 10000 ) : null,
			'involuntary_rate_bps' => $denom > 0 ? (int) round( $invol_count / $denom * 10000 ) : null,
			'mrr_churn_bps'        => $mrr_start > 0 ? (int) round( $churned_mrr / $mrr_start * 10000 ) : null,
			'denominator'          => $denom,
			'cancellations'        => $total,
		);
		SadAnalytics_Report_Cache::set( 'dash:churn', array( 's' => $start, 'e' => $end ), $out );
		return $out;
	}

	/**
	 * Upcoming renewal cash + count for a forward window: active renewing
	 * subscriptions (a status in SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES
	 * AND not set to cancel at period end) whose current_period_end falls in
	 * [$fwd_start,$fwd_end]. Combines all sources. The cash sums each charge in
	 * the main currency only, unconverted; the count covers every currency.
	 *
	 * @since 1.1.0
	 * @since 1.3.5 Leaves paused subscriptions out: nothing is collected from them.
	 * @param string $fwd_start Forward window start 'Y-m-d'.
	 * @param string $fwd_end   Forward window end 'Y-m-d'.
	 * @return array { total_cents:int, count:int }
	 */
	public function upcoming( $fwd_start, $fwd_end ) {
		$cached = SadAnalytics_Report_Cache::get( 'dash:upcoming', array( 's' => $fwd_start, 'e' => $fwd_end ) );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$subs            = SadAnalytics_DB_Helper::table( 'subscriptions' );
		list( $lo, $hi ) = SadAnalytics_Report_Range::day_bounds( $fwd_start, $fwd_end );
		$majority        = sadanalytics_get_majority_currency();

		// Revenue sum filters to majority currency; COUNT is all-currency.
		// Sum the actual per-renewal charge (s.amount), not the monthly-normalised
		// figure: equal for monthly plans, and for quarterly/annual plans s.amount
		// is the real cash charged at the renewal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM( CASE WHEN s.currency = %s THEN s.amount ELSE 0 END ),0) AS total_cents,
				        COUNT(*) AS cnt
				 FROM %i s
				 WHERE s.status IN (" . implode( ',', array_fill( 0, count( SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES ), '%s' ) ) . ")
				   AND s.cancel_at_period_end = 0
				   AND s.current_period_end BETWEEN %s AND %s",
				array_merge( array( $majority, $subs ), SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES, array( $lo, $hi ) )
			),
			ARRAY_A
		);

		$out = array(
			'total_cents' => is_array( $row ) ? (int) $row['total_cents'] : 0,
			'count'       => is_array( $row ) ? (int) $row['cnt'] : 0,
		);
		SadAnalytics_Report_Cache::set( 'dash:upcoming', array( 's' => $fwd_start, 'e' => $fwd_end ), $out );
		return $out;
	}

	/**
	 * Assemble one period's flow figures from the two aggregate rows.
	 *
	 * Deliberately does NOT return a "net new MRR" figure. It used to (a
	 * `$started - $churned` majority-currency, current-amount figure), but
	 * that disagreed with flow()'s movement-decomposition `mv_net_new`
	 * (currency-converted, start-of-period amounts) rendered in the same
	 * panel -- two numbers with the same label. `mv_net_new` is the single
	 * surviving figure; see flow()'s @return docblock.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 Dropped the `net_new_mrr` key (see above).
	 * @param array|null $r1     Subscription-movement row.
	 * @param array|null $r2     Cash + new-customer row.
	 * @param string     $prefix 'cur' or 'pr'.
	 * @return array
	 */
	private function assemble_flow_period( $r1, $r2, $prefix ) {
		$total_c  = (int) ( isset( $r1[ "{$prefix}_total_cancel" ] ) ? $r1[ "{$prefix}_total_cancel" ] : 0 );
		$invol    = (int) ( isset( $r1[ "{$prefix}_invol" ] ) ? $r1[ "{$prefix}_invol" ] : 0 );
		$cash_new = (int) ( isset( $r2[ "{$prefix}_cash_new" ] ) ? $r2[ "{$prefix}_cash_new" ] : 0 );
		$cash_ret = (int) ( isset( $r2[ "{$prefix}_cash_ret" ] ) ? $r2[ "{$prefix}_cash_ret" ] : 0 );

		return array(
			'new_customers'             => (int) ( isset( $r2[ "{$prefix}_new_cust" ] ) ? $r2[ "{$prefix}_new_cust" ] : 0 ),
			'cancellations_voluntary'   => max( 0, $total_c - $invol ),
			'cancellations_involuntary' => $invol,
			'cash_new'                  => $cash_new,
			'cash_returning'            => $cash_ret,
			'cash_total'                => $cash_new + $cash_ret,
		);
	}

	/**
	 * Involuntary-cancellation SQL predicate (subscriptions aliased as `s`).
	 * Delegates to the single shared definition so the dashboard churn band can
	 * never drift from the stored churn metric.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	private function involuntary_case() {
		return SadAnalytics_Metrics_Calculator::involuntary_cancellation_sql( 's' );
	}
}
