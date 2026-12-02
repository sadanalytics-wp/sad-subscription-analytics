<?php
/**
 * Brand mark SVG partial.
 *
 * The eyes + smile glyph in a magenta circle. Inlined as SVG so it inherits
 * color/sizing from the parent without an extra HTTP request.
 *
 * Callers may override the rendered dimensions by setting `$sadanalytics_brand_mark_size`
 * (integer pixels) before including this partial. Defaults to 20×20.
 *
 * The same glyph is also a file, assets/img/sadanalytics-icon.svg, for the Freemius
 * opt-in screen (SadAnalytics_Freemius_Privacy::ICON_PATH); change both.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_brand_mark_size = isset( $sadanalytics_brand_mark_size ) ? (int) $sadanalytics_brand_mark_size : 20;
?>
<svg viewBox="0 0 100 100" width="<?php echo esc_attr( $sadanalytics_brand_mark_size ); ?>" height="<?php echo esc_attr( $sadanalytics_brand_mark_size ); ?>" aria-hidden="true">
	<circle cx="50" cy="50" r="44" fill="#E91E63"/>
	<rect x="32" y="36" width="4" height="8" rx="1" fill="#fff"/>
	<rect x="38" y="32" width="4" height="12" rx="1" fill="#fff"/>
	<rect x="58" y="36" width="4" height="8" rx="1" fill="#fff"/>
	<rect x="64" y="32" width="4" height="12" rx="1" fill="#fff"/>
	<path d="M 28 58 Q 50 76 72 58" stroke="#fff" stroke-width="5" fill="none" stroke-linecap="round"/>
</svg>
