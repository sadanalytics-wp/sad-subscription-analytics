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
	 * Collection-method slugs for the Upcoming Payments badge. Single source for
	 * the SQL CASE that emits them, the label switch, and the pill class suffix.
	 *
	 * The sole consumer, SadAnalytics_Report_Upcoming_Payments, moved to the SadAnalytics Pro
	 * add-on at Milestone 4a. The `collection` cell type (and the `due_date` type
	 * below) stay in this SHARED renderer by design, not oversight: the report
	 * framework dispatches every cell by its column `type` string
	 * (SadAnalytics_Report_Cell::render()/plain(), called from the shared report table
	 * partial and CSV streamer), so the moved report renders its provider-agnostic
	 * auto/manual badge through this unchanged shared component. No free-core
	 * report emits `collection` today; extracting it would mean adding an
	 * extensibility seam to the shared cell renderer AND the shared table partial
	 * (which itself branches on `due_date`) -- more public surface than it removes.
	 *
	 * @since 1.2.30
	 */
	const COLLECTION_AUTO   = 'auto';
	const COLLECTION_MANUAL = 'manual';

	/**
	 * Render a cell value as escaped HTML.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 Added payment_status, transaction_type.
	 * @param string $type     Column type: text|currency|signed_amount|date|int|provider|status|payment_status|transaction_type|customer|trial_source|tenure|collection.
	 * @param mixed  $value    Raw row value.
	 * @param array  $row      The full row (reserved for types that read siblings).
	 * @param string $currency Display currency.
	 * @return string Escaped HTML.
	 */
	public static function render( $type, $value, array $row, $currency ) {
		switch ( $type ) {
			case 'collection':
				if ( '' === (string) $value ) {
					return '<span class="sadanalytics-empty">&mdash;</span>';
				}
				ob_start();
				sadanalytics_status_pill( (string) $value, self::collection_label( (string) $value ) );
				return (string) ob_get_clean();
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
			case 'due_date':
				// A date that reads overdue (before now) is flagged so the Upcoming
				// Payments chase list can render it red. Otherwise a plain date.
				if ( ! $value ) {
					return '<span class="sadanalytics-empty">&mdash;</span>';
				}
				$formatted = esc_html( self::plain( $type, $value, $currency ) );
				return ( strtotime( $value . ' UTC' ) < time() )
					? '<span class="sadanalytics-overdue">' . $formatted . '</span>'
					: $formatted;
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
			default:
				return '' === (string) $value
					? '<span class="sadanalytics-empty">&mdash;</span>'
					: esc_html( (string) $value );
		}
	}

	/**
	 * Plain-text twin of render() — same values, no HTML. Used by the CSV
	 * streamer so the export reads the same numbers/labels as the on-screen
	 * table. Status + provider resolve to their text labels (no pill / mark).
	 *
	 * @since 1.1.0
	 * @since 1.2.33 Added payment_status, transaction_type.
	 * @param string $type     Column type: text|currency|signed_amount|date|due_date|int|provider|status|payment_status|transaction_type|trial_source|tenure|collection.
	 * @param mixed  $value    Raw row value.
	 * @param string $currency Display currency.
	 * @return string Plain text (unescaped — CSV writers handle quoting).
	 */
	public static function plain( $type, $value, $currency ) {
		switch ( $type ) {
			case 'collection':
				return self::collection_label( (string) $value );
			case 'currency':
				return sadanalytics_format_currency( (int) $value, $currency );
			case 'signed_amount':
				$cents = (int) $value;
				$str   = sadanalytics_format_currency( abs( $cents ), $currency );
				return $cents < 0 ? '-' . $str : $str;
			case 'date':
			case 'due_date':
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
				// SadAnalytics_CSV_Export::transactions_select_expressions() emits this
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
			case 'text':
			default:
				return (string) $value;
		}
	}

	/**
	 * Format a whole-day tenure for display. Months/years are derived from the day
	 * count (30-day months, 365-day years) so the column, CSV, and tenure bands stay
	 * consistent from one number; this can differ ~1 day from a strict calendar diff.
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

	/**
	 * Label for the Upcoming Payments collection-method badge (auto-renew vs
	 * manual/offline collection). Single source for both render() and plain()
	 * so the on-screen pill and the CSV column can never drift. Provider-agnostic:
	 * only "auto"/"manual" appear in copy, never a processor name.
	 *
	 * @since 1.2.30
	 * @param string $value 'auto'|'manual' (any other value renders verbatim, capitalised).
	 * @return string Translated label.
	 */
	private static function collection_label( $value ) {
		switch ( $value ) {
			case self::COLLECTION_AUTO:
				return __( 'Auto-renew', 'sad-subscription-analytics' );
			case self::COLLECTION_MANUAL:
				return __( 'Manual', 'sad-subscription-analytics' );
			default:
				return ucfirst( $value );
		}
	}
}
