<?php
/**
 * Abstract provider base class.
 *
 * @package Sad_Subscription_Analytics
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL here interpolates only table names (SadAnalytics_DB_Helper::table() and core tables, from $wpdb->prefix) and fixed fragments built from class constants; every value is a $wpdb->prepare() placeholder.

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Provider_Base
 *
 * Shared DB read/write logic for all providers.
 * Concrete providers extend this class and implement the abstract interface methods.
 *
 * @since 1.0.0
 */
abstract class SadAnalytics_Provider_Base implements SadAnalytics_Provider_Interface {

	/**
	 * Provider has valid credentials and may be used for sync.
	 *
	 * @since 1.0.0
	 */
	const STATUS_ACTIVE = 'active';

	/**
	 * Provider has been disconnected; credentials are cleared.
	 *
	 * @since 1.0.0
	 */
	const STATUS_INACTIVE = 'inactive';

	/**
	 * Regex patterns for provider-agnostic noise in auto-generated charge
	 * descriptions. Concrete providers can extend these via get_noise_patterns()
	 * to add their own vendor-specific patterns (customer-id prefixes, etc.).
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const NOISE_PATTERNS = array(
		'/^Subscription (creation|update|charge|invoice)$/i',
		'/^Invoice .*\d+$/i',
		'/^Payment for [A-Za-z0-9_-]+$/i',
	);

	/**
	 * Noise patterns including any provider-specific patterns merged on top of
	 * the base list. Concrete providers override this to inject their own
	 * vendor-specific patterns without leaking them into the base class.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	protected static function get_noise_patterns(): array {
		return self::NOISE_PATTERNS;
	}

	/**
	 * DB row ID from wp_sadanalytics_providers. Null until record is loaded or saved.
	 *
	 * @var int|null
	 */
	protected $provider_id = null;

	/**
	 * Decrypted in-memory credentials set via set_credentials().
	 *
	 * @var array
	 */
	protected $credentials = array();

	/**
	 * Cached provider record from the DB.
	 *
	 * @var array|null
	 */
	private $provider_record = null;

	// -------------------------------------------------------------------------
	// Abstract methods — implemented by each concrete provider
	// -------------------------------------------------------------------------

	/**
	 * Load plaintext credentials into memory for immediate use.
	 *
	 * Called by SadAnalytics_Provider_Manager::get_active_providers() after decrypting
	 * credentials from the database, and internally by connect().
	 *
	 * @since 1.0.0
	 * @param array $credentials Plaintext key/value credential pairs.
	 * @return void
	 */
	abstract public function set_credentials( array $credentials ): void;

	/**
	 * Validate credentials and persist them encrypted to the database.
	 *
	 * Calls set_credentials() then test_connection() internally. On success, saves
	 * encrypted credentials via save_provider_record() with status 'active'.
	 *
	 * @since 1.0.0
	 * @param array $credentials Plaintext key/value credential pairs.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	abstract public function connect( array $credentials );

	/**
	 * Clear credentials and mark the provider inactive in the database.
	 *
	 * @since 1.0.0
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	abstract public function disconnect();

	// -------------------------------------------------------------------------
	// DB methods
	// -------------------------------------------------------------------------

	/**
	 * Insert or update the provider record in wp_sadanalytics_providers.
	 *
	 * Explicitly checks for an existing row so correctness does not depend
	 * on a UNIQUE KEY constraint being present in the DB. When status is 'active',
	 * credentials_json must be non-empty — an empty string indicates encryption
	 * failure and save_provider_record() returns false without writing to the DB.
	 *
	 * @since 1.0.0
	 * @param string $status           Provider status: STATUS_ACTIVE | STATUS_INACTIVE | 'error'.
	 * @param string $credentials_json JSON-encoded encrypted credentials.
	 * @return bool
	 */
	protected function save_provider_record( string $status = self::STATUS_ACTIVE, string $credentials_json = '' ): bool {
		// Guard: activating with empty credentials means encryption failed — do not persist.
		if ( self::STATUS_ACTIVE === $status && '' === $credentials_json ) {
			return false;
		}

		global $wpdb;

		$table = SadAnalytics_DB_Helper::table( 'providers' );
		$now   = sadanalytics_now_utc();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE provider_type = %s LIMIT 1",
				$this->get_provider_type()
			)
		);

		if ( $existing_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->update(
				$table,
				array(
					'status'     => $status,
					'settings'   => $credentials_json,
					'updated_at' => $now,
				),
				array( 'id' => $existing_id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$result = $wpdb->insert(
				$table,
				array(
					'provider_type' => $this->get_provider_type(),
					'label'         => $this->get_name(),
					'status'        => $status,
					'settings'      => $credentials_json,
					'created_at'    => $now,
					'updated_at'    => $now,
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s' )
			);

			if ( false !== $result ) {
				$existing_id = $wpdb->insert_id;
			}
		}

		if ( false !== $result ) {
			$this->provider_id     = ( $existing_id > 0 ) ? $existing_id : $this->provider_id;
			$this->provider_record = null;

			// Bust the provider manager's in-memory cache so the next call to
			// get_active_providers() reflects the new connection state immediately.
			if ( sadanalytics()->provider_manager ) {
				sadanalytics()->provider_manager->clear_active_cache();
			}

			if ( self::STATUS_ACTIVE === $status ) {
				/**
				 * Fires after a provider's credentials are encrypted and saved to the database.
				 *
				 * Use this hook to trigger post-connection workflows such as scheduling
				 * an initial data import or sending a confirmation notification.
				 *
				 * @since 1.0.0
				 * @since 1.2.33 Payload reshaped from a bare string to an assoc array.
				 * @param array $payload {
				 *     @type string $provider_type Provider type identifier, e.g. 'stripe'.
				 * }
				 */
				do_action( 'sadanalytics_credentials_saved', array(
					'provider_type' => $this->get_provider_type(),
				) );
			} elseif ( self::STATUS_INACTIVE === $status ) {
				/**
				 * Fires after a provider's credentials are cleared and the provider is inactive.
				 *
				 * Use this hook to clean up scheduled events or cached data tied to this provider.
				 *
				 * @since 1.0.0
				 * @since 1.2.33 Payload reshaped from a bare string to an assoc array.
				 * @param array $payload {
				 *     @type string $provider_type Provider type identifier, e.g. 'stripe'.
				 * }
				 */
				do_action( 'sadanalytics_credentials_cleared', array(
					'provider_type' => $this->get_provider_type(),
				) );
			}
		}

		return false !== $result;
	}

	/**
	 * Load the provider record from the DB.
	 *
	 * @since 1.0.0
	 * @return array|null Associative array of the row, or null if not found.
	 */
	protected function get_provider_record(): ?array {
		if ( null !== $this->provider_record ) {
			return $this->provider_record;
		}

		global $wpdb;

		$table  = SadAnalytics_DB_Helper::table( 'providers' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$record = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, provider_type, label, status, settings, created_at, updated_at FROM {$table} WHERE provider_type = %s LIMIT 1",
				$this->get_provider_type()
			),
			ARRAY_A
		);

		$this->provider_record = $record ?: null;

		if ( $this->provider_record ) {
			$this->provider_id = (int) $this->provider_record['id'];
		}

		return $this->provider_record;
	}

	/**
	 * Stamp last_sync_at / last_sync_status / updated_at on a provider row, by id.
	 *
	 * THE single place that UPDATE is written. It is static and takes an id
	 * because the other caller has no provider instance to work through:
	 * SadAnalytics_Sync_Manager stamps the row after a sync, and when the provider was
	 * disconnected mid-chain there is no object left to ask.
	 *
	 * ⚠ IT WAS ALREADY CLAIMED TO BE IN ONE PLACE AND IT WAS NOT.
	 * SadAnalytics_Sync_Manager::update_provider_last_sync()'s docblock said "Delegates to
	 * SadAnalytics_Provider_Base::stamp_last_sync() so the UPDATE lives in one place" and
	 * its own fallback, ten lines below, hand-wrote the same three-column UPDATE
	 * again. The copies had already drifted in the way a value assertion cannot
	 * see: this path logged a failed write and busted the cached record, the
	 * fallback did neither, so a failing UPDATE on the disconnected-provider path
	 * was silent.
	 *
	 * ⚠ ONE sadanalytics_now_utc() CALL FEEDS BOTH TIMESTAMPS, deliberately. Two calls can
	 * straddle a second boundary and write a row whose updated_at precedes its
	 * own last_sync_at.
	 *
	 * ⚠ RETURNS FALSE FOR "NOTHING CHANGED", WHICH IS NOT THE SAME AS "NO SUCH
	 * ROW". WordPress never sets CLIENT_FOUND_ROWS, so $wpdb->update() reports
	 * CHANGED rows: 0 means the row is missing OR it was found and all three
	 * values were already identical -- a same-second re-stamp with the same
	 * status. SadAnalytics_Referral_Source and SadAnalytics_Ajax_Handler both document the same
	 * distinction. A bare `false === $result` check reads either as success,
	 * which is why the 0 is handled separately.
	 *
	 * The bool is currently consumed by nothing but the tests, and that is fine:
	 * `last_sync_at` / `last_sync_status` have NO readers in the plugin today
	 * (the sync UI reads wp_sadanalytics_sync_jobs, not this row), so these columns are
	 * diagnostic. The point of distinguishing the cases is that a failed or
	 * no-op stamp shows up in the debug log instead of vanishing.
	 *
	 * @since 1.2.34
	 * @param int    $provider_id Provider row id.
	 * @param string $status      Sync status: 'success' | 'failed'.
	 * @return bool True when the row was written; false on a DB error or when
	 *              nothing changed.
	 */
	public static function stamp_last_sync_row( int $provider_id, string $status ): bool {
		global $wpdb;

		$now = sadanalytics_now_utc();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			SadAnalytics_DB_Helper::table( 'providers' ),
			array(
				'last_sync_at'     => $now,
				'last_sync_status' => $status,
				'updated_at'       => $now,
			),
			array( 'id' => $provider_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $result ) {
			sadanalytics_debug_log( sprintf( 'stamp_last_sync_row() failed for provider %d: %s', $provider_id, $wpdb->last_error ) );
			return false;
		}
		if ( 0 === (int) $result ) {
			sadanalytics_debug_log( sprintf( 'stamp_last_sync_row() changed no row for provider %d (missing row, or values already identical).', $provider_id ) );
			return false;
		}
		return true;
	}

	/**
	 * Read and decrypt credentials from the DB.
	 *
	 * Returns an empty array when no provider record exists or no settings are
	 * stored. Returns WP_Error when decryption fails — typically meaning the
	 * WordPress auth salts were rotated since the credentials were saved.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Decrypted credentials, empty array when none stored,
	 *                       or WP_Error on decryption failure.
	 */
	public function get_credentials() {
		$record = $this->get_provider_record();

		if ( ! $record || empty( $record['settings'] ) ) {
			return array();
		}

		$encryption = sadanalytics()->encryption;
		$decoded    = json_decode( $record['settings'], true );

		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$decrypted = array();
		foreach ( $decoded as $key => $value ) {
			$result = $encryption->decrypt( (string) $value );
			if ( is_wp_error( $result ) ) {
				return new WP_Error(
					'sadanalytics_credentials_decrypt_failed',
					sprintf(
						/* translators: %s: provider type identifier */
						__( 'Stored credentials for %s could not be decrypted. WordPress auth salts may have been rotated; please reconnect the provider.', 'sad-subscription-analytics' ),
						$this->get_provider_type()
					)
				);
			}
			$decrypted[ $key ] = $result;
		}

		return $decrypted;
	}

	/**
	 * Encrypt credentials and prepare JSON string for storage.
	 *
	 * Does not write to DB — call save_provider_record() after this.
	 * Returns an empty string when any credential value cannot be encrypted
	 * (e.g. missing or weak WordPress security keys). Callers must check for
	 * an empty return before passing the result to save_provider_record().
	 *
	 * @since 1.0.0
	 * @param array $credentials Plaintext credential key/value pairs.
	 * @return string JSON-encoded encrypted credentials, or empty string on failure.
	 */
	protected function set_encrypted_credentials( array $credentials ): string {
		$encryption = sadanalytics()->encryption;
		$encrypted  = array();

		foreach ( $credentials as $key => $value ) {
			$result = $encryption->encrypt( (string) $value );
			if ( is_wp_error( $result ) ) {
				return '';
			}
			$encrypted[ $key ] = $result;
		}

		return wp_json_encode( $encrypted );
	}

	/**
	 * Get the DB row ID for this provider.
	 *
	 * Lazily loads the provider record if the ID has not yet been resolved.
	 *
	 * @since 1.0.0
	 * @return int|null
	 */
	public function get_provider_id(): ?int {
		if ( null === $this->provider_id ) {
			$this->get_provider_record();
		}
		return $this->provider_id;
	}

	/**
	 * Ensure this provider's row exists in wp_sadanalytics_providers and return its id.
	 *
	 * Idempotent: creates the row on first call via connect(), and is a cheap id
	 * lookup thereafter. The row is what get_active_providers() reads, so a
	 * provider without one is registered in memory but invisible to sync.
	 *
	 * CONTRACT FOR EAGER-ROW CONNECTORS: connect() is called here with an
	 * EXPLICIT empty array. SadAnalytics_Provider_Stripe, this class's own abstract
	 * declaration and SadAnalytics_Provider_Interface all declare
	 * connect( array $credentials ) with NO default, so a provider that copies
	 * that signature and declares `eager_row => true` must still succeed with no
	 * credentials. A credential-requiring provider must not use an eager row.
	 *
	 * @since 1.2.33 Moved up from the providers that held byte-identical copies.
	 * @return int Provider row id, or 0 on failure.
	 */
	public function ensure_provider_row() {
		$id = (int) $this->get_provider_id();
		if ( $id > 0 ) {
			return $id;
		}
		$this->connect( array() );
		return (int) $this->get_provider_id();
	}

	/**
	 * Register any WordPress hooks this provider owns. No-op by default.
	 *
	 * Overridden by SadAnalytics_Provider_Stripe, whose run-scoped cache cleanup listener
	 * used to be registered by SadAnalytics_Core — the last place the bootstrap knew a
	 * provider's internals.
	 *
	 * @since 1.2.33
	 * @return void
	 */
	protected static function register_listeners() {
	}

	/**
	 * The single switch-on sequence for every provider.
	 *
	 * NO PROVIDER OVERRIDES THIS, not even PMPro. All variation lives in the
	 * connector descriptor ($eager_row) and in register_listeners(), so there is
	 * no per-provider sequence left to get wrong. That is the mechanism behind
	 * the recorded production failure where PMPro registered without its row and
	 * silently never synced.
	 *
	 * Order is load-bearing: the row is created BEFORE register(), matching the
	 * sequence the two hand-rolled switch-on copies used before this existed.
	 *
	 * A failed eager row (e.g. connect() hits a DB write error) is logged but
	 * does NOT stop registration: the provider still registers in memory, which
	 * is correct because boot_enabled_connectors() runs on every request, so
	 * the next request's ensure_provider_row() retries, and
	 * get_active_providers() already skips a provider with no row in the
	 * meantime. Without the log, that failure is invisible — the recorded
	 * production incident's exact end state (registered with no row) reached
	 * silently through a different door.
	 *
	 * @since 1.2.33
	 * @since 1.2.33 Log when the eager row fails instead of discarding the result.
	 * @param SadAnalytics_Provider_Manager $manager   Provider registry.
	 * @param bool                 $eager_row Create the provider row now rather than lazily.
	 * @return SadAnalytics_Provider_Base The constructed, registered provider.
	 */
	public static function boot( SadAnalytics_Provider_Manager $manager, $eager_row = false ) {
		$provider = new static();
		if ( $eager_row ) {
			$row_id = $provider->ensure_provider_row();
			if ( 0 === $row_id ) {
				sadanalytics_debug_log( sprintf( 'SadAnalytics_Provider_Base::boot(): eager ensure_provider_row() returned 0 for %s — provider is registered in memory with no row; retries on the next request.', static::class ) );
			}
		}
		$manager->register( $provider );
		static::register_listeners();
		return $provider;
	}

	/**
	 * Pre-populate the DB row ID for this provider.
	 *
	 * Called by SadAnalytics_Provider_Manager::get_active_providers() to hydrate the id
	 * from the same query that already SELECTs active providers, eliminating
	 * the lazy SELECT inside get_provider_id().
	 *
	 * @since 1.0.0
	 * @param int $provider_id Row id from wp_sadanalytics_providers.
	 * @return void
	 */
	public function set_provider_id( int $provider_id ): void {
		$this->provider_id = $provider_id > 0 ? $provider_id : null;
	}

	/**
	 * Stamp the last-sync timestamp and status on THIS provider’s row.
	 *
	 * The instance-side half of the pair: it knows its own id, and it busts the
	 * record it has cached. The write itself belongs to stamp_last_sync_row().
	 *
	 * ⚠ THE CACHE BUST IS WHY THIS PATH IS PREFERRED over stamping by id.
	 * Without it the next get_provider_record() on this instance returns the
	 * pre-stamp row, so anything reading the provider record later in the same
	 * request sees the previous sync.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 The UPDATE moved to stamp_last_sync_row(), and the one-line
	 *               protected update_last_sync() this used to delegate through
	 *               was folded in: it had exactly one caller -- this method --
	 *               and three subclasses none of which OVERRODE it, so the chain
	 *               was three names differing by a suffix for two lines of work.
	 * @param string $status 'success' | 'failed'.
	 * @return void
	 */
	public function stamp_last_sync( string $status ): void {
		if ( null === $this->provider_id ) {
			return;
		}

		self::stamp_last_sync_row( $this->provider_id, $status );

		$this->provider_record = null; // Bust cache.
	}

	/**
	 * Absolute path to the provider-specific onboarding connect partial.
	 *
	 * Concrete providers override this to return a real path, e.g.:
	 *   SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/onboarding/connect/stripe-key.php'
	 * The wizard's step-connect.php uses SadAnalytics_Provider_Manager::get_onboarding_partial()
	 * to resolve this. Return empty string when the provider has no onboarding UI.
	 *
	 * @since 1.0.0
	 * @return string Absolute file path, or empty string.
	 */
	public static function get_onboarding_partial(): string {
		return '';
	}

	/**
	 * Onboarding key-detection spec for the connect step.
	 *
	 * Lets the wizard detect a credential's environment (test/live), validate its
	 * format, and show a provider-specific error — all from provider-supplied
	 * data, keeping the shared onboarding JS provider-agnostic. Concrete providers
	 * override this. Shape:
	 *   array(
	 *     'pattern'           => (string) JS-compatible RegExp body for a valid key,
	 *     'modes'             => array( 'test' => string[] prefixes, 'live' => string[] prefixes ),
	 *     'invalidKeyMessage' => (string) translated error for a malformed key,
	 *   )
	 *
	 * @since 1.0.0
	 * @return array Empty array when the provider exposes no key spec.
	 */
	public static function get_onboarding_key_spec(): array {
		return array();
	}

	/**
	 * Default implementation — returns empty string.
	 * Concrete providers override this to return a real dashboard URL.
	 *
	 * @since 1.0.0
	 * @param string $provider_customer_id Provider-side customer ID.
	 * @return string
	 */
	public function get_customer_url( string $provider_customer_id ): string {
		return '';
	}

	/**
	 * Default product-label extraction — description-based with noise rejection.
	 *
	 * Subclasses should override to add provider-specific paths (e.g. Stripe's
	 * `metadata.sadanalytics_product`). This base implementation trims `$charge_data['description']`,
	 * rejects common auto-generated noise patterns, and applies the
	 * `sadanalytics_one_off_product_label` filter for plugin-level integration.
	 *
	 * @since 1.0.0
	 * @param array $charge_data Normalised charge data.
	 * @return string|null
	 */
	public function extract_product_label( array $charge_data ): ?string {
		$description = isset( $charge_data['description'] ) && is_string( $charge_data['description'] )
			? $charge_data['description']
			: '';

		$label = self::normalize_product_label( $description );

		/**
		 * Filter the extracted one-off product label.
		 *
		 * Lets integration plugins (e.g. MemberPress / LearnDash adapters) override
		 * the extracted label by inspecting their own metadata on the charge.
		 *
		 * @since 1.0.0
		 * @param string|null $label       The label resolved by provider extraction.
		 * @param array       $charge_data Raw charge data.
		 * @param string      $provider    Provider type (e.g. 'stripe').
		 */
		$label = apply_filters( 'sadanalytics_one_off_product_label', $label, $charge_data, $this->get_provider_type() );

		return ( is_string( $label ) && '' !== $label ) ? $label : null;
	}

	/**
	 * Trim, collapse whitespace, reject noise patterns, and truncate to 255 chars.
	 *
	 * Shared by extract_product_label() implementations across providers.
	 *
	 * @since 1.0.0
	 * @param string $raw Raw label candidate.
	 * @return string|null Cleaned label, or null when the input is empty / noise.
	 */
	protected static function normalize_product_label( string $raw ): ?string {
		$trimmed = trim( preg_replace( '/\s+/', ' ', $raw ) );
		if ( '' === $trimmed ) {
			return null;
		}

		// static:: so concrete providers can extend the pattern list via override.
		foreach ( static::get_noise_patterns() as $pattern ) {
			if ( preg_match( $pattern, $trimmed ) ) {
				return null;
			}
		}

		// Column width is VARCHAR(255) characters, not bytes -- MySQL counts
		// characters for VARCHAR(n), so a character-based cap here cannot
		// overflow the column. A byte-based cap either under-truncates a
		// multibyte label (bytes > chars) or cuts one in half, storing
		// invalid UTF-8. The provider's charge description / metadata label
		// is merchant-typed free text, so multibyte product names are
		// realistic.
		if ( mb_strlen( $trimmed, 'UTF-8' ) > 255 ) {
			$trimmed = mb_substr( $trimmed, 0, 255, 'UTF-8' );
		}

		return $trimmed;
	}
}
