<?php
/**
 * Non-retryable sync fetch-failure exception.
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * A non-retryable provider fetch failure (auth, permission, invalid request).
 *
 * @since 1.0.0
 * @since 1.3.0 Carries the provider's error code, so only an auth or
 *              permission failure asks the owner to reconnect.
 */
class SadAnalytics_Sync_Fatal_Exception extends SadAnalytics_Sync_Exception {

	/**
	 * The provider WP_Error code this failure came from, or '' when unknown.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	private $provider_code = '';

	/**
	 * Build the exception. The first three parameters are RuntimeException's,
	 * unchanged, so existing callers keep working; the provider code comes last.
	 *
	 * @since 1.3.0 $provider_code.
	 * @param string          $message       Failure message.
	 * @param int             $code          Exception code (RuntimeException's).
	 * @param \Throwable|null $previous      Previous exception (RuntimeException's).
	 * @param string          $provider_code Provider WP_Error code (e.g. 'sadanalytics_provider_auth'), or ''.
	 */
	public function __construct( $message = '', $code = 0, $previous = null, $provider_code = '' ) {
		parent::__construct( (string) $message, (int) $code, $previous );
		$this->provider_code = (string) $provider_code;
	}

	/**
	 * Whether the failure means the stored key is bad or under-scoped, so the
	 * owner should reconnect. An invalid request (a 400 or 404 from the
	 * provider) is fatal too, but reconnecting would not fix it.
	 *
	 * @since 1.3.0
	 * @return bool
	 */
	public function needs_reconnect(): bool {
		return in_array( $this->provider_code, self::RECONNECT_CODES, true );
	}
}
