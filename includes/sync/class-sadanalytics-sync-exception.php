<?php
/**
 * Base class for sync fetch failures routed through the batch processor.
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Abstract sync exception. Use from_wp_error() to map a provider WP_Error
 * to the correct transient/fatal subclass.
 *
 * @since 1.0.0
 */
abstract class SadAnalytics_Sync_Exception extends \RuntimeException {

	/** @var string[] Provider WP_Error codes that should NOT be retried. */
	const FATAL_CODES = array( 'sadanalytics_provider_auth', 'sadanalytics_provider_permission', 'sadanalytics_provider_invalid' );

	/**
	 * The fatal codes that mean the stored key is bad or under-scoped, so the
	 * owner is asked to reconnect (SadAnalytics_Core::OPTION_PROVIDER_RECONNECT_REQUIRED).
	 *
	 * @since 1.3.0
	 * @var string[]
	 */
	const RECONNECT_CODES = array( 'sadanalytics_provider_auth', 'sadanalytics_provider_permission' );

	/**
	 * Map a provider WP_Error to a transient or fatal sync exception.
	 *
	 * @since 1.0.0
	 * @param WP_Error $error Provider fetch error.
	 * @return SadAnalytics_Sync_Exception
	 */
	public static function from_wp_error( $error ) {
		$provider_code = ( is_object( $error ) && method_exists( $error, 'get_error_code' ) ) ? $error->get_error_code() : '';
		$message       = ( is_object( $error ) && method_exists( $error, 'get_error_message' ) ) ? $error->get_error_message() : 'Provider fetch failed.';
		if ( in_array( $provider_code, self::FATAL_CODES, true ) ) {
			return new SadAnalytics_Sync_Fatal_Exception( $message, 0, null, $provider_code );
		}
		return new SadAnalytics_Sync_Transient_Exception( $message );
	}
}
