<?php
/**
 * Report framework base. One config class per report; the generic AJAX
 * endpoint + grouped-table partial consume these.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report
 *
 * @since 1.1.0
 */
abstract class SadAnalytics_Report {

	/** Rows per page for report list views. */
	const PAGE_SIZE = 25;

	/** Max collapsed groups rendered (defensive cap against abusive custom ranges). */
	const MAX_GROUPS = 500;

	/**
	 * Status-chip "All" sentinel. Used (instead of the empty placeholder) by reports
	 * with a non-empty default_status() so choosing "All …" survives the URL and
	 * overrides the default; resolve_status() treats it as "no status filter".
	 */
	const STATUS_ALL_SENTINEL = 'all';

	/**
	 * Separator between statuses in the URL parameter for reports whose status
	 * chip is a multi-select (status_filter_is_multi()).
	 *
	 * @since 1.2.38
	 */
	const STATUS_LIST_SEPARATOR = ',';

	/**
	 * Stable report id (also the cache namespace + URL `report` value + page slug).
	 *
	 * @since 1.1.0
	 * @return string
	 */
	abstract public function id();

	/**
	 * Column definitions, in display order.
	 *
	 * Each column definition accepts:
	 *   label (string, required), type (string), align ('right'), sum (bool),
	 *   tip (string, optional) -- a SadAnalytics_Metric_Tips key rendered as a hover
	 *   tooltip beside the header label. Same key name and same kind of value
	 *   as the `tip` entry on summary() cards, deliberately: a reader who knows
	 *   one half of the framework can guess the other.
	 *
	 * `sum` columns are subtotalled per group and grand-totalled.
	 *
	 * @since 1.1.0
	 * @since 1.2.31 Added the optional `tip` key.
	 * @return array<string,array>
	 */
	abstract public function columns();

	/**
	 * SELECT expression map: row_alias => SQL expression. Must include every
	 * column key plus 'id' (cursor). Drift is unit-tested in M8.
	 *
	 * @since 1.1.0
	 * @return array<string,string>
	 */
	abstract public function select_expressions();

	/**
	 * FROM + JOIN clause (no WHERE), e.g. "FROM {$subs} s LEFT JOIN ...".
	 *
	 * Table-alias contract (so SadAnalytics_Report_Group fragments line up): use `s` for
	 * subscriptions, `p` for payments, `pr` for providers, `c` for customers.
	 *
	 * Fan-out warning: every JOIN here MUST give at most one row per row entity.
	 * A 1:N join (e.g. payments onto a customer/subscription row) lists the entity
	 * once per joined row, and column_totals() counts it and adds its amounts up
	 * as many times. Overriding count_expression() corrects the count, not the
	 * list or the sums: join a derived table that holds one row per entity.
	 *
	 * @since 1.1.0
	 * @param string $group_dimension Resolved group dimension (may inform a join).
	 * @return string
	 */
	abstract public function from_sql( $group_dimension );

	/**
	 * Build the WHERE clause + args from sanitised filters + resolved range.
	 *
	 * @since 1.1.0
	 * @param array  $filters Sanitised filters.
	 * @param string $start   Range start 'Y-m-d' (or '').
	 * @param string $end     Range end 'Y-m-d' (or '').
	 * @return array [ string $clause, array $args ] — `$clause` is appended after "WHERE 1=1".
	 */
	abstract public function build_where( array $filters, $start, $end );

	/**
	 * Allowed filter URL keys for collect_get_filters() / collect_post_filters().
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	abstract public function filter_keys();

	/**
	 * Allowed group-by dimensions (SadAnalytics_Report_Group::GROUP_* slugs).
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	abstract public function group_fields();

	/**
	 * SQL date column the range filters (e.g. 's.started_at'); '' if not range-driven.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	abstract public function range_basis();

	/**
	 * Earliest date this report has data for: MIN of its range basis across the
	 * full (unfiltered) dataset, as 'Y-m-d', or '' when there is no data or the
	 * report is not range-driven. Used to caption the "All time" range so it does
	 * not imply data from before the import floor.
	 *
	 * @since 1.2.1
	 * @return string
	 */
	public function earliest_data_date() {
		global $wpdb;
		$basis = (string) $this->range_basis();
		if ( '' === $basis ) {
			return '';
		}
		$from = $this->from_sql( '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$basis} is this report's range_basis() and {$from} its from_sql() (the report framework): table names (SadAnalytics_DB_Helper::table() and core tables) and fixed fragments built from class constants, except that Conversions' FROM inlines trial-role slugs from saved settings (each esc_sql( esc_like() )'d) and the capabilities meta key (esc_sql()'d) inside quotes. The statement binds no value.
		$val  = $wpdb->get_var( "SELECT DATE( MIN( {$basis} ) ) {$from}" );
		$date = $val ? (string) $val : '';

		/**
		 * Filters the earliest-data date used by a report's "All time" caption.
		 *
		 * @since 1.2.1
		 * @param string $date      'Y-m-d' or ''.
		 * @param string $report_id Report id.
		 */
		return (string) apply_filters( 'sadanalytics_report_earliest_date', $date, $this->id() );
	}

	/**
	 * Summary KPI cards for the metric-name strip.
	 *
	 * @since 1.1.0
	 * @param array  $filters Sanitised filters.
	 * @param string $start   Range start.
	 * @param string $end     Range end.
	 * @return array<int,array> Each: array( 'label' => string, 'value' => string ).
	 */
	abstract public function summary( array $filters, $start, $end );

	/**
	 * Page title + caption + sub-line.
	 *
	 * @since 1.1.0
	 * @return array { title: string, caption: string, sub: string }
	 */
	abstract public function labels();

	/**
	 * Default range preset for this report's first paint. The blanket rule for
	 * every backward-looking date control is "Last 12 months" (the user's saved
	 * range pref, resolved via respect_range_pref(), always takes precedence and
	 * stays sticky once set). A forward report (is_forward()) does not use this;
	 * it overrides with its own forward default_range().
	 *
	 * @since 1.1.0
	 * @since 1.2.30 Changed from PRESET_THIS_YEAR to PRESET_LAST_12 (blanket
	 *               backward-range default; the new-install "This month" and
	 *               the per-report "All time" special cases were removed).
	 * @return string
	 */
	public function default_range() {
		return SadAnalytics_Report_Range::PRESET_LAST_12;
	}

	/**
	 * Whether this report looks forward rather than over a backward range: its
	 * range resolves through SadAnalytics_Report_Range::resolve_forward(), whose
	 * presets run from today forward.
	 *
	 * @since 1.1.0
	 * @return bool
	 */
	public function is_forward() {
		return false;
	}

	/**
	 * Default ORDER BY fragment for the interactive list, derived from the report's
	 * primary date column. Forward reports sort ascending so the soonest item is
	 * first; backward reports sort descending so the newest is first.
	 * Reports with no range basis (e.g. the Revenue monthly movement table) return ''
	 * to keep their existing ordering. The list query appends 'id DESC' after this as
	 * the stable pagination tiebreaker. The returned column is a report-defined SQL
	 * identifier, never user input.
	 *
	 * @since 1.2.21
	 * @return string ORDER BY fragment (e.g. 's.started_at DESC'), or '' to opt out.
	 */
	public function default_order() {
		$basis = (string) $this->range_basis();
		if ( '' === $basis ) {
			return '';
		}
		return $basis . ( $this->is_forward() ? ' ASC' : ' DESC' );
	}

	/**
	 * Whitelisted user-sortable columns: column_key => trusted, code-defined SQL
	 * expression. This is a SECURITY boundary, not a convenience — the client
	 * sends a column KEY (never raw SQL), and resolve_order() looks it up here;
	 * an unrecognised key is never interpolated into ORDER BY. Default: no
	 * sortable columns (opts a report out of user sorting entirely, e.g. the
	 * Revenue movement waterfall, which keeps its own engine order).
	 *
	 * Every candidate on every report was vetted with EXPLAIN against a
	 * realistic dataset before being added here (Task 23 Step 3) — entries are
	 * plain columns or small code-defined expressions, never a correlated
	 * subquery, so ORDER BY never adds an unbounded per-row cost on top of what
	 * the SELECT list already pays for that same row.
	 *
	 * @since 1.2.30
	 * @return array<string,string> column_key => SQL expression.
	 */
	public function sortable_columns() {
		return array();
	}

	/**
	 * First-click sort direction for a column whose cell type the core does not
	 * define (SadAnalytics_Report_Cell::CORE_TYPES): ascending unless the
	 * report says otherwise. Asked only for such a type, by
	 * SadAnalytics_Report_Cell::first_sort_direction(), so a report cannot
	 * change a core type's direction.
	 *
	 * @since 1.3.3
	 * @param string $type Column cell type.
	 * @return string 'asc' or 'desc'.
	 */
	public function first_sort_direction( $type ) {
		return 'asc';
	}

	/**
	 * SQL fragment for a group-by dimension the core does not define
	 * (SadAnalytics_Report_Group::CORE_DIMENSIONS). Asked only for such a
	 * dimension, so a report cannot change a core one.
	 *
	 * @since 1.3.3
	 * @param string $dimension Dimension slug (whitelisted by group_fields()).
	 * @param string $date_col  The report's date column (range_basis()).
	 * @return array|null { select, group_by, order_by } (select exposes grp_key
	 *                    and grp_sort, contains no user input), or null.
	 */
	public function group_fragment( $dimension, $date_col ) {
		return null;
	}

	/**
	 * Display label for a non-empty group key of a dimension the core does not
	 * define. Null keeps the raw key.
	 *
	 * @since 1.3.3
	 * @param string $dimension Dimension slug.
	 * @param string $key       Group key.
	 * @return string|null
	 */
	public function group_label( $dimension, $key ) {
		return null;
	}

	/**
	 * Whether a dimension the core does not define is a date bucket (it then
	 * collapses into the accordion and sorts by the report's direction). Null
	 * means no.
	 *
	 * @since 1.3.3
	 * @param string $dimension Dimension slug.
	 * @return bool|null
	 */
	public function group_is_date( $dimension ) {
		return null;
	}

	/**
	 * The [start, end] dates ('Y-m-d') a group key of a dimension the core does
	 * not define covers, used to expand that group. Null means not expandable.
	 *
	 * @since 1.3.3
	 * @param string $dimension Dimension slug.
	 * @param string $key       Group key.
	 * @return array{start:string,end:string}|null
	 */
	public function group_key_to_range( $dimension, $key ) {
		return null;
	}

	/**
	 * Toolbar labels for the dimensions of group_fields() the core does not
	 * label (dimension => label). A core dimension keeps the core label.
	 *
	 * @since 1.3.3
	 * @return array<string,string>
	 */
	public function group_options() {
		return array();
	}

	/**
	 * Resolve a requested (column, direction) pair to a trusted ORDER BY
	 * fragment, or '' when the column is not whitelisted (falls back to
	 * default_order() at the call site) or absent. Pure: no DB access. $order
	 * is normalized to ASC|DESC, defaulting to ASC for anything else (including
	 * garbage/absent values) — the *first-click* direction shown to the user is
	 * decided separately, server-side, by
	 * SadAnalytics_Report_Cell::first_sort_direction() for the
	 * column's declared cell type (table-grouped.php's
	 * `data-sadanalytics-sort-initial`), not by this method.
	 *
	 * @since 1.2.30
	 * @param string $orderby Requested column key (validated against sortable_columns()).
	 * @param string $order   Requested direction ('asc'|'desc', case-insensitive).
	 * @return string ORDER BY fragment (e.g. 'p.payment_date DESC'), or ''.
	 */
	public function resolve_order( $orderby, $order ) {
		$orderby = is_string( $orderby ) ? $orderby : '';
		$cols    = $this->sortable_columns();
		if ( '' === $orderby || ! isset( $cols[ $orderby ] ) ) {
			return '';
		}
		$dir = ( 'desc' === strtolower( (string) $order ) ) ? 'DESC' : 'ASC';
		return $cols[ $orderby ] . ' ' . $dir;
	}

	/**
	 * Resolve the active user-sort state for header rendering: the whitelisted
	 * column key + normalized lowercase direction, or both '' when no user sort
	 * applies. Single source shared by query_report() (cache key + ORDER BY),
	 * the first-render template, and the AJAX rows renderer, so the header
	 * sort buttons can never disagree with what the query actually did.
	 *
	 * User sort never applies while a group-by dimension is active (a group
	 * has its own meaningful order — date-collapsible or otherwise — and
	 * within-group order must stay deterministic), so this always returns the
	 * empty state for any $group other than SadAnalytics_Report_Group::GROUP_NONE; the
	 * header partial uses that to suppress the sort buttons entirely in a
	 * grouped view.
	 *
	 * @since 1.2.30
	 * @param array  $filters Sanitised filters (may carry 'orderby'/'order').
	 * @param string $group   Resolved group dimension (SadAnalytics_Report_Group::GROUP_* or '').
	 * @return array{key:string,dir:string} `dir` is '' when `key` is ''; otherwise 'asc'|'desc'.
	 */
	public function active_sort( array $filters, $group ) {
		if ( SadAnalytics_Report_Group::GROUP_NONE !== $group ) {
			return array( 'key' => '', 'dir' => '' );
		}
		$orderby = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_ORDERBY ] ) ? (string) $filters[ SadAnalytics_Admin_Pages::URL_PARAM_ORDERBY ] : '';
		if ( '' === $orderby || ! isset( $this->sortable_columns()[ $orderby ] ) ) {
			return array( 'key' => '', 'dir' => '' );
		}
		$order = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_ORDER ] ) ? strtolower( (string) $filters[ SadAnalytics_Admin_Pages::URL_PARAM_ORDER ] ) : '';
		return array(
			'key' => $orderby,
			'dir' => ( 'desc' === $order ) ? 'desc' : 'asc',
		);
	}

	/**
	 * Whether rows come from the generic SELECT path (true) or are computed in
	 * PHP by the report itself (false, e.g. the Revenue movement waterfall).
	 *
	 * @since 1.1.0
	 * @return bool
	 */
	public function produces_rows() {
		return true;
	}

	/**
	 * SQL count expression for column_totals(). Defaults to COUNT(*), which is
	 * right for a from_sql() that gives one row per row entity (see its fan-out
	 * warning). A distinct count (e.g. "COUNT(DISTINCT s.id)") changes the row
	 * count only, never the listed rows or their sums.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function count_expression() {
		return 'COUNT(*)';
	}

	/**
	 * How many rows match $filters + range: column_totals()' count. For a summary()
	 * that shows it and was not handed one; SadAnalytics_Ajax_Handler::query_report()
	 * hands over the count of the totals it has read.
	 *
	 * @since 1.2.16
	 * @since 1.3.5 Reads column_totals(), so the `sadanalytics_report_query_args`
	 *              filter applies here too.
	 * @param array  $filters Sanitised filters.
	 * @param string $start   'Y-m-d' or ''.
	 * @param string $end     'Y-m-d' or ''.
	 * @return int
	 */
	public function count_in_range( array $filters, $start, $end ) {
		return $this->column_totals( $filters, $start, $end, SadAnalytics_Report_Group::GROUP_NONE )['count'];
	}

	/**
	 * Whether summary() needs the exact in-range row-count total (e.g. a
	 * "records in range" card) that duplicates what the table's totals already
	 * hold. When true, query_report() reads column_totals() before summary(),
	 * passes its count as the $precomputed_total argument, and reuses the same
	 * totals for the table instead of running a second statement (B4.2). Default
	 * false: most reports' summary() cards read stored metrics/snapshots, not a
	 * live in-range COUNT.
	 *
	 * @since 1.2.16
	 * @return bool
	 */
	public function needs_total_for_summary() {
		return false;
	}

	/**
	 * Whether this report renders customer cells that open the shared customer
	 * drawer. When true, report-page.php emits the drawer shell + template and
	 * the drawer assets are enqueued for the screen.
	 *
	 * Defaults true: customer cells open the shared drawer; aggregate reports
	 * without per-customer rows (e.g. Revenue's movement waterfall) opt out.
	 *
	 * @since 1.1.0
	 * @since 1.2.30 Default flipped from false to true (7 of 8 reports now use
	 *               the drawer; only SadAnalytics_Report_Revenue opts out).
	 * @return bool
	 */
	public function uses_customer_drawer() {
		return true;
	}

	/**
	 * value => label map for the shared `status` filter chip. Defaults to the
	 * subscription-status vocabulary (active / trialing / past_due / paused /
	 * cancelled / pending). Payment-oriented reports (Transactions) override this
	 * with their own status set so the chip and the WHERE builder agree.
	 *
	 * @since 1.1.0
	 * @return array<string,string>
	 */
	public function status_options() {
		$opts = array();
		foreach ( SadAnalytics_Subscription_Status::all_statuses() as $k => $v ) {
			$slug          = is_int( $k ) ? $v : $k;
			$opts[ $slug ] = SadAnalytics_Subscription_Status::label_for( $slug );
		}
		return $opts;
	}

	/**
	 * Default status filter applied when the URL carries no status param. Empty
	 * means "no default" (show all statuses). Reports that want a default (e.g.
	 * active) override this; the "all" chip sentinel lets the user escape it.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function default_status() {
		return '';
	}

	/**
	 * Whether this report honors the global saved range pref when no explicit
	 * range is in the URL. Return false to always land on this report's own
	 * default_range() regardless of the saved pref.
	 *
	 * @since 1.0.0
	 * @since 1.2.30 Docblock updated: the new-install special case this pref
	 *               interacted with was removed; no report currently overrides
	 *               this to false.
	 * @return bool
	 */
	public function respect_range_pref() {
		return true;
	}

	/**
	 * Resolve the effective status to filter on from sanitised filters. Returns ''
	 * (no filter) for the "all" sentinel and for an absent param when there is no
	 * default; otherwise the report's default (when absent) or the raw value. The
	 * WHERE builders still validate the result against their status vocabulary.
	 *
	 * @since 1.0.0
	 * @param array $filters Sanitised filters.
	 * @return string
	 */
	public function resolve_status( array $filters ) {
		$raw = isset( $filters[ SadAnalytics_Subscription_Status::URL_PARAM ] )
			? (string) $filters[ SadAnalytics_Subscription_Status::URL_PARAM ]
			: $this->default_status();
		return ( self::STATUS_ALL_SENTINEL === $raw ) ? '' : $raw;
	}

	/**
	 * Whether this report's status chip is the multi-select. Single-select
	 * reports keep resolve_status(); multi reports read resolve_statuses().
	 *
	 * @since 1.2.38
	 * @return bool
	 */
	public function status_filter_is_multi() {
		return false;
	}

	/**
	 * The effective status LIST: the param split on the separator (or the
	 * report's default when absent), lowercased, limited to status_options()
	 * keys, deduped, sorted. Empty means no filter ('all' sentinel, empty
	 * value, or no default). 'current' is accepted even though it is not a
	 * status_options() key: it is the dashboard drill-down's alias for
	 * SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES, never a checkbox.
	 *
	 * @since 1.2.38
	 * @param array $filters Sanitised filters.
	 * @return string[]
	 */
	public function resolve_statuses( array $filters ) {
		$raw = $this->resolve_status( $filters );
		if ( '' === $raw ) {
			return array();
		}
		$allowed = array_keys( $this->status_options() );
		$out     = array();
		foreach ( explode( self::STATUS_LIST_SEPARATOR, $raw ) as $slug ) {
			$slug = strtolower( trim( $slug ) );
			if ( SadAnalytics_Subscription_Status::CURRENT === $slug ) {
				// The alias the dashboard drill-down and bookmarks send: the
				// three subscriber statuses (no unpaid). Not a checkbox.
				foreach ( SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES as $member ) {
					$out[ $member ] = true;
				}
				continue;
			}
			if ( '' !== $slug && in_array( $slug, $allowed, true ) ) {
				$out[ $slug ] = true;
			}
		}
		$out = array_keys( $out );
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Distinct currency codes excluded from the last summary()/compute_rows() run.
	 *
	 * @since 1.2.7
	 * @var string[]
	 */
	protected $last_excluded = array();

	/**
	 * Translated "amounts excluded" caption for the last run, or '' when none.
	 *
	 * @since 1.2.7
	 * @return string
	 */
	public function excluded_note() {
		return SadAnalytics_Currency_Converter::excluded_note( $this->last_excluded );
	}

	/**
	 * Resolve the range + group + display currency for a set of sanitised filters.
	 *
	 * Single source of truth for the render paths (the AJAX/first-render
	 * query in SadAnalytics_Ajax_Handler::query_report() and the page template
	 * report-page.php), so their scopes can never drift apart.
	 *
	 * @since 1.1.0
	 * @param array $filters Sanitised filters.
	 * @return array {
	 *     @type string $preset   Resolved range/forward preset slug.
	 *     @type array  $dates    { start: 'Y-m-d', end: 'Y-m-d' }.
	 *     @type string $group    Resolved (whitelisted) group dimension.
	 *     @type string $currency Majority display currency.
	 * }
	 */
	public function resolve_context( array $filters ) {
		// No explicit range in the URL: forward surfaces keep their forward
		// default_range(); backward reports honor the user's saved range pref (via
		// default_preset(), falling back to the blanket Last-12-months default)
		// UNLESS respect_range_pref() is false, in which case they always land on
		// their own default_range() (used by reports that must ignore the saved
		// pref and default to a fixed range).
		if ( isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_RANGE ] ) && '' !== $filters[ SadAnalytics_Admin_Pages::URL_PARAM_RANGE ] ) {
			$preset = $filters[ SadAnalytics_Admin_Pages::URL_PARAM_RANGE ];
		} elseif ( $this->is_forward() || ! $this->respect_range_pref() ) {
			$preset = $this->default_range();
		} else {
			$preset = SadAnalytics_Report_Range::default_preset( $this->default_range() );
		}
		$cust_start = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_START ] ) ? $filters[ SadAnalytics_Admin_Pages::URL_PARAM_START ] : '';
		$cust_end   = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_END ] ) ? $filters[ SadAnalytics_Admin_Pages::URL_PARAM_END ] : '';

		$dates = $this->is_forward()
			? SadAnalytics_Report_Range::resolve_forward( $preset, $cust_start, $cust_end )
			: SadAnalytics_Report_Range::resolve_dates( $preset, $cust_start, $cust_end );

		$group = SadAnalytics_Report_Group::resolve(
			isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_GROUP ] ) ? $filters[ SadAnalytics_Admin_Pages::URL_PARAM_GROUP ] : '',
			$this->group_fields()
		);

		return array(
			'preset'   => $preset,
			'dates'    => $dates,
			'group'    => $group,
			'currency' => sadanalytics_get_majority_currency(),
		);
	}

	/**
	 * Compute rows in PHP for reports where produces_rows() returns false
	 * (e.g. the Revenue monthly-movement waterfall). Returns rows in the same
	 * shape the generic SELECT path would, so the table and JS are unchanged.
	 *
	 * @since 1.1.0
	 * @param array  $filters Sanitised filters.
	 * @param string $start   Range start 'Y-m-d'.
	 * @param string $end     Range end 'Y-m-d'.
	 * @param string $group   Resolved group dimension.
	 * @return array<int,array<string,mixed>>
	 */
	public function compute_rows( array $filters, $start, $end, $group ) {
		return array();
	}

	/**
	 * Column keys flagged `sum => true` in columns(), in display order. Single source
	 * of the "which columns are money totals" concept shared by column_totals(),
	 * row_totals() and the collapsible accordion.
	 *
	 * @since 1.2.22
	 * @return string[]
	 */
	public function sum_column_keys() {
		$keys = array();
		foreach ( $this->columns() as $k => $def ) {
			if ( ! empty( $def['sum'] ) ) {
				$keys[] = $k;
			}
		}
		return $keys;
	}

	/**
	 * How many rows match $filters + range, and what each money `sum` column adds
	 * up to over ALL of them, whichever page of the table is on screen: the figures
	 * of the "Grand total" and "Subtotal" rows, and the count behind the page links.
	 *
	 * One statement, over the report's own from/where and column expressions (the
	 * ones the listed rows come from) and the `sadanalytics_report_query_args` filter
	 * the list applies, so the totals always describe the rows the pages list.
	 * count_expression() is evaluated per group and currency here and the parts
	 * added up. Groups come in the order the collapsed accordion shows them.
	 *
	 * For a report that queries its rows (produces_rows()); row_totals() adds up
	 * rows already at hand.
	 *
	 * @since 1.3.5
	 * @param array  $filters Sanitised filters.
	 * @param string $start   Range start 'Y-m-d' (or '').
	 * @param string $end     Range end 'Y-m-d' (or '').
	 * @param string $group   Resolved dimension slug ('' for none).
	 * @return array See fold_totals().
	 */
	public function column_totals( array $filters, $start, $end, $group ) {
		global $wpdb;

		$exprs  = $this->select_expressions();
		$grp    = SadAnalytics_Report_Group::sql_fragment( $group, $this->range_basis(), $this );
		$select = ( '' !== $grp['select'] ) ? array( $grp['select'] ) : array();

		// Per-row currency: reports exposing a 'currency' select expression fold per
		// currency (all current reports do). The `%s` branch is a defensive fallback
		// for a hypothetical future report without one — it treats all amounts as
		// majority, as row_totals() does. The majority code is BOUND as a %s
		// placeholder (never interpolated), since sadanalytics_get_majority_currency()
		// passes through a public filter.
		$has_cur  = isset( $exprs['currency'] );
		$select[] = ( $has_cur ? '(' . $exprs['currency'] . ')' : '%s' ) . ' AS row_currency';
		$select[] = $this->count_expression() . ' AS cnt';
		foreach ( $this->sum_column_keys() as $k ) {
			$select[] = 'SUM(' . $exprs[ $k ] . ') AS sum_' . $k;  // $k is a code-defined column key (alnum/underscore).
		}

		list( $where, $args ) = $this->build_where( $filters, $start, $end );
		// Same extension point the list applies (ajax-handler query_report).
		list( $where, $args ) = apply_filters( 'sadanalytics_report_query_args', array( $where, $args ), $this->id(), $filters );
		$from                 = $this->from_sql( $group );

		$sql = 'SELECT ' . implode( ', ', $select ) . "
			{$from} WHERE 1=1 {$where}
			GROUP BY ";
		if ( '' !== $grp['select'] ) {
			// HEX(): the database's collation takes 'Gold' and 'gold' for one key;
			// the table, which compares them in PHP, lists two groups.
			$sql .= 'grp_key, HEX(grp_key), grp_sort, row_currency
			ORDER BY ' . SadAnalytics_Report_Group::group_order_by( $this->is_forward() || ! SadAnalytics_Report_Group::is_date_dimension( $group, $this ) );
		} else {
			$sql .= 'row_currency';
		}

		// Placeholder order: the SELECT's %s (currency, when used) precedes the WHERE
		// placeholders in the SQL string, so it binds first.
		$prep_args = $has_cur ? $args : array_merge( array( sadanalytics_get_majority_currency() ), $args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is SadAnalytics_Report_Group's sql_fragment() and group_order_by() and this report's select_expressions(), count_expression(), from_sql() and the WHERE the sadanalytics_report_query_args filter returns from build_where() (the report framework): table names and fixed fragments built from class constants, every value a placeholder bound by $prep_args, except that a select expression can carry mrr_contributing_sql()'s grace in days (an (int) cast) and Conversions' FROM inlines trial-role slugs from saved settings (each esc_sql( esc_like() )'d) and the capabilities meta key (esc_sql()'d) inside quotes.
		$rows = $wpdb->get_results( empty( $prep_args ) ? $sql : $wpdb->prepare( $sql, $prep_args ), ARRAY_A );

		return $this->fold_totals( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * column_totals() of rows already at hand, with no query: the list when one page
	 * holds all of it, or compute_rows()' rows.
	 *
	 * @since 1.3.5
	 * @param array $rows Every row the filters match, as the table lists them.
	 * @return array See fold_totals().
	 */
	public function row_totals( array $rows ) {
		$majority = sadanalytics_get_majority_currency();
		$sum_keys = $this->sum_column_keys();
		$units    = array();
		foreach ( $rows as $row ) {
			$unit = array(
				'grp_key'      => isset( $row['grp_key'] ) ? $row['grp_key'] : '',
				'row_currency' => isset( $row['currency'] ) ? $row['currency'] : $majority,
				'cnt'          => 1,
			);
			foreach ( $sum_keys as $k ) {
				$unit[ 'sum_' . $k ] = isset( $row[ $k ] ) ? $row[ $k ] : 0;
			}
			$units[] = $unit;
		}
		return $this->fold_totals( $units );
	}

	/**
	 * Total rows for the whole set and for each group in it.
	 *
	 * @since 1.3.5
	 * @param array $rows Rows carrying row_currency, cnt, a sum_<key> in native cents
	 *                    per money `sum` column and, when grouped, grp_key.
	 * @return array {
	 *     @type int                $count    Rows counted.
	 *     @type array<string,int>  $sums     Column key => majority cents.
	 *     @type string[]           $excluded Currencies with no exchange rate, left out of $sums.
	 *     @type array<string,array> $groups  Group key ('' when not grouped) => the same
	 *                                        three, for that group. In the rows' order.
	 * }
	 */
	private function fold_totals( array $rows ) {
		$rates  = SadAnalytics_Currency_Converter::load_rates();
		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ isset( $row['grp_key'] ) ? (string) $row['grp_key'] : '' ][] = $row;
		}

		$totals = $this->total_of( $rows, $rates );
		foreach ( $groups as $key => $group_rows ) {
			$groups[ $key ] = $this->total_of( $group_rows, $rates );
		}
		$totals['groups'] = $groups;
		return $totals;
	}

	/**
	 * Add rows up in their own currencies, then convert each currency's total once
	 * (SadAnalytics_Currency_Converter::sum_columns_by_currency()) -- what
	 * convert_summary_rows() does for the cards, so that a card adding up the same
	 * column over the same rows shows the same number. Each group's total is rounded
	 * on its own, by up to half a cent per foreign currency, so over many groups they
	 * can add up to a few cents more or less than the whole. No rows give no sums
	 * rather than zeros, so that a failed statement prints no "Grand total $0.00"
	 * under a page of money.
	 *
	 * @since 1.3.5
	 * @param array $rows  Rows as fold_totals() takes them.
	 * @param array $rates SadAnalytics_Currency_Converter::load_rates().
	 * @return array { count:int, sums:array<string,int>, excluded:string[] }
	 */
	private function total_of( array $rows, array $rates ) {
		if ( empty( $rows ) ) {
			return array( 'count' => 0, 'sums' => array(), 'excluded' => array() );
		}

		$sum_keys = $this->sum_column_keys();
		$count    = 0;
		$native   = array();
		foreach ( $rows as $row ) {
			$count += (int) $row['cnt'];
			$cur    = strtoupper( (string) $row['row_currency'] );
			if ( ! isset( $native[ $cur ] ) ) {
				$native[ $cur ] = array( 'cur' => $cur ) + array_fill_keys( $sum_keys, 0 );
			}
			foreach ( $sum_keys as $k ) {
				$native[ $cur ][ $k ] += (int) $row[ 'sum_' . $k ];
			}
		}

		$converter = new SadAnalytics_Currency_Converter( sadanalytics_get_majority_currency(), $rates );
		$sums      = $converter->sum_columns_by_currency( $native, $sum_keys );
		$excluded  = $sums['_excluded_currencies'];
		unset( $sums['_excluded_currencies'] );
		return array( 'count' => $count, 'sums' => $sums, 'excluded' => $excluded );
	}

	/**
	 * Per-group summary rows for a collapsible grouping (date buckets and tenure
	 * bands): label, row count, and the true majority-currency total for EACH money
	 * `sum` column across the whole group (not a page slice), from column_totals()'
	 * groups and in their order: date groups by report direction, tenure bands in
	 * their own fixed order. Capped at MAX_GROUPS. Powers the accordion only.
	 *
	 * @since 1.2.22
	 * @since 1.3.5 Built from column_totals(); accepts totals the caller already holds.
	 * @param array      $filters Sanitised filters.
	 * @param string     $start   Range start 'Y-m-d' (or '').
	 * @param string     $end     Range end 'Y-m-d' (or '').
	 * @param string     $group   Dimension slug (is_collapsible_dimension() true).
	 * @param array|null $totals  column_totals() for the same arguments, or null to read them here.
	 * @return array<int,array{grp_key:string,label:string,count:int,totals:array<string,int>,excluded:string[]}>
	 */
	public function group_aggregates( array $filters, $start, $end, $group, $totals = null ) {
		// Self-enforce the precondition: only a collapsible dimension with a SQL
		// fragment, on a report with a money column, is meaningful here.
		if ( ! SadAnalytics_Report_Group::is_collapsible_dimension( $group, $this )
			|| '' === SadAnalytics_Report_Group::sql_fragment( $group, $this->range_basis(), $this )['select']
			|| empty( $this->sum_column_keys() ) ) {
			return array();
		}

		if ( null === $totals ) {
			$totals = $this->column_totals( $filters, $start, $end, $group );
		}
		$out = array();
		foreach ( array_slice( $totals['groups'], 0, self::MAX_GROUPS, true ) as $key => $total ) {
			$out[] = array(
				'grp_key'  => (string) $key,
				'label'    => SadAnalytics_Report_Group::display_label( $group, (string) $key, $this ),
				'count'    => $total['count'],
				'totals'   => $total['sums'],
				'excluded' => $total['excluded'],
			);
		}
		return $out;
	}

	/**
	 * Convert grouped-by-currency query rows to majority cents and record the
	 * excluded currencies for the summary caption. Shared by report summary()
	 * methods so each one does not repeat the converter + last_excluded wiring.
	 *
	 * @since 1.2.11
	 * @param array    $rows       Rows from a GROUP BY currency query, each with a 'cur' column + the money columns.
	 * @param string[] $money_keys Money column keys to total.
	 * @param string   $currency   Majority currency; '' resolves to sadanalytics_get_majority_currency().
	 * @return array<string,int> money_key => majority cents (no '_excluded_currencies' key).
	 */
	protected function convert_summary_rows( array $rows, array $money_keys, $currency = '' ) {
		if ( '' === $currency ) {
			$currency = sadanalytics_get_majority_currency();
		}
		$converter           = new SadAnalytics_Currency_Converter( $currency );
		$money               = $converter->sum_columns_by_currency( $rows, $money_keys );
		$this->last_excluded = isset( $money['_excluded_currencies'] ) ? $money['_excluded_currencies'] : array();
		unset( $money['_excluded_currencies'] );
		return $money;
	}
}
