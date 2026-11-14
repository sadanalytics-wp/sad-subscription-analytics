<?php
/**
 * Cohort retention heatmap — shell only.
 *
 * PHP renders header row + 12 empty data rows. JS fills cells from
 * sadanalytics_get_cohort_table AJAX response with the 6-step pink ramp.
 *
 * Phase 13 M5.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="sadanalytics-cohorts-heatmap-section">
	<header class="sadanalytics-cohorts-heatmap-head">
		<h2 class="sadanalytics-cohorts-heatmap-title"><?php esc_html_e( 'Cohort retention heatmap', 'sad-subscription-analytics' ); ?></h2>
		<p class="sadanalytics-cohorts-heatmap-sub">
			<?php esc_html_e( 'For each monthly group of new members, how many are still paying at 1, 3, 6 and 12 months. Darker pink = better retention.', 'sad-subscription-analytics' ); ?>
		</p>
	</header>

	<p class="sadanalytics-cohorts-heatmap-caption" data-sadanalytics-heatmap-caption>
		<?php esc_html_e( 'Cohort data appears after at least one full month of sync history.', 'sad-subscription-analytics' ); ?>
	</p>

	<table class="sadanalytics-cohorts-heatmap" data-sadanalytics-heatmap>
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Cohort', 'sad-subscription-analytics' ); ?></th>
				<th scope="col" class="sadanalytics-num"><?php esc_html_e( 'Started', 'sad-subscription-analytics' ); ?></th>
				<th scope="col" class="sadanalytics-num">M1</th>
				<th scope="col" class="sadanalytics-num">M3</th>
				<th scope="col" class="sadanalytics-num">M6</th>
				<th scope="col" class="sadanalytics-num">M12</th>
			</tr>
		</thead>
		<tbody data-sadanalytics-heatmap-body>
			<?php for ( $sadanalytics_i = 0; $sadanalytics_i < 12; $sadanalytics_i++ ) : ?>
				<tr class="sadanalytics-heatmap-placeholder">
					<td colspan="6">&nbsp;</td>
				</tr>
			<?php endfor; ?>
		</tbody>
	</table>

	<p class="sadanalytics-cohorts-heatmap-footnote">
		<?php esc_html_e( 'Empty cells mark cohorts that haven\'t yet reached that month marker. New cohorts appear automatically after each sync.', 'sad-subscription-analytics' ); ?>
	</p>
</section>
