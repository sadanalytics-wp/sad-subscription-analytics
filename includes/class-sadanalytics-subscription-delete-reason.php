<?php
/**
 * Subscription deletion reason constants.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Subscription_Delete_Reason
 *
 * Typed constants for the reason field on the sadanalytics_subscription_deleted hook.
 * Future phases may add additional reasons (e.g. GDPR erasure).
 *
 * @since 1.0.0
 */
class SadAnalytics_Subscription_Delete_Reason {

	/**
	 * Subscription was deleted because the admin marked the detected pattern as one-time.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const MARKED_ONE_TIME = 'marked_one_time';
}
