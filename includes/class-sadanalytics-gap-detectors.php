<?php
/**
 * Gap-detector registry.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Gap_Detectors
 *
 * Collects every SadAnalytics_Gap_Detector_Interface instance an add-on registers
 * through the `sadanalytics_gap_detectors` filter, dropping any non-conforming entry
 * so a malformed listener cannot break a consumer. Foundation for tracker
 * 1A.22. Since 1A.22 the free core registers two detectors (renewals and PMPro
 * offline payments) through SadAnalytics_Core::register_gap_detectors(), so all() returns
 * those on a bare install; add-ons add more through the same filter.
 *
 * @since 1.3.0
 */
class SadAnalytics_Gap_Detectors {

	/**
	 * Every registered, conforming gap detector.
	 *
	 * @since 1.3.0
	 * @return SadAnalytics_Gap_Detector_Interface[]
	 */
	public static function all() {
		/**
		 * Filters the registered gap detectors.
		 *
		 * @since 1.3.0
		 * @param SadAnalytics_Gap_Detector_Interface[] $detectors Registered gap detectors.
		 */
		$list = (array) apply_filters( 'sadanalytics_gap_detectors', array() );
		return array_values( array_filter( $list, array( __CLASS__, 'is_detector' ) ) );
	}

	/**
	 * The open gaps: every registered detector whose detect() is true, in
	 * registration order. Given an interface, a detector that does not
	 * implement it is skipped BEFORE detect() is asked, so a surface that shows
	 * one kind of gap never pays for another kind's check.
	 *
	 * Not memoised: all() re-runs the sadanalytics_gap_detectors filter, whose core
	 * listener builds fresh detector instances each time, and a claim can change
	 * within one request (tests render, change it, and render again).
	 *
	 * @since 1.3.0
	 * @param string $interface_name Optional interface a detector must implement.
	 *                               Pass Foo::class rather than a string literal
	 *                               so tooling can check the name: instanceof an
	 *                               unknown name is silently false.
	 * @return SadAnalytics_Gap_Detector_Interface[]
	 */
	public static function detected( $interface_name = '' ) {
		$open = array();
		foreach ( self::all() as $detector ) {
			if ( '' !== $interface_name && ! ( $detector instanceof $interface_name ) ) {
				continue;
			}
			if ( $detector->detect() ) {
				$open[] = $detector;
			}
		}
		return $open;
	}

	/**
	 * Whether a filtered value conforms to SadAnalytics_Gap_Detector_Interface.
	 *
	 * @since 1.3.0
	 * @param mixed $d Candidate value from the filtered list.
	 * @return bool
	 */
	public static function is_detector( $d ) {
		return $d instanceof SadAnalytics_Gap_Detector_Interface;
	}
}
