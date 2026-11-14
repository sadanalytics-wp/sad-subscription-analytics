<?php
/**
 * Retryable sync fetch-failure exception.
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * A retryable provider fetch failure (rate limit, network, 5xx, unknown).
 *
 * @since 1.0.0
 */
class SadAnalytics_Sync_Transient_Exception extends SadAnalytics_Sync_Exception {}
