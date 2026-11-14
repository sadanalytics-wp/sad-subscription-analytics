<?php
/**
 * Gap-detector interface.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interface SadAnalytics_Gap_Detector_Interface
 *
 * Contract for a "data gap" detector: a coarse, read-only check for
 * host-plugin activity or revenue the free core cannot see from its
 * connected provider(s) alone (e.g. an offline payment plugin active on the
 * same site). Detectors are gathered through the `sadanalytics_gap_detectors`
 * registry (SadAnalytics_Gap_Detectors::all()) -- foundation for tracker 1A.22. Since
 * 1A.22 the free core registers detectors via SadAnalytics_Core::register_gap_detectors()
 * (renewals and PMPro offline payments today), and the dashboard hint, weekly
 * digest, first-sync panel and Connectors-tab upsell all read
 * SadAnalytics_Gap_Detectors::detected(); add-ons register more through the same filter.
 *
 * @since 1.3.0
 */
interface SadAnalytics_Gap_Detector_Interface {

	/**
	 * Whether the condition this detector watches for is currently present
	 * on this install (e.g. the host plugin it reads is active) AND no active
	 * add-on already supplies what its CTA would sell. A detector returns false
	 * while SadAnalytics Pro covers its gap, so no surface upsells an install that has Pro.
	 *
	 * It runs on the warm dashboard render (the first-sync panel and the hint
	 * both call it), so it must issue no query, or only a read already cached for
	 * the request.
	 *
	 * @since 1.3.0
	 * @since 1.3.0 False while an active add-on already supplies the gap.
	 * @return bool
	 */
	public function detect();

	/**
	 * A coarse count characterising the gap, when one can be determined.
	 *
	 * @since 1.3.0
	 * @return int|null Coarse count, or null when a count is not available.
	 */
	public function count();

	/**
	 * Human-readable label describing the detected gap.
	 *
	 * @since 1.3.0
	 * @return string
	 */
	public function label();

	/**
	 * URL for the call-to-action that closes the gap.
	 *
	 * @since 1.3.0
	 * @return string
	 */
	public function cta_url();
}
