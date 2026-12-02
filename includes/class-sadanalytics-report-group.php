<?php
/**
 * Whitelisted single-level group-by dimensions to SQL fragments + labels.
 *
 * Group-by SQL is never built from user input: resolve() whitelists the slug
 * against the report's allowed list, and sql_fragment() maps the slug to a
 * fixed, code-defined expression. The grouping column reference (e.g.
 * s.started_at) is supplied by the report class, not the request.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Group
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Group {

	const GROUP_NONE           = '';
	const GROUP_PLAN           = 'plan';
	const GROUP_STATUS         = 'status';
	const GROUP_PROVIDER       = 'provider';
	const GROUP_SOURCE         = 'source';
	const GROUP_INTERVAL       = 'interval';
	const GROUP_MONTH          = 'month';
	const GROUP_TYPE           = 'type';
	const GROUP_TENURE         = 'tenure';
	const GROUP_TENURE_BAND    = 'tenure_band';
	const GROUP_PAYMENT_METHOD = 'payment_method';
	const GROUP_TRIAL_SOURCE   = 'trial_source';
	const GROUP_REFERRAL       = 'referral';

	/**
	 * The dimensions this class defines. A report may supply another dimension
	 * through its group_* methods (SadAnalytics_Report::group_fragment() and
	 * siblings); for these it is never asked, so no report can change a core
	 * dimension.
	 *
	 * @since 1.3.3
	 */
	const CORE_DIMENSIONS = array(
		self::GROUP_PLAN,
		self::GROUP_STATUS,
		self::GROUP_PROVIDER,
		self::GROUP_SOURCE,
		self::GROUP_INTERVAL,
		self::GROUP_MONTH,
		self::GROUP_TYPE,
		self::GROUP_TENURE,
		self::GROUP_TENURE_BAND,
		self::GROUP_PAYMENT_METHOD,
		self::GROUP_TRIAL_SOURCE,
		self::GROUP_REFERRAL,
	);

	/**
	 * Whitelist a requested dimension against a report's allowed list.
	 *
	 * @since 1.1.0
	 * @param string|null $requested Raw request value.
	 * @param string[]    $allowed   Dimensions the report permits.
	 * @return string A safe dimension slug, or GROUP_NONE.
	 */
	public static function resolve( $requested, array $allowed ) {
		$requested = is_string( $requested ) ? $requested : '';
		if ( '' === $requested ) {
			return self::GROUP_NONE;
		}
		return in_array( $requested, $allowed, true ) ? $requested : self::GROUP_NONE;
	}

	/**
	 * Whether a report answers for a dimension: it is a SadAnalytics_Report and
	 * the dimension is neither GROUP_NONE (an ungrouped list stays ungrouped)
	 * nor one of CORE_DIMENSIONS.
	 *
	 * @since 1.3.3
	 * @param string     $dimension Dimension slug.
	 * @param mixed|null $report    The report asking, if any.
	 * @return bool
	 */
	private static function report_answers( $dimension, $report ) {
		$dimension = (string) $dimension;
		return $report instanceof SadAnalytics_Report
			&& self::GROUP_NONE !== $dimension
			&& ! in_array( $dimension, self::CORE_DIMENSIONS, true );
	}

	/**
	 * Fixed SQL fragment for a dimension. Contains NO user input.
	 *
	 * @since 1.1.0
	 * @since 1.3.3 Accepts the report, which supplies the fragment of a
	 *              dimension the core does not define (group_fragment()).
	 * @param string                   $dimension One of GROUP_* (already whitelisted).
	 * @param string                   $date_col  Report-supplied date column for month grouping (code-defined).
	 * @param SadAnalytics_Report|null $report    The report grouping, or null.
	 * @return array { select: string, group_by: string, order_by: string } where
	 *               `select` exposes alias `grp_key` (and `grp_sort` for ordering).
	 */
	public static function sql_fragment( $dimension, $date_col = '', $report = null ) {
		$empty = array( 'select' => '', 'group_by' => '', 'order_by' => '' );
		if ( self::report_answers( $dimension, $report ) ) {
			$fragment = $report->group_fragment( (string) $dimension, (string) $date_col );
			return ( is_array( $fragment ) && isset( $fragment['select'], $fragment['group_by'], $fragment['order_by'] ) ) ? $fragment : $empty;
		}
		switch ( $dimension ) {
			case self::GROUP_PLAN:
				return array( 'select' => "COALESCE(s.plan_name,'') AS grp_key, COALESCE(s.plan_name,'') AS grp_sort", 'group_by' => 's.plan_name', 'order_by' => 's.plan_name ASC' );
			case self::GROUP_STATUS:
				return array( 'select' => 's.status AS grp_key, s.status AS grp_sort', 'group_by' => 's.status', 'order_by' => 's.status ASC' );
			case self::GROUP_PROVIDER:
			case self::GROUP_SOURCE:
				return array( 'select' => "COALESCE(pr.provider_type,'') AS grp_key, COALESCE(pr.provider_type,'') AS grp_sort", 'group_by' => 'pr.provider_type', 'order_by' => 'pr.provider_type ASC' );
			case self::GROUP_INTERVAL:
				$days = 'COALESCE(NULLIF(s.interval_days,0), ' . SadAnalytics_Metrics_Calculator::billing_period_days_sql( 's' ) . ')';
				return array( 'select' => "{$days} AS grp_key, {$days} AS grp_sort", 'group_by' => $days, 'order_by' => 'grp_sort ASC' );
			case self::GROUP_PAYMENT_METHOD:
				return array( 'select' => "COALESCE(p.payment_method,'') AS grp_key, COALESCE(p.payment_method,'') AS grp_sort", 'group_by' => 'p.payment_method', 'order_by' => 'p.payment_method ASC' );
			case self::GROUP_TYPE:
				return array( 'select' => "IF(p.is_subscription_payment=1,'recurring','single_payment') AS grp_key, p.is_subscription_payment AS grp_sort", 'group_by' => 'p.is_subscription_payment', 'order_by' => 'p.is_subscription_payment DESC' );
			case self::GROUP_MONTH:
				if ( '' === $date_col ) {
					return $empty;
				}
				return array( 'select' => "DATE_FORMAT({$date_col}, '%Y-%m') AS grp_key, DATE_FORMAT({$date_col}, '%Y-%m') AS grp_sort", 'group_by' => "DATE_FORMAT({$date_col}, '%Y-%m')", 'order_by' => 'grp_sort ASC' );
			case self::GROUP_TENURE:
				// "new" vs "returning" — shared expression
				// (SadAnalytics_Report_Transactions::tenure_sql()) so it cannot drift from
				// the report's `tenure_key` column; repeated here (rather than
				// reusing the `tenure_key` SELECT alias) because MySQL forbids
				// reusing a SELECT alias inside the same SELECT list. Valid only
				// where the FROM exposes the `p` payments alias, i.e. the
				// Transactions report (the only report listing GROUP_TENURE).
				$tenure = SadAnalytics_Report_Transactions::tenure_sql();
				return array( 'select' => "{$tenure} AS grp_key, {$tenure} AS grp_sort", 'group_by' => $tenure, 'order_by' => 'grp_sort ASC' );
			case self::GROUP_TENURE_BAND:
				// Churn-tenure distribution: bucket whole-day tenure into fixed bands.
				// grp_key/grp_sort/group_by all use the single-char band index, so all
				// three sort in the same band order; display_label() maps the index to a localized label. Valid only where
				// the FROM exposes the `s` subscriptions alias (Subscriptions report).
				// NOTE: the index set + boundaries here are paired with the label map
				// in display_label()'s GROUP_TENURE_BAND branch -- keep the two in sync.
				$td  = SadAnalytics_Report_Subscriptions::tenure_days_sql( 's' );
				$idx = "CASE
					WHEN ({$td}) IS NULL THEN '9'
					WHEN ({$td}) < 90  THEN '0'
					WHEN ({$td}) < 180 THEN '1'
					WHEN ({$td}) < 365 THEN '2'
					WHEN ({$td}) < 730 THEN '3'
					ELSE '4' END";
				return array( 'select' => "{$idx} AS grp_key, {$idx} AS grp_sort", 'group_by' => $idx, 'order_by' => 'grp_sort ASC' );
			case self::GROUP_TRIAL_SOURCE:
				// 'both' / 'provider' / 'wordpress' from the conv.* flags. Valid
				// only where the FROM exposes the conv derived table (Conversions).
				// Shared expression so it cannot drift from the report's column.
				$ts = SadAnalytics_Trial_Source::sql_case_expr();
				return array( 'select' => "{$ts} AS grp_key, {$ts} AS grp_sort", 'group_by' => $ts, 'order_by' => 'grp_sort ASC' );
			case self::GROUP_REFERRAL:
				// Admin-managed referral-source value on the customer row itself
				// (not a joined table). NULLIF collapses a stored empty string the
				// same way as a NULL column, so both land in the single "(none)"
				// bucket the base display_label() empty-key check already renders.
				// Valid only where the FROM exposes the `c` customers alias
				// (the Customers report — the only report listing GROUP_REFERRAL).
				$ref = "COALESCE(NULLIF(c.referral_source, ''), '')";
				return array( 'select' => "{$ref} AS grp_key, {$ref} AS grp_sort", 'group_by' => $ref, 'order_by' => 'grp_sort ASC' );
			default:
				return $empty;
		}
	}

	/**
	 * Display label for a group key value (WP-touching for interval / empty).
	 *
	 * @since 1.1.0
	 * @since 1.3.3 Accepts the report, which labels a key of a dimension the
	 *              core does not define (group_label()); the empty key keeps
	 *              the core label.
	 * @param string                   $dimension Dimension slug.
	 * @param string                   $key       Raw group key from the row.
	 * @param SadAnalytics_Report|null $report    The report grouping, or null.
	 * @return string
	 */
	public static function display_label( $dimension, $key, $report = null ) {
		if ( '' === (string) $key ) {
			return _x( '(none)', 'empty group label', 'sad-subscription-analytics' );
		}
		if ( self::report_answers( $dimension, $report ) ) {
			$label = $report->group_label( (string) $dimension, (string) $key );
			return is_string( $label ) ? $label : (string) $key;
		}
		if ( self::GROUP_INTERVAL === $dimension ) {
			return SadAnalytics_Pattern_Detector::format_interval_label( (int) $key );
		}
		if ( self::GROUP_TRIAL_SOURCE === $dimension ) {
			return SadAnalytics_Trial_Source::label_for( (string) $key );
		}
		if ( self::GROUP_TENURE_BAND === $dimension ) {
			// Index -> label. Paired with the band CASE in sql_fragment()'s
			// GROUP_TENURE_BAND branch -- keep the index set in sync with it.
			$bands = array(
				'0' => __( 'Under 3 months', 'sad-subscription-analytics' ),
				'1' => __( '3-6 months', 'sad-subscription-analytics' ),
				'2' => __( '6-12 months', 'sad-subscription-analytics' ),
				'3' => __( '1-2 years', 'sad-subscription-analytics' ),
				'4' => __( '2 years+', 'sad-subscription-analytics' ),
				'9' => _x( 'Unknown', 'tenure band with no start date', 'sad-subscription-analytics' ),
			);
			return isset( $bands[ (string) $key ] ) ? $bands[ (string) $key ] : (string) $key;
		}
		// Month groups store a 'YYYY-MM' key; show it as a localized "Mon YYYY"
		// (e.g. "Oct 2025"). Parse mid-month so the site GMT offset can never
		// shift the label into an adjacent month.
		if ( self::GROUP_MONTH === $dimension ) {
			$ts = strtotime( (string) $key . '-15 12:00:00' );
			if ( $ts ) {
				return date_i18n( 'M Y', $ts );
			}
		}
		return (string) $key;
	}

	/**
	 * Whether a dimension is a date bucket the collapsible accordion applies to.
	 *
	 * @since 1.2.22
	 * @since 1.3.3 Accepts the report, which answers for a dimension the core
	 *              does not define (group_is_date()).
	 * @param string                   $group  Dimension slug.
	 * @param SadAnalytics_Report|null $report The report grouping, or null.
	 * @return bool
	 */
	public static function is_date_dimension( $group, $report = null ) {
		if ( self::report_answers( $group, $report ) ) {
			return true === $report->group_is_date( (string) $group );
		}
		return self::GROUP_MONTH === (string) $group;
	}

	/**
	 * Whether a dimension renders as a collapsed summary (accurate, un-paginated
	 * per-group count + totals) rather than the inline paginated grouped table. Date
	 * buckets and tenure bands qualify.
	 *
	 * @since 1.2.29
	 * @since 1.3.3 Accepts the report (see is_date_dimension()).
	 * @param string                   $group  Dimension slug.
	 * @param SadAnalytics_Report|null $report The report grouping, or null.
	 * @return bool
	 */
	public static function is_collapsible_dimension( $group, $report = null ) {
		return self::is_date_dimension( $group, $report ) || self::GROUP_TENURE_BAND === (string) $group;
	}

	/**
	 * First-column header for the collapsed summary table, by dimension.
	 *
	 * @since 1.2.29
	 * @param string $group Dimension slug.
	 * @return string
	 */
	public static function summary_col_label( $group ) {
		return ( self::GROUP_TENURE_BAND === (string) $group )
			? __( 'Tenure', 'sad-subscription-analytics' )
			: __( 'Period', 'sad-subscription-analytics' );
	}

	/**
	 * Map a date group key to its calendar [start, end] bounds ('Y-m-d'), used to
	 * scope an expand request to exactly that group's rows. Returns empty strings for
	 * an unparseable or empty key (e.g. the NULL-date '' bucket), which the caller
	 * treats as "not expandable".
	 *
	 * @since 1.2.22
	 * @since 1.3.3 Accepts the report, which maps a key of a dimension the core
	 *              does not define (group_key_to_range()).
	 * @param string                   $group   Date dimension slug.
	 * @param string                   $grp_key 'YYYY-MM' (month).
	 * @param SadAnalytics_Report|null $report  The report grouping, or null.
	 * @return array{start:string,end:string}
	 */
	public static function key_to_range( $group, $grp_key, $report = null ) {
		$empty   = array( 'start' => '', 'end' => '' );
		$grp_key = (string) $grp_key;

		if ( self::report_answers( $group, $report ) ) {
			$range = $report->group_key_to_range( (string) $group, $grp_key );
			return ( is_array( $range ) && isset( $range['start'], $range['end'] ) ) ? array( 'start' => (string) $range['start'], 'end' => (string) $range['end'] ) : $empty;
		}

		if ( self::GROUP_MONTH === $group ) {
			if ( ! preg_match( '/^(\d{4})-(\d{2})$/', $grp_key, $m ) ) {
				return $empty;
			}
			$year  = (int) $m[1];
			$month = (int) $m[2];
			if ( $month < 1 || $month > 12 ) {
				return $empty;
			}
			$last = (int) gmdate( 't', gmmktime( 0, 0, 0, $month, 1, $year ) );
			return array( 'start' => sprintf( '%04d-%02d-01', $year, $month ), 'end' => sprintf( '%04d-%02d-%02d', $year, $month, $last ) );
		}

		return $empty;
	}

	/**
	 * ORDER BY for the collapsed group list, by report direction.
	 *
	 * @since 1.2.22
	 * @param bool $is_forward Whether the report uses a forward window.
	 * @return string
	 */
	public static function group_order_by( $is_forward ) {
		return $is_forward ? 'grp_sort ASC' : 'grp_sort DESC';
	}
}
