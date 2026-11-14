<?php
/**
 * Recovery report: failed-payment recovery. One row per invoice that needed a
 * retry (`attempt_count > 1`), with its current outcome (status) and amounts.
 * Range basis is the invoice date. Provider-agnostic: reads the normalized
 * wp_sadanalytics_invoices, so a provider with no retry/dunning data contributes nothing.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Recovery
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Recovery extends SadAnalytics_Report {

	/**
	 * Recovery rate in basis points: recovered / failed * 10000.
	 *
	 * Single source of the formula, reused by the report summary and the
	 * metrics-calculator recovery pass. Returns null when there are no failed
	 * invoices (total <= 0), so callers can render an em-dash placeholder.
	 *
	 * @since 1.1.0
	 * @param int $recovered    Count of recovered (failed-then-paid) invoices.
	 * @param int $total_failed Count of invoices that had a failed attempt.
	 * @return int|null
	 */
	public static function recovery_rate_bps( $recovered, $total_failed ) {
		$total_failed = (int) $total_failed;
		if ( $total_failed <= 0 ) {
			return null;
		}
		return (int) round( (int) $recovered / max( 1, $total_failed ) * 10000 );
	}

	/** @since 1.1.0 @return string */
	public function id() {
		return SadAnalytics_Admin_Pages::SLUG_RECOVERY;
	}

	/** @since 1.1.0 @return array */
	public function labels() {
		return array(
			'title'   => __( 'Payment Recovery', 'sad-subscription-analytics' ),
			'caption' => __( 'REVENUE', 'sad-subscription-analytics' ),
			'sub'     => __( 'Invoices that needed a retry, and whether the payment was recovered. Reflects providers that report retry data.', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Column definitions, in display order.
	 *
	 * @since 1.1.0
	 * @since 1.2.30 customer_email switched from 'text' to the 'customer' cell
	 *               type so it opens the shared customer drawer.
	 * @return array<string,array>
	 */
	public function columns() {
		return array(
			'customer_email'   => array( 'label' => __( 'Customer', 'sad-subscription-analytics' ), 'type' => 'customer' ),
			'provider_invoice' => array( 'label' => __( 'Invoice', 'sad-subscription-analytics' ), 'type' => 'text' ),
			'amount_due'       => array( 'label' => __( 'Amount due', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'amount_paid'      => array( 'label' => __( 'Amount paid', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'attempts'         => array( 'label' => __( 'Attempts', 'sad-subscription-analytics' ), 'type' => 'int', 'align' => 'right' ),
			'status'           => array( 'label' => __( 'Status', 'sad-subscription-analytics' ), 'type' => 'text' ),
			'invoice_date'     => array( 'label' => __( 'Invoice date', 'sad-subscription-analytics' ), 'type' => 'date' ),
		);
	}

	/**
	 * SELECT expression map: row_alias => SQL expression. Includes the 'id' cursor.
	 *
	 * @since 1.1.0
	 * @since 1.2.30 Added customer_id so the customer cell can open the drawer.
	 * @return array<string,string>
	 */
	public function select_expressions() {
		return array(
			'id'               => 'i.id',
			'customer_id'      => 'c.id',
			'customer_email'   => 'c.email',
			'provider_invoice' => 'i.provider_invoice_id',
			'amount_due'       => 'i.amount_due',
			'amount_paid'      => 'i.amount_paid',
			'currency'         => 'i.currency',
			'attempts'         => 'i.attempt_count',
			'status'           => 'i.status',
			'invoice_date'     => 'i.invoice_date',
		);
	}

	/**
	 * Whitelisted user-sortable columns (Task 23, EXPLAIN-vetted on a realistic
	 * dataset: the invoices table is scanned once regardless of sort column and
	 * is small; a bounded top-N filesort with LIMIT 25 is accepted). All entries
	 * are pulled from select_expressions() so sorted-vs-displayed cannot drift.
	 *
	 * @since 1.2.30
	 * @return array<string,string>
	 */
	public function sortable_columns() {
		$exprs = $this->select_expressions();
		return array(
			'invoice_date' => $exprs['invoice_date'],
			'amount_due'   => $exprs['amount_due'],
			'amount_paid'  => $exprs['amount_paid'],
		);
	}

	/**
	 * FROM: invoices joined to their customer (+ provider for the mark). All providers.
	 *
	 * @since 1.1.0
	 * @param string $group_dimension Unused.
	 * @return string
	 */
	public function from_sql( $group_dimension ) {
		$inv  = SadAnalytics_DB_Helper::table( 'invoices' );
		$cust = SadAnalytics_DB_Helper::table( 'customers' );
		$prov = SadAnalytics_DB_Helper::table( 'providers' );
		return "FROM {$inv} i
			JOIN {$cust} c ON c.id = i.customer_id
			LEFT JOIN {$prov} pr ON pr.id = i.provider_id";
	}

	/** @since 1.1.0 @return string */
	public function range_basis() {
		return 'i.invoice_date';
	}

	/** @since 1.1.0 @return string[] */
	public function filter_keys() {
		return array();
	}

	/** @since 1.1.0 @return string[] */
	public function group_fields() {
		return array( SadAnalytics_Report_Group::GROUP_MONTH );
	}

	/**
	 * WHERE: failed-payment population (attempt_count > 1) + invoice-date range
	 * + customer search.
	 *
	 * @since 1.1.0
	 * @param array  $filters Sanitised filters.
	 * @param string $start   'Y-m-d' or ''.
	 * @param string $end     'Y-m-d' or ''.
	 * @return array [ string $clause, array $args ]
	 */
	public function build_where( array $filters, $start, $end ) {
		$where = "\n\tAND i.attempt_count > 1";
		$args  = array();

		if ( '' !== (string) $start && '' !== (string) $end ) {
			$where .= "\n\tAND i.invoice_date BETWEEN %s AND %s";
			$args[] = $start . ' 00:00:00';
			$args[] = $end . ' 23:59:59';
		}

		$q = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] ) ? trim( (string) $filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] ) : '';
		if ( '' !== $q ) {
			$like   = '%' . $GLOBALS['wpdb']->esc_like( $q ) . '%';
			$where .= "\n\tAND c.email LIKE %s";
			$args[] = $like;
		}

		return array( $where, $args );
	}

	/**
	 * Summary: recovery rate, recovered revenue, and amount not yet recovered over the
	 * failed-invoice population in range. Groups by invoice currency so each currency
	 * subtotal can be converted to majority before summing. Counts are accumulated in
	 * PHP across the grouped rows. The 'open' status literal is intentional — no
	 * invoice-status constant exists in this codebase.
	 *
	 * @since 1.1.0
	 * @since 1.2.8 Groups by i.currency; converts via SadAnalytics_Currency_Converter; sets $this->last_excluded.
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

		$sql = "SELECT i.currency AS cur,
			COUNT(*) AS total_cnt,
			SUM(CASE WHEN i.payment_recovered = 1 THEN 1 ELSE 0 END) AS recovered_count,
			COALESCE(SUM(CASE WHEN i.payment_recovered = 1 THEN i.amount_paid ELSE 0 END),0) AS recovered_amount,
			COALESCE(SUM(CASE WHEN i.status = 'open' THEN i.amount_due - i.amount_paid ELSE 0 END),0) AS at_risk
			{$from} WHERE 1=1 {$where} GROUP BY i.currency";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql interpolates this report's from_sql() and build_where() (values bound as placeholders) and fragments built from class constants.
		$rows = empty( $args ) ? $wpdb->get_results( $sql, ARRAY_A ) : $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		// Accumulate currency-agnostic counts in PHP across all currency groups.
		$recovered_count = 0;
		$total_failed    = 0;
		foreach ( (array) $rows as $r ) {
			$recovered_count += (int) $r['recovered_count'];
			$total_failed    += (int) $r['total_cnt'];
		}

		// Convert per-currency money subtotals to the majority currency.
		$money = $this->convert_summary_rows( (array) $rows, array( 'recovered_amount', 'at_risk' ) );

		$rate_bps = self::recovery_rate_bps( $recovered_count, $total_failed );
		$rate_str = sadanalytics_format_bps( $rate_bps, 1 );

		return array(
			array( 'label' => __( 'Recovery rate', 'sad-subscription-analytics' ), 'tip' => 'recovery-rate', 'value' => $rate_str ),
			array( 'label' => __( 'Recovered revenue', 'sad-subscription-analytics' ), 'tip' => 'recovered-revenue', 'value' => sadanalytics_format_currency( (int) $money['recovered_amount'], $cur ) ),
			array( 'label' => __( 'Not yet recovered', 'sad-subscription-analytics' ), 'tip' => 'still-at-risk', 'value' => sadanalytics_format_currency( (int) $money['at_risk'], $cur ) ),
		);
	}
}
