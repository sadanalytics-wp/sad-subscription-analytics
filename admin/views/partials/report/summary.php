<?php
/**
 * Shared report summary strip. Renders $sadanalytics_summary (array of {label,value,sub?,tip?,href?}).
 * An optional `tip` (a SadAnalytics_Metric_Tips slug) adds a hover "?" next to the label.
 * An optional `href` (a URL) wraps the value in a link to a filtered drill-down
 * view; cards without it render exactly as before (backward-compatible).
 *
 * Optional in scope: $sadanalytics_all_time_since (string) — the "Showing data since ..."
 * caption rendered when the All time range is active; empty otherwise.
 * Optional in scope: $sadanalytics_excluded_note (string) — the "Amounts in X excluded from
 * totals: no exchange rate." caption set when currencies were skipped; empty otherwise.
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<?php if ( ! empty( $sadanalytics_all_time_since ) ) : ?>
	<p class="sadanalytics-report-since"><?php echo esc_html( $sadanalytics_all_time_since ); ?></p>
<?php endif; ?>
<?php if ( ! empty( $sadanalytics_excluded_note ) ) : ?>
	<p class="sadanalytics-summary-note"><?php echo esc_html( $sadanalytics_excluded_note ); ?></p>
<?php endif; ?>
<div class="sadanalytics-report-summary">
	<?php foreach ( (array) $sadanalytics_summary as $sadanalytics_card ) : ?>
		<div class="sadanalytics-card sadanalytics-summary-card">
			<div class="sadanalytics-summary-value">
				<?php if ( ! empty( $sadanalytics_card['href'] ) ) : ?>
					<a class="sadanalytics-metric-value-link" href="<?php echo esc_url( $sadanalytics_card['href'] ); ?>"><?php echo wp_kses( $sadanalytics_card['value'], array() ); ?></a>
				<?php else : ?>
					<?php echo wp_kses( $sadanalytics_card['value'], array() ); ?>
				<?php endif; ?>
			</div>
			<div class="sadanalytics-summary-label"><?php echo esc_html( $sadanalytics_card['label'] ); ?><?php if ( ! empty( $sadanalytics_card['tip'] ) ) { sadanalytics_metric_tip( $sadanalytics_card['tip'] ); } ?></div>
			<?php if ( ! empty( $sadanalytics_card['sub'] ) ) : ?>
				<div class="sadanalytics-summary-sub"><?php echo esc_html( $sadanalytics_card['sub'] ); ?></div>
			<?php endif; ?>
		</div>
	<?php endforeach; ?>
</div>
