<?php
/**
 * "Why members are leaving" widget — HBar + source-breakdown panel.
 *
 * Per Section 1A of the execution-plan brief: provider name is rendered
 * dynamically. JS replaces the panel's provider-label placeholder with the
 * active provider's name from the AJAX response.
 *
 * Phase 13 M5.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="sadanalytics-cohorts-why">
	<header class="sadanalytics-cohorts-why-head">
		<h2 class="sadanalytics-cohorts-why-title"><?php esc_html_e( 'Why members are leaving', 'sad-subscription-analytics' ); ?></h2>
		<p class="sadanalytics-cohorts-why-sub">
			<?php esc_html_e( 'From cancellation reasons across all providers, last 90 days.', 'sad-subscription-analytics' ); ?>
		</p>
	</header>

	<div class="sadanalytics-cohorts-why-body">
		<div class="sadanalytics-cohorts-why-chart">
			<canvas id="sadanalytics-chart-cancellation-reasons" role="img" aria-label="<?php esc_attr_e( 'Cancellation reasons by count', 'sad-subscription-analytics' ); ?>"></canvas>
			<p class="sadanalytics-cohorts-why-empty" data-sadanalytics-why-empty hidden>
				<?php esc_html_e( 'No cancellation reasons recorded for the last 90 days.', 'sad-subscription-analytics' ); ?>
			</p>
		</div>

		<aside class="sadanalytics-cohorts-why-panel">
			<div class="sadanalytics-cohorts-why-panel-label">
				<?php esc_html_e( 'WHERE THE REASONS COME FROM', 'sad-subscription-analytics' ); ?>
			</div>
			<div class="sadanalytics-cohorts-why-panel-rows">
				<div class="sadanalytics-cohorts-why-panel-row">
					<span class="sadanalytics-cohorts-why-panel-row-label" data-sadanalytics-provider-label>
						<?php esc_html_e( 'Provider cancellation reason', 'sad-subscription-analytics' ); ?>
					</span>
					<span class="sadanalytics-cohorts-why-panel-row-value" data-sadanalytics-provider-total>0</span>
				</div>
				<div class="sadanalytics-cohorts-why-panel-divider"></div>
				<div class="sadanalytics-cohorts-why-panel-row sadanalytics-cohorts-why-panel-row-total">
					<span class="sadanalytics-cohorts-why-panel-row-label">
						<?php esc_html_e( 'Total', 'sad-subscription-analytics' ); ?>
					</span>
					<span class="sadanalytics-cohorts-why-panel-row-value" data-sadanalytics-why-total>0</span>
				</div>
			</div>

		</aside>
	</div>
</section>
