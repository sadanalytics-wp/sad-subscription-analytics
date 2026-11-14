<?php
/**
 * Stripe provider implementation.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Provider_Stripe
 *
 * Implements SadAnalytics_Provider_Interface for Stripe.
 * All Stripe SDK usage is contained within this class.
 */
class SadAnalytics_Provider_Stripe extends SadAnalytics_Provider_Base {

	/**
	 * Provider type identifier.
	 */
	const TYPE = 'stripe';

	/**
	 * Stripe API version this plugin targets.
	 * Pinned to prevent silent breaking changes when Stripe upgrades its default.
	 */
	const API_VERSION = '2023-10-16';

	/**
	 * Number of records to fetch per API page.
	 */
	const BATCH_SIZE = 100;

	/**
	 * Milliseconds to sleep between paginated API calls to stay within rate limits.
	 */
	const THROTTLE_MS = 100;

	/**
	 * Maximum number of products loaded into the plan-name map. A runaway guard
	 * for accounts with very large catalogues; far beyond a typical plan set.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const PRODUCT_MAP_MAX = 1000;

	/**
	 * Maximum number of tiered-price tier tables held in the per-request map.
	 * Mirrors PRODUCT_MAP_MAX's bounded-cache pattern to prevent unbounded growth
	 * on accounts with very large plan catalogues.
	 *
	 * @since 1.1.0
	 */
	const TIER_MAP_MAX = 500;

	/**
	 * Transient kind slug for the per-run product-name map.
	 *
	 * @since 1.1.0
	 */
	const TRANSIENT_KIND_PMAP = 'pmap';

	/**
	 * Transient kind slug for the per-run tier-price map.
	 *
	 * @since 1.1.0
	 */
	const TRANSIENT_KIND_TMAP = 'tmap';

	/**
	 * Expand paths used for subscription list and retrieve calls.
	 * Shared by fetch_subscriptions() and the MRR reconciler so both see the same
	 * object shape. `data.items.data.price` (4 levels — Stripe caps expand at 4;
	 * the 5-level `…price.product` path fails the whole call). `data.customer`
	 * (2 levels) is a separate path needed for resolve_discount().
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const SUBSCRIPTION_EXPAND = array( 'data.items.data.price', 'data.customer' );

	/**
	 * Accepted Stripe API key prefixes: standard secret (sk_*) and restricted (rk_*),
	 * in both test and live modes. Restricted-key support landed 2026-05-22.
	 */
	const KEY_PREFIX_PATTERN = '/^(sk_test_|sk_live_|rk_test_|rk_live_)[a-zA-Z0-9]{20,}$/';

	/**
	 * Key prefixes that identify a test-mode key.
	 *
	 * @var string[]
	 */
	const TEST_KEY_PREFIXES = array( 'sk_test_', 'rk_test_' );

	/**
	 * Key prefixes that identify a live-mode key.
	 *
	 * @var string[]
	 */
	const LIVE_KEY_PREFIXES = array( 'sk_live_', 'rk_live_' );

	/**
	 * Stripe SDK class FQN => scope-label slug. The probe in test_connection() walks
	 * this map, calling ::all(['limit'=>1]) on each class to validate that a restricted
	 * key has Read permission for the resource. Standard sk_* keys always pass.
	 *
	 * Filterable via `sadanalytics_stripe_required_scopes` so third-party code can extend the
	 * probe surface. Slug values are mapped to translated human labels in
	 * {@see scope_labels()} for inclusion in the missing-scopes error message.
	 *
	 * @var array<string,string>
	 */
	const REQUIRED_SCOPES = array(
		\SadAnalytics\Vendor\Stripe\Customer::class     => 'customers',
		\SadAnalytics\Vendor\Stripe\Subscription::class => 'subscriptions',
		\SadAnalytics\Vendor\Stripe\Charge::class       => 'charges',
		\SadAnalytics\Vendor\Stripe\Invoice::class      => 'invoices',
		\SadAnalytics\Vendor\Stripe\Price::class        => 'prices',
	);

	/**
	 * Stripe-specific noise patterns added on top of the provider-agnostic base set.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const STRIPE_NOISE_PATTERNS = array(
		'/^Charge for customer cus_[A-Za-z0-9]+$/i',
		'/^Stripe (payment|charge)$/i',
	);

	/**
	 * Charge metadata key whose value names a one-off charge's product, ahead of
	 * the charge description. An opt-in convention an integration plugin may use.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const PRODUCT_LABEL_METADATA_KEY = 'sadanalytics_product';

	/**
	 * Per-request cache of Stripe product id => product name, used to resolve
	 * plan_name during subscription normalization. Stripe caps `expand` at 4
	 * levels, so the product cannot be expanded inline within the subscription
	 * list (`data.items.data.price.product` is 5 levels); names come from one
	 * best-effort Product list call instead. Null until first resolved; an empty
	 * array means "already attempted, none available" (e.g. a restricted key
	 * without Products read) so the lookup is not retried per item.
	 *
	 * @since 1.0.0
	 * @var array<string,string>|null
	 */
	private $product_name_map = null;

	/**
	 * Per-request cache of price id => { tiers, tiers_mode } | null for tiered
	 * prices. Keyed by price id (array_key_exists guards re-fetch); a null value
	 * means "fetched, unavailable". Initialized empty.
	 *
	 * @since 1.0.0
	 * @var array<string,array|null>
	 */
	private $tier_price_map = array();

	/**
	 * Active sync-job id for this provider, resolved once per request. -1 = not
	 * yet resolved; 0 = none active (no run-scoped caching available).
	 *
	 * @var int
	 */
	private $sync_job_id = -1;

	/** @var bool Whether the per-run tier map has been hydrated this request. */
	private $tier_map_hydrated = false;

	/** @var bool Whether new entries were added to $tier_price_map since the last flush. */
	private $tier_map_dirty = false;

	/**
	 * Merge Stripe-specific noise patterns on top of the base set.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	protected static function get_noise_patterns(): array {
		static $merged = null;
		if ( null === $merged ) {
			$merged = array_merge( parent::get_noise_patterns(), self::STRIPE_NOISE_PATTERNS );
		}
		return $merged;
	}

	// -------------------------------------------------------------------------
	// SadAnalytics_Provider_Interface — identity methods
	// -------------------------------------------------------------------------

	/**
	 * @since 1.0.0
	 * @return string
	 */
	public function get_provider_type(): string {
		return self::TYPE;
	}

	/**
	 * @since 1.0.0
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Stripe', 'sad-subscription-analytics' );
	}

	// -------------------------------------------------------------------------
	// SadAnalytics_Provider_Interface — dashboard URL
	// -------------------------------------------------------------------------

	/**
	 * Whether the stored Stripe credentials are configured for test mode.
	 *
	 * Reads `mode` from the decrypted credentials. Returns false when no
	 * credentials are loaded (treat as live to avoid leaking /test/ URLs
	 * into production analytics output).
	 *
	 * @since 1.0.0
	 * @return bool True when the active credentials use test mode.
	 */
	public function is_test_mode(): bool {
		return isset( $this->credentials['mode'] ) && 'test' === $this->credentials['mode'];
	}

	/**
	 * Return the Stripe Dashboard URL for the given customer.
	 *
	 * @since 1.0.0
	 * @param string $provider_customer_id Stripe customer ID, e.g. 'cus_xxx'.
	 * @return string
	 */
	public function get_customer_url( string $provider_customer_id ): string {
		$base = $this->is_test_mode()
			? 'https://dashboard.stripe.com/test/customers/'
			: 'https://dashboard.stripe.com/customers/';
		return $base . rawurlencode( $provider_customer_id );
	}

	/**
	 * Extract a one-off product label from a Stripe charge.
	 *
	 * Priority chain (Phase 11c):
	 *   1. charge.metadata.sadanalytics_product (self::PRODUCT_LABEL_METADATA_KEY) — an opt-in canonical SKU an integration plugin may set.
	 *   2. charge.description — Stripe's native free-text field.
	 *   3. null when nothing usable can be extracted (returned via the base default).
	 *
	 * @since 1.0.0
	 * @param array $charge_data Normalised charge data including 'description' and 'provider_metadata'.
	 * @return string|null
	 */
	public function extract_product_label( array $charge_data ): ?string {
		$metadata = isset( $charge_data['provider_metadata'] ) && is_array( $charge_data['provider_metadata'] )
			? $charge_data['provider_metadata']
			: array();
		if ( isset( $metadata[ self::PRODUCT_LABEL_METADATA_KEY ] ) && is_string( $metadata[ self::PRODUCT_LABEL_METADATA_KEY ] ) ) {
			$from_meta = self::normalize_product_label( $metadata[ self::PRODUCT_LABEL_METADATA_KEY ] );
			if ( null !== $from_meta ) {
				/** Filter documented in {@see SadAnalytics_Provider_Base::extract_product_label()}. */
				$from_meta = apply_filters( 'sadanalytics_one_off_product_label', $from_meta, $charge_data, $this->get_provider_type() );
				/** Guard: reject an empty string (or a non-string) as null, so a blank product name is never stored (product_label is DEFAULT NULL, so '' would persist as a real empty label). */
				return ( is_string( $from_meta ) && '' !== $from_meta ) ? $from_meta : null;
			}
		}
		return parent::extract_product_label( $charge_data );
	}

	// -------------------------------------------------------------------------
	// SadAnalytics_Provider_Interface — credential methods
	// -------------------------------------------------------------------------

	/**
	 * Set in-memory credentials and configure the Stripe SDK.
	 *
	 * Accepts standard secret keys (sk_test_* / sk_live_*) and restricted keys
	 * (rk_test_* / rk_live_*). For restricted keys the per-resource Read scopes
	 * are validated by {@see test_connection()} at connect time.
	 *
	 * @since 1.0.0
	 * @param array $credentials Must contain 'api_key' (sk_* or rk_*). Optionally 'mode'.
	 * @return void
	 */
	public function set_credentials( array $credentials ): void {
		$key = isset( $credentials['api_key'] ) ? sanitize_text_field( $credentials['api_key'] ) : '';

		if ( ! preg_match( self::KEY_PREFIX_PATTERN, $key ) ) {
			sadanalytics_debug_log( 'Stripe set_credentials(): invalid API key format — credentials cleared.' );
			$this->credentials = array();
			return;
		}

		$mode = ( isset( $credentials['mode'] ) && in_array( $credentials['mode'], array( 'test', 'live' ), true ) )
			? $credentials['mode']
			: '';

		if ( '' === $mode ) {
			sadanalytics_debug_log( 'Stripe set_credentials(): invalid or missing mode — credentials cleared.' );
			$this->credentials = array();
			return;
		}

		if ( ! self::key_matches_mode( $key, $mode ) ) {
			sadanalytics_debug_log( 'Stripe set_credentials(): mode/key prefix mismatch — credentials cleared.' );
			$this->credentials = array();
			return;
		}

		$credentials['api_key'] = $key;
		$this->credentials      = $credentials;
		$this->configure_stripe( $key );
	}

	/**
	 * Whether the given API key's prefix matches the requested mode.
	 *
	 * @since 1.0.0
	 * @param string $key  Sanitised API key.
	 * @param string $mode 'test' or 'live'.
	 * @return bool
	 */
	private static function key_matches_mode( string $key, string $mode ): bool {
		$prefixes = ( 'test' === $mode ) ? self::TEST_KEY_PREFIXES : self::LIVE_KEY_PREFIXES;
		foreach ( $prefixes as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	// -------------------------------------------------------------------------
	// SadAnalytics_Provider_Interface — connection methods
	// -------------------------------------------------------------------------

	/**
	 * Validate credentials against the Stripe API by probing each required scope.
	 *
	 * Standard secret keys (sk_*) carry full read access and pass all probes
	 * implicitly. Restricted keys (rk_*) carry per-resource scopes and may fail
	 * one or more probes — those failures are accumulated into a single
	 * user-readable error naming the missing scopes.
	 *
	 * Stripe has no scope-introspection endpoint and `expand`-based piggyback
	 * probing is unreliable when an account has no data, so each scope is
	 * probed with a separate ::all(['limit'=>1]) call. Sequential (~400-800ms
	 * total); only fires on settings save.
	 *
	 * @since 1.0.0
	 * @return true|WP_Error
	 */
	public function test_connection() {
		if ( empty( $this->credentials['api_key'] ) ) {
			return new WP_Error( 'sadanalytics_stripe_auth', __( 'Stripe authentication failed. Check your API key.', 'sad-subscription-analytics' ) );
		}
		return $this->probe_scopes();
	}

	/**
	 * Probe each Stripe resource SadAnalytics needs read access to.
	 *
	 * @since 1.0.0
	 * @return true|WP_Error true when all scopes present; WP_Error otherwise.
	 */
	private function probe_scopes() {
		/**
		 * Filters the list of Stripe resources SadAnalytics probes for read access at
		 * connect time. Keys are Stripe SDK class FQNs; values are scope-label
		 * slugs that map to translated human labels via {@see scope_labels()}.
		 * Filter additions whose slug is not in the core label map will be
		 * surfaced verbatim in the error message — translate at insertion.
		 *
		 * @since 1.0.0
		 * @param array<string,string> $scopes Map of SDK class FQN => label slug.
		 */
		$scopes  = apply_filters( 'sadanalytics_stripe_required_scopes', self::REQUIRED_SCOPES );
		$labels  = self::scope_labels();
		$missing = array();

		foreach ( $scopes as $class => $slug ) {
			try {
				call_user_func( array( $class, 'all' ), array( 'limit' => 1 ) );
			} catch ( \SadAnalytics\Vendor\Stripe\Exception\AuthenticationException $e ) {
				return new WP_Error( 'sadanalytics_stripe_auth', __( 'Stripe authentication failed. Check your API key.', 'sad-subscription-analytics' ) );
			} catch ( \SadAnalytics\Vendor\Stripe\Exception\PermissionException $e ) {
				$missing[] = isset( $labels[ $slug ] ) ? $labels[ $slug ] : (string) $slug;
			} catch ( \Exception $e ) {
				sadanalytics_debug_log( sprintf( 'Stripe probe_scopes() error on %s: %s', $class, substr( $e->getMessage(), 0, 100 ) ) );
				return new WP_Error( 'sadanalytics_stripe_connection', __( 'Could not connect to Stripe.', 'sad-subscription-analytics' ) );
			}
		}

		if ( ! empty( $missing ) ) {
			sort( $missing );
			return new WP_Error(
				'sadanalytics_stripe_missing_scopes',
				sprintf(
					/* translators: %s is a comma-separated list of Stripe resource names. */
					__( 'Your restricted key is missing read access for: %s. Update the key in the Stripe Dashboard and grant Read permission for each.', 'sad-subscription-analytics' ),
					implode( ', ', $missing )
				)
			);
		}

		return true;
	}

	/**
	 * Translated human labels for the core REQUIRED_SCOPES slugs.
	 *
	 * Lives in its own method so WP's POT extractor can find the literal
	 * __() calls — variable arguments to __() are not extractable.
	 *
	 * @since 1.0.0
	 * @return array<string,string>
	 */
	private static function scope_labels(): array {
		return array(
			'customers'     => __( 'Customers', 'sad-subscription-analytics' ),
			'subscriptions' => __( 'Subscriptions', 'sad-subscription-analytics' ),
			'charges'       => __( 'Charges', 'sad-subscription-analytics' ),
			'invoices'      => __( 'Invoices', 'sad-subscription-analytics' ),
			'prices'        => __( 'Products and prices (read)', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Validate credentials, then persist them encrypted to the DB.
	 *
	 * @since 1.0.0
	 * @param array $credentials Plaintext credential pairs.
	 * @return true|WP_Error
	 */
	public function connect( array $credentials ) {
		$this->set_credentials( $credentials );
		if ( empty( $this->credentials ) ) {
			return new WP_Error( 'sadanalytics_stripe_invalid_key', __( 'Invalid API key format or mode mismatch.', 'sad-subscription-analytics' ) );
		}
		$result = $this->test_connection();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result ) {
			return new WP_Error( 'sadanalytics_connect_failed', __( 'Connection test failed.', 'sad-subscription-analytics' ) );
		}
		$saved = $this->save_provider_record( self::STATUS_ACTIVE, $this->set_encrypted_credentials( $this->credentials ) );
		return $saved ? true : new WP_Error( 'sadanalytics_connect_save_failed', __( 'Failed to save provider credentials.', 'sad-subscription-analytics' ) );
	}

	/**
	 * Clear credentials and mark provider inactive.
	 *
	 * @since 1.0.0
	 * @return true|WP_Error
	 */
	public function disconnect() {
		$this->credentials = array();
		$saved             = $this->save_provider_record( self::STATUS_INACTIVE, '' );
		return $saved ? true : new WP_Error( 'sadanalytics_disconnect_failed', __( 'Failed to disconnect provider.', 'sad-subscription-analytics' ) );
	}

	// -------------------------------------------------------------------------
	// SadAnalytics_Provider_Interface — fetch methods
	// -------------------------------------------------------------------------

	/**
	 * Fetch a batch of customers from Stripe.
	 *
	 * @since 1.0.0
	 * @param array $params Supports 'cursor', 'limit', 'created_after'.
	 * @return array|WP_Error array { data, has_more, cursor } on success, WP_Error on fetch failure.
	 */
	public function fetch_customers( array $params = array() ) {
		return $this->paginate(
			\SadAnalytics\Vendor\Stripe\Customer::class,
			$this->build_args( $params ),
			array( $this, 'normalize_customer' ),
			null,
			__METHOD__
		);
	}

	/**
	 * Fetch a batch of subscriptions from Stripe.
	 *
	 * No created_after filter is applied — active subscribers may predate any historical
	 * window and must appear in MRR. Incomplete checkout flows are skipped.
	 *
	 * @since 1.0.0
	 * @param array $params Supports 'cursor', 'limit'.
	 * @return array|WP_Error array { data, has_more, cursor } on success, WP_Error on fetch failure.
	 */
	public function fetch_subscriptions( array $params = array() ) {
		$args = $this->build_args( $params, false );
		$args['status'] = 'all';
		// Stripe caps expand at 4 levels; `data.items.data.price.product` (5 levels)
		// would fail the whole list call. We expand to the price (4 levels) and
		// separately expand `data.customer` (2 levels) for discount resolution.
		// Product names are resolved separately in resolve_plan_name() via the
		// product map. The full expand set is captured in SUBSCRIPTION_EXPAND so
		// the MRR reconciler can use an identical object shape.
		$args['expand'] = self::SUBSCRIPTION_EXPAND;

		$result = $this->paginate(
			\SadAnalytics\Vendor\Stripe\Subscription::class,
			$args,
			array( $this, 'normalize_subscription' ),
			static function ( $sub ) {
				return in_array( $sub->status, array( 'incomplete', 'incomplete_expired' ), true );
			},
			__METHOD__
		);

		// Flush the tier-price map once per page instead of on every new tiered entry.
		$this->flush_tier_map();

		return $result;
	}

	/**
	 * Fetch a batch of charges from Stripe.
	 *
	 * @since 1.0.0
	 * @param array $params Supports 'cursor', 'limit', 'created_after'.
	 * @return array|WP_Error array { data, has_more, cursor } on success, WP_Error on fetch failure.
	 */
	public function fetch_payments( array $params = array() ) {
		$args           = $this->build_args( $params );
		// Expand the customer so the sync layer can backfill customers that predate
		// the customer-sync window (otherwise their payments orphan with customer_id 0).
		$args['expand'] = array( 'data.invoice', 'data.customer' );

		return $this->paginate(
			\SadAnalytics\Vendor\Stripe\Charge::class,
			$args,
			array( $this, 'normalize_payment' ),
			null,
			__METHOD__
		);
	}

	/**
	 * Fetch a batch of invoices from Stripe.
	 *
	 * @since 1.0.0
	 * @param array $params Supports 'cursor', 'limit', 'created_after'.
	 * @return array|WP_Error array { data, has_more, cursor } on success, WP_Error on fetch failure.
	 */
	public function fetch_invoices( array $params = array() ) {
		return $this->paginate(
			\SadAnalytics\Vendor\Stripe\Invoice::class,
			$this->build_args( $params ),
			array( $this, 'normalize_invoice' ),
			static function ( $invoice ) {
				// Drafts have no financial reality yet.
				return 'draft' === $invoice->status;
			},
			__METHOD__
		);
	}

	// -------------------------------------------------------------------------
	// Pagination wrapper — single source of truth for try/catch + throttle
	// -------------------------------------------------------------------------

	/**
	 * Build the standard Stripe `all()` argument array from common params.
	 *
	 * @since 1.0.0
	 * @param array $params               Caller params: 'cursor', 'limit', 'created_after'.
	 * @param bool  $include_created_after Set false for endpoints that always fetch in full.
	 * @return array
	 */
	private function build_args( array $params, bool $include_created_after = true ): array {
		$args = array( 'limit' => (int) ( isset( $params['limit'] ) ? $params['limit'] : self::BATCH_SIZE ) );

		if ( ! empty( $params['cursor'] ) ) {
			$args['starting_after'] = $params['cursor'];
		}

		if ( $include_created_after && ! empty( $params['created_after'] ) ) {
			$args['created'] = array( 'gte' => (int) $params['created_after'] );
		}

		return $args;
	}

	/**
	 * Run a Stripe list endpoint with the standard try/catch + throttle behaviour.
	 *
	 * Returns the normalised SadAnalytics fetch-result envelope on success. On any API
	 * failure returns a coded WP_Error so callers can surface the failure instead
	 * of silently treating it as "no more pages".
	 *
	 * @since 1.0.0
	 * @param string        $resource_class Stripe SDK class name (e.g. \SadAnalytics\Vendor\Stripe\Customer::class).
	 * @param array         $args           Args passed to ::all().
	 * @param callable      $normalizer     Maps each SDK object to a SadAnalytics record.
	 * @param callable|null $skip_fn        Optional predicate: returns true to omit an SDK object.
	 * @param string        $caller         __METHOD__ of the caller (for debug logs).
	 * @return array|WP_Error array { data, has_more, cursor } on success, WP_Error on fetch failure.
	 *                        When the API key is absent, returns an empty-result array (not WP_Error):
	 *                        callers treat "not configured" as "nothing to fetch", not an error.
	 */
	private function paginate( string $resource_class, array $args, callable $normalizer, ?callable $skip_fn, string $caller ) {
		if ( empty( $this->credentials['api_key'] ) ) {
			return $this->empty_result();
		}

		try {
			$response = call_user_func( array( $resource_class, 'all' ), $args );
		} catch ( \SadAnalytics\Vendor\Stripe\Exception\RateLimitException $e ) {
			$status = method_exists( $e, 'getHttpStatus' ) ? $e->getHttpStatus() : 0;
			sadanalytics_debug_log( sprintf( 'Stripe rate limit in %s (HTTP %d)', $caller, $status ) );
			if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
				SadAnalytics_Error_Handler::capture_message(
					sprintf( 'Provider fetch failed (rate limit) in %s (HTTP %d).', $caller, $status ),
					array( 'context' => 'provider_fetch', 'provider' => self::TYPE, 'caller' => $caller )
				);
			}
			return new WP_Error( 'sadanalytics_provider_rate_limit', __( 'Provider rate limit reached.', 'sad-subscription-analytics' ) );
		} catch ( \Exception $e ) {
			sadanalytics_debug_log( sprintf( 'Stripe error in %s: %s', $caller, substr( $e->getMessage(), 0, 100 ) ) );
			if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
				SadAnalytics_Error_Handler::capture_message(
					sprintf( 'Provider fetch failed in %s: %s', $caller, substr( $e->getMessage(), 0, 100 ) ),
					array( 'context' => 'provider_fetch', 'provider' => self::TYPE, 'caller' => $caller )
				);
			}
			return new WP_Error( $this->classify_fetch_error( $e ), substr( $e->getMessage(), 0, 150 ) );
		}

		$data   = array();
		$cursor = null;

		foreach ( $response->data as $item ) {
			$cursor = $item->id; // always advance so we never re-fetch the same page on bail
			if ( null !== $skip_fn && $skip_fn( $item ) ) {
				continue;
			}
			$data[] = $normalizer( $item );
		}

		$this->throttle();

		return array(
			'data'     => $data,
			'has_more' => $response->has_more,
			'cursor'   => $response->has_more ? $cursor : null,
		);
	}

	/**
	 * Map a Stripe SDK exception to a SadAnalytics provider WP_Error code.
	 *
	 * @since 1.0.0
	 * @param \Exception $e Stripe SDK exception caught during a paginated fetch.
	 * @return string One of the sadanalytics_provider_* codes.
	 */
	private function classify_fetch_error( \Exception $e ): string {
		if ( $e instanceof \SadAnalytics\Vendor\Stripe\Exception\AuthenticationException ) {
			return 'sadanalytics_provider_auth';
		}
		if ( $e instanceof \SadAnalytics\Vendor\Stripe\Exception\PermissionException ) {
			return 'sadanalytics_provider_permission';
		}
		if ( $e instanceof \SadAnalytics\Vendor\Stripe\Exception\InvalidRequestException ) {
			return 'sadanalytics_provider_invalid';
		}
		if ( $e instanceof \SadAnalytics\Vendor\Stripe\Exception\ApiConnectionException ) {
			return 'sadanalytics_provider_network';
		}
		$status = method_exists( $e, 'getHttpStatus' ) ? (int) $e->getHttpStatus() : 0;
		if ( $status >= 500 ) {
			return 'sadanalytics_provider_server';
		}
		return 'sadanalytics_provider_unknown';
	}

	/**
	 * Sleep between paginated API calls to stay within Stripe's rate limits.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function throttle(): void {
		/**
		 * Filters the millisecond throttle applied between paginated provider API calls.
		 *
		 * @since 1.0.0
		 * @param int    $throttle_ms   Default millisecond throttle from THROTTLE_MS.
		 * @param string $provider_type Provider type identifier, e.g. 'stripe'.
		 */
		$throttle_ms = (int) apply_filters( 'sadanalytics_provider_throttle_ms', self::THROTTLE_MS, $this->get_provider_type() );
		usleep( $throttle_ms * 1000 );
	}

	// -------------------------------------------------------------------------
	// Private helpers — normalization
	// -------------------------------------------------------------------------

	/**
	 * Normalize a Stripe Customer object to a SadAnalytics array.
	 *
	 * @since 1.0.0
	 * @param \SadAnalytics\Vendor\Stripe\Customer $customer
	 * @return array
	 */
	private function normalize_customer( \SadAnalytics\Vendor\Stripe\Customer $customer ): array {
		$data = array(
			'provider_customer_id' => $customer->id,
			'email'                => isset( $customer->email ) ? $customer->email : '',
			'name'                 => isset( $customer->name ) ? $customer->name : '',
			'currency'             => isset( $customer->currency ) ? $customer->currency : '',
			// A deleted customer expands to a sparse object ({ id, deleted:true }) with
			// no metadata, so guard the toArray() call — otherwise the sync fatals when
			// a charge/subscription references a since-deleted Stripe customer. isset()
			// first: reading the missing property makes the SDK log an "Undefined
			// property" notice on every sync that meets such a customer.
			'metadata'             => ( isset( $customer->metadata ) && is_object( $customer->metadata ) ) ? wp_json_encode( $customer->metadata->toArray() ) : null,
		);

		/**
		 * Filters a normalized customer record before it is passed to the sync engine.
		 *
		 * @param array  $data          Normalized customer data.
		 * @param string $provider_type Provider type identifier, e.g. 'stripe'.
		 */
		return apply_filters( 'sadanalytics_normalize_customer', $data, self::TYPE );
	}

	/**
	 * Translate a Stripe subscription's state into SadAnalytics' status vocabulary.
	 *
	 * Two translations happen here and nowhere else:
	 *
	 *  - 'canceled' (Stripe's single L) becomes SadAnalytics' 'cancelled'. That literal
	 *    is pinned to this one site by
	 *    tests/test-cancelled-single-source-boundary.php.
	 *  - A subscription with pause_collection set becomes 'paused', REGARDLESS
	 *    of the status Stripe reports, which for a paused subscription is
	 *    'active'. @since 1.2.35.
	 *
	 * ⚠ ORDER MATTERS AND IT IS NOT ARBITRARY. Cancelled is checked first: a
	 * subscription can be cancelled while still carrying a stale
	 * pause_collection, and cancelled is the stronger fact -- calling it paused
	 * would put a dead subscription back into the active population.
	 *
	 * Every other status passes through untranslated, including ones SadAnalytics does
	 * not declare ('incomplete', 'incomplete_expired'). The sync never hands
	 * this method those two: fetch_subscriptions(), the only production
	 * caller of normalize_subscription(), skips them before it normalises.
	 *
	 * @since 1.2.35
	 * @param \SadAnalytics\Vendor\Stripe\Subscription $sub   The subscription.
	 * @param object|null                     $pause Its pause_collection, or null.
	 * @return string SadAnalytics status.
	 */
	private function normalize_subscription_status( \SadAnalytics\Vendor\Stripe\Subscription $sub, $pause ): string {
		if ( 'canceled' === $sub->status ) {
			return SadAnalytics_Subscription_Status::CANCELLED;
		}
		if ( $pause ) {
			return SadAnalytics_Subscription_Status::PAUSED;
		}
		return (string) $sub->status;
	}

	/**
	 * Normalize a Stripe Subscription object to a SadAnalytics array.
	 *
	 * @since 1.0.0
	 * @param \SadAnalytics\Vendor\Stripe\Subscription $sub
	 * @return array
	 */
	private function normalize_subscription( \SadAnalytics\Vendor\Stripe\Subscription $sub ): array {
		$items          = ( isset( $sub->items, $sub->items->data ) ) ? $sub->items->data : array();
		$plan_id        = '';
		$plan_name      = '';
		$interval_unit  = '';
		$interval_count = 1;
		$is_metered     = false;

		foreach ( $items as $index => $item ) {
			$price = isset( $item->price ) ? $item->price : null;

			if ( $price && isset( $price->recurring->usage_type ) && 'metered' === $price->recurring->usage_type ) {
				$is_metered = true;
			}

			if ( 0 === $index && $price ) {
				$plan_id        = $price->id;
				$interval_unit  = $price->recurring ? $price->recurring->interval : '';
				$interval_count = $price->recurring ? (int) $price->recurring->interval_count : 1;
				$plan_name      = $this->resolve_plan_name( $price );
			}
		}

		$unpriceable = false;
		$monthly     = $this->compute_subscription_monthly_cents( $sub, $unpriceable );

		$cancel = isset( $sub->cancellation_details ) ? $sub->cancellation_details : null;
		$pause  = isset( $sub->pause_collection ) ? $sub->pause_collection : null;

		// Prefer the richer customer feedback motive (e.g. too_expensive) over the
		// coarse system reason (e.g. cancellation_requested); the free-text comment
		// is preserved in metadata below. Truncated to the column width (VARCHAR(50)).
		$cancellation_reason = null;
		if ( $cancel ) {
			if ( ! empty( $cancel->feedback ) ) {
				$cancellation_reason = substr( (string) $cancel->feedback, 0, 50 );
			} elseif ( ! empty( $cancel->reason ) ) {
				$cancellation_reason = substr( (string) $cancel->reason, 0, 50 );
			}
		}

		$meta_raw = $sub->metadata ? $sub->metadata->toArray() : array();
		if ( $cancel && null !== ( isset( $cancel->feedback ) ? $cancel->feedback : null ) ) {
			$meta_raw['cancellation_feedback'] = $cancel->feedback;
		}
		if ( $cancel && null !== ( isset( $cancel->comment ) ? $cancel->comment : null ) ) {
			$meta_raw['cancellation_comment'] = $cancel->comment;
		}
		if ( $is_metered ) {
			$meta_raw['is_metered'] = true;
		}
		if ( $unpriceable ) {
			$meta_raw['unpriceable'] = true;
		}

		$data = array(
			'provider_subscription_id' => $sub->id,
			'provider_customer_id'     => is_object( $sub->customer ) ? (string) $sub->customer->id : (string) $sub->customer,
			'source'                   => 'native',
			// Both translations -- Stripe's single-L 'canceled', and a
			// collection-paused subscription that Stripe still reports as
			// 'active' -- live in normalize_subscription_status(). Its docblock
			// is the single adjudication for why, including why the order of the
			// two checks is not arbitrary. Found on PDW, where SadAnalytics and Stripe's
			// own dashboard disagreed by exactly the two paused subscriptions,
			// $102 + $90, to the cent.
			'status'                   => $this->normalize_subscription_status( $sub, $pause ),
			'plan_id'                  => $plan_id,
			'plan_name'                => $plan_name,
			'amount'                   => $this->subscription_gross_cents( $sub ),
			'monthly_amount'           => $monthly,
			'currency'                 => $sub->currency,
			'interval_unit'            => $interval_unit,
			'interval_count'           => $interval_count,
			'started_at'               => $sub->start_date ? gmdate( 'Y-m-d H:i:s', $sub->start_date ) : null,
			'current_period_start'     => $sub->current_period_start ? gmdate( 'Y-m-d H:i:s', $sub->current_period_start ) : null,
			'current_period_end'       => $sub->current_period_end ? gmdate( 'Y-m-d H:i:s', $sub->current_period_end ) : null,
			'trial_end'                => $sub->trial_end ? gmdate( 'Y-m-d H:i:s', $sub->trial_end ) : null,
			'cancelled_at'             => $sub->canceled_at ? gmdate( 'Y-m-d H:i:s', $sub->canceled_at ) : null,
			'ended_at'                 => $sub->ended_at ? gmdate( 'Y-m-d H:i:s', $sub->ended_at ) : null,
			'cancel_at_period_end'     => ! empty( $sub->cancel_at_period_end ) ? 1 : 0,
			'cancel_at'                => ! empty( $sub->cancel_at ) ? gmdate( 'Y-m-d H:i:s', (int) $sub->cancel_at ) : null,
			'resumes_at'               => ( $pause && $pause->resumes_at ) ? gmdate( 'Y-m-d H:i:s', $pause->resumes_at ) : null,
			'cancellation_reason'      => $cancellation_reason,
			'metadata'                 => ! empty( $meta_raw ) ? wp_json_encode( $meta_raw ) : null,
			'is_metered'               => $is_metered, // top-level for the B9 amount_changed gate
		);

		// When the customer is expanded (data.customer), carry the normalized customer
		// so the sync layer can backfill it before linking — prevents customer_id = 0
		// orphans for customers created before the customer-sync window. Transient:
		// the subscription model does not persist this key.
		if ( is_object( $sub->customer ) ) {
			$data['customer'] = $this->normalize_customer( $sub->customer );
		}

		/**
		 * Filters a normalized subscription record before it is passed to the sync engine.
		 *
		 * ⚠ THIS FIRES AFTER `status` HAS BEEN TRANSLATED, AND NOTHING RE-CHECKS
		 * IT. Stripe's `canceled` has already become SadAnalytics' `cancelled` by the time
		 * a callback sees it; a callback that writes `canceled` back, or any other
		 * unrecognised value, reaches the database column verbatim. Until phase-5
		 * task 46 the model layer carried a second copy of that one translation
		 * which incidentally caught this, but it only ever covered a single
		 * spelling of a single provider's vocabulary and was removed as a
		 * duplication. The recognised column values are listed on the
		 * `sadanalytics_register_providers` docblock.
		 *
		 * @param array  $data          Normalized subscription data.
		 * @param string $provider_type Provider type identifier, e.g. 'stripe'.
		 */
		return apply_filters( 'sadanalytics_normalize_subscription', $data, self::TYPE );
	}

	/**
	 * Resolve a human-readable plan name for a subscription's first price.
	 *
	 * Preference order: the product name (from the best-effort product map, since
	 * the product object cannot be expanded inline within Stripe's 4-level expand
	 * limit), then an already-expanded product object's name (defensive), then the
	 * price nickname, then the raw price id as a last resort.
	 *
	 * @since 1.0.0
	 * @param \SadAnalytics\Vendor\Stripe\Price $price First price object on the subscription.
	 * @return string
	 */
	private function resolve_plan_name( $price ): string {
		$product    = isset( $price->product ) ? $price->product : null;
		$product_id = is_string( $product )
			? $product
			: ( is_object( $product ) && isset( $product->id ) ? (string) $product->id : '' );

		$map = $this->get_product_name_map();
		if ( '' !== $product_id && isset( $map[ $product_id ] ) ) {
			return $map[ $product_id ];
		}
		if ( is_object( $product ) && ! empty( $product->name ) ) {
			return (string) $product->name;
		}
		if ( ! empty( $price->nickname ) ) {
			return (string) $price->nickname;
		}
		return (string) $price->id;
	}

	/**
	 * Transient key for a per-sync-run map cache, or null when there is no run.
	 *
	 * @since 1.1.0
	 * @param int    $provider_id Provider row ID.
	 * @param int    $job_id      Active sync-job id (0 = none).
	 * @param string $kind        TRANSIENT_KIND_PMAP or TRANSIENT_KIND_TMAP.
	 * @return string|null
	 */
	private static function run_map_transient_key( int $provider_id, int $job_id, string $kind ) {
		if ( $job_id <= 0 || $provider_id <= 0 ) {
			return null;
		}
		return 'sadanalytics_runmap_' . $kind . '_' . $provider_id . '_' . $job_id;
	}

	/**
	 * Register this provider's own WordPress hooks.
	 *
	 * Called by SadAnalytics_Provider_Stripe::register_listeners(), itself invoked from
	 * SadAnalytics_Provider_Base::boot() as part of the single switch-on sequence every
	 * provider goes through -- which is now its ONLY caller.
	 * Stays public because it WAS public before 1.2.33, when SadAnalytics_Core::init_hooks()
	 * called it, so the name is pre-existing surface a third party could have
	 * bound to. ⚠ The reason that stood here -- "register_listeners() delegates
	 * to it by name" -- was circular: a method's visibility is not justified by
	 * its one in-class caller, and SadAnalytics_Provider_Base folded away a chain of
	 * exactly that shape.
	 *
	 * @since 1.2.33
	 * @since 1.2.33 Caller moved from SadAnalytics_Core::init_hooks() to
	 *               SadAnalytics_Provider_Stripe::register_listeners() (via
	 *               SadAnalytics_Provider_Base::boot()) once the bootstrap stopped
	 *               knowing provider internals.
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'sadanalytics_sync_run_cleanup', array( __CLASS__, 'on_run_cleanup' ), 10, 2 );
	}

	/**
	 * Stripe's boot-time listeners. Delegates to register_hooks(); why that one
	 * stays public is adjudicated on register_hooks() and not restated here.
	 *
	 * @since 1.2.33
	 * @return void
	 */
	protected static function register_listeners() {
		self::register_hooks();
	}

	/**
	 * Drop this provider's run-scoped caches when a sync run finishes.
	 *
	 * Listener for the provider-agnostic `sadanalytics_sync_run_cleanup` action. Before
	 * phase 4, SadAnalytics_Post_Sync — a generic orchestrator — called
	 * SadAnalytics_Provider_Stripe::delete_run_map_transients() BY NAME at two sites,
	 * behind a class_exists() guard. That guard made it survivable but did not
	 * make it right: the binding rule is that a provider name never appears
	 * outside its own class and view files, and the orchestrator had no business
	 * knowing that Stripe keeps tier-price and product-name maps.
	 *
	 * Knowledge of these transients now lives only here.
	 *
	 * @since 1.2.33
	 * @param array $payload     Hook payload; 'job_id' int.
	 * @param int   $provider_id Provider row ID.
	 * @return void
	 */
	public static function on_run_cleanup( array $payload, int $provider_id = 0 ): void {
		$job_id = isset( $payload['job_id'] ) ? (int) $payload['job_id'] : 0;
		if ( $job_id <= 0 || $provider_id <= 0 ) {
			return;
		}
		self::delete_run_map_transients( $provider_id, $job_id );
	}

	/**
	 * Delete both per-run map transients (tier-price + product-name) for a
	 * finished sync run, instead of leaving them to expire on their own
	 * HOUR_IN_SECONDS TTL. Reached at job terminal points (completed/cancelled)
	 * via the sadanalytics_sync_run_cleanup action so a busy site doesn't accumulate
	 * stale run-scoped transients between syncs. Safe no-op when either key
	 * resolves to null (job_id or provider_id <= 0) or the transient was never
	 * set.
	 *
	 * @since 1.2.19
	 * @param int $provider_id Provider row ID.
	 * @param int $job_id      Sync-job row ID.
	 * @return void
	 */
	public static function delete_run_map_transients( int $provider_id, int $job_id ): void {
		foreach ( array( self::TRANSIENT_KIND_TMAP, self::TRANSIENT_KIND_PMAP ) as $kind ) {
			$key = self::run_map_transient_key( $provider_id, $job_id, $kind );
			if ( null !== $key ) {
				delete_transient( $key );
			}
		}
	}

	/**
	 * Provider row id as int, resolved once and cached in current_sync_job_id().
	 * A single cast site so all callers in this class don't need to repeat (int).
	 *
	 * @since 1.1.0
	 * @return int 0 when the provider has no persisted row yet.
	 */
	private function current_provider_id(): int {
		return (int) $this->get_provider_id();
	}

	/**
	 * Resolve (once per request) the active sync-job id for this provider so the
	 * product/tier maps can be cached for the whole run instead of re-fetched per
	 * Action Scheduler page. Returns 0 outside a sync run (e.g. reconciliation).
	 *
	 * @since 1.1.0
	 * @return int
	 */
	private function current_sync_job_id(): int {
		if ( -1 === $this->sync_job_id ) {
			$pid               = $this->current_provider_id();
			$this->sync_job_id = $pid > 0 ? (int) SadAnalytics_Sync_Job::find_active_for_provider( $pid ) : 0;
		}
		return $this->sync_job_id;
	}

	/**
	 * Persist the tier-price map to the run transient if it is dirty.
	 * Called once per subscription page (after paginate() returns) so that N tiered
	 * prices on the same page produce exactly one set_transient() write, not N.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private function flush_tier_map(): void {
		if ( ! $this->tier_map_dirty ) {
			return;
		}
		$tkey = self::run_map_transient_key( $this->current_provider_id(), $this->current_sync_job_id(), self::TRANSIENT_KIND_TMAP );
		if ( null !== $tkey ) {
			set_transient( $tkey, $this->tier_price_map, HOUR_IN_SECONDS );
		}
		$this->tier_map_dirty = false;
	}

	/**
	 * Best-effort map of Stripe product id => name, used to resolve plan_name.
	 *
	 * Fetched once per provider instance with a single Product list call (capped
	 * for safety). On any failure (rate limit, or a restricted key without
	 * Products read) the map is cached empty so callers fall back to the price
	 * nickname or id, and the subscription sync is never blocked by it. Products
	 * read is intentionally NOT part of REQUIRED_SCOPES; enrichment is optional.
	 *
	 * @since 1.0.0
	 * @return array<string,string>
	 */
	private function get_product_name_map(): array {
		if ( null !== $this->product_name_map ) {
			return $this->product_name_map;
		}

		$key = self::run_map_transient_key( $this->current_provider_id(), $this->current_sync_job_id(), self::TRANSIENT_KIND_PMAP );
		if ( null !== $key ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				$this->product_name_map = $cached;
				return $cached;
			}
		}

		$map = array();
		if ( empty( $this->credentials['api_key'] ) || ! class_exists( \SadAnalytics\Vendor\Stripe\Product::class ) ) {
			$this->product_name_map = $map;
			// Do NOT persist the empty no-credentials map to the run transient — a
			// transient miss should retry on the next page if creds appear.
			return $map;
		}

		try {
			$iterator = \SadAnalytics\Vendor\Stripe\Product::all( array( 'limit' => self::BATCH_SIZE ) )->autoPagingIterator();
			foreach ( $iterator as $product ) {
				if ( isset( $product->id ) && ! empty( $product->name ) ) {
					$map[ (string) $product->id ] = (string) $product->name;
				}
				if ( count( $map ) >= self::PRODUCT_MAP_MAX ) {
					break;
				}
			}
		} catch ( \Exception $e ) {
			sadanalytics_debug_log( sprintf( 'Stripe product-name enrichment skipped: %s', substr( $e->getMessage(), 0, 100 ) ) );
			$map = array();
		}

		$this->product_name_map = $map;
		if ( null !== $key && array() !== $map ) {
			set_transient( $key, $map, HOUR_IN_SECONDS );
		}
		return $map;
	}

	/**
	 * Compute a subscription's net monthly amount in cents: per-item monthly
	 * normalization (handles multi-item), tiered tier-table pricing, then the
	 * active sub/customer discount. Single source of truth for MRR — also called
	 * by the reconciliation script so sync and reconcile cannot drift.
	 *
	 * @since 1.0.0
	 * @param \SadAnalytics\Vendor\Stripe\Subscription $sub
	 * @param bool                 $unpriceable Out param: true if a tiered item's tier table could not be fetched.
	 * @param int                  $now         UNIX timestamp; defaults to time(). The reconciler passes a shared instant per run.
	 * @return int Net monthly cents.
	 */
	public function compute_subscription_monthly_cents( \SadAnalytics\Vendor\Stripe\Subscription $sub, bool &$unpriceable = false, int $now = 0 ): int {
		$unpriceable = false;
		if ( $now <= 0 ) {
			$now = time();
		}
		$items       = ( isset( $sub->items, $sub->items->data ) ) ? $sub->items->data : array();
		$gross       = 0;
		$primary_int = 'month';
		$primary_cnt = 1;

		foreach ( $items as $index => $item ) {
			$price = isset( $item->price ) ? $item->price : null;
			if ( ! $price ) {
				continue;
			}
			$interval = ( $price->recurring && isset( $price->recurring->interval ) ) ? $price->recurring->interval : '';
			$count    = ( $price->recurring && isset( $price->recurring->interval_count ) ) ? (int) $price->recurring->interval_count : 1;
			if ( 0 === $index ) {
				$primary_int = $interval ? $interval : 'month';
				$primary_cnt = $count ? $count : 1;
			}

			// item_gross_cents() returns 0 for metered (by-design $0 MRR, NOT unpriceable) and for
			// unpriceable tiered items (sets $unpriceable=true by ref). sadanalytics_monthly_amount(0,...) is 0
			// so adding the result directly is safe for all three zero cases (metered, unpriceable, flat $0).
			$item_gross = $this->item_gross_cents( $item, $unpriceable );
			$gross     += sadanalytics_monthly_amount( $item_gross, $interval, $count );
		}

		$discount = $this->resolve_discount( $sub );
		$net      = SadAnalytics_Stripe_Discount::apply(
			$gross,
			$discount,
			(string) $sub->currency,
			$now,
			array( 'unit' => $primary_int, 'count' => $primary_cnt )
		);

		/**
		 * Filters the computed net monthly cents for a subscription.
		 *
		 * @since 1.0.0
		 * @param int                  $net Net monthly cents.
		 * @param \SadAnalytics\Vendor\Stripe\Subscription $sub
		 */
		return (int) apply_filters( 'sadanalytics_subscription_monthly_amount', $net, $sub );
	}

	/**
	 * Per-period gross cents for a single subscription item (NOT monthly-normalized):
	 * tiered-licensed priced from the tier table, flat = unit_amount * qty, metered = 0
	 * (usage-based, no committed amount). Sets $unpriceable (by ref) true only when a
	 * tiered item's tier table could not be fetched.
	 *
	 * @since 1.1.0
	 * @param object    $item        A \SadAnalytics\Vendor\Stripe\SubscriptionItem.
	 * @param bool|null $unpriceable Out param (optional). Set to true when a tiered tier table could not be fetched.
	 * @return int Per-period gross cents.
	 */
	private function item_gross_cents( $item, ?bool &$unpriceable = null ): int {
		$price = isset( $item->price ) ? $item->price : null;
		$qty   = (int) ( isset( $item->quantity ) ? $item->quantity : 1 );
		if ( ! $price ) {
			return 0;
		}
		$metered = ( isset( $price->recurring->usage_type ) && 'metered' === $price->recurring->usage_type );
		if ( $metered ) {
			return 0; // Usage-based: no committed amount (flagged separately via is_metered, NOT unpriceable).
		}
		if ( 'tiered' === ( isset( $price->billing_scheme ) ? $price->billing_scheme : '' ) ) {
			$tiers = $this->tiers_for_price( $price );
			if ( null === $tiers ) {
				if ( null !== $unpriceable ) {
					$unpriceable = true;
				}
				return 0;
			}
			return SadAnalytics_Stripe_Tier_Pricing::price_cents( $tiers['tiers'], $tiers['tiers_mode'], $qty );
		}
		return (int) ( isset( $price->unit_amount ) ? $price->unit_amount : 0 ) * $qty;
	}

	/**
	 * Resolve { tiers, tiers_mode } for a tiered price, memoized per price id.
	 * Fetched via a separate Price::retrieve (inline expand of tiers is 5 levels,
	 * over Stripe's cap). Returns null on any failure (caller excludes the item).
	 *
	 * @since 1.0.0
	 * @param \SadAnalytics\Vendor\Stripe\Price $price
	 * @return array|null
	 */
	private function tiers_for_price( $price ) {
		$id = isset( $price->id ) ? (string) $price->id : '';
		if ( '' === $id ) {
			return null;
		}

		// Resolve the run transient key once; used for both the one-time hydration
		// read below and the deferred write in flush_tier_map().
		$tkey = self::run_map_transient_key( $this->current_provider_id(), $this->current_sync_job_id(), self::TRANSIENT_KIND_TMAP );

		// Hydrate the per-run tier map once so sibling AS pages reuse fetched tiers.
		if ( ! $this->tier_map_hydrated ) {
			$this->tier_map_hydrated = true;
			if ( null !== $tkey ) {
				$cached = get_transient( $tkey );
				if ( is_array( $cached ) ) {
					$this->tier_price_map = $cached + $this->tier_price_map;
				}
			}
		}

		if ( array_key_exists( $id, $this->tier_price_map ) ) {
			return $this->tier_price_map[ $id ];
		}
		$result = null;
		try {
			$full = \SadAnalytics\Vendor\Stripe\Price::retrieve( array( 'id' => $id, 'expand' => array( 'tiers' ) ) );
			if ( isset( $full->tiers ) && is_array( $full->tiers ) && ! empty( $full->tiers ) ) {
				$result = array(
					'tiers'      => $full->tiers,
					'tiers_mode' => isset( $full->tiers_mode ) ? (string) $full->tiers_mode : 'graduated',
				);
			}
		} catch ( \Exception $e ) {
			$detail = sprintf( 'Tiered price fetch failed for %s: %s', $id, substr( $e->getMessage(), 0, 100 ) );
			sadanalytics_debug_log( $detail );
			if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
				// The permission hint only for a permission error: it used to be on
				// every failure, so a dropped connection asked for Prices read.
				$message = ( 'sadanalytics_provider_permission' === $this->classify_fetch_error( $e ) )
					? sprintf( 'Tiered price fetch failed for %s (grant Prices read).', $id )
					: $detail;
				SadAnalytics_Error_Handler::capture_message(
					$message,
					array( 'context' => 'provider_fetch', 'provider' => self::TYPE )
				);
			}
		}
		$this->throttle();
		// Only cache when under the cap — mirrors PRODUCT_MAP_MAX's bounded-cache pattern.
		// Mark dirty instead of writing the transient immediately; flush_tier_map()
		// writes once per subscription page after paginate() returns.
		if ( count( $this->tier_price_map ) < self::TIER_MAP_MAX ) {
			$this->tier_price_map[ $id ] = $result;
			$this->tier_map_dirty        = true;
		}
		return $result;
	}

	/**
	 * Effective discount: the subscription's own, else the customer's.
	 *
	 * @since 1.0.0
	 * @param \SadAnalytics\Vendor\Stripe\Subscription $sub
	 * @return mixed|null
	 */
	private function resolve_discount( \SadAnalytics\Vendor\Stripe\Subscription $sub ) {
		if ( isset( $sub->discount ) && is_object( $sub->discount ) ) {
			return $sub->discount;
		}
		if ( isset( $sub->customer ) && is_object( $sub->customer ) && isset( $sub->customer->discount ) && is_object( $sub->customer->discount ) ) {
			return $sub->customer->discount;
		}
		return null;
	}

	/**
	 * Pre-discount per-period gross cents for the `amount` column: the sum of
	 * each item's per-period charge (unit_amount * qty, or tier-computed for
	 * tiered), NOT monthly-normalized. Unpriceable items contribute 0.
	 *
	 * @since 1.0.0
	 * @param \SadAnalytics\Vendor\Stripe\Subscription $sub
	 * @return int
	 */
	private function subscription_gross_cents( \SadAnalytics\Vendor\Stripe\Subscription $sub ): int {
		$items = ( isset( $sub->items, $sub->items->data ) ) ? $sub->items->data : array();
		$gross = 0;
		foreach ( $items as $item ) {
			$gross += $this->item_gross_cents( $item );
		}
		return $gross;
	}

	/**
	 * Normalize a Stripe Charge object to a SadAnalytics array.
	 *
	 * @since 1.0.0
	 * @param \SadAnalytics\Vendor\Stripe\Charge $charge
	 * @return array
	 */
	private function normalize_payment( \SadAnalytics\Vendor\Stripe\Charge $charge ): array {
		$invoice             = $charge->invoice;
		$invoice_is_object   = is_object( $invoice );
		$provider_invoice_id = $invoice_is_object ? $invoice->id : ( $invoice ?: null );
		$provider_sub_id     = $invoice_is_object && is_string( $invoice->subscription )
			? $invoice->subscription
			: null;

		$data = array(
			'provider_payment_id'      => $charge->id,
			'provider_customer_id'     => is_object( $charge->customer ) ? (string) $charge->customer->id : ( is_string( $charge->customer ) ? $charge->customer : null ),
			'provider_invoice_id'      => $provider_invoice_id,
			'provider_subscription_id' => $provider_sub_id,
			'amount'                   => (int) $charge->amount,
			'currency'                 => $charge->currency,
			'status'                   => $charge->status,
			'is_refunded'              => ( $charge->refunded || $charge->amount_refunded > 0 ) ? 1 : 0,
			'refunded_amount'          => $charge->amount_refunded > 0 ? (int) $charge->amount_refunded : null,
			'is_subscription_payment'  => ( null !== $provider_sub_id ) ? 1 : 0,
			'payment_date'             => gmdate( 'Y-m-d H:i:s', $charge->created ),
			// Payment instrument type (e.g. card, sepa_debit). Inline on the Charge,
			// no expand needed. Manual sources (1.5.2) write their own value.
			'payment_method'           => ( is_object( $charge->payment_method_details ) && isset( $charge->payment_method_details->type ) )
				? substr( (string) $charge->payment_method_details->type, 0, 30 )
				: null,
			// Transient fields consumed by extract_product_label(); stripped before persistence.
			'description'              => is_string( $charge->description ) ? $charge->description : '',
			'provider_metadata'        => $charge->metadata ? $charge->metadata->toArray() : array(),
		);

		// When the customer is expanded (data.customer), carry the normalized customer
		// so the sync layer can backfill it before linking. Transient: stripped before
		// the payment model persists the record.
		if ( is_object( $charge->customer ) ) {
			$data['customer'] = $this->normalize_customer( $charge->customer );
		}

		/**
		 * Filters a normalized payment record before it is passed to the sync engine.
		 *
		 * @param array  $data          Normalized payment data.
		 * @param string $provider_type Provider type identifier, e.g. 'stripe'.
		 */
		return apply_filters( 'sadanalytics_normalize_payment', $data, self::TYPE );
	}

	/**
	 * Normalize a Stripe Invoice object to a SadAnalytics array.
	 *
	 * @since 1.0.0
	 * @param \SadAnalytics\Vendor\Stripe\Invoice $invoice
	 * @return array
	 */
	private function normalize_invoice( \SadAnalytics\Vendor\Stripe\Invoice $invoice ): array {
		$data = array(
			'provider_invoice_id'      => $invoice->id,
			'provider_customer_id'     => (string) $invoice->customer,
			'provider_subscription_id' => is_string( $invoice->subscription ) ? $invoice->subscription : null,
			'amount_due'               => (int) $invoice->amount_due,
			'amount_paid'              => (int) $invoice->amount_paid,
			'currency'                 => $invoice->currency,
			'status'                   => $invoice->status,
			'billing_reason'           => isset( $invoice->billing_reason ) ? $invoice->billing_reason : null,
			'attempt_count'            => (int) $invoice->attempt_count,
			'payment_recovered'        => ( $invoice->attempt_count > 1 && 'paid' === $invoice->status ) ? 1 : 0,
			'invoice_date'             => gmdate( 'Y-m-d H:i:s', $invoice->created ),
		);

		/**
		 * Filters a normalized invoice record before it is passed to the sync engine.
		 *
		 * @param array  $data          Normalized invoice data.
		 * @param string $provider_type Provider type identifier, e.g. 'stripe'.
		 */
		return apply_filters( 'sadanalytics_normalize_invoice', $data, self::TYPE );
	}

	// -------------------------------------------------------------------------
	// Onboarding wizard
	// -------------------------------------------------------------------------

	/**
	 * Absolute path to the Stripe-specific onboarding connect partial.
	 *
	 * @since 1.0.0
	 * @since 1.3.1 Renamed from connect/stripe.php: WordPress.org's automated review
	 *              flagged that template as a bundled library, most likely because of
	 *              its name (tests/test-library-lookalike-filenames.php).
	 * @return string
	 */
	public static function get_onboarding_partial(): string {
		return SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/onboarding/connect/stripe-key.php';
	}

	/**
	 * Onboarding key-detection spec — Stripe key prefixes and format pattern.
	 *
	 * Drives the wizard's test/live badge and the client-side format check from
	 * the same prefixes the server validates against, keeping Stripe key
	 * knowledge inside this class.
	 *
	 * @since 1.0.0
	 * @return array {
	 *     @type string $pattern           JS RegExp body matching a well-formed key.
	 *     @type array  $modes             Map of 'test'|'live' to a list of key prefixes.
	 *     @type string $invalidKeyMessage Translated error shown when the key fails the pattern.
	 * }
	 */
	public static function get_onboarding_key_spec(): array {
		return array(
			'pattern'           => '^(sk|rk)_(test|live)_[A-Za-z0-9]{20,}$',
			'modes'             => array(
				'test' => self::TEST_KEY_PREFIXES,
				'live' => self::LIVE_KEY_PREFIXES,
			),
			'invalidKeyMessage' => __( "That does not look like a valid Stripe secret key. It should start with sk_test_, sk_live_, rk_test_, or rk_live_.", 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Translatable, filterable privacy copy shown below the Stripe key input
	 * in both the onboarding wizard and Settings > Payment Providers.
	 *
	 * @since 1.0.0
	 * @return string Plain text (no HTML).
	 */
	public static function connect_privacy_copy(): string {
		/**
		 * Filters the privacy reassurance copy shown next to the Stripe API key field.
		 *
		 * @since 1.0.0
		 * @param string $copy Plain-text privacy copy.
		 */
		return apply_filters(
			'sadanalytics_stripe_connect_privacy_copy',
			__( 'SadAnalytics secures your key with AES-256-GCM encryption.', 'sad-subscription-analytics' )
		);
	}

	// -------------------------------------------------------------------------
	// Private helpers — SDK configuration
	// -------------------------------------------------------------------------

	/**
	 * Point the Stripe SDK at the given API key and pin the API version.
	 *
	 * @since 1.0.0
	 * @param string $api_key Stripe secret key.
	 * @return void
	 */
	private function configure_stripe( string $api_key ): void {
		\SadAnalytics\Vendor\Stripe\Stripe::setApiKey( $api_key );
		\SadAnalytics\Vendor\Stripe\Stripe::setApiVersion( self::API_VERSION );
		// The SDK's telemetry writes a random ID that never changes to a file under the
		// server user's home folder and sends it with every request; SadAnalytics opts out.
		\SadAnalytics\Vendor\Stripe\Stripe::setEnableTelemetry( false );
		self::drop_stripe_notices();
	}

	/**
	 * The response header the SDK turns into a PHP warning, under the exact
	 * (lowercase) name the SDK reads.
	 *
	 * @since 1.3.0
	 */
	const NOTICE_HEADER = 'stripe-notice';

	/**
	 * How much of a dropped notice is written to the debug log.
	 *
	 * @since 1.3.0
	 */
	const NOTICE_LOG_CHARS = 300;

	/**
	 * The notice-dropping client drop_stripe_notices() installed, if any.
	 *
	 * @since 1.3.0
	 * @var \SadAnalytics\Vendor\Stripe\HttpClient\ClientInterface|null
	 */
	private static $notice_dropping_client = null;

	/**
	 * Wrap the SDK's HTTP client so the Stripe-Notice response header never reaches it.
	 *
	 * Stripe sends that header on calls to test accounts and sandboxes, and since
	 * stripe-php 20.2 the SDK raises each one as a PHP E_USER_WARNING. With
	 * display_errors on, the text lands inside the JSON of an AJAX reply (the connection
	 * test breaks), and it reaches SadAnalytics' error handler. The SDK's own off switch
	 * is a process-wide environment variable, which would silence other plugins' Stripe
	 * SDKs too (and which the SDK ignores whenever it detects an AI agent), so instead
	 * the header is dropped from the response and the first notice in each PHP request
	 * (a page load, an AJAX call or a background run) is written to the debug log. The wrapper passes everything else through to whatever
	 * client is installed (the cURL client, or a test double), getUserAgentInfo()
	 * included. Streaming requests use a separate client the SDK never wraps here;
	 * SadAnalytics makes none. An anonymous class keeps the provider the only
	 * first-party code that names the SDK.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	private static function drop_stripe_notices(): void {
		$current = \SadAnalytics\Vendor\Stripe\ApiRequestor::httpClient();
		if ( $current === self::$notice_dropping_client ) {
			return;
		}

		self::$notice_dropping_client = new class( $current ) implements \SadAnalytics\Vendor\Stripe\HttpClient\ClientInterface {

			/**
			 * The client requests are passed to.
			 *
			 * @var \SadAnalytics\Vendor\Stripe\HttpClient\ClientInterface
			 */
			private $inner;

			/**
			 * Whether a notice has been logged in this PHP request.
			 *
			 * @var bool
			 */
			private static $logged = false;

			/**
			 * @param \SadAnalytics\Vendor\Stripe\HttpClient\ClientInterface $inner The client requests are passed to.
			 */
			public function __construct( $inner ) {
				$this->inner = $inner;
			}

			/**
			 * Pass the request on, then drop any Stripe-Notice header from the response.
			 *
			 * The SDK reads only the lowercase name, which a plain array (a test double)
			 * and the cURL client's CaseInsensitiveArray both answer to.
			 *
			 * @param string   $method              HTTP method.
			 * @param string   $abs_url             URL.
			 * @param array    $headers             Request headers.
			 * @param array    $params              Params.
			 * @param bool     $has_file            Whether a file is sent.
			 * @param string   $api_mode            'v1' or 'v2'.
			 * @param int|null $max_network_retries Retry ceiling, or null for the SDK default.
			 * @return array{0:string,1:int,2:array|\ArrayAccess} Body, status code, response headers.
			 */
			public function request( $method, $abs_url, $headers, $params, $has_file, $api_mode = 'v1', $max_network_retries = null ) {
				list( $body, $code, $response_headers ) = $this->inner->request( $method, $abs_url, $headers, $params, $has_file, $api_mode, $max_network_retries );

				if ( isset( $response_headers[ SadAnalytics_Provider_Stripe::NOTICE_HEADER ] ) ) {
					if ( ! self::$logged ) {
						self::$logged = true;
						sadanalytics_debug_log( 'Stripe notice: ' . substr( (string) $response_headers[ SadAnalytics_Provider_Stripe::NOTICE_HEADER ], 0, SadAnalytics_Provider_Stripe::NOTICE_LOG_CHARS ) );
					}
					unset( $response_headers[ SadAnalytics_Provider_Stripe::NOTICE_HEADER ] );
				}

				return array( $body, $code, $response_headers );
			}

			/**
			 * The inner client's extra User-Agent details, which the SDK asks the
			 * installed client for (null, the SDK's default, when it has none).
			 *
			 * @return array|null
			 */
			public function getUserAgentInfo() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- the SDK calls this exact name.
				return method_exists( $this->inner, 'getUserAgentInfo' ) ? $this->inner->getUserAgentInfo() : null;
			}
		};

		\SadAnalytics\Vendor\Stripe\ApiRequestor::setHttpClient( self::$notice_dropping_client );
	}

	/**
	 * Return an empty fetch result on API failure.
	 *
	 * @since 1.0.0
	 * @return array
	 */
	private function empty_result(): array {
		return array( 'data' => array(), 'has_more' => false, 'cursor' => null );
	}

	/**
	 * The namespace the release build prefixes the bundled SDK into (scoper.inc.php).
	 *
	 * @since 1.3.1
	 */
	const SCOPED_SDK_NAMESPACE = 'SadAnalytics\\Vendor\\Stripe\\';

	/**
	 * The SDK's own namespace, which the bundled copy keeps in development.
	 *
	 * @since 1.3.1
	 */
	const UNSCOPED_SDK_NAMESPACE = 'Stripe\\';

	/**
	 * This plugin's Composer PSR-4 map, relative to the plugin directory.
	 *
	 * @since 1.3.1
	 */
	const COMPOSER_PSR4_MAP = 'vendor/composer/autoload_psr4.php';

	/**
	 * Whether the bundled SDK is the unscoped development copy; null until
	 * bundled_sdk_is_unscoped() first reads the Composer map.
	 *
	 * @since 1.3.1
	 * @var bool|null
	 */
	private static $bundled_sdk_unscoped = null;

	/**
	 * Development-only autoloader aliasing the prefixed Stripe SDK namespace to
	 * the real one.
	 *
	 * In a built release the bundled SDK is namespace-isolated to
	 * \SadAnalytics\Vendor\Stripe\ (see scoper.inc.php / bin/build-release.sh) and
	 * Composer's classmap autoloads every one of those classes first, so this is
	 * reached only for a prefixed name the SDK does not have. When
	 * running unscoped — development, or the test suite — the bundled SDK is
	 * still under \Stripe\, so map the prefixed name onto it via a class alias.
	 * Registered after Composer's autoloader so the built (prefixed) classes
	 * always win in production.
	 *
	 * Public only because spl_autoload_register() must be able to call it from
	 * outside class scope; it is not part of this provider's API.
	 *
	 * @since 1.0.0
	 * @since 1.2.33 Moved here from includes/functions.php. This class docblock
	 *               says "All Stripe SDK usage is contained within this class",
	 *               and a global function in the shared helpers file that
	 *               existed solely to resolve Stripe SDK names contradicted it.
	 * @since 1.3.1  Does nothing unless the bundled SDK is the unscoped copy
	 *               (bundled_sdk_is_unscoped()). In a built release it used to
	 *               resolve \Stripe\ names through every registered autoloader, so a
	 *               scoped class Composer could not find would have been taken from
	 *               another plugin's copy of the SDK.
	 * @param string $class Fully-qualified class name being autoloaded.
	 * @return void
	 */
	public static function sdk_dev_alias( $class ): void {
		if ( 0 !== strpos( $class, self::SCOPED_SDK_NAMESPACE ) || ! self::bundled_sdk_is_unscoped() ) {
			return;
		}
		$original = self::UNSCOPED_SDK_NAMESPACE . substr( $class, strlen( self::SCOPED_SDK_NAMESPACE ) );
		if ( class_exists( $original ) || interface_exists( $original ) || trait_exists( $original ) ) {
			class_alias( $original, $class );
		}
	}

	/**
	 * Whether the bundled Stripe SDK is the unscoped development copy, read once per
	 * request from this plugin's own Composer map (psr4_map_serves_unscoped_sdk()).
	 * Reached only when sdk_dev_alias() gets a \SadAnalytics\Vendor\Stripe\ name no
	 * earlier autoloader resolved; a release's classmap resolves every SDK class, so a
	 * release reads the map only for a name the SDK does not have (and finds false).
	 *
	 * @since 1.3.1
	 * @return bool
	 */
	private static function bundled_sdk_is_unscoped(): bool {
		if ( null === self::$bundled_sdk_unscoped ) {
			self::$bundled_sdk_unscoped = self::psr4_map_serves_unscoped_sdk( SADANALYTICS_PLUGIN_DIR . self::COMPOSER_PSR4_MAP );
		}
		return self::$bundled_sdk_unscoped;
	}

	/**
	 * Whether a Composer PSR-4 map serves the SDK's own \Stripe\ namespace: true in
	 * development, where the bundled SDK is unscoped; false in a built release,
	 * whose map serves only SCOPED_SDK_NAMESPACE (bin/build-release.sh), and false
	 * when the map cannot be read.
	 *
	 * @since 1.3.1
	 * @param string $map_file Absolute path to an autoload_psr4.php.
	 * @return bool
	 */
	private static function psr4_map_serves_unscoped_sdk( string $map_file ): bool {
		if ( ! is_readable( $map_file ) ) {
			return false;
		}
		$map = include $map_file;
		return is_array( $map ) && isset( $map[ self::UNSCOPED_SDK_NAMESPACE ] );
	}
}

// REGISTERED AT FILE SCOPE, DELIBERATELY NOT FROM register_hooks().
//
// Every \SadAnalytics\Vendor\Stripe\ name in the codebase is in this file, so this file
// being loaded is the earliest moment any of them can need resolving — and it
// is therefore the only registration point that cannot be too late. Moving this
// into register_hooks() would tie the alias to some boot-time method being
// called, which is one refactor away from an unscoped install failing to resolve
// the SDK at all. ⚠ This used to name SadAnalytics_Core as that caller; phase 5 moved the
// call to SadAnalytics_Provider_Base::boot() via register_listeners(), which is the very
// refactor the sentence was warning about and is why it names no caller now.
//
// require_once semantics (the SadAnalytics autoloader, and both PHPUnit bootstraps) mean
// this file loads at most once per request, so the callback is registered once.
// REQUIRED_SCOPES above is safe despite naming five SDK classes: `::class` on a
// fully-qualified name is resolved by the compiler as a string and triggers no
// autoload, so it cannot fire before this line runs.
spl_autoload_register( array( SadAnalytics_Provider_Stripe::class, 'sdk_dev_alias' ) );
