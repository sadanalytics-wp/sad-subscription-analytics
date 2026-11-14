<?php
/**
 * Dashboard "Churn & retention" panel (Admin UI Redesign). Renders voluntary /
 * involuntary subscriber churn + MRR churn for the range, over the denominator of
 * subscriptions active at the range start. Works at first paint AND as the
 * sadanalytics_get_churn AJAX fragment.
 *
 * Expects in scope: $sadanalytics_churn ({ voluntary_rate_bps, involuntary_rate_bps,
 * mrr_churn_bps, denominator, cancellations }), $sadanalytics_dash_currency,
 * $sadanalytics_range_preset, $sadanalytics_range_start, $sadanalytics_range_end.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_c = isset( $sadanalytics_churn ) && is_array( $sadanalytics_churn ) ? $sadanalytics_churn : array();

/**
 * Render a bps value as a percentage, or the no-data marker when null. Local
 * closure; the template prints its result through wp_kses_post().
 */
$sadanalytics_pct = static function ( $bps ) {
	if ( null === $bps ) {
		return '<span class="sadanalytics-empty">&mdash;</span>';
	}
	return esc_html( sadanalytics_format_bps( $bps, 2 ) );
};

$sadanalytics_report_url = add_query_arg(
	array(
		'page'   => SadAnalytics_Admin_Pages::SLUG_SUBSCRIPTIONS,
		SadAnalytics_Subscription_Status::URL_PARAM => SadAnalytics_Subscription_Status::CANCELLED,
		'range'  => isset( $sadanalytics_range_preset ) ? $sadanalytics_range_preset : '',
		'start'  => isset( $sadanalytics_range_start ) ? $sadanalytics_range_start : '',
		'end'    => isset( $sadanalytics_range_end ) ? $sadanalytics_range_end : '',
	),
	admin_url( 'admin.php' )
);
?>
<section class="sadanalytics-band">
	<div class="sadanalytics-band-head">
		<div class="sadanalytics-sec-head-l">
			<h3 class="sadanalytics-sec-name"><?php esc_html_e( 'Churn & retention', 'sad-subscription-analytics' ); ?></h3>
			<span class="sadanalytics-sec-tag sadanalytics-flow"><?php esc_html_e( 'Over a period', 'sad-subscription-analytics' ); ?></span>
			<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/period-tag.php'; ?>
		</div>
		<a class="sadanalytics-sec-report" href="<?php echo esc_url( $sadanalytics_report_url ); ?>"><?php esc_html_e( 'View report', 'sad-subscription-analytics' ); ?> &rarr;</a>
	</div>
	<div class="sadanalytics-band-body">
		<div class="sadanalytics-metrics sadanalytics-cols-3">
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'Voluntary churn', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'voluntary-churn' ); ?></div>
				<div class="sadanalytics-metric-value"><?php echo wp_kses_post( $sadanalytics_pct( isset( $sadanalytics_c['voluntary_rate_bps'] ) ? $sadanalytics_c['voluntary_rate_bps'] : null ) ); ?></div>
				<div class="sadanalytics-metric-sub"><?php esc_html_e( 'Members who chose to cancel.', 'sad-subscription-analytics' ); ?></div>
			</div>
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'Involuntary churn', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'involuntary-churn' ); ?></div>
				<div class="sadanalytics-metric-value"><?php echo wp_kses_post( $sadanalytics_pct( isset( $sadanalytics_c['involuntary_rate_bps'] ) ? $sadanalytics_c['involuntary_rate_bps'] : null ) ); ?></div>
				<div class="sadanalytics-metric-sub"><?php esc_html_e( 'Lost to failed payments.', 'sad-subscription-analytics' ); ?></div>
			</div>
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'MRR churn', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'mrr-churn' ); ?></div>
				<div class="sadanalytics-metric-value"><?php echo wp_kses_post( $sadanalytics_pct( isset( $sadanalytics_c['mrr_churn_bps'] ) ? $sadanalytics_c['mrr_churn_bps'] : null ) ); ?></div>
				<div class="sadanalytics-metric-sub">
					<?php
					$sadanalytics_cb_cancellations = isset( $sadanalytics_c['cancellations'] ) ? (int) $sadanalytics_c['cancellations'] : 0;
					/* translators: %s: number of cancellations counted (subscriptions active at the start of the range that cancelled during it; a subscription that also started during the range is not counted here) */
					echo esc_html( sprintf( _n( '%s cancellation among subscriptions active at the start of the range.', '%s cancellations among subscriptions active at the start of the range.', $sadanalytics_cb_cancellations, 'sad-subscription-analytics' ), number_format_i18n( $sadanalytics_cb_cancellations ) ) );
					?>
				</div>
			</div>
		</div>
	</div>
</section>
