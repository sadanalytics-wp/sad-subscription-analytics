<?php
/**
 * Transactions report: every payment (recurring + one-off, card + manual),
 * combining all active providers. Range basis is the payment date.
 *
 * Reuses SadAnalytics_CSV_Export::transactions_select_expressions() +
 * build_transactions_where() so the report rows and the grouped CSV read
 * identical SQL. The range is owned here (resolved via SadAnalytics_Report_Range), so
 * the range params are stripped before delegating to the shared WHERE builder.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Transactions
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Transactions extends SadAnalytics_Report {

	/**
	 * Stable report id (also the page slug + URL `report` value + cache namespace).
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function id() {
		return SadAnalytics_Admin_Pages::SLUG_TRANSACTIONS;
	}

	/**
	 * Page title + caption + sub-line.
	 *
	 * @since 1.1.0
	 * @return array { title: string, caption: string, sub: string }
	 */
	public function labels() {
		return array(
			'title'   => __( 'Transactions', 'sad-subscription-analytics' ),
			'caption' => __( 'TRANSACTIONS', 'sad-subscription-analytics' ),
			'sub'     => __( 'Every payment: recurring and one-off, card and manual.', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Column definitions, in display order.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 Type and Status resolve through label_for() (transaction_type,
	 *               payment_status cell types) instead of rendering the raw slug.
	 * @return array<string,array>
	 */
	public function columns() {
		return array(
			'payment_date'     => array( 'label' => __( 'Date', 'sad-subscription-analytics' ), 'type' => 'date' ),
			'customer_email'   => array( 'label' => __( 'Customer', 'sad-subscription-analytics' ), 'type' => 'customer' ),
			'transaction_type' => array( 'label' => __( 'Type', 'sad-subscription-analytics' ), 'type' => 'transaction_type' ),
			'tenure_key'       => array( 'label' => __( 'Tenure', 'sad-subscription-analytics' ), 'type' => 'text' ),
			'product_or_plan'  => array( 'label' => __( 'Plan / product', 'sad-subscription-analytics' ), 'type' => 'text' ),
			'provider_type'    => array( 'label' => __( 'Source', 'sad-subscription-analytics' ), 'type' => 'provider' ),
			'status'           => array( 'label' => __( 'Status', 'sad-subscription-analytics' ), 'type' => 'payment_status' ),
			'amount'           => array( 'label' => __( 'Amount', 'sad-subscription-analytics' ), 'type' => 'signed_amount', 'align' => 'right', 'sum' => true ),
		);
	}

	/**
	 * SELECT expression map: row_alias => SQL expression. Includes the 'id' cursor,
	 * the drawer's customer_id, and a first-payment-derived tenure key.
	 *
	 * @since 1.1.0
	 * @since 1.2.18 tenure_key resolves via tenure_sql() (bounded per-row
	 *               correlated subquery) instead of a whole-table `fp` JOIN --
	 *               see from_sql().
	 * @return array<string,string>
	 */
	public function select_expressions() {
		$ex                = SadAnalytics_CSV_Export::transactions_select_expressions();
		$ex['id']          = 'p.id';
		$ex['customer_id'] = 'p.customer_id';
		$ex['currency']    = 'p.currency';
		$ex['tenure_key']  = self::tenure_sql();
		return $ex;
	}

	/**
	 * Whitelisted user-sortable columns (Task 23, EXPLAIN-vetted on a realistic
	 * dataset: payment_date is index-served via idx_payment_date; amount/status
	 * each fall back to a bounded top-N filesort over the whole payments table,
	 * accepted at current/near-term scale per the same rationale as the
	 * documented grouped-CSV filesort -- revisit with a covering index if this
	 * table grows into the tens of thousands of rows).
	 *
	 * Pulled directly from select_expressions() (not re-typed literals) so the
	 * column sorted on can never drift from the column displayed -- caught in
	 * review: the displayed Amount is the SIGNED amount (refunds render
	 * negative, via SadAnalytics_Payment_Status::signed_amount_sql()), so whitelisting
	 * the bare `p.amount` column sorted a refund as if it were positive,
	 * landing it among the largest transactions in a descending sort instead
	 * of at the bottom where its displayed (negative) value belongs.
	 *
	 * @since 1.2.30
	 * @return array<string,string>
	 */
	public function sortable_columns() {
		$exprs = $this->select_expressions();
		return array(
			'payment_date' => $exprs['payment_date'],
			'amount'       => $exprs['amount'],
			'status'       => $exprs['status'],
		);
	}

	/**
	 * Shared SQL expression for the new-vs-returning tenure classification.
	 * Single source used by both select_expressions() (the `tenure_key` column)
	 * and SadAnalytics_Report_Group::sql_fragment() (GROUP_TENURE), so the two can never
	 * drift.
	 *
	 * Resolves "is this row the customer's first payment" via a per-row
	 * CORRELATED subquery bounded to that row's own customer_id, backed by the
	 * `customer_id` key on wp_sadanalytics_payments (InnoDB appends the primary key --
	 * `id` -- to every secondary index entry, so the index is effectively
	 * `(customer_id, id)` already; MySQL can resolve MIN(id) WHERE
	 * customer_id = X with a single index seek). This replaced a whole-table
	 * `LEFT JOIN ( SELECT customer_id, MIN(id) ... GROUP BY customer_id ) fp`
	 * derived table: the CSV export streams via a `while(true)` batched keyset
	 * loop (SadAnalytics_Report_CSV::stream_select()), executing this SQL text once per
	 * batch (~100 times for a large export), and the derived table had no
	 * batch-scoped filter, so MySQL re-materialized the whole-table GROUP BY
	 * aggregate on EVERY batch (O(batches x total_payments)). The correlated
	 * subquery's cost is bounded to the current row's own customer instead.
	 *
	 * @since 1.2.18
	 * @return string
	 */
	public static function tenure_sql() {
		$pay = SadAnalytics_DB_Helper::table( 'payments' );
		return "IF(p.id = ( SELECT MIN(p2.id) FROM {$pay} p2 WHERE p2.customer_id = p.customer_id ), 'new', 'returning')";
	}

	/**
	 * FROM + JOIN clause.
	 *
	 * @since 1.1.0
	 * @since 1.2.18 Dropped the whole-table `fp` first-payment derived-table
	 *               JOIN -- tenure_key now resolves via tenure_sql(), a bounded
	 *               per-row correlated subquery. See tenure_sql() docblock.
	 * @param string $group_dimension Resolved group dimension (unused here).
	 * @return string
	 */
	public function from_sql( $group_dimension ) {
		return self::base_from();
	}

	/**
	 * FROM + the joins build_where() filters on (customer, provider, subscription).
	 * Shared by from_sql() (the list/CSV path) and summary() -- the tenure_key
	 * classification (tenure_sql()) is a per-row correlated subquery in the
	 * SELECT list, not a JOIN, so both paths can use the same FROM clause.
	 *
	 * @since 1.1.0
	 * @since 1.2.18 from_sql() no longer differs from this (the `fp` JOIN it
	 *               used to add was removed); kept as separate methods since
	 *               from_sql() is the SadAnalytics_Report contract entry point.
	 * @return string
	 */
	private static function base_from() {
		$pay  = SadAnalytics_DB_Helper::table( 'payments' );
		$cust = SadAnalytics_DB_Helper::table( 'customers' );
		$prov = SadAnalytics_DB_Helper::table( 'providers' );
		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );
		return "FROM {$pay} p
			LEFT JOIN {$cust} c ON c.id = p.customer_id
			LEFT JOIN {$prov} pr ON pr.id = p.provider_id
			LEFT JOIN {$subs} s ON s.id = p.subscription_id";
	}

	/**
	 * SQL date column the range filters.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function range_basis() {
		return 'p.payment_date';
	}

	/**
	 * Allowed filter URL keys (filter chips).
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	public function filter_keys() {
		return array(
			SadAnalytics_Transaction_Type::URL_PARAM,
			SadAnalytics_Subscription_Status::URL_PARAM,
			SadAnalytics_Admin_Pages::URL_PARAM_PLAN,
			SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER,
			SadAnalytics_Admin_Pages::URL_PARAM_CURRENCY,
			SadAnalytics_Admin_Pages::URL_PARAM_METHOD,
		);
	}

	/**
	 * Payment-status vocabulary for the shared `status` filter chip (the WHERE
	 * builder filters the Refunded chip on refunded_amount and checks the
	 * other two against SadAnalytics_Payment_Status::is_valid()).
	 *
	 * @since 1.1.0
	 * @return array<string,string>
	 */
	public function status_options() {
		return array(
			SadAnalytics_Payment_Status::SUCCEEDED => SadAnalytics_Payment_Status::label_for( SadAnalytics_Payment_Status::SUCCEEDED ),
			SadAnalytics_Payment_Status::REFUNDED  => SadAnalytics_Payment_Status::label_for( SadAnalytics_Payment_Status::REFUNDED ),
			SadAnalytics_Payment_Status::FAILED    => SadAnalytics_Payment_Status::label_for( SadAnalytics_Payment_Status::FAILED ),
		);
	}

	/**
	 * Allowed group-by dimensions. GROUP_STATUS is intentionally omitted: the
	 * shared status fragment binds the subscription status (s.status), which is
	 * NULL for one-off payments and misleading here; the payment-status FILTER
	 * covers the succeeded/refunded/failed split instead.
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	public function group_fields() {
		$fields = array(
			SadAnalytics_Report_Group::GROUP_TYPE,
			SadAnalytics_Report_Group::GROUP_PLAN,
			SadAnalytics_Report_Group::GROUP_MONTH,
			SadAnalytics_Report_Group::GROUP_TENURE,
			SadAnalytics_Report_Group::GROUP_PROVIDER,
		);
		// Payment-method grouping only once the column exists (M9 marker), so the
		// dropdown never offers a group that would reference a missing column.
		if ( method_exists( 'SadAnalytics_Admin_Pages', 'payment_method_options' ) ) {
			$fields[] = SadAnalytics_Report_Group::GROUP_PAYMENT_METHOD;
		}
		return $fields;
	}

	/**
	 * Build the WHERE clause + args from sanitised filters + resolved range.
	 *
	 * @since 1.1.0
	 * @param array  $filters Sanitised filters.
	 * @param string $start   Range start 'Y-m-d' (or '').
	 * @param string $end     Range end 'Y-m-d' (or '').
	 * @return array [ string $clause, array $args ]
	 */
	public function build_where( array $filters, $start, $end ) {
		// Reuse the legacy builder for type/status/currency/provider/q, but NOT
		// its date-picker-era range block — the range is owned here. Strip the
		// range params so the legacy builder adds no date clause.
		$f = $filters;
		unset(
			$f[ SadAnalytics_Admin_Pages::URL_PARAM_RANGE ],
			$f[ SadAnalytics_Admin_Pages::URL_PARAM_START ],
			$f[ SadAnalytics_Admin_Pages::URL_PARAM_END ]
		);
		list( $where, $args ) = SadAnalytics_CSV_Export::build_transactions_where( $f );

		// Range on the payment date.
		if ( '' !== (string) $start && '' !== (string) $end ) {
			$where .= "\n\tAND p.payment_date BETWEEN %s AND %s";
			$args[] = $start . ' 00:00:00';
			$args[] = $end . ' 23:59:59';
		}

		// Plan / product filter — subscription plan name OR one-off product label.
		$plan = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] ) ? sanitize_text_field( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] ) : '';
		if ( '' !== $plan ) {
			$where .= "\n\tAND COALESCE(s.plan_name, p.product_label) = %s";
			$args[] = $plan;
		}

		// Payment-method filter — gated on the M9 column helper so a hand-crafted
		// ?method= can't reference a not-yet-migrated column.
		$method = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_METHOD ] ) ? sanitize_key( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_METHOD ] ) : '';
		if ( '' !== $method && method_exists( 'SadAnalytics_Admin_Pages', 'payment_method_options' ) ) {
			$where .= "\n\tAND p.payment_method = %s";
			$args[] = $method;
		}

		return array( $where, $args );
	}

	/**
	 * Summary KPI cards: gross, refunds, net, count. Groups by payment currency so
	 * each currency subtotal can be converted to majority before summing (avoids
	 * mislabelled cross-currency totals). Counts are currency-agnostic and are
	 * accumulated in PHP across the grouped rows.
	 *
	 * @since 1.1.0
	 * @since 1.2.8 Groups by p.currency; converts via SadAnalytics_Currency_Converter; sets $this->last_excluded.
	 * @param array  $filters Sanitised filters.
	 * @param string $start   Range start 'Y-m-d'.
	 * @param string $end     Range end 'Y-m-d'.
	 * @return array<int,array>
	 */
	public function summary( array $filters, $start, $end ) {
		global $wpdb;
		// Compute the strip over the SAME joins + build_where the list uses, so the
		// cards honour every active filter (type, status, plan, source, currency,
		// method, search) instead of just the date range. base_from() omits the
		// first-payment (tenure) join the summary never reads.
		$from = self::base_from();
		$cur  = sadanalytics_get_majority_currency();
		list( $where, $args ) = $this->build_where( $filters, $start, $end );

		// GROUP BY p.currency so each group can be converted independently.
		// Gross is the succeeded-status sum; refunds sums refunded_amount
		// directly (@since 1.2.33 -- refunded_amount is the single source of
		// truth, not a distinct status). The one %s placeholder for SUCCEEDED
		// guarantees $qargs is never empty, so $wpdb->prepare() is always
		// safe to call unconditionally.
		$sql = "SELECT p.currency AS cur,
			SUM(CASE WHEN p.status = %s THEN p.amount ELSE 0 END) AS gross,
			SUM(COALESCE(p.refunded_amount, 0)) AS refunds,
			COUNT(*) AS cnt
			{$from}
			WHERE 1=1 {$where}
			GROUP BY p.currency";
		$qargs = array_merge( array( SadAnalytics_Payment_Status::SUCCEEDED ), $args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql interpolates this report's from_sql() and build_where() (values bound as placeholders) and fragments built from class constants.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $qargs ), ARRAY_A );

		// Accumulate currency-agnostic count in PHP across all currency groups.
		$count = 0;
		foreach ( (array) $rows as $r ) {
			$count += (int) $r['cnt'];
		}

		// Convert per-currency money subtotals to the majority currency.
		$money = $this->convert_summary_rows( (array) $rows, array( 'gross', 'refunds' ) );

		$gross   = (int) $money['gross'];
		$refunds = (int) $money['refunds'];

		return array(
			array( 'label' => __( 'Gross', 'sad-subscription-analytics' ), 'tip' => 'gross-revenue', 'value' => sadanalytics_format_currency( $gross, $cur ) ),
			array( 'label' => __( 'Refunds', 'sad-subscription-analytics' ), 'tip' => 'refunds', 'value' => sadanalytics_format_currency( $refunds, $cur ) ),
			array( 'label' => __( 'Net', 'sad-subscription-analytics' ), 'tip' => 'net-revenue', 'value' => sadanalytics_format_currency( $gross - $refunds, $cur ) ),
			array( 'label' => __( 'Count', 'sad-subscription-analytics' ), 'tip' => 'transaction-count', 'value' => number_format_i18n( $count ) ),
		);
	}
}
