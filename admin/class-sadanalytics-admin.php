<?php
/**
 * Admin functionality.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Admin
 *
 * Handles all admin-related functionality.
 *
 * @since 1.0.0
 */
class SadAnalytics_Admin {

	/**
	 * Top-level admin page slug. Phase 13 spec requires this to remain stable —
	 * renaming would break every `strpos( $screen->id, ... )` guard in admin code.
	 *
	 * @since 1.0.0
	 */
	const PAGE_SLUG = 'sad-subscription-analytics';

	/**
	 * Settings sub-page slug.
	 *
	 * @since 1.0.0
	 */
	const SETTINGS_SLUG = 'sad-subscription-analytics-settings';

	/**
	 * Option key for the per-site review-notice dismissal flag.
	 *
	 * @since 1.0.0
	 */
	const OPTION_REVIEW_DISMISSED = 'sadanalytics_review_dismissed';

	/**
	 * Sticky "this install has completed a sync" flag.
	 *
	 * ⚠ WRITTEN ONLY WHEN TRUE. See has_completed_sync() -- the fact is
	 * monotonic in one direction, so caching a negative would be a defect.
	 *
	 * @since 1.2.34
	 */
	const OPTION_HAS_COMPLETED_SYNC = 'sadanalytics_has_completed_sync';

	/**
	 * One-shot transient set by SadAnalytics_Activator::activate() to trigger the
	 * redirect to the SadAnalytics dashboard (which opens the onboarding wizard) on the
	 * next admin page load.
	 *
	 * @since 1.1.0
	 */
	const TRANSIENT_ACTIVATION_REDIRECT = 'sadanalytics_activation_redirect';

	/**
	 * The admin screens, outside SadAnalytics' own pages, that show its two
	 * site-wide notices ("needs to be configured" and "could not authenticate"):
	 * the Plugins screen only. Both clear themselves once fixed. Not the
	 * Dashboard: the wordpress.org pre-review (2026-11-09) flagged guideline 11,
	 * "plugins should not hijack the admin dashboard".
	 *
	 * @since 1.3.0
	 */
	const SITE_NOTICE_SCREENS = array( 'plugins' );

	/**
	 * Deferred activation-redirect URL. Set when a header redirect is not possible
	 * (output already sent) and printed as a client-side redirect via admin_head.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	private $pending_redirect_url = '';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->init_hooks();
	}

	/**
	 * Initialize admin hooks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function init_hooks() {
		// Menu registration (admin_menu) moved to SadAnalytics_Admin_Pages in Phase 13 M2.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		// Self-healing sync driver: enqueued on ALL admin pages for admins (separate
		// from the SadAnalytics-pages-only guard in enqueue_assets).
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_sync_driver' ) );
		add_filter( 'plugin_action_links_' . SADANALYTICS_PLUGIN_BASENAME, array( $this, 'add_action_links' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_review_notice' ) );
		add_action( 'admin_init', array( $this, 'handle_dismiss_review_get' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_to_onboarding' ) );

		// Keep SadAnalytics pages clean: strip foreign (non-SadAnalytics) admin notices. Runs on
		// in_admin_header, which fires before the admin-notice hooks are printed.
		add_action( 'in_admin_header', array( $this, 'suppress_foreign_notices' ), 0 );
	}

	/**
	 * Hide foreign (non-SadAnalytics) admin notices on SadAnalytics admin pages.
	 *
	 * SadAnalytics pages are an app-like surface; third-party and core notices clutter the
	 * data view and can confuse users (e.g. a WooCommerce Apple Pay warning on the
	 * Dashboard). On SadAnalytics pages only, this removes every callback registered on the
	 * admin-notice hooks whose owner is not SadAnalytics, leaving SadAnalytics' own notices intact,
	 * including the ones Freemius prints through the free plugin's and SadAnalytics Pro's own
	 * notice managers (SadAnalytics_Freemius::OWN_NOTICE_MANAGER_IDS).
	 * SadAnalytics' "not configured" banner renders inline from the page template (not via
	 * these hooks), so it is unaffected.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Keeps the notices Freemius prints through the free plugin's and SadAnalytics Pro's own notice managers.
	 * @return void
	 */
	public function suppress_foreign_notices() {
		if ( ! $this->is_sadanalytics_page() ) {
			return;
		}

		/**
		 * Filters whether SadAnalytics hides foreign (non-SadAnalytics) admin notices on its own pages.
		 *
		 * @since 1.0.0
		 * @param bool $suppress Whether to strip non-SadAnalytics notices. Default true.
		 */
		if ( ! apply_filters( 'sadanalytics_suppress_foreign_notices', true ) ) {
			return;
		}

		global $wp_filter;
		foreach ( array( 'admin_notices', 'all_admin_notices', 'user_admin_notices' ) as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) || ! ( $wp_filter[ $hook ] instanceof WP_Hook ) ) {
				continue;
			}
			$remove = array();
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					if ( isset( $cb['function'] ) && ! self::is_sadanalytics_notice_callback( $cb['function'] ) ) {
						$remove[] = array( $cb['function'], $priority );
					}
				}
			}
			// Remove after collecting so we never mutate the list mid-iteration.
			foreach ( $remove as $item ) {
				remove_action( $hook, $item[0], $item[1] );
			}
		}
	}

	/**
	 * Whether a notice callback belongs to SadAnalytics (and should be preserved).
	 *
	 * SadAnalytics uses named callbacks only: sadanalytics_* functions or methods on SadAnalytics_* classes.
	 * Freemius prints SadAnalytics' notices through its own notice-manager objects, which
	 * SadAnalytics_Freemius::is_own_notice_callback() recognises.
	 * Anything else (other plugins, core nags, anonymous functions) is foreign.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Recognises the free plugin's and SadAnalytics Pro's own Freemius notice managers.
	 * @param string|array $callback The registered callback.
	 * @return bool
	 */
	private static function is_sadanalytics_notice_callback( $callback ) {
		if ( SadAnalytics_Freemius::is_own_notice_callback( $callback ) ) {
			return true;
		}
		if ( is_string( $callback ) ) {
			return 0 === stripos( $callback, 'sadanalytics_' ) || 0 === stripos( $callback, 'sadanalytics\\' );
		}
		if ( is_array( $callback ) && isset( $callback[0] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			return 0 === stripos( $class, 'sadanalytics_' ) || 0 === stripos( $class, 'sadanalytics\\' );
		}
		return false;
	}

	/**
	 * Enqueue admin assets.
	 *
	 * @since 1.0.0
	 * @param string $hook_suffix The current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( ! $this->is_sadanalytics_page( $hook_suffix ) ) {
			return;
		}

		// admin-tokens.css enqueueing moved to SadAnalytics_Admin_Pages in Phase 13 M2
		// (handle 'sadanalytics-admin-tokens'). admin-common.css declares 'sadanalytics-admin-tokens'
		// as a dep, and that dep is NOT a safety net -- it is a hard requirement.
		// ⚠ WP can only resolve a REGISTERED handle. The sole registrar of
		// 'sadanalytics-admin-tokens' is SadAnalytics_Admin_Pages::enqueue_shell_assets(); if that
		// did not run, WP_Dependencies::all_deps() would find the dep missing and
		// SKIP admin-common.css entirely rather than fetch the tokens. So the
		// tokens enqueue over there is load-bearing for this stylesheet, not
		// belt-and-braces. (The two gate on the same
		// hookname set today, so they do not diverge -- the consequence is
		// latent, and deleting the tokens enqueue is what would wake it.)
		wp_enqueue_style(
			'sadanalytics-admin-common',
			SADANALYTICS_PLUGIN_URL . 'assets/css/admin-common.css',
			array( 'sadanalytics-admin-tokens' ),
			sadanalytics_asset_version( 'assets/css/admin-common.css' )
		);


		if ( $this->is_settings_page( $hook_suffix ) ) {
			$this->enqueue_settings_assets();
		}
	}

	/**
	 * Enqueue the sync driver on all admin pages for admins.
	 *
	 * Runs on every admin page (not just SadAnalytics pages) so the browser keeps driving
	 * a running sync even while the admin is on a different page. While the tab
	 * is visible, the driver chains `sadanalytics_sync_advance` requests back to back for
	 * the fastest safe foreground progress; while hidden, the WP heartbeat tick
	 * drives one advance at a time as a background fallback. The script is tiny
	 * and fires only when a sync is active, so the cost on idle pages is
	 * effectively zero.
	 *
	 * @since 1.2.1
	 * @since 1.2.26 Localizes `active` + `foregroundGapMs` for the chained
	 *               foreground driver; drops the now-unused `intervalMs`.
	 * @return void
	 */
	public static function enqueue_sync_driver(): void {
		if ( ! SadAnalytics_Access::current_user_can_manage() ) {
			return;
		}
		wp_enqueue_script(
			'sadanalytics-sync-driver',
			SADANALYTICS_PLUGIN_URL . 'assets/js/sadanalytics-sync-driver.js',
			array( 'jquery', 'heartbeat' ),
			sadanalytics_asset_version( 'assets/js/sadanalytics-sync-driver.js' ),
			true
		);
		wp_localize_script(
			'sadanalytics-sync-driver',
			'sadanalyticsSyncDriver',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'nonce'           => wp_create_nonce( SadAnalytics_Ajax_Handler::NONCE_ACTION ),
				'action'          => SadAnalytics_Ajax_Handler::ACTION_SYNC_ADVANCE,
				'active'          => SadAnalytics_Sync_Reconciler::sync_is_active() ? 1 : 0,
				'foregroundGapMs' => (int) apply_filters( 'sadanalytics_sync_foreground_gap_ms', 500 ),
			)
		);
	}

	/**
	 * Whether the current screen is anywhere inside the SadAnalytics admin area.
	 *
	 * When called with no argument (or null) the method self-resolves the
	 * current screen ID via get_current_screen() — used by SadAnalytics_Onboarding_Wizard
	 * which runs on admin_footer and admin_enqueue_scripts hooks where the hook
	 * suffix is not passed as an argument.
	 *
	 * Existing callers that pass the hook suffix string continue to work unchanged.
	 *
	 * @since 1.0.0
	 * @param string|null $hook_suffix The page hook suffix, or null to auto-detect.
	 * @return bool
	 */
	public function is_sadanalytics_page( $hook_suffix = null ) {
		if ( null === $hook_suffix ) {
			$screen      = get_current_screen();
			$hook_suffix = $screen ? $screen->id : '';
		}
		if ( ! is_string( $hook_suffix ) || '' === $hook_suffix ) {
			return false;
		}
		// Exact-match the hooknames captured by SadAnalytics_Admin_Pages::register_menu()
		// (add_menu_page / add_submenu_page return values). This avoids the old
		// substring-match which would incorrectly return true for any foreign
		// plugin screen whose hook suffix contained a SadAnalytics slug (e.g. a plugin
		// whose slug contained "sadanalytics-customers").
		//
		// Timing note: the sadanalytics_admin_page_hooknames filter means get_page_hooknames()
		// can return entries even before admin_menu fires when a listener is
		// attached -- see SadAnalytics_Admin_Pages::get_page_hooknames() for the full
		// contract. Every known is_sadanalytics_page() call site (enqueue_assets,
		// admin_notices, admin_footer) runs after admin_menu regardless, so the
		// guard here is safe either way.
		$admin_pages = sadanalytics()->admin_pages;
		if ( $admin_pages instanceof SadAnalytics_Admin_Pages ) {
			$sadanalytics_hooks = $admin_pages->get_page_hooknames();
			if ( in_array( $hook_suffix, $sadanalytics_hooks, true ) ) {
				return true;
			}
		}
		// Settings is not captured in the hooknames array (its add_submenu_page
		// return value is not stored in a property). Fall back to a substring
		// check scoped to our own stable Settings slug.
		if ( false !== strpos( $hook_suffix, self::SETTINGS_SLUG ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether the current screen is the Settings page.
	 *
	 * @since 1.0.0
	 * @param string $hook_suffix The page hook suffix.
	 * @return bool
	 */
	private function is_settings_page( $hook_suffix ) {
		return is_string( $hook_suffix ) && strpos( $hook_suffix, self::SETTINGS_SLUG ) !== false;
	}

	/**
	 * Return connection state for every registered provider, keyed by provider_type.
	 *
	 * Uses the provider manager's active-providers cache rather than a separate
	 * SELECT — get_active_providers() already loads and decrypts credentials so
	 * we can read them directly off the instance.
	 *
	 * @since 1.0.0
	 * @return array Keyed by provider_type.
	 */
	private function get_all_provider_states(): array {
		$active = sadanalytics()->provider_manager->get_active_providers();
		if ( is_wp_error( $active ) ) {
			$active = array();
		}

		$states = array();
		foreach ( sadanalytics()->provider_manager->get_all_providers() as $type => $provider ) {
			if ( isset( $active[ $type ] ) ) {
				$creds   = $provider->get_credentials();
				$has_key = is_array( $creds ) && ! empty( $creds['api_key'] );
				$states[ $type ] = array(
					'connected' => $has_key,
					'mode'      => $has_key && isset( $creds['mode'] ) ? $creds['mode'] : 'live',
					'maskedKey' => $has_key ? SadAnalytics_Ajax_Handler::mask_api_key( $creds['api_key'] ) : '',
				);
			} else {
				$states[ $type ] = array( 'connected' => false, 'mode' => '', 'maskedKey' => '' );
			}
		}

		return $states;
	}

	/**
	 * Enqueue settings page assets.
	 *
	 * Phase 13 mandate: system fonts only — Google Fonts enqueue removed. CSS
	 * uses ui-sans-serif/system-ui stacks; nothing else needs the external font.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function enqueue_settings_assets() {
		wp_enqueue_style(
			'sadanalytics-admin-settings',
			SADANALYTICS_PLUGIN_URL . 'assets/css/admin-settings.css',
			array( 'sadanalytics-admin-common' ),
			sadanalytics_asset_version( 'assets/css/admin-settings.css' )
		);

		wp_enqueue_script(
			'sadanalytics-admin-settings',
			SADANALYTICS_PLUGIN_URL . 'assets/js/admin-settings.js',
			array( 'jquery', 'sadanalytics-admin-shell' ),
			sadanalytics_asset_version( 'assets/js/admin-settings.js' ),
			true
		);

		// sadanalyticsSettings is localized to the 'sadanalytics-admin-shell' handle by
		// SadAnalytics_Admin_Pages::enqueue_assets() (Phase 13 M2) so it's available
		// on every SadAnalytics admin page, not just Settings. The payload itself
		// lives in build_sadanalytics_settings_payload() below.
	}

	/**
	 * Build the sadanalyticsSettings localized payload for admin JS.
	 *
	 * Phase 13 M2: lifted from enqueue_settings_assets() so SadAnalytics_Admin_Pages
	 * can localize it onto the shell handle. The payload itself is unchanged.
	 *
	 * @since 1.0.0
	 * @return array
	 */
	public function build_sadanalytics_settings_payload() {
		// Detect an active sync on ANY provider (not just the primary) so the header
		// pill reflects a running sync regardless of which provider it belongs to.
		$active_job_id = SadAnalytics_Sync_Job::find_active_any();
		$last_sync_row = SadAnalytics_Sync_Job::find_latest_terminal();

		return array(
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( SadAnalytics_Ajax_Handler::NONCE_ACTION ),
			'providers'    => $this->get_all_provider_states(),
			'activeJobId'  => $active_job_id,
			'lastSyncData' => $last_sync_row ? array(
				'status'      => $last_sync_row['status'],
				'completedAt' => $last_sync_row['completed_at'],
			) : null,
			// Site IANA timezone (e.g. "UTC", "America/New_York") so the header
			// sync pill renders the last-sync time in the SITE timezone — matching
			// the server-rendered footer (date_i18n) instead of the browser's
			// local zone. Offset-only strings (e.g. "+05:30") fall back in JS.
			'siteTimezone' => wp_timezone_string(),
			'syncStatus'   => self::sync_status_vocabulary(),
			'i18n'         => $this->get_settings_i18n(),
		);
	}

	/**
	 * The wp_sadanalytics_sync_jobs status vocabulary, for the browser.
	 *
	 * Three JS files poll the sync-status endpoint and each of them independently
	 * hard-coded this vocabulary. Stated exactly rather than rounded up: all
	 * three typed the individual status spellings out; TWO of them additionally
	 * grouped an in-progress triple by hand, and ONE grouped a terminal triple.
	 * There is no JS test runner in this project, so nothing could see any of it
	 * drift. This is the one declaration they now read.
	 *
	 * Both lists come straight from SadAnalytics_Sync_Job's own constants -- deriving them
	 * here from the individual statuses would just be a fifth copy with better
	 * manners.
	 *
	 * The six per-status keys are exposed as well as the two lists because the
	 * pollers' switch statements select on individual values; omitting one would
	 * leave that branch comparing against undefined and silently never matching.
	 *
	 * KEYS ARE SCREAMING CASE, mirroring the constant names they carry, so the
	 * object reads in JS as the constant table it is -- matching admin-shell.js's
	 * own PILL table, and making `SYNC.IN_PROGRESS` legible as
	 * SadAnalytics_Sync_Job::IN_PROGRESS_STATUSES at the call site. A useful side effect,
	 * stated so it is not mistaken for the reason: lower-case keys would spell
	 * three tokens ('pending', 'failed', 'cancelled') that belong to the
	 * SUBSCRIPTION status vocabulary as well, and task 47's judgement table
	 * counts raw occurrences of those per file. Colliding with it would have
	 * meant recording sync-job payload keys in a map whose own failure message
	 * lists "the sync-job statuses" as a vocabulary it does not own.
	 *
	 * @since 1.2.34
	 * @return array
	 */
	public static function sync_status_vocabulary(): array {
		return array(
			'PENDING'    => SadAnalytics_Sync_Job::STATUS_PENDING,
			'RUNNING'    => SadAnalytics_Sync_Job::STATUS_RUNNING,
			'PROCESSING' => SadAnalytics_Sync_Job::STATUS_PROCESSING,
			'COMPLETED'  => SadAnalytics_Sync_Job::STATUS_COMPLETED,
			'FAILED'     => SadAnalytics_Sync_Job::STATUS_FAILED,
			'CANCELLED'  => SadAnalytics_Sync_Job::STATUS_CANCELLED,
			// array_values() is PROPHYLACTIC, not load-bearing today: both
			// constants are declared as literal lists, so their keys are already
			// 0..n and it cannot change the encoding. It is kept because the
			// failure it prevents is silent -- a non-list array reaches JS as an
			// OBJECT, .indexOf() is undefined on an object, and every membership
			// test in the pollers would simply never match.
			'IN_PROGRESS' => array_values( SadAnalytics_Sync_Job::IN_PROGRESS_STATUSES ),
			'TERMINAL'    => array_values( SadAnalytics_Sync_Job::TERMINAL_STATUSES ),
		);
	}

	/**
	 * Get i18n strings for settings page.
	 *
	 * @since 1.0.0
	 * @since 1.2.31 Added 'invalidAmount', the one shared money-format error
	 *               string for window.sadanalyticsShell.dollarsToCents() callers.
	 * @since 1.2.34 That parser is now window.sadanalyticsShell.parseAmount(): the money
	 *               -ingress round moved cents conversion to the server, and the
	 *               rename exists so the name stops claiming a conversion it does
	 *               not do. 'invalidAmount' is unchanged and is still the one
	 *               shared format error for its callers -- only the callee's name
	 *               moved. The 1.2.31 line above is left as written because
	 *               @since entries are history; do not repoint it.
	 * @return array
	 */
	public function get_settings_i18n() {
		return array(
			'testing'             => __( 'Testing connection...', 'sad-subscription-analytics' ),
			'connected'           => __( 'Connected successfully!', 'sad-subscription-analytics' ),
			'connectionError'     => __( 'Connection failed. Please check your API key.', 'sad-subscription-analytics' ),
			'saving'              => __( 'Saving...', 'sad-subscription-analytics' ),
			'saved'               => __( 'Settings saved.', 'sad-subscription-analytics' ),
			'syncing'             => __( 'Syncing...', 'sad-subscription-analytics' ),
			'syncComplete'        => __( 'Sync complete!', 'sad-subscription-analytics' ),
			'syncError'           => __( 'Sync failed. Please try again.', 'sad-subscription-analytics' ),
			'syncCancelled'       => __( 'Sync was cancelled.', 'sad-subscription-analytics' ),
			'syncTimeout'         => __( 'Sync timed out. Please try again.', 'sad-subscription-analytics' ),
			'confirmDisconnect'   => __( 'Are you sure you want to disconnect this provider? Your synced data will be retained.', 'sad-subscription-analytics' ),
			'keyModeMismatch'     => __( 'API key does not match the selected environment. Check your key or switch modes.', 'sad-subscription-analytics' ),
			'testConnectionBtn'   => __( 'Test Connection', 'sad-subscription-analytics' ),
			'connectSuccess'      => __( 'Provider connected successfully!', 'sad-subscription-analytics' ),
			'connectFailed'       => __( 'Failed to connect provider.', 'sad-subscription-analytics' ),
			'disconnected'        => __( 'Provider disconnected.', 'sad-subscription-analytics' ),
			'disconnectFailed'    => __( 'Failed to disconnect provider.', 'sad-subscription-analytics' ),
			'connectedTest'       => __( 'Connected (Test)', 'sad-subscription-analytics' ),
			'connectedLive'       => __( 'Connected (Live)', 'sad-subscription-analytics' ),
			'notConnected'        => __( 'Not connected', 'sad-subscription-analytics' ),
			/* translators: shown in the connector preview's Gateway column when a PMPro order has no gateway recorded. */
			'noGateway'           => __( '(none)', 'sad-subscription-analytics' ),
			'saveFailed'          => __( 'Failed to save settings.', 'sad-subscription-analytics' ),
			'syncStarting'        => __( 'Starting sync...', 'sad-subscription-analytics' ),
			'syncNow'             => __( 'Sync Now', 'sad-subscription-analytics' ),
			'yes'                 => __( 'Yes, Disconnect', 'sad-subscription-analytics' ),
			'cancel'              => __( 'Cancel', 'sad-subscription-analytics' ),
			'cancelling'          => __( 'Cancelling…', 'sad-subscription-analytics' ),
			'cancelSync'          => __( 'Cancel Sync', 'sad-subscription-analytics' ),
			'neverSynced'         => __( 'Never synced', 'sad-subscription-analytics' ),
			'syncStatusComplete'  => __( 'Synced', 'sad-subscription-analytics' ),
			'syncStatusFailed'    => __( 'Last sync failed', 'sad-subscription-analytics' ),
			'syncStatusCancelled' => __( 'Sync cancelled', 'sad-subscription-analytics' ),
			'syncStatusRunning'   => __( 'Syncing…', 'sad-subscription-analytics' ),
			'syncStatusProcessing' => __( 'Processing…', 'sad-subscription-analytics' ),
			'syncDoneRefresh'     => __( 'Sync complete. Refresh to see your data.', 'sad-subscription-analytics' ),
			'refresh'             => __( 'Refresh', 'sad-subscription-analytics' ),
			'dismiss'             => __( 'Dismiss', 'sad-subscription-analytics' ),
			'genericError'        => __( 'Something went wrong. Please try again.', 'sad-subscription-analytics' ),
			// ONE shared money-format error for every interactive amount field
			// (target MRR, manual add/edit) -- window.sadanalyticsShell.parseAmount()
			// returns null for anything malformed and every caller shows this.
			'invalidAmount'       => __( 'Enter an amount as digits with an optional decimal point, for example 1500 or 1,500.00.', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Render the settings page.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_settings_page() {
		$sadanalytics_settings      = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		$sadanalytics_is_configured = sadanalytics()->is_configured();
		try {
			include SADANALYTICS_PLUGIN_DIR . 'admin/views/settings-page.php';
		} catch ( \Throwable $e ) {
			SadAnalytics_Admin_Pages::render_page_fallback( $e, 'admin/views/settings-page.php', __( 'The settings page could not be displayed because of an error. The error has been logged.', 'sad-subscription-analytics' ) );
		}
	}

	/**
	 * Add plugin action links.
	 *
	 * @since 1.0.0
	 * @param array $links Existing action links.
	 * @return array Modified action links.
	 */
	public function add_action_links( $links ) {
		$plugin_links = array(
			'<a href="' . esc_url( sadanalytics_settings_url() ) . '">' . esc_html__( 'Settings', 'sad-subscription-analytics' ) . '</a>',
		);
		return array_merge( $plugin_links, $links );
	}

	/**
	 * Whether this install has ever completed a sync.
	 *
	 * ⚠⚠ THE POSITIVE ANSWER IS CACHED AND THE NEGATIVE ONE IS NOT, DELIBERATELY.
	 * The fact is monotonic in ONE direction only: an install that has completed a
	 * sync can never un-complete one, so a `true` is safe forever. Caching a
	 * `false` would make the next completed sync invisible and the review notice
	 * could never appear again. An unconditional write of whichever value was read
	 * is the obvious implementation, and it is the wrong one.
	 *
	 * This exists because its caller re-ran the query on every SadAnalytics admin page load
	 * FROM DAY 7 UNTIL THE NOTICE IS DISMISSED. (Not "the whole life of the
	 * install" -- maybe_show_review_notice() has four cheap early returns in front
	 * of it: not a SadAnalytics page, already dismissed, no activation stamp, and fewer
	 * than 7 days active.)
	 *
	 * ⚠ THE FACT OUTLIVES ITS EVIDENCE, DELIBERATELY. SadAnalytics_Sync_Manager's
	 * retention sweep deletes rows in TERMINAL_STATUSES, which includes
	 * `completed` -- so the raw COUNT can fall back to 0 while this returns true.
	 * That is correct: "this install has synced" is a property of the install, not
	 * of the rows that happen to survive pruning.
	 *
	 * ⚠ NOT SadAnalytics_Onboarding_State::sync_has_run_this_install(), WHICH LOOKS LIKE
	 * THE SAME QUESTION. That one is scoped to the install epoch on purpose,
	 * because onboarding must not be satisfied by a previous install's evidence.
	 * This flag wants the opposite -- it is cleared on uninstall by
	 * SadAnalytics_Data_Keys::OPTIONS, so a fresh install starts from nothing and needs no
	 * epoch of its own.
	 *
	 * ⚠ The pre-task query carried a `LIMIT 1`, which was inert: `COUNT(*)` with
	 * no `GROUP BY` returns exactly one row already. It bought nothing and read as
	 * though the scan short-circuited. Removed with the rest.
	 *
	 * @since 1.2.34
	 * @return bool
	 */
	public static function has_completed_sync(): bool {
		if ( get_option( self::OPTION_HAS_COMPLETED_SYNC ) ) {
			return true;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name comes from SadAnalytics_DB_Helper::table(); every value is a $wpdb->prepare() placeholder.
		$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT COUNT(*) FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . " WHERE status = %s",
				SadAnalytics_Sync_Job::STATUS_COMPLETED
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( $count > 0 ) {
			// Autoloaded: this is read on every SadAnalytics page load, so a non-autoloaded
			// option would trade one query for another.
			update_option( self::OPTION_HAS_COMPLETED_SYNC, 1, true );
			return true;
		}

		return false;
	}

	/**
	 * Display the review notice once after 7 days of use and one completed sync.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function maybe_show_review_notice(): void {
		if ( ! $this->is_sadanalytics_page() ) {
			return;
		}

		if ( get_option( self::OPTION_REVIEW_DISMISSED ) ) {
			return;
		}

		$activated_at = get_option( SadAnalytics_Core::OPTION_ACTIVATED_AT );
		if ( ! $activated_at ) {
			return;
		}

		$days_active = ( time() - strtotime( $activated_at ) ) / DAY_IN_SECONDS;
		if ( $days_active < 7 ) {
			return;
		}

		if ( ! self::has_completed_sync() ) {
			return;
		}

		$dismiss_url = wp_nonce_url(
			add_query_arg( 'sadanalytics_dismiss_review', '1', admin_url() ),
			'sadanalytics_dismiss_review'
		);
		?>
		<div class="notice notice-info is-dismissible" id="sadanalytics-review-notice">
			<p><?php esc_html_e( 'Enjoying SadAnalytics? Please leave a review. It really helps.', 'sad-subscription-analytics' ); ?></p>
			<p>
				<a href="<?php echo esc_url( SADANALYTICS_REVIEW_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'sad-subscription-analytics' ); ?></a>
				&nbsp;|&nbsp;
				<a href="<?php echo esc_url( $dismiss_url ); ?>" id="sadanalytics-dismiss-review"><?php esc_html_e( 'Dismiss', 'sad-subscription-analytics' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Handle GET-based review notice dismissal for JS-disabled browsers.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function handle_dismiss_review_get(): void {
		if ( empty( $_GET['sadanalytics_dismiss_review'] ) ) {
			return;
		}
		check_admin_referer( 'sadanalytics_dismiss_review' );
		if ( ! SadAnalytics_Access::current_user_can_manage() ) {
			return;
		}
		update_option( self::OPTION_REVIEW_DISMISSED, 1 );
		wp_safe_redirect( remove_query_arg( 'sadanalytics_dismiss_review' ) );
		exit;
	}

	/**
	 * Redirect to the SadAnalytics dashboard once, right after activation, so the
	 * onboarding wizard opens immediately instead of requiring the admin to
	 * find the menu.
	 *
	 * Fires on admin_init. The one-shot transient is cleared once a capable admin
	 * has seen it, so it fires at most once. Always lands on the dashboard: a clean
	 * header redirect when possible, otherwise a deferred client-side redirect
	 * printed in <head> (admin_head) so it survives output buffering on busy sites.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function maybe_redirect_to_onboarding(): void {
		$flag_set = (bool) get_transient( self::TRANSIENT_ACTIVATION_REDIRECT );
		$user_can = SadAnalytics_Access::current_user_can_manage();

		if ( ! self::should_redirect_to_onboarding( $flag_set, $user_can ) ) {
			// Consume the one-shot flag only once a capable user has seen it; a
			// non-admin load leaves it so the next admin still gets redirected.
			if ( $flag_set && $user_can ) {
				delete_transient( self::TRANSIENT_ACTIVATION_REDIRECT );
			}
			return;
		}

		delete_transient( self::TRANSIENT_ACTIVATION_REDIRECT );

		$url = wp_validate_redirect( sadanalytics_dashboard_url(), admin_url() );

		// Prefer a clean server redirect when no output has started yet.
		if ( ! headers_sent() ) {
			wp_safe_redirect( $url );
			exit;
		}

		// Output already started (common on busy multi-plugin sites), so a Location
		// header cannot be sent. Defer a client-side redirect to admin_head, which
		// always renders inside <head> and survives output buffering — far more
		// reliable than echoing here, where the buffer can swallow it. Do NOT exit:
		// let the request reach admin_head.
		$this->pending_redirect_url = $url;
		add_action( 'admin_head', array( $this, 'print_pending_redirect' ), 0 );
	}

	/**
	 * Print the deferred client-side redirect (JS + <noscript> meta-refresh) in
	 * <head>. Hooked to admin_head only when a header redirect was not possible.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 The script tag is printed by wp_print_inline_script_tag().
	 * @return void
	 */
	public function print_pending_redirect(): void {
		if ( '' === $this->pending_redirect_url ) {
			return;
		}
		wp_print_inline_script_tag( self::client_redirect_script( $this->pending_redirect_url ) );
		printf( '<noscript><meta http-equiv="refresh" content="0;url=%s"></noscript>', esc_url( $this->pending_redirect_url ) );
		$this->pending_redirect_url = '';
	}

	/**
	 * Pure decision: whether to redirect to onboarding after activation.
	 *
	 * Fires for any capable admin with the one-shot flag set — no bulk/headers
	 * exceptions (the redirect mechanism itself handles the headers-sent case).
	 * The manage-tier check only avoids sending a user to a page they cannot
	 * access; it is not a reason to skip onboarding for an admin.
	 *
	 * @since 1.1.0
	 * @param bool $flag_set Whether the activation-redirect flag is set.
	 * @param bool $user_can Whether the current user can manage SadAnalytics (CAP_MANAGE).
	 * @return bool
	 */
	public static function should_redirect_to_onboarding( bool $flag_set, bool $user_can ): bool {
		return $flag_set && $user_can;
	}

	/**
	 * Client-side redirect JavaScript, used when headers are already sent and a
	 * Location header cannot be issued. print_pending_redirect() prints it in a
	 * script tag, with a <noscript> meta-refresh fallback.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 Renamed from client_redirect_markup(); returns the script
	 *              body only, and print_pending_redirect() prints the tags.
	 * @param string $url Already-validated destination URL.
	 * @return string
	 */
	public static function client_redirect_script( string $url ): string {
		return 'window.location.replace(' . wp_json_encode( $url ) . ');';
	}

	/**
	 * Arguments for the POST_SYNC_INCOMPLETE notice, or null when it must not show.
	 *
	 * Same shape as mrr_excluded_notice_args(). THE MESSAGE CONTRACT for these
	 * builders: return the message RAW and let sadanalytics_notice() escape it. The one
	 * exception is a message that carries a link, which is escaped piece by
	 * piece where it is built and passed with allow_html (mrr_excluded_message()
	 * when no exchange-rate key is saved, and NOT_CONFIGURED). A third builder
	 * follows the same rule.
	 *
	 * ⚠ NOTHING PINS THAT admin_notices() USES THIS. A faithful inline block that
	 * still calls post_sync_incomplete_message() renders identical markup. What IS
	 * pinned is the text a user sees, by identity, in
	 * Test_Provider_Counter_Rollup_DB::test_the_rendered_post_sync_notice_carries_the_adjudicated_text().
	 *
	 * @since 1.2.34+review-implementation
	 * @return array|null Args for sadanalytics_notice(), or null when nothing degraded.
	 */
	public static function post_sync_incomplete_notice_args() {
		if ( ! SadAnalytics_Post_Sync::has_incomplete() ) {
			return null;
		}

		return array(
			'notice_id'   => SadAnalytics_Notice::ID_POST_SYNC_INCOMPLETE,
			'type'        => 'warning',
			'message'     => self::post_sync_incomplete_message(),
			'dismissible' => false,
		);
	}

	/**
	 * The text of the POST_SYNC_INCOMPLETE notice.
	 *
	 * ⚠⚠ THIS SENTENCE MAY NOT PROMISE THE PROBLEM CLEARS ITSELF. A stage degrades
	 * only after MAX_ATTEMPTS_PER_STAGE consecutive throws in either runner, and the next sync
	 * re-runs it over the same rows -- so a DETERMINISTIC cause stops in the same
	 * place every time. The notice is not dismissible, so a promise of recovery
	 * nags forever while being false. Until bdbc414 it ended "... and will retry
	 * on the next sync."
	 *
	 * ⚠ AND IT MAY NOT TIE THE WARNING TO A SYNC COMPLETING. has_incomplete() ORs
	 * across providers while clear_provider_incomplete() is per provider, so a
	 * healthy provider's sync can complete with a degraded provider's flag
	 * standing; and a job that fails during FETCH never reaches start() at all.
	 * Two drafts tried it and both were false. "Keeps coming back" asserts only
	 * what the reader can observe.
	 *
	 * ⚠ NO REMEDY IS OFFERED. The flag records WHICH PROVIDER degraded but never
	 * which stage -- neither runner persists that; it survives only in the error
	 * store's `context`, which Settings -> Diagnostics selects and does not print.
	 * Surfacing either is real user-visible work and its own task.
	 *
	 * ⚠ FIVE ROUNDS OF DRAFT HISTORY WERE DELETED FROM HERE. It reached 86 prose
	 * lines over four executable ones by accretion, which is the shape task 60
	 * proved cannot converge. The history is in the commit messages and the
	 * ledger; this docblock states the current rules only.
	 *
	 * @since 1.2.34+review-implementation
	 * @return string Translated, RAW -- sadanalytics_notice() owns the escaping.
	 */
	private static function post_sync_incomplete_message(): string {
		return __(
			'Your data synced, but some dashboard figures could not be recalculated. If this message keeps coming back, the problem is repeating and will not clear on its own.',
			'sad-subscription-analytics'
		);
	}

	/**
	 * The MRR_EXCLUDED notice payload, or null when there is nothing to report.
	 *
	 * Exists so the notice's own arithmetic and wiring are reachable by a test.
	 * The review that prompted it demonstrated the alternative failing: a source
	 * scan over admin_notices() pinned that the accessor was CALLED and could not
	 * see whether its return value was USED, so keeping a vestigial call beside a
	 * re-inlined raw get_option() -- which now returns an array, casting to 1 --
	 * reintroduced the whole defect with the guard green. Pinning a call without
	 * its value is not a guard on a value-dependent path.
	 *
	 * Both counters are site-wide totals summed over all providers by their own
	 * accessors, and each is reported in its own sentence. A row that is both
	 * unpriceable and unconvertible (a multi-item subscription can be) is named in
	 * both sentences, which is true of it.
	 *
	 * @since 1.2.34
	 * @since 1.3.0 One sentence per cause instead of their sum; with no
	 *              exchange-rate key the currency sentence links to Settings and
	 *              the message is HTML (allow_html).
	 * @return array|null sadanalytics_notice() arguments, or null when nothing is excluded.
	 *                    The message is RAW unless it carries the Settings link,
	 *                    as mrr_excluded_message() states.
	 */
	public static function mrr_excluded_notice_args() {
		$unconvertible = SadAnalytics_Metrics_Calculator::mrr_excluded_subscriptions();
		$unpriceable   = SadAnalytics_Metrics_Calculator::unpriceable_count();
		if ( $unconvertible <= 0 && $unpriceable <= 0 ) {
			return null;
		}

		$needs_key = $unconvertible > 0 && ! self::has_exchange_rate_key();

		return array(
			'notice_id'   => SadAnalytics_Notice::ID_MRR_EXCLUDED,
			'type'        => 'warning',
			'message'     => self::mrr_excluded_message( $unconvertible, $unpriceable, $needs_key ),
			'dismissible' => false,
			'allow_html'  => $needs_key,
		);
	}

	/**
	 * MRR_EXCLUDED notice text: one sentence for each cause that applies, each
	 * with its own count. Subscriptions in other currencies are left out until
	 * an exchange-rate key is saved, or, with a key, when their currency could
	 * not be converted; tiered plans are left out when their price table could
	 * not be read. Only called when at least one count is greater than 0.
	 *
	 * ⚠ THE MESSAGE CONTRACT (stated on post_sync_incomplete_notice_args()) holds
	 * only without the link: then the text is RAW and sadanalytics_notice() escapes it.
	 * With $needs_key the currency sentence carries the Settings link, so the
	 * text is HTML, every piece is escaped here, and the caller passes
	 * allow_html, as NOT_CONFIGURED does.
	 *
	 * @since 1.2.33
	 * @since 1.3.0 One sentence per cause instead of one sentence for the sum;
	 *              names a missing exchange-rate key and links to Settings in a
	 *              new tab.
	 * @param int  $unconvertible Subscriptions left out because their currency could not be converted.
	 * @param int  $unpriceable   Subscriptions left out because their tiered plan could not be priced.
	 * @param bool $needs_key     True when the currency sentence should ask for an exchange-rate key.
	 * @return string Translated; RAW, or escaped HTML when $needs_key.
	 */
	public static function mrr_excluded_message( int $unconvertible, int $unpriceable, bool $needs_key ): string {
		$plain = array();
		if ( $unconvertible > 0 && ! $needs_key ) {
			$plain[] = sprintf(
				/* translators: %s: number of subscriptions */
				_n(
					'%s subscription in another currency is left out of MRR because its currency could not be converted.',
					'%s subscriptions in other currencies are left out of MRR because their currency could not be converted.',
					$unconvertible,
					'sad-subscription-analytics'
				),
				number_format_i18n( $unconvertible )
			);
		}
		if ( $unpriceable > 0 ) {
			$plain[] = sprintf(
				/* translators: %s: number of subscriptions */
				_n(
					'%s subscription on a tiered plan is left out of MRR because its prices could not be read. Give your payment provider API key read access to products and prices.',
					'%s subscriptions on tiered plans are left out of MRR because their prices could not be read. Give your payment provider API key read access to products and prices.',
					$unpriceable,
					'sad-subscription-analytics'
				),
				number_format_i18n( $unpriceable )
			);
		}

		if ( ! $needs_key ) {
			return implode( ' ', $plain );
		}

		// Load-bearing, not a duplicate of sadanalytics_notice()'s own sanitiser -- see
		// admin_notices()'s docblock before removing the wp_kses().
		$with_link = sprintf(
			wp_kses(
				/* translators: 1: number of subscriptions, 2: link reading "add an exchange rate API key" */
				_n(
					'%1$s subscription in another currency is left out of MRR until you %2$s.',
					'%1$s subscriptions in other currencies are left out of MRR until you %2$s.',
					$unconvertible,
					'sad-subscription-analytics'
				),
				array( 'a' => array( 'href' => array() ) )
			),
			esc_html( number_format_i18n( $unconvertible ) ),
			// A new tab, so the page the owner is reading stays open.
			'<a href="' . esc_url( sadanalytics_settings_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'add an exchange rate API key', 'sad-subscription-analytics' ) . '</a>'
		);

		return implode( ' ', array_merge( array( $with_link ), array_map( 'esc_html', $plain ) ) );
	}

	/**
	 * Whether an exchange-rate API key is saved.
	 *
	 * @since 1.3.0
	 * @return bool
	 */
	private static function has_exchange_rate_key(): bool {
		$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		return ! empty( $settings['freecurrencyapi_key'] );
	}

	/**
	 * Display admin notices.
	 *
	 * ⚠ THE wp_kses( __( ... ), array( 'a' => array( 'href' => array() ) ) ) CALLS
	 * BELOW ARE NOT REDUNDANT with the wp_kses_post() that sadanalytics_notice() applies,
	 * and must not be swept as duplicates of it. They differ on both axes: they
	 * run over the TRANSLATION TEMPLATE, before sprintf splices the trusted link
	 * in, and their allowlist is one tag with one attribute where wp_kses_post()
	 * allows everything post content allows. What they buy is a bound on what a
	 * TRANSLATION may inject -- an <img> from a hostile .mo file survives
	 * wp_kses_post() and does not survive this.
	 *
	 * admin/views/settings-page.php's NOT_CONFIGURED banner is the same pattern.
	 *
	 * ⚠ THE OPPOSITE CASE IS A wp_kses_post() AT AN sadanalytics_notice() CALL SITE, and
	 * that one IS redundant: it runs the same function the partial already runs,
	 * on the same string, so it hides the loss of the partial's own. Byte-identical
	 * markup does not detect it either way, because a message that is already
	 * kses-clean renders the same with or without. Do not add one.
	 *
	 * @since 1.0.0
	 * @since 1.2.34+review-implementation Skips MULTI_CURRENCY on the General panel.
	 * @since 1.2.34+review-implementation That General-panel skip is REVERSED. The gate
	 *        and tab-general.php's duplicate copy of the notice were both removed, so
	 *        MULTI_CURRENCY renders on every SadAnalytics page again and this is its only copy.
	 * @since 1.2.34+review-implementation ⚠ AND THAT DELETION CHANGED BEHAVIOUR, which the
	 *        line above does not say. The deleted copy passed no `dismissible` key, and
	 *        sadanalytics_notice() defaults it to false, so it was a PERMANENT `warning` on the
	 *        General panel. This survivor is `dismissible => true, type => 'info'` and the
	 *        dismissal is stored in user meta (SadAnalytics_User_Pref::META_KEY_DISMISSED_NOTICES)
	 *        with no expiry and no production code path that clears it. So after ONE
	 *        dismissal, on a multi-currency site with no API key, THAT USER sees no
	 *        multi-currency prompt anywhere again (per-user, since the meta is per-user)
	 *        -- where before, the General panel always kept one. Recorded, not
	 *        undone: two copies of one notice could not be kept in step from the server at
	 *        all (see the MULTI_CURRENCY block below), and a permanent nag is not the
	 *        remedy for that. Mitigating and verified: tab-general.php still renders the
	 *        exchange-rate API key field and its "Get a free key at freecurrencyapi.com"
	 *        hint under `if ( $multi_currency_detected )` alone -- a WIDER condition than
	 *        the deleted notice's (which also required no key), so the actionable content
	 *        is still in context in every case the notice covered.
	 * @since 1.3.0 The not-configured notice and the reconnect error show outside
	 *              SadAnalytics' pages only on SITE_NOTICE_SCREENS (the Plugins
	 *              screen); the reconnect error used to show on every admin screen.
	 * @return void
	 */
	public function admin_notices() {
		// Only users who can manage SadAnalytics see its configuration notices.
		if ( ! SadAnalytics_Access::current_user_can_manage() ) {
			return;
		}

		// ⚠ RESOLVED ONCE AND PASSED EXPLICITLY. is_sadanalytics_page() re-fetches the screen
		// itself when called with no argument, so any second screen test added here
		// must take $screen_id rather than fetch its own; that is how two tests of
		// "which screen is this" drift apart.
		$screen      = get_current_screen();
		$screen_id   = $screen ? $screen->id : '';
		$is_sadanalytics_page = $this->is_sadanalytics_page( $screen_id );

		// Phase 13 M3 -- every notice BUILT WITH sadanalytics_notice() renders through the
		// partial. The provider-reconnect notice below is the exception: it is
		// hand-rolled WP-core markup that escapes at the site, and it has no
		// SadAnalytics_Notice::ID_* constant, so it carries no data-notice-id and
		// admin-shell.js's dismiss handler cannot act on it.

		$is_site_notice_screen = in_array( $screen_id, self::SITE_NOTICE_SCREENS, true );

		// NOT_CONFIGURED: outside SadAnalytics' own pages (which render their own banner
		// above the page title), only on SITE_NOTICE_SCREENS, and not dismissible:
		// it clears itself once SadAnalytics is configured. Its dismiss button would
		// do nothing here anyway, because the handler that remembers a dismissal
		// (admin-shell.js) loads only on SadAnalytics pages.
		if ( $is_site_notice_screen && ! sadanalytics()->is_configured() ) {
			// Load-bearing, not a duplicate of sadanalytics_notice()'s own sanitiser --
			// see this method's docblock before removing the wp_kses().
			$not_configured_msg = sprintf(
				wp_kses(
					/* translators: %s: link to Payment Providers settings tab */
					__( 'Sad Subscription Analytics needs to be configured. %s to connect your payment provider.', 'sad-subscription-analytics' ),
					array( 'a' => array( 'href' => array() ) )
				),
				'<a href="' . esc_url( sadanalytics_settings_url( 'providers' ) ) . '">' . esc_html__( 'Go to Settings', 'sad-subscription-analytics' ) . '</a>'
			);
			sadanalytics_notice( array(
				'notice_id'   => SadAnalytics_Notice::ID_NOT_CONFIGURED,
				'type'        => 'warning',
				'message'     => $not_configured_msg,
				'dismissible' => false,
				'allow_html'  => true,
			) );
		}

		// The reconnect error: on SITE_NOTICE_SCREENS and SadAnalytics' own pages, until
		// the provider is reconnected.
		if ( ( $is_site_notice_screen || $is_sadanalytics_page ) && get_option( SadAnalytics_Core::OPTION_PROVIDER_RECONNECT_REQUIRED ) ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'SadAnalytics could not authenticate with your payment provider. Your API key may have been revoked or is missing a permission. Reconnect on the Payment Providers settings tab to resume syncing.', 'sad-subscription-analytics' )
			);
		}

		if ( ! $is_sadanalytics_page ) {
			return;
		}

		$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );

		// MULTI_CURRENCY: shown on SadAnalytics pages only when multi-currency detected
		// and no exchange-rate API key has been entered yet.
		//
		// ⚠⚠ THIS IS THE ONLY COPY. DO NOT ADD A SECOND ONE. tab-general.php used
		// to render its own on these same two conditions, and a notice that exists
		// in two places cannot be kept in sync by a server-side test: this settings
		// screen switches panels IN THE BROWSER with no reload, so whatever this
		// method decides at page load is already stale once a tab is clicked. The
		// gate that tried it showed NO notice on a panel link (sadanalytics_settings_url()
		// emits `#sadanalytics-panel-…`, never `?tab`, so the gate read General and
		// suppressed this copy while the browser hid the other one) and showed BOTH
		// on an unrecognised `?tab`, which settings-page.php resolves to General.
		// One copy can do neither.
		//
		// ⚠ DO NOT "FIX" THE DISMISSAL BEHAVIOUR BY MAKING THIS NON-DISMISSIBLE.
		// The `! $is_sadanalytics_page` return above means this block runs on EVERY SadAnalytics
		// page rather than one panel, so a non-dismissible version is a permanent
		// banner across the whole plugin, not a prompt on one settings tab.
		// What the deletion of tab-general.php's copy cost, and the mitigation
		// that makes it acceptable, are on this method's @since entry. Stated
		// there once: a premise restated beside its own conclusion is how the
		// two drift.
		//
		// Not shown while subscriptions in another currency are left out of MRR:
		// the MRR_EXCLUDED notice below then asks for the key itself, with the
		// count, and cannot be dismissed (1.3.0).
		if ( ! empty( $settings['multi_currency_detected'] ) && ! self::has_exchange_rate_key()
			&& 0 === SadAnalytics_Metrics_Calculator::mrr_excluded_subscriptions()
		) {
			// Load-bearing, not a duplicate of sadanalytics_notice()'s own sanitiser --
			// see this method's docblock before removing the wp_kses().
			$multi_currency_msg = sprintf(
				wp_kses(
					/* translators: %s: link to General settings tab */
					__( 'Sad Subscription Analytics detected multiple currencies in your payment data. %s to enable automatic currency conversion.', 'sad-subscription-analytics' ),
					array( 'a' => array( 'href' => array() ) )
				),
				// The exchange-rate API key field lives on the General tab (next to the
				// majority-currency setting), so link there rather than to Data Sync.
				// A new tab, so the page the owner is reading stays open.
				'<a href="' . esc_url( sadanalytics_settings_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Add an exchange rate API key', 'sad-subscription-analytics' ) . '</a>'
			);
			sadanalytics_notice( array(
				'notice_id'   => SadAnalytics_Notice::ID_MULTI_CURRENCY,
				'type'        => 'info',
				'message'     => $multi_currency_msg,
				'dismissible' => true,
				'allow_html'  => true,
			) );
		}

		// MRR_EXCLUDED: shown on SadAnalytics pages when anything is excluded from MRR, one
		// sentence per cause: rows with an unconvertible currency (sadanalytics_mrr_excluded_count)
		// and tiered plans whose price table could not be fetched (sadanalytics_unpriceable_count).
		// Built by mrr_excluded_notice_args() so the counts and the wiring are testable.
		$mrr_excluded_args = self::mrr_excluded_notice_args();
		if ( null !== $mrr_excluded_args ) {
			sadanalytics_notice( $mrr_excluded_args );
		}

		// POST_SYNC_INCOMPLETE: shown on SadAnalytics pages when the post-sync pipeline
		// permanently skipped a derived stage after retries. The wording is
		// adjudicated in post_sync_incomplete_message(); do not restate it here.
		$post_sync_args = self::post_sync_incomplete_notice_args();
		if ( null !== $post_sync_args ) {
			sadanalytics_notice( $post_sync_args );
		}

		// CRON_HEALTH: shown only once configured and only when WP-Cron is
		// measurably behind (a low-traffic site without a real server cron).
		// Dismissible — a healthy or externally-cronned site never reaches here.
		if ( sadanalytics()->is_configured() && SadAnalytics_Cron_Health::should_show_notice() ) {
			sadanalytics_notice( array(
				'notice_id'   => SadAnalytics_Notice::ID_CRON_HEALTH,
				'type'        => 'warning',
				'message'     => __( 'Scheduled tasks on this site are running well behind schedule, so data syncs and email reports may be delayed. Low-traffic sites often need a real server cron. Ask your host to run WordPress cron on a schedule (or make sure the site gets regular traffic) to keep your analytics up to date.', 'sad-subscription-analytics' ),
				'dismissible' => true,
			) );
		}
	}
}
