<?php
/**
 * Sync settings helpers — canonical option maps shared across UI surfaces.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Sync_Settings
 *
 * All-static. Provides the single source of truth for historical-months
 * options so both the onboarding wizard and Settings > Data Sync render
 * identical option lists from one place.
 *
 * @since 1.0.0
 */
class SadAnalytics_Sync_Settings {

	/**
	 * Default historical-sync window in months.
	 *
	 * Single source of truth for the fallback used when the setting is unset
	 * or invalid, across the reader, the save handler, and the Settings UI.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const DEFAULT_HISTORICAL_MONTHS = 24;

	/**
	 * Current historical-sync-months setting with default fallback.
	 *
	 * Single source of truth for reading the setting so both the onboarding
	 * sync step and any other view don't duplicate the get_option + default logic.
	 *
	 * @since 1.0.0
	 * @return int Months value (one of the keys in historical_months_options()).
	 */
	public static function get_historical_months() {
		$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		$months   = isset( $settings['historical_sync_months'] ) ? (int) $settings['historical_sync_months'] : self::DEFAULT_HISTORICAL_MONTHS;
		$allowed  = array_keys( self::historical_months_options() );
		return in_array( $months, $allowed, true ) ? $months : self::DEFAULT_HISTORICAL_MONTHS;
	}

	/**
	 * Canonical map of allowed historical-sync-months values to display labels.
	 *
	 * Used by:
	 *  - admin/views/partials/onboarding/step-sync.php
	 *  - admin/views/tabs/tab-sync.php
	 *  - SadAnalytics_Ajax_Handler::handle_save_settings() whitelist
	 *
	 * @since 1.0.0
	 * @return array<int, string> Months (int) => translated label.
	 */
	public static function historical_months_options() {
		return array(
			3  => __( '3 months', 'sad-subscription-analytics' ),
			6  => __( '6 months', 'sad-subscription-analytics' ),
			12 => __( '12 months', 'sad-subscription-analytics' ),
			18 => __( '18 months', 'sad-subscription-analytics' ),
			24 => __( '24 months', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Friendly duration phrases keyed by month value, for prose surfaces.
	 *
	 * Used by the onboarding sync-step lead sentence (e.g. "2 years" rather
	 * than the dropdown's "24 months"). Keys match historical_months_options().
	 * Localised onto the wizard script as window.sadanalyticsOnboarding.durationPhrases
	 * so the JS can swap the phrase in place when the window changes.
	 *
	 * @since 1.0.0
	 * @return array<int, string> Months (int) => translated phrase.
	 */
	public static function historical_duration_phrases() {
		return array(
			3  => __( '3 months', 'sad-subscription-analytics' ),
			6  => __( '6 months', 'sad-subscription-analytics' ),
			12 => __( '1 year', 'sad-subscription-analytics' ),
			18 => __( '18 months', 'sad-subscription-analytics' ),
			24 => __( '2 years', 'sad-subscription-analytics' ),
		);
	}
}
