<?php
/**
 * The provider for off-processor revenue rows (provider type 'manual', Stage
 * 1.5.2). Credential-free: nothing is fetched from a remote API. It implements
 * the provider contract and the plugin registers it itself
 * (SadAnalytics_Core::ALWAYS_REGISTERED_PROVIDERS), so rows of this type count
 * in every per-provider query, metric, cohort and report exactly like
 * processor revenue.
 *
 * It is intentionally NOT in SadAnalytics_Provider_Manager::get_supported_provider_types(),
 * so the onboarding wizard never offers it as a connect step. Its provider row
 * is created by ensure_provider_row() when the first such row is written.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 * @since 1.3.3 Holds only the provider contract.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Provider_Manual
 *
 * @since 1.1.0
 */
class SadAnalytics_Provider_Manual extends SadAnalytics_Provider_Base {

	const TYPE = 'manual';

	/**
	 * @since 1.1.0
	 * @return string
	 */
	public function get_provider_type(): string {
		return self::TYPE;
	}

	/**
	 * @since 1.1.0
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Manual', 'sad-subscription-analytics' );
	}

	/**
	 * Credential-free: nothing to load.
	 *
	 * @since 1.1.0
	 * @param array $credentials Ignored.
	 * @return void
	 */
	public function set_credentials( array $credentials ): void {
		$this->credentials = array();
	}

	/**
	 * Always connectable.
	 *
	 * @since 1.1.0
	 * @return true
	 */
	public function test_connection() {
		return true;
	}

	/**
	 * Ensure the provider row exists (status active) so per-provider queries and
	 * is_configured() recognise the manual source. Idempotent.
	 *
	 * @since 1.1.0
	 * @param array $credentials Ignored (credential-free).
	 * @return true|WP_Error
	 */
	public function connect( array $credentials = array() ) {
		// A non-empty JSON ('[]') passes save_provider_record()'s active-credentials
		// guard without storing any secret.
		$saved = $this->save_provider_record( self::STATUS_ACTIVE, wp_json_encode( array() ) );
		if ( ! $saved ) {
			return new WP_Error( 'sadanalytics_manual_connect_failed', __( 'Could not enable the manual source.', 'sad-subscription-analytics' ) );
		}
		return true;
	}

	/**
	 * Disconnect marks inactive but KEEPS the data (manual rows are canonical).
	 *
	 * @since 1.1.0
	 * @since 1.2.34 Return tag narrowed to match the body, which returns a bare
	 *               `true` unconditionally.
	 * @return true
	 */
	public function disconnect() {
		$this->save_provider_record( self::STATUS_INACTIVE, wp_json_encode( array() ) );
		return true;
	}

	/**
	 * Empty fetch shape — manual data is authored, not pulled.
	 *
	 * @since 1.1.0
	 * @return array
	 */
	private function empty_result(): array {
		return array( 'data' => array(), 'has_more' => false, 'cursor' => null );
	}

	/**
	 * @since 1.1.0
	 * @param array $params Ignored.
	 * @return array
	 */
	public function fetch_customers( array $params = array() ): array {
		return $this->empty_result();
	}

	/**
	 * @since 1.1.0
	 * @param array $params Ignored.
	 * @return array
	 */
	public function fetch_subscriptions( array $params = array() ): array {
		return $this->empty_result();
	}

	/**
	 * @since 1.1.0
	 * @param array $params Ignored.
	 * @return array
	 */
	public function fetch_payments( array $params = array() ): array {
		return $this->empty_result();
	}

	/**
	 * @since 1.1.0
	 * @param array $params Ignored.
	 * @return array
	 */
	public function fetch_invoices( array $params = array() ): array {
		return $this->empty_result();
	}
}
