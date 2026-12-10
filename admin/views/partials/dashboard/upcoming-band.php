<?php
/**
 * Dashboard "Renewals coming up" panel BODY (Admin UI Redesign). Two figures for
 * a forward window, Expected renewal cash and Renewals due, both from the one
 * cached SadAnalytics_Dashboard_Flow::upcoming() read (its docblock states what
 * each counts). This is the AJAX-swapped fragment
 * (sadanalytics_get_upcoming); the panel shell + head (title, tag, forward range
 * control) live statically in dashboard-page.php so the range control is never
 * re-rendered by a swap.
 *
 * Expects in scope: $sadanalytics_upcoming ({ total_cents, count }), $sadanalytics_dash_currency.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_u     = isset( $sadanalytics_upcoming ) && is_array( $sadanalytics_upcoming ) ? $sadanalytics_upcoming : array();
$sadanalytics_ccy   = isset( $sadanalytics_dash_currency ) ? (string) $sadanalytics_dash_currency : sadanalytics_get_majority_currency();
$sadanalytics_total = isset( $sadanalytics_u['total_cents'] ) ? (int) $sadanalytics_u['total_cents'] : 0;
$sadanalytics_cnt   = isset( $sadanalytics_u['count'] ) ? (int) $sadanalytics_u['count'] : 0;
?>
<div class="sadanalytics-band-body">
	<div class="sadanalytics-metrics sadanalytics-cols-2">
		<div class="sadanalytics-metric">
			<div class="sadanalytics-metric-label"><?php esc_html_e( 'Expected renewal cash', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'expected-renewal' ); ?></div>
			<div class="sadanalytics-metric-value"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_total, $sadanalytics_ccy ) ); ?></div>
			<div class="sadanalytics-metric-sub"><?php esc_html_e( 'From active subscriptions set to renew.', 'sad-subscription-analytics' ); ?></div>
		</div>
		<div class="sadanalytics-metric">
			<div class="sadanalytics-metric-label"><?php esc_html_e( 'Renewals due', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'renewals-due' ); ?></div>
			<div class="sadanalytics-metric-value"><?php echo esc_html( number_format_i18n( $sadanalytics_cnt ) ); ?></div>
			<div class="sadanalytics-metric-sub"><?php esc_html_e( 'Across the selected window.', 'sad-subscription-analytics' ); ?></div>
		</div>
	</div>
</div>
