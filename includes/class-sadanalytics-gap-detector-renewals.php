<?php
/**
 * Free gap detector: upcoming subscription renewals.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Gap_Detector_Renewals
 *
 * Reports how many subscriptions renew in the dashboard's first-paint forward
 * window (SadAnalytics_Page_Data::DASHBOARD_FORWARD_PRESET, the next 30 days) so an
 * acquisition surface can point the owner at Pro's "Upcoming Payments" report
 * (the place those renewals are managed). Fully provider-agnostic: the count is
 * read from the stored wp_sadanalytics_subscriptions rows the free core already
 * maintains, by REUSING SadAnalytics_Dashboard_Flow::upcoming()'s cached forward-window
 * read -- so it issues no query of its own on a warm request. It is called only
 * by admin surfaces, never on a front-end page load.
 *
 * The gap closes while an active add-on claims SadAnalytics_Admin_Pages::FEATURE_UPCOMING:
 * SadAnalytics Pro then already supplies the Upcoming Payments report, so detect() is
 * false and no surface upsells it.
 *
 * @since 1.3.0
 */
class SadAnalytics_Gap_Detector_Renewals implements SadAnalytics_Gap_Detector_Interface {

	/**
	 * Per-instance memo of the renewal count, so one instance's detect() and
	 * count() share one read (SadAnalytics_Core::register_gap_detectors() builds fresh
	 * instances on every SadAnalytics_Gap_Detectors::all() call). Null until first
	 * computed (the real count is always a non-negative int, so null is an
	 * unambiguous "not yet computed" sentinel).
	 *
	 * @since 1.3.0
	 * @var int|null
	 */
	private $count_memo = null;

	/**
	 * Whether there are upcoming renewals to surface.
	 *
	 * False while an active add-on claims SadAnalytics_Admin_Pages::FEATURE_UPCOMING
	 * (SadAnalytics_Admin_Pages::is_feature_claimed()), because that add-on supplies the
	 * Upcoming Payments report this hint points to. The claim is read first, so
	 * a Pro install never pays for the count.
	 *
	 * @since 1.3.0
	 * @since 1.3.0 False while an active add-on claims CLAIMED_FEATURE.
	 * @since 1.3.0 CLAIMED_FEATURE removed; the claim is read through
	 *              SadAnalytics_Admin_Pages::is_feature_claimed().
	 * @return bool True when at least one subscription renews in the window and no
	 *              active add-on supplies the Upcoming Payments report.
	 */
	public function detect() {
		if ( SadAnalytics_Admin_Pages::is_feature_claimed( SadAnalytics_Admin_Pages::FEATURE_UPCOMING ) ) {
			return false;
		}
		return $this->count() > 0;
	}

	/**
	 * Number of subscriptions renewing in the dashboard's first-paint forward
	 * window, provider-agnostic, from stored subscription rows.
	 *
	 * Reuses SadAnalytics_Dashboard_Flow::upcoming()'s cached read for
	 * SadAnalytics_Page_Data::DASHBOARD_FORWARD_PRESET -- the window the dashboard's
	 * Upcoming band paints first -- so no second query is issued (the read is
	 * SadAnalytics_Report_Cache-wrapped and shared with the band).
	 *
	 * @since 1.3.0
	 * @since 1.3.0 Window read from SadAnalytics_Page_Data::DASHBOARD_FORWARD_PRESET.
	 * @return int Count of upcoming renewals (0 when none).
	 */
	public function count() {
		if ( null === $this->count_memo ) {
			$fwd  = SadAnalytics_Report_Range::resolve_forward( SadAnalytics_Page_Data::DASHBOARD_FORWARD_PRESET );
			$flow = new SadAnalytics_Dashboard_Flow();
			$data = $flow->upcoming( $fwd['start'], $fwd['end'] );

			$this->count_memo = isset( $data['count'] ) ? (int) $data['count'] : 0;
		}

		return $this->count_memo;
	}

	/**
	 * Human-readable label describing the gap.
	 *
	 * @since 1.3.0
	 * @return string
	 */
	public function label() {
		return __( 'Upcoming renewals', 'sad-subscription-analytics' );
	}

	/**
	 * URL for the call-to-action that closes the gap.
	 *
	 * @since 1.3.0
	 * @return string
	 */
	public function cta_url() {
		return sadanalytics_pro_url();
	}
}
