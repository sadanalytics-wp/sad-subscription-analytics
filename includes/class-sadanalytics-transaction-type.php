<?php
/**
 * Transaction type — Recurring vs Single payment.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Transaction_Type
 *
 * Whitelist + display labels for the Transactions page type pill / filter chip.
 *
 * Database storage: the underlying truth is `wp_sadanalytics_payments.is_subscription_payment`
 * (TINYINT). These slugs ride only the UI / URL surface; the query layer
 * translates RECURRING ↔ is_subscription_payment=1, SINGLE_PAYMENT ↔ =0.
 *
 * @since 1.0.0
 */
class SadAnalytics_Transaction_Type {

	const TYPE_RECURRING      = 'recurring';
	const TYPE_SINGLE_PAYMENT = 'single-payment';

	/**
	 * URL query parameter that carries the active type filter.
	 *
	 * @since 1.0.0
	 */
	const URL_PARAM = 'type';

	/**
	 * All recognized type slugs.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function all_types() {
		return array( self::TYPE_RECURRING, self::TYPE_SINGLE_PAYMENT );
	}

	/**
	 * Pure: is this a recognized type slug?
	 *
	 * @since 1.0.0
	 * @param string $type Type slug.
	 * @return bool
	 */
	public static function is_valid( $type ) {
		return in_array( (string) $type, self::all_types(), true );
	}

	/**
	 * Resolve a URL-supplied type value against the whitelist.
	 *
	 * Empty / unknown values resolve to empty string (meaning "no filter").
	 *
	 * @since 1.0.0
	 * @param string|null $url_value Raw value from $_GET.
	 * @param string      $default   Fallback when input is missing or unknown ('' = no filter).
	 * @return string Validated type slug, or $default.
	 */
	public static function resolve( $url_value, $default = '' ) {
		$slug = is_string( $url_value ) ? strtolower( trim( $url_value ) ) : '';
		return self::is_valid( $slug ) ? $slug : (string) $default;
	}

	/**
	 * Display label for a type slug. "Recurring" / "Single payment".
	 *
	 * @since 1.0.0
	 * @param string $type Type slug.
	 * @return string Translated label.
	 */
	public static function label_for( $type ) {
		switch ( $type ) {
			case self::TYPE_RECURRING:
				return __( 'Recurring', 'sad-subscription-analytics' );
			case self::TYPE_SINGLE_PAYMENT:
				return __( 'Single payment', 'sad-subscription-analytics' );
			default:
				return '';
		}
	}

	/**
	 * Convert a type slug to the matching `is_subscription_payment` column value.
	 *
	 * @since 1.0.0
	 * @param string $type Type slug.
	 * @return int|null 1 for recurring, 0 for single payment, null when no filter.
	 */
	public static function to_is_subscription_payment( $type ) {
		switch ( $type ) {
			case self::TYPE_RECURRING:
				return 1;
			case self::TYPE_SINGLE_PAYMENT:
				return 0;
			default:
				return null;
		}
	}
}
