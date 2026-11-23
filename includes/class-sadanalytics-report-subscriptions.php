<?php
/**
 * Subscriptions report: every recurring subscription (native, detected, manual),
 * combining all active providers. Range basis is the subscription start date.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Subscriptions
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Subscriptions extends SadAnalytics_Report {

	/**
	 * Stable report id (also the page slug + URL `report` value + cache namespace).
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function id() {
		return SadAnalytics_Admin_Pages::SLUG_SUBSCRIPTIONS;
	}

	/**
	 * Page title + caption + sub-line.
	 *
	 * @since 1.1.0
	 * @return array { title: string, caption: string, sub: string }
	 */
	public function labels() {
		return array(
			'title'   => __( 'Subscriptions', 'sad-subscription-analytics' ),
			'caption' => __( 'SUBSCRIPTIONS', 'sad-subscription-analytics' ),
			'sub'     => __( 'Every recurring subscription: native, detected, and manual.', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Column definitions, in display order.
	 *
	 * @since 1.1.0
	 * @return array<string,array>
	 */
	public function columns() {
		return array(
			'customer_email' => array( 'label' => __( 'Customer', 'sad-subscription-analytics' ), 'type' => 'customer' ),
			'plan_name'      => array( 'label' => __( 'Plan', 'sad-subscription-analytics' ), 'type' => 'text' ),
			'provider_type'  => array( 'label' => __( 'Source', 'sad-subscription-analytics' ), 'type' => 'provider' ),
			'status'         => array( 'label' => __( 'Status', 'sad-subscription-analytics' ), 'type' => 'status' ),
			'monthly_amount' => array( 'label' => __( 'MRR', 'sad-subscription-analytics' ), 'type' => 'currency', 'align' => 'right', 'sum' => true ),
			'started_at'     => array( 'label' => __( 'Started', 'sad-subscription-analytics' ), 'type' => 'date' ),
			'next_renewal'   => array( 'label' => __( 'Next renewal', 'sad-subscription-analytics' ), 'type' => 'date' ),
			'cancelled_at'   => array( 'label' => __( 'Cancelled', 'sad-subscription-analytics' ), 'type' => 'date' ),
			'tenure'         => array( 'label' => __( 'Tenure', 'sad-subscription-analytics' ), 'type' => 'tenure' ),
		);
	}

	/**
	 * SELECT expression map: row_alias => SQL expression. Includes the 'id' cursor.
	 *
	 * @since 1.1.0
	 * @return array<string,string>
	 */
	public function select_expressions() {
		return array(
			'id'             => 's.id',
			'customer_id'    => 's.customer_id',
			'customer_email' => "COALESCE(NULLIF(u.display_name,''), NULLIF(c.name,''), c.email, '')",
			'plan_name'      => "COALESCE(s.plan_name,'')",
			'provider_type'  => "COALESCE(pr.provider_type,'')",
			'status'         => 's.status',
			'monthly_amount' => 'COALESCE(s.monthly_amount,0)',
			'currency'       => 's.currency',
			'started_at'     => 's.started_at',
			'next_renewal'   => 's.current_period_end',
			'cancelled_at'   => 's.cancelled_at',
			'tenure'         => self::tenure_days_sql( 's' ),
		);
	}

	/**
	 * Whitelisted user-sortable columns (Task 23, EXPLAIN-vetted on a realistic
	 * dataset: the whole subscriptions table is scanned regardless of column --
	 * bounded to a few hundred rows today; a bounded top-N filesort with
	 * LIMIT 25 is accepted).
	 *
	 * Pulled directly from select_expressions() (not re-typed literals) so the
	 * column sorted on can never drift from the column displayed -- caught in
	 * review: `monthly_amount`/`plan_name` display via COALESCE (NULL-safe),
	 * so sorting by the bare column would tie-break NULLs at a MySQL sort
	 * extreme instead of alongside the rows showing the COALESCE default.
	 *
	 * @since 1.2.30
	 * @return array<string,string>
	 */
	public function sortable_columns() {
		$exprs = $this->select_expressions();
		return array(
			'started_at'     => $exprs['started_at'],
			'monthly_amount' => $exprs['monthly_amount'],
			'status'         => $exprs['status'],
			'plan_name'      => $exprs['plan_name'],
		);
	}

	/**
	 * FROM + JOIN clause. Subscriptions joined 1:1 to customers + providers, so
	 * the default COUNT(*) total is exact (no fan-out — no count_expression override).
	 *
	 * @since 1.1.0
	 * @param string $group_dimension Resolved group dimension (unused here).
	 * @return string
	 */
	public function from_sql( $group_dimension ) {
		global $wpdb;
		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$cust = SadAnalytics_DB_Helper::table( 'customers' );
		$prov = SadAnalytics_DB_Helper::table( 'providers' );
		return "FROM {$subs} s
			LEFT JOIN {$cust} c ON c.id = s.customer_id
			LEFT JOIN {$wpdb->users} u ON u.ID = c.wp_user_id
			LEFT JOIN {$prov} pr ON pr.id = s.provider_id";
	}

	/**
	 * SQL date column the range filters.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function range_basis() {
		return 's.started_at';
	}

	/**
	 * Default range preset for first paint.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function default_status() {
		return SadAnalytics_Subscription_Status::CURRENT;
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
	 * Status chip options: the base subscription statuses, less the synthetic
	 * "Pending cancellation", plus "Unpaid" as its own box.
	 *
	 * 1.2.38: the composite CURRENT entry is gone (its three members are the
	 * multi-select's default ticks), "Past due" means past_due only, and
	 * unpaid is its OWN box (Option C, decided). This is the report's own
	 * vocabulary; SadAnalytics_Subscription_Status::all_statuses() is not widened.
	 *
	 * 1.3.0: PENDING is dropped. It never appears in the status column, and
	 * this report binds ticked boxes straight into `s.status IN ( ... )`, so
	 * the box could never match a row. Customers keeps it, because its WHERE
	 * builder ORs a real pending-cancellation clause with the list.
	 *
	 * @since 1.2.1
	 * @since 1.2.38 Dropped the composite CURRENT entry; added UNPAID as its
	 *               own box; "Past due" no longer covers unpaid in the list form.
	 * @since 1.3.0  Dropped the synthetic PENDING entry, which no row can match.
	 * @return array<string,string>
	 */
	public function status_options() {
		$opts = parent::status_options();
		unset( $opts[ SadAnalytics_Subscription_Status::PENDING ] );
		$opts[ SadAnalytics_Subscription_Status::PAST_DUE ] = __( 'Past due', 'sad-subscription-analytics' );
		$opts[ SadAnalytics_Subscription_Status::UNPAID ]   = __( 'Unpaid', 'sad-subscription-analytics' );
		return $opts;
	}

	/**
	 * Allowed filter URL keys (filter chips).
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	public function filter_keys() {
		return array(
			SadAnalytics_Subscription_Status::URL_PARAM,
			SadAnalytics_Admin_Pages::URL_PARAM_PLAN,
			SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER,
		);
	}

	/**
	 * Allowed group-by dimensions.
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	public function group_fields() {
		return array(
			SadAnalytics_Report_Group::GROUP_PLAN,
			SadAnalytics_Report_Group::GROUP_STATUS,
			SadAnalytics_Report_Group::GROUP_PROVIDER,
			SadAnalytics_Report_Group::GROUP_INTERVAL,
			SadAnalytics_Report_Group::GROUP_TENURE_BAND,
		);
	}

	/**
	 * Map a resolved status value to a WHERE fragment + args. A string[] list
	 * (1.2.38, from resolve_statuses()) becomes an IN-list bound as-is, with no
	 * expansion (Option C: a ticked box means exactly its slug; unpaid is its
	 * own box). Otherwise: the CURRENT sentinel expands to the subscriber
	 * population; any other recognised single status uses an equality
	 * placeholder; unknown/empty yields no clause.
	 *
	 * CURRENT is the only value that expands. PAST_DUE expanded here too until
	 * 1.2.38, to reconcile the dashboard's At-risk MRR drill-down with the
	 * figure that linked to it; the hero now names the dunning statuses in the
	 * URL itself, which left the expansion with no caller. Restoring it would
	 * also make one slug mean two different sets depending on whether it
	 * arrived as a string or as a one-element array, which is the ambiguity
	 * Option C exists to remove.
	 *
	 * @since 1.2.1
	 * @since 1.2.38 Accepts a string[] list in addition to a single string.
	 * @since 1.2.38 PAST_DUE no longer expands; it is an ordinary single status.
	 * @since 1.3.2 CURRENT writes one %s per subscriber status and returns the statuses
	 *              as its args (it wrote subscriber_statuses_in_sql() with no args). The
	 *              prepared SQL is unchanged; a statement that sent CURRENT alone without
	 *              prepare() (no other bound value) is now prepared.
	 * @param string|string[] $resolved A single status, the CURRENT composite,
	 *                                  or a list from resolve_statuses().
	 * @return array [ string $clause, array $args ]
	 */
	public static function status_where_clause( $resolved ) {
		if ( is_array( $resolved ) ) {
			if ( empty( $resolved ) ) {
				return array( '', array() );
			}
			$args = array_values( array_unique( $resolved ) );
			return array( 'AND s.status IN ( ' . SadAnalytics_DB_Helper::placeholders( count( $args ), '%s' ) . ' )', $args );
		}
		if ( SadAnalytics_Subscription_Status::CURRENT === $resolved ) {
			return array( 'AND s.status IN ( ' . implode( ',', array_fill( 0, count( SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES ), '%s' ) ) . ' )', SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES );
		}
		$status = SadAnalytics_Subscription_Status::resolve( $resolved, '' );
		if ( '' !== $status ) {
			return array( 'AND s.status = %s', array( $status ) );
		}
		return array( '', array() );
	}

	/**
	 * SQL for whole-day tenure: cancelled_at (or now, for still-active subs) minus
	 * started_at; NULL when the start date is unknown. Shared by the Tenure column
	 * and the tenure-band grouping so they cannot drift.
	 *
	 * @since 1.2.29
	 * @param string $alias Trusted subscriptions table alias.
	 * @return string
	 */
	public static function tenure_days_sql( $alias = 's' ) {
		return "CASE WHEN {$alias}.started_at IS NULL THEN NULL
			ELSE DATEDIFF(COALESCE({$alias}.cancelled_at, UTC_TIMESTAMP()), {$alias}.started_at) END";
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
		global $wpdb;
		$clauses = array();
		$args    = array();

		if ( '' !== (string) $start && '' !== (string) $end ) {
			$clauses[] = 'AND s.started_at BETWEEN %s AND %s';
			$args[]    = $start . ' 00:00:00';
			$args[]    = $end . ' 23:59:59';
		}

		// Effective status. The literal 'current' value stays on the single-value
		// branch (byte-identical to before 1.2.38) so the dashboard hero's
		// drill-down SQL cannot move; any other value (including a hand-ticked
		// list that reproduces 'current's members) goes through resolve_statuses().
		// resolve_status( $filters ) is called here AND again inside
		// resolve_statuses( $filters ) on the non-current arm: it is a pure,
		// cheap string lookup with no query, and resolve_statuses()'s only
		// public contract is $filters in, not a pre-resolved raw value, so
		// re-deriving it there keeps that contract single-sourced rather than
		// adding a second parameter for one internal caller.
		$raw_status = $this->resolve_status( $filters );
		$resolved   = ( SadAnalytics_Subscription_Status::CURRENT === $raw_status ) ? $raw_status : $this->resolve_statuses( $filters );
		list( $status_clause, $status_args ) = self::status_where_clause( $resolved );
		if ( '' !== $status_clause ) {
			$clauses[] = $status_clause;
			foreach ( $status_args as $sa ) {
				$args[] = $sa;
			}
		}

		$plan = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] ) ? sanitize_text_field( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] ) : '';
		if ( '' !== $plan ) {
			$clauses[] = 'AND s.plan_name = %s';
			$args[]    = $plan;
		}

		$provider = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER ] ) ? sanitize_key( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER ] ) : '';
		if ( '' !== $provider ) {
			$clauses[] = 'AND pr.provider_type = %s';
			$args[]    = $provider;
		}

		$q = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] ) ? sanitize_text_field( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] ) : '';
		if ( '' !== $q ) {
			$like      = '%' . $wpdb->esc_like( $q ) . '%';
			$clauses[] = 'AND ( c.email LIKE %s OR s.plan_name LIKE %s )';
			$args[]    = $like;
			$args[]    = $like;
		}

		return array( implode( "\n\t", $clauses ), $args );
	}

	/**
	 * Summary KPI cards: active count, started-in-range count, cancelled count, MRR.
	 *
	 * One grouped query per currency so MRR can be converted to the majority
	 * currency before summing (avoids mislabelled cross-currency totals). Counts
	 * are currency-agnostic and are accumulated in PHP across the grouped rows.
	 *
	 * @since 1.1.0
	 * @param array       $filters Sanitised filters.
	 * @param string|null $start   Range start 'Y-m-d' (or null/empty for all-time).
	 * @param string|null $end     Range end 'Y-m-d' (or null/empty for all-time).
	 * @return array<int,array>
	 */
	public function summary( array $filters, $start, $end ) {
		global $wpdb;
		$from = $this->from_sql( '' );
		$cur  = sadanalytics_get_majority_currency();

		list( $where, $args ) = $this->build_where( $filters, $start, $end );

		$mrr_in            = SadAnalytics_Metrics_Calculator::report_mrr_statuses_in_sql();
		$mrr_contributing  = SadAnalytics_Metrics_Calculator::mrr_contributing_sql( 's', $mrr_in );
		$cancelled         = SadAnalytics_Subscription_Status::CANCELLED;

		// GROUP BY s.currency so each group can be converted independently.
		// The subscriber statuses and $cancelled are placeholders, so $qargs is
		// never empty and $wpdb->prepare() is always safe to call unconditionally.
		$qargs = array_merge( SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES, array( $cancelled ), $args );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $from and $where are this report's from_sql() and build_where() (the report framework; the WHERE's values are placeholders), and $mrr_contributing is SadAnalytics_Metrics_Calculator::mrr_contributing_sql(), the shared MRR contribution rule, whose grace in days is an (int) cast.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT s.currency AS cur,
			SUM(CASE WHEN s.status IN (' . implode( ',', array_fill( 0, count( SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES ), '%s' ) ) . ") THEN 1 ELSE 0 END) AS active_count,
			COUNT(*) AS started_count,
			SUM(CASE WHEN s.status = %s THEN 1 ELSE 0 END) AS cancelled_count,
			SUM(CASE WHEN {$mrr_contributing} THEN s.monthly_amount ELSE 0 END) AS mrr
			{$from}
			WHERE 1=1 {$where}
			GROUP BY s.currency",
				$qargs
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Accumulate currency-agnostic counts in PHP across all currency groups.
		$active_count      = 0;
		$started_count     = 0;
		$cancelled_count   = 0;
		foreach ( (array) $rows as $r ) {
			$active_count    += (int) $r['active_count'];
			$started_count   += (int) $r['started_count'];
			$cancelled_count += (int) $r['cancelled_count'];
		}

		// Convert per-currency MRR subtotals to the majority currency.
		// The card uses convert_summary_rows(), which converts the per-currency
		// GROUP subtotal once: round(SUM(native_cents) / rate). This is the more
		// precise method. The table footer and CSV grand total each convert PER ROW
		// (round(cents/rate) per row, then SUM). On multi-currency sites with 2+
		// rows in the same foreign currency the card may differ from the footer/CSV
		// by a sub-cent-per-group rounding epsilon. This difference is intentional
		// and accepted (I1).
		$money = $this->convert_summary_rows( (array) $rows, array( 'mrr' ) );

		return array(
			array( 'label' => __( 'Subscriptions', 'sad-subscription-analytics' ), 'tip' => 'subs-active', 'value' => number_format_i18n( $active_count ) ),
			array( 'label' => __( 'Started new', 'sad-subscription-analytics' ), 'tip' => 'subs-started', 'value' => number_format_i18n( $started_count ) ),
			array( 'label' => __( 'Cancelled', 'sad-subscription-analytics' ), 'tip' => 'subs-cancelled', 'value' => number_format_i18n( $cancelled_count ) ),
			array( 'label' => __( 'MRR', 'sad-subscription-analytics' ), 'tip' => 'subs-mrr', 'value' => sadanalytics_format_currency( (int) $money['mrr'], $cur ) ),
		);
	}
}
