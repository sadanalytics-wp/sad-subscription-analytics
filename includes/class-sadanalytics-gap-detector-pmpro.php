<?php
/**
 * Free gap detector: offline PMPro payments.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Gap_Detector_Pmpro
 *
 * ============================================================================
 * SANCTIONED PROVIDER-NAME EXCEPTION (spec section 13).
 * ============================================================================
 * This is the ONE gap-detector file allowed to name a specific host plugin
 * ("PMPro" / Paid Memberships Pro) and read its tables directly, exactly as
 * the accepted SadAnalytics_Stripe_Discount / SadAnalytics_Stripe_Tier_Pricing classes are named
 * for the vendor API shapes they parse. The M6 provider-name audit whitelists
 * THIS FILE. It is not a licence to name a provider anywhere else in the free
 * core, and it must not become the model for a second such exception.
 *
 * The detector reports a COARSE count of members whose payments arrived
 * offline through PMPro -- revenue the free core cannot import from its
 * connected provider(s) -- so an acquisition surface can point the owner at
 * Pro's PMPro connector.
 *
 * SELF-CONTAINED; SHARES NO CODE WITH THE PRO IMPORTER. Detection is a plain
 * host-plugin-active check, closed while SadAnalytics Pro's PMPro connector is registered
 * (CONNECTOR_ID), and never calls SadAnalytics_Provider_Pmpro, SadAnalytics_Pmpro_Reader
 * or SadAnalytics_Pmpro_Filters -- all of which live in the Pro add-on and are absent
 * here. The count is a DELIBERATELY COARSE approximation read straight from
 * PMPro's own orders table; it does NOT reuse Pro's offline-gateway
 * classification (no gateway_environment filter, no fuller gateway mapping) and
 * so MAY legitimately differ from what Pro's connector actually imports. The
 * free teaser and the Pro import are two independent reads by design, so
 * neither can be held to the other's number.
 *
 * It also carries the SadAnalytics_Connector_Gap_Interface marker -- a pure type tag with
 * no members and no behaviour change -- because its gap is a host-plugin
 * CONNECTOR SadAnalytics Pro would supply, so the free Connectors settings tab surfaces
 * it as a "get SadAnalytics Pro" upsell row. A metric-gap detector does not carry it.
 *
 * @since 1.3.0
 */
class SadAnalytics_Gap_Detector_Pmpro implements SadAnalytics_Gap_Detector_Interface, SadAnalytics_Connector_Gap_Interface {

	/**
	 * Unqualified name of PMPro's orders table (site-prefixed at read time).
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const ORDERS_TABLE = 'pmpro_membership_orders';

	/**
	 * The PMPro order status that marks a settled payment.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const SUCCESS_STATUS = 'success';

	/**
	 * The connector id whose registration closes this gap. SadAnalytics Pro registers its
	 * PMPro connector under this id on sadanalytics_register_connectors, and only while it
	 * is active. A registered connector means an active add-on supplies the PMPro
	 * import (whether it is switched on is the Connectors-tab toggle, not a
	 * purchase), so there is nothing to sell. The check is on the id alone, so any
	 * active plugin registering a connector under it closes the gap.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const CONNECTOR_ID = 'pmpro';

	/**
	 * Per-instance memo of the coarse count. Holds an int, or null when the
	 * count cannot be determined; $counted tells the two apart from
	 * "not yet computed".
	 *
	 * @since 1.3.0
	 * @var int|null
	 */
	private $count_memo = null;

	/**
	 * Whether count() has already run on this instance (so a computed null is
	 * memoised, not recomputed).
	 *
	 * @since 1.3.0
	 * @var bool
	 */
	private $counted = false;

	/**
	 * Whether the PMPro host plugin is active on this install and SadAnalytics Pro does
	 * not already supply its import.
	 *
	 * Self-contained: it asks only whether PMPro's own constant or order class
	 * is loaded, and whether a connector is registered under CONNECTOR_ID -- a
	 * key lookup on the filtered connector list, which runs no query and never
	 * loads the Pro add-on's provider classes. False while that connector is
	 * registered: an active add-on (normally SadAnalytics Pro) supplies the PMPro import,
	 * so there is nothing to sell.
	 *
	 * @since 1.3.0
	 * @since 1.3.0 False while a connector is registered under CONNECTOR_ID.
	 * @return bool
	 */
	public function detect() {
		if ( array_key_exists( self::CONNECTOR_ID, SadAnalytics_Connector_Registry::connectors() ) ) {
			return false;
		}
		return defined( 'PMPRO_VERSION' ) || class_exists( 'MemberOrder' );
	}

	/**
	 * A COARSE count of distinct members with an offline PMPro payment.
	 *
	 * Heuristic (deliberately coarse; see the class docblock): the number of
	 * distinct user_id with at least one 'success' order whose gateway is blank
	 * or 'check' -- the two clearest "no electronic gateway recorded" signals.
	 * It intentionally omits the gateway_environment filter and the fuller
	 * gateway classification the Pro connector applies, so this teaser MAY
	 * differ from what Pro imports.
	 *
	 * Returns null (not 0) when it cannot determine a count -- for example when
	 * PMPro is mid-install and its orders table does not exist yet.
	 *
	 * @since 1.3.0
	 * @return int|null Distinct offline members, or null when uncountable.
	 */
	public function count() {
		if ( ! $this->counted ) {
			$this->count_memo = $this->compute_count();
			$this->counted    = true;
		}

		return $this->count_memo;
	}

	/**
	 * Run the coarse offline-member count once, guarding that PMPro's orders
	 * table exists before reading it.
	 *
	 * @since 1.3.0
	 * @return int|null
	 */
	private function compute_count() {
		global $wpdb;

		$table = $wpdb->prefix . self::ORDERS_TABLE;

		// PMPro can be active but mid-install; a missing table is uncountable.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $found !== $table ) {
			return null;
		}

		// The table name is built from the site prefix and a class constant, so
		// it is safe to interpolate; the offline-signal values are bound
		// through prepare().
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is $wpdb->prefix plus ORDERS_TABLE; every value is a $wpdb->prepare() placeholder.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT user_id ) FROM {$table} WHERE status = %s AND gateway IN ( %s, %s )",
				self::SUCCESS_STATUS,
				'',
				'check'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return ( null === $count ) ? null : (int) $count;
	}

	/**
	 * Human-readable label describing the gap.
	 *
	 * @since 1.3.0
	 * @return string
	 */
	public function label() {
		return __( 'Offline PMPro payments', 'sad-subscription-analytics' );
	}

	/**
	 * URL for the call-to-action that closes the gap.
	 *
	 * @since 1.3.0
	 * @return string
	 */
	public function cta_url() {
		return sadanalytics_pro_url();
	}
}
