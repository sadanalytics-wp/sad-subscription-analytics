<?php
/**
 * Report range: presets, custom day ranges, forward windows, previous-period.
 *
 * The canonical range resolver for the reporting surface. Pure-logic core
 * (resolve_dates / previous_period / resolve_forward / resolve_default_from) is
 * unit-tested without WordPress.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Range
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Range {

	const PRESET_THIS_MONTH   = 'this-month';
	const PRESET_LAST_30      = 'last-30';
	const PRESET_THIS_QUARTER = 'this-quarter';
	const PRESET_THIS_YEAR    = 'this-year';
	const PRESET_LAST_12      = 'last-12';
	const PRESET_ALL_TIME     = 'all-time';
	const PRESET_CUSTOM       = 'custom';

	/** Open lower bound for the "All time" preset (everything up to today). */
	const ALL_TIME_START = '1970-01-01';

	const FWD_NEXT_7  = 'next-7';
	const FWD_NEXT_30 = 'next-30';
	const FWD_NEXT_90 = 'next-90';
	const FWD_CUSTOM  = 'custom';

	/** Comparison bases for the hero/flow-band "compare to" control. */
	const CMP_PREVIOUS = 'previous';
	const CMP_YEAR_AGO = 'year-ago';
	const CMP_CUSTOM   = 'compare-custom';

	/**
	 * Backward presets, in display order.
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	public static function all_presets() {
		return array(
			self::PRESET_THIS_MONTH,
			self::PRESET_LAST_30,
			self::PRESET_THIS_QUARTER,
			self::PRESET_THIS_YEAR,
			self::PRESET_LAST_12,
			self::PRESET_ALL_TIME,
			self::PRESET_CUSTOM,
		);
	}

	/**
	 * Forward presets for the Upcoming surface.
	 *
	 * @since 1.1.0
	 * @return string[]
	 */
	public static function all_forward() {
		return array( self::FWD_NEXT_7, self::FWD_NEXT_30, self::FWD_NEXT_90, self::FWD_CUSTOM );
	}

	/**
	 * Comparison bases for the hero/flow-band "Compare to" control. Single
	 * source for the two AJAX handlers that validate an incoming basis
	 * (SadAnalytics_Ajax_Handler::handle_get_hero_compare() / resolve_flow_range())
	 * so they can't drift on which bases are recognised.
	 *
	 * @since 1.2.24
	 * @return string[]
	 */
	public static function all_comparison_bases() {
		return array( self::CMP_PREVIOUS, self::CMP_YEAR_AGO, self::CMP_CUSTOM );
	}

	/**
	 * Resolve a backward range slug (or custom bounds) to a UTC start/end pair.
	 *
	 * @since 1.1.0
	 * @param string   $slug  One of PRESET_*.
	 * @param string   $start Custom start 'Y-m-d' (used only when slug = custom).
	 * @param string   $end   Custom end 'Y-m-d' (used only when slug = custom).
	 * @param int|null $now   Optional Unix timestamp for testing; defaults to time().
	 * @return array { start: 'Y-m-d', end: 'Y-m-d' }
	 */
	public static function resolve_dates( $slug, $start = '', $end = '', $now = null ) {
		$now   = ( null === $now ) ? time() : (int) $now;
		$today = gmdate( 'Y-m-d', $now );

		switch ( (string) $slug ) {
			case self::PRESET_THIS_MONTH:
				return array( 'start' => gmdate( 'Y-m-01', $now ), 'end' => $today );
			case self::PRESET_THIS_QUARTER:
				$q_first_month = ( (int) floor( ( (int) gmdate( 'n', $now ) - 1 ) / 3 ) ) * 3 + 1;
				$qs            = gmmktime( 0, 0, 0, $q_first_month, 1, (int) gmdate( 'Y', $now ) );
				return array( 'start' => gmdate( 'Y-m-d', $qs ), 'end' => $today );
			case self::PRESET_THIS_YEAR:
				return array( 'start' => gmdate( 'Y-01-01', $now ), 'end' => $today );
			case self::PRESET_LAST_12:
				// Calendar year, not a fixed 365 days, so a leap year in the window
				// does not shift the start by a day.
				return array( 'start' => gmdate( 'Y-m-d', strtotime( '-1 year', $now ) ), 'end' => $today );
			case self::PRESET_ALL_TIME:
				return array( 'start' => self::ALL_TIME_START, 'end' => $today );
			case self::PRESET_CUSTOM:
				$valid = self::valid_ymd( $start ) && self::valid_ymd( $end );
				if ( ! $valid ) {
					return self::resolve_dates( self::PRESET_LAST_30, '', '', $now );
				}
				if ( strtotime( $start . ' UTC' ) > strtotime( $end . ' UTC' ) ) {
					$tmp   = $start;
					$start = $end;
					$end   = $tmp;
				}
				return array( 'start' => $start, 'end' => $end );
			case self::PRESET_LAST_30:
			default:
				return array( 'start' => gmdate( 'Y-m-d', $now - 30 * DAY_IN_SECONDS ), 'end' => $today );
		}
	}

	/**
	 * Resolve a forward window (the Dashboard's "Renewals coming up" band, or a
	 * report that looks forward).
	 *
	 * The window spans [today .. today + N days] so "Next 30 days" reaches the
	 * 30-day boundary, mirroring the backward "Last 30 days" (now - 30 .. now).
	 *
	 * @since 1.1.0
	 * @param string   $slug  One of FWD_*.
	 * @param string   $start Custom start 'Y-m-d'.
	 * @param string   $end   Custom end 'Y-m-d'.
	 * @param int|null $now   Optional timestamp for testing.
	 * @return array { start: 'Y-m-d', end: 'Y-m-d' }
	 */
	public static function resolve_forward( $slug, $start = '', $end = '', $now = null ) {
		$now   = ( null === $now ) ? time() : (int) $now;
		$today = gmdate( 'Y-m-d', $now );
		$days  = array(
			self::FWD_NEXT_7  => 7,
			self::FWD_NEXT_30 => 30,
			self::FWD_NEXT_90 => 90,
		);
		if ( self::FWD_CUSTOM === (string) $slug && self::valid_ymd( $start ) && self::valid_ymd( $end ) ) {
			return array( 'start' => $start, 'end' => $end );
		}
		$n = isset( $days[ $slug ] ) ? $days[ $slug ] : 30;
		return array( 'start' => $today, 'end' => gmdate( 'Y-m-d', $now + $n * DAY_IN_SECONDS ) );
	}

	/**
	 * The equal-length period immediately preceding [$start,$end].
	 *
	 * @since 1.1.0
	 * @param string $start 'Y-m-d'.
	 * @param string $end   'Y-m-d'.
	 * @return array { start: 'Y-m-d', end: 'Y-m-d' }
	 */
	public static function previous_period( $start, $end ) {
		$s    = strtotime( $start . ' UTC' );
		$e    = strtotime( $end . ' UTC' );
		$span = max( 0, (int) round( ( $e - $s ) / DAY_IN_SECONDS ) );
		$prev_end   = $s - DAY_IN_SECONDS;
		$prev_start = $prev_end - $span * DAY_IN_SECONDS;
		return array( 'start' => gmdate( 'Y-m-d', $prev_start ), 'end' => gmdate( 'Y-m-d', $prev_end ) );
	}

	/**
	 * Resolve the comparison window for a current [start,end] range and a basis.
	 * Partial-period aware: if the current period end is in the future (incomplete,
	 * e.g. "this month"), the comparison is truncated to the same elapsed days.
	 *
	 * ⚠ `$range` AND `$custom` ARE TWO DIFFERENT WINDOWS AND ARE DELIBERATELY NOT
	 * MERGED. `$range` is the window being viewed; `$custom` is the explicit
	 * comparison window a CMP_CUSTOM basis overrides it with. Folding them into
	 * one array would put two `start`/`end` pairs under one name -- which is the
	 * shape task 59 exists to remove, not create.
	 *
	 * @since 1.2.24
	 * @since 1.2.34 The current window's preset/start/end are taken as one
	 *               `$range` array rather than three positional strings
	 *               (phase-5 task 59).
	 * @since 1.3.0 `label` is short_label(), not label().
	 * @param array    $range   Current window: { preset: string (informational),
	 *                          start: string Y-m-d, end: string Y-m-d }.
	 * @param string   $basis   CMP_PREVIOUS | CMP_YEAR_AGO | CMP_CUSTOM.
	 * @param array    $custom  For CMP_CUSTOM: ['start'=>Y-m-d,'end'=>Y-m-d].
	 * @param int|null $now     Test seam; defaults to time().
	 * @return array{start:string,end:string,label:string}
	 */
	public static function comparison_window( array $range, $basis, array $custom = array(), $now = null ) {
		// ⚠ READ HARD, NOT `isset( ... ) ? ... : ''`. `$preset` was a REQUIRED
		// positional parameter -- omitting it was an ArgumentCountError -- and it
		// is not inert: it is published in the `sadanalytics_comparison_window` filter
		// payload below, whose shape `docs/reference.md` documents to third
		// parties. A silent '' would hand every listener an empty preset instead
		// of failing the caller. All seven call sites pass it.
		$preset  = $range['preset'];
		$start   = $range['start'];
		$end     = $range['end'];
		$now     = ( null === $now ) ? time() : (int) $now;
		$today   = gmdate( 'Y-m-d', $now );
		$eff_end = ( $end > $today ) ? $today : $end;

		$c_start = isset( $custom['start'] ) ? (string) $custom['start'] : '';
		$c_end   = isset( $custom['end'] ) ? (string) $custom['end'] : '';

		if ( self::CMP_CUSTOM === $basis && self::valid_ymd( $c_start ) && self::valid_ymd( $c_end ) ) {
			$win = array( 'start' => $c_start, 'end' => $c_end );
		} elseif ( self::CMP_YEAR_AGO === $basis ) {
			$win = array(
				'start' => self::shift_months_clamped( $start, -12 ),
				'end'   => self::shift_months_clamped( $eff_end, -12 ),
			);
		} elseif ( self::PRESET_THIS_MONTH === $preset || self::PRESET_ALL_TIME === $preset ) {
			// Month-on-month: shift both bounds back one calendar month,
			// mirroring the year-ago branch above. For THIS MONTH the equal-span
			// window is the wrong shape -- on the 10th it would compare the
			// 1st-10th against the 21st-30th of last month instead of the
			// 1st-10th, which is not the comparison this view is for.
			//
			// ⚠ ALL TIME IS HERE FOR A DIFFERENT REASON, AND OMITTING IT WAS A
			// REGRESSION. Its start is a FIXED FLOOR (ALL_TIME_START), not a real
			// data boundary, so the equal-length window before it is the 57 years
			// before 1970 -- an empty span that captions as "vs 9 May 1913 to
			// 31 December 1969" and measures everything against nothing. With the
			// floor pinned, shifting a month makes the delta read as "what
			// changed in the last month", which is the only question an
			// open-ended view can be asking. @since 1.2.35
			$win = array(
				'start' => self::shift_months_clamped( $start, -1 ),
				'end'   => self::shift_months_clamped( $eff_end, -1 ),
			);
		} else {
			// ⚠ EVERY OTHER RANGE GETS THE EQUAL-LENGTH WINDOW IMMEDIATELY
			// BEFORE, AND UNTIL 1.2.35 IT DID NOT. The month-on-month shift
			// above was applied to EVERY window length, so a Last-12-months view
			// was compared against a window sharing ELEVEN of its twelve months.
			// Found on PDW in production: the dashboard read "New customers
			// -5 (17.9%) vs 24 July 2025 to 24 July 2026" while showing
			// 25 Aug 2025 to 24 Aug 2026. That is a WRONG NUMBER, not a wrong
			// caption -- the delta was between two nearly identical windows.
			//
			// The two shapes are each right for their own view and neither is
			// right for the other, so the choice is made on the PRESET rather
			// than on the dates. Deciding from the span instead would misjudge a
			// 7-day window that happens to sit inside one calendar month.
			//
			// $eff_end, not $end: an incomplete current window still compares
			// against an equally incomplete span, so a part-finished period is
			// never measured against a whole one.
			$win = self::previous_period( $start, $eff_end );
		}

		/**
		 * Filter the resolved comparison window.
		 *
		 * @since 1.2.24
		 * @param array $win  The {start,end} window.
		 * @param array $args Context: preset, start, end (effective), basis.
		 */
		$win = (array) apply_filters(
			'sadanalytics_comparison_window',
			$win,
			array( 'preset' => $preset, 'start' => $start, 'end' => $eff_end, 'basis' => $basis )
		);
		// Short, because the Dashboard shows it beside its "Compare to"
		// dropdown (1.3.0).
		$win['label'] = self::short_label( $win['start'], $win['end'] );
		return $win;
	}

	/**
	 * Shift a Y-m-d date back (or forward) by whole calendar months, clamping the
	 * day to the target month's length so a month-end date never overflows into
	 * the next month (e.g. 2026-07-31 shifted -1 month is 2026-06-30, not an
	 * overflow to 2026-07-01 via naive `strtotime( '-1 month' )` arithmetic).
	 * Used by comparison_window() for both the month-on-month (-1) and
	 * year-on-year (-12) bounds.
	 *
	 * @since 1.2.24
	 * @param string $ymd    Source date 'Y-m-d'.
	 * @param int    $months Number of months to shift (negative = back).
	 * @return string Shifted 'Y-m-d', day clamped to the target month's length.
	 */
	private static function shift_months_clamped( $ymd, $months ) {
		$ts    = strtotime( $ymd . ' UTC' );
		$day   = (int) gmdate( 'j', $ts );
		// Shifting the FIRST of the month never overflows (day 1 always exists),
		// so this intermediate step is always exact.
		$first = strtotime( gmdate( 'Y-m-01', $ts ) . ' ' . (int) $months . ' months UTC' );
		$last  = (int) gmdate( 't', $first ); // Days in the target month.
		$clamp = min( $day, $last );
		return gmdate( 'Y-m', $first ) . '-' . sprintf( '%02d', $clamp );
	}

	/**
	 * The baseline month (Y-m-01) for a hero comparison basis. A YYYY-MM custom pick
	 * is accepted (the month control emits YYYY-MM, not YYYY-MM-DD).
	 *
	 * @since 1.2.24
	 * @since 1.3.0 Checks the pick through valid_ymd(), so a trailing newline is
	 *              refused here too.
	 * @param string $basis         CMP_PREVIOUS | CMP_YEAR_AGO | CMP_CUSTOM.
	 * @param string $current_month Y-m-01.
	 * @param string $chosen        Chosen YYYY-MM (CMP_CUSTOM).
	 * @return string Y-m-01.
	 */
	public static function baseline_month( $basis, $current_month, $chosen = '' ) {
		if ( self::CMP_CUSTOM === $basis && self::valid_ymd( $chosen . '-01' ) ) {
			return $chosen . '-01';
		}
		$mods = ( self::CMP_YEAR_AGO === $basis ) ? '-1 year' : '-1 month';
		return gmdate( 'Y-m-01', strtotime( $current_month . ' ' . $mods . ' UTC' ) );
	}

	/**
	 * Resolve the default range slug (pure).
	 *
	 * Every backward-looking date control defaults to "Last 12 months" unless the
	 * user has picked something else (which stays sticky). There is no longer a
	 * new-install special case: install age is not a factor.
	 *
	 * @since 1.1.0
	 * @since 1.2.30 Removed the $install_age_days parameter and the new-install
	 *               "This month" special case; $page_default now defaults to
	 *               PRESET_LAST_12 (was PRESET_LAST_30).
	 * @since 1.2.31 Recorded here (no signature change this round): the
	 *               surviving two-parameter signature is covered by
	 *               tests/test-report-range.php. No back-compat wrapper: there
	 *               are no third-party consumers before the wp.org launch.
	 * @param string|null $user_pref    Stored pref ('' / null = unset).
	 * @param string      $page_default Fallback preset when there is no valid saved pref.
	 * @return string
	 */
	public static function resolve_default_from( $user_pref, $page_default = self::PRESET_LAST_12 ) {
		if ( null !== $user_pref && '' !== $user_pref && in_array( $user_pref, self::all_presets(), true ) ) {
			return $user_pref;
		}
		return $page_default;
	}

	/**
	 * Resolve the default backward preset for the current request (WP-touching).
	 *
	 * Wraps the pure resolve_default_from() with a live read of the current
	 * user's saved date_range preference (sticky range). Backward presets only;
	 * forward surfaces keep their own default_range().
	 *
	 * @since 1.1.0
	 * @since 1.2.30 Dropped the install-age read (new-install special case removed);
	 *               $page_default now defaults to PRESET_LAST_12 (was PRESET_LAST_30).
	 * @param string $page_default Fallback preset when there is no saved pref.
	 * @return string A backward PRESET_* slug.
	 */
	public static function default_preset( $page_default = self::PRESET_LAST_12 ) {
		$pref = '';
		if ( function_exists( 'get_current_user_id' ) && class_exists( 'SadAnalytics_User_Pref' ) ) {
			$stored = SadAnalytics_User_Pref::get( get_current_user_id(), SadAnalytics_User_Pref::KEY_DATE_RANGE, '' );
			$pref   = is_string( $stored ) ? $stored : '';
		}
		return self::resolve_default_from( $pref, $page_default );
	}

	/**
	 * Human-readable label for a resolved range. WP-touching (date_i18n).
	 *
	 * @since 1.1.0
	 * @param string $start 'Y-m-d'.
	 * @param string $end   'Y-m-d'.
	 * @return string
	 */
	public static function label( $start, $end ) {
		$fmt = get_option( 'date_format' );
		return sprintf(
			/* translators: 1: range start date 2: range end date */
			_x( '%1$s to %2$s', 'date range label', 'sad-subscription-analytics' ),
			date_i18n( $fmt, strtotime( $start . ' UTC' ) ),
			date_i18n( $fmt, strtotime( $end . ' UTC' ) )
		);
	}

	/**
	 * The site's date format with the full month name ("F") shortened ("M"),
	 * so dates stay compact and keep the site's order ("Oct 17, 2026", or
	 * "17 Oct 2026").
	 *
	 * @since 1.3.0
	 * @return string A date() format.
	 */
	public static function short_date_format() {
		return str_replace( 'F', 'M', (string) get_option( 'date_format' ) );
	}

	/**
	 * Compact label for a resolved range, for captions with little room: the
	 * site's date format with the full month name ("F") shortened ("M"), so the
	 * order still follows the site ("Oct 16, 2024 – Oct 16, 2025", or
	 * "16 Oct 2024 – 16 Oct 2025").
	 *
	 * A range from the "All time" floor, or from before it, as the comparison window of
	 * "All time" is, names only its end ("Up to Oct 16, 2025"): nobody chose the floor,
	 * and nothing happened on it.
	 *
	 * @since 1.3.0
	 * @since 1.3.5 "Up to" for a range from the "All time" floor.
	 * @param string $start 'Y-m-d'.
	 * @param string $end   'Y-m-d'.
	 * @return string
	 */
	public static function short_label( $start, $end ) {
		$fmt = self::short_date_format();
		if ( self::starts_at_floor( $start ) ) {
			/* translators: %s: range end date, with a short month name. The range is "All time", so it has no start date. */
			return sprintf( _x( 'Up to %s', 'short date range label', 'sad-subscription-analytics' ), date_i18n( $fmt, strtotime( $end . ' UTC' ) ) );
		}
		return sprintf(
			/* translators: 1: range start date 2: range end date, both with short month names */
			_x( '%1$s – %2$s', 'short date range label', 'sad-subscription-analytics' ),
			date_i18n( $fmt, strtotime( $start . ' UTC' ) ),
			date_i18n( $fmt, strtotime( $end . ' UTC' ) )
		);
	}

	/**
	 * Whether a range starts at the "All time" floor, or before it: a start that is no
	 * date of its own, only "from the first data".
	 *
	 * @since 1.3.5
	 * @param string $start 'Y-m-d'.
	 * @return bool
	 */
	public static function starts_at_floor( $start ) {
		return $start <= self::ALL_TIME_START;
	}

	/**
	 * The start date a page shows or links to for a range: none for "All time", whose
	 * start is the floor and not a date.
	 *
	 * @since 1.3.5
	 * @param string $preset One of PRESET_*.
	 * @param string $start  'Y-m-d', or ''.
	 * @return string
	 */
	public static function shown_start( $preset, $start ) {
		return self::PRESET_ALL_TIME === $preset ? '' : $start;
	}

	/**
	 * Preset slug => short human label ("This month", "Last 30 days", ...).
	 * Single source shared by the range-picker button/rows and the dashboard
	 * "Over a period / Looking ahead" tags. Covers backward + forward presets.
	 *
	 * @since 1.1.0
	 * @return array<string,string>
	 */
	public static function preset_labels() {
		return array(
			self::PRESET_THIS_MONTH   => __( 'This month', 'sad-subscription-analytics' ),
			self::PRESET_LAST_30      => __( 'Last 30 days', 'sad-subscription-analytics' ),
			self::PRESET_THIS_QUARTER => __( 'This quarter', 'sad-subscription-analytics' ),
			self::PRESET_THIS_YEAR    => __( 'This year', 'sad-subscription-analytics' ),
			self::PRESET_LAST_12      => __( 'Last 12 months', 'sad-subscription-analytics' ),
			self::PRESET_ALL_TIME     => __( 'All time', 'sad-subscription-analytics' ),
			self::FWD_NEXT_7          => __( 'Next 7 days', 'sad-subscription-analytics' ),
			self::FWD_NEXT_30         => __( 'Next 30 days', 'sad-subscription-analytics' ),
			self::FWD_NEXT_90         => __( 'Next 90 days', 'sad-subscription-analytics' ),
			self::PRESET_CUSTOM       => __( 'Custom', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Display label for the currently selected range. Returns the preset name,
	 * or the explicit "start to end" date range when the preset is custom.
	 *
	 * @since 1.1.0
	 * @param string $preset One of PRESET_* / FWD_*.
	 * @param string $start  'Y-m-d' (used only for custom).
	 * @param string $end    'Y-m-d' (used only for custom).
	 * @return string
	 */
	public static function preset_label( $preset, $start = '', $end = '' ) {
		if ( self::PRESET_CUSTOM === $preset && self::valid_ymd( $start ) && self::valid_ymd( $end ) ) {
			return self::label( $start, $end );
		}
		$labels = self::preset_labels();
		return isset( $labels[ $preset ] ) ? $labels[ $preset ] : '';
	}

	/**
	 * Caption shown under the report summary when the "All time" range is active,
	 * naming the earliest date data is available from (the import floor) so the
	 * label does not imply data from before the first sync. Empty when no earliest
	 * date is known. The date must already be display-formatted (e.g. via
	 * date_i18n) so this stays pure and translatable.
	 *
	 * @since 1.2.1
	 * @param string $formatted_date Display-formatted earliest date, or ''.
	 * @return string
	 */
	public static function since_caption( $formatted_date ) {
		$formatted_date = (string) $formatted_date;
		if ( '' === $formatted_date ) {
			return '';
		}
		/* translators: %s: earliest date data is available from, e.g. "July 1, 2024". */
		return sprintf( __( 'Showing data since %s.', 'sad-subscription-analytics' ), $formatted_date );
	}

	/**
	 * Wrap a Y-m-d start/end pair into inclusive datetime bounds. Single source for
	 * the "[start 00:00:00, end 23:59:59]" convention used by every range query.
	 *
	 * @since 1.1.0
	 * @param string $start 'Y-m-d'.
	 * @param string $end   'Y-m-d'.
	 * @return array{0:string,1:string} [ '<start> 00:00:00', '<end> 23:59:59' ].
	 */
	public static function day_bounds( $start, $end ) {
		return array( $start . ' 00:00:00', $end . ' 23:59:59' );
	}

	/**
	 * Strict Y-m-d validation. Public, so code outside this class can use the
	 * same validator instead of copying the regex + checkdate.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 Refuses a trailing newline: the pattern ends in \z, where
	 *              `$` also matched before a final newline.
	 * @param string $value Candidate.
	 * @return bool
	 */
	public static function valid_ymd( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}\z/', $value ) ) {
			return false;
		}
		list( $y, $m, $d ) = array_map( 'intval', explode( '-', $value ) );
		return checkdate( $m, $d, $y );
	}
}
