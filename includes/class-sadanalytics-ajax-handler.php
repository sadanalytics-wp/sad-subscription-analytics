<?php
/**
 * AJAX request handler.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Ajax_Handler
 *
 * Registers and handles all wp_ajax_sadanalytics_* actions for the admin UI.
 * Every handler: verifies nonce → checks capability → sanitizes input → acts → responds.
 * The raw API key is never included in any response payload.
 */
class SadAnalytics_Ajax_Handler {

	/**
	 * Nonce action used by every wp_ajax_sadanalytics_* handler and the admin-side
	 * `wp_create_nonce()` / `wp_nonce_url()` calls. Single source of truth.
	 *
	 * @since 1.0.0
	 */
	const NONCE_ACTION = 'sadanalytics_admin_nonce';

	/**
	 * The Settings fields that hold one entry per line (the two list
	 * textareas). handle_save_settings() sanitizes each of their lines on its
	 * own rather than the whole value.
	 *
	 * @since 1.3.0
	 */
	const SETTINGS_LIST_KEYS = array( 'exempt_accounts', 'referral_sources' );

	// Public AJAX action slugs (the `sadanalytics_` part of `wp_ajax_sadanalytics_*`).
	const ACTION_TEST_CONNECTION     = 'sadanalytics_test_connection';
	const ACTION_CONNECT_PROVIDER    = 'sadanalytics_connect_provider';
	const ACTION_DISCONNECT_PROVIDER = 'sadanalytics_disconnect_provider';
	const ACTION_SAVE_SETTINGS       = 'sadanalytics_save_settings';
	const ACTION_START_SYNC          = 'sadanalytics_start_sync';
	const ACTION_SYNC_STATUS         = 'sadanalytics_sync_status';
	const ACTION_CANCEL_SYNC         = 'sadanalytics_cancel_sync';
	const ACTION_DISMISS_REVIEW      = 'sadanalytics_dismiss_review';

	// Phase 13 — Dashboard + Cohorts AJAX endpoints.
	const ACTION_GET_COHORT_TABLE         = 'sadanalytics_get_cohort_table';
	const ACTION_GET_CANCELLATION_REASONS = 'sadanalytics_get_cancellation_reasons';
	const ACTION_SAVE_USER_PREF           = 'sadanalytics_save_user_pref';

	// Phase 14 — customer drawer detail (the list endpoints were retired in the
	// Stage 1.5.1 report-framework retrofit; the report runtime replaced them).
	const ACTION_GET_CUSTOMER_DETAIL   = 'sadanalytics_get_customer_detail';

	/**
	 * Assign (or clear) a customer's referral source from the drawer. Manage-tier.
	 *
	 * @since 1.2.30
	 */
	const ACTION_SAVE_REFERRAL = 'sadanalytics_save_customer_referral';

	// Phase 15 — Detected subscription write-back.
	const ACTION_CONFIRM_DETECTED = 'sadanalytics_confirm_detected_subscription';
	const ACTION_MARK_AS_ONE_TIME = 'sadanalytics_mark_as_one_time';

	// Phase 17 — Onboarding wizard state write.
	const ACTION_ONBOARDING_UPDATE_STATE = 'sadanalytics_onboarding_update_state';

	/**
	 * Onboarding trial-roles step completion (save or skip).
	 *
	 * @since 1.2.28
	 */
	const ACTION_COMPLETE_TRIAL_ROLES_STEP = 'sadanalytics_complete_trial_roles_step';

	// Phase 18 — Email digest test send + preview.
	const ACTION_SEND_TEST_DIGEST = 'sadanalytics_send_test_digest';
	const ACTION_PREVIEW_DIGEST   = 'sadanalytics_preview_digest';

	// Stage 1.5.1 — generic report data endpoint. The report CSV export action
	// moved to the SadAnalytics Pro add-on (SadAnalytics_Report_Export) at Milestone 4b.
	const ACTION_REPORT_DATA = 'sadanalytics_report_data';

	// Stage 1.5.1 — three-tier dashboard flow band endpoints (cached aggregates).
	const ACTION_GET_FLOW     = 'sadanalytics_get_flow';
	const ACTION_GET_CHURN    = 'sadanalytics_get_churn';
	const ACTION_GET_UPCOMING = 'sadanalytics_get_upcoming';

	// First-sync results panel (tracker 1A.23, spec section 13 surface 1):
	// read-tier findings fragment + a persistent per-user dismiss (view-tier).
	const ACTION_GET_FIRST_SYNC_GAPS     = 'sadanalytics_get_first_sync_gaps';
	const ACTION_DISMISS_FIRST_SYNC_PANEL = 'sadanalytics_dismiss_first_sync_panel';

	// Stage 2.4 — Diagnostics: clear the grouped error store.
	const ACTION_CLEAR_ERRORS = 'sadanalytics_clear_errors';

	// Connector — enable/disable toggle + dry-run preview (any registered connector).
	const ACTION_CONNECTOR_TOGGLE  = 'sadanalytics_connector_toggle';
	const ACTION_CONNECTOR_PREVIEW = 'sadanalytics_connector_preview';

	// Self-healing sync — browser-driven advance tick.
	const ACTION_SYNC_ADVANCE = 'sadanalytics_sync_advance';

	/**
	 * Dashboard hero "Compare to" delta/sparkline fragment (comparable periods).
	 * Read-tier AJAX action; handled by handle_get_hero_compare().
	 *
	 * @since 1.2.24
	 */
	const ACTION_GET_HERO_COMPARE = 'sadanalytics_get_hero_compare';

	/**
	 * Save (or clear, via 0) the monthly recurring-revenue target. Shared by
	 * the hero "set a target" modal and (Task 18) the onboarding step, which
	 * distinguish themselves via an `onboarding` POST flag routed to
	 * SadAnalytics_Onboarding_Wizard::persist_target_mrr_onboarding(). One endpoint,
	 * no drift between the two writers.
	 *
	 * @since 1.2.30
	 */
	const ACTION_SAVE_TARGET_MRR = 'sadanalytics_save_target_mrr';

	/**
	 * Default page size for the Phase 14 list endpoints. Hard-coded at 25 per
	 * the Phase 14 pagination decision; not user-configurable in v1.0.
	 *
	 * @since 1.0.0
	 */
	const LIST_PAGE_SIZE = 25;

	/**
	 * Machine-readable error code: the requested row does not exist.
	 *
	 * Named, unlike this class's other send_error() codes, which are
	 * still raw literals, because handle_confirm_detected_subscription()
	 * BRANCHES on this value to choose between HTTP 404 and 400. A mistyped
	 * literal there silently downgrades the status. Reusable by any handler with
	 * the same meaning; it is not scoped to one helper.
	 *
	 * @since 1.2.33
	 */
	const ERROR_NOT_FOUND = 'not_found';

	/**
	 * Machine-readable error code: the row exists but is not a detected pattern.
	 *
	 * @since 1.2.33
	 */
	const ERROR_NOT_DETECTED = 'not_detected';

	/**
	 * AJAX action slug => handler method name. Single source for init() and the
	 * dispatch() try/catch chokepoint (Stage 2.3).
	 *
	 * @since 1.1.0
	 * @return array<string,string>
	 */
	private static function action_map(): array {
		static $map = null;
		if ( null === $map ) {
			$map = array(
				// To add an endpoint: (1) declare a const ACTION_* above; (2) add a row here.
				self::ACTION_TEST_CONNECTION          => 'handle_test_connection',
				self::ACTION_CONNECT_PROVIDER         => 'handle_connect_provider',
				self::ACTION_DISCONNECT_PROVIDER      => 'handle_disconnect_provider',
				self::ACTION_SAVE_SETTINGS            => 'handle_save_settings',
				self::ACTION_START_SYNC               => 'handle_start_sync',
				self::ACTION_SYNC_STATUS              => 'handle_sync_status',
				self::ACTION_CANCEL_SYNC              => 'handle_cancel_sync',
				self::ACTION_DISMISS_REVIEW           => 'handle_dismiss_review',
				// Phase 13 — Dashboard + Cohorts AJAX endpoints.
				self::ACTION_GET_COHORT_TABLE         => 'handle_get_cohort_table',
				self::ACTION_GET_CANCELLATION_REASONS => 'handle_get_cancellation_reasons',
				self::ACTION_SAVE_USER_PREF           => 'handle_save_user_pref',
				// Phase 14 — customer drawer detail.
				self::ACTION_GET_CUSTOMER_DETAIL      => 'handle_get_customer_detail',
				// Referral source — assign/clear from the customer drawer (manage-tier).
				self::ACTION_SAVE_REFERRAL            => 'handle_save_customer_referral',
				// Phase 15 — Detected subscription write-back.
				self::ACTION_CONFIRM_DETECTED         => 'handle_confirm_detected_subscription',
				self::ACTION_MARK_AS_ONE_TIME         => 'handle_mark_as_one_time',
				// Phase 17 — Onboarding wizard state write.
				self::ACTION_ONBOARDING_UPDATE_STATE  => 'handle_onboarding_update_state',
				// Onboarding trial-roles step completion.
				self::ACTION_COMPLETE_TRIAL_ROLES_STEP => 'handle_complete_trial_roles_step',
				// Phase 18 — Email digest.
				self::ACTION_SEND_TEST_DIGEST         => 'handle_send_test_digest',
				self::ACTION_PREVIEW_DIGEST           => 'handle_preview_digest',
				// Stage 1.5.1 — generic report data endpoint.
				self::ACTION_REPORT_DATA              => 'handle_report_data',
				// Stage 1.5.1 — dashboard flow band endpoints.
				self::ACTION_GET_FLOW                 => 'handle_get_flow',
				self::ACTION_GET_CHURN                => 'handle_get_churn',
				self::ACTION_GET_UPCOMING             => 'handle_get_upcoming',
				// First-sync results panel — findings fragment + persistent dismiss.
				self::ACTION_GET_FIRST_SYNC_GAPS      => 'handle_get_first_sync_gaps',
				self::ACTION_DISMISS_FIRST_SYNC_PANEL => 'handle_dismiss_first_sync_panel',
				// Comparable periods — hero "Compare to" delta/sparkline fragment.
				self::ACTION_GET_HERO_COMPARE         => 'handle_get_hero_compare',
				// Target MRR — hero modal save (+ Task 18's onboarding delegation).
				self::ACTION_SAVE_TARGET_MRR          => 'handle_save_target_mrr',
				// Stage 2.4 — Diagnostics: clear the grouped error store.
				self::ACTION_CLEAR_ERRORS             => 'handle_clear_errors',
				// Connector — toggle + preview (any registered connector).
				self::ACTION_CONNECTOR_TOGGLE         => 'handle_connector_toggle',
				self::ACTION_CONNECTOR_PREVIEW        => 'handle_connector_preview',
				// Self-healing sync — browser advance tick.
				self::ACTION_SYNC_ADVANCE             => 'handle_sync_advance',
			);
		}
		return $map;
	}

	/**
	 * Register all AJAX action hooks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function init(): void {
		foreach ( array_keys( self::action_map() ) as $action ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, 'dispatch' ) );
		}

		// The report CSV export route used to register here on admin_init. It
		// moved to the SadAnalytics Pro add-on (SadAnalytics_Report_Export::init()) at Milestone 4b,
		// so the free core no longer registers any CSV export endpoint.
	}

	/**
	 * Single AJAX chokepoint (Stage 2.3). Resolves the handler from the fired
	 * action, runs it inside a try/catch(\Throwable) so a bug in any handler is
	 * captured and the site stays up. A handler that already sent its JSON and
	 * exited never reaches the catch; one that throws mid-flight gets a safe
	 * generic 500 JSON error (when headers are not already sent).
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public static function dispatch(): void {
		$action = (string) current_action(); // e.g. 'wp_ajax_sadanalytics_save_settings'.
		$slug   = ( 0 === strpos( $action, 'wp_ajax_' ) ) ? substr( $action, strlen( 'wp_ajax_' ) ) : $action;
		$map    = self::action_map();
		if ( ! isset( $map[ $slug ] ) ) {
			return;
		}
		try {
			call_user_func( array( __CLASS__, $map[ $slug ] ) );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
				SadAnalytics_Error_Handler::capture( $e, array( 'context' => 'ajax', 'action' => $slug ) );
			}
			// Drain any ob_start() buffer a handler left open before throwing, so the
			// stale partial output cannot trail the JSON error response and corrupt it.
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
			if ( ! headers_sent() ) {
				self::send_error( 'sadanalytics_internal_error', __( 'Something went wrong. The error has been logged.', 'sad-subscription-analytics' ), 500 );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Handlers
	// -------------------------------------------------------------------------

	/**
	 * Test a provider API key without saving anything.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_test_connection(): void {
		self::verify_request();
		$api_key  = self::post( 'api_key', 'sanitize_text_field' );
		$mode     = self::post( 'mode', 'sanitize_key', 'test' );
		$provider = self::resolve_provider_from_request();
		if ( ! $provider ) {
			return; // resolve_provider_from_request() already sent the error.
		}

		if ( '' === $api_key ) {
			// No key supplied: re-test the stored credentials so an admin can
			// verify a previously saved key still works (e.g. after revocation).
			$stored = $provider->get_credentials();
			if ( is_wp_error( $stored ) ) {
				self::send_error( $stored->get_error_code(), $stored->get_error_message(), 400 );
				return;
			}
			if ( empty( $stored['api_key'] ) ) {
				self::send_error( 'missing_key', __( 'API key is required.', 'sad-subscription-analytics' ), 400 );
				return;
			}
			$provider->set_credentials( $stored );
		} else {
			$provider->set_credentials( array( 'api_key' => $api_key, 'mode' => $mode ) );
		}

		$result = $provider->test_connection();

		/**
		 * Fires after a provider API connection test completes, regardless of outcome.
		 *
		 * @since 1.0.0
		 * @since 1.2.33 Payload reshaped from ( string, true|WP_Error ) to an assoc
		 *                array. The second value was documented as `bool` before
		 *                1.2.33 and never was one: test_connection()'s contract is
		 *                `true|WP_Error`, as declared on SadAnalytics_Provider_Interface, and the
		 *                is_wp_error() branch three lines below this emit relies on
		 *                that. Listeners must handle a WP_Error, not `false`.
		 * @param array $payload {
		 *     @type string         $provider_type Provider type identifier, e.g. 'stripe'.
		 *     @type true|WP_Error  $result        True if the API accepted the credentials,
		 *                                         WP_Error describing the failure otherwise.
		 * }
		 */
		do_action( 'sadanalytics_connection_tested', array(
			'provider_type' => $provider->get_provider_type(),
			'result'        => $result,
		) );

		if ( is_wp_error( $result ) ) {
			self::send_error( $result->get_error_code(), $result->get_error_message(), 400 );
			return;
		}
		if ( $result ) {
			wp_send_json_success( array( 'message' => __( 'Connection successful.', 'sad-subscription-analytics' ) ) );
			return;
		}
		self::send_error( 'connection_failed', __( 'Connection failed. Please check your API key.', 'sad-subscription-analytics' ), 400 );
	}

	/**
	 * Validate API key and save encrypted credentials to the database.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_connect_provider(): void {
		self::verify_request();

		if ( ! SadAnalytics_Encryption::is_secure() ) {
			self::send_error(
				'insecure_encryption',
				__( 'Cannot save credentials: WordPress security keys are not properly configured. Please define AUTH_KEY and SECURE_AUTH_KEY in wp-config.php.', 'sad-subscription-analytics' ),
				500
			);
			return;
		}

		$api_key  = self::post( 'api_key', 'sanitize_text_field' );
		$mode     = self::post( 'mode', 'sanitize_key', 'test' );
		$provider = self::resolve_provider_from_request();
		if ( ! $provider ) {
			return;
		}
		if ( '' === $api_key ) {
			self::send_error( 'missing_key', __( 'API key is required.', 'sad-subscription-analytics' ), 400 );
			return;
		}

		$connect_result = $provider->connect( array( 'api_key' => $api_key, 'mode' => $mode ) );

		if ( is_wp_error( $connect_result ) ) {
			self::send_error( $connect_result->get_error_code(), $connect_result->get_error_message(), 400 );
			return;
		}
		if ( true === $connect_result ) {
			wp_cache_delete( SadAnalytics_Core::CACHE_KEY_IS_CONFIGURED, SadAnalytics_Core::CACHE_GROUP );
			delete_option( SadAnalytics_Core::OPTION_PROVIDER_RECONNECT_REQUIRED );

			/**
			 * Fires after a provider is successfully connected and credentials saved to the DB.
			 *
			 * @since 1.0.0
			 * @since 1.2.33 Payload reshaped from ( string, string ) to an assoc array.
			 * @param array $payload {
			 *     @type string $provider_type Provider type identifier, e.g. 'stripe'.
			 *     @type string $mode          Connection mode: 'test' or 'live'.
			 * }
			 */
			do_action( 'sadanalytics_provider_connected', array(
				'provider_type' => $provider->get_provider_type(),
				'mode'          => $mode,
			) );

			wp_send_json_success( array(
				'message'    => __( 'Provider connected successfully.', 'sad-subscription-analytics' ),
				'mode'       => $mode,
				'masked_key' => self::mask_api_key( $api_key ),
			) );
			return;
		}
		self::send_error( 'connect_failed', __( 'Failed to connect. Please verify your API key and try again.', 'sad-subscription-analytics' ), 400 );
	}

	/**
	 * Clear stored credentials and mark the provider inactive.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_disconnect_provider(): void {
		self::verify_request();
		$provider = self::resolve_provider_from_request();
		if ( ! $provider ) {
			return;
		}

		$result = $provider->disconnect();

		if ( is_wp_error( $result ) ) {
			self::send_error( $result->get_error_code(), $result->get_error_message(), 500 );
			return;
		}
		if ( true === $result ) {
			wp_cache_delete( SadAnalytics_Core::CACHE_KEY_IS_CONFIGURED, SadAnalytics_Core::CACHE_GROUP );
			delete_option( SadAnalytics_Core::OPTION_PROVIDER_RECONNECT_REQUIRED );

			/**
			 * Fires after a provider is disconnected and credentials cleared from the DB.
			 *
			 * @since 1.0.0
			 * @since 1.2.33 Payload reshaped from a bare string to an assoc array.
			 * @param array $payload {
			 *     @type string $provider_type Provider type identifier, e.g. 'stripe'.
			 * }
			 */
			do_action( 'sadanalytics_provider_disconnected', array(
				'provider_type' => $provider->get_provider_type(),
			) );

			wp_send_json_success( array( 'message' => __( 'Provider disconnected.', 'sad-subscription-analytics' ) ) );
			return;
		}
		self::send_error( 'disconnect_failed', __( 'Failed to disconnect provider.', 'sad-subscription-analytics' ), 500 );
	}

	/**
	 * Sanitize and persist general plugin settings.
	 *
	 * NOTE: `referral_sources` and `exempt_accounts` are handled separately
	 * below and do NOT go into the `$settings` array / `sadanalytics_settings` option --
	 * each persists its own option (SadAnalytics_Referral_Source::OPTION =
	 * 'sadanalytics_referral_sources' via SadAnalytics_Referral_Source::set_list();
	 * SadAnalytics_Exempt_Accounts::OPTION = 'sadanalytics_exempt_accounts' via
	 * SadAnalytics_Exempt_Accounts::set_list()). Do not fold either into the settings
	 * merge.
	 *
	 * DELIBERATE ORDERING (1.2.38): `$settings`, `referral_sources` and the
	 * exempt-accounts LIST are all persisted before
	 * SadAnalytics_Exempt_Accounts::purge() is attempted. If purge() itself fails, the
	 * save has still happened -- only the removal has not -- so the error
	 * response says so explicitly instead of reading as a failed save, and a
	 * plain re-save retries the removal (set_list() is idempotent on
	 * already-sanitised input) without asking the admin to re-type anything.
	 *
	 * ⚠⚠ AND THE THREE POST-SAVE SIDE EFFECTS RUN BEFORE THE EXEMPT BLOCK, NOT
	 * AFTER IT -- the sync-frequency reschedule, the digest reschedule, and
	 * `sadanalytics_settings_saved`. All three depend only on `$settings`, and the
	 * exempt block has two early returns; with the block above them, a purge
	 * failure on a save that also changed the sync frequency stored the new
	 * frequency while leaving WP-Cron on the old schedule. That desync was
	 * PERMANENT, not self-healing: `$old_frequency` is read back out of the
	 * stored settings, so the next save saw old equal to new and never
	 * rescheduled. Do not move them back below.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_save_settings(): void {
		self::verify_request();

		// Sanitized as it is read: every value with sanitize_text_field(), and the
		// two list textareas (SETTINGS_LIST_KEYS) split into an array of lines
		// FIRST, each line sanitized on its own. One pass over a whole list would
		// read a "<" followed by text on one line and a ">" on a later one as a
		// single tag and delete every line between them. Every field is still
		// validated, whitelisted, cast or sanitized again below.
		$raw = ( isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request()
			? map_deep( wp_unslash( $_POST['settings'] ), 'sanitize_text_field' ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request() above
			: array();
		foreach ( self::SETTINGS_LIST_KEYS as $list_key ) {
			unset( $raw[ $list_key ] ); // map_deep() joined its lines; rebuilt below, or absent.
			if ( isset( $_POST['settings'][ $list_key ] ) && is_string( $_POST['settings'][ $list_key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request() above
				$raw[ $list_key ] = array_map( 'sanitize_text_field', (array) preg_split( '/\r\n|\r|\n/', wp_unslash( $_POST['settings'][ $list_key ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verify_request() above; split into lines, then every line sanitize_text_field()'d in this same expression.
			}
		}

		// Exempted accounts (1.2.38): its OWN option, validated BEFORE anything
		// is stored, because one bad line rejects the whole save (see
		// SadAnalytics_Exempt_Accounts::sanitize_list()).
		$exempt_clean = null;
		if ( isset( $raw['exempt_accounts'] ) ) {
			$exempt_clean = SadAnalytics_Exempt_Accounts::sanitize_list( $raw['exempt_accounts'] );
			if ( is_wp_error( $exempt_clean ) ) {
				self::send_error( $exempt_clean->get_error_code(), $exempt_clean->get_error_message(), 400 );
				return;
			}
		}

		$allowed_limits = array_keys( SadAnalytics_Sync_Settings::historical_months_options() );
		$allowed_hours  = range( 0, 23 );
		$allowed_days       = range( 1, 7 ); // 1 = Monday, 7 = Sunday.

		$sync_frequency = sanitize_key( isset( $raw['sync_frequency'] ) ? $raw['sync_frequency'] : 'daily' );
		if ( ! array_key_exists( $sync_frequency, SadAnalytics_Core::allowed_sync_frequencies() ) ) {
			$sync_frequency = 'daily';
		}

		$historical_sync_months = (int) ( isset( $raw['historical_sync_months'] ) ? $raw['historical_sync_months'] : SadAnalytics_Sync_Settings::DEFAULT_HISTORICAL_MONTHS );
		if ( ! in_array( $historical_sync_months, $allowed_limits, true ) ) {
			$historical_sync_months = SadAnalytics_Sync_Settings::DEFAULT_HISTORICAL_MONTHS;
		}

		$digest_day = (int) ( isset( $raw['digest_day'] ) ? $raw['digest_day'] : 1 );
		if ( ! in_array( $digest_day, $allowed_days, true ) ) {
			$digest_day = 1;
		}

		$digest_hour = (int) ( isset( $raw['digest_hour'] ) ? $raw['digest_hour'] : 8 );
		if ( ! in_array( $digest_hour, $allowed_hours, true ) ) {
			$digest_hour = 8;
		}

		// Trial roles (multi-select since 1.1.0): keep only eligible role slugs.
		$submitted_trial_roles = ( isset( $raw['trial_roles'] ) && is_array( $raw['trial_roles'] ) ) ? $raw['trial_roles'] : array();
		$trial_roles           = sadanalytics_sanitize_trial_roles( $submitted_trial_roles );

		$existing_settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		if ( ! is_array( $existing_settings ) ) {
			$existing_settings = array();
		}
		$old_settings  = $existing_settings; // Snapshot before merge for reschedule diff.
		$old_frequency = isset( $existing_settings['sync_frequency'] ) ? $existing_settings['sync_frequency'] : 'daily';

		$exchange_key = self::prepare_exchange_key(
			isset( $raw['freecurrencyapi_key'] ) ? $raw['freecurrencyapi_key'] : '',
			isset( $existing_settings['freecurrencyapi_key'] ) ? $existing_settings['freecurrencyapi_key'] : ''
		);

		if ( is_wp_error( $exchange_key ) ) {
			self::send_error(
				$exchange_key->get_error_code(),
				__( 'Your settings could not be saved because the exchange-rate API key could not be encrypted. Please define AUTH_KEY and SECURE_AUTH_KEY in wp-config.php.', 'sad-subscription-analytics' ),
				500
			);
			return;
		}

		$digest_email = implode( ', ', SadAnalytics_Email_Digest::compute_recipients(
			isset( $raw['digest_recipient'] ) ? (string) $raw['digest_recipient'] : ''
		) );

		// Presence-gated merge: only overwrite a key the POST actually included.
		// The Settings page submits every field (booleans sent explicitly as
		// true/false), so its save is unchanged. Partial callers (the onboarding
		// sync step sends only historical_sync_months) no longer reset unrelated
		// settings to their defaults.
		$settings = $existing_settings;

		if ( isset( $raw['sync_frequency'] ) ) {
			$settings['sync_frequency'] = $sync_frequency;
		}
		if ( isset( $raw['historical_sync_months'] ) ) {
			$settings['historical_sync_months'] = $historical_sync_months;
		}
		if ( isset( $raw['pattern_detection_enabled'] ) ) {
			$settings['pattern_detection_enabled'] = rest_sanitize_boolean( $raw['pattern_detection_enabled'] );
		}
		if ( isset( $raw['digest_enabled'] ) ) {
			$settings['digest_enabled'] = rest_sanitize_boolean( $raw['digest_enabled'] );
		}
		if ( isset( $raw['digest_recipient'] ) ) {
			$settings['digest_recipient'] = $digest_email;
		}
		if ( isset( $raw['digest_day'] ) ) {
			$settings['digest_day'] = $digest_day;
		}
		if ( isset( $raw['digest_hour'] ) ) {
			$settings['digest_hour'] = $digest_hour;
		}
		if ( isset( $raw['debug_mode'] ) ) {
			$settings['debug_mode'] = rest_sanitize_boolean( $raw['debug_mode'] );
		}
		if ( isset( $raw[ SadAnalytics_Sentry_Reporter::SETTING_KEY ] ) ) {
			$settings[ SadAnalytics_Sentry_Reporter::SETTING_KEY ] = rest_sanitize_boolean( $raw[ SadAnalytics_Sentry_Reporter::SETTING_KEY ] );
		}
		if ( isset( $raw['delete_data_on_uninstall'] ) ) {
			$settings['delete_data_on_uninstall'] = (bool) rest_sanitize_boolean( $raw['delete_data_on_uninstall'] );
		}
		if ( isset( $raw['freecurrencyapi_key'] ) ) {
			$settings['freecurrencyapi_key'] = $exchange_key;
		}
		// The target arrives in MAJOR units, like every other amount a user types,
		// and is converted with the site's majority currency. A malformed value
		// is REJECTED rather than folded to 0: 0 means "clear the target", so
		// folding would delete the setting the caller was trying to correct.
		if ( isset( $raw['target_mrr'] ) ) {
			$target_cents = sadanalytics_amount_to_cents( sanitize_text_field( $raw['target_mrr'] ), sadanalytics_get_majority_currency() );
			if ( null === $target_cents ) {
				self::send_invalid_amount_error();
				return;
			}
			$settings = sadanalytics_apply_target_mrr_to_settings( $settings, $target_cents );
		}
		// Gated on a hidden marker the General tab always submits, so deselecting
		// every chip persists as an empty array (absent checkboxes would otherwise
		// leave the old selection in place under the presence-gated merge).
		if ( isset( $raw['trial_roles_submitted'] ) ) {
			// Sets trial_roles + keeps the legacy trial_role key in sync.
			$settings = sadanalytics_apply_trial_roles_to_settings( $settings, $trial_roles );
		}

		/**
		 * Filters the sanitized settings array immediately before it is saved to the database.
		 *
		 * @param array $settings Sanitized settings map ready to be persisted.
		 */
		$settings = apply_filters( 'sadanalytics_save_settings_data', $settings );

		update_option( SadAnalytics_Core::OPTION_SETTINGS, $settings );

		// referral_sources is its OWN option (SadAnalytics_Referral_Source::OPTION), never
		// part of $settings/sadanalytics_settings -- see the docblock above. One entry per
		// line from the textarea (read as an array of lines above); set_list()
		// sanitizes/dedupes/caps the result.
		if ( isset( $raw['referral_sources'] ) ) {
			SadAnalytics_Referral_Source::set_list( $raw['referral_sources'] );
		}

		// ⚠⚠ THESE THREE RUN BEFORE THE EXEMPT BLOCK BELOW, AND THE ORDER IS
		// LOAD-BEARING, NOT COSMETIC. Adjudicated once, on this method's
		// docblock -- read it there. Pinned by
		// Test_Exempt_Accounts_Save_DB::test_a_purge_failure_still_applies_the_rest_of_the_save().
		$new_frequency = isset( $settings['sync_frequency'] ) ? $settings['sync_frequency'] : 'daily';
		if ( $new_frequency !== $old_frequency ) {
			SadAnalytics_Core::reschedule_daily_sync( $new_frequency );
		}

		SadAnalytics_Email_Digest::reschedule_if_changed( $old_settings, $settings );

		/**
		 * Fires after plugin settings are successfully saved to the database.
		 *
		 * @param array $settings The saved settings map.
		 */
		do_action( 'sadanalytics_settings_saved', $settings );

		// exempt_accounts is its OWN option too (see the docblock above).
		// $exempt_clean was already validated before anything was stored; store
		// it now, purge at once, and recalc/bump the cache only when something
		// was actually removed.
		$exempt_removed = null;
		if ( null !== $exempt_clean ) {
			// set_list()'s array|WP_Error return is checked even though
			// $exempt_clean already passed sanitize_list() once above and
			// re-sanitising clean input is a no-op today -- left unchecked it
			// is a trap for the day sanitize_list() grows a non-idempotent
			// rule, sitting one line above a call whose error IS checked.
			$exempt_stored = SadAnalytics_Exempt_Accounts::set_list( $exempt_clean );
			if ( is_wp_error( $exempt_stored ) ) {
				self::send_error(
					$exempt_stored->get_error_code(),
					sprintf(
						/* translators: %s: the underlying error while storing the exempted-accounts list, ended with a full stop */
						__( 'Settings saved, but storing the exempted-accounts list failed: %s Save again to retry.', 'sad-subscription-analytics' ),
						self::end_sentence( $exempt_stored->get_error_message() )
					),
					500
				);
				return;
			}
			$exempt_removed = SadAnalytics_Exempt_Accounts::purge( 0 );
			if ( is_wp_error( $exempt_removed ) ) {
				// See the DELIBERATE ORDERING note on this method's docblock:
				// $settings, referral_sources and the exempt list itself are
				// all already committed by this point, so a bare error here
				// would misread as "the save failed" -- it did not. Say so.
				self::send_error(
					$exempt_removed->get_error_code(),
					sprintf(
						/* translators: %s: the underlying error while removing the exempted accounts, ended with a full stop */
						__( 'Settings saved, but removing the exempted accounts failed: %s Save again to retry the removal.', 'sad-subscription-analytics' ),
						self::end_sentence( $exempt_removed->get_error_message() )
					),
					500
				);
				return;
			}
		}

		// A new exchange-rate key on a multi-currency site (1.3.0): fetch rates
		// now, so a rejected key is reported while the owner is on the page, and
		// recalculate so the figures convert at once rather than after a sync.
		$rates = self::refresh_rates_for_new_key( $old_settings, $settings );

		// One recalc per active provider when the purge or the new rates moved
		// the figures.
		if ( $exempt_removed > 0 || true === $rates ) {
			foreach ( self::active_provider_ids() as $recalc_pid ) {
				SadAnalytics_Recalc::enqueue_recalc( $recalc_pid );
			}
			SadAnalytics_Report_Cache::bump_version();
		}

		$response = array( 'message' => __( 'Settings saved.', 'sad-subscription-analytics' ) );
		if ( null !== $exempt_removed ) {
			$response['exempt_removed'] = (int) $exempt_removed;
			if ( $exempt_removed > 0 ) {
				$response['message'] = sprintf(
					/* translators: %s: number of accounts removed */
					_n( 'Settings saved. %s exempted account removed.', 'Settings saved. %s exempted accounts removed.', $exempt_removed, 'sad-subscription-analytics' ),
					number_format_i18n( $exempt_removed )
				);
			}
		}
		if ( true === $rates ) {
			$response['message'] .= ' ' . __( 'Exchange rates updated; your figures are being recalculated.', 'sad-subscription-analytics' );
		} elseif ( is_wp_error( $rates ) ) {
			$response['message'] .= ' ' . sprintf(
				/* translators: %s: why the exchange rates could not be fetched, ended with a full stop */
				__( 'Exchange rates could not be fetched: %s', 'sad-subscription-analytics' ),
				self::end_sentence( $rates->get_error_message() )
			);
			$response['rates_failed'] = true;
		}
		wp_send_json_success( $response );
	}

	/**
	 * Trigger a full sync for all active providers.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_start_sync(): void {
		self::verify_request();
		if ( ! sadanalytics()->sync_manager ) {
			self::send_error( 'sync_unavailable', __( 'Sync engine unavailable. Please install Action Scheduler.', 'sad-subscription-analytics' ), 503 );
			return;
		}

		$job_ids = sadanalytics()->sync_manager->start_full_sync();
		if ( empty( $job_ids ) ) {
			// start_full_sync() skips each provider whose start_sync() refuses.
			// An active provider that still has an active job refused because
			// a sync is already running (a stale job would have been replaced
			// and returned a job id), which "no active providers" misstates.
			if ( self::an_active_provider_is_syncing() ) {
				self::send_error( 'sadanalytics_sync_already_running', __( 'A sync is already running.', 'sad-subscription-analytics' ), 409 );
				return;
			}
			self::send_error( 'no_active_providers', __( 'No active providers found. Please connect a provider first.', 'sad-subscription-analytics' ), 400 );
			return;
		}

		wp_send_json_success( array( 'job_ids' => $job_ids ) );
	}

	/**
	 * Whether any active provider has a sync job in progress.
	 *
	 * Called only when handle_start_sync() got no job ids, to tell a sync
	 * already running from no active providers.
	 *
	 * @since 1.3.0
	 * @return bool
	 */
	private static function an_active_provider_is_syncing(): bool {
		$active = sadanalytics()->provider_manager ? sadanalytics()->provider_manager->get_active_providers() : array();
		if ( is_wp_error( $active ) || empty( $active ) ) {
			return false;
		}
		foreach ( $active as $provider ) {
			if ( $provider instanceof SadAnalytics_Provider_Base && null !== SadAnalytics_Sync_Job::find_active_state_for_provider( (int) $provider->get_provider_id() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Cancel a running or pending sync job.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_cancel_sync(): void {
		self::verify_request();
		if ( ! sadanalytics()->sync_manager ) {
			self::send_error( 'sync_unavailable', __( 'Sync engine unavailable. Please install Action Scheduler.', 'sad-subscription-analytics' ), 503 );
			return;
		}

		$job_id = self::post_int( 'job_id' );
		if ( $job_id <= 0 ) {
			self::send_error( 'invalid_job_id', __( 'Invalid job ID.', 'sad-subscription-analytics' ), 400 );
			return;
		}

		$cancelled = sadanalytics()->sync_manager->cancel_run( $job_id );

		if ( $cancelled > 0 ) {
			wp_send_json_success( array( 'message' => __( 'Sync cancelled.', 'sad-subscription-analytics' ) ) );
			return;
		}
		self::send_error( 'cancel_failed', __( 'Failed to cancel sync job.', 'sad-subscription-analytics' ), 500 );
	}

	/**
	 * Return the current status of a sync job for UI polling.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_sync_status(): void {
		self::verify_view_request();
		if ( ! sadanalytics()->sync_manager ) {
			self::send_error( 'sync_unavailable', __( 'Sync engine unavailable. Please install Action Scheduler.', 'sad-subscription-analytics' ), 503 );
			return;
		}

		// A specific job id (the Settings poller) resolves to that job's run; with no
		// job id (onboarding modal, header pill) aggregate the CURRENT sync across the
		// latest job of every provider, which stays correct when a sync splits across
		// runs (e.g. the immediate daily cron restarting a fast provider mid-sync while
		// a slow provider is still in the onboarding run). get_current_sync_status()
		// returns an 'idle' shape when no job exists yet.
		//
		// A NEGATIVE job_id must be rejected, not silently treated the same as
		// "absent" -- post_int()'s ordinary fold would resolve it to 0, which
		// here means "use the current sync", a different valid outcome than
		// the caller's malformed input deserves.
		if ( self::reject_negative_post_int( 'job_id', 'invalid_job_id', __( 'Invalid job ID.', 'sad-subscription-analytics' ) ) ) {
			return;
		}
		$job_id = self::post_int( 'job_id' );
		if ( $job_id > 0 ) {
			$status = sadanalytics()->sync_manager->get_run_status( $job_id );
		} else {
			$status = sadanalytics()->sync_manager->get_current_sync_status();
		}
		$items_processed = (int) ( isset( $status['items_processed'] ) ? $status['items_processed'] : 0 );
		$error           = isset( $status['error_message'] ) ? sanitize_text_field( (string) $status['error_message'] ) : null;

		wp_send_json_success( array(
			'status'           => $status['status'],
			'overall_progress' => isset( $status['overall_progress'] ) ? $status['overall_progress'] : 0,
			'is_complete'      => isset( $status['is_complete'] ) ? $status['is_complete'] : false,
			'items_processed'  => $items_processed,
			'items_failed'     => (int) ( isset( $status['items_failed'] ) ? $status['items_failed'] : 0 ),
			'error_message'    => $error,
			'message'          => self::status_message( $status['status'], $items_processed, (string) $error ),
			// Lets the poller keep sadanalyticsSettings.activeJobId aligned with the
			// server's authoritative current job, so Cancel never targets a run
			// that already finished while a newer one started underneath it.
			'job_id'           => (int) ( isset( $status['job_id'] ) ? $status['job_id'] : 0 ),
		) );
	}

	/**
	 * AJAX handler: dismiss the review notice.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_dismiss_review(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! SadAnalytics_Access::current_user_can_manage() ) {
			wp_send_json_error( array(), 403 );
			return;
		}
		update_option( SadAnalytics_Admin::OPTION_REVIEW_DISMISSED, 1 );
		wp_send_json_success();
	}

	/**
	 * Clear the grouped error store (Stage 2.4 Diagnostics tab).
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public static function handle_clear_errors(): void {
		self::verify_request();
		$deleted = class_exists( 'SadAnalytics_Error_Store' ) ? SadAnalytics_Error_Store::clear_all() : 0;
		wp_send_json_success( array(
			'deleted' => (int) $deleted,
			'message' => __( 'Diagnostics cleared.', 'sad-subscription-analytics' ),
		) );
	}

	/**
	 * Cohort retention table — last 12 cohort months × (M1, M3, M6, M12).
	 *
	 * Reads wp_sadanalytics_cohorts and pivots to per-cohort-month shape the JS
	 * heatmap renderer expects. Single query.
	 *
	 * Phase 13 M5.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_get_cohort_table(): void {
		self::verify_view_request();

		// Combined across all active providers (pooled per cohort month), not a
		// single "primary" provider. SadAnalytics_Metrics_Reader::combine_cohort_rows()
		// produces the same { cohort_month, started, m1, m3, m6, m12 } shape the
		// heatmap renderer + best/worst callouts consume.
		$matrix = ( new SadAnalytics_Metrics_Reader() )->get_combined_cohort_matrix();

		// Phase 3b (Task 19) — "N new member(s) started" needs a real _n()
		// plural decision, which can only be correct once the actual per-cohort
		// count is known. That is here, not at wp_localize_script time (page
		// load, before this request exists), so the finished sentence ships
		// with the row instead of a raw count for JS to guess a plural from.
		foreach ( $matrix as &$cohort_row ) {
			$started                    = isset( $cohort_row['started'] ) ? (int) $cohort_row['started'] : 0;
			$cohort_row['started_text'] = self::format_members_started_text( $started );
		}
		unset( $cohort_row );

		wp_send_json_success( array(
			'cohorts' => $matrix,
			'caption' => self::format_avg_m3_caption( $matrix ),
		) );
	}

	/**
	 * "N new member started." / "N new members started." with the plural
	 * resolved here, where the real count is known.
	 *
	 * @since 1.2.33
	 * @param int $started Cohort size (subscribers_start).
	 * @return string
	 */
	private static function format_members_started_text( int $started ): string {
		return sprintf(
			/* translators: %s: number of new members who started in this cohort. */
			_n( '%s new member started.', '%s new members started.', $started, 'sad-subscription-analytics' ),
			number_format_i18n( $started )
		);
	}

	/**
	 * "Average M3 retention across the last N cohort(s): X%." Mirrors the
	 * heatmap caption's long-standing rule — the newest 6 cohort rows,
	 * filtered to those that have reached month 3 — so both the plural and
	 * the trailing "%" resolve through real translation functions instead of
	 * client-side string surgery. Null when no recent cohort has M3 data yet
	 * (JS falls back to the "appears after a full month" message).
	 *
	 * @since 1.2.33
	 * @param array<int,array<string,mixed>> $matrix Cohort rows, newest first.
	 * @return string|null
	 */
	private static function format_avg_m3_caption( array $matrix ): ?string {
		$recent = array_values( array_filter(
			array_slice( $matrix, 0, 6 ),
			static function ( $cohort_row ) {
				return isset( $cohort_row['m3'] ) && null !== $cohort_row['m3'];
			}
		) );
		if ( empty( $recent ) ) {
			return null;
		}
		$sum = 0.0;
		foreach ( $recent as $cohort_row ) {
			$sum += (float) $cohort_row['m3'];
		}
		$count  = count( $recent );
		$avg_m3 = (int) round( $sum / max( 1, $count ) );
		return sprintf(
			/* translators: %1$s: number of recent cohorts averaged, %2$s: average month-3 retention percentage. */
			_n(
				'Average M3 retention across the last %1$s cohort: %2$s%%.',
				'Average M3 retention across the last %1$s cohorts: %2$s%%.',
				$count,
				'sad-subscription-analytics'
			),
			number_format_i18n( $count ),
			number_format_i18n( $avg_m3 )
		);
	}

	/**
	 * Cancellation reasons aggregation — last 90 days, grouped by reason.
	 *
	 * Provider-agnostic SQL: filters by provider_id only, never hardcodes
	 * provider_type. Response includes the active provider's display name
	 * (Section 1A dynamic-label decision) so the source-breakdown panel
	 * renders "{Provider} cancellation reason: N" with the live name.
	 *
	 * Phase 13 M5.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_get_cancellation_reasons(): void {
		self::verify_view_request();

		// Pool cancellation reasons across ALL active providers, not a single
		// "primary" provider, to match the combined Retention page.
		$ids = self::active_provider_ids();
		if ( empty( $ids ) ) {
			wp_send_json_success( array(
				'reasons'        => array(),
				'provider_total' => 0,
				'provider_name'  => __( 'All providers', 'sad-subscription-analytics' ),
			) );
			return;
		}

		global $wpdb;

		$subs_table = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$pph        = SadAnalytics_DB_Helper::placeholders( count( $ids ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the table name comes from SadAnalytics_DB_Helper::table() and the IN list's placeholders from SadAnalytics_DB_Helper::placeholders(), one per provider ID; every value is a $wpdb->prepare() placeholder.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cancellation_reason, COUNT(*) AS cnt
				 FROM {$subs_table}
				 WHERE provider_id IN ({$pph})
				   AND cancelled_at >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL 90 DAY )
				   AND cancellation_reason IS NOT NULL
				   AND cancellation_reason != ''
				 GROUP BY cancellation_reason
				 ORDER BY cnt DESC
				 LIMIT 8",
				$ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$reasons     = array();
		$total_count = 0;
		foreach ( $rows as $r ) {
			$count = (int) $r['cnt'];
			// Phase 3b (Task 19) — same reasoning as the cohort "started" text:
			// the real per-reason count is only known here, so the "N
			// cancellation(s)" plural is resolved here rather than in the
			// Chart.js tooltip callback, which has no plural runtime.
			$count_text = sprintf(
				/* translators: %s: number of cancellations for this reason in the last 90 days. */
				_n( '%s cancellation', '%s cancellations', $count, 'sad-subscription-analytics' ),
				number_format_i18n( $count )
			);
			$reasons[] = array(
				'label'      => (string) $r['cancellation_reason'],
				'value'      => $count,
				'count_text' => $count_text,
			);
			$total_count += $count;
		}

		wp_send_json_success( array(
			'reasons'        => $reasons,
			'provider_total' => $total_count,
			'provider_name'  => __( 'All providers', 'sad-subscription-analytics' ),
		) );
	}

	/**
	 * Ordered ids of all active providers (empty when none / manager unavailable).
	 *
	 * ⚠ REGISTERED-AND-ACTIVE INSTANCES, not active rows. It walks
	 * SadAnalytics_Provider_Manager::get_active_providers(), which skips an active row
	 * whose provider_type has no registered class and passes its result through
	 * the `sadanalytics_active_providers` filter, so a filter-injected virtual provider
	 * is included. SadAnalytics_Metrics_Calculator::active_provider_ids() shares this
	 * name and answers the opposite question — say which population you need
	 * before reusing either.
	 *
	 * @since 1.2.0
	 * @return int[]
	 */
	private static function active_provider_ids(): array {
		$providers = sadanalytics()->provider_manager ? sadanalytics()->provider_manager->get_active_providers() : array();
		if ( is_wp_error( $providers ) || empty( $providers ) ) {
			return array();
		}
		$ids = array();
		foreach ( $providers as $provider ) {
			$pid = (int) $provider->get_provider_id();
			if ( $pid > 0 ) {
				$ids[] = $pid;
			}
		}
		return $ids;
	}

	/**
	 * Save a user preference (date_range / dismissed_notices).
	 *
	 * Whitelists pref_key via SadAnalytics_User_Pref::is_valid_key(). For the array-shaped
	 * pref (dismissed_notices), the incoming value is a SINGLE ID that gets merged
	 * into the existing stored array — the JS dispatcher sends one ID per call
	 * rather than the full array.
	 *
	 * Implemented in Phase 13 M3 (moved earlier from M5 — consumers in M3
	 * partials need persistence: date picker, notice dismiss).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_save_user_pref(): void {
		self::verify_view_request();

		$pref_key = self::post( 'pref_key', 'sanitize_key', '' );
		if ( '' === $pref_key || ! SadAnalytics_User_Pref::is_valid_key( $pref_key ) ) {
			self::send_error(
				'invalid_pref_key',
				__( 'Unknown preference key.', 'sad-subscription-analytics' ),
				400
			);
			return;
		}

		// A single scalar (an array reads as ''). The branches below also
		// whitelist the date range and the notice ids.
		$raw_value = self::post( 'value', 'sanitize_text_field' );

		if ( SadAnalytics_User_Pref::KEY_DATE_RANGE === $pref_key ) {
			// Single-value pref. Validate against the SadAnalytics_Report_Range preset whitelist.
			if ( ! in_array( $raw_value, SadAnalytics_Report_Range::all_presets(), true ) ) {
				self::send_error( 'invalid_value', __( 'Invalid date range.', 'sad-subscription-analytics' ), 400 );
				return;
			}
			$value = $raw_value;
		} else {
			// Array-shaped pref (dismissed_notices).
			// Caller sends ONE ID; we merge into the existing array.
			$incoming_id = sanitize_key( $raw_value );
			if ( '' === $incoming_id ) {
				self::send_error( 'invalid_value', __( 'Invalid value.', 'sad-subscription-analytics' ), 400 );
				return;
			}

			// Whitelist the incoming ID against the notice-ID constant set.
			if ( SadAnalytics_User_Pref::KEY_DISMISSED_NOTICES === $pref_key
				&& ! SadAnalytics_Notice::is_valid_id( $incoming_id )
			) {
				self::send_error( 'invalid_value', __( 'Invalid notice ID.', 'sad-subscription-analytics' ), 400 );
				return;
			}

			$meta_key = SadAnalytics_User_Pref::meta_key_for( $pref_key );
			$existing = get_user_meta( get_current_user_id(), $meta_key, true );
			$existing = is_array( $existing ) ? $existing : array();
			// Dismiss semantics: add once, never remove (dismiss is permanent in v1.0).
			if ( ! in_array( $incoming_id, $existing, true ) ) {
				$existing[] = $incoming_id;
			}
			$value = array_values( $existing );
		}

		$result = SadAnalytics_User_Pref::save( get_current_user_id(), $pref_key, $value );
		if ( is_wp_error( $result ) ) {
			self::send_error( $result->get_error_code(), $result->get_error_message(), 400 );
			return;
		}

		wp_send_json_success( array( 'pref_key' => $pref_key, 'saved' => true ) );
	}

	// -------------------------------------------------------------------------
	// Connector handlers. Both are generic -- any registered connector, not
	// only one specific source. handle_connector_preview() dispatches to the
	// requested connector's own `preview_cb` (see its own docblock). The
	// built-in connector list ships empty, so every connector -- and its
	// preview implementation -- is supplied through the sadanalytics_register_connectors
	// filter (e.g. the SadAnalytics Pro add-on's PMPro connector).
	// -------------------------------------------------------------------------

	/**
	 * Toggle a connector on/off; (re)register + kick a sync for just that
	 * connector's provider when enabling.
	 *
	 * Security: verify_request() → nonce + CAP_MANAGE (allowlisted admin). The
	 * connector ID is validated against the registered connector list
	 * (SadAnalytics_Connector_Registry::connectors(), built-ins plus anything added via
	 * the sadanalytics_register_connectors filter) before any write occurs. The list is
	 * filter-supplied rather than fixed; that is sound because a filter is code,
	 * no less trusted than a plugin file.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 Scoped the kicked sync to the toggled connector's own provider
	 *               instead of every active provider, and surface an
	 *               already-running sync in the response instead of swallowing it.
	 * @since 1.2.33 Accepts any connector in SadAnalytics_Connector_Registry::connectors(),
	 *               not only the hard-coded PMPro type.
	 * @return void
	 */
	public static function handle_connector_toggle(): void {
		self::verify_request();
		$id      = isset( $_POST['connector'] ) ? sanitize_key( wp_unslash( $_POST['connector'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request() ran.
		// rest_sanitize_boolean so the string "false"/"0" (common from JS/form posts)
		// is not treated as true by ! empty().
		$enabled = isset( $_POST['enabled'] ) ? rest_sanitize_boolean( wp_unslash( $_POST['enabled'] ) ) : false; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request() ran.
		$connectors = SadAnalytics_Connector_Registry::connectors();
		if ( ! isset( $connectors[ $id ] ) ) {
			self::send_error( 'unknown_connector', __( 'Unknown connector.', 'sad-subscription-analytics' ), 400 );
			return;
		}
		SadAnalytics_Connector_Registry::set_enabled( $id, $enabled );
		$sync_started         = false;
		$sync_already_running = false;
		// The connector was not registered at boot (it was disabled then), so the
		// provider manager's in-memory registry does not know it yet. Registering
		// the instance now is what lets get_provider_instance() -- used by the
		// status poller to label this provider's progress -- resolve it at all: it
		// falls back to $this->providers[ $type ], which only register() populates.
		// Both that registration and the eager provider row are the registry's job,
		// so this handler and the boot path cannot drift apart: boot_connector()
		// is the single entry point both use, and it applies the detected +
		// enabled gate itself, so there is no `if` here to forget.
		// It returns 0 whenever the gate fails, which the $provider_id > 0 check
		// below already reads as "do not kick a sync". provider_manager is
		// assigned unconditionally in SadAnalytics_Core::init_hooks(), so the guard is a
		// belt-and-braces null check, not a supported no-manager mode.
		if ( $enabled && sadanalytics()->provider_manager ) {
			$provider_id = SadAnalytics_Connector_Registry::boot_connector( $id, sadanalytics()->provider_manager );
			if ( sadanalytics()->sync_manager && $provider_id > 0 ) {
				// Sync only THIS connector's provider -- start_full_sync() would
				// re-fetch every other active provider too, as a checkbox side effect
				// (review §4.3, Fix 3). start_sync() surfaces an already-running sync
				// as a WP_Error instead of the old silent no-op, so the UI can tell
				// the admin their data is on its way via the next scheduled sync
				// rather than looking like the toggle did nothing. A run id is
				// generated even for this single-provider kick, matching every other
				// start_sync() entry point (start_sync_for_all_active()) -- without
				// one, the job falls back to the legacy no-run-token status path and
				// the poller's restart detection (get_run_status()) never engages for it.
				$result = sadanalytics()->sync_manager->start_sync( $provider_id, SadAnalytics_Sync_Job::TYPE_FULL, true, wp_generate_uuid4() );
				if ( is_wp_error( $result ) ) {
					$sync_already_running = ( 'sadanalytics_sync_already_running' === $result->get_error_code() );
				} else {
					$sync_started = true;
				}
			}
		}
		/**
		 * Fires after a connector's enabled state is toggled.
		 *
		 * The key is `connector_id`, not `provider_type`, and that is deliberate
		 * even though the two carry the same string today. This hook is about the
		 * CONNECTOR — the Connectors settings-tab concept owned by
		 * SadAnalytics_Connector_Registry — which merely happens to share its identifier
		 * with the provider it registers. A connector that ever registered
		 * something other than a same-named provider would make `provider_type`
		 * a lie here.
		 *
		 * @since 1.1.0
		 * @since 1.2.33 Payload reshaped from ( string, bool ) to an assoc array.
		 * @param array $payload {
		 *     @type string $connector_id Connector identifier, e.g. 'pmpro'.
		 *     @type bool   $enabled      True when the connector was just enabled.
		 * }
		 */
		do_action( 'sadanalytics_connector_toggled', array(
			'connector_id' => $id,
			'enabled'      => $enabled,
		) );
		wp_send_json_success( array(
			'enabled'              => $enabled,
			'sync_started'         => $sync_started,
			'sync_already_running' => $sync_already_running,
		) );
	}

	/**
	 * Dry-run preview for the Connectors review panel: generic dispatch to
	 * whichever connector the request names. Names no provider itself --
	 * it calls that connector's own `preview_cb`
	 * (SadAnalytics_Connector_Registry::connectors()) when the entry has one AND its
	 * host is currently detected, exactly mirroring the gate the old
	 * provider-specific version applied via its own host-detection check.
	 * An unknown id, a connector with no preview_cb, or a not-currently-detected
	 * host all fall back to the same empty envelope, so the JS never has to
	 * special-case "no preview" from "not detected yet".
	 *
	 * Security: verify_request() -> nonce + CAP_MANAGE. The connector id is
	 * read the same way handle_connector_toggle() reads its own --
	 * sanitize_key( wp_unslash( ... ) ) -- then matched against
	 * SadAnalytics_Connector_Registry::connectors() before anything in the entry is
	 * trusted.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 Stopped reading PMPro tables directly, and dropped the
	 *               "exclusions" claim: the payload is buckets only.
	 * @since 1.3.0 Generalised: dispatches to the requested connector's own
	 *              `preview_cb` instead of naming a specific provider class.
	 * @return void
	 */
	public static function handle_connector_preview(): void {
		self::verify_request();
		$empty = array( 'buckets' => array() );
		$id    = isset( $_POST['connector'] ) ? sanitize_key( wp_unslash( $_POST['connector'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request() ran.

		$connectors = SadAnalytics_Connector_Registry::connectors();
		if ( '' === $id || ! isset( $connectors[ $id ] ) ) {
			wp_send_json_success( $empty );
			return;
		}

		$entry = $connectors[ $id ];
		$cb    = isset( $entry['preview_cb'] ) ? $entry['preview_cb'] : null;
		// empty() rather than a bare index read: connectors() does not run
		// is_valid_connector_entry() on its raw output, so a malformed
		// third-party entry reaching this far (a known id, but missing
		// detect_cb) must not emit an undefined-index notice.
		$detected = ! empty( $entry['detect_cb'] ) && is_callable( $entry['detect_cb'] ) && (bool) call_user_func( $entry['detect_cb'] );

		wp_send_json_success( ( $detected && is_callable( $cb ) ) ? (array) call_user_func( $cb ) : $empty );
	}

	/**
	 * AJAX: run ONE reconcile chunk and return progress. The single work endpoint
	 * driven by the browser (via the heartbeat-tick listener).
	 *
	 * Sends run-wide, monotonic totals (summed across every provider in the
	 * current run) rather than a single job's progress, so the count cannot
	 * drop when advance() hands off from one provider to the next. Idle ticks
	 * send only {active:false}: overall_progress/items_processed are omitted
	 * rather than defaulted, so the browser leaves the last-known count + bar
	 * untouched instead of resetting them.
	 *
	 * @since 1.2.1
	 * @since 1.2.26 Run-wide monotonic totals via get_current_sync_status(); progress fields omitted on idle ticks.
	 * @return void
	 */
	public static function handle_sync_advance(): void {
		self::verify_request(); // nonce + CAP_MANAGE (allowlisted admin).
		$res = SadAnalytics_Sync_Reconciler::advance( 'poller' );
		$out = array( 'active' => (bool) $res['active'] );
		// Run-wide, monotonic totals (summed across providers) only while a run is
		// live. get_current_sync_status() aggregates the latest job PER PROVIDER, so
		// the count climbs across a provider handoff and lands on the true final on
		// the finalizing tick (100% + is_complete). Idle ticks send only { active }
		// so the JS leaves the displayed count + bar untouched (never resets them).
		if ( $res['active'] && sadanalytics()->sync_manager ) {
			$status = sadanalytics()->sync_manager->get_current_sync_status();
			if ( ! empty( $status ) ) {
				$out['overall_progress'] = (int) $status['overall_progress'];
				$out['items_processed']  = (int) $status['items_processed'];
			}
		}
		wp_send_json_success( $out );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Verify the AJAX nonce then the given capability. Terminates with a 403
	 * JSON error on failure. Shared by verify_request() (manage tier) and
	 * verify_view_request() (view tier).
	 *
	 * Published as the add-on security gate: a SadAnalytics Pro AJAX handler calls
	 * this first, in this fixed order, instead of re-implementing it —
	 * check_ajax_referer( self::NONCE_ACTION, 'nonce' ) (NONCE_ACTION is
	 * 'sadanalytics_admin_nonce') -> current_user_can( $cap ) -> wp_send_json_error()
	 * on failure (via send_error()). Per-field wp_unslash()/sanitize_*() is
	 * not this method's job and still belongs in each caller.
	 *
	 * @since 1.2.23
	 * @since 1.3.0 Made public so the add-on can call the same gate.
	 * @param string $cap Capability to require after the nonce passes.
	 * @return void
	 */
	public static function verify( string $cap ): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( $cap ) ) {
			self::send_error( 'unauthorized', __( 'Unauthorized.', 'sad-subscription-analytics' ), 403 );
		}
	}

	/**
	 * Verify nonce and the manage-tier capability. Terminates with a 403 JSON
	 * error on failure.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private static function verify_request(): void {
		self::verify( SadAnalytics_Access::CAP_MANAGE );
	}

	/**
	 * Verify nonce + the view-tier capability. Read endpoints use this so an
	 * allowlisted view-only user can load reports without manage rights.
	 *
	 * @since 1.2.23
	 * @return void
	 */
	private static function verify_view_request(): void {
		self::verify( SadAnalytics_Access::CAP_VIEW );
	}

	/**
	 * Read, unslash, and sanitize a $_POST value with a fallback default.
	 *
	 * The value is sanitized with sanitize_text_field() as it is read, then
	 * passed through $sanitizer for the field's own rule.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Sanitizes with sanitize_text_field() at the read; an array
	 *              value counts as missing.
	 * @param string   $key       POST key to read.
	 * @param callable $sanitizer Sanitiser callable, e.g. 'sanitize_text_field'.
	 * @param string   $default   Default returned when the key is missing or holds an array.
	 * @return string Sanitised value.
	 */
	private static function post( string $key, callable $sanitizer, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified upstream (verify_request()/verify_view_request()).
		$value = ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : $default;
		return (string) call_user_func( $sanitizer, $value );
	}

	/**
	 * Generic report-data endpoint (Stage 1.5.1). Returns { summary_html,
	 * rows_html, pagination_html, total }. Up to 3 cached queries — a documented
	 * exception to the AJAX query budget: list + count cached together under the
	 * row key; the summary is cached separately under a page/group-independent
	 * key (so pagination + group-by changes reuse it). Short result sets skip the
	 * count query entirely.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public static function handle_report_data(): void {
		self::verify_view_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified upstream by verify_view_request().
		$report_id = isset( $_POST[ SadAnalytics_Admin_Pages::URL_PARAM_REPORT ] ) ? sanitize_key( wp_unslash( $_POST[ SadAnalytics_Admin_Pages::URL_PARAM_REPORT ] ) ) : '';
		$report    = SadAnalytics_Report_Registry::get( $report_id );
		if ( ! $report ) {
			self::send_error( 'unknown_report', __( 'Unknown report.', 'sad-subscription-analytics' ), 400 );
			return;
		}

		$filters = self::collect_post_filters( array_merge(
			$report->filter_keys(),
			SadAnalytics_Admin_Pages::report_framework_params()
		) );
		$page = max( 1, (int) ( isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PAGED ] ) ? $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PAGED ] : 1 ) );

		// A group-expand fetch (accordion) sends rows_only=1 — it injects rows_html and
		// discards summary_html, so query_report skips the summary()/all-time queries.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified upstream by verify_view_request().
		$rows_only = ! empty( $_POST['rows_only'] );

		$result = self::query_report( $report, $filters, $page, $rows_only );
		self::send_report_response( $report, $result, $page );
	}

	/**
	 * AJAX: "What changed" flow band fragment for a backward range. Documented
	 * dashboard-flow query-budget exception: it queries on a cache miss only, and
	 * SadAnalytics_Dashboard_Flow's class docblock holds the count.
	 *
	 * @since 1.1.0
	 * @since 1.2.24 Passes the resolved `compare` window to flow() and exposes
	 *               $sadanalytics_compare_label to the band partial.
	 * @since 1.2.33 Budget corrected from "<= 2 cached queries", which was never
	 *               true for this endpoint -- flow() merges the Revenue movement
	 *               engine. See SadAnalytics_Dashboard_Flow's file docblock for the
	 *               decomposition. churn() (2) and upcoming() (1) DO meet the
	 *               default budget; only this one is the exception.
	 * @return void
	 */
	public static function handle_get_flow(): void {
		self::verify_view_request();
		$range       = self::resolve_flow_range( false );
		$flow_engine = new SadAnalytics_Dashboard_Flow();
		self::send_band_fragment(
			'flow-band.php',
			$flow_engine->flow( $range['start'], $range['end'], $range['compare'] ),
			$range
		);
	}

	/**
	 * AJAX: "Churn and retention" band fragment for a backward range.
	 *
	 * @since 1.1.0
	 * @since 1.2.24 Passes the resolved `compare` window to churn() and exposes
	 *               $sadanalytics_compare_label to the band partial.
	 * @return void
	 */
	public static function handle_get_churn(): void {
		self::verify_view_request();
		$range       = self::resolve_flow_range( false );
		$flow_engine = new SadAnalytics_Dashboard_Flow();
		self::send_band_fragment(
			'churn-band.php',
			$flow_engine->churn( $range['start'], $range['end'], $range['compare'] ),
			$range
		);
	}

	/**
	 * AJAX: "Upcoming payments" band fragment for a forward window.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public static function handle_get_upcoming(): void {
		self::verify_view_request();
		$range       = self::resolve_flow_range( true );
		$flow_engine = new SadAnalytics_Dashboard_Flow();
		self::send_band_fragment(
			'upcoming-band.php',
			$flow_engine->upcoming( $range['start'], $range['end'] ),
			$range
		);
	}

	/**
	 * First-sync results panel — the "what SadAnalytics Pro adds" findings fragment
	 * (tracker 1A.23, spec section 13 surface 1).
	 *
	 * Renders admin/views/shared/first-sync-findings.php, which consumes the
	 * generic SadAnalytics_Gap_Detectors registry — PROVIDER-AGNOSTIC, no provider is
	 * named here. This is where the coarse detector count()s run, deferred off
	 * the warm dashboard render into this AJAX request (within the section 9.5
	 * budget). Read-tier: an allowlisted view-only user may load it.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	public static function handle_get_first_sync_gaps(): void {
		self::verify_view_request();

		ob_start();
		include SADANALYTICS_PLUGIN_DIR . 'admin/views/shared/first-sync-findings.php';
		wp_send_json_success( array( 'html' => (string) ob_get_clean() ) );
	}

	/**
	 * First-sync results panel — persist the current user's dismissal
	 * (tracker 1A.23).
	 *
	 * A view-tier write: the panel is a per-user acquisition surface, not a data
	 * mutation, so any user who can see the dashboard may permanently dismiss
	 * their own copy. Security order: verify( CAP_VIEW ) (nonce + capability) ->
	 * write -> respond. The write is a persistent user-meta flag, never the
	 * onboarding wizard's per-session skip.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	public static function handle_dismiss_first_sync_panel(): void {
		self::verify( SadAnalytics_Access::CAP_VIEW );
		SadAnalytics_First_Sync_Panel::dismiss( get_current_user_id() );
		wp_send_json_success();
	}

	/**
	 * The dashboard band partials, each mapped to the scope variable it reads
	 * its payload from. The pairing is load-bearing and silent when wrong:
	 * every one of these partials opens with `isset( $sadanalytics_X ) ? $sadanalytics_X :
	 * array()`, so a partial rendered against the wrong key does not fatal --
	 * it renders a complete, well-formed, all-zero band. Keeping both halves on
	 * one line each is what makes a mismatch visible.
	 *
	 * @since 1.2.33
	 * @var array<string,string>
	 */
	const BAND_PARTIALS = array(
		'flow-band.php'     => 'sadanalytics_flow',
		'churn-band.php'    => 'sadanalytics_churn',
		'upcoming-band.php' => 'sadanalytics_upcoming',
	);

	/**
	 * Render a dashboard band partial into the standard AJAX fragment envelope
	 * and terminate the request with it.
	 *
	 * The three band endpoints (sadanalytics_get_flow, sadanalytics_get_churn, sadanalytics_get_upcoming)
	 * differ only in which engine method produced the band, which scope key its
	 * partial reads that band from, and which partial renders it. Everything
	 * else -- the shared range scope, the majority currency, the output-buffer
	 * capture and the JSON envelope -- was pasted out three times.
	 *
	 * Every scope variable is assigned for every band, including ones a given
	 * partial does not read: upcoming-band.php reads no $sadanalytics_range_* (it
	 * includes no period-tag). Assigning a variable a partial never reads emits
	 * nothing, so one uniform scope is behaviour-identical to the three
	 * divergent ones it replaces, and it removes a per-partial judgement that
	 * would otherwise have to be re-derived whenever a partial changes.
	 *
	 * The bands driven by the Dashboard's shared Period / Compare to toolbar
	 * (a resolved comparison window: flow and churn) also return that
	 * toolbar's two date labels, `period_label` and `compare_label`. The page
	 * writes the flow band's pair beside the dropdowns; the churn band's reply
	 * carries the same pair and the page ignores it. The bands show no dates
	 * themselves.
	 *
	 * @since 1.2.33
	 * @since 1.3.0 Returns period_label and compare_label; no longer assigns
	 *              $sadanalytics_compare_label, which no partial reads now.
	 * @param string $partial Band partial, a key of self::BAND_PARTIALS.
	 * @param array  $band    The band payload the partial renders.
	 * @param array  $range   Resolved range from resolve_flow_range().
	 * @return void
	 */
	private static function send_band_fragment( string $partial, array $band, array $range ): void {
		// Resolving the scope key from BAND_PARTIALS rather than taking it as a
		// second parameter does three things: it keeps the partial and the
		// variable name it reads paired in ONE place, it makes the pairing
		// greppable (a bare `grep sadanalytics_flow includes/` would otherwise find a
		// string literal and no assignment), and it whitelists what is
		// otherwise a variable include path below.
		$scope_key = self::BAND_PARTIALS[ $partial ];

		// Variable variable. Each partial reads its band from its own variable
		// name and is ALSO included by dashboard-page.php at first paint, so
		// renaming them to one shared key is not available here; extract() is
		// not an option either (WPCS bans it).
		//
		// Assigned FIRST so a scope key colliding with one of the five $sadanalytics_*
		// names below loses to the fixed name rather than clobbering it. That
		// ordering does NOT protect this method's own parameters -- a scope key
		// of 'partial' would overwrite $partial with an array and fatal the
		// include below. Unreachable: BAND_PARTIALS holds all three values.
		$$scope_key        = $band;
		$sadanalytics_dash_currency = sadanalytics_get_majority_currency();
		$sadanalytics_range_preset  = $range['preset'];
		$sadanalytics_range_start   = $range['start'];
		$sadanalytics_range_end     = $range['end'];
		ob_start();
		include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/' . $partial;
		$response = array( 'html' => (string) ob_get_clean() );
		if ( ! empty( $range['compare'] ) ) {
			$response['period_label']  = SadAnalytics_Report_Range::short_label( $range['start'], $range['end'] );
			$response['compare_label'] = isset( $range['compare']['label'] ) ? (string) $range['compare']['label'] : '';
		}
		wp_send_json_success( $response );
	}

	/**
	 * AJAX: hero "Compare to" delta captions + sparkline series for a chosen
	 * comparable-periods basis (fragment only). Reads ONLY the comparison bundle
	 * (one cached query) -- never the live stock snapshot -- so switching the
	 * basis changes the delta captions + sparklines and never the live hero
	 * figures themselves. $deltas carries BOTH the money/count keys
	 * (SadAnalytics_Comparable_History::KEY_MRR etc.) AND the per-provider retention
	 * rate keys (composite "<rate_key>:<pid>", e.g. "retention_history:5") in
	 * one map, so hero.php's single generic JS swap loop handles all of them --
	 * the rate deltas used to be first-paint-only and never followed a basis
	 * switch; they now share this same bundle read (no new query).
	 *
	 * @since 1.2.24
	 * @since 1.3.0 Deltas carry no caption; returns `month_label`, which the
	 *              page shows beside the hero's "Compare to" dropdown.
	 * @return void
	 */
	public static function handle_get_hero_compare(): void {
		self::verify_view_request();
		$basis  = self::post( 'basis', 'sanitize_text_field' );
		$chosen = self::post( 'month', 'sanitize_text_field' );
		if ( ! in_array( $basis, SadAnalytics_Report_Range::all_comparison_bases(), true ) ) {
			$basis = SadAnalytics_Report_Range::CMP_PREVIOUS;
		}
		$currency   = sadanalytics_get_majority_currency();
		$cur_month  = gmdate( 'Y-m-01' );
		$base_month = SadAnalytics_Report_Range::baseline_month( $basis, $cur_month, $chosen );
		$bundle     = ( new SadAnalytics_Metrics_Reader() )->get_comparison_bundle( $currency, $cur_month, $base_month );

		$specs  = self::hero_delta_specs();
		$deltas = array();
		foreach ( $specs as $key => $spec ) {
			$deltas[ $key ] = sadanalytics_render_delta( array(
				'current'     => isset( $bundle['current'][ $key ] ) ? $bundle['current'][ $key ] : null,
				'baseline'    => isset( $bundle['baseline'][ $key ] ) ? $bundle['baseline'][ $key ] : null,
				'is_currency' => $spec['is_currency'],
				'good_up'     => $spec['good_up'],
				'currency'    => $currency,
				'key'         => $key,
			) );
		}

		// Per-provider retention rate deltas (not NRR -- the hero only ever
		// renders a retention delta annotation, never an NRR one), merged
		// into the SAME $deltas map under the "<rate_key>:<pid>" composite key
		// hero.php renders on first paint (SadAnalytics_Metrics_Reader::get_comparison_bundle()
		// keys $bundle['rates'] by real per-provider id, never the combined
		// sentinel -- forward rate snapshots are written per real provider only).
		foreach ( $bundle['rates'] as $pid => $pid_rates ) {
			$rate                 = isset( $pid_rates[ SadAnalytics_Comparable_History::KEY_RETENTION ] ) ? $pid_rates[ SadAnalytics_Comparable_History::KEY_RETENTION ] : array();
			$delta_key            = SadAnalytics_Comparable_History::KEY_RETENTION . ':' . $pid;
			$deltas[ $delta_key ] = sadanalytics_render_delta( array(
				'current'     => isset( $rate['current'] ) ? $rate['current'] : null,
				'baseline'    => isset( $rate['baseline'] ) ? $rate['baseline'] : null,
				'is_currency' => false,
				'good_up'     => true,
				'key'         => $delta_key,
			) );
		}

		wp_send_json_success( array(
			'deltas'      => $deltas,
			'series'      => $bundle['series'],
			'month_label' => self::compare_month_label( $base_month ),
		) );
	}

	/**
	 * Per-key delta spec (is_currency/good_up) for the dashboard hero comparable
	 * metrics. Public so hero.php's first paint can read the SAME map this AJAX
	 * fragment uses -- first paint and the fragment can never drift on which keys
	 * are money vs count, or which change direction is favorable.
	 *
	 * @since 1.2.24
	 * @return array<string,array{is_currency:bool,good_up:bool}> Keyed by
	 *                                                             SadAnalytics_Comparable_History::KEY_*.
	 */
	public static function hero_delta_specs(): array {
		return array(
			SadAnalytics_Comparable_History::KEY_MRR       => array( 'is_currency' => true, 'good_up' => true ),
			SadAnalytics_Comparable_History::KEY_SUBS      => array( 'is_currency' => false, 'good_up' => true ),
			SadAnalytics_Comparable_History::KEY_CUSTOMERS => array( 'is_currency' => false, 'good_up' => true ),
			SadAnalytics_Comparable_History::KEY_AT_RISK   => array( 'is_currency' => true, 'good_up' => false ),
			SadAnalytics_Comparable_History::KEY_LTV       => array( 'is_currency' => true, 'good_up' => true ),
		);
	}

	/**
	 * The hero's comparison month for display ("Sep 2026"), shown once beside
	 * its "Compare to" dropdown. The hero's deltas carry no caption of their
	 * own since 1.3.0, so this replaces compare_basis_label()'s "vs last
	 * month" / "vs same month last year" / "vs Jun 2026" captions.
	 *
	 * @since 1.3.0
	 * @param string $base_month Resolved baseline month, Y-m-01.
	 * @return string The month, or '' when $base_month is not a date.
	 */
	public static function compare_month_label( string $base_month ): string {
		$ts = strtotime( $base_month . ' 12:00:00 UTC' );
		return $ts ? date_i18n( 'M Y', $ts ) : '';
	}

	/**
	 * Resolve the flow band range from POST (range slug + custom start/end).
	 * For the backward path (not $forward), also resolves an optional `compare`
	 * basis param into a comparison window -- the forward/upcoming window has
	 * no comparison.
	 *
	 * @since 1.1.0
	 * @since 1.2.24 Reads an optional `compare` (+ `compare_start`/`compare_end`
	 *               for CMP_CUSTOM) POST param and resolves it into a `compare`
	 *               window for the backward path. An unrecognised/absent basis
	 *               resolves to an empty array, unchanged from pre-1.2.24.
	 * @param bool $forward True = forward window (Upcoming); false = backward range.
	 * @return array { preset:string, start:'Y-m-d', end:'Y-m-d', compare:array }
	 */
	private static function resolve_flow_range( bool $forward ): array {
		$preset = self::post( 'range', 'sanitize_text_field' );
		$start  = self::post( 'start', 'sanitize_text_field' );
		$end    = self::post( 'end', 'sanitize_text_field' );
		$dates  = $forward
			? SadAnalytics_Report_Range::resolve_forward( $preset, $start, $end )
			: SadAnalytics_Report_Range::resolve_dates( $preset, $start, $end );

		$compare = array();
		if ( ! $forward ) {
			$basis   = self::post( 'compare', 'sanitize_text_field' );
			$c_start = self::post( 'compare_start', 'sanitize_text_field' );
			$c_end   = self::post( 'compare_end', 'sanitize_text_field' );
			if ( in_array( $basis, SadAnalytics_Report_Range::all_comparison_bases(), true ) ) {
				$compare          = SadAnalytics_Report_Range::comparison_window(
					array( 'preset' => $preset, 'start' => $dates['start'], 'end' => $dates['end'] ),
					$basis,
					array( 'start' => $c_start, 'end' => $c_end )
				);
				$compare['basis'] = $basis;
			}
		}

		return array( 'preset' => $preset, 'start' => $dates['start'], 'end' => $dates['end'], 'compare' => $compare );
	}

	/**
	 * POST-side filter collector (mirror of collect_get_filters()): unslash +
	 * sanitize only the allowed keys. Scalars only; array values are skipped.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 Reads $_POST key by key, never the whole array.
	 * @param string[] $allowed Allowed POST keys.
	 * @return array<string,string>
	 */
	public static function collect_post_filters( array $allowed ): array {
		$out = array();
		foreach ( $allowed as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified upstream (verify_request()/verify_view_request()).
			if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
				$out[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
			}
		}
		return $out;
	}

	/**
	 * Run a report's list + count (or computed rows) for a filter/page combo,
	 * with transient caching. Single source of truth for first-render and
	 * AJAX-render so the two cannot drift.
	 *
	 * @since 1.1.0
	 * @since 1.2.34 Documents $rows_only and the full payload shape.
	 * @param SadAnalytics_Report $report    Report instance.
	 * @param array      $filters   Sanitised filters.
	 * @param int        $page      1-based page.
	 * @param bool       $rows_only Group-expand row fetch: skips the summary,
	 *                              the excluded note and the all-time caption,
	 *                              all of which the caller discards.
	 * @return array { rows, total, group, start, end, currency, summary,
	 *                 all_time_since, excluded_note, sort_key, sort_dir }
	 */
	public static function query_report( SadAnalytics_Report $report, array $filters, int $page, bool $rows_only = false ): array {
		global $wpdb;

		// Shared resolver — same range/group/currency the CSV streamer + page use.
		$ctx      = $report->resolve_context( $filters );
		$dates    = $ctx['dates'];
		$group    = $ctx['group'];
		$currency = $ctx['currency'];

		// Resolved user-sort state (Task 23): '' key whenever a group-by
		// dimension is active (within-group order must stay deterministic — see
		// SadAnalytics_Report::active_sort()), the requested column isn't whitelisted, or
		// no orderby was requested at all. Single source shared by the cache key,
		// the ORDER BY assembly below, and the header-button state stamped onto
		// every payload for the first-render template + the AJAX rows renderer.
		$sort = $report->active_sort( $filters, $group );

		$scope = self::build_cache_scope( $report, $filters, $currency );

		// Summary is page- and group-independent, so cache it under its own key:
		// pagination + group-by changes reuse it instead of recomputing.
		$summary_parts  = array_merge( $scope, array( '_s' => $dates['start'], '_e' => $dates['end'] ) );
		// rows_only (a group-expand fetch that discards summary_html) skips the whole
		// summary()/excluded/all-time computation + its transient writes: seeding an
		// empty array makes the cold-compute block below no-op. The flat list still
		// runs its own COUNT for `total` (the expand's "View all" needs it).
		$summary        = $rows_only ? array() : SadAnalytics_Report_Cache::get( $report->id() . ':summary', $summary_parts );
		// The excluded-currency note is computed as a side-effect of summary() /
		// compute_rows() populating $report->last_excluded. Cache it alongside the
		// summary so it survives warm-cache hits (where summary() never runs and
		// last_excluded would be empty). Both entries share $summary_parts so they
		// are written together and invalidated together by a cache-version bump.
		$excluded_cache = $rows_only ? null : SadAnalytics_Report_Cache::get( $report->id() . ':excluded', $summary_parts );
		// Computed-rows reports (e.g. Revenue movement) run a heavy PHP-side engine
		// in compute_rows(); their summary() used to call it again independently,
		// doubling the cost on a cold render. Compute the rows once here (only for
		// that report shape) and fold summary() over them (B4.1); every SELECT-based
		// report is unaffected since $computed_rows stays null for it.
		$computed_rows = null;
		// SELECT-based reports whose summary() shows an in-range row-count card
		// (e.g. Conversions) used to run that COUNT independently, then run it
		// AGAIN as the list's own total-rows COUNT further down when the page is
		// full -- materializing the same FROM three times on one cold render.
		// Precompute it once here (only for reports that opt in via
		// needs_total_for_summary()) and reuse it for the list total below (B4.2).
		$precomputed_total = null;
		if ( ! is_array( $summary ) ) {
			if ( ! $report->produces_rows() ) {
				$computed_rows = $report->compute_rows( $filters, $dates['start'], $dates['end'], $group );
			} elseif ( $report->needs_total_for_summary() ) {
				$precomputed_total = $report->count_in_range( $filters, $dates['start'], $dates['end'] );
			}
			$summary = $report->summary( $filters, $dates['start'], $dates['end'], $computed_rows, $precomputed_total );
			/**
			 * Filters a report's summary KPI cards before caching/rendering.
			 *
			 * @since 1.1.0
			 * @param array  $summary   Array of { label, value } cards.
			 * @param string $report_id Report id.
			 * @param array  $filters   Sanitised filters.
			 */
			$summary = apply_filters( 'sadanalytics_report_summary', $summary, $report->id(), $filters );
			SadAnalytics_Report_Cache::set( $report->id() . ':summary', $summary_parts, $summary );
			// Capture the note NOW while last_excluded is fresh from summary() /
			// compute_rows(). Do NOT call excluded_note() outside this cold block.
			$excluded_cache = array( 'note' => $report->excluded_note() );
			SadAnalytics_Report_Cache::set( $report->id() . ':excluded', $summary_parts, $excluded_cache );
		}
		$excluded_note = ( is_array( $excluded_cache ) && isset( $excluded_cache['note'] ) )
			? (string) $excluded_cache['note']
			: '';

		$cache_parts = array_merge( $scope, array( '_p' => $page, '_g' => $group, '_s' => $dates['start'], '_e' => $dates['end'] ) );
		// Fold the resolved sort into the ROW-LIST cache key only (Task 23) — a
		// sorted request must never be served a differently-sorted cached
		// payload. Omitted entirely when no sort is active so every existing
		// cache key (and the reconciliation golden, which issues no sort param)
		// stays byte-for-byte stable.
		if ( '' !== $sort['key'] ) {
			$cache_parts['_ob'] = $sort['key'];
			$cache_parts['_od'] = $sort['dir'];
		}

		$all_time_since = self::resolve_all_time_since( $report, $ctx, $rows_only );

		// Single return tail — stamps the resolved context onto any payload.
		// $excluded_note is a local captured from the cache so the note survives
		// warm-summary cache hits (where $report->last_excluded would be empty).
		$finish = static function ( array $payload ) use ( $group, $dates, $currency, $summary, $all_time_since, $excluded_note, $sort ) {
			$payload['group']          = $group;
			$payload['start']          = $dates['start'];
			$payload['end']            = $dates['end'];
			$payload['currency']       = $currency;
			$payload['summary']        = $summary;
			$payload['all_time_since'] = $all_time_since;
			$payload['excluded_note']  = $excluded_note;
			$payload['sort_key']       = $sort['key'];
			$payload['sort_dir']       = $sort['dir'];
			return $payload;
		};

		// Collapsible accordion: date groupings AND tenure bands return per-group
		// aggregate rows (label, count, true totals) instead of individual rows. All
		// groups (no pagination). Cached under a ':agg' key that folds in the rates
		// stamp (audit A8) so a rate refresh invalidates converted totals. Expansion
		// is a separate flat request (date groups only; tenure bands are static, see
		// table-collapsible.php). Assumes the report exposes a money `sum` column
		// (all reports with a collapsible dimension do); a future one without would
		// aggregate to an empty list.
		if ( $report->produces_rows() && SadAnalytics_Report_Group::is_collapsible_dimension( $group ) ) {
			$agg_parts = array_merge( $scope, array( '_g' => $group, '_s' => $dates['start'], '_e' => $dates['end'] ) );
			$agg       = SadAnalytics_Report_Cache::get( $report->id() . ':agg', $agg_parts );
			if ( ! is_array( $agg ) ) {
				$rows = $report->group_aggregates( $filters, $dates['start'], $dates['end'], $group );
				$agg  = array( 'rows' => $rows, 'total' => count( $rows ), 'collapsible' => true );
				SadAnalytics_Report_Cache::set( $report->id() . ':agg', $agg_parts, $agg );
			}
			return $finish( $agg );
		}

		$cached = SadAnalytics_Report_Cache::get( $report->id(), $cache_parts );
		if ( is_array( $cached ) ) {
			return $finish( $cached );
		}

		// Computed-rows reports (e.g. Revenue movement) build their own rows.
		// Reuse $computed_rows when the cold-summary block above already ran
		// compute_rows() for this same request (B4.1) instead of running it again.
		if ( ! $report->produces_rows() ) {
			$rows    = ( null !== $computed_rows ) ? $computed_rows : $report->compute_rows( $filters, $dates['start'], $dates['end'], $group );
			$payload = array( 'rows' => $rows, 'total' => count( $rows ) );
			SadAnalytics_Report_Cache::set( $report->id(), $cache_parts, $payload );
			return $finish( $payload );
		}

		$exprs   = $report->select_expressions();
		$grp_sql = SadAnalytics_Report_Group::sql_fragment( $group, $report->range_basis() );

		$select = array();
		foreach ( $exprs as $alias => $expr ) {
			$select[] = $expr . ' AS ' . $alias;
		}
		if ( '' !== $grp_sql['select'] ) {
			$select[] = $grp_sql['select'];
		}
		$select_clause = implode( ",\n\t", $select );

		list( $where, $args ) = $report->build_where( $filters, $dates['start'], $dates['end'] );
		/**
		 * Filters a report's WHERE clause + bound args before the list SELECT, so
		 * addons can scope rows (e.g. a source/segment restriction). The clause is
		 * appended after "WHERE 1=1"; args must stay aligned with its placeholders.
		 *
		 * @since 1.1.0
		 * @param array  $where_args [ string $clause, array $args ].
		 * @param string $report_id  Report id.
		 * @param array  $filters    Sanitised filters.
		 */
		list( $where, $args ) = apply_filters( 'sadanalytics_report_query_args', array( $where, $args ), $report->id(), $filters );
		$from   = $report->from_sql( $group );
		// Sort by the group section, then the user's requested sort (Task 23 —
		// resolve_order() re-validates $sort['key'] against the whitelist and
		// returns '' whenever a group is active, since $sort['key'] is already
		// '' in that case), falling back to the report's primary date column
		// (default_order) when no user sort applies, then id DESC as the stable
		// pagination tiebreaker. The CSV export path keeps its own id-keyset
		// order (see SadAnalytics_Report_CSV) for memory-safe streaming, so the list and
		// export can differ in order by design; CSV never reads $sort.
		$user_order = $report->resolve_order( $sort['key'], $sort['dir'] );
		$order      = implode( ', ', array_filter( array(
			$grp_sql['order_by'],
			( '' !== $user_order ) ? $user_order : $report->default_order(),
			'id DESC',
		) ) );
		$offset = max( 0, ( $page - 1 ) * SadAnalytics_Report::PAGE_SIZE );

		$sql       = "SELECT {$select_clause} {$from} WHERE 1=1 {$where} ORDER BY {$order} LIMIT %d OFFSET %d";
		$list_args = array_merge( $args, array( SadAnalytics_Report::PAGE_SIZE, $offset ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the report class supplies the SELECT, FROM and WHERE, and SadAnalytics_Report_Group a fixed grouping fragment; the WHERE's values are placeholders (the sadanalytics_report_query_args filter can change it), and the ORDER BY is fixed fragments plus the user's sort, which resolve_order() re-validates against the report's sortable_columns() whitelist; a report's select expressions can also carry mrr_contributing_sql()'s grace in days (an (int) cast), and Conversions' FROM inlines trial-role slugs from saved settings (each esc_sql( esc_like() )'d) and the capabilities meta key (esc_sql()'d) inside quotes.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $list_args ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		$num  = count( $rows );

		// Skip the COUNT query on a short batch — the total is already known.
		// Only a full page needs COUNT. count_expression() lets 1:N-join reports
		// override COUNT(*) with COUNT(DISTINCT ...). $precomputed_total (B4.2)
		// is the exact same query, already run above for the summary card on this
		// same cold render -- reuse it instead of running a second/third COUNT.
		if ( null !== $precomputed_total ) {
			$total = $precomputed_total;
		} elseif ( $num < SadAnalytics_Report::PAGE_SIZE ) {
			$total = $offset + $num;
		} else {
			// Same query count_in_range() runs (build_where() + from_sql(GROUP_NONE)
			// + count_expression()); from_sql() never varies by group dimension, so
			// this is identical to the hand-built COUNT it replaces.
			$total = $report->count_in_range( $filters, $dates['start'], $dates['end'] );
		}

		$payload = array( 'rows' => $rows, 'total' => $total );
		SadAnalytics_Report_Cache::set( $report->id(), $cache_parts, $payload );
		return $finish( $payload );
	}

	/**
	 * Build the report cache SCOPE: the data-scoping filters, plus the
	 * resolved majority currency and a stamp of the exchange-rate table.
	 *
	 * ⚠ THIS IS KEY MATERIAL, NOT OUTPUT, BUT A WRONG SCOPE IS STILL A WRONG
	 * NUMBER. An earlier draft of this docblock said a wrong scope "produces a
	 * cache COLLISION rather than a wrong value". That is false, and it was
	 * demonstrated by execution: discarding this method's return makes
	 * Test_Report_Cache_Currency_Key_DB fail on a RENDERED summary card,
	 * '$200.00' where '$50.00' is correct -- wrong by four times. A collision IS
	 * a wrong value at the consumer; it is simply not visible on a single
	 * request, which is why the seam test asserts the key directly.
	 *
	 * What IS true is the narrower claim: no GOLDEN can move, because every
	 * characterization call varies only dimensions folded in under other keys.
	 *
	 * The currency and rate stamps exist because the cache version only bumps on
	 * sync/activation/upgrade/manual mutation, so without them a
	 * majority-currency change or an out-of-sync rate refresh serves stale
	 * CONVERTED totals.
	 *
	 * @since 1.2.34
	 * @param SadAnalytics_Report $report   Report being queried.
	 * @param array      $filters  Collected request filters (sanitised, not range-resolved).
	 * @param string     $currency Resolved majority currency.
	 * @return array Cache scope.
	 */
	private static function build_cache_scope( SadAnalytics_Report $report, array $filters, string $currency ): array {
		// Cache keys are built from RESOLVED values + the data-scoping filters
		// (report-specific keys + search), not the raw request params — so an
		// invalid/echoed range or group can't fragment the cache.
		$scope = array();
		foreach ( array_merge( $report->filter_keys(), array( SadAnalytics_Admin_Pages::URL_PARAM_QUERY ) ) as $sadanalytics_fk ) {
			if ( isset( $filters[ $sadanalytics_fk ] ) && '' !== $filters[ $sadanalytics_fk ] ) {
				$scope[ $sadanalytics_fk ] = $filters[ $sadanalytics_fk ];
			}
		}

		// Money totals are converted to the majority currency using the cached rate
		// table, but the cache version only bumps on sync/activation/upgrade/manual
		// mutation. Fold the resolved majority currency + a stamp of the rate option
		// into every key so changing majority_currency or refreshing rates outside a
		// sync never serves stale converted totals (A8).
		$rates_opt         = get_option( SadAnalytics_Core::OPTION_EXCHANGE_RATES, array() );
		$scope['_sadanalytics_cur'] = $currency;
		$scope['_sadanalytics_rx']  = is_array( $rates_opt ) ? crc32( (string) wp_json_encode( $rates_opt ) ) : 0;

		return $scope;
	}

	/**
	 * Resolve the "All time" data-floor caption.
	 *
	 * Returns an empty string on every dated preset and on a rows-only
	 * fetch, so the unfiltered MIN scan runs only where its result is
	 * actually rendered. The scan is cached under its own key and so runs
	 * once per cache epoch rather than per render.
	 *
	 * @since 1.2.34
	 * @param SadAnalytics_Report $report    Report being queried.
	 * @param array      $ctx       Resolved range context.
	 * @param bool       $rows_only Whether this is a group-expand row fetch.
	 * @return string Caption, or an empty string.
	 */
	private static function resolve_all_time_since( SadAnalytics_Report $report, array $ctx, bool $rows_only ): string {
		// "All time" data-floor caption: only on the all-time preset, so the MIN
		// query never fires for the dated presets. Names the earliest date the
		// report has data for, so "All time" does not imply data from before the
		// import floor. The earliest date is unfiltered (a per-report data floor),
		// so it is cached under its own key (auto-invalidated on sync via the cache
		// version) and the MIN scan runs once per cache epoch, not per render.
		$all_time_since = '';
		if ( ! $rows_only && SadAnalytics_Report_Range::PRESET_ALL_TIME === $ctx['preset'] ) {
			$since_cache = SadAnalytics_Report_Cache::get( $report->id() . ':since', array() );
			if ( ! is_array( $since_cache ) ) {
				$earliest    = $report->earliest_data_date();
				$formatted   = ( '' !== $earliest ) ? date_i18n( 'F j, Y', strtotime( $earliest . ' 12:00:00' ) ) : '';
				$since_cache = array( 'caption' => SadAnalytics_Report_Range::since_caption( $formatted ) );
				SadAnalytics_Report_Cache::set( $report->id() . ':since', array(), $since_cache );
			}
			$all_time_since = isset( $since_cache['caption'] ) ? (string) $since_cache['caption'] : '';
		}

		return $all_time_since;
	}

	/**
	 * Render and emit the standard report response shape (server-rendered).
	 *
	 * @since 1.1.0
	 * @param SadAnalytics_Report $report Report instance.
	 * @param array      $result query_report() output (includes the cached summary).
	 * @param int        $page   Current page.
	 * @return void
	 */
	private static function send_report_response( SadAnalytics_Report $report, array $result, int $page ): void {
		// Single source of truth: this scope is assembled the SAME way as the
		// first render (admin/views/report-page.php), via
		// SadAnalytics_Page_Data::report_scope_from_result(), so the two paths cannot
		// drift in what they hand the partials.
		$sadanalytics_scope = SadAnalytics_Page_Data::report_scope_from_result( $report, $result );

		// $sadanalytics_report is not part of the shared scope (report_scope_from_result()
		// takes $report as its own parameter, not a scope key) but table-grouped.php
		// and table-collapsible.php, included below, both require it in scope.
		$sadanalytics_report = $report;

		$sadanalytics_rows           = $sadanalytics_scope['sadanalytics_rows'];
		$sadanalytics_group          = $sadanalytics_scope['sadanalytics_group'];
		$sadanalytics_currency       = $sadanalytics_scope['sadanalytics_currency'];
		$sadanalytics_summary        = $sadanalytics_scope['sadanalytics_summary'];
		$sadanalytics_all_time_since = $sadanalytics_scope['sadanalytics_all_time_since'];
		$sadanalytics_excluded_note  = $sadanalytics_scope['sadanalytics_excluded_note'];
		// $sadanalytics_active_start / $sadanalytics_active_end are not part of the shared scope
		// (report-page.php only computes them locally, inside its own collapsible
		// branch) but table-collapsible.php, included below, reads them whenever
		// $result['collapsible'] is true, so they must survive this rewrite.
		$sadanalytics_active_start = isset( $result['start'] ) ? (string) $result['start'] : '';
		$sadanalytics_active_end   = isset( $result['end'] ) ? (string) $result['end'] : '';
		// Active user-sort state (Task 23) — see report-page.php's matching
		// assignment; both read the SAME query_report() payload key so the
		// re-rendered rows_html header buttons can never disagree with the
		// query that produced $sadanalytics_rows.
		$sadanalytics_sort_key = $sadanalytics_scope['sadanalytics_sort_key'];
		$sadanalytics_sort_dir = $sadanalytics_scope['sadanalytics_sort_dir'];

		ob_start();
		include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/summary.php';
		$summary_html = (string) ob_get_clean();

		ob_start();
		if ( ! empty( $result['collapsible'] ) ) {
			include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/table-collapsible.php';
		} else {
			include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/table-grouped.php';
		}
		$rows_html = (string) ob_get_clean();

		$pagination_html = '';
		if ( empty( $result['collapsible'] ) ) {
			ob_start();
			sadanalytics_pagination( array(
				'total'      => $result['total'],
				'per_page'   => SadAnalytics_Report::PAGE_SIZE,
				'current'    => $page,
				'base_url'   => admin_url( 'admin.php?page=' . sanitize_key( $report->id() ) ),
				'param_name' => SadAnalytics_Admin_Pages::URL_PARAM_PAGED,
			) );
			$pagination_html = (string) ob_get_clean();
		}

		/**
		 * Fires after a report fragment is rendered, before it is sent. Lets addons
		 * observe the resolved result (rows/total/group/range/summary) for a report.
		 *
		 * @since 1.1.0
		 * @since 1.2.33 Payload reshaped from ( string, array ) to an assoc array.
		 * @param array $payload {
		 *     @type string $report_id Report id.
		 *     @type array  $result    query_report() output.
		 * }
		 */
		do_action( 'sadanalytics_report_rendered', array(
			'report_id' => $report->id(),
			'result'    => $result,
		) );

		wp_send_json_success( array(
			'summary_html'    => $summary_html,
			'rows_html'       => $rows_html,
			'pagination_html' => $pagination_html,
			'total'           => $result['total'],
		) );
	}

	/**
	 * Reads an integer from $_POST, returning 0 when the key is absent,
	 * non-numeric, or negative.
	 *
	 * The core's callers read a row ID (customer_id, subscription_id, and
	 * job_id at the cancel-sync endpoint) that a validated request never sends
	 * negative, so folding a negative into 0 (rather than absint()'s old fold
	 * to its absolute value) lets a `<= 0` guard after the read catch a
	 * negative input. (SadAnalytics Pro's manual endpoints, which read record_id, keep
	 * their own copy of this reader.)
	 *
	 * ONE caller gives 0 its own distinct legitimate meaning -- "no job id
	 * supplied, use the current sync" at the sync-status endpoint -- so folding
	 * a negative straight to 0 there would silently apply that DIFFERENT meaning
	 * instead of rejecting it. It calls reject_negative_post_int() FIRST, before
	 * the value ever reaches this fold; see that method's docblock.
	 *
	 * The target-MRR endpoint used to be the second such caller. It no longer
	 * reads an integer at all: since 1.2.34 the browser posts what the user
	 * typed, in major units, and post_amount_cents() rejects a negative as a
	 * malformed FORMAT rather than as a negative number.
	 *
	 * @since 1.0.0
	 * @since 1.2.33 Reject negative input (return 0) instead of folding it to
	 *               its absolute value via absint().
	 * @param string $key POST key to read.
	 * @return int Non-negative integer value, or 0 when absent, non-numeric, or negative.
	 */
	private static function post_int( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified upstream (verify_request()/verify_view_request()); cast to int.
		return max( 0, (int) wp_unslash( isset( $_POST[ $key ] ) ? $_POST[ $key ] : 0 ) );
	}

	/**
	 * Read a user-typed major-unit amount from $_POST and convert it to integer
	 * cents with the given currency, sending a 400 and returning null when the
	 * format is invalid.
	 *
	 * THE server-side half of the money ingress. The browser posts what the user
	 * typed and nothing else: it validates the format so the error is immediate,
	 * but it does no arithmetic, so the read and write directions cannot be
	 * changed independently. Making one of them currency-aware on its own turns
	 * a lossless round-trip into `2000 -> "20" -> 20`, destroying 99% of a
	 * record's value on ANY save -- including one that only edited a name.
	 *
	 * A negative amount needs no separate rejection here, unlike the integer
	 * fields reject_negative_post_int() guards: the format rule has no sign
	 * branch, so "-5" is malformed and returns null rather than folding to 0.
	 *
	 * @since 1.2.34
	 * @param string $key      POST key holding the major-unit amount.
	 * @param string $currency ISO 4217 code from the same request.
	 * @return int|null Integer cents, or null when an error was already sent (caller must return immediately).
	 */
	private static function post_amount_cents( string $key, string $currency ) {
		$cents = sadanalytics_amount_to_cents( self::post( $key, 'sanitize_text_field' ), $currency );
		if ( null === $cents ) {
			self::send_invalid_amount_error();
		}
		return $cents;
	}

	/**
	 * Send the one shared "that is not a number we can read" 400.
	 *
	 * Two callers reach it -- post_amount_cents() for a field read straight off
	 * $_POST, and handle_save_settings() for the target nested under
	 * $_POST['settings'] -- and they must not drift apart on the code or the
	 * wording, since the message names the accepted format.
	 *
	 * @since 1.2.34
	 * @return void
	 */
	private static function send_invalid_amount_error(): void {
		self::send_error(
			'invalid_amount',
			__( 'Enter an amount as digits with an optional decimal point, for example 1500 or 1,500.00.', 'sad-subscription-analytics' ),
			400
		);
	}

	/**
	 * Send a 400 error and return true when $_POST[$key] is PRESENT and
	 * parses to a negative integer; returns false (sends nothing) otherwise.
	 *
	 * post_int()'s max( 0, ... ) fold is correct everywhere 0 means "invalid
	 * id" -- but the sync-status endpoint gives 0 its own distinct legitimate
	 * meaning ("no job id supplied, use the current sync"), so silently folding
	 * a negative post straight to that SAME 0 would apply a different valid
	 * outcome instead of rejecting malformed input. Call this BEFORE post_int()
	 * at that call site only; every other caller is unaffected by this method's
	 * existence.
	 *
	 * @since 1.2.33
	 * @since 1.2.34 The target-MRR endpoint no longer calls this. It reads a
	 *               typed amount, not an integer, and post_amount_cents()
	 *               rejects "-5" as a malformed FORMAT.
	 * @param string $key           POST key to check.
	 * @param string $error_code    send_error() code when negative.
	 * @param string $error_message send_error() message when negative.
	 * @return bool True when a negative value was found and an error was sent (caller must return immediately).
	 */
	private static function reject_negative_post_int( string $key, string $error_code, string $error_message ): bool {
		if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified upstream (verify_request()/verify_view_request()).
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified upstream (verify_request()/verify_view_request()); cast to int.
		if ( (int) wp_unslash( $_POST[ $key ] ) >= 0 ) {
			return false;
		}
		self::send_error( $error_code, $error_message, 400 );
		return true;
	}

	/**
	 * Resolve the provider for the request, sending a JSON error if absent or unknown.
	 *
	 * @since 1.0.0
	 * @return SadAnalytics_Provider_Interface|null Provider instance, or null when an error was sent.
	 */
	private static function resolve_provider_from_request() {
		$type = self::post( 'provider_type', 'sanitize_key' );
		if ( '' === $type ) {
			self::send_error( 'missing_provider', __( 'Provider type is required.', 'sad-subscription-analytics' ), 400 );
			return null;
		}
		$provider = sadanalytics()->provider_manager->get_provider( $type );
		if ( ! $provider ) {
			self::send_error( 'unknown_provider', __( 'Unknown provider.', 'sad-subscription-analytics' ), 400 );
			return null;
		}
		return $provider;
	}

	/**
	 * End a fragment with a full stop so it can be embedded mid-sentence.
	 *
	 * Both exempted-accounts failure messages wrap a WP_Error message from
	 * another layer and then continue with "Save again to retry...". Those
	 * inner messages carry a raw MySQL error and do not end in punctuation, so
	 * the wrapped result read as a run-on. Applied to both, not one: they are
	 * the same sentence shape two lines apart, and fixing one would leave a
	 * twin to drift from.
	 *
	 * Already-punctuated text is returned unchanged, so an inner message that
	 * grows a full stop later does not end up with two.
	 *
	 * @since 1.2.38
	 * @param string $text Fragment to terminate.
	 * @return string The fragment, ending in sentence punctuation.
	 */
	private static function end_sentence( string $text ): string {
		$text = rtrim( $text );
		if ( '' === $text ) {
			return $text;
		}
		return ( false === strpos( '.!?', substr( $text, -1 ) ) ) ? $text . '.' : $text;
	}

	/**
	 * Convenience wrapper around wp_send_json_error() with a code + message + HTTP status.
	 *
	 * @since 1.0.0
	 * @param string $code        Machine-readable error code.
	 * @param string $message     Human-readable error message.
	 * @param int    $http_status HTTP status code.
	 * @return void
	 */
	private static function send_error( string $code, string $message, int $http_status ): void {
		wp_send_json_error( array( 'message' => $message, 'code' => $code ), $http_status );
	}

	/**
	 * HTTP status handle_confirm_detected_subscription() returns for a given
	 * fetch_detected_subscription() error code: 404 when the row is missing,
	 * 400 when it exists but is not a detected pattern.
	 *
	 * A SEAM, not decoration. This was an inline ternary until review pointed
	 * out that nothing could see it: wp_send_json() only calls status_header()
	 * inside `if ( ! headers_sent() )`, and under PHPUnit headers_sent() is
	 * already true, so no test can observe the status an endpoint actually
	 * returned. Replacing the ternary with a bare 400 left every test green.
	 * Extracting it makes the mapping directly assertable.
	 *
	 * handle_mark_as_one_time() deliberately does NOT use this: it has always
	 * answered 400 for both codes. That asymmetry is preserved rather than
	 * normalised, because changing a returned status is an API change.
	 *
	 * @since 1.2.33
	 * @param string $code A self::ERROR_* code.
	 * @return int HTTP status.
	 */
	private static function detected_error_status( string $code ): int {
		return self::ERROR_NOT_FOUND === $code ? 404 : 400;
	}

	/**
	 * Fetch a subscription row and verify it is still a DETECTED pattern.
	 *
	 * The guard behind both endpoints that act on a detected pattern:
	 * handle_confirm_detected_subscription() (promotes it to NATIVE) and
	 * handle_mark_as_one_time() (deletes it and resets its payments). Each had
	 * its own copy of the SELECT plus the same two rejections.
	 *
	 * Returns WP_Error rather than terminating, because one caller runs inside
	 * a SadAnalytics_DB_Helper::transaction() closure where returning the error is what
	 * triggers the rollback; the other converts it with send_error(). Callers
	 * therefore keep ownership of the HTTP status, which is not the same at both
	 * (confirm answers 404 for a missing row, dismiss answers 400).
	 *
	 * The column list is the UNION of what the two copies selected -- the
	 * dismiss copy's 7 were already a strict subset of confirm's 11. Selecting
	 * the superset costs nothing (same row, same single query) and cannot change
	 * the sadanalytics_subscription_deleted hook payload, which is built key by key from
	 * customer_id and provider_id rather than spread from this row.
	 *
	 * @since 1.2.33
	 * @param int $subscription_id Local subscription id.
	 * @return array|WP_Error The row as an associative array, or WP_Error with
	 *                        code self::ERROR_NOT_FOUND / ERROR_NOT_DETECTED.
	 */
	private static function fetch_detected_subscription( int $subscription_id ) {
		global $wpdb;

		$subs_tbl = SadAnalytics_DB_Helper::table( 'subscriptions' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name comes from SadAnalytics_DB_Helper::table(); every value is a $wpdb->prepare() placeholder.
		$sub = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, provider_id, customer_id, source, amount, currency,
				        interval_days, monthly_amount, started_at, status, updated_at
				   FROM {$subs_tbl}
				  WHERE id = %d",
				$subscription_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! $sub ) {
			return new WP_Error( self::ERROR_NOT_FOUND, __( 'Subscription not found.', 'sad-subscription-analytics' ) );
		}

		if ( SadAnalytics_Subscription_Source::DETECTED !== $sub['source'] ) {
			return new WP_Error( self::ERROR_NOT_DETECTED, __( 'Subscription is not a detected pattern.', 'sad-subscription-analytics' ) );
		}

		return $sub;
	}

	/**
	 * Produce a display-safe masked version of an API key.
	 *
	 * @since 1.0.0
	 * @param string $key Plaintext API key.
	 * @return string e.g. "sk_test_••••••••3fZA"
	 */
	public static function mask_api_key( string $key ): string {
		$len = strlen( $key );
		if ( $len <= 12 ) {
			return str_repeat( '•', $len );
		}
		return substr( $key, 0, 8 ) . '••••••••' . substr( $key, -4 );
	}

	/**
	 * Encrypt a submitted exchange rate API key, or preserve the existing stored value.
	 *
	 * @since 1.0.0
	 * @param string $submitted Raw value from $_POST (unsanitised).
	 * @param string $existing  Currently stored value (may already be encrypted).
	 * @return string|WP_Error Encrypted key or existing value; WP_Error on encryption failure.
	 */
	private static function prepare_exchange_key( string $submitted, string $existing ) {
		$clean = sanitize_text_field( $submitted );
		if ( '' === $clean ) {
			return $existing;
		}
		return sadanalytics()->encryption->encrypt( $clean );
	}

	/**
	 * After a save that set a new exchange-rate key on a multi-currency site,
	 * fetch rates at once. The Settings form sends the key field empty unless a
	 * new key was typed, so an ordinary save leaves the stored key unchanged and
	 * fetches nothing.
	 *
	 * @since 1.3.0
	 * @param array $old Settings before the save.
	 * @param array $new Settings as saved.
	 * @return true|WP_Error|null Null when nothing was attempted; otherwise
	 *                            SadAnalytics_Sync_Manager::refresh_exchange_rates()'s result.
	 */
	private static function refresh_rates_for_new_key( array $old, array $new ) {
		$new_key = isset( $new['freecurrencyapi_key'] ) ? (string) $new['freecurrencyapi_key'] : '';
		$old_key = isset( $old['freecurrencyapi_key'] ) ? (string) $old['freecurrencyapi_key'] : '';
		if ( '' === $new_key || $new_key === $old_key || empty( $new['multi_currency_detected'] ) || ! sadanalytics()->sync_manager ) {
			return null;
		}
		return sadanalytics()->sync_manager->refresh_exchange_rates();
	}

	// -------------------------------------------------------------------------
	// Phase 14 — customer drawer detail endpoint.
	// -------------------------------------------------------------------------

	/**
	 * Customer drawer detail endpoint — full profile payload for
	 * SadAnalytics.CustomerDrawer.open(). Two SadAnalytics-table SELECTs, q1 and q2 below, plus
	 * one providers-table read when the provider memo is cold — see
	 * add_customer_urls(), which is where that read is issued.
	 *
	 * q1: customer + LEFT JOIN to ALL subscriptions (every status — active,
	 *     trialing, past_due, paused, cancelled — so the rollup section and
	 *     cancellation-reasons section share one query) + LTV scalar subquery
	 *     + a 90-day failed-payment-count scalar subquery (drives the risk
	 *     signals insight; same shape as the LTV subquery, so no extra query)
	 *     + LEFT JOIN to wp_users + provider_type.
	 * q2: last 20 payments ordered by payment_date DESC.
	 *
	 * Tenure / reactivation-history / risk-signal "insights" are pure PHP
	 * computed from q1's already-fetched subscription rows by
	 * SadAnalytics_Customer_Insights — no extra query.
	 *
	 * @since 1.0.0
	 * @since 1.2.30 Adds the insights payload (tenure, reactivations, signals).
	 * @since 1.2.33 Each signal's `count` is a number_format_i18n() display
	 *               string; `count_raw` carries the same value as an
	 *               untouched int so a template-side singular/plural check
	 *               has a type it can trust instead of comparing a number
	 *               against a formatted string (fix round 1, task 35).
	 * @return void
	 */
	public static function handle_get_customer_detail(): void {
		self::verify_view_request();

		$customer_id = self::post_int( 'customer_id' );
		if ( $customer_id <= 0 ) {
			self::send_error( 'invalid_customer_id', __( 'Invalid customer ID.', 'sad-subscription-analytics' ), 400 );
			return;
		}

		global $wpdb;
		$customers_tbl = SadAnalytics_DB_Helper::table( 'customers' );
		$subs_tbl      = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$payments_tbl  = SadAnalytics_DB_Helper::table( 'payments' );
		$providers_tbl = SadAnalytics_DB_Helper::table( 'providers' );

		// q1 — customer + all subs (unrestricted by status) + LTV + matched WP user.
		$st_failed = SadAnalytics_Payment_Status::FAILED;
		// Net-of-refund per succeeded payment (@since 1.2.33 -- refunded_amount
		// is the single source of truth, not a distinct status). Shared with
		// SadAnalytics_Report_Customers::select_expressions()'s ltv column so both LTV
		// surfaces can never disagree.
		$ltv_sum = SadAnalytics_Payment_Status::net_ltv_sum_sql( 'p2.status', 'p2.amount', 'p2.refunded_amount' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table names come from SadAnalytics_DB_Helper::table() and $wpdb->users, the LTV sum from SadAnalytics_Payment_Status::net_ltv_sum_sql() over fixed column names, and the failed status from a class constant; the customer ID is a $wpdb->prepare() placeholder.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					c.id AS customer_id, c.email, c.name, c.provider_id, c.wp_user_id,
					c.user_match_source, c.currency AS customer_currency,
					c.provider_customer_id, c.created_at, c.referral_source,
					COALESCE(u.display_name, '') AS wp_display_name,
					COALESCE(u.user_email, '')  AS wp_user_email,
					COALESCE(pr.provider_type, '') AS provider_type,
					(SELECT {$ltv_sum} FROM {$payments_tbl} p2 WHERE p2.customer_id = c.id) AS ltv_cents,
					(SELECT COUNT(*) FROM {$payments_tbl} p4
					  WHERE p4.customer_id = c.id AND p4.status = '{$st_failed}'
					    AND p4.payment_date >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 90 DAY)) AS failed_90d,
					s.id AS sub_id,
					s.provider_subscription_id, s.plan_name,
					s.status AS sub_status, s.source AS sub_source,
					s.amount AS sub_amount, s.monthly_amount, s.currency AS sub_currency,
					s.interval_unit, s.interval_count,
					s.started_at, s.ended_at, s.cancelled_at,
					s.cancel_at_period_end, s.cancel_at,
					s.cancellation_reason, s.metadata AS sub_metadata
				FROM {$customers_tbl} c
				LEFT JOIN {$subs_tbl} s ON s.customer_id = c.id
				LEFT JOIN {$providers_tbl} pr ON pr.id = c.provider_id
				LEFT JOIN {$wpdb->users} u ON u.ID = c.wp_user_id
				WHERE c.id = %d
				ORDER BY s.started_at DESC, s.id DESC",
				$customer_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $rows ) ) {
			self::send_error( 'customer_not_found', __( 'Customer not found.', 'sad-subscription-analytics' ), 404 );
			return;
		}

		$first    = $rows[0];
		$customer = array(
			'id'                   => (int) $first['customer_id'],
			'email'                => (string) $first['email'],
			'name'                 => (string) ( $first['name'] ?? '' ),
			'provider_id'          => (int) $first['provider_id'],
			'provider_type'        => (string) $first['provider_type'],
			'provider_customer_id' => (string) $first['provider_customer_id'],
			'wp_user_id'           => $first['wp_user_id'] ? (int) $first['wp_user_id'] : null,
			'wp_display_name'      => (string) $first['wp_display_name'],
			'wp_user_email'        => (string) $first['wp_user_email'],
			'currency'             => (string) $first['customer_currency'],
			'ltv_cents'            => (int) $first['ltv_cents'],
			'created_at'           => (string) $first['created_at'],
			'referral_source'      => (string) ( $first['referral_source'] ?? '' ),
		);

		$customer = self::add_customer_urls( $customer );

		// Split subscriptions into active-rollup vs cancelled buckets.
		$active_subs    = array();
		$cancelled_subs = array();
		$has_detected   = false;
		$all_sub_rows   = array(); // Stripped-down rows for SadAnalytics_Customer_Insights (tenure/reactivations/signals).
		foreach ( $rows as $r ) {
			if ( null === $r['sub_id'] ) {
				continue; // LEFT JOIN sentinel — customer has no subs.
			}
			$sub_data = array(
				'id'                       => (int) $r['sub_id'],
				'provider_subscription_id' => (string) $r['provider_subscription_id'],
				'plan_name'                => (string) $r['plan_name'],
				'status'                   => (string) $r['sub_status'],
				'status_label'             => SadAnalytics_Subscription_Status::label_for( $r['sub_status'] ),
				'source'                   => (string) $r['sub_source'],
				'is_detected'              => ( SadAnalytics_Subscription_Source::DETECTED === $r['sub_source'] ),
				'amount_cents'             => (int) $r['sub_amount'],
				'monthly_amount_cents'     => (int) $r['monthly_amount'],
				'currency'                 => (string) $r['sub_currency'],
				'monthly_amount_display'   => sadanalytics_format_currency( (int) $r['monthly_amount'], (string) $r['sub_currency'] ),
				'interval_unit'            => (string) $r['interval_unit'],
				'interval_count'           => (int) $r['interval_count'],
				'interval_label'           => SadAnalytics_Subscription_Source::DETECTED === $r['sub_source']
					? SadAnalytics_Pattern_Detector::format_interval_label( (int) $r['interval_count'] )
					: '',
				'amount_display'           => SadAnalytics_Subscription_Source::DETECTED === $r['sub_source']
					? sadanalytics_format_currency( (int) $r['sub_amount'], (string) $r['sub_currency'] )
					: '',
				'started_at'               => (string) $r['started_at'],
				'cancelled_at'             => $r['cancelled_at'] ? (string) $r['cancelled_at'] : null,
				'cancel_at_period_end'     => ! empty( $r['cancel_at_period_end'] ),
				'cancel_at'                => $r['cancel_at'] ? (string) $r['cancel_at'] : null,
				'cancellation_reason'      => $r['cancellation_reason'] ? (string) $r['cancellation_reason'] : null,
			);
			if ( $sub_data['is_detected'] ) {
				$has_detected = true;
			}
			if ( SadAnalytics_Subscription_Status::CANCELLED === $r['sub_status'] ) {
				$cancelled_subs[] = $sub_data;
			} else {
				// Every non-cancelled state — active, trialing, past_due,
				// paused, and anything a provider adds later — surfaces in the
				// active list. This used to test membership of a hand-listed
				// $active_states set first, but that branch's body was
				// character-identical to this one, so the set could never change
				// the outcome: a fifth copy of ACTIVE_STATUSES, spelled with
				// constants so no literal scan could see it, deciding nothing.
				$active_subs[] = $sub_data;
			}
			$all_sub_rows[] = array(
				'started_at'           => $sub_data['started_at'],
				'cancelled_at'         => $sub_data['cancelled_at'],
				'status'               => $sub_data['status'],
				'cancel_at_period_end' => $sub_data['cancel_at_period_end'],
				'cancel_at'            => $sub_data['cancel_at'],
			);
		}

		$insights = self::build_customer_insights( $all_sub_rows, $first );

		$cancel_reasons_list = self::collect_cancellation_reasons( $cancelled_subs );

		$payments_out = self::collect_recent_payments( $customer_id, $payments_tbl );

		// LTV display (signed format consistent with payments).
		$customer['ltv_display'] = sadanalytics_format_currency( $customer['ltv_cents'], $customer['currency'] ?: 'USD' );

		wp_send_json_success( array(
			'customer'            => $customer,
			'active_subs'         => $active_subs,
			'cancelled_subs'      => $cancelled_subs,
			'cancel_reasons'      => $cancel_reasons_list,
			'payments'            => $payments_out,
			'has_detected'        => $has_detected,
			'insights'            => $insights,
		) );
	}

	/**
	 * Add the two derived URL fields to a shaped customer row.
	 *
	 * ⚠ THE BLOCK THIS CAME FROM MUTATES $customer, AND THAT IS THE WHOLE
	 * POINT -- the method itself does not: it takes the row by value and
	 * returns it. Both fields are written INTO the row, which the response
	 * assembly then sends. An earlier dataflow scan reported the block as
	 * assigning nothing (it counted a subscript write as a read), and
	 * extracting it as a `void` method taking $customer BY VALUE would have
	 * dropped both fields from the drawer with every suite green.
	 *
	 * ⚠ This is also the one shaper that CAN issue a query:
	 * get_provider_instance() reads the providers table on a memo miss. It is
	 * unchanged by the extraction, and it is the read that
	 * handle_get_customer_detail()'s docblock counts on top of q1 and q2.
	 *
	 * @since 1.2.34
	 * @param array $customer Shaped customer row.
	 * @return array The same row with wp_edit_url and provider_customer_url set.
	 */
	private static function add_customer_urls( array $customer ): array {
		// Both URLs go through esc_url_raw(), which refuses unsafe schemes such as
		// javascript:, because the drawer template prints them into href attributes.
		// Edit-user URL (only when matched).
		$customer['wp_edit_url'] = $customer['wp_user_id']
			? esc_url_raw( (string) get_edit_user_link( $customer['wp_user_id'] ) )
			: '';

		// Provider customer URL (Stripe Dashboard etc.).
		$customer['provider_customer_url'] = '';
		if ( '' !== $customer['provider_customer_id'] && $customer['provider_id'] > 0 ) {
			$provider = sadanalytics()->provider_manager->get_provider_instance( $customer['provider_id'] );
			if ( $provider ) {
				$customer['provider_customer_url'] = esc_url_raw( (string) $provider->get_customer_url( $customer['provider_customer_id'] ) );
			}
		}

		return $customer;
	}

	/**
	 * Build the drawer insights block: tenure, reactivation history and risk
	 * signals, formatted for display.
	 *
	 * Runs no SQL of its own, working over rows q1 already fetched. ⚠ Not
	 * strictly "pure": its first statement reads the `date_format` option,
	 * which is autoloaded and so costs nothing on a warm request. The moved
	 * comment below states the no-extra-query property of the BLOCK; this
	 * line is about the METHOD, and neither is what bounds the endpoint.
	 *
	 * @since 1.2.34
	 * @param array $all_sub_rows Every subscription row for the customer.
	 * @param array $first        The first q1 row, carrying customer columns.
	 * @return array Insights payload.
	 */
	private static function build_customer_insights( array $all_sub_rows, array $first ): array {
		// Insights (tenure, reactivation history, risk signals) — pure PHP over
		// the rows already fetched by q1, no extra query. Dates are formatted
		// server-side so the drawer template stays dumb.
		$date_format = get_option( 'date_format' );
		$now         = sadanalytics_now_utc();
		$insights    = array(
			'tenure_label'  => SadAnalytics_Report_Cell::format_tenure( SadAnalytics_Customer_Insights::tenure_days( $all_sub_rows, $now ) ),
			'reactivations' => SadAnalytics_Customer_Insights::reactivation_gaps( $all_sub_rows ),
			'signals'       => SadAnalytics_Customer_Insights::risk_signals( $all_sub_rows, (int) $first['failed_90d'], $now ),
		);
		foreach ( $insights['reactivations'] as &$gap ) {
			$gap['left']     = date_i18n( $date_format, strtotime( $gap['left'] . ' UTC' ) );
			$gap['returned'] = date_i18n( $date_format, strtotime( $gap['returned'] . ' UTC' ) );
		}
		unset( $gap );
		foreach ( $insights['signals'] as &$signal ) {
			if ( null !== $signal['date'] ) {
				$signal['date'] = date_i18n( $date_format, strtotime( $signal['date'] . ' UTC' ) );
			}
			// SadAnalytics_Customer_Insights returns a raw int so it stays pure and
			// WordPress-free; formatting belongs here, alongside the dates.
			// `count` becomes a locale-formatted DISPLAY STRING (e.g. "1,234"),
			// same as every other pre-formatted field in this payload -- the
			// drawer template stays dumb and just interpolates it. `count_raw`
			// carries the untouched int alongside it specifically so the
			// template's singular/plural branch has a value it can compare
			// with a real, trustworthy `===`: comparing the number 1 against
			// the STRING "1" that `count` had become is exactly what made the
			// singular branch unreachable for every count, including 1 (fix
			// round 1 of task 35 -- found only by seeding real failed-payment
			// data and reading the rendered drawer, not by code review, which
			// had verified the (int) cast at the signal's SOURCE in
			// SadAnalytics_Customer_Insights::risk_signals() and correctly judged that
			// sound without following the value on to where it is formatted).
			if ( null !== $signal['count'] ) {
				$signal['count_raw'] = (int) $signal['count'];
				$signal['count']     = number_format_i18n( $signal['count_raw'] );
			} else {
				$signal['count_raw'] = null;
			}
		}
		unset( $signal );

		return $insights;
	}

	/**
	 * Roll cancelled subscriptions up into a reason => count list.
	 *
	 * Rows with no cancellation_reason are skipped entirely rather than
	 * bucketed under an empty label.
	 *
	 * @since 1.2.34
	 * @param array $cancelled_subs Cancelled subscription rows.
	 * @return array List of array{reason:string,count:int}.
	 */
	private static function collect_cancellation_reasons( array $cancelled_subs ): array {
		// Cancellation-reason rollup (non-null cancellation_reason only).
		$cancel_reasons = array();
		foreach ( $cancelled_subs as $sub ) {
			if ( ! empty( $sub['cancellation_reason'] ) ) {
				$reason = $sub['cancellation_reason'];
				if ( ! isset( $cancel_reasons[ $reason ] ) ) {
					$cancel_reasons[ $reason ] = 0;
				}
				$cancel_reasons[ $reason ]++;
			}
		}
		$cancel_reasons_list = array();
		foreach ( $cancel_reasons as $reason => $count ) {
			$cancel_reasons_list[] = array( 'reason' => $reason, 'count' => $count );
		}

		return $cancel_reasons_list;
	}

	/**
	 * Fetch and shape the customer's most recent payments (q2 of two).
	 *
	 * Takes the already-derived table name and the customer id, so the shaper
	 * needs no knowledge of the customer row's shape. ⚠ An earlier draft of
	 * this note claimed the signature was what stopped a third query. It is
	 * not: SadAnalytics_DB_Helper::table() is pure string concatenation and issues no
	 * query, so re-deriving the name would have cost nothing. A warning that
	 * marks a guarantee the code does not make is worse than no warning.
	 *
	 * @since 1.2.34
	 * @param int    $customer_id  Local customer id.
	 * @param string $payments_tbl Prefixed payments table name.
	 * @return array Shaped payment rows, newest first.
	 */
	private static function collect_recent_payments( int $customer_id, string $payments_tbl ): array {
		global $wpdb;

		// q2 — last 20 payments.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name is the caller's SadAnalytics_DB_Helper::table( 'payments' ); every value is a $wpdb->prepare() placeholder.
		$payments = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, provider_payment_id, amount, refunded_amount, currency, status,
				        is_subscription_payment, payment_date, product_label
				 FROM {$payments_tbl}
				 WHERE customer_id = %d
				 ORDER BY payment_date DESC
				 LIMIT 20",
				$customer_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$payments_out = array();
		foreach ( (array) $payments as $p ) {
			$signed_cents = SadAnalytics_Payment_Status::signed_amount( $p['amount'], $p['refunded_amount'] );
			// Derived display status, mirroring SadAnalytics_CSV_Export::transactions_select_expressions()'s
			// 'status' expression: a partially/fully refunded row displays as
			// 'refunded' even though status is stored as 'succeeded' (@since
			// 1.2.33 -- refunded_amount is the single source of truth).
			// Without this the badge next to the just-reduced net amount would
			// still read "Succeeded".
			$display_status = ( (int) $p['refunded_amount'] > 0 ) ? SadAnalytics_Payment_Status::REFUNDED : (string) $p['status'];
			$payments_out[] = array(
				'id'                       => (int) $p['id'],
				'provider_payment_id'      => (string) $p['provider_payment_id'],
				'amount_cents'             => $signed_cents,
				'amount_display'           => sadanalytics_format_signed_currency( $signed_cents, (string) $p['currency'] ),
				'currency'                 => (string) $p['currency'],
				'status'                   => $display_status,
				'status_label'             => SadAnalytics_Payment_Status::label_for( $display_status ),
				'is_subscription_payment'  => ! empty( $p['is_subscription_payment'] ),
				'type_label'               => ! empty( $p['is_subscription_payment'] )
					? SadAnalytics_Transaction_Type::label_for( SadAnalytics_Transaction_Type::TYPE_RECURRING )
					: SadAnalytics_Transaction_Type::label_for( SadAnalytics_Transaction_Type::TYPE_SINGLE_PAYMENT ),
				'payment_date'             => (string) $p['payment_date'],
				'product_label'            => $p['product_label'] ? (string) $p['product_label'] : '',
			);
		}

		return $payments_out;
	}

	/**
	 * Assign (or clear, with '') a customer's referral source from the drawer.
	 * Manage-tier — a data mutation, unlike the view-tier drawer read. A thin
	 * verified wrapper: all validation and the write itself live in
	 * SadAnalytics_Referral_Source::assign() so that logic is directly integration-testable.
	 *
	 * ⚠ THE COST IS NOT VISIBLE IN THIS BODY. assign() fires
	 * sadanalytics_customer_referral_changed, and SadAnalytics_Metrics_Calculator::on_referral_changed()
	 * republishes the referral pie metric on it, so grepping this method shows
	 * a write and a cache bump and misses three more queries.
	 *
	 * docs/reference.md 9.5 is the single definition of the AJAX query budget
	 * and carries this endpoint's row. Read the cost THERE. Do not restate it
	 * here: it was restated here once and the restatement was false.
	 * ⚠ This paragraph ALSO used to narrate that "documented exception" had been
	 * falsified because 9.5 found the endpoint inside the budget. That narration
	 * is now itself misleading -- since 1.2.34 the endpoint IS a documented
	 * exception in 9.5 -- which is the same fixing-one-end-of-a-pointer failure
	 * it was written to warn about, committed by the warning.
	 *
	 * @since 1.2.30
	 * @since 1.2.34 The listener above; see reference.md 9.5 for the numbers.
	 * @return void
	 */
	public static function handle_save_customer_referral(): void {
		self::verify_request();
		$customer_id = self::post_int( 'customer_id' );
		$value       = self::post( 'referral_source', 'sanitize_text_field' );
		if ( $customer_id <= 0 ) {
			self::send_error( 'invalid_customer_id', __( 'Invalid customer ID.', 'sad-subscription-analytics' ), 400 );
			return;
		}
		$result = SadAnalytics_Referral_Source::assign( $customer_id, $value );
		if ( is_wp_error( $result ) ) {
			self::send_error( $result->get_error_code(), $result->get_error_message(), 400 );
			return;
		}

		// The tag change affects every Customers report view filtered/grouped by
		// referral source (this feature's whole point); invalidate the report
		// cache so those views never serve a pre-tag payload for up to the 600s
		// TTL. Matches the sibling write-back handlers, e.g.
		// handle_confirm_detected_subscription() below.
		SadAnalytics_Report_Cache::bump_version();

		wp_send_json_success();
	}

	// =========================================================================
	// Phase 15 — Detected subscription write-back.
	// =========================================================================

	/**
	 * Confirm a detected subscription as a real native subscription.
	 *
	 * Flips source from DETECTED → NATIVE and fires sadanalytics_subscription_source_changed.
	 *
	 * Cost: a guard SELECT (issued out of sight, inside
	 * fetch_detected_subscription()) and one UPDATE, both on the subscriptions
	 * table, followed by a report-cache version bump. ⚠ That is NOT the whole
	 * bill and this endpoint is NOT held to the default AJAX budget: the
	 * sadanalytics_subscription_source_changed emitted below reaches
	 * SadAnalytics_Metrics_Calculator::on_source_changed(), which calls
	 * SadAnalytics_Recalc::enqueue_recalc() — an Action Scheduler enqueue, or a
	 * synchronous full metrics recalc on an install where Action Scheduler is
	 * absent. Nothing in this body names Action Scheduler, so grepping the
	 * handler alone reads as cheap; the unbounded part is behind the hook.
	 *
	 * docs/reference.md 9.5 owns the AJAX budget and has the fuller write-up,
	 * but `docs/` is gitignored and excluded from bin/build-release.sh -- a
	 * fresh clone does not have it and an installed plugin never did. Hence the
	 * shape above is carried here rather than delegated.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_confirm_detected_subscription(): void {
		self::verify_request();

		$subscription_id = self::post_int( 'subscription_id' );
		if ( $subscription_id <= 0 ) {
			self::send_error( 'invalid_subscription_id', __( 'Invalid subscription ID.', 'sad-subscription-analytics' ), 400 );
			return;
		}

		// $wpdb is no longer needed here: the guard SELECT moved into
		// fetch_detected_subscription() and the write goes through
		// SadAnalytics_DB_Helper::update_row(). $subs_tbl is still passed to that call.
		$subs_tbl = SadAnalytics_DB_Helper::table( 'subscriptions' );

		// q1 — guard SELECT: fetch subscription to verify it is currently DETECTED.
		$sub = self::fetch_detected_subscription( $subscription_id );
		if ( is_wp_error( $sub ) ) {
			self::send_error( $sub->get_error_code(), $sub->get_error_message(), self::detected_error_status( $sub->get_error_code() ) );
			return;
		}

		$now         = sadanalytics_now_utc();
		$provider_id = (int) $sub['provider_id'];

		// q2 — UPDATE source to NATIVE. Guard SELECT above already confirmed DETECTED;
		// the short code path between guard and update makes a race benign (both
		// concurrent updates produce the same final state: NATIVE).
		$updated = SadAnalytics_DB_Helper::update_row(
			$subs_tbl,
			array(
				'source'     => SadAnalytics_Subscription_Source::NATIVE,
				'updated_at' => $now,
			),
			$subscription_id
		);

		if ( is_wp_error( $updated ) ) {
			self::send_error( $updated->get_error_code(), $updated->get_error_message(), 500 );
			return;
		}

		/**
		 * Fires when a subscription's source flag is changed.
		 *
		 * @since 1.0.0
		 * @param array $payload     { subscription_id, from_source, to_source, customer_id }
		 * @param int   $provider_id Provider ID.
		 */
		do_action( 'sadanalytics_subscription_source_changed', array(
			'subscription_id' => $subscription_id,
			'from_source'     => SadAnalytics_Subscription_Source::DETECTED,
			'to_source'       => SadAnalytics_Subscription_Source::NATIVE,
			'customer_id'     => (int) $sub['customer_id'],
		), $provider_id );

		// Build updated_row in-memory from guard fetch + new fields — no second SELECT.
		$updated_row = array_merge( $sub, array(
			'source'     => SadAnalytics_Subscription_Source::NATIVE,
			'updated_at' => $now,
		) );

		// The detected -> native flip changes report lists, summary cards, and
		// dashboard flow bands; invalidate the report cache so they never serve the
		// pre-flip payload (matches SadAnalytics_Manual_Entry::after_mutation()).
		SadAnalytics_Report_Cache::bump_version();

		wp_send_json_success( array(
			'subscription_id' => $subscription_id,
			'new_source'      => SadAnalytics_Subscription_Source::NATIVE,
			'updated_row'     => $updated_row,
		) );
	}

	/**
	 * Mark a detected subscription as one-time payments (dismiss the pattern).
	 *
	 * Deletes the synthetic subscription row, resets linked payments, and
	 * inserts a tombstone so re-detection skips this pattern on future syncs.
	 * The payments UPDATE, the tombstone INSERT and the subscription DELETE are
	 * wrapped in a single MySQL transaction. ⚠ NOT EVERYTHING THIS ENDPOINT
	 * WRITES IS: the report-cache version bump runs after the commit, and so does
	 * whatever the `sadanalytics_subscription_deleted` hook reaches — neither is rolled
	 * back if a later step fails. An earlier version of this line said "Every DB
	 * write is wrapped in a single MySQL transaction", a universal quantifier
	 * written over a set this same docblock goes on to describe as having
	 * exceptions. ⚠ The correction to it then named the cache bump as though it
	 * were the only one; it is not, which is why the exceptions are described by
	 * KIND here rather than counted.
	 *
	 * Cost, inside that transaction: a guard SELECT (issued out of sight, inside
	 * fetch_detected_subscription()), a payment-id pre-fetch SELECT, an UPDATE
	 * resetting the linked payments, the tombstone INSERT and the conditional
	 * DELETE of the subscription row — plus the transaction's own statements,
	 * and a report-cache version bump after it commits. ⚠ NOT held to the
	 * default AJAX budget, for the same out-of-sight reason as
	 * handle_confirm_detected_subscription() above: sadanalytics_subscription_deleted
	 * reaches SadAnalytics_Metrics_Calculator::on_subscription_deleted(), which calls
	 * SadAnalytics_Recalc::enqueue_recalc() — the same Action-Scheduler-or-inline
	 * recalc described there. See that method's docblock for why the shape is
	 * carried here instead of delegated to docs/reference.md 9.5.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_mark_as_one_time(): void {
		self::verify_request();

		$subscription_id = self::post_int( 'subscription_id' );
		if ( $subscription_id <= 0 ) {
			self::send_error( 'invalid_subscription_id', __( 'Invalid subscription ID.', 'sad-subscription-analytics' ), 400 );
			return;
		}

		$current_user_id = get_current_user_id();
		$now             = sadanalytics_now_utc();
		$sub_snapshot    = null; // captured inside transaction for post-commit hook.

		$result = SadAnalytics_DB_Helper::transaction( function () use ( $subscription_id, $current_user_id, $now, &$sub_snapshot ) {
			global $wpdb;

			$subs_tbl     = SadAnalytics_DB_Helper::table( 'subscriptions' );
			$payments_tbl = SadAnalytics_DB_Helper::table( 'payments' );

			// Guard SELECT — verify subscription is DETECTED. Returning the
			// WP_Error straight out of the closure rolls the transaction back,
			// which is exactly what the hand-rolled copy did.
			$sub = self::fetch_detected_subscription( $subscription_id );
			if ( is_wp_error( $sub ) ) {
				return $sub;
			}

			$sub_snapshot = $sub;

			// Pre-fetch payment IDs linked to this subscription (for response payload).
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name comes from SadAnalytics_DB_Helper::table(); every value is a $wpdb->prepare() placeholder.
			$payment_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$payments_tbl} WHERE subscription_id = %d",
					$subscription_id
				)
			);

			// q1 — Reset linked payments to one-off.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$payments_tbl}
					    SET subscription_id = NULL, is_subscription_payment = 0
					  WHERE subscription_id = %d",
					$subscription_id
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

			// q2 — Insert tombstone.
			$tombstone = SadAnalytics_Model_Pattern_Ignore::insert( array(
				'provider_id'        => (int) $sub['provider_id'],
				'customer_id'        => (int) $sub['customer_id'],
				'amount_cents'       => (int) $sub['amount'],
				'currency'           => (string) $sub['currency'],
				'interval_days'      => (int) $sub['interval_days'],
				'ignored_at'         => $now,
				'ignored_by_user_id' => $current_user_id,
			) );

			if ( is_wp_error( $tombstone ) ) {
				return $tombstone;
			}

			// q3 — Delete the synthetic subscription row (conditional source guard).
			$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$subs_tbl,
				array(
					'id'     => $subscription_id,
					'source' => SadAnalytics_Subscription_Source::DETECTED,
				),
				array( '%d', '%s' )
			);

			return array( 'reset_payment_ids' => array_map( 'intval', (array) $payment_ids ) );
		} );

		if ( is_wp_error( $result ) ) {
			self::send_error( $result->get_error_code(), $result->get_error_message(), 400 );
			return;
		}

		if ( $sub_snapshot ) {
			/**
			 * Fires when a subscription row is permanently deleted.
			 *
			 * @since 1.0.0
			 * @param array $payload     { subscription_id, customer_id, reason }
			 * @param int   $provider_id Provider ID.
			 */
			do_action( 'sadanalytics_subscription_deleted', array(
				'subscription_id' => $subscription_id,
				'customer_id'     => (int) $sub_snapshot['customer_id'],
				'reason'          => SadAnalytics_Subscription_Delete_Reason::MARKED_ONE_TIME,
			), (int) $sub_snapshot['provider_id'] );
		}

		// Mark-as-one-time deletes the subscription and resets its payments; invalidate
		// the report cache so lists/cards/flow reflect the removal immediately.
		SadAnalytics_Report_Cache::bump_version();

		wp_send_json_success( array(
			'subscription_id'   => $subscription_id,
			'deleted'           => true,
			'reset_payment_ids' => $result['reset_payment_ids'],
		) );
	}

	/**
	 * Read a whitelisted set of filter parameters from $_GET, sanitised.
	 *
	 * Strict allow-list — keys not in $allowed are dropped. Values are
	 * sanitised with sanitize_text_field + wp_unslash; array values are
	 * skipped. The report page and SadAnalytics Pro's CSV export read the URL through
	 * it; collect_post_filters() is the same loop over $_POST, for the AJAX
	 * report endpoint.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Reads $_GET key by key, never the whole array.
	 * @param string[] $allowed Whitelisted GET parameter names.
	 * @return array<string,string>
	 */
	public static function collect_get_filters( array $allowed ): array {
		$out = array();
		foreach ( $allowed as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified upstream (verify_request()/verify_view_request() or page-level capability check).
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$out[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
			}
		}
		return $out;
	}

	/**
	 * Acknowledge an onboarding wizard step transition, and persist the per-user
	 * skip flag when the wizard is dismissed or the first sync is kicked off.
	 *
	 * Contract: the client POSTs step transitions so it can await a round-trip,
	 * but the server persists NOTHING about the step. Completion is derived from
	 * live site state by SadAnalytics_Onboarding_State, so the only write is the per-user
	 * "skip auto-open" flag, and only when the POST carries
	 * SadAnalytics_Onboarding_State::POST_KEY_COMPLETE.
	 * ⚠ This block previously specified a REQUIRED `step` parameter and two
	 * error codes, missing_step and invalid_step. The body has never read a
	 * step, and neither code exists anywhere in the plugin.
	 *
	 * Cost: no SadAnalytics-table query on any path. The only write is a single
	 * SadAnalytics_User_Pref::save() — an update_user_meta() against wp_usermeta — and
	 * only on the branch that sets the skip flag. ⚠ docs/reference.md 9.5 has a
	 * row for this endpoint, but that row still prices TWO SadAnalytics_User_Pref::save()
	 * calls, one of them for a step this body does not persist; the body below
	 * is the oracle. (`docs/` is gitignored and excluded from
	 * bin/build-release.sh, so it is not available to a fresh clone or an
	 * installed plugin either way.)
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_onboarding_update_state(): void {
		self::verify_request();

		// Completion is derived from real site state (SadAnalytics_Onboarding_State), so
		// the only thing this endpoint persists is the per-user "skip auto-open
		// for this session" flag — set when the wizard is dismissed (× close) or
		// after the initial sync is kicked off. Step transitions still POST here
		// (so the client can await the round-trip) but need no server state.
		$skip = ! empty( $_POST[ SadAnalytics_Onboarding_State::POST_KEY_COMPLETE ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request() above.

		if ( $skip ) {
			SadAnalytics_User_Pref::save( get_current_user_id(), SadAnalytics_User_Pref::KEY_ONBOARDING_SKIPPED, '1' );
		}

		wp_send_json_success();
	}

	/**
	 * AJAX: complete the onboarding trial-roles step (save or skip).
	 *
	 * Thin: verify, unslash, delegate the write to SadAnalytics_Onboarding_Wizard. The
	 * load-bearing sanitize is the eligible-role whitelist inside
	 * persist_trial_roles_onboarding() (via sadanalytics_sanitize_trial_roles()).
	 *
	 * @since 1.2.28
	 * @return void
	 */
	public static function handle_complete_trial_roles_step(): void {
		self::verify_request(); // nonce + CAP_MANAGE.

		$skip  = ! empty( $_POST['skip'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request()
		$roles = ( isset( $_POST['roles'] ) && is_array( $_POST['roles'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request()
			? array_map( 'sanitize_key', wp_unslash( $_POST['roles'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request() above
			: array();

		// persist_trial_roles_onboarding() also whitelists via sadanalytics_sanitize_trial_roles().
		SadAnalytics_Onboarding_Wizard::persist_trial_roles_onboarding( $roles, $skip );

		wp_send_json_success();
	}

	/**
	 * AJAX: save (or clear) the monthly recurring-revenue target.
	 *
	 * Shared by the hero "set a target" modal (plain call) and the onboarding
	 * step (`onboarding=1`). The onboarding branch delegates to
	 * SadAnalytics_Onboarding_Wizard::persist_target_mrr_onboarding(), which applies the
	 * same sadanalytics_persist_target_mrr() and also writes the onboarding
	 * step-completion option -- one endpoint, no drift between the two writers.
	 * The plain path calls the single persisting writer sadanalytics_persist_target_mrr()
	 * -- no reschedule side effects, same shape as
	 * handle_complete_trial_roles_step()'s plain-endpoint sibling.
	 *
	 * @since 1.2.30
	 * @return void
	 */
	public static function handle_save_target_mrr(): void {
		self::verify_request(); // nonce + CAP_MANAGE.

		$onboarding = ! empty( $_POST['onboarding'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request()
		$skip       = $onboarding && ! empty( $_POST['skip'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request()

		// The target arrives in MAJOR units and is converted here with the site's
		// majority currency -- the same currency it is later compared against
		// when the progress bar is drawn, which is what a currency-blind x100
		// got wrong on a zero-decimal site.
		//
		// ⚠ AN ABSENT FIELD IS REJECTED, NOT TREATED AS EMPTY. An empty STRING is
		// the documented command "clear the target"; an absent key is a caller
		// that does not know what this endpoint wants, and folding the two
		// together would destroy a stored target on a request that never
		// mentioned it. That distinction became load-bearing when this task
		// renamed the field: a cached older admin-dashboard.js still posting
		// `target_mrr_cents` would otherwise land on the destructive path
		// instead of erroring. handle_save_settings() already gates the same way,
		// through its presence-gated merge.
		//
		// Malformed input is likewise rejected rather than folded. A negative
		// needs no separate check -- the format rule has no sign branch, so "-5"
		// is malformed. A skip request never applies $cents at all
		// (persist_target_mrr_onboarding()'s own `if ( ! $skip )` guard), so
		// neither an absent nor a malformed value may block the skip itself.
		$cents = 0;
		if ( ! $skip ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_request() above.
			if ( ! isset( $_POST['target_mrr'] ) ) {
				self::send_invalid_amount_error();
				return;
			}
			$cents = self::post_amount_cents( 'target_mrr', sadanalytics_get_majority_currency() );
			if ( null === $cents ) {
				return;
			}
		}

		if ( $onboarding ) {
			SadAnalytics_Onboarding_Wizard::persist_target_mrr_onboarding( $cents, $skip );
			wp_send_json_success();
			return;
		}

		sadanalytics_persist_target_mrr( $cents );

		wp_send_json_success();
	}

	/**
	 * Send a test digest email immediately to the configured recipients.
	 *
	 * Max DB queries: 5 (builder path; +1 for the cached comparison-bundle read
	 * added in 1.2.24, +1 for the gap-detector read added at 1A.22 -- see
	 * SadAnalytics_Email_Digest_Builder::build()) — Phase 18 explicit AJAX budget exception.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_send_test_digest(): void {
		self::verify_request();

		$recipients = SadAnalytics_Email_Digest::configured_recipients();
		if ( empty( $recipients ) ) {
			self::send_error( 'no_recipients', __( 'No valid recipient email addresses configured.', 'sad-subscription-analytics' ), 400 );
			return;
		}

		$built   = SadAnalytics_Email_Digest_Builder::build();
		$html    = apply_filters( 'sadanalytics_digest_html',    $built['html'],    $built['payload'], 0 );
		$subject = apply_filters( 'sadanalytics_digest_subject', $built['subject'], $built['payload'], 0 );

		$sent = SadAnalytics_Email_Digest::dispatch( $subject, $html, $recipients );

		if ( $sent ) {
			// Honest by construction: dispatch() mails exactly this list, the
			// first address in To: and the rest as Bcc. Before 1.2.36 it also
			// mailed the site admin unconditionally, whether or not they were
			// on this list, so this payload could understate what was sent.
			wp_send_json_success( array( 'sent_to' => $recipients ) );
			return;
		}
		self::send_error( 'send_failed', __( 'Email could not be sent. Check your server mail configuration.', 'sad-subscription-analytics' ), 500 );
	}

	/**
	 * Return the rendered digest HTML for the settings-page preview iframe.
	 *
	 * JS sets iframe.srcdoc = response.data.html (DOM property, not innerHTML) so
	 * literal quotes in filtered HTML cannot break the srcdoc attribute.
	 *
	 * Max DB queries: 5 (builder path; +1 for the cached comparison-bundle read
	 * added in 1.2.24, +1 for the gap-detector read added at 1A.22 -- see
	 * SadAnalytics_Email_Digest_Builder::build()) — Phase 18 explicit AJAX budget exception.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function handle_preview_digest(): void {
		self::verify_request();

		$built = SadAnalytics_Email_Digest_Builder::build();
		$html  = apply_filters( 'sadanalytics_digest_html', $built['html'], $built['payload'], 0 );

		wp_send_json_success( array( 'html' => $html ) );
	}

	/**
	 * Produce a human-readable status message from a job status string.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 $error: a failed sync states its reason.
	 * @param string $status          Raw status from wp_sadanalytics_sync_jobs.
	 * @param int    $items_processed Items processed so far.
	 * @param string $error           A failed job's reason, sanitized, or ''.
	 * @return string
	 */
	private static function status_message( string $status, int $items_processed, string $error = '' ): string {
		switch ( $status ) {
			case SadAnalytics_Sync_Job::STATUS_PENDING:
				return __( 'Sync queued. Waiting for background runner.', 'sad-subscription-analytics' );
			case SadAnalytics_Sync_Job::STATUS_RUNNING:
				return sprintf(
					/* translators: %d: number of records processed so far */
					_n( 'Syncing… %d record processed.', 'Syncing… %d records processed.', $items_processed, 'sad-subscription-analytics' ),
					$items_processed
				);
			case SadAnalytics_Sync_Job::STATUS_COMPLETED:
				return sprintf(
					/* translators: %d: total number of records synced */
					_n( 'Sync complete. %d record synced.', 'Sync complete. %d records synced.', $items_processed, 'sad-subscription-analytics' ),
					$items_processed
				);
			case SadAnalytics_Sync_Job::STATUS_FAILED:
				// No claim about retries: a bad key fails on its first attempt.
				if ( '' === $error ) {
					return __( 'Sync failed.', 'sad-subscription-analytics' );
				}
				return sprintf(
					/* translators: %s: the reason the sync failed, as a sentence. */
					__( 'Sync failed: %s', 'sad-subscription-analytics' ),
					self::end_sentence( $error )
				);
			case SadAnalytics_Sync_Job::STATUS_CANCELLED:
				return __( 'Sync was cancelled.', 'sad-subscription-analytics' );
			case SadAnalytics_Sync_Job::STATUS_PROCESSING:
				return __( 'Finalizing sync (calculating metrics)…', 'sad-subscription-analytics' );
			default:
				return __( 'No sync job found.', 'sad-subscription-analytics' );
		}
	}
}
