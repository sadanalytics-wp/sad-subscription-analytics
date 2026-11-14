<?php
/**
 * MetricTip — small subtle "?" that reveals a 1-2 sentence explanation on
 * hover or keyboard focus. CSS-only (no JS): the bubble shows on
 * .sadanalytics-tip:hover / :focus-within. The text is server-rendered straight from
 * SadAnalytics_Metric_Tips so it is translatable and needs no localized JS dictionary.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sadanalytics_metric_tip' ) ) :
	/**
	 * Render a MetricTip trigger + bubble for a known SadAnalytics_Metric_Tips slug.
	 *
	 * @since 1.1.0
	 * @param string $slug One of the SadAnalytics_Metric_Tips dictionary keys.
	 * @return void
	 */
	function sadanalytics_metric_tip( $slug ) {
		$text = SadAnalytics_Metric_Tips::text( $slug );
		if ( '' === $text ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				/* translators: %s: unknown metric-tip slug */
				printf( '<!-- sadanalytics_metric_tip: unknown slug "%s" -->', esc_html( (string) $slug ) );
			}
			return;
		}
		printf(
			'<span class="sadanalytics-tip"><span class="sadanalytics-tip-mark" tabindex="0" role="button" aria-label="%1$s">?</span><span class="sadanalytics-tip-bubble" role="tooltip">%2$s</span></span>',
			esc_attr( $text ),
			esc_html( $text )
		);
	}
endif;
