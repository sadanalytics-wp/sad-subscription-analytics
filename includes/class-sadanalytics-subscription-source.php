<?php
/**
 * Subscription source — Native vs Detected.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Subscription_Source
 *
 * String constants matching the `wp_sadanalytics_subscriptions.source` column values.
 * Phase 14 uses these for display (Detected badge); Phase 15 uses them for
 * write-back (Confirm / Mark-as-one-time flips).
 *
 * Existing DB writes (Phase 7+ Stripe normaliser) continue to write the same
 * string literals — this class merely pins the values so future call sites
 * use the constant rather than a raw string.
 *
 * @since 1.0.0
 */
class SadAnalytics_Subscription_Source {

	const NATIVE   = 'native';
	const DETECTED = 'detected';

	/**
	 * All recognized source values.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function all_sources() {
		return array( self::NATIVE, self::DETECTED );
	}

	/**
	 * Pure: is this a recognized source value?
	 *
	 * @since 1.0.0
	 * @param string $source Source value.
	 * @return bool
	 */
	public static function is_valid( $source ) {
		return in_array( (string) $source, self::all_sources(), true );
	}
}
