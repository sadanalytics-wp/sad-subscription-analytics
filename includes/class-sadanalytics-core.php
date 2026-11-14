<?php
/**
 * Core plugin class.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class SadAnalytics_Core
 *
 * The main plugin class that coordinates all functionality.
 * Implemented as a singleton to ensure only one instance exists.
 */
final class SadAnalytics_Core {

    /**
     * Option key for the merged settings array.
     *
     * @since 1.0.0
     */
    const OPTION_SETTINGS = 'sadanalytics_settings';

    /**
     * Option key for the stored database schema version.
     *
     * @since 1.0.0
     */
    const OPTION_DB_VERSION = 'sadanalytics_db_version';

    /**
     * Option key for the plugin activation timestamp (set on first activation;
     * drives the 7-day review-notice gate). From 1.2.34 until 1.3.0 it also fed
     * the first-install probe that decided whether SadAnalytics_Access seeded an
     * installer-only allowlist; activation saves no list now.
     *
     * ⚠ It no longer drives a Date Picker "Since install" default -- that option
     * was removed at 1.2.30, when SadAnalytics_Report_Range dropped its $install_age_days
     * parameter, and this docblock went on naming it.
     *
     * @since 1.0.0
     */
    const OPTION_ACTIVATED_AT = 'sadanalytics_activated_at';

    /**
     * Option key for the cached exchange-rate payload (split out in DB v1.5).
     *
     * @since 1.0.0
     */
    const OPTION_EXCHANGE_RATES = 'sadanalytics_exchange_rates';

    /**
     * Cron hook fired daily for the incremental sync chain.
     *
     * @since 1.0.0
     */
    const CRON_DAILY_SYNC = 'sadanalytics_daily_sync';

    /**
     * Cron hook fired monthly for a FULL sync of every active provider.
     *
     * A reconciliation backstop: the daily incremental only pulls recent
     * changes, so a once-a-month full re-scan repairs any drift it missed.
     *
     * @since 1.3.0
     */
    const CRON_MONTHLY_SYNC = 'sadanalytics_monthly_full_sync';

    /**
     * Custom cron-schedule slug — 6 hour recurrence.
     *
     * @since 1.0.0
     */
    const SCHEDULE_6H = 'sadanalytics_every_six_hours';

    /**
     * Custom cron-schedule slug — 12 hour recurrence.
     *
     * @since 1.0.0
     */
    const SCHEDULE_12H = 'sadanalytics_every_twelve_hours';

    /**
     * Custom cron-schedule slug — ~monthly recurrence (30 days).
     *
     * WP-Cron has no built-in monthly schedule; 30 days is the standard
     * approximation. A full sync is a correctness backstop, not a
     * calendar-precise event, so the drift does not matter.
     *
     * @since 1.3.0
     */
    const SCHEDULE_MONTHLY = 'sadanalytics_every_thirty_days';

    /**
     * Object-cache group used by all SadAnalytics wp_cache_* calls.
     *
     * @since 1.0.0
     */
    const CACHE_GROUP = 'sadanalytics';

    /**
     * Option key for the flag set when a fatal sync exception requires the admin
     * to reconnect the provider: an auth or permission failure, not an invalid
     * request (SadAnalytics_Sync_Fatal_Exception::needs_reconnect()). Holds that provider's
     * id. Cleared on connect or disconnect, and by a later fetch step for the same
     * provider that succeeds (SadAnalytics_Batch_Processor).
     *
     * @since 1.1.0
     * @since 1.3.0 Invalid requests no longer set it; a successful step clears it.
     */
    const OPTION_PROVIDER_RECONNECT_REQUIRED = 'sadanalytics_provider_reconnect_required';

    /**
     * Cache key for the "any provider currently active?" sentinel.
     *
     * @since 1.0.0
     */
    const CACHE_KEY_IS_CONFIGURED = 'sadanalytics_is_configured';

    /**
     * Providers that ship in the box and are ALWAYS REGISTERED.
     *
     * NOT "always on". SadAnalytics_Provider_Manual::is_available() separately hides
     * manual entry's UI and AJAX endpoints when a connector already imports
     * off-processor payments. Registration must stay unconditional regardless,
     * because manual rows already on record keep counting in MRR, reports and
     * metrics — gating registration on availability would silently stop
     * previously-entered payments counting.
     *
     * Connector-backed providers are NOT here; SadAnalytics_Connector_Registry owns them.
     *
     * @since 1.2.33
     * @var string[]
     */
    const ALWAYS_REGISTERED_PROVIDERS = array( 'SadAnalytics_Provider_Stripe', 'SadAnalytics_Provider_Manual' );

    /**
     * Plugin instance.
     *
     * @var SadAnalytics_Core|null
     */
    private static $instance = null;

    /**
     * Admin instance.
     *
     * @var SadAnalytics_Admin|null
     */
    public $admin = null;

    /**
     * Admin pages registration (Phase 13 M2 — owns the 5-page menu IA +
     * shell asset enqueueing). Separate from SadAnalytics_Admin which owns Settings
     * rendering + admin notices.
     *
     * @since 1.0.0
     * @var SadAnalytics_Admin_Pages|null
     */
    public $admin_pages = null;

    /**
     * Encryption helper instance.
     *
     * @var SadAnalytics_Encryption|null
     */
    public $encryption = null;

    /**
     * Provider manager instance.
     *
     * @var SadAnalytics_Provider_Manager|null
     */
    public $provider_manager = null;

    /**
     * Sync manager instance.
     *
     * @var SadAnalytics_Sync_Manager|null
     */
    public $sync_manager = null;

    /**
     * Get the singleton instance.
     *
     * @since 1.0.0
     * @return SadAnalytics_Core
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor.
     * Private to enforce singleton pattern.
     *
     * @since 1.0.0
     */
    private function __construct() {
        $this->init_hooks();
    }

    /**
     * Prevent cloning.
     *
     * @since 1.0.0
     * @return void
     */
    private function __clone() {}

    /**
     * Prevent unserialization.
     *
     * @since 1.0.0
     * @return void
     * @throws \Exception If attempting to unserialize.
     */
    public function __wakeup() {
        throw new \Exception( esc_html__( 'Cannot unserialize singleton.', 'sad-subscription-analytics' ) );
    }

    /**
     * Initialize hooks.
     *
     * @since 1.0.0
     * @return void
     */
    private function init_hooks() {
        // Stage 2.3 — install the error-isolation net FIRST so it is in place
        // before any other SadAnalytics component can throw during boot.
        SadAnalytics_Error_Handler::init();

        // Access control: SadAnalytics' two capabilities, granted by manage_options
        // (SadAnalytics Pro replaces this grant with its Access list once one is saved). Registered
        // FIRST (right after the error net) and unconditionally, so the two SadAnalytics
        // capabilities resolve everywhere — admin pages, AJAX, and any
        // current_user_can() call — not only inside is_admin().
        SadAnalytics_Access::init();

        // Load global helper functions (Phase 10+). Must be required before any
        // component that calls sadanalytics_format_currency().
        require_once SADANALYTICS_PLUGIN_DIR . 'includes/functions.php';

        // No load_plugin_textdomain(): on WordPress.org, WordPress (4.6+) loads
        // this slug's language packs itself, and Plugin Check flags the call.
        // languages/ ships only the .pot template.

        // Boot encryption helper.
        $this->encryption = new SadAnalytics_Encryption();

        // Boot provider registry and register all built-in providers.
        //
        // ORDER IS A CONTRACT: always-registered providers first, then every
        // enabled connector, then the sadanalytics_register_providers action LAST, so a
        // third-party listener always sees a fully populated manager.
        //
        // Each provider's own boot() owns the switch-on sequence (construct,
        // optional eager provider row, register, register its listeners), so
        // this bootstrap no longer knows any provider's internals — Stripe's
        // run-scoped cache-cleanup listener included. A DETECTED connector is
        // enabled by default (SadAnalytics_Connector_Registry::is_enabled is default-on
        // unless explicitly turned off), so it registers + syncs without relying
        // on a one-time auto-enable option being written and persisted — the PDW
        // failure mode where the enabled-list option was empty and the connector
        // silently never synced.
        $this->provider_manager = new SadAnalytics_Provider_Manager();
        foreach ( self::ALWAYS_REGISTERED_PROVIDERS as $sadanalytics_provider_class ) {
            call_user_func( array( $sadanalytics_provider_class, 'boot' ), $this->provider_manager );
        }
        SadAnalytics_Connector_Registry::boot_enabled_connectors( $this->provider_manager );

        /**
         * Fires after all built-in providers are registered with the provider manager.
         *
         * Use this action to register additional payment providers without modifying
         * the plugin core.
         *
         * SadAnalytics boots at `plugins_loaded` priority 20, and fires this action during
         * that boot. Add your callback BEFORE then: at file scope in your plugin's
         * main file, or on `plugins_loaded` at a priority below 20. (The previous
         * wording said "priority > 10", which is wrong in both directions —
         * priorities 11-19 run before SadAnalytics, and anything above 20 is too late.)
         *
         * Example:
         *     add_action( 'sadanalytics_register_providers', 'my_plugin_register_providers' );
         *     function my_plugin_register_providers( SadAnalytics_Provider_Manager $manager ) {
         *         $manager->register( new My_Custom_Provider() );
         *     }
         *
         * ⚠ MAP YOUR SUBSCRIPTION STATUSES TO SADANALYTICS' COLUMN VOCABULARY. Nothing
         * downstream translates them. SIX values are consumed:
         *
         *     active  trialing  past_due  paused  cancelled  unpaid
         *
         * Note `cancelled` with TWO Ls, which is not the spelling Stripe or most
         * other payment APIs use. SadAnalytics_Provider_Stripe translates `canceled` at its
         * own boundary; your provider is responsible for the same at its own.
         *
         * ⚠ `unpaid` IS NOT INTERCHANGEABLE WITH `past_due`, and mapping your
         * dunning state onto the wrong one loses real signal. The two together
         * are SadAnalytics_Metrics_Calculator::DUNNING_STATUSES, which drives At-risk MRR,
         * the Subscriptions report's MRR card, the At-risk drill-down's status
         * list in dashboard/hero.php, involuntary-churn classification, and the
         * dunning `status_changed` event the model writes on ingest. ⚠ THIS LIST
         * NAMED THE "PAST DUE" FILTER CHIP UNTIL 1.2.38, WHICH IS NO LONGER A
         * CONSUMER: that release made `past_due` mean past_due alone in the
         * report vocabulary, gave `unpaid` its own checkbox, and deleted the
         * PAST_DUE expansion from status_where_clause(). `past_due`
         * is additionally in MRR_STATUSES, SUBSCRIBER_STATUSES and
         * ACTIVE_STATUSES; `unpaid` is in none of the three. Use whichever your
         * provider actually means.
         *
         * (All six are SadAnalytics_Subscription_Status::ACTIVE, TRIALING, PAST_DUE,
         * PAUSED, CANCELLED and UNPAID. Do not read that class's full constant
         * list as the vocabulary either: it also declares CURRENT and PENDING,
         * which its own docblocks record as never appearing in the column, plus
         * URL_PARAM and the REASON_* set.)
         *
         * A value outside those six is stored VERBATIM and matches no status set,
         * so the subscription counts as neither active, at-risk, nor cancelled.
         * Nothing warns: the model layer does not check the status. Phase-5 task
         * 47 settled the vocabulary by declaring all six as constants and added
         * no validation.
         *
         * ⚠ TWO OTHER ROUTES CARRY THE SAME CONTRACT, because neither passes
         * through this action: `sadanalytics_normalize_subscription`, which fires on the
         * FIRST-PARTY Stripe record AFTER it has been translated, so a callback
         * rewriting `status` there reaches the column unfiltered; and
         * `sadanalytics_active_providers`, which lets an extension inject a virtual
         * provider that the sync path will use without it ever having registered
         * here -- and in practice only one extending SadAnalytics_Provider_Base, but the
         * guarantee is NARROWER than this block used to claim. It named
         * SadAnalytics_Batch_Processor::resolve_provider() as a gate; that method has no
         * `instanceof` check and never has. The two real gates are
         * SadAnalytics_Sync_Manager::start_sync_for_all_active(), which skips anything
         * not extending SadAnalytics_Provider_Base, and the ACTIVE-cache fast path of
         * SadAnalytics_Provider_Manager::get_provider_instance(), which matches only
         * SadAnalytics_Provider_Base. That method's DB-fallback arm does NOT: it returns
         * a registered interface-only implementor unchanged.
         *
         * @param SadAnalytics_Provider_Manager $provider_manager The provider registry instance.
         */
        do_action( 'sadanalytics_register_providers', $this->provider_manager );

        // Boot sync manager and register all Action Scheduler hooks.
        // Action Scheduler must be active (bundled with WooCommerce or standalone plugin).
        if ( ! function_exists( 'as_schedule_single_action' ) ) {
            add_action( 'admin_notices', array( $this, 'notice_missing_action_scheduler' ) );
        } else {
            $this->sync_manager = new SadAnalytics_Sync_Manager();
            $this->sync_manager->init();
        }

        // Phase 15: pattern detector — no boot-time hooks, but init() is called
        // here to match the cohort-calculator registration pattern and allow
        // future hook additions without touching SadAnalytics_Core.
        SadAnalytics_Pattern_Detector::init();

        // Phase 15: metrics recalculation after admin write-back actions
        // (confirm detected subscription / mark as one-time).
        SadAnalytics_Metrics_Calculator::init();

        // Phase 12: the cohort calculator no longer auto-listens on
        // sadanalytics_metrics_calculated. init() is kept as a no-op for registration
        // symmetry; cohorts are invoked explicitly by SadAnalytics_Post_Sync and
        // SadAnalytics_Recalc::recalc().
        SadAnalytics_Cohort_Calculator::init();

        // Stage 1.5.1 — bump the report cache version after every completed sync
        // so all report transients invalidate at once (the version is folded into
        // every cache key). Priority 30: after metrics (10) and user-matching (20),
        // so caches rebuild against fresh snapshots.
        add_action( 'sadanalytics_sync_completed', array( 'SadAnalytics_Report_Cache', 'bump_version' ), 30, 2 );

        // Stage 1.5.2 — async recalc of a provider's metrics + cohorts after a
        // manual mutation (or any other deferred-recalc caller). Registered
        // unconditionally (Action Scheduler runs without admin context).
        add_action( SadAnalytics_Recalc::RECALC_HOOK, array( 'SadAnalytics_Recalc', 'recalc' ), 10, 1 );

        // Milestone 5 (1A.22) -- register the free "data gap" detectors on the
        // sadanalytics_gap_detectors registry so the acquisition surfaces added in later
        // M5 tasks can show what Pro adds. Named callback (closures on hooks are
        // banned); value-first single argument, per the filter contract.
        add_filter( 'sadanalytics_gap_detectors', array( $this, 'register_gap_detectors' ) );

        // Register AJAX handlers (checks permissions internally; safe to hook unconditionally).
        SadAnalytics_Ajax_Handler::init();

        // The manual-payment AJAX handlers + CSV-template stream moved to the SadAnalytics
        // Pro add-on at Milestone 3.4b (registered by SadAnalytics_Pro::boot()); the free
        // core no longer registers them.

        // Initialize admin functionality.
        if ( is_admin() ) {
            $this->admin       = new SadAnalytics_Admin();
            // Phase 13 M2 — owns the 5-page IA + asset enqueueing for the
            // persistent shell. Must instantiate AFTER SadAnalytics_Admin since
            // SadAnalytics_Admin_Pages::register_menu() references sadanalytics()->admin's
            // render_settings_page callback.
            $this->admin_pages = new SadAnalytics_Admin_Pages();

            // Phase 17 — onboarding wizard (modal on first SadAnalytics admin page load).
            SadAnalytics_Onboarding_Wizard::init();
        }

        // Phase 18 — weekly email digest. Registered outside is_admin() because
        // cron callbacks fire without admin context.
        SadAnalytics_Email_Digest::init();

        // Stage 2.1 — GDPR personal-data exporter + eraser + policy content.
        // Registered unconditionally: the export/erase process runs via
        // admin-ajax in batches and policy content registers on admin_init.
        SadAnalytics_Privacy::init();

        // 1.3.0 — SadAnalytics' icon, copy and styles on the Freemius SDK's screens.
        // Outside is_admin() so the SDK filters are set wherever it reads them.
        // A no-op where the SDK is not initialised (the PHPUnit suites).
        SadAnalytics_Freemius::init();

        // Onboarding "skip this session" flag is cleared on login so the wizard
        // re-evaluates real site state on each new session. Registered outside
        // is_admin() because wp_login fires on the (non-admin) login request.
        add_action( 'wp_login', array( 'SadAnalytics_Onboarding_Wizard', 'clear_session_skip' ), 10, 2 );

        // Register cron schedules.
        add_filter( 'cron_schedules', array( $this, 'add_cron_schedules' ) );

        // Schedule sync events.
        add_action( 'init', array( $this, 'schedule_events' ) );

        // Handle the scheduled sync cron event.
        add_action( self::CRON_DAILY_SYNC, array( $this, 'run_scheduled_sync' ) );

        // Handle the monthly full-sync reconciliation cron event.
        add_action( self::CRON_MONTHLY_SYNC, array( $this, 'run_scheduled_full_sync' ) );

        // Self-healing sync: reconciler cron tick + heartbeat signal.
        add_action( SadAnalytics_Sync_Reconciler::TICK_HOOK, array( 'SadAnalytics_Sync_Reconciler', 'tick' ) );
        add_filter( 'heartbeat_received', array( 'SadAnalytics_Sync_Reconciler', 'on_heartbeat' ), 10, 3 );

        /**
         * Fires after SadAnalytics has fully initialized all components.
         *
         * All providers, AJAX handlers, and admin classes are loaded when this action
         * fires. It is safe to call any SadAnalytics public API method from this point onward.
         *
         * @param SadAnalytics_Core $instance The SadAnalytics_Core singleton instance.
         */
        do_action( 'sadanalytics_init', $this );
    }

    /**
     * Append the free core's built-in gap detectors to the sadanalytics_gap_detectors
     * registry.
     *
     * Registered from init_hooks() (tracker 1A.22). The renewals detector is
     * provider-agnostic; the PMPro detector is the sanctioned section-13
     * provider-name exception. Value-first, single argument, per the filter
     * contract; consumers reach the open gaps through
     * SadAnalytics_Gap_Detectors::detected().
     *
     * @since 1.3.0
     * @param array $detectors Gap detectors registered so far.
     * @return array The detectors with the free core's own appended.
     */
    public function register_gap_detectors( $detectors ) {
        $detectors   = (array) $detectors;
        $detectors[] = new SadAnalytics_Gap_Detector_Renewals();
        $detectors[] = new SadAnalytics_Gap_Detector_Pmpro();

        return $detectors;
    }

    /**
     * Add custom cron schedules.
     *
     * @since 1.0.0
     * @param array $schedules Existing schedules.
     * @return array Modified schedules.
     */
    public function add_cron_schedules( $schedules ) {
        $schedules[ self::SCHEDULE_6H ] = array(
            'interval' => 6 * HOUR_IN_SECONDS,
            'display'  => __( 'Every 6 hours', 'sad-subscription-analytics' ),
        );

        $schedules[ self::SCHEDULE_12H ] = array(
            'interval' => 12 * HOUR_IN_SECONDS,
            'display'  => __( 'Every 12 hours', 'sad-subscription-analytics' ),
        );

        $schedules[ self::SCHEDULE_MONTHLY ] = array(
            'interval' => 30 * DAY_IN_SECONDS,
            'display'  => __( 'Once a month (SadAnalytics full sync)', 'sad-subscription-analytics' ),
        );

        $schedules[ SadAnalytics_Sync_Reconciler::TICK_SCHEDULE ] = array(
            'interval' => MINUTE_IN_SECONDS,
            'display'  => __( 'Every minute (SadAnalytics sync tick)', 'sad-subscription-analytics' ),
        );

        return $schedules;
    }

    /**
     * Allowed `sync_frequency` setting values mapped to their display labels.
     *
     * Single source of truth used by the AJAX sanitiser, the cron-schedule
     * mapper, and the settings tab `<option>` loop.
     *
     * @since 1.0.0
     * @return array<string, string> Frequency slug => translated label.
     */
    public static function allowed_sync_frequencies() {
        return array(
            'every_6_hours'  => __( 'Every 6 hours', 'sad-subscription-analytics' ),
            'every_12_hours' => __( 'Every 12 hours', 'sad-subscription-analytics' ),
            'daily'          => __( 'Daily', 'sad-subscription-analytics' ),
            'manual'         => __( 'Manual', 'sad-subscription-analytics' ),
        );
    }

    /**
     * Translate a `sync_frequency` setting value into a WP-Cron recurrence slug.
     *
     * Returns `false` for `'manual'` (no schedule), `null` for an unknown
     * frequency, and the recurrence slug otherwise.
     *
     * @since 1.0.0
     * @param string $frequency Frequency slug from settings.
     * @return string|false|null Cron recurrence slug, false for manual, null for unknown.
     */
    public static function frequency_to_schedule( $frequency ) {
        switch ( $frequency ) {
            case 'every_6_hours':
                return self::SCHEDULE_6H;
            case 'every_12_hours':
                return self::SCHEDULE_12H;
            case 'daily':
                return 'daily';
            case 'manual':
                return false;
        }
        return null;
    }

    /**
     * Reschedule the daily sync cron event to match the given frequency.
     *
     * Single canonical reschedule path used by both the AJAX settings save and
     * the boot-time `schedule_events()` self-correction.
     *
     * @since 1.0.0
     * @param string $frequency Frequency slug from settings.
     * @return void
     */
    public static function reschedule_daily_sync( $frequency ) {
        $schedule = self::frequency_to_schedule( $frequency );
        if ( null === $schedule ) {
            $schedule = 'daily';
        }

        $event = wp_get_scheduled_event( self::CRON_DAILY_SYNC );

        if ( false === $schedule ) {
            if ( $event ) {
                wp_clear_scheduled_hook( self::CRON_DAILY_SYNC );
            }
            return;
        }

        if ( ! $event || ( is_object( $event ) && $event->schedule !== $schedule ) ) {
            // Schedule the FIRST run one full interval out, NOT at time(): firing
            // immediately on a fresh install collides with the onboarding full sync,
            // creating a competing second run that the status poller then follows.
            if ( $event ) {
                wp_clear_scheduled_hook( self::CRON_DAILY_SYNC );
            }
            $schedules = wp_get_schedules();
            $interval  = isset( $schedules[ $schedule ]['interval'] ) ? (int) $schedules[ $schedule ]['interval'] : DAY_IN_SECONDS;
            wp_schedule_event( time() + $interval, $schedule, self::CRON_DAILY_SYNC );
        }
    }

    /**
     * Schedule recurring events.
     *
     * Only runs in admin or cron contexts — front-end requests skip this
     * entirely to avoid a DB round-trip on every page load.
     *
     * @since 1.0.0
     * @return void
     */
    public function schedule_events() {
        if ( ! is_admin() && ! wp_doing_cron() ) {
            return;
        }
        $settings  = get_option( self::OPTION_SETTINGS, array() );
        $frequency = sanitize_key( isset( $settings['sync_frequency'] ) ? $settings['sync_frequency'] : 'daily' );
        self::reschedule_daily_sync( $frequency );

        if ( ! wp_next_scheduled( SadAnalytics_Sync_Reconciler::TICK_HOOK ) ) {
            wp_schedule_event( time(), SadAnalytics_Sync_Reconciler::TICK_SCHEDULE, SadAnalytics_Sync_Reconciler::TICK_HOOK );
        }

        // Monthly full-sync reconciliation backstop. Offset the first run one
        // full interval out. Activation schedules the daily cron but runs no
        // sync of its own -- the first full sync is owner-triggered during
        // onboarding -- and a backstop has no drift to reconcile until the
        // daily sync has been running a while, so firing it at activation
        // would be premature (or, on a configured reactivation, redundant).
        if ( ! wp_next_scheduled( self::CRON_MONTHLY_SYNC ) ) {
            wp_schedule_event( time() + 30 * DAY_IN_SECONDS, self::SCHEDULE_MONTHLY, self::CRON_MONTHLY_SYNC );
        }
    }

    /**
     * Show an admin notice when Action Scheduler is not available.
     *
     * @since 1.0.0
     * @return void
     */
    public function notice_missing_action_scheduler(): void {
        if ( ! SadAnalytics_Access::current_user_can_manage() ) {
            return;
        }
        echo '<div class="notice notice-error"><p>' .
            esc_html__( 'Sad Subscription Analytics: Action Scheduler failed to initialise. Please deactivate and reactivate the plugin, or run composer install in the plugin directory.', 'sad-subscription-analytics' ) .
            '</p></div>';
    }

    /**
     * Handle the sadanalytics_daily_sync cron event.
     *
     * Bails silently when no provider is active so orphaned cron runs are harmless.
     *
     * @since 1.0.0
     * @return void
     */
    public function run_scheduled_sync(): void {
        if ( ! $this->sync_manager || ! $this->is_configured() ) {
            return;
        }

        try {
            $this->sync_manager->run_daily_sync();
        } catch ( \Throwable $e ) {
            if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
                SadAnalytics_Error_Handler::capture( $e, array( 'context' => 'cron', 'hook' => self::CRON_DAILY_SYNC ) );
            }
            return;
        }

        try {
            // Retention sweep: keeps wp_sadanalytics_sync_jobs from growing without bound.
            // A failure here is logged but must never block the sadanalytics_run_sync hook below.
            $this->sync_manager->sweep_old_jobs();
        } catch ( \Throwable $e ) {
            if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
                SadAnalytics_Error_Handler::capture( $e, array( 'context' => 'cron_jobs_sweep', 'hook' => self::CRON_DAILY_SYNC ) );
            }
        }

        /**
         * Fires after the incremental sync pipeline has been dispatched.
         *
         * @param SadAnalytics_Core $instance The SadAnalytics_Core singleton instance.
         */
        do_action( 'sadanalytics_run_sync', $this );
    }

    /**
     * Handle the sadanalytics_monthly_full_sync cron event.
     *
     * Runs a FULL sync of every active provider once a month so any drift the
     * daily incremental missed is reconciled. Bails silently when no provider is
     * active so orphaned cron runs are harmless, and never lets a throwable fatal
     * the cron (the fire-and-forget mirror of run_scheduled_sync()).
     *
     * Passes $kick_inline = false: like the daily cron, no UI is waiting, so the
     * first batch stays fully async and this cron request returns promptly rather
     * than making real provider API calls in-process.
     *
     * Safe to fire while a sync is already running. start_full_sync() runs each
     * active provider through SadAnalytics_Sync_Manager::start_sync(), whose per-provider
     * duplicate-job guard (SadAnalytics_Sync_Job::find_active_state_for_provider()) refuses
     * a second job for any provider that already has a non-stalled active job —
     * so no duplicate concurrent run is ever created.
     *
     * @since 1.3.0
     * @return void
     */
    public function run_scheduled_full_sync(): void {
        if ( ! $this->sync_manager || ! $this->is_configured() ) {
            return;
        }

        try {
            $this->sync_manager->start_full_sync( false );

            /**
             * Fires after the monthly full-sync pipeline has been dispatched.
             *
             * The monthly reconciliation sibling of sadanalytics_run_sync (the daily
             * seam). Kept as a DISTINCT hook because sadanalytics_run_sync is the
             * documented daily-incremental dispatch: this lets a listener react
             * to the monthly full reconciliation without also firing on every
             * daily run. Fires only on a successful dispatch (a throwable from
             * start_full_sync() jumps to the catch below and skips it) and
             * passes the SadAnalytics_Core singleton -- the object IS the contract.
             *
             * @since 1.3.0
             * @param SadAnalytics_Core $instance The SadAnalytics_Core singleton instance.
             */
            do_action( 'sadanalytics_run_full_sync', $this );
        } catch ( \Throwable $e ) {
            if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
                SadAnalytics_Error_Handler::capture( $e, array( 'context' => 'cron', 'hook' => self::CRON_MONTHLY_SYNC ) );
            }
        }
    }

    /**
     * Get plugin settings.
     *
     * @since 1.0.0
     * @param string|null $key Specific setting key or null for all settings.
     * @param mixed       $default Default value if key not found.
     * @return mixed
     */
    public function get_setting( $key = null, $default = null ) {
        static $cache = null;
        if ( null === $cache ) {
            $cache = get_option( self::OPTION_SETTINGS, array() );
        }

        if ( is_null( $key ) ) {
            return $cache;
        }

        return isset( $cache[ $key ] ) ? $cache[ $key ] : $default;
    }

    /**
     * Check if the plugin is properly configured.
     *
     * @since 1.0.0
     * @return bool
     */
    public function is_configured(): bool {
        $cached = wp_cache_get( self::CACHE_KEY_IS_CONFIGURED, self::CACHE_GROUP );

        if ( false !== $cached ) {
            return (bool) $cached;
        }

        // Reuse the provider manager's request-scoped cache so this doesn't
        // duplicate the SELECT that get_active_providers() already runs.
        $active     = $this->provider_manager
            ? $this->provider_manager->get_active_providers()
            : array();
        $configured = ! is_wp_error( $active ) && ! empty( $active );

        // Long TTL is safe because connect/disconnect handlers explicitly
        // delete the cache entry. On non-persistent caches the entry only
        // lives for the request anyway.
        wp_cache_set( self::CACHE_KEY_IS_CONFIGURED, (int) $configured, self::CACHE_GROUP, HOUR_IN_SECONDS );

        return $configured;
    }
}
