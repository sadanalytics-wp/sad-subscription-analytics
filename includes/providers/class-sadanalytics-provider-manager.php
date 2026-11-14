<?php
/**
 * Provider manager / registry.
 *
 * @package Sad_Subscription_Analytics
 */
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL here interpolates only table names (SadAnalytics_DB_Helper::table() and core tables, from $wpdb->prefix) and fixed fragments built from class constants; every value is a $wpdb->prepare() placeholder.

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Provider_Manager
 *
 * Registry that holds all registered payment provider instances.
 * Built-in providers are registered by SadAnalytics_Core during plugin boot.
 * Third-party providers register via the `sadanalytics_register_providers` action.
 *
 * Common runtime usage:
 *   sadanalytics()->provider_manager->get_active_providers()   — all connected providers, keyed by type
 *   sadanalytics()->provider_manager->get_provider( 'stripe' ) — a specific provider by type
 *
 * @since 1.0.0
 */
class SadAnalytics_Provider_Manager {

	/**
	 * Registered provider instances keyed by provider_type.
	 *
	 * @var SadAnalytics_Provider_Interface[]
	 */
	private $providers = array();

	/**
	 * In-memory cache for get_active_providers() results.
	 * Busted whenever a provider is registered.
	 *
	 * @var SadAnalytics_Provider_Interface[]|null
	 */
	private $active_providers_cache = null;

	/**
	 * Per-request memo of provider_id => provider_type|null for the
	 * inactive/disconnected-provider DB fallback in get_provider_instance().
	 * Reset alongside $active_providers_cache by clear_active_cache().
	 *
	 * @var array<int,string|null>
	 */
	private $provider_type_memo = array();

	/**
	 * Register a payment provider with the registry.
	 *
	 * Built-in providers are registered by SadAnalytics_Core. Third-party providers
	 * should call this from the `sadanalytics_register_providers` action:
	 *
	 *     add_action( 'sadanalytics_register_providers', 'my_plugin_register_providers' );
	 *     function my_plugin_register_providers( SadAnalytics_Provider_Manager $manager ) {
	 *         $manager->register( new My_Provider() );
	 *     }
	 *
	 * @since 1.0.0
	 * @param SadAnalytics_Provider_Interface $provider Provider instance to register.
	 *                                         Keyed internally by get_provider_type().
	 * @return void
	 */
	public function register( SadAnalytics_Provider_Interface $provider ): void {
		$this->providers[ $provider->get_provider_type() ] = $provider;
		$this->active_providers_cache                      = null;
	}

	/**
	 * Get a provider instance by type.
	 *
	 * @since 1.0.0
	 * @param string $type Provider type identifier, e.g. 'stripe'.
	 * @return SadAnalytics_Provider_Interface|null
	 */
	public function get_provider( string $type ): ?SadAnalytics_Provider_Interface {
		return $this->providers[ $type ] ?? null;
	}

	/**
	 * Get all currently active (connected) providers.
	 *
	 * Queries wp_sadanalytics_providers for every row with status = 'active', loads and
	 * decrypts credentials for each matching registered instance, and returns
	 * them keyed by provider_type.
	 *
	 * The result is passed through the `sadanalytics_active_providers` filter before returning,
	 * so extensions can add virtual providers or exclude specific types at runtime.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Active providers keyed by provider_type, or WP_Error on DB failure.
	 */
	public function get_active_providers() {
		if ( null !== $this->active_providers_cache ) {
			return $this->active_providers_cache;
		}

		global $wpdb;

		// SELECT both id and provider_type so SadAnalytics_Provider_Base::get_provider_id()
		// resolves without a follow-up SELECT against sadanalytics_providers for each
		// active provider.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT id, provider_type FROM " . SadAnalytics_DB_Helper::table( 'providers' ) . " WHERE status = %s ORDER BY id ASC",
				SadAnalytics_Provider_Base::STATUS_ACTIVE
			),
			ARRAY_A
		);

		if ( $wpdb->last_error ) {
			return new WP_Error( 'sadanalytics_db_error', $wpdb->last_error );
		}

		if ( ! $rows ) {
			$this->active_providers_cache = array();
			return $this->active_providers_cache;
		}

		$active = array();

		foreach ( $rows as $row ) {
			$type = $row['provider_type'];

			if ( ! isset( $this->providers[ $type ] ) ) {
				continue;
			}

			$provider = $this->providers[ $type ];

			if ( $provider instanceof SadAnalytics_Provider_Base ) {
				// Hydrate the DB row id up front so get_provider_id() callers
				// don't trigger a lazy SELECT later in the request.
				$provider->set_provider_id( (int) $row['id'] );

				$credentials = $provider->get_credentials();
				if ( is_wp_error( $credentials ) ) {
					// Salts rotated or otherwise undecryptable — skip this provider
					// so the sync engine reports "no active providers" instead of
					// silently failing every API call. The admin must reconnect.
					sadanalytics_debug_log( sprintf( 'Provider %s skipped: %s', $type, $credentials->get_error_message() ) );
					continue;
				}
				if ( ! empty( $credentials ) ) {
					$provider->set_credentials( $credentials );
				}
			}

			$active[ $type ] = $provider;
		}

		/**
		 * Filters the array of active provider instances returned to callers.
		 *
		 * Extensions may inject virtual providers or remove specific types here.
		 * This filter affects in-memory availability only — it does not modify the database.
		 *
		 * ⚠ AN INJECTED PROVIDER IS USED BY THE SYNC PATH WITHOUT EVER PASSING
		 * THROUGH `sadanalytics_register_providers`, so it never sees the status-vocabulary
		 * contract documented there. It carries that contract all the same: the
		 * records it returns are written to the database unmodified, because no
		 * layer below translates a provider's vocabulary. See the
		 * `sadanalytics_register_providers` docblock for the recognised values.
		 *
		 * @param SadAnalytics_Provider_Interface[] $active           Active providers keyed by provider_type.
		 * @param SadAnalytics_Provider_Manager     $provider_manager The provider registry instance.
		 */
		$this->active_providers_cache = apply_filters( 'sadanalytics_active_providers', $active, $this );
		return $this->active_providers_cache;
	}

	/**
	 * Get the first active provider whose type is onboarding-supported
	 * (i.e. a credential-based provider the wizard knows how to connect).
	 *
	 * Credential-free connectors (PMPro, the manual source) are active providers
	 * but are NOT onboarding-supported, so they are skipped here. This is what the
	 * onboarding Connect step and the sync-step provider label key off, so that a
	 * site running PMPro is still prompted to connect its card processor.
	 *
	 * @since 1.1.0
	 * @return SadAnalytics_Provider_Interface|null
	 */
	public function get_active_onboarding_provider(): ?SadAnalytics_Provider_Interface {
		$active = $this->get_active_providers();
		if ( is_wp_error( $active ) || empty( $active ) ) {
			return null;
		}
		return self::pick_onboarding_provider( $active, self::get_supported_provider_types() );
	}

	/**
	 * Whether a credential-based (onboarding-supported) provider is connected.
	 *
	 * Distinct from is_configured(): connectors alone do not satisfy this.
	 *
	 * @since 1.1.0
	 * @return bool
	 */
	public function has_active_onboarding_provider(): bool {
		return null !== $this->get_active_onboarding_provider();
	}

	/**
	 * Pure picker: first active provider whose type is in the supported list.
	 *
	 * @since 1.1.0
	 * @param array    $active          Active providers keyed by provider_type.
	 * @param string[] $supported_types Onboarding-supported provider type slugs.
	 * @return mixed The matching provider value, or null when none match.
	 */
	public static function pick_onboarding_provider( array $active, array $supported_types ) {
		foreach ( $active as $type => $provider ) {
			if ( in_array( $type, $supported_types, true ) ) {
				return $provider;
			}
		}
		return null;
	}

	/**
	 * Get all registered provider instances.
	 *
	 * @since 1.0.0
	 * @return SadAnalytics_Provider_Interface[]
	 */
	public function get_all_providers(): array {
		return $this->providers;
	}

	/**
	 * Hard-coded list of provider type slugs this plugin version supports.
	 *
	 * Used by the onboarding wizard to build the step list — NOT derived from
	 * DB state (no providers are registered on first install). Add a new slug
	 * here and implement get_onboarding_partial() on the provider class to add
	 * a new provider to the wizard; no framework changes required.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function get_supported_provider_types(): array {
		/**
		 * Filters the list of provider type slugs the onboarding wizard supports.
		 *
		 * Add your slug here to have your provider appear in the wizard's step list.
		 * You must also implement SadAnalytics_Provider_Base::get_onboarding_partial() on
		 * your provider class.
		 *
		 * @since 1.0.0
		 * @param string[] $types Supported provider type slugs.
		 */
		return apply_filters( 'sadanalytics_supported_provider_types', array( SadAnalytics_Provider_Stripe::TYPE ) );
	}

	/**
	 * Resolve the absolute path to a provider's onboarding connect partial.
	 *
	 * Maps the type slug to its provider class and delegates to
	 * ClassName::get_onboarding_partial(). Returns empty string for unknown types.
	 *
	 * @since 1.0.0
	 * @param string $type Provider type slug, e.g. 'stripe'.
	 * @return string Absolute path to the partial, or empty string.
	 */
	public static function get_onboarding_partial( string $type ): string {
		$map = self::provider_class_map();
		if ( ! isset( $map[ $type ] ) || ! class_exists( $map[ $type ] ) ) {
			return '';
		}
		return call_user_func( array( $map[ $type ], 'get_onboarding_partial' ) );
	}

	/**
	 * Provider type slugs whose renewals charge themselves.
	 *
	 * @since 1.2.33
	 * @return string[] Provider type slugs.
	 */
	public static function auto_collection_types(): array {
		/**
		 * Filters the provider types whose renewals charge themselves.
		 *
		 * A provider NOT in this list is treated as manual collection: somebody
		 * has to go and collect the money (bank transfer, cheque, offline). The
		 * Upcoming Payments report renders the two differently.
		 *
		 * This exists so that generic REPORTING code does not have to name a
		 * concrete provider. `SadAnalytics_Report_Upcoming_Payments` previously compiled
		 * `SadAnalytics_Provider_Stripe::TYPE` straight into its SQL CASE; a report has no
		 * business knowing which processors auto-collect.
		 *
		 * BE CLEAR ABOUT WHAT THIS DID AND DID NOT ACHIEVE. It did not make the
		 * Stripe name disappear — it moved it from a report into the provider
		 * REGISTRY, which is the layer whose job is knowing the built-in
		 * providers, exactly as SadAnalytics_Core's bootstrap does when it registers them
		 * by name. That is the stated exemption to "a provider name never appears
		 * outside its own class and view files". The rule is not weakened for
		 * reports, views, sync or metrics code.
		 *
		 * This class names Stripe in three places, and they are NOT interchangeable:
		 * here and in get_supported_provider_types() the value is a provider-type
		 * SLUG, so SadAnalytics_Provider_Stripe::TYPE is correct. provider_class_map()'s
		 * key is a bare string for a reason stated on that method. Do not
		 * "consolidate" the three.
		 *
		 * Deliberately a static default rather than a capability polled from the
		 * live registry: polling would make a report's historical output depend
		 * on which providers happen to be CONNECTED right now, so disconnecting
		 * Stripe would silently reclassify every past row as manual collection.
		 *
		 * @since 1.2.33
		 * @param string[] $types Provider type slugs that collect automatically.
		 */
		return (array) apply_filters( 'sadanalytics_auto_collection_provider_types', array( SadAnalytics_Provider_Stripe::TYPE ) );
	}

	/**
	 * Resolve a provider's onboarding key-detection spec (test/live prefixes +
	 * format pattern) used by the wizard's client-side mode badge and validation.
	 *
	 * @since 1.0.0
	 * @param string $type Provider type slug, e.g. 'stripe'.
	 * @return array Empty array for unknown providers or providers with no spec.
	 */
	public static function get_onboarding_key_spec( string $type ): array {
		$map = self::provider_class_map();
		if ( ! isset( $map[ $type ] ) || ! class_exists( $map[ $type ] ) ) {
			return array();
		}
		return (array) call_user_func( array( $map[ $type ], 'get_onboarding_key_spec' ) );
	}

	/**
	 * SQL selecting provider ids by status, for use inside an IN ( ... ) clause:
	 * `SELECT id FROM wp_sadanalytics_providers WHERE status = %s`.
	 *
	 * Single source for a subquery that was written out at seven sites across
	 * SadAnalytics_Comparable_History, SadAnalytics_Metrics_Calculator and SadAnalytics_Metrics_Reader (four
	 * spelling the table `{$wpdb->prefix}sadanalytics_providers`, three spelling it
	 * `{$provs}` via SadAnalytics_DB_Helper::table(); both resolve to the same string, so
	 * one spelling here changes no emitted SQL).
	 *
	 * Callers keep writing the `IN ( ... )` themselves, matching how every other
	 * fragment builder in this codebase is consumed, and supply the status as
	 * their own bound argument:
	 *
	 *     $prov_ids_sql = SadAnalytics_Provider_Manager::ids_with_status_sql();
	 *     $wpdb->prepare(
	 *         "SELECT ... WHERE provider_id IN ( {$prov_ids_sql} )",
	 *         SadAnalytics_Provider_Base::STATUS_ACTIVE
	 *     );
	 *
	 * Emits exactly one placeholder. A second would consume the caller's next
	 * argument and shift every bind after it.
	 *
	 * ⚠ THE COST OF NOT RETURNING THE STATUS TOO: a new call site can interpolate
	 * this and forget the argument. wpdb::prepare() then calls _doing_it_wrong()
	 * and returns the EMPTY STRING, and wpdb::query() bails on a falsy query, so
	 * the query silently does not run. (Verified against the bundled WP 7.0.4:
	 * class-wpdb.php returns '' when args are fewer than placeholders, and stamps
	 * the notice '4.8.3'. An earlier draft of this block said "returns null since
	 * WP 6.2" -- both halves wrong, and this block exists precisely to describe
	 * this hazard's signature.) The six existing methods are pinned by
	 * tests/integration/test-active-provider-subquery-db.php; a new one would not
	 * be. The status is nonetheless left to callers because it is
	 * SadAnalytics_Provider_Base::STATUS_ACTIVE at all seven sites -- an already
	 * single-sourced class constant, so returning it would deduplicate nothing
	 * while adding a destructuring step everywhere.
	 *
	 * @since 1.2.33
	 * @return string SQL with one %s placeholder for the status value.
	 */
	public static function ids_with_status_sql(): string {

		return "SELECT id FROM " . SadAnalytics_DB_Helper::table( 'providers' ) . " WHERE status = %s";
	}

	/**
	 * Provider-type to class-name map for resolving static provider hooks
	 * (onboarding partial, key spec) without a DB row or instance.
	 *
	 * ⚠⚠ THE KEYS AND VALUES ARE BARE STRINGS DELIBERATELY. DO NOT "CONSOLIDATE"
	 * THEM TO `SadAnalytics_Provider_Stripe::TYPE` / `::class`. The caller's guard exists
	 * so that a MISSING provider class degrades to an empty partial, and the
	 * `sadanalytics_onboarding_partial_map` filter lets a third party add an entry naming a
	 * class that is not installed. `Foo::CONST` autoloads and raises a fatal Error
	 * while this map is being BUILT -- before the guard can run -- so graceful
	 * degradation becomes a white screen. (`class_exists( 'Foo' )` autoloads and
	 * returns false; `Foo::class` does not autoload at all; only `Foo::CONST`
	 * fatals.) ⚠ SCOPE: this governs entries the LITERAL may gain. Today's single
	 * entry names a class that ships in every build, so consolidating THAT one
	 * could not fatal -- and a filtered entry is spelled in the third party's own
	 * callback, which this file does not govern either way.
	 *
	 * ⚠ THIS PARAGRAPH WAS DELETED ONCE, by a commit whose subject was putting
	 * each adjudication in the file that owns it. It left a pointer on
	 * get_supported_provider_types() saying the reason was "stated on that
	 * method", and it was not stated anywhere -- the only record of it in the tree
	 * was the pointer itself.
	 *
	 * @since 1.0.0
	 * @return array<string,string> Provider type slug => class name.
	 */
	private static function provider_class_map(): array {
		$map = array(
			'stripe' => 'SadAnalytics_Provider_Stripe',
		);

		/**
		 * Filters the provider-type-to-class map used for onboarding partials
		 * and key specs.
		 *
		 * @since 1.0.0
		 * @param array<string, string> $map Provider type => class name.
		 */
		return apply_filters( 'sadanalytics_onboarding_partial_map', $map );
	}

	/**
	 * Invalidate the active-providers in-memory cache.
	 *
	 * Called by SadAnalytics_Provider_Base::save_provider_record() after a connect or
	 * disconnect so that the next get_active_providers() call reflects the new state.
	 * Also resets the get_provider_instance() DB-fallback memo, since a
	 * connect/disconnect (or, in tests, a rolled-back transaction reusing a
	 * provider_id for a different provider_type) can change what that id
	 * resolves to.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function clear_active_cache(): void {
		$this->active_providers_cache = null;
		$this->provider_type_memo     = array();
	}

	/**
	 * Look up a registered provider instance by its database row ID.
	 *
	 * Does NOT filter by active status — historical sync jobs may belong to a
	 * provider that has since been disconnected (status='inactive') and the
	 * UI status panel still needs to render the provider label.
	 *
	 * First scans the in-memory active cache (cheap, populated by
	 * get_active_providers()). On miss, falls back to a single DB lookup of
	 * provider_type by id, then hydrates the matching registered instance.
	 *
	 * @since 1.0.0
	 * @param int $provider_id wp_sadanalytics_providers.id
	 * @return SadAnalytics_Provider_Interface|null Matching provider instance, or null if not found.
	 */
	public function get_provider_instance( int $provider_id ): ?SadAnalytics_Provider_Interface {
		if ( $provider_id <= 0 ) {
			return null;
		}

		// Fast path: active providers have their id hydrated by get_active_providers().
		$active = $this->get_active_providers();
		if ( ! is_wp_error( $active ) ) {
			foreach ( $active as $provider ) {
				if ( $provider instanceof SadAnalytics_Provider_Base && (int) $provider->get_provider_id() === $provider_id ) {
					return $provider;
				}
			}
		}

		// Inactive / disconnected provider — resolve type from the DB row and
		// hydrate the registered instance so callers (e.g. get_sync_status())
		// still see a labelled provider. Memoized per request/provider_id so
		// repeated polls of the same (often missing/inactive) id don't re-run
		// the SELECT.
		if ( array_key_exists( $provider_id, $this->provider_type_memo ) ) {
			$type = $this->provider_type_memo[ $provider_id ];
		} else {
			global $wpdb;
			$type = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT provider_type FROM " . SadAnalytics_DB_Helper::table( 'providers' ) . " WHERE id = %d LIMIT 1",
					$provider_id
				)
			);
			$this->provider_type_memo[ $provider_id ] = $type;
		}
		if ( ! $type || ! isset( $this->providers[ $type ] ) ) {
			return null;
		}
		$provider = $this->providers[ $type ];
		if ( $provider instanceof SadAnalytics_Provider_Base ) {
			$provider->set_provider_id( $provider_id );
		}
		return $provider;
	}
}
