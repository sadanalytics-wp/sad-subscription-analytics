<?php
/**
 * Manual / off-processor data source (Stage 1.5.2). Credential-free: data is
 * authored in the admin (manual entry + CSV import), not pulled from a remote API.
 * Implements the provider contract so every per-provider query, metric, cohort, and
 * report treats manual revenue exactly like processor revenue.
 *
 * It is intentionally NOT in SadAnalytics_Provider_Manager::get_supported_provider_types(),
 * so the onboarding wizard never offers it as a connect step. The provider row is
 * created lazily (ensure_provider_row()) on the first manual write.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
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
	 *               `true` unconditionally — the same correction its PMPro
	 *               sibling received, whose body is identical.
	 * @return true
	 */
	public function disconnect() {
		$this->save_provider_record( self::STATUS_INACTIVE, wp_json_encode( array() ) );
		return true;
	}

	/**
	 * Whether manual entry is available on this install. Manual is hidden when a
	 * connector already imports off-processor payments (it would double-count
	 * MRR and subscriber counts if the owner also hand-entered the same rows).
	 *
	 * This gates the ENTRY POINTS only (the admin UI + the AJAX endpoints in
	 * SadAnalytics_Ajax_Handler) — SadAnalytics_Manual_Entry's persistence writers stay callable
	 * regardless, so data repair and programmatic use keep working, and any
	 * manual rows already on record keep counting in MRR/reports/metrics.
	 *
	 * @since 1.2.30
	 * @return bool
	 */
	public static function is_available(): bool {
		$available = self::is_available_from_descriptors( SadAnalytics_Connector_Registry::descriptors() );
		/**
		 * Filters manual-payments availability.
		 *
		 * @since 1.2.30
		 * @param bool $available Computed availability (false when an enabled
		 *                        connector already covers the install).
		 */
		return (bool) apply_filters( 'sadanalytics_manual_available', $available );
	}

	/**
	 * Pure availability derivation from connector descriptor rows. False when
	 * ANY row will actually import — a connector row whose will_import is false
	 * (not detected, or switched off) leaves Manual available, so the owner is
	 * never stranded with no way to record revenue at all.
	 *
	 * @since 1.2.30
	 * @since 1.2.33 Reads will_import rather than detected && enabled, so a
	 *               connector that cannot import (unlicensed) no longer
	 *               suppresses manual entry.
	 * @param array $descriptors Rows of { will_import: bool, ... }, as
	 *                           returned by SadAnalytics_Connector_Registry::descriptors().
	 * @return bool
	 */
	public static function is_available_from_descriptors( array $descriptors ): bool {
		foreach ( $descriptors as $d ) {
			if ( ! empty( $d['will_import'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Names of every connector descriptor that will actually import — the
	 * names-returning sibling of is_available_from_descriptors() above. Used
	 * by the manual explainer to name the connector(s) already covering an
	 * owner's off-processor revenue, so a connector that is merely detected
	 * but switched off (will_import false) is never credited with importing
	 * anything.
	 *
	 * @since 1.3.0
	 * @param array $descriptors Rows of { name: string, will_import: bool, ... },
	 *                           as returned by SadAnalytics_Connector_Registry::descriptors().
	 * @return string[] The `name` of every will_import row, in input order. A
	 *                  row with an empty or missing name is skipped.
	 */
	public static function importing_connector_names( array $descriptors ): array {
		$names = array();
		foreach ( $descriptors as $d ) {
			if ( empty( $d['will_import'] ) ) {
				continue;
			}
			if ( empty( $d['name'] ) ) {
				continue;
			}
			$names[] = $d['name'];
		}
		return $names;
	}

	/**
	 * ONE copy source for the "manual is unavailable" message — consumed by
	 * every gate surface (AJAX error, page notice, CSV-template die message)
	 * so a future copy edit can never miss one of them.
	 *
	 * @since 1.2.30
	 * @return string
	 */
	public static function unavailable_message(): string {
		return __( 'Manual payments are handled by your connected membership plugin. Manage connectors under Settings.', 'sad-subscription-analytics' );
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
