<?php
/**
 * Report cell renderer: render one table cell by column type. All output escaped.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Cell
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Cell {

	/**
	 * The cell types this class defines. render() and plain() have a case for
	 * each, so no filter is asked about one, and first_sort_direction() decides
	 * them without asking the report.
	 *
	 * @since 1.3.3
	 */
	const CORE_TYPES = array( 'text', 'currency', 'signed_amount', 'date', 'int', 'provider', 'status', 'payment_status', 'transaction_type', 'customer', 'trial_source', 'tenure' );

	/**
	 * First-click sort direction for a column of the given cell type: a date
	 * descends first (newest is usually what a user wants to see first), any
	 * other core type ascends. A type the core does not define is the report's
	 * to decide (SadAnalytics_Report::first_sort_direction()).
	 *
	 * @since 1.3.3
	 * @param string     $type   Column cell type.
	 * @param mixed|null $report The report whose table it is, if any.
	 * @return string 'asc' or 'desc'.
	 */
	public static function first_sort_direction( $type, $report = null ) {
		$type = (string) $type;
		if ( $report instanceof SadAnalytics_Report && ! in_array( $type, self::CORE_TYPES, true ) ) {
			return 'desc' === $report->first_sort_direction( $type ) ? 'desc' : 'asc';
		}
		return 'date' === $type ? 'desc' : 'asc';
	}

	/**
	 * Render a cell value as escaped HTML.
	 *
	 * A type this class does not define is offered to the
	 * sadanalytics_report_cell_render filter; with no string answer it renders
	 * as escaped text, like 'text'.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 Added payment_status, transaction_type.
	 * @since 1.3.3 A type the core does not define goes to the
	 *              sadanalytics_report_cell_render filter.
	 * @param string $type     Column type: text|currency|signed_amount|date|int|provider|status|payment_status|transaction_type|customer|trial_source|tenure.
	 * @param mixed  $value    Raw row value.
	 * @param array  $row      The full row (reserved for types that read siblings).
	 * @param string $currency Display currency.
	 * @return string Escaped HTML.
	 */
	public static function render( $type, $value, array $row, $currency ) {
		switch ( $type ) {
			case 'trial_source':
				return sprintf(
					'<span class="sadanalytics-trial-source-badge sadanalytics-is-%1$s">%2$s</span>',
					esc_attr( (string) $value ),
					esc_html( SadAnalytics_Trial_Source::label_for( (string) $value ) )
				);
			case 'currency':
			case 'signed_amount':
				return ( null === $value || '' === $value )
					? '<span class="sadanalytics-empty">&mdash;</span>'
					: esc_html( self::plain( $type, $value, $currency ) );
			case 'int':
				return esc_html( self::plain( $type, $value, $currency ) );
			case 'date':
				return $value
					? esc_html( self::plain( $type, $value, $currency ) )
					: '<span class="sadanalytics-empty">&mdash;</span>';
			case 'tenure':
				$label = self::format_tenure( $value );
				return '' === $label ? '<span class="sadanalytics-empty">&mdash;</span>' : esc_html( $label );
			case 'provider':
				$names   = SadAnalytics_Admin_Pages::provider_options();
				$tooltip = isset( $names[ (string) $value ] ) ? $names[ (string) $value ] : '';
				ob_start();
				sadanalytics_provider_mark( (string) $value, $tooltip );
				return (string) ob_get_clean();
			case 'status':
				if ( '' === (string) $value ) {
					return '<span class="sadanalytics-empty">&mdash;</span>';
				}
				ob_start();
				sadanalytics_status_pill( (string) $value );
				return (string) ob_get_clean();
			case 'payment_status':
			case 'transaction_type':
				// Check the RESOLVED label, not just the raw value, for
				// emptiness: plain() returns '' for any slug its vocabulary
				// does not recognise (see plain()'s docblock), and an unmapped
				// slug must render the same "no data" glyph as a genuinely
				// empty value -- never a silent blank string.
				$sadanalytics_cell_label = self::plain( $type, $value, $currency );
				return '' === $sadanalytics_cell_label
					? '<span class="sadanalytics-empty">&mdash;</span>'
					: esc_html( $sadanalytics_cell_label );
			case 'customer':
				// Clickable trigger that opens the shared customer drawer. The JS
				// handler (sadanalytics-customer-drawer.js) is delegated, so it survives the
				// AJAX innerHTML row swaps.
				$cid   = isset( $row['customer_id'] ) ? (int) $row['customer_id'] : 0;
				$label = (string) $value;
				if ( '' === $label && $cid > 0 ) {
					/* translators: %d: internal customer id */
					$label = sprintf( __( 'Customer #%d', 'sad-subscription-analytics' ), $cid );
				}
				if ( $cid <= 0 ) {
					return '' === $label ? '<span class="sadanalytics-empty">&mdash;</span>' : esc_html( $label );
				}
				return sprintf(
					'<button type="button" class="sadanalytics-report-customer-link" data-sadanalytics-customer-id="%d">%s</button>',
					$cid,
					esc_html( $label )
				);
			case 'text':
				return self::escaped_text( $value );
			default:
				/**
				 * Filters the HTML of a report cell whose type the core does not
				 * define. Return a string to render it; the default null renders
				 * escaped text. The shared report table prints the returned HTML
				 * through wp_kses_post(), so the listener escapes every value it
				 * puts in. Never asked about a core type (CORE_TYPES).
				 *
				 * @since 1.3.3
				 * @param string|null $html     Null, or an earlier listener's HTML.
				 * @param string      $type     Column cell type.
				 * @param mixed       $value    Raw row value.
				 * @param array       $row      The full row.
				 * @param string      $currency Display currency.
				 */
				$html = apply_filters( 'sadanalytics_report_cell_render', null, (string) $type, $value, $row, $currency );
				return is_string( $html ) ? $html : self::escaped_text( $value );
		}
	}

	/**
	 * Escaped text, or the "no data" glyph for an empty value.
	 *
	 * @since 1.3.3
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function escaped_text( $value ) {
		return '' === (string) $value
			? '<span class="sadanalytics-empty">&mdash;</span>'
			: esc_html( (string) $value );
	}

	/**
	 * Plain-text twin of render() — same values, no HTML, for any consumer that
	 * needs text rather than markup. Status + provider resolve to their text
	 * labels (no pill / mark).
	 *
	 * A type this class does not define is offered to the
	 * sadanalytics_report_cell_plain filter; with no string answer it returns
	 * the value as text, like 'text'.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 Added payment_status, transaction_type.
	 * @since 1.3.3 A type the core does not define goes to the
	 *              sadanalytics_report_cell_plain filter.
	 * @param string $type     Column type: text|currency|signed_amount|date|int|provider|status|payment_status|transaction_type|customer|trial_source|tenure.
	 * @param mixed  $value    Raw row value.
	 * @param string $currency Display currency.
	 * @return string Plain text (unescaped; the consumer escapes or quotes it).
	 */
	public static function plain( $type, $value, $currency ) {
		switch ( $type ) {
			case 'currency':
				return sadanalytics_format_currency( (int) $value, $currency );
			case 'signed_amount':
				$cents = (int) $value;
				$str   = sadanalytics_format_currency( abs( $cents ), $currency );
				return $cents < 0 ? '-' . $str : $str;
			case 'date':
				return $value ? date_i18n( get_option( 'date_format' ), strtotime( $value . ' UTC' ) ) : '';
			case 'tenure':
				return self::format_tenure( $value );
			case 'int':
				return number_format_i18n( (int) $value );
			case 'status':
				return class_exists( 'SadAnalytics_Subscription_Status' ) ? SadAnalytics_Subscription_Status::label_for( (string) $value ) : (string) $value;
			case 'payment_status':
				return class_exists( 'SadAnalytics_Payment_Status' ) ? SadAnalytics_Payment_Status::label_for( (string) $value ) : (string) $value;
			case 'transaction_type':
				// SadAnalytics_List_Sql::transactions_select_expressions() emits this
				// column as 'recurring' or 'single_payment' (underscore);
				// SadAnalytics_Transaction_Type's own slug constant is hyphenated
				// ('single-payment') for its URL-filter role. Normalise the
				// separator before resolving so both spellings share the one
				// label source instead of silently drifting apart.
				//
				// No raw-value fallback here on purpose: matches 'status' and
				// 'payment_status' above (both return '' for an unrecognised
				// slug, no fallback). render()'s payment_status/transaction_type
				// case checks THIS return value -- not the raw input -- so an
				// unmapped slug still surfaces the "no data" glyph on screen
				// instead of leaking a raw internal slug back onto the page
				// (the exact thing this cell type exists to prevent). Falling
				// back to the raw value here would only reintroduce that leak
				// one layer down.
				return SadAnalytics_Transaction_Type::label_for( str_replace( '_', '-', (string) $value ) );
			case 'provider':
				$names = SadAnalytics_Admin_Pages::provider_options();
				return isset( $names[ (string) $value ] ) ? $names[ (string) $value ] : (string) $value;
			case 'trial_source':
				return SadAnalytics_Trial_Source::label_for( (string) $value );
			case 'customer':
			case 'text':
				return (string) $value;
			default:
				/**
				 * Filters the plain text of a report cell whose type the core does
				 * not define (render()'s twin). Return a string to use it; the
				 * default null uses the value as text. Never asked about a core
				 * type (CORE_TYPES).
				 *
				 * @since 1.3.3
				 * @param string|null $text     Null, or an earlier listener's text.
				 * @param string      $type     Column cell type.
				 * @param mixed       $value    Raw row value.
				 * @param string      $currency Display currency.
				 */
				$text = apply_filters( 'sadanalytics_report_cell_plain', null, (string) $type, $value, $currency );
				return is_string( $text ) ? $text : (string) $value;
		}
	}

	/**
	 * Format a whole-day tenure for display. Months/years are derived from the day
	 * count (30-day months, 365-day years) so the column, its plain text and the
	 * tenure bands stay consistent from one number; this can differ ~1 day from a
	 * strict calendar diff.
	 *
	 * @since 1.2.29
	 * @param mixed $days Whole-day count, or null/'' when the start date is unknown.
	 * @return string Localized label, or '' when unknown.
	 */
	public static function format_tenure( $days ) {
		if ( null === $days || '' === $days ) {
			return '';
		}
		$d = (int) $days;
		if ( $d < 1 ) {
			return __( '< 1 day', 'sad-subscription-analytics' );
		}
		if ( $d < 30 ) {
			/* translators: %d: number of days */
			return sprintf( _n( '%d day', '%d days', $d, 'sad-subscription-analytics' ), $d );
		}
		if ( $d < 365 ) {
			$m  = intdiv( $d, 30 );
			$rd = $d % 30;
			/* translators: %d: number of months */
			$mo = sprintf( __( '%d mo', 'sad-subscription-analytics' ), $m );
			if ( 0 === $rd ) {
				return $mo;
			}
			/* translators: %d: number of days */
			return $mo . ' ' . sprintf( _n( '%d day', '%d days', $rd, 'sad-subscription-analytics' ), $rd );
		}
		$y   = intdiv( $d, 365 );
		$rem = $d % 365;
		$m   = intdiv( $rem, 30 );
		/* translators: %d: number of years */
		$yr = sprintf( __( '%d yr', 'sad-subscription-analytics' ), $y );
		if ( 0 === $m ) {
			return $yr;
		}
		/* translators: %d: number of months */
		return $yr . ' ' . sprintf( __( '%d mo', 'sad-subscription-analytics' ), $m );
	}
}
