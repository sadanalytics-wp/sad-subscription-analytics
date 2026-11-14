<?php
/**
 * Shared report filter chips. Renders one chip per filter the report declares
 * in filter_keys(), data-driven from existing option helpers. Every chip is a
 * <select>, except the status chip on a report whose status_filter_is_multi()
 * is true: that one is the checkbox dropdown in
 * admin/views/shared/filter-multi.php, because its WHERE builder takes a LIST.
 *
 * Expects in scope: $sadanalytics_report (SadAnalytics_Report), $sadanalytics_report_filters (current values).
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_fk  = $sadanalytics_report->filter_keys();
$sadanalytics_cur = isset( $sadanalytics_report_filters ) && is_array( $sadanalytics_report_filters ) ? $sadanalytics_report_filters : array();

/**
 * Render one <select> filter chip. Closure kept local to the partial.
 *
 * @param string $name      Filter URL param.
 * @param array  $options   value => label map.
 * @param string $current   Currently selected value.
 * @param string $all_label "All …" placeholder.
 */
$sadanalytics_chip = static function ( $name, array $options, $current, $all_label, $placeholder_value = '' ) {
	if ( empty( $options ) ) {
		return;
	}
	echo '<select class="sadanalytics-report-filter" data-filter="' . esc_attr( $name ) . '">';
	// Placeholder ("All …"). Its value is normally '' (deletes the param); reports
	// with a non-empty default_status() pass an 'all' sentinel so choosing it
	// survives the URL and overrides the active default.
	echo '<option value="' . esc_attr( (string) $placeholder_value ) . '"' . selected( (string) $current, (string) $placeholder_value, false ) . '>' . esc_html( $all_label ) . '</option>';
	foreach ( $options as $val => $label ) {
		echo '<option value="' . esc_attr( $val ) . '"' . selected( (string) $current, (string) $val, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select>';
};

// Customer tab — All / Subscribers / One-time / Unmatched. The placeholder
// option ('') resolves to "all" in SadAnalytics_CSV_Export::build_customers_where().
if ( in_array( SadAnalytics_Customer_Tab::URL_PARAM, $sadanalytics_fk, true ) ) {
	$sadanalytics_opts = array(
		SadAnalytics_Customer_Tab::TAB_SUBSCRIBERS => SadAnalytics_Customer_Tab::label_for( SadAnalytics_Customer_Tab::TAB_SUBSCRIBERS ),
		SadAnalytics_Customer_Tab::TAB_ONE_TIME    => SadAnalytics_Customer_Tab::label_for( SadAnalytics_Customer_Tab::TAB_ONE_TIME ),
		SadAnalytics_Customer_Tab::TAB_UNMATCHED   => SadAnalytics_Customer_Tab::label_for( SadAnalytics_Customer_Tab::TAB_UNMATCHED ),
	);
	$sadanalytics_chip( SadAnalytics_Customer_Tab::URL_PARAM, $sadanalytics_opts, isset( $sadanalytics_cur[ SadAnalytics_Customer_Tab::URL_PARAM ] ) ? $sadanalytics_cur[ SadAnalytics_Customer_Tab::URL_PARAM ] : '', __( 'All customers', 'sad-subscription-analytics' ) );
}

// Status — the report supplies the vocabulary (subscription statuses by
// default; payment statuses for Transactions) so the chip and the WHERE
// builder always agree on the allowed values.
if ( in_array( SadAnalytics_Subscription_Status::URL_PARAM, $sadanalytics_fk, true ) ) {
	// When the report has a default status (e.g. active), the chip's selected value
	// defaults to it and the "All statuses" option carries an 'all' sentinel so the
	// user can escape the default; otherwise it stays the plain '' placeholder.
	$sadanalytics_status_default = $sadanalytics_report->default_status();
	$sadanalytics_status_value   = isset( $sadanalytics_cur[ SadAnalytics_Subscription_Status::URL_PARAM ] ) ? $sadanalytics_cur[ SadAnalytics_Subscription_Status::URL_PARAM ] : $sadanalytics_status_default;
	$sadanalytics_status_ph_val  = ( '' !== $sadanalytics_status_default ) ? SadAnalytics_Report::STATUS_ALL_SENTINEL : '';

	if ( $sadanalytics_report->status_filter_is_multi() ) {
		// Reports whose WHERE builder takes a LIST get the checkbox dropdown.
		// The All value follows exactly the same rule as the single chip's
		// placeholder above, and is shared with it rather than restated.
		$sadanalytics_fm_name      = SadAnalytics_Subscription_Status::URL_PARAM;
		$sadanalytics_fm_options   = $sadanalytics_report->status_options();
		$sadanalytics_fm_selected  = $sadanalytics_report->resolve_statuses( $sadanalytics_cur );
		$sadanalytics_fm_all_label = __( 'All statuses', 'sad-subscription-analytics' );
		$sadanalytics_fm_all_value = $sadanalytics_status_ph_val;
		$sadanalytics_fm_separator = SadAnalytics_Report::STATUS_LIST_SEPARATOR;
		// Empty selection means All. Otherwise carry the value VERBATIM -- the
		// 'current' alias stays 'current' rather than being expanded to its
		// three members, so the incoming URL, the hero drill-down that produced
		// it and the report-cache key all agree on one short token.
		//
		// ⚠ THAT HOLDS FOR THE PAINT, NOT FOREVER. The moment a reader ticks
		// anything, the JS rebuilds this value from the boxes and writes the
		// three members out in full; ticking a box back does not restore the
		// alias, because the JS has no notion of one. Both strings select the
		// same rows, so nothing breaks -- but a URL copied after an interaction
		// carries the long form, and any claim that the short token survives a
		// reader touching the control is false.
		$sadanalytics_fm_value = empty( $sadanalytics_fm_selected ) ? $sadanalytics_fm_all_value : (string) $sadanalytics_status_value;
		include SADANALYTICS_PLUGIN_DIR . 'admin/views/shared/filter-multi.php';
	} else {
		$sadanalytics_chip( SadAnalytics_Subscription_Status::URL_PARAM, $sadanalytics_report->status_options(), $sadanalytics_status_value, __( 'All statuses', 'sad-subscription-analytics' ), $sadanalytics_status_ph_val );
	}
}

// Transaction type.
if ( in_array( SadAnalytics_Transaction_Type::URL_PARAM, $sadanalytics_fk, true ) ) {
	$sadanalytics_opts = array();
	foreach ( SadAnalytics_Transaction_Type::all_types() as $sadanalytics_k => $sadanalytics_v ) {
		$sadanalytics_slug              = is_int( $sadanalytics_k ) ? $sadanalytics_v : $sadanalytics_k;
		$sadanalytics_opts[ $sadanalytics_slug ] = SadAnalytics_Transaction_Type::label_for( $sadanalytics_slug );
	}
	$sadanalytics_chip( SadAnalytics_Transaction_Type::URL_PARAM, $sadanalytics_opts, isset( $sadanalytics_cur[ SadAnalytics_Transaction_Type::URL_PARAM ] ) ? $sadanalytics_cur[ SadAnalytics_Transaction_Type::URL_PARAM ] : '', __( 'All types', 'sad-subscription-analytics' ) );
}

// Plan / product.
if ( in_array( SadAnalytics_Admin_Pages::URL_PARAM_PLAN, $sadanalytics_fk, true ) ) {
	$sadanalytics_chip( SadAnalytics_Admin_Pages::URL_PARAM_PLAN, SadAnalytics_Admin_Pages::plan_options(), isset( $sadanalytics_cur[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] ) ? $sadanalytics_cur[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] : '', __( 'All plans', 'sad-subscription-analytics' ) );
}

// Source / provider.
if ( in_array( SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER, $sadanalytics_fk, true ) ) {
	$sadanalytics_chip( SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER, SadAnalytics_Admin_Pages::provider_options(), isset( $sadanalytics_cur[ SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER ] ) ? $sadanalytics_cur[ SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER ] : '', __( 'All sources', 'sad-subscription-analytics' ) );
}

// Currency — only when more than one currency is present in the data.
if ( in_array( SadAnalytics_Admin_Pages::URL_PARAM_CURRENCY, $sadanalytics_fk, true ) && method_exists( 'SadAnalytics_Admin_Pages', 'currency_options' ) ) {
	$sadanalytics_currency_opts = SadAnalytics_Admin_Pages::currency_options();
	if ( count( $sadanalytics_currency_opts ) > 1 ) {
		$sadanalytics_chip( SadAnalytics_Admin_Pages::URL_PARAM_CURRENCY, $sadanalytics_currency_opts, isset( $sadanalytics_cur[ SadAnalytics_Admin_Pages::URL_PARAM_CURRENCY ] ) ? $sadanalytics_cur[ SadAnalytics_Admin_Pages::URL_PARAM_CURRENCY ] : '', __( 'All currencies', 'sad-subscription-analytics' ) );
	}
}

// Payment method — only when the column has data (helper lands in M9).
if ( in_array( SadAnalytics_Admin_Pages::URL_PARAM_METHOD, $sadanalytics_fk, true ) && method_exists( 'SadAnalytics_Admin_Pages', 'payment_method_options' ) ) {
	$sadanalytics_chip( SadAnalytics_Admin_Pages::URL_PARAM_METHOD, SadAnalytics_Admin_Pages::payment_method_options(), isset( $sadanalytics_cur[ SadAnalytics_Admin_Pages::URL_PARAM_METHOD ] ) ? $sadanalytics_cur[ SadAnalytics_Admin_Pages::URL_PARAM_METHOD ] : '', __( 'All methods', 'sad-subscription-analytics' ) );
}

// Trial source (Conversions report) — Provider / WordPress / Both.
if ( in_array( SadAnalytics_Trial_Source::URL_PARAM, $sadanalytics_fk, true ) ) {
	$sadanalytics_chip( SadAnalytics_Trial_Source::URL_PARAM, SadAnalytics_Trial_Source::options(), isset( $sadanalytics_cur[ SadAnalytics_Trial_Source::URL_PARAM ] ) ? $sadanalytics_cur[ SadAnalytics_Trial_Source::URL_PARAM ] : '', __( 'All trial sources', 'sad-subscription-analytics' ) );
}

// Referral source (Customers report) — the admin-managed list, plus a "(none)"
// option (SadAnalytics_Referral_Source::NONE_SENTINEL) for customers with nothing
// recorded. Options are the CURRENT list; a customer tagged with a value an
// admin later removed from the list is still matched by build_customers_where()
// (it compares the stored string, not the current list) even though that value
// no longer appears here as a choosable option.
if ( in_array( SadAnalytics_Referral_Source::URL_PARAM, $sadanalytics_fk, true ) ) {
	$sadanalytics_opts = array();
	foreach ( SadAnalytics_Referral_Source::get_list() as $sadanalytics_src ) {
		$sadanalytics_opts[ $sadanalytics_src ] = $sadanalytics_src;
	}
	$sadanalytics_opts[ SadAnalytics_Referral_Source::NONE_SENTINEL ] = __( '(none)', 'sad-subscription-analytics' );
	$sadanalytics_chip( SadAnalytics_Referral_Source::URL_PARAM, $sadanalytics_opts, isset( $sadanalytics_cur[ SadAnalytics_Referral_Source::URL_PARAM ] ) ? $sadanalytics_cur[ SadAnalytics_Referral_Source::URL_PARAM ] : '', __( 'All sources', 'sad-subscription-analytics' ) );
}
