<?php
/**
 * Dashboard MRR trend panel (Admin UI Redesign). A Chart.js line of monthly MRR
 * summed across active providers (SadAnalytics_Metrics_Reader::get_aggregate_history()).
 * The series is localized into window.sadanalyticsDashboard.mrrHistory by
 * dashboard-page.php and rendered by admin-dashboard.js. Own scope (not the
 * shared period control); links to the full Revenue report.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_revenue_url = admin_url( 'admin.php?page=' . SadAnalytics_Admin_Pages::SLUG_REVENUE );
?>
<section class="sadanalytics-band">
	<div class="sadanalytics-band-head">
		<div class="sadanalytics-sec-head-l">
			<h3 class="sadanalytics-sec-name"><?php esc_html_e( 'MRR over time', 'sad-subscription-analytics' ); ?></h3>
			<span class="sadanalytics-sec-tag"><?php esc_html_e( 'Trend', 'sad-subscription-analytics' ); ?></span>
		</div>
		<a class="sadanalytics-sec-report" href="<?php echo esc_url( $sadanalytics_revenue_url ); ?>"><?php esc_html_e( 'View report', 'sad-subscription-analytics' ); ?> &rarr;</a>
	</div>
	<div class="sadanalytics-band-body">
		<div class="sadanalytics-mrr-trend-chart">
			<canvas data-sadanalytics-mrr-trend aria-label="<?php esc_attr_e( 'Monthly recurring revenue over time', 'sad-subscription-analytics' ); ?>" role="img"></canvas>
		</div>
		<p class="sadanalytics-mrr-trend-empty" data-sadanalytics-mrr-trend-empty hidden><span class="sadanalytics-empty">&mdash;</span> <?php esc_html_e( 'Not enough history yet. The trend fills in as months are synced.', 'sad-subscription-analytics' ); ?></p>
	</div>
</section>
