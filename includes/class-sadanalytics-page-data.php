<?php
/**
 * Page data assembly.
 *
 * Single source of the scope variables that page templates hand to view
 * partials. Extracted from the page templates themselves (review section 8.2,
 * "views instantiate query objects") so that the same assembly serves the
 * first render, the AJAX refresh, and the characterization harness. A partial
 * rendered from a harness-local reconstruction of these variables would pass
 * its golden while production diverged.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.2.33
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the partial scope arrays for each page family.
 *
 * @since 1.2.33
 */
class SadAnalytics_Page_Data {

	/**
	 * The dashboard's first-paint forward window: the preset
	 * admin/views/dashboard-page.php resolves and hands dashboard_flow() for the
	 * Upcoming band. SadAnalytics_Gap_Detector_Renewals counts over the same window, so
	 * the first-sync panel's and the hint's gap checks read the slot that call
	 * already loaded instead of paying their own.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const DASHBOARD_FORWARD_PRESET = SadAnalytics_Report_Range::FWD_NEXT_30;

	/**
	 * Assemble every scope variable the dashboard partials read.
	 *
	 * Array keys are the scope variable names without the leading `$`, so a
	 * caller does `extract()` or reads them individually. Returns the same
	 * empty-but-well-formed shape when no provider is configured, which is
	 * what the page template relied on before extraction.
	 *
	 * @since 1.2.33
	 * @param string $currency Majority currency code.
	 * @return array Scope variables keyed by name.
	 */
	public static function dashboard( $currency ) {
		$currency = (string) $currency;

		$out = array(
			'sadanalytics_dash_snapshot'        => array(),
			'sadanalytics_dash_retention'       => array(),
			'sadanalytics_dash_mrr_split'       => array(),
			'sadanalytics_dash_customers_total' => 0,
			'sadanalytics_billing_periods'      => array(),
			// Default FALSE, and the unconfigured early return below keeps it
			// false: a site with no provider has published nothing. The band
			// never renders on that path anyway (dashboard-page.php gates the
			// whole tier on is_configured), but a default that claimed
			// "published" would be a lie waiting for the first caller that does.
			'sadanalytics_billing_published'    => false,
			'sadanalytics_referral_sources'     => array(),
			'sadanalytics_referral_published'   => false,
			'sadanalytics_mrr_history'          => array(),
			'sadanalytics_cmp_bundle'           => array(
				'current'  => array(),
				'baseline' => array(),
				'series'   => array(),
				'rates'    => array(),
			),
			'sadanalytics_conv_bps'             => null,
			'sadanalytics_conv_meta'            => array(),
			'sadanalytics_prov_conv_bps'        => null,
		);

		if ( ! sadanalytics()->is_configured() ) {
			return $out;
		}

		$reader = new SadAnalytics_Metrics_Reader();

		$bundle                        = $reader->get_dashboard_metric_bundle( $currency );
		$out['sadanalytics_dash_snapshot']      = $bundle['snapshot'];
		$out['sadanalytics_dash_retention']     = $bundle['retention'];
		$out['sadanalytics_dash_mrr_split']     = $bundle['mrr_by_provider'];

		// B1.1: combined trial/WP-signup conversion + customer_count read from
		// stored metrics (published at sync time) instead of recomputed live here.
		$extras                          = $reader->get_combined_dashboard_extras( $currency );
		$out['sadanalytics_dash_customers_total'] = $extras['customer_count'];
		// MRR-by-billing-period pie (splits band): pre-computed at sync time,
		// read here, no extra query. The reader always returns an array.
		// @since 1.2.28
		$out['sadanalytics_billing_periods']      = $extras['billing_periods'];
		// Referral-source breakdown pie (splits band): same shape/no-live-fallback
		// contract as billing_periods above, plus tagged_in_pie / tagged_without_subscription
		// / total_customers for the band's caption. @since 1.2.32
		$out['sadanalytics_referral_sources']     = $extras['referral_sources'];
		// Whether each metric ROW EXISTS, forwarded verbatim. @since 1.2.34. The
		// band needs these to tell "not calculated yet" from "calculated, and
		// empty" -- both arrive above as an empty array, and only one of them
		// means the site has nothing. Do not collapse the two flags into one:
		// the referral key is younger than the billing key, so an upgraded
		// install legitimately has one published and the other not.
		$out['sadanalytics_billing_published']    = $extras['billing_periods_published'];
		$out['sadanalytics_referral_published']   = $extras['referral_sources_published'];

		// Use the point-in-time 12-month reconstruction (populated from the first sync
		// via plan/amount-change events), not the 'mrr' metric which only stores the
		// current month -- otherwise the trend reads "not enough history" until a year
		// of monthly snapshots accumulates.
		$out['sadanalytics_mrr_history'] = $reader->get_aggregate_history( 'mrr_history_12m', $currency );

		// Comparable-periods hero deltas (cached read; 0 warm queries).
		$cmp_basis             = SadAnalytics_Report_Range::CMP_PREVIOUS;
		$cur_month             = gmdate( 'Y-m-01' );
		$base_month            = SadAnalytics_Report_Range::baseline_month( $cmp_basis, $cur_month );
		$out['sadanalytics_cmp_bundle'] = $reader->get_comparison_bundle( $currency, $cur_month, $base_month );

		// Conversion figures come OUT OF THE SAME extras payload — they are not
		// recomputed. Note SadAnalytics_Metrics_Calculator::trial_conversion_bps_combined()
		// is declared `: ?int` and is NOT what this assembly uses; do not
		// substitute it.
		$conv_combined            = $extras['wp_signup_conversion'];
		$out['sadanalytics_conv_bps']      = $conv_combined['rate_bps'];
		$out['sadanalytics_conv_meta']     = $conv_combined['meta'];
		$out['sadanalytics_prov_conv_bps'] = $extras['trial_conversion_bps'];

		return $out;
	}

	/**
	 * Assemble the three dashboard flow-band payloads: "What changed", "Churn
	 * and retention", and "Upcoming payments".
	 *
	 * Extracted from admin/views/dashboard-page.php, which constructed
	 * SadAnalytics_Dashboard_Flow itself -- the last `new` of a query object left in any
	 * view (review section 8.2, phase-5 Task 52). SadAnalytics_Dashboard_Flow is a query
	 * object in the sense that matters: flow(), churn() and upcoming() each query
	 * on a cache miss (its class docblock holds the counts). The one instantiation still in a view,
	 * SadAnalytics_Currency_Converter in report/table-grouped.php, was examined and
	 * deliberately left -- it adds no query (its rate table comes from the
	 * force-autoloaded sadanalytics_exchange_rates option) and it is built once, above
	 * that partial's row loop.
	 *
	 * ⚠ THE WINDOWS ARE ARGUMENTS, NOT RESOLVED HERE, and that is the point.
	 * They are view state: the backward range comes from the viewing user's
	 * SAVED RANGE PREFERENCE via SadAnalytics_Report_Range::default_preset(), and the
	 * forward window and comparison basis are the template's first-paint
	 * defaults, self::DASHBOARD_FORWARD_PRESET and CMP_PREVIOUS. (Not request
	 * parameters -- the dashboard template reads no superglobal; the "Compare
	 * to" toggle re-renders through the AJAX band endpoints, which never reach
	 * this method.) Resolving them here would move that state out of the view,
	 * AND would make the routing below unassertable, since a test could no
	 * longer hand in windows it chose.
	 * That second half is the same reason mrr_chart_series() takes $currency
	 * instead of calling sadanalytics_get_majority_currency() -- assertability; the
	 * view-state half is particular to these windows. See
	 * tests/integration/test-page-data-dashboard-flow-db.php.
	 *
	 * ⚠ $compare REACHES churn() BUT CHANGES NOTHING THERE. churn() accepts it
	 * "for parity with flow()" and its own docblock records that its two queries
	 * are current-window-only and never read it. It is forwarded because that is
	 * byte-for-byte what the template did, but no fixture can distinguish a
	 * forwarded $compare from a dropped one on that call.
	 *
	 * Returns the same empty-but-well-formed shape the template assigned before
	 * the move when no provider is configured, so the band partials render their
	 * empty state instead of fataling -- matching dashboard() above. ⚠ That guard
	 * is unreachable from the sole production caller today, which only enters its
	 * own `if ( $is_configured )` block: it is here for shape-consistency with
	 * dashboard() and cohorts(), and because this is public API a non-page caller
	 * can reach. It costs no query -- by the time any page render arrives,
	 * SadAnalytics_Admin::admin_notices() and SadAnalytics_Admin_Pages::page_context() have both
	 * already resolved is_configured() in the same request.
	 *
	 * @since 1.2.34
	 * @param string $start     Backward range start 'Y-m-d'.
	 * @param string $end       Backward range end 'Y-m-d'.
	 * @param array  $compare   Comparison window {start,end,basis}; empty falls
	 *                          back to flow()'s contiguous previous period.
	 * @param string $fwd_start Forward window start 'Y-m-d'.
	 * @param string $fwd_end   Forward window end 'Y-m-d'.
	 * @return array { sadanalytics_flow: array, sadanalytics_churn: array, sadanalytics_upcoming: array }
	 */
	public static function dashboard_flow( $start, $end, array $compare, $fwd_start, $fwd_end ) {
		$out = array(
			'sadanalytics_flow'     => array(
				'current' => array(),
				'prior'   => array(),
			),
			'sadanalytics_churn'    => array(),
			'sadanalytics_upcoming' => array(),
		);

		if ( ! sadanalytics()->is_configured() ) {
			return $out;
		}

		$engine = new SadAnalytics_Dashboard_Flow();

		$out['sadanalytics_flow']     = $engine->flow( $start, $end, $compare );
		$out['sadanalytics_churn']    = $engine->churn( $start, $end, $compare );
		$out['sadanalytics_upcoming'] = $engine->upcoming( $fwd_start, $fwd_end );

		return $out;
	}

	/**
	 * Assemble the scope variables the cohorts partials read.
	 *
	 * Combined across ALL active providers (matches the Dashboard), not a
	 * single "primary" provider. Returns the same empty-but-well-formed
	 * shape when no provider is configured, which is what the page template
	 * relied on before extraction.
	 *
	 * @since 1.2.33
	 * @param string $currency Majority currency code.
	 * @return array { snapshot: array, sadanalytics_retention_90day: array }
	 */
	public static function cohorts( $currency ) {
		$out = array(
			'snapshot'            => array(),
			'sadanalytics_retention_90day' => array(),
		);

		if ( ! sadanalytics()->is_configured() ) {
			return $out;
		}

		$reader                     = new SadAnalytics_Metrics_Reader();
		$out['snapshot']            = $reader->get_combined_snapshot( (string) $currency );
		$out['sadanalytics_retention_90day'] = $reader->get_combined_retention_90day();

		return $out;
	}

	/**
	 * Run a report query and assemble the scope variables the report partials
	 * read, in one call.
	 *
	 * Convenience wrapper around query_report() + report_scope_from_result()
	 * for a caller that holds only filters and a page number. Neither current
	 * caller uses it directly: the AJAX refresh
	 * (SadAnalytics_Ajax_Handler::send_report_response()) already holds a result, so it
	 * calls report_scope_from_result() on its own to avoid a second query; the
	 * first render (admin/views/report-page.php) also needs the raw result
	 * afterwards (the collapsible branch and pagination read it directly), so
	 * it calls the same two methods separately too. Exercised today by the
	 * seam test in tests/integration/test-page-data-seam-db.php.
	 *
	 * @since 1.2.33
	 * @param SadAnalytics_Report $report  Report engine.
	 * @param array      $filters Collected request filters.
	 * @param int        $page    1-based page number.
	 * @return array Scope variables keyed by name.
	 */
	public static function report( SadAnalytics_Report $report, array $filters, $page ) {
		$result = SadAnalytics_Ajax_Handler::query_report( $report, $filters, (int) $page );

		return self::report_scope_from_result( $report, $result );
	}

	/**
	 * Map an already-computed query_report() result onto the report partial
	 * scope.
	 *
	 * Both the first render and the AJAX refresh call this with the SAME
	 * query_report() result shape, so the two paths cannot drift in what they
	 * hand the partials -- the drift the report framework was designed to
	 * avoid. Separate from report() so the AJAX path, which already holds a
	 * result, does not run the query a second time.
	 *
	 * Deliberately excludes `total` and `collapsible`: both call sites branch
	 * on / read those directly off the raw query_report() result instead of
	 * through this scope (the collapsible check picks which table partial to
	 * include; total also feeds the AJAX JSON response alongside it), so
	 * adding them here would just be unread output.
	 *
	 * @since 1.2.33
	 * @param SadAnalytics_Report $report Report engine.
	 * @param array      $result query_report() return value.
	 * @return array Scope variables keyed by name.
	 */
	public static function report_scope_from_result( SadAnalytics_Report $report, array $result ) {
		return array(
			'sadanalytics_rows'           => isset( $result['rows'] ) ? $result['rows'] : array(),
			'sadanalytics_group'          => isset( $result['group'] ) ? $result['group'] : '',
			'sadanalytics_currency'       => isset( $result['currency'] ) ? $result['currency'] : '',
			'sadanalytics_summary'        => isset( $result['summary'] ) ? $result['summary'] : array(),
			'sadanalytics_all_time_since' => isset( $result['all_time_since'] ) ? (string) $result['all_time_since'] : '',
			'sadanalytics_excluded_note'  => isset( $result['excluded_note'] ) ? (string) $result['excluded_note'] : '',
			'sadanalytics_sort_key'       => isset( $result['sort_key'] ) ? (string) $result['sort_key'] : '',
			'sadanalytics_sort_dir'       => isset( $result['sort_dir'] ) ? (string) $result['sort_dir'] : '',
			'sadanalytics_labels'         => $report->labels(),
		);
	}

	/**
	 * The MRR-trend chart's series: a localized month label and a value in the
	 * currency's MAJOR unit, ready to plot.
	 *
	 * ⚠ THE SCALING IS THE POINT. `wp_sadanalytics_metrics` stores MRR in the smallest
	 * currency unit, and the browser used to divide it by 100 unconditionally
	 * while building the dataset. For a zero-decimal currency (JPY, KRW, ...)
	 * the smallest unit IS the major unit, so the entire trend chart plotted one
	 * hundredth of the real MRR. Scaling here, through sadanalytics_currency_divisor(),
	 * means no JavaScript in this plugin does arithmetic on money at all.
	 *
	 * Lifted out of an inline array_map in admin/views/dashboard-page.php on
	 * purpose: a map inside a view is unreachable by any test, so the only guard
	 * available would have been a text scan. (The scan is not what failed here —
	 * Test_JS_Money_Boundary FOUND this divisor and pinned it as a documented
	 * survivor, and the charter split it into its own task. The seam exists so
	 * the fix is assertable BY VALUE, which a scan can never be.) Taking
	 * $currency as an ARGUMENT rather than calling sadanalytics_get_majority_currency()
	 * here is what makes both currency shapes assertable; see
	 * tests/integration/test-mrr-chart-series-db.php.
	 *
	 * Returns a LIST. The array_map this replaced PRESERVED its input's keys;
	 * building a fresh list re-indexes, which is a real (and deliberate)
	 * difference: wp_json_encode() emits a JS array only for a list, and an
	 * object would make `history.length` undefined and the chart would silently
	 * render its empty state instead of the trend. Benign either way today,
	 * because the sole producer already returns a list.
	 *
	 * @since 1.2.34
	 * @param array  $rows     Rows from SadAnalytics_Metrics_Reader::get_aggregate_history(),
	 *                         each `{ period_start: 'Y-m-d', value: int }`.
	 * @param string $currency ISO 4217 code the values are stored in.
	 * @return array<int,array{label:string,value:float}>
	 */
	public static function mrr_chart_series( array $rows, $currency ) {
		$divisor = sadanalytics_currency_divisor( $currency );

		$out = array();
		foreach ( $rows as $row ) {
			// Midday, not midnight, carried over verbatim from the inline map
			// this replaced.
			//
			// ⚠ IT DOES NOT GUARD WHAT IT LOOKS LIKE IT GUARDS, and an earlier
			// draft of this comment said it did. date_i18n() given a numeric
			// timestamp renders the UTC wall clock and re-reads it in the site
			// timezone, so gmt_offset cancels exactly and can never move the
			// label a month. What midday actually absorbs is a non-UTC PHP
			// DEFAULT timezone reaching strtotime() -- WordPress sets that to
			// UTC, so this is insurance against something else changing it, and
			// there the dangerous direction is a POSITIVE offset, not a
			// negative one -- and midday only absorbs up to +12. Anything above
			// that still shifts, and it is not exotic: Auckland in DST is +13,
			// Chatham +12:45, Kiritimati +14. The offset-proof
			// alternative is appending ' UTC' to the parsed string, which
			// report/range-picker.php does for this same bucket idiom; midday is
			// kept here only because preserving the old behaviour byte for byte
			// is this task's contract.
			//
			// A malformed period_start makes strtotime() return false, and
			// date_i18n( 'M Y', false ) does not error -- it substitutes the
			// CURRENT time, so the point is silently labelled with today's
			// month. Unreachable from the sole producer (a DATE column, cast),
			// and byte-for-byte what the inline map did, but this is public API
			// now and a future caller has no guard.
			$ts    = strtotime( substr( (string) $row['period_start'], 0, 7 ) . '-01 12:00:00' );
			$out[] = array(
				'label' => date_i18n( 'M Y', $ts ),
				// (float) because PHP's `/` returns an INT when the division
				// comes out exact and a FLOAT when it does not, so without the
				// cast this key's TYPE would vary with the data -- 2000 one
				// month, 2500.5 the next. What that buys is PHP-side type
				// stability, which is what lets the tests assertSame( 2000.0 )
				// instead of falling back to a loose compare.
				//
				// ⚠ IT IS INVISIBLE ON THE WIRE. json_encode() serialises the
				// float 2000.0 as `2000`, so the emitted payload is
				// byte-identical with and without the cast, for both divisors.
				// The browser cannot tell; do not reach for this cast to change
				// what the chart receives.
				'value' => (float) ( (int) $row['value'] / $divisor ),
			);
		}
		return $out;
	}
}
