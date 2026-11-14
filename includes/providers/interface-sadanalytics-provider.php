<?php
/**
 * Provider interface.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interface SadAnalytics_Provider_Interface
 *
 * Contract that every payment provider must implement.
 * All provider-specific SDK code stays inside the implementing class.
 *
 * === Adding a New Provider ===
 *
 * 1. Create `includes/providers/class-sadanalytics-provider-{type}.php`
 *    where {type} is your lowercase provider identifier (e.g. 'paypal').
 * 2. Extend SadAnalytics_Provider_Base and implement this interface.
 * 3. Register via the `sadanalytics_register_providers` action:
 *
 *    add_action( 'sadanalytics_register_providers', 'my_plugin_register_providers' );
 *    function my_plugin_register_providers( SadAnalytics_Provider_Manager $manager ) {
 *        $manager->register( new My_Provider() );
 *    }
 *
 * 4. Apply `sadanalytics_normalize_customer`, `sadanalytics_normalize_subscription`,
 *    `sadanalytics_normalize_payment` and `sadanalytics_normalize_invoice` inside your fetch
 *    methods so third parties can mutate records without forking the class.
 *
 *    ⚠⚠ THIS IS AN INSTRUCTION, NOT A GUARANTEE, and the four @return blocks
 *    below used to promise consumers it had been followed. Nothing enforces it:
 *    of the implementors shipped today only SadAnalytics_Provider_Stripe applies any of
 *    the four. A consumer that depends on a normalize filter must apply it
 *    itself -- and note that doing so re-fires it for Stripe records, which is
 *    not established as idempotent.
 *
 *    The retraction lives HERE and the @return blocks point at it. It was
 *    written into one of the four and left out of the other three, which is how
 *    one statement in four places gets corrected in one.
 *
 * === Fetch Method Return Shape ===
 *
 *    array(
 *        'data'     => array,        // Normalized records (see SadAnalytics_Provider_Stripe for field names)
 *        'has_more' => bool,         // Whether a next page is available
 *        'cursor'   => string|null,  // Opaque pagination cursor; null when complete
 *    )
 *
 * === Error Handling Contract ===
 *
 * Fetch methods must NEVER let a PHP exception propagate out — catch every
 * exception the underlying SDK/HTTP client can throw inside the method. On
 * any API error (auth, rate limit, network, unexpected response, ...) return
 * a WP_Error, not the empty/no-op result shape above. SadAnalytics_Provider_Stripe's
 * paginate() is the reference implementation: it catches every SDK exception
 * and returns `new WP_Error( $code, $message )`, choosing $code from a fixed
 * set of classification strings (auth/permission/invalid/network/rate-limit/
 * server/unknown).
 *
 * The sync engine depends on that WP_Error to decide whether a failed fetch
 * is retryable: SadAnalytics_Sync_Exception::from_wp_error() maps the error code to
 * either SadAnalytics_Sync_Fatal_Exception (stops the sync run, surfaces to the admin)
 * or SadAnalytics_Sync_Transient_Exception (retried on the next scheduled attempt) via
 * a fixed FATAL_CODES allowlist (auth / permission / invalid-request codes;
 * everything else is treated as transient). Returning an empty result instead
 * of a WP_Error on a real API error hides the failure from this classifier
 * entirely — sync reports success with zero rows fetched rather than retrying
 * or surfacing the error, silently under-syncing the account. The empty
 * result shape (`'data' => array(), 'has_more' => false, 'cursor' => null`)
 * is reserved for a genuine "nothing to fetch" response, e.g. missing
 * credentials (see SadAnalytics_Provider_Stripe::paginate()) — not for API errors.
 *
 * === Deliberate deviation from Phase 2 spec ===
 *
 * The spec declares fetch_*( string $since_utc = '' ). The implementation uses
 * fetch_*( array $params = [] ) to carry the pagination cursor alongside
 * created_after and limit in a single argument. The string signature cannot
 * support cursor-based pagination required by SadAnalytics_Batch_Processor without a
 * second parameter, so array params are used throughout.
 *
 * @since 1.0.0
 * @since 1.2.33 Rewrote the "Adding a New Provider" example, which called
 *               the nonexistent SadAnalytics_Provider_Manager::register_provider()
 *               (the real method is register()) — copying the example
 *               fataled. Replaced the "return an empty result on any API
 *               error / never throw" prose, which contradicted every fetch
 *               method's own `@return array|WP_Error` docblock below and the
 *               real Stripe implementation, with the WP_Error contract the
 *               sync engine's retry/fatal classifier actually depends on.
 */
interface SadAnalytics_Provider_Interface {

	/**
	 * Machine-readable provider type identifier used as a DB and JS key.
	 *
	 * Must be lowercase alphanumeric (underscores allowed). e.g. 'stripe', 'paypal'.
	 * This value is persisted in wp_sadanalytics_providers.provider_type — changing it on
	 * an existing install orphans rows, so treat it as immutable once deployed.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function get_provider_type(): string;

	/**
	 * Human-readable display name shown in the admin settings UI.
	 *
	 * e.g. 'Stripe', 'PayPal'
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function get_name(): string;

	/**
	 * Validate the current credentials against the live provider API.
	 *
	 * Must never throw — catch all exceptions and return WP_Error on any failure,
	 * including network errors, invalid keys, or unexpected API responses.
	 *
	 * @since 1.0.0
	 * @return true|WP_Error True if the API accepted the credentials, WP_Error on failure.
	 */
	public function test_connection();

	/**
	 * Validate credentials and persist them encrypted to the database.
	 *
	 * Calls set_credentials() then test_connection() internally. On success, saves
	 * encrypted credentials via save_provider_record() with status 'active'. The
	 * provider is then immediately available through SadAnalytics_Provider_Manager::get_active_providers().
	 *
	 * Fires the `sadanalytics_credentials_saved` action on success (via SadAnalytics_Provider_Base).
	 *
	 * @since 1.0.0
	 * @param array $credentials Plaintext key/value credential pairs.
	 *                           For Stripe: { api_key: string, mode: 'test'|'live' }
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function connect( array $credentials );

	/**
	 * Clear credentials and mark the provider inactive in the database.
	 *
	 * After disconnect, get_active_providers() will no longer return this provider.
	 * Fires the `sadanalytics_credentials_cleared` action on success (via SadAnalytics_Provider_Base).
	 *
	 * @since 1.0.0
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function disconnect();

	/**
	 * Fetch one page of customers from the provider API.
	 *
	 * @since 1.0.0
	 * @param array $params {
	 *     @type string $cursor        Opaque cursor returned by a prior call (pagination).
	 *     @type int    $limit         Records per page. Provider may enforce its own maximum.
	 *     @type int    $created_after Unix timestamp — only return records created after this time.
	 * }
	 * @return array|WP_Error array {
	 *     @type array       $data     Customer records as the implementor returned them (see step 4).
	 *     @type bool        $has_more Whether another page is available.
	 *     @type string|null $cursor   Cursor for the next call, or null when complete.
	 * } on success, WP_Error on fetch failure.
	 */
	public function fetch_customers( array $params = array() );

	/**
	 * Fetch one page of subscriptions from the provider API.
	 *
	 * @since 1.0.0
	 * @param array $params {
	 *     @type string $cursor        Opaque cursor from a prior response.
	 *     @type int    $limit         Records per page.
	 *     @type int    $created_after Unix timestamp cutoff.
	 * }
	 * @return array|WP_Error array {
	 *     @type array       $data     Subscription records as the implementor returned them (see step 4).
	 *     @type bool        $has_more Whether another page is available.
	 *     @type string|null $cursor   Cursor for the next call, or null when complete.
	 * } on success, WP_Error on fetch failure.
	 */
	public function fetch_subscriptions( array $params = array() );

	/**
	 * Fetch one page of payments or charges from the provider API.
	 *
	 * @since 1.0.0
	 * @param array $params {
	 *     @type string $cursor        Opaque cursor from a prior response.
	 *     @type int    $limit         Records per page.
	 *     @type int    $created_after Unix timestamp cutoff.
	 * }
	 * @return array|WP_Error array {
	 *     @type array       $data     Payment records as the implementor returned them (see step 4).
	 *     @type bool        $has_more Whether another page is available.
	 *     @type string|null $cursor   Cursor for the next call, or null when complete.
	 * } on success, WP_Error on fetch failure.
	 */
	public function fetch_payments( array $params = array() );

	/**
	 * Fetch one page of invoices from the provider API.
	 *
	 * @since 1.0.0
	 * @param array $params {
	 *     @type string $cursor        Opaque cursor from a prior response.
	 *     @type int    $limit         Records per page.
	 *     @type int    $created_after Unix timestamp cutoff.
	 * }
	 * @return array|WP_Error array {
	 *     @type array       $data     Invoice records as the implementor returned them (see step 4).
	 *     @type bool        $has_more Whether another page is available.
	 *     @type string|null $cursor   Cursor for the next call, or null when complete.
	 * } on success, WP_Error on fetch failure.
	 */
	public function fetch_invoices( array $params = array() );

	/**
	 * Return a URL to view this customer in the provider's dashboard.
	 *
	 * Used by the Phase 13 Dashboard UI to render clickable customer links.
	 * Return an empty string if the provider has no customer-level dashboard URL.
	 *
	 * @since 1.0.0
	 * @param string $provider_customer_id Provider-side customer ID (e.g. 'cus_xxx').
	 * @return string Absolute URL, or empty string if not applicable.
	 */
	public function get_customer_url( string $provider_customer_id ): string;

	/**
	 * Extract a best-effort product label from a one-off payment / charge record.
	 *
	 * For one-off (non-subscription) payments only. Subscription payments must
	 * return null — subscription rows carry plan_id / plan_name which serve as
	 * the grouping key elsewhere.
	 *
	 * Implementations should resolve in this priority order:
	 *   1. Provider-specific metadata key (e.g. Stripe charge.metadata.sadanalytics_product)
	 *      — opt-in convention for future MemberPress / LearnDash / WooCommerce
	 *      adapters to write a canonical SKU.
	 *   2. Free-text description (provider native field).
	 *   3. null when nothing usable can be extracted.
	 *
	 * The returned label is stored in wp_sadanalytics_payments.product_label and surfaces
	 * as the `one_off_product_breakdown` metric. That metric key is the stable
	 * thing to name here: the grouping method behind it is PRIVATE to
	 * SadAnalytics_Metrics_Calculator, and the name this block used to give it
	 * ("calculate_..._breakdown()") has never existed in the tree.
	 *
	 * Implementations should trim whitespace, collapse internal whitespace runs,
	 * and truncate to 255 characters (the column width).
	 *
	 * @since 1.0.0
	 * @param array $charge_data Normalised provider payment/charge data.
	 * @return string|null Best-effort label, or null when unextractable.
	 */
	public function extract_product_label( array $charge_data ): ?string;
}
