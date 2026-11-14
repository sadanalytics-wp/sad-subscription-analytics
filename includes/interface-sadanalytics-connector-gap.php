<?php
/**
 * Connector-gap marker interface.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interface SadAnalytics_Connector_Gap_Interface
 *
 * Pure tag (marker) interface: it carries NO members of its own. A gap detector
 * implements it ALONGSIDE SadAnalytics_Gap_Detector_Interface -- which stays the surface
 * every consumer reads -- to declare that its gap is a host-plugin CONNECTOR the
 * SadAnalytics Pro add-on would supply, as opposed to a metric gap.
 *
 * The free Connectors settings tab surfaces each gap detector that BOTH
 * implements this marker AND currently detect()s as a "get SadAnalytics Pro" upsell row,
 * sourced provider-agnostically from SadAnalytics_Gap_Detectors::detected() with this
 * interface (see admin/views/shared/connector-upsell.php). A detector whose gap
 * is a metric rather than a connector -- SadAnalytics_Gap_Detector_Renewals, say -- does
 * NOT implement this marker and so never appears on that tab. A future
 * host-plugin adapter needs only to implement this marker to appear there, with
 * no change to the tab or the partial.
 *
 * @since 1.3.0
 */
interface SadAnalytics_Connector_Gap_Interface {
}
