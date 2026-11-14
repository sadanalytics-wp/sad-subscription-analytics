<?php
/**
 * Reactivation report: one row per win-back subscription — a subscription whose
 * `started_at` falls after the customer's earliest prior cancellation. Range
 * basis is the reactivation (start) date. Built on SadAnalytics_Report so it inherits the
 * toolbar, range, pagination, CSV, caching, and customer drawer.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Reactivation
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Reactivation extends SadAnalytics_Report {

	/** @since 1.1.0 @return string */
	public function id() {
		return SadAnalytics_Admin_Pages::SLUG_REACTIVATIONS;
	}

	/** @since 1.1.0 @return array */
	public function labels() {
		return array(
			'title'   => __( 'Reactivations', 'sad-subscription-analytics' ),
			'caption' => __( 'REVENUE', 'sad-subscription-analytics' ),
			'sub'     => __( 'Customers who came back: a subscription that started after an earlier cancellation. Reactivated MRR is counted separately from new MRR.', 'sad-subscription-analytics' ),
		);
	}

	/** @since 1.1.0 @return array<string,array> */
	public function columns() {
		return array(
			'customer_email'  => array( 'label' => __( 'Customer', 'sad-subscription-analytics' ), 'type' => 'customer' ),
			'plan_name'       => array( 'label' => __( 'Plan', 'sad-subscription-analytics' ), 'type' => 'text' ),
			'reactivated_on'  => array( 'label' => __( 'Reactivated on', 'sad-subscription-analytics' ), 'type' => 'date' ),
			'monthly_amount'  => array( 'label' => __( 'MRR', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'prior_cancelled' => array( 'label' => __( 'Previously cancelled', 'sad-subscription-analytics' ), 'type' => 'date' ),
			'gap_days'        => array( 'label' => __( 'Gap (days)', 'sad-subscription-analytics' ), 'type' => 'int', 'align' => 'right' ),
		);
	}

	/**
	 * Reuse the customer/provider/plan select expressions (alias contract c/s/pr/u),
	 * then override the cursor to the subscription row and add the reactivation columns.
	 *
	 * @since 1.1.0
	 * @return array<string,string>
	 */
	public function select_expressions() {
		$ex = SadAnalytics_CSV_Export::customers_select_expressions();
		unset( $ex['last_payment_date'] ); // not rendered by this report.
		$ex['id']              = 's.id';   // cursor = subscription row.
		$ex['customer_id']     = 'c.id';   // drawer.
		$ex['reactivated_on']  = 's.started_at';
		$ex['prior_cancelled'] = 'prior.min_cancel';
		$ex['currency']        = 's.currency';
		$ex['gap_days']        = 'GREATEST(0, DATEDIFF(s.started_at, prior.min_cancel))';
		return $ex;
	}

	/**
	 * Whitelisted user-sortable columns (Task 23, EXPLAIN-vetted on a realistic
	 * dataset: this report's population is already small -- reactivated_on
	 * reuses the same s.started_at the range/default order already sorts by;
	 * gap_days is a small code-defined DATEDIFF expression, not a correlated
	 * subquery, over the already-small reactivation population). Both entries
	 * are pulled from select_expressions() so sorted-vs-displayed cannot drift.
	 *
	 * @since 1.2.30
	 * @return array<string,string>
	 */
	public function sortable_columns() {
		$exprs = $this->select_expressions();
		return array(
			'reactivated_on' => $exprs['reactivated_on'],
			'gap_days'       => $exprs['gap_days'],
		);
	}

	/**
	 * FROM: subscriptions joined to each customer's earliest prior cancellation;
	 * the reactivation gate requires a prior cancellation before this sub's start
	 * AND no other subscription still active at that start (a customer who kept an
	 * active sub while cancelling an add-on has NOT reactivated). Matches the
	 * SadAnalytics_Report_Revenue Q1 reactivation classification. All providers.
	 *
	 * @since 1.1.0
	 * @since 1.2.31 The earliest-prior-cancellation subquery is now single-sourced
	 *               via SadAnalytics_Report_Revenue::prior_cancellation_sql() instead of an
	 *               inline copy, so this classification cannot drift from Q1's.
	 * @param string $group_dimension Unused (grouping applied by the framework).
	 * @return string
	 */
	public function from_sql( $group_dimension ) {
		global $wpdb;
		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$cust = SadAnalytics_DB_Helper::table( 'customers' );
		$prov = SadAnalytics_DB_Helper::table( 'providers' );

		$overlap      = SadAnalytics_Report_Revenue::has_active_overlap_sql( $subs, 's' );
		$prior_cancel = SadAnalytics_Report_Revenue::prior_cancellation_sql( $subs );

		return "FROM {$subs} s
			JOIN ( {$prior_cancel} ) prior
				ON prior.customer_id = s.customer_id AND prior.min_cancel < s.started_at
				AND NOT EXISTS ( {$overlap} )
			JOIN {$cust} c ON c.id = s.customer_id
			LEFT JOIN {$prov} pr ON pr.id = s.provider_id
			LEFT JOIN {$wpdb->users} u ON u.ID = c.wp_user_id";
	}

	/** @since 1.1.0 @return string */
	public function range_basis() {
		return 's.started_at';
	}

	/** @since 1.1.0 @return string[] */
	public function filter_keys() {
		return array( SadAnalytics_Admin_Pages::URL_PARAM_PLAN );
	}

	/** @since 1.1.0 @return string[] */
	public function group_fields() {
		return array( SadAnalytics_Report_Group::GROUP_PLAN, SadAnalytics_Report_Group::GROUP_MONTH );
	}

	/**
	 * WHERE: reactivation-date range + plan + customer search.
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
			$where .= "\n\tAND s.started_at BETWEEN %s AND %s";
			$args[] = $start . ' 00:00:00';
			$args[] = $end . ' 23:59:59';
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
	 * Summary: reactivations + reactivated MRR in range. Groups by subscription
	 * currency so each currency subtotal can be converted to majority before summing.
	 * Counts are currency-agnostic and accumulated in PHP across the grouped rows.
	 *
	 * @since 1.1.0
	 * @since 1.2.8 Groups by s.currency; converts via SadAnalytics_Currency_Converter; sets $this->last_excluded.
	 * @param array  $filters Sanitised filters.
	 * @param string $start   'Y-m-d'.
	 * @param string $end     'Y-m-d'.
	 * @return array<int,array>
	 */
	public function summary( array $filters, $start, $end ) {
		global $wpdb;
		$from                 = $this->from_sql( SadAnalytics_Report_Group::GROUP_NONE );
		$cur                  = sadanalytics_get_majority_currency();
		list( $where, $args ) = $this->build_where( $filters, $start, $end );

		$sql  = "SELECT s.currency AS cur, COUNT(*) AS n, COALESCE(SUM(s.monthly_amount),0) AS mrr {$from} WHERE 1=1 {$where} GROUP BY s.currency";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql interpolates this report's from_sql() and build_where() (values bound as placeholders) and fragments built from class constants.
		$rows = empty( $args ) ? $wpdb->get_results( $sql, ARRAY_A ) : $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		// Accumulate currency-agnostic count in PHP across all currency groups.
		$n = 0;
		foreach ( (array) $rows as $r ) {
			$n += (int) $r['n'];
		}

		// Convert per-currency MRR subtotals to the majority currency.
		$money = $this->convert_summary_rows( (array) $rows, array( 'mrr' ) );

		return array(
			array( 'label' => __( 'Reactivations in range', 'sad-subscription-analytics' ), 'tip' => 'reactivations-count', 'value' => number_format_i18n( $n ) ),
			array( 'label' => __( 'Reactivated MRR in range', 'sad-subscription-analytics' ), 'tip' => 'reactivated-mrr', 'value' => sadanalytics_format_currency( (int) $money['mrr'], $cur ) ),
		);
	}
}
