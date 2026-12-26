<?php
/**
 * Customers report: every customer with a subscription or a payment on record,
 * combining all active providers.
 * Range basis is the customer record's created_at (when SadAnalytics first saw them).
 *
 * Reuses SadAnalytics_List_Sql::customers_select_expressions() + build_customers_where()
 * + the latest-subscription LEFT JOIN, so the report rows read the same SQL as
 * every other list built on those methods. The latest sub supplies
 * plan/status/MRR; LTV is a per-row indexed correlated subquery (all-time
 * succeeded payments) and last_payment_date is
 * SadAnalytics_List_Sql::last_payment_date_subquery(), so neither pays for a
 * whole-table GROUP BY pass. See SadAnalytics_List_Sql::last_payment_date_subquery().
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Customers
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Customers extends SadAnalytics_Report {

	/**
	 * Stable report id (also the page slug + URL `report` value + cache namespace).
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function id() {
		return SadAnalytics_Admin_Pages::SLUG_CUSTOMERS;
	}

	/**
	 * Page title + caption + sub-line.
	 *
	 * @since 1.1.0
	 * @return array { title: string, caption: string, sub: string }
	 */
	public function labels() {
		return array(
			'title'   => __( 'Customers', 'sad-subscription-analytics' ),
			'caption' => __( 'CUSTOMERS', 'sad-subscription-analytics' ),
			'sub'     => __( 'Every customer with a subscription or a payment on record: active, past due, paused or cancelled.', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Column definitions, in display order.
	 *
	 * @since 1.1.0
	 * @since 1.2.30 Added the `referral_source` column.
	 * @return array<string,array>
	 */
	public function columns() {
		return array(
			'customer_email'  => array( 'label' => __( 'Customer', 'sad-subscription-analytics' ), 'type' => 'customer' ),
			'status'          => array( 'label' => __( 'Status', 'sad-subscription-analytics' ), 'type' => 'status' ),
			'plan_name'       => array( 'label' => __( 'Plan', 'sad-subscription-analytics' ), 'type' => 'text' ),
			'provider_type'   => array( 'label' => __( 'Source', 'sad-subscription-analytics' ), 'type' => 'provider' ),
			'monthly_amount'  => array( 'label' => __( 'MRR', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'ltv'             => array( 'label' => __( 'LTV', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right' ),
			'started_at'      => array( 'label' => __( 'Signed up', 'sad-subscription-analytics' ), 'type' => 'date' ),
			'referral_source' => array( 'label' => __( 'Referral source', 'sad-subscription-analytics' ), 'type' => 'text' ),
		);
	}

	/**
	 * SELECT expression map: row_alias => SQL expression. Reuses
	 * SadAnalytics_List_Sql::customers_select_expressions() (customer/wp/provider/
	 * plan/status/MRR from the latest-sub JOIN, plus the indexed correlated
	 * last_payment_date subquery)
	 * and adds the 'id' cursor, the drawer's customer_id, and an all-time LTV
	 * indexed correlated subquery (succeeded payments only, net of any refund;
	 * COALESCE to 0 for a customer with no payments).
	 *
	 * @since 1.1.0
	 * @since 1.2.19 Reverted to correlated subqueries for both LTV and
	 *               last_payment_date —
	 *               the payments_aggregate_join() grouped LEFT JOIN added in
	 *               1.2.17 was a redundant second whole-table GROUP BY pass on
	 *               top of summary()'s own aggregate, now made unnecessary by
	 *               the idx_customer_status index on wp_sadanalytics_payments (DB v1.13).
	 * @since 1.2.33 Net of refund (refunded_amount is the single source of
	 *               truth) instead of gross succeeded amount.
	 * @return array<string,string>
	 */
	public function select_expressions() {
		$pay = SadAnalytics_DB_Helper::table( 'payments' );
		// Net-of-refund per succeeded payment (@since 1.2.33 -- refunded_amount
		// is the single source of truth, not a distinct status). Shared with
		// handle_get_customer_detail()'s q1 ltv_cents subquery and the drawer's
		// "Total successful payments minus refunds" tooltip so both LTV
		// surfaces can never disagree.
		$ltv_sum                 = SadAnalytics_Payment_Status::net_ltv_sum_sql( 'p_l.status', 'p_l.amount', 'p_l.refunded_amount' );
		$ex                      = SadAnalytics_List_Sql::customers_select_expressions();
		$ex['id']                = 'c.id';
		$ex['customer_id']       = 'c.id';
		$ex['ltv']               = "(SELECT {$ltv_sum} FROM {$pay} p_l WHERE p_l.customer_id = c.id)";
		$ex['last_payment_date'] = SadAnalytics_List_Sql::last_payment_date_subquery( 'c' );
		return $ex;
	}

	/**
	 * Whitelisted user-sortable columns (Task 23, EXPLAIN-vetted on a realistic
	 * dataset: both are per-outer-row correlated lookups already paid for by
	 * the SELECT list on every rendered row -- c.email has no index but the
	 * customers table is scanned once and bounded to a few hundred rows;
	 * started_at reuses the SAME latest-sub JOIN from_sql() already performs,
	 * so ordering by it adds no new correlated subquery). LTV is deliberately
	 * excluded -- it is a per-row correlated payments SUM, not a plain column.
	 * Both entries are pulled from select_expressions() so sorted-vs-displayed
	 * cannot drift.
	 *
	 * @since 1.2.30
	 * @return array<string,string>
	 */
	public function sortable_columns() {
		$exprs = $this->select_expressions();
		return array(
			'customer_email' => $exprs['customer_email'],
			'started_at'     => $exprs['started_at'],
		);
	}

	/**
	 * FROM + JOIN clause. The latest-sub LEFT JOIN (correlated LIMIT 1 subquery)
	 * exposes plan/status/MRR in one seek; all joins are 1:1 so COUNT(*) is exact.
	 * Reuses SadAnalytics_List_Sql::customers_select_expressions() + build_customers_where()
	 * so the report list agrees with every other list built on them.
	 *
	 * @since 1.1.0
	 * @param string $group_dimension Resolved group dimension (unused here).
	 * @return string
	 */
	public function from_sql( $group_dimension ) {
		global $wpdb;
		$cust = SadAnalytics_DB_Helper::table( 'customers' );
		$prov = SadAnalytics_DB_Helper::table( 'providers' );
		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );
		// The latest-sub id comes from the shared latest_subscription_column() so the
		// displayed status here and the Customers status filter (build_customers_where)
		// always agree on which subscription is "current".
		return "FROM {$cust} c
			LEFT JOIN {$prov} pr ON pr.id = c.provider_id
			LEFT JOIN {$wpdb->users} u ON u.ID = c.wp_user_id
			LEFT JOIN {$subs} s ON s.id = " . SadAnalytics_List_Sql::latest_subscription_column( 'id' );
	}

	/**
	 * SQL date column the range filters.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function range_basis() {
		return 'c.created_at';
	}

	/**
	 * The earliest date this report actually holds data for.
	 *
	 * ⚠ OVERRIDDEN BECAUSE range_basis() IS THE WRONG COLUMN FOR THIS QUESTION,
	 * AND ONLY ON THIS REPORT. The base implementation takes MIN( range_basis() ),
	 * which every other report can do safely because their basis is a real data
	 * date -- a payment date, a subscription start. This report's basis is
	 * `c.created_at`: the moment SadAnalytics WROTE THE ROW, which on a first sync is
	 * "now" for every customer the site has ever had.
	 *
	 * Found on PDW. The report said "Showing data since August 24, 2026" -- the
	 * day of the install -- directly above a row reading "Signed up 15 October
	 * 2021". In the database every customer row carried created_at 2026-08-24
	 * 14:38 while the earliest payment was 2022-03-18.
	 *
	 * The caption exists to stop "All time" promising more than was imported.
	 * Reading the import timestamp made it promise LESS, and worst on a fresh
	 * install: it advertises one day of history to a five-year-old business, at
	 * the moment they are deciding whether to trust the figures.
	 *
	 * The first payment is the honest floor: stored payments are what a first sync
	 * limits, so they say how far back the imported history goes.
	 * Returns '' when nothing has been paid, which suppresses the caption
	 * rather than naming a date the report cannot support.
	 *
	 * ⚠ range_basis() ITSELF IS DELIBERATELY UNCHANGED. It also drives range
	 * FILTERING, and swapping it would silently change which customers fall in
	 * a date range on every view of this report. That is a bigger question than
	 * a caption and deserves its own round.
	 *
	 * @since 1.2.35
	 * @return string 'Y-m-d', or '' when this report has no data to floor.
	 */
	public function earliest_data_date() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$val  = $wpdb->get_var( $wpdb->prepare( 'SELECT DATE( MIN( payment_date ) ) FROM %i', SadAnalytics_DB_Helper::table( 'payments' ) ) );
		$date = $val ? (string) $val : '';

		// ⚠ RE-FIRED, NOT FORGOTTEN. Overriding the base wholesale silently drops
		// the published `sadanalytics_report_earliest_date` seam for this ONE report, which
		// is the kind of per-report hole nothing in either suite would catch. Only
		// the query differs from the base; the tail must not.
		/** This filter is documented in SadAnalytics_Report::earliest_data_date(). */
		return (string) apply_filters( 'sadanalytics_report_earliest_date', $date, $this->id() );
	}

	/**
	 * Default to ALL customers, not active. The Customers report is the full base
	 * (every customer with a subscription or a payment on record), so its Total card must equal the
	 * dashboard's customer count and stay stable across pagination. An active
	 * default was applied client-side only (the toolbar posts it on every AJAX call,
	 * but the URL-less first render does not), so the cards drifted from the all-up
	 * count on load to the active count after any pagination. Defaulting to all
	 * removes that divergence; Active stays an explicit filter the user can apply.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function default_status() {
		return '';
	}

	/**
	 * Whether this report's status chip is the multi-select.
	 *
	 * @since 1.2.38
	 * @return bool
	 */
	public function status_filter_is_multi() {
		return true;
	}

	/**
	 * Opt out of date-column sorting. A customer's created_at is stamped at INSERT, so
	 * the primary key order already equals created_at order — the base rule would sort
	 * by c.created_at (unindexed) and force a filesort plus repeated evaluation of the
	 * latest-subscription correlated subquery, for the same "newest first" result the
	 * index-backed 'id DESC' tiebreaker already gives. Returning '' keeps that fast path.
	 *
	 * @since 1.2.21
	 * @return string
	 */
	public function default_order() {
		return '';
	}

	/**
	 * Allowed filter URL keys (filter chips): tab, status, plan, provider, referral.
	 *
	 * @since 1.1.0
	 * @since 1.2.30 Added SadAnalytics_Referral_Source::URL_PARAM.
	 * @return string[]
	 */
	public function filter_keys() {
		return array(
			SadAnalytics_Customer_Tab::URL_PARAM,
			SadAnalytics_Subscription_Status::URL_PARAM,
			SadAnalytics_Admin_Pages::URL_PARAM_PLAN,
			SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER,
			SadAnalytics_Referral_Source::URL_PARAM,
		);
	}

	/**
	 * Allowed group-by dimensions.
	 *
	 * @since 1.1.0
	 * @since 1.2.30 Added SadAnalytics_Report_Group::GROUP_REFERRAL.
	 * @return string[]
	 */
	public function group_fields() {
		return array(
			SadAnalytics_Report_Group::GROUP_STATUS,
			SadAnalytics_Report_Group::GROUP_PLAN,
			SadAnalytics_Report_Group::GROUP_PROVIDER,
			SadAnalytics_Report_Group::GROUP_REFERRAL,
		);
	}

	/**
	 * Resolve the effective status LIST and write it back into $filters,
	 * joined by STATUS_LIST_SEPARATOR ('all' sentinel / no default -> the
	 * empty list -> '' -> no filter). The single seam every caller of
	 * SadAnalytics_List_Sql::build_customers_where() on this report goes through
	 * before delegating to it -- build_where() (the row list) and summary()
	 * (the KPI cards) both call this instead of resolving status themselves,
	 * so the two can never disagree on any input, including the 'current'
	 * alias: before this method existed, summary() passed $filters raw and
	 * SadAnalytics_Subscription_Status::resolve()'s bare whitelist check (inside
	 * build_customers_where()) silently dropped 'current' as unrecognised,
	 * while build_where()'s pre-resolved path correctly expanded it -- a
	 * live disagreement between the cards and the table on the same screen.
	 *
	 * @since 1.2.38
	 * @param array $filters Sanitised filters.
	 * @return array $filters with the status key replaced by the resolved list.
	 */
	private function with_resolved_status( array $filters ) {
		$filters[ SadAnalytics_Subscription_Status::URL_PARAM ] = implode( self::STATUS_LIST_SEPARATOR, $this->resolve_statuses( $filters ) );
		return $filters;
	}

	/**
	 * Build the WHERE clause + args. Reuses the legacy customers builder
	 * (tab/status/plan/provider/q) and adds the created_at range here.
	 *
	 * @since 1.1.0
	 * @since 1.2.38 Routes the status filter through with_resolved_status()
	 *               (shared with summary()) instead of resolving it inline,
	 *               so the row list and the KPI cards cannot drift on any
	 *               status input.
	 * @param array  $filters Sanitised filters.
	 * @param string $start   Range start 'Y-m-d' (or '').
	 * @param string $end     Range end 'Y-m-d' (or '').
	 * @return array [ string $clause, array $args ]
	 */
	public function build_where( array $filters, $start, $end ) {
		list( $where, $args ) = SadAnalytics_List_Sql::build_customers_where( $this->with_resolved_status( $filters ) );
		if ( '' !== (string) $start && '' !== (string) $end ) {
			$where .= "\n\tAND c.created_at BETWEEN %s AND %s";
			$args[] = $start . ' 00:00:00';
			$args[] = $end . ' 23:59:59';
		}
		return array( $where, $args );
	}

	/**
	 * Drill-down URL for the Unmatched summary card.
	 *
	 * Carries the SAME filters that scoped the count, and pins the range to
	 * All time, so the card and the list it links to share a SCOPE as well as
	 * a predicate. The predicate was already shared via
	 * SadAnalytics_List_Sql::UNMATCHED_SQL; scope is what diverged, because the card
	 * is filter-scoped-but-all-time while the landing list picks up the
	 * blanket PRESET_LAST_12 default and applies created_at BETWEEN.
	 *
	 * PRESET_ALL_TIME resolves to 1970-01-01 through today, so build_where()'s
	 * created_at BETWEEN becomes a no-op rather than needing a skip branch.
	 * default_status() returns '', so the status filter cannot silently
	 * diverge between the card (raw filters) and the list (which injects
	 * resolve_status()).
	 *
	 * @since 1.2.31
	 * @param array $filters The same sanitised filters that scoped the count.
	 * @return string
	 */
	private function unmatched_drilldown_url( array $filters ) {
		// Drop the whole framework param set rather than a hand-written list.
		// SadAnalytics_Admin_Pages::report_framework_params() is canonical -- its own
		// docblock says it exists so "a param added to one path can never be
		// silently missing from the other" -- and it covers group_by and q,
		// which a hand-written list forgets, letting an active grouping or
		// search term leak into the drill-down.
		$args = $filters;
		foreach ( SadAnalytics_Admin_Pages::report_framework_params() as $drop ) {
			unset( $args[ $drop ] );
		}
		$args['page'] = SadAnalytics_Admin_Pages::SLUG_CUSTOMERS;
		$args[ SadAnalytics_Customer_Tab::URL_PARAM ]      = SadAnalytics_Customer_Tab::TAB_UNMATCHED;
		$args[ SadAnalytics_Admin_Pages::URL_PARAM_RANGE ] = SadAnalytics_Report_Range::PRESET_ALL_TIME;

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Summary KPI cards: total customers, new in range, active, unmatched.
	 *
	 * One aggregate statement gives total, new-in-range (by first payment date, or by
	 * subscription start for a customer older than the stored history), active and
	 * unmatched.
	 *
	 * @since 1.1.0
	 * @since 1.2.38 Routes the status filter through with_resolved_status()
	 *               (shared with build_where()) instead of passing $filters
	 *               raw, so the Total card cannot disagree with the row list
	 *               on any status input -- 'current' included.
	 * @since 1.3.2  Always prepared, with no arguments too: the tables and the
	 *               subscriber statuses are placeholders.
	 * @since 1.3.5  A customer who subscribed before the stored history began is not
	 *               new when that history starts.
	 * @param array  $filters Sanitised filters.
	 * @param string $start   Range start 'Y-m-d'.
	 * @param string $end     Range end 'Y-m-d'.
	 * @return array<int,array>
	 */
	public function summary( array $filters, $start, $end ) {
		global $wpdb;
		$cust = SadAnalytics_DB_Helper::table( 'customers' );
		$pay  = SadAnalytics_DB_Helper::table( 'payments' );

		// Honour every active filter (tab/status/plan/provider/search) so the cards
		// match the row list. build_customers_where() keys off alias `c` with its
		// own EXISTS subqueries, so the customers table is the only required FROM.
		list( $where, $where_args ) = SadAnalytics_List_Sql::build_customers_where( $this->with_resolved_status( $filters ) );

		$has_range   = ( '' !== (string) $start && '' !== (string) $end );
		$new_expr    = $has_range
			? 'COUNT(DISTINCT CASE WHEN fp.first_dt BETWEEN %s AND %s THEN c.id END)'
			: '0';

		// The unmatched-count expression shares SadAnalytics_List_Sql::UNMATCHED_SQL with
		// the tab filter's WHERE clause (build_customers_where()). That gives the
		// card and the drill-down list a shared PREDICATE; unmatched_drilldown_url()
		// gives them a shared SCOPE. Both are required -- sharing only the
		// predicate is what let an unmatched customer older than the list's
		// default range be counted on the card and absent from the list.
		$unmatched_expr = 'COUNT(DISTINCT CASE WHEN ' . SadAnalytics_List_Sql::UNMATCHED_SQL . ' THEN c.id END)';

		// Active card: counts the customer's CURRENT (latest) subscription, the
		// same one the Status column and the status filter resolve
		// via SadAnalytics_List_Sql::latest_subscription_column() -- not "has ANY
		// subscription in a subscriber status". A customer whose latest sub is
		// cancelled but who still holds an older active one now shows as
		// Cancelled in the list, so the card must agree.
		//
		// Cost, measured (MySQL 8.4, the seeded dev site: 256 customers / 264 subs, 96%
		// single-subscription -- the BEST case for this form): the EXISTS
		// semi-join short-circuits on the first matching row (349
		// Handler_read_next, 0 filesort); the scalar-subquery latest-sub form
		// must read and sort ALL of a customer's subscriptions per outer row
		// (520 Handler_read_next, +49%, plus a 256-row Sort_scan/253-row
		// Sort_rows filesort neither a (customer_id, started_at) index nor
		// FORCE INDEX removes). At 50k customers: 0.72s -> 0.86-1.19s. At 3.3
		// subs/customer (167k subs): 3.34s -> 4.13s (+24%). Accepted anyway:
		// this runs on a summary CACHE MISS only (SadAnalytics_Ajax_Handler::query_report()
		// wraps summary() in SadAnalytics_Report_Cache::get()), the dominant cost here is
		// the payments derived-table JOIN below, and a card that disagrees with
		// the list beneath it is worse than +25% on a cached path.
		$latest_status = SadAnalytics_List_Sql::latest_subscription_column( 'status' );

		// New in range dates a customer who subscribed before the stored history began by
		// that subscription, as the Dashboard's New customers card does (@since 1.3.5).
		$before_history = SadAnalytics_List_Sql::started_before_history_subquery();

		// Placeholder order follows the SQL: the range (when $new_expr carries it),
		// the subscriber statuses, the two tables, then the filters' arguments.
		// $where_args is built by appends in build_customers_where(), so it is a list.
		$args = array();
		if ( $has_range ) {
			$args[] = $start . ' 00:00:00';
			$args[] = $end . ' 23:59:59';
		}
		$args = array_merge( $args, SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES, array( $cust, $pay ), $where_args );

		// Total / Active / Unmatched are filter-scoped but all-time; New-in-range
		// adds the first_dt window on top of the same filters. Always
		// prepared: the statement always holds the tables and the status list.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $latest_status is SadAnalytics_List_Sql::latest_subscription_column(), the shared current-subscription rule, kept as one definition; $unmatched_expr wraps the shared SadAnalytics_List_Sql::UNMATCHED_SQL; $new_expr is one of this method's two literals; $before_history is SadAnalytics_List_Sql::started_before_history_subquery(), the shared rule for who was already a customer; $where is the Customers WHERE from build_customers_where(), whose values are placeholders.
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT
				COUNT(DISTINCT c.id) AS total,
				{$new_expr} AS new_in_range,
				COUNT(DISTINCT CASE WHEN {$latest_status} IN (" . implode( ',', array_fill( 0, count( SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES ), '%s' ) ) . ") THEN c.id END) AS active_count,
				{$unmatched_expr} AS unmatched
			FROM %i c
			LEFT JOIN (
				SELECT paid.customer_id, COALESCE( bh.first_start, paid.first_paid ) AS first_dt
				FROM ( SELECT customer_id, MIN(payment_date) AS first_paid FROM %i GROUP BY customer_id ) paid
				LEFT JOIN {$before_history} bh ON bh.customer_id = paid.customer_id
			) fp ON fp.customer_id = c.id
			WHERE 1=1
			{$where}",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = is_array( $row ) ? $row : array();

		$total        = (int) ( isset( $row['total'] ) ? $row['total'] : 0 );
		$new_in_range = (int) ( isset( $row['new_in_range'] ) ? $row['new_in_range'] : 0 );
		$active_count = (int) ( isset( $row['active_count'] ) ? $row['active_count'] : 0 );
		$unmatched    = (int) ( isset( $row['unmatched'] ) ? $row['unmatched'] : 0 );

		return array(
			array( 'label' => __( 'New in range', 'sad-subscription-analytics' ), 'tip' => 'new-in-range', 'value' => number_format_i18n( $new_in_range ) ),
			array( 'label' => __( 'Active', 'sad-subscription-analytics' ), 'tip' => 'active-count', 'value' => number_format_i18n( $active_count ) ),
			array(
				'label' => __( 'Unmatched', 'sad-subscription-analytics' ),
				'tip'   => 'unmatched',
				'value' => number_format_i18n( $unmatched ),
				'href'  => $this->unmatched_drilldown_url( $filters ),
			),
			// Last: the total across ALL DATES, still scoped by the active
			// filters like every card beside it (tip slug unchanged so existing
			// lookups by 'total-customers' keep working).
			//
			// ⚠ IT WAS LABELLED "All time total customers", WHICH READS AS THE
			// SITE-WIDE TOTAL AND IS NOT. "All time" describes the DATE RANGE
			// being ignored, not the filters -- those still apply. On PDW,
			// filtering to Unmatched showed "14" on a site with 230 customers,
			// beside an Unmatched card also reading 14, so the page appeared to
			// say the business had only ever had fourteen customers.
			//
			// The number is right and deliberately so: a card that disagrees
			// with the list beneath it is worse, which is why summary() pays a
			// measured +25% to keep them in step. Only the wording changed.
			array( 'label' => __( 'Total, all dates', 'sad-subscription-analytics' ), 'tip' => 'total-customers', 'value' => number_format_i18n( $total ) ),
		);
	}
}
