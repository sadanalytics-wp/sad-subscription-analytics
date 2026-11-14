<?php
/**
 * Provider mark partial — 18×18 colored square with letter glyph.
 *
 * Resolved from provider_type. Hover tooltip shows full provider name +
 * customer ID (if provided).
 *
 * Phase 13 M3.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sadanalytics_provider_mark' ) ) :
	/**
	 * Render a provider mark.
	 *
	 * @since 1.0.0
	 * @param string $provider_type Lowercase provider type (stripe, paypal, woocommerce).
	 * @param string $tooltip       Optional. Full tooltip text (provider name + customer ID).
	 * @return void
	 */
	function sadanalytics_provider_mark( $provider_type, $tooltip = '' ) {
		$type   = strtolower( (string) $provider_type );
		$letter = '' !== $type ? strtoupper( substr( $type, 0, 1 ) ) : '?';
		$css    = 'sadanalytics-pv-' . sanitize_html_class( $type, 'unknown' );

		printf(
			'<span class="sadanalytics-provider-mark %s" title="%s">%s</span>',
			esc_attr( $css ),
			esc_attr( $tooltip ),
			esc_html( $letter )
		);
	}
endif;
