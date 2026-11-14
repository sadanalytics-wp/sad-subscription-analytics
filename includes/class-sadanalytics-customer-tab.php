<?php
/**
 * Customers internal tabs — All / Subscribers / One-time.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Customer_Tab
 *
 * Tabs on the Customers page split the dataset:
 *   TAB_ALL         — every customer ever (default)
 *   TAB_SUBSCRIBERS — customers with ≥ 1 row in wp_sadanalytics_subscriptions
 *   TAB_ONE_TIME    — customers with zero subscription rows
 *   TAB_UNMATCHED   — customers with no linked WordPress user (wp_user_id IS NULL)
 *
 * Active tab persists via URL (?tab=…) — never user-meta. Counts displayed in
 * the tab strip are static unfiltered totals (do not recount on filter change)
 * so the AJAX query budget on filter change is preserved.
 *
 * @since 1.0.0
 */
class SadAnalytics_Customer_Tab {

	const TAB_ALL         = 'all';
	const TAB_SUBSCRIBERS = 'subscribers';
	const TAB_ONE_TIME    = 'one-time';

	/**
	 * Customers with no linked WordPress user. Reached via the Customers
	 * summary strip's Unmatched card drill-down link.
	 *
	 * @since 1.2.30
	 */
	const TAB_UNMATCHED = 'unmatched';

	/**
	 * URL query parameter that carries the active tab.
	 *
	 * @since 1.0.0
	 */
	const URL_PARAM = 'tab';

	/**
	 * All recognized tab slugs.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function all_tabs() {
		return array( self::TAB_ALL, self::TAB_SUBSCRIBERS, self::TAB_ONE_TIME, self::TAB_UNMATCHED );
	}

	/**
	 * Pure: is this a recognized tab slug?
	 *
	 * @since 1.0.0
	 * @param string $tab Tab slug.
	 * @return bool
	 */
	public static function is_valid( $tab ) {
		return in_array( (string) $tab, self::all_tabs(), true );
	}

	/**
	 * Resolve a URL-supplied tab value against the whitelist.
	 *
	 * @since 1.0.0
	 * @param string|null $url_value Raw value from $_GET (any case, untrusted).
	 * @param string      $default   Fallback when input is missing or unknown.
	 * @return string Validated tab slug.
	 */
	public static function resolve( $url_value, $default = self::TAB_ALL ) {
		$slug = is_string( $url_value ) ? strtolower( trim( $url_value ) ) : '';
		return self::is_valid( $slug ) ? $slug : (string) $default;
	}

	/**
	 * Human-readable label for a tab.
	 *
	 * @since 1.0.0
	 * @param string $tab Tab slug.
	 * @return string Translated label.
	 */
	public static function label_for( $tab ) {
		switch ( $tab ) {
			case self::TAB_SUBSCRIBERS:
				return __( 'Subscribers', 'sad-subscription-analytics' );
			case self::TAB_ONE_TIME:
				return __( 'One-time', 'sad-subscription-analytics' );
			case self::TAB_UNMATCHED:
				return __( 'Unmatched', 'sad-subscription-analytics' );
			case self::TAB_ALL:
			default:
				return __( 'All', 'sad-subscription-analytics' );
		}
	}
}
