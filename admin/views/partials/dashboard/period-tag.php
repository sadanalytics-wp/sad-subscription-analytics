<?php
/**
 * The active range shown subtly next to a dashboard panel's "Over a period" tag
 * (e.g. "· Last 12 months"). Shared by the flow + churn bands so the markup +
 * label resolution live in one place. Renders nothing for an unknown preset.
 *
 * Expects in scope: $sadanalytics_range_preset, $sadanalytics_range_start, $sadanalytics_range_end.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_period_label = SadAnalytics_Report_Range::preset_label(
	isset( $sadanalytics_range_preset ) ? $sadanalytics_range_preset : '',
	isset( $sadanalytics_range_start ) ? $sadanalytics_range_start : '',
	isset( $sadanalytics_range_end ) ? $sadanalytics_range_end : ''
);
if ( '' !== $sadanalytics_period_label ) :
	?>
	<span class="sadanalytics-sec-period"><?php echo esc_html( $sadanalytics_period_label ); ?></span>
	<?php
endif;
