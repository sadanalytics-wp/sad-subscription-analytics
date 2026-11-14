<?php
/**
 * Conversions report: customers who converted trial->paid, combining the
 * provider-modelled (native trial subscriptions) and WordPress-role populations,
 * deduplicated to one row per customer with a trial-source badge. Range basis is
 * the conversion date (first qualifying paid date). Built on SadAnalytics_Report so it
 * inherits the toolbar, range, pagination, CSV and caching.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Conversions
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Conversions extends SadAnalytics_Report {

	/** @since 1.1.0 @return string */
	public function id() {
		return SadAnalytics_Admin_Pages::SLUG_CONVERSIONS;
	}

	/** @since 1.1.0 @return array */
	public function labels() {
		return array(
			'title'   => __( 'Trial Conversions', 'sad-subscription-analytics' ),
			'caption' => __( 'CUSTOMERS', 'sad-subscription-analytics' ),
			'sub'     => __( 'Customers who converted from a trial to paying, from both provider trials and WordPress trial roles.', 'sad-subscription-analytics' ),
		);
	}

	/** @since 1.1.0 @return array<string,array> */
	public function columns() {
		return array(
			'customer_email'  => array( 'label' => __( 'Customer', 'sad-subscription-analytics' ), 'type' => 'customer' ),
			'trial_source'    => array( 'label' => __( 'Trial source', 'sad-subscription-analytics' ), 'type' => 'trial_source' ),
			'conversion_date' => array( 'label' => __( 'Converted on', 'sad-subscription-analytics' ), 'type' => 'date' ),
			'plan_name'       => array( 'label' => __( 'Plan', 'sad-subscription-analytics' ), 'type' => 'text' ),
			'monthly_amount'  => array( 'label' => __( 'MRR', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'days_to_convert' => array( 'label' => __( 'Days to convert', 'sad-subscription-analytics' ), 'type' => 'int', 'align' => 'right' ),
		);
	}

	/** @since 1.1.0 @return array<string,string> */
	public function select_expressions() {
		$ex = SadAnalytics_CSV_Export::customers_select_expressions();
		// Drop the inherited last-payment correlated subquery: this report does
		// not render that column, so paying for it per row is wasted work.
		unset( $ex['last_payment_date'] );
		$ex['id']              = 'c.id';
		$ex['customer_id']     = 'c.id';
		$ex['trial_source']    = SadAnalytics_Trial_Source::sql_case_expr();
		$ex['conversion_date'] = 'conv.conversion_date';
		$ex['days_to_convert'] = 'GREATEST(0, DATEDIFF(conv.conversion_date, conv.reference_start))';
		return $ex;
	}

	/**
	 * Whitelisted user-sortable columns (Task 23, EXPLAIN-vetted on a realistic
	 * dataset: the conversion population itself is small; the UNION-ALL derived
	 * table is already fully materialized for the SELECT regardless of ORDER BY,
	 * so sorting it adds only a bounded top-N filesort on top of a result that
	 * size, never a new full-table scan). Both entries are pulled from
	 * select_expressions() so the column sorted on can never drift from the
	 * column displayed.
	 *
	 * @since 1.2.30
	 * @since 1.2.33 `monthly_amount` picked up a correlated EXISTS
	 *               (mrr_contributing_sql(), Task 13 Fix 4a) that now lands in
	 *               ORDER BY whenever a user sorts on this column. Re-measured
	 *               against a 150-row seeded dataset (EXPLAIN + query count +
	 *               wall time, unsorted vs. sorted by this column): no
	 *               additional round-trip query, the EXISTS resolves via the
	 *               indexed `subscription_id` key on wp_sadanalytics_payments (type
	 *               `ref`, not a scan), and measured wall time was statistically
	 *               indistinguishable from the unsorted render. Full numbers in
	 *               the Task 13 fix-round report
	 *               (.superpowers/sdd/2026-08-12-review-implementation/task-13-report.md).
	 *               The Task 23 EXPLAIN-vetting above still holds; this is an
	 *               addition to it, not a replacement.
	 * @return array<string,string>
	 */
	public function sortable_columns() {
		$exprs = $this->select_expressions();
		return array(
			'conversion_date' => $exprs['conversion_date'],
			'monthly_amount'  => $exprs['monthly_amount'],
		);
	}

	/**
	 * Derived-table FROM: provider-trial converters UNION ALL WordPress-role
	 * converters, grouped to one row per customer. NOTE: this string carries no
	 * bound placeholders (the framework binds only build_where args). The trial
	 * roles + meta key are code/config-derived and inlined after esc_like/esc_sql.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 reference_start is now paired to the same row as
	 *               MIN(conversion_date) instead of being independently
	 *               MIN()'d, so days_to_convert can no longer mix a
	 *               conversion_date from one UNION arm with a reference_start
	 *               from the other for a customer converting through both.
	 * @param string $group_dimension Unused (grouping is applied by the framework).
	 * @return string
	 */
	public function from_sql( $group_dimension ) {
		global $wpdb;
		$subs      = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$pay       = SadAnalytics_DB_Helper::table( 'payments' );
		$cust      = SadAnalytics_DB_Helper::table( 'customers' );
		$prov      = SadAnalytics_DB_Helper::table( 'providers' );
		$succeeded = SadAnalytics_Payment_Status::SUCCEEDED;
		$native    = SadAnalytics_Subscription_Source::NATIVE;

		$provider_union = "
			SELECT s.customer_id AS customer_id, 1 AS is_provider, 0 AS is_wp,
			       MIN(p.payment_date) AS conversion_date, s.trial_end AS reference_start, s.id AS sub_id
			FROM {$subs} s
			JOIN {$pay} p ON p.subscription_id = s.id AND p.status = '{$succeeded}' AND p.payment_date > s.trial_end
			WHERE s.source = '{$native}' AND s.trial_end IS NOT NULL
			GROUP BY s.id, s.customer_id, s.trial_end";

		$wp_union = $this->wp_union_sql( $cust, $pay, $succeeded );

		$inner = $wp_union ? "{$provider_union}\nUNION ALL\n{$wp_union}" : $provider_union;

		return "FROM (
			SELECT customer_id,
			       MAX(is_provider) AS source_provider,
			       MAX(is_wp)       AS source_wp,
			       MIN(conversion_date) AS conversion_date,
			       -- reference_start is carried from the SAME row that produced
			       -- MIN(conversion_date) above (ordered by conversion_date ASC,
			       -- no other tie-break, so it matches MIN()'s own selection
			       -- exactly) -- NOT an independent MIN(reference_start). A
			       -- customer who converted through BOTH arms has two unrelated
			       -- (conversion_date, reference_start) pairs; independently
			       -- minimizing each column can pair one arm's conversion_date
			       -- with the OTHER arm's reference_start, producing a
			       -- days_to_convert that was never actually observed. Same
			       -- GROUP_CONCAT + SUBSTRING_INDEX technique as sub_id below,
			       -- subject to the same group_concat_max_len note.
			       SUBSTRING_INDEX(GROUP_CONCAT(reference_start ORDER BY conversion_date ASC), ',', 1) AS reference_start,
			       -- Prefer a real subscription id (provider arm) over the WP arm's NULL,
			       -- so a customer who converted via BOTH still shows their plan/MRR even
			       -- when their WordPress conversion date is the earlier one.
			       -- NOTE: GROUP_CONCAT is capped by the server's group_concat_max_len
			       -- (MySQL default 1024 bytes). A customer converting through an
			       -- unusually large number of rows within one GROUP BY could have this
			       -- list silently truncated, dropping the intended lowest sub_id from
			       -- consideration. Not reachable at normal per-customer volumes (one
			       -- arm's rows for a single customer, not the whole table), so this is
			       -- a documented limit rather than a SET SESSION override.
			       CAST(SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(sub_id,0) ORDER BY (sub_id IS NULL) ASC, conversion_date ASC), ',', 1) AS UNSIGNED) AS sub_id
			FROM (
				{$inner}
			) u
			GROUP BY customer_id
		) conv
		JOIN {$cust} c ON c.id = conv.customer_id
		LEFT JOIN {$prov} pr ON pr.id = c.provider_id
		LEFT JOIN {$wpdb->users} u ON u.ID = c.wp_user_id
		LEFT JOIN {$subs} s ON s.id = conv.sub_id";
	}

	/**
	 * WordPress-role converter UNION arm, or '' when no trial role is configured.
	 * Role slugs are re-validated against the eligible role list, then escaped and
	 * inlined (from_sql cannot carry bound args).
	 *
	 * @since 1.1.0
	 * @param string $cust      Customers table.
	 * @param string $pay       Payments table.
	 * @param string $succeeded Succeeded status literal.
	 * @return string
	 */
	private function wp_union_sql( $cust, $pay, $succeeded ) {
		global $wpdb;
		// sadanalytics_get_trial_roles() already returns sanitize_key'd slugs filtered to
		// the eligible role list, so these are safe to inline (still esc_like +
		// esc_sql'd below) — no request input reaches the FROM string.
		$roles = sadanalytics_get_trial_roles();
		if ( empty( $roles ) ) {
			return '';
		}
		$likes = array();
		foreach ( $roles as $slug ) {
			$needle  = esc_sql( $wpdb->esc_like( '"' . $slug . '"' ) );
			$likes[] = "um.meta_value LIKE '%{$needle}%'";
		}
		$role_cond = '( ' . implode( ' OR ', $likes ) . ' )';
		$meta_key  = esc_sql( $wpdb->prefix . 'capabilities' );

		return "
			SELECT c.id AS customer_id, 0 AS is_provider, 1 AS is_wp,
			       MIN(p.payment_date) AS conversion_date, u.user_registered AS reference_start, NULL AS sub_id
			FROM {$wpdb->users} u
			JOIN {$wpdb->usermeta} um ON um.user_id = u.ID AND um.meta_key = '{$meta_key}' AND {$role_cond}
			JOIN {$cust} c ON c.wp_user_id = u.ID
			JOIN {$pay} p ON p.customer_id = c.id AND p.status = '{$succeeded}' AND p.payment_date >= u.user_registered
			GROUP BY c.id, u.user_registered";
	}

	/** @since 1.1.0 @return string */
	public function range_basis() {
		return 'conv.conversion_date';
	}

	/** @since 1.1.0 @return string[] */
	public function filter_keys() {
		return array(
			SadAnalytics_Trial_Source::URL_PARAM,
			SadAnalytics_Admin_Pages::URL_PARAM_PLAN,
		);
	}

	/** @since 1.1.0 @return string[] */
	public function group_fields() {
		return array(
			SadAnalytics_Report_Group::GROUP_TRIAL_SOURCE,
			SadAnalytics_Report_Group::GROUP_PLAN,
			SadAnalytics_Report_Group::GROUP_MONTH,
		);
	}

	/**
	 * WHERE: conversion-date range + trial-source + plan + customer search.
	 *
	 * @since 1.1.0
	 * @param array  $filters Sanitised filters.
	 * @param string $start   'Y-m-d' or ''.
	 * @param string $end     'Y-m-d' or ''.
	 * @return array [ string $clause, array $args ]
	 */
	public function build_where( array $filters, $start, $end ) {
		$where = '';
		$args  = array();

		if ( '' !== (string) $start && '' !== (string) $end ) {
			$where .= "\n\tAND conv.conversion_date BETWEEN %s AND %s";
			$args[] = $start . ' 00:00:00';
			$args[] = $end . ' 23:59:59';
		}

		$src = isset( $filters[ SadAnalytics_Trial_Source::URL_PARAM ] ) ? (string) $filters[ SadAnalytics_Trial_Source::URL_PARAM ] : '';
		if ( SadAnalytics_Trial_Source::PROVIDER === $src ) {
			$where .= "\n\tAND conv.source_provider = 1 AND conv.source_wp = 0";
		} elseif ( SadAnalytics_Trial_Source::WORDPRESS === $src ) {
			$where .= "\n\tAND conv.source_wp = 1 AND conv.source_provider = 0";
		} elseif ( SadAnalytics_Trial_Source::BOTH === $src ) {
			$where .= "\n\tAND conv.source_provider = 1 AND conv.source_wp = 1";
		}

		$plan = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] ) ? (string) $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] : '';
		if ( '' !== $plan ) {
			$where .= "\n\tAND s.plan_name = %s";
			$args[] = $plan;
		}

		$q = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] ) ? trim( (string) $filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] ) : '';
		if ( '' !== $q ) {
			$like   = '%' . $GLOBALS['wpdb']->esc_like( $q ) . '%';
			$where .= "\n\tAND ( c.email LIKE %s OR u.display_name LIKE %s )";
			$args[] = $like;
			$args[] = $like;
		}

		return array( $where, $args );
	}

	/**
	 * Summary strip: the two conversion-rate cards (recomputed cross-provider over
	 * the selected range, matching the dashboard panel) + the in-range count.
	 *
	 * $precomputed_total lets a caller that already ran the base class's
	 * count_in_range() (e.g. SadAnalytics_Ajax_Handler::query_report(), which needs the
	 * same in-range count for the list's own total via needs_total_for_summary())
	 * pass it straight in, so the UNION-ALL derived table in from_sql() is not
	 * materialized a second time for this one card (B4.2). When omitted,
	 * count_in_range() still runs internally so every other caller (unit tests,
	 * a report rendered standalone) is unaffected.
	 *
	 * @since 1.1.0
	 * @since 1.2.16 Accepts optional $precomputed_total (B4.2).
	 * @param array    $filters           Sanitised filters.
	 * @param string   $start             'Y-m-d'.
	 * @param string   $end               'Y-m-d'.
	 * @param mixed    $unused_rows       Unused; positional slot shared with
	 *                                    reports whose summary() takes precomputed rows.
	 * @param int|null $precomputed_total Pre-computed count_in_range() result, or null to compute it here.
	 * @return array<int,array>
	 */
	public function summary( array $filters, $start, $end, $unused_rows = null, $precomputed_total = null ) {
		// Both rate cards are recomputed over the SELECTED range (and the plan
		// filter, where it applies) instead of reading the fixed-window snapshot,
		// so they move with the toolbar like the rest of the page.
		$cards   = array();
		$cards[] = $this->rate_card(
			__( 'Provider trial conversion', 'sad-subscription-analytics' ),
			$this->provider_rate_in_range( $filters, $start, $end ),
			__( 'Native trials that ended in this range and became paying.', 'sad-subscription-analytics' ),
			'conv-provider-rate'
		);
		$cards[] = $this->rate_card(
			__( 'WordPress signup conversion', 'sad-subscription-analytics' ),
			$this->wp_rate_in_range( $start, $end ),
			__( 'Trial-role signups in this range that have converted so far.', 'sad-subscription-analytics' ),
			'conv-wp-rate'
		);
		$in_range = ( null !== $precomputed_total ) ? (int) $precomputed_total : $this->count_in_range( $filters, $start, $end );
		$cards[] = array(
			'label' => __( 'Trial conversions in range', 'sad-subscription-analytics' ),
			'tip'   => 'conversions-range',
			'value' => number_format_i18n( $in_range ),
		);

		return $cards;
	}

	/**
	 * Fold the list's own in-range COUNT into this report's summary card
	 * instead of running a second COUNT against the UNION-ALL derived table
	 * (B4.2). Filters + range are identical to the list's WHERE, and from_sql()
	 * ignores its $group_dimension argument entirely (see its docblock), so
	 * the base class's group-independent count_in_range() is exactly the same
	 * query the list's total-rows COUNT would run.
	 *
	 * @since 1.2.16
	 * @return bool
	 */
	public function needs_total_for_summary() {
		return true;
	}

	/**
	 * Provider trial conversion rate (basis points) over the selected range:
	 * of native subscriptions whose trial ENDED inside [start,end], the share
	 * with at least one succeeded payment after trial_end. Honours the plan
	 * filter. Returns null when there are no trials in the window (insufficient
	 * data). Cross-provider (only native subscriptions carry a trial_end), so it
	 * matches the rest of this page rather than a single provider's snapshot.
	 *
	 * @since 1.1.0
	 * @param array  $filters Sanitised filters.
	 * @param string $start   'Y-m-d' or ''.
	 * @param string $end     'Y-m-d' or ''.
	 * @return int|null
	 */
	private function provider_rate_in_range( array $filters, $start, $end ) {
		if ( '' === (string) $start || '' === (string) $end ) {
			return null;
		}

		$where = 's.trial_end BETWEEN %s AND %s';
		$args  = array( $start . ' 00:00:00', $end . ' 23:59:59' );
		$plan  = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] ) ? (string) $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] : '';
		if ( '' !== $plan ) {
			$where  .= ' AND s.plan_name = %s';
			$args[]  = $plan;
		}

		// Shared counts helper — single source of the trial-conversion definition.
		$counts = SadAnalytics_Metrics_Calculator::trial_conversion_counts( $where, $args );
		return self::counts_to_bps( $counts );
	}

	/**
	 * WordPress signup conversion rate (basis points) over the selected range:
	 * of trial-role WordPress users who REGISTERED inside [start,end], the share
	 * matched to a customer with a succeeded payment after registration. Returns
	 * null when no trial role is configured, the large-site scan is skipped, or
	 * there are no signups in the window. NOTE: recent ranges read low because
	 * new signups have not had time to convert (the dashboard uses a lagged
	 * 30-90 day window for the matured headline rate).
	 *
	 * @since 1.1.0
	 * @param string $start 'Y-m-d' or ''.
	 * @param string $end   'Y-m-d' or ''.
	 * @return int|null
	 */
	private function wp_rate_in_range( $start, $end ) {
		global $wpdb;
		if ( '' === (string) $start || '' === (string) $end ) {
			return null;
		}
		$roles = sadanalytics_get_trial_roles();
		if ( empty( $roles ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$user_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
		if ( SadAnalytics_Metrics_Calculator::should_skip_wp_signup_scan( $user_count ) ) {
			return null;
		}

		list( $role_condition, $like_params ) = sadanalytics_trial_role_like_clause();

		// Shared counts helper — single source of the WP-signup conversion definition.
		$counts = SadAnalytics_Metrics_Calculator::wp_signup_conversion_counts(
			$role_condition,
			'',
			'u.user_registered BETWEEN %s AND %s',
			array_merge( $like_params, array( $start . ' 00:00:00', $end . ' 23:59:59' ) )
		);
		return self::counts_to_bps( $counts );
	}

	/**
	 * Convert a { total, converted } counts pair to a conversion rate in basis
	 * points, or null when the denominator is zero (insufficient data). Single
	 * source of the bps formula shared by both in-range rate methods.
	 *
	 * @since 1.1.0
	 * @param array{total:int,converted:int} $counts Counts from the shared helpers.
	 * @return int|null
	 */
	private static function counts_to_bps( array $counts ): ?int {
		return $counts['total'] > 0 ? (int) round( $counts['converted'] / $counts['total'] * 10000 ) : null;
	}

	/**
	 * Build one rate card { label, value, sub }; '&mdash;' on insufficient data.
	 *
	 * @since 1.1.0
	 * @param string   $label Card label.
	 * @param int|null $bps   Rate in basis points, or null.
	 * @param string   $sub   Caption.
	 * @return array
	 */
	private function rate_card( $label, $bps, $sub, $tip = '' ) {
		$value = sadanalytics_format_bps( $bps, 1 );
		$card  = array( 'label' => $label, 'value' => $value, 'sub' => $sub );
		if ( '' !== $tip ) {
			$card['tip'] = $tip;
		}
		return $card;
	}

	// count_in_range() is inherited from SadAnalytics_Report: build_where() + from_sql()
	// + count_expression() (default COUNT(*)) is exactly the query this report
	// used to define locally, now shared so query_report() can precompute it
	// once and reuse it for the list's own total (B4.2, needs_total_for_summary()).
}
