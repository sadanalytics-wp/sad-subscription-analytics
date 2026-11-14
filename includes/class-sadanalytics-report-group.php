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
	const GROUP_DUE_WEEK       = 'due_week';
	const GROUP_DUE_MONTH      = 'due_month';
	const GROUP_TYPE           = 'type';
	const GROUP_TENURE         = 'tenure';
	const GROUP_TENURE_BAND    = 'tenure_band';
	const GROUP_PAYMENT_METHOD = 'payment_method';
	const GROUP_TRIAL_SOURCE   = 'trial_source';
	const GROUP_REFERRAL       = 'referral';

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
	 * Fixed SQL fragment for a dimension. Contains NO user input.
	 *
	 * @since 1.1.0
	 * @param string $dimension One of GROUP_* (already whitelisted).
	 * @param string $date_col  Report-supplied date column for month grouping (code-defined).
	 * @return array { select: string, group_by: string, order_by: string } where
	 *               `select` exposes alias `grp_key` (and `grp_sort` for ordering).
	 */
	public static function sql_fragment( $dimension, $date_col = '' ) {
		$empty = array( 'select' => '', 'group_by' => '', 'order_by' => '' );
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
			case self::GROUP_DUE_MONTH:
				return array( 'select' => "DATE_FORMAT(s.current_period_end, '%Y-%m') AS grp_key, DATE_FORMAT(s.current_period_end, '%Y-%m') AS grp_sort", 'group_by' => "DATE_FORMAT(s.current_period_end, '%Y-%m')", 'order_by' => 'grp_sort ASC' );
			case self::GROUP_DUE_WEEK:
				return array( 'select' => "DATE_FORMAT(s.current_period_end, '%x-W%v') AS grp_key, DATE_FORMAT(s.current_period_end, '%x-W%v') AS grp_sort", 'group_by' => "DATE_FORMAT(s.current_period_end, '%x-W%v')", 'order_by' => 'grp_sort ASC' );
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
				// grp_key/grp_sort/group_by all use the single-char band index so the
				// CSV keyset (which orders by group_by) and the on-screen order agree;
				// display_label() maps the index to a localized label. Valid only where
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
	 * @param string $dimension Dimension slug.
	 * @param string $key       Raw group key from the row.
	 * @return string
	 */
	public static function display_label( $dimension, $key ) {
		if ( '' === (string) $key ) {
			return _x( '(none)', 'empty group label', 'sad-subscription-analytics' );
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
		if ( self::GROUP_MONTH === $dimension || self::GROUP_DUE_MONTH === $dimension ) {
			$ts = strtotime( (string) $key . '-15 12:00:00' );
			if ( $ts ) {
				return date_i18n( 'M Y', $ts );
			}
		}
		// Week groups store an ISO 'YYYY-Www' key; show "Week of M j" (Monday). Anchor
		// on the Monday at noon (offsets beyond UTC+12 may shift the label a day —
		// cosmetic only, accepted).
		if ( self::GROUP_DUE_WEEK === $dimension ) {
			$range = self::key_to_range( $dimension, (string) $key );
			if ( '' !== $range['start'] ) {
				$ts = strtotime( $range['start'] . ' 12:00:00' );
				if ( $ts ) {
					/* translators: %s: month + day, e.g. "Jul 27" */
					return sprintf( __( 'Week of %s', 'sad-subscription-analytics' ), date_i18n( 'M j', $ts ) );
				}
			}
		}
		return (string) $key;
	}

	/**
	 * Whether a dimension is a date bucket the collapsible accordion applies to.
	 *
	 * @since 1.2.22
	 * @param string $group Dimension slug.
	 * @return bool
	 */
	public static function is_date_dimension( $group ) {
		return in_array( (string) $group, array( self::GROUP_MONTH, self::GROUP_DUE_MONTH, self::GROUP_DUE_WEEK ), true );
	}

	/**
	 * Whether a dimension renders as a collapsed summary (accurate, un-paginated
	 * per-group count + totals) rather than the inline paginated grouped table. Date
	 * buckets and tenure bands qualify.
	 *
	 * @since 1.2.29
	 * @param string $group Dimension slug.
	 * @return bool
	 */
	public static function is_collapsible_dimension( $group ) {
		return self::is_date_dimension( $group ) || self::GROUP_TENURE_BAND === (string) $group;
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
	 * @param string $group   Date dimension slug.
	 * @param string $grp_key 'YYYY-MM' (month) or '%x-W%v' e.g. '2026-W31' (ISO week).
	 * @return array{start:string,end:string}
	 */
	public static function key_to_range( $group, $grp_key ) {
		$empty   = array( 'start' => '', 'end' => '' );
		$grp_key = (string) $grp_key;

		if ( self::GROUP_MONTH === $group || self::GROUP_DUE_MONTH === $group ) {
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

		if ( self::GROUP_DUE_WEEK === $group ) {
			if ( ! preg_match( '/^(\d{4})-W(\d{2})$/', $grp_key, $m ) ) {
				return $empty;
			}
			$iso_year = (int) $m[1];
			$iso_week = (int) $m[2];
			if ( $iso_week < 1 || $iso_week > 53 ) {
				return $empty;
			}
			try {
				$mon = new DateTime( 'now', new DateTimeZone( 'UTC' ) );
				$mon->setISODate( $iso_year, $iso_week );
				$sun = clone $mon;
				$sun->modify( '+6 days' );
			} catch ( Exception $e ) {
				return $empty;
			}
			return array( 'start' => $mon->format( 'Y-m-d' ), 'end' => $sun->format( 'Y-m-d' ) );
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
