<?php
/**
 * Plugin Name:       Sad Subscription Analytics
 * Plugin URI:        https://sadanalytics.com
 * Description:       MRR, churn, LTV and cohorts for your subscription business, right inside WordPress.
 * Version:           1.3.2
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            Sadik Bhimani
 * Author URI:        https://sadanalytics.com/about/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sad-subscription-analytics
 * Domain Path:       /languages
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Freemius SDK bootstrap (task 1A.21). sadanalytics_fs() is the accessor used across the
 * SadAnalytics Pro seam; the SDK powers the opt-in (install analytics + email channel)
 * and, through its Add-Ons page, the in-admin route to buying SadAnalytics Pro
 * (decision D5). Runs early, right after the direct-access guard, so Freemius
 * hooks register before the rest of boot. The add-on waits on the sadanalytics_fs_loaded
 * action below before initialising its own SDK (see addons/sadanalytics-pro/sadanalytics-pro.php).
 *
 * has_addons is TRUE (Freemius generated false): SadAnalytics Pro is a registered add-on
 * of this plugin (id 39879), and that flag, with the Add-Ons entry on, is what surfaces
 * the in-admin purchase of SadAnalytics Pro. After a purchase the page offers a download,
 * not an install: as a WordPress.org plugin (is_org_compliant) this plugin may not install
 * code from elsewhere (the SDK's is_allowed_to_install()). Confirm on the live sandbox
 * test (tracker 2.6a).
 *
 * The SDK's menu entries are set off except Add-Ons, so the SadAnalytics menu holds
 * SadAnalytics' pages plus Add-Ons (owner's decision 2026-09-29; Add-Ons turned on
 * 2026-11-11 for the release that puts SadAnalytics Pro on sale). With it on, the SDK
 * also adds an Add-Ons link to this plugin's row on the Plugins screen; neither shows
 * while the opt-in is still unanswered. Pricing and affiliation are set off too, so an
 * affiliate programme or a paid plan added in the Freemius dashboard cannot add a menu
 * entry (the SDK's affiliate-programme notice is turned off separately, in
 * SadAnalytics_Freemius::init()).
 * Account stays reachable, unlisted, from the Settings Diagnostics tab
 * (SadAnalytics_Freemius::account_url()), and its tab bar links to Add-Ons. Contact is
 * off because free users are supported on the WordPress.org forum. The Add-Ons page
 * lists SadAnalytics Pro once, in the Freemius dashboard, its plans are released and
 * "Show add-on in the WP Admin Add-Ons marketplace" is on, and up to a day later on a
 * live site, which caches the list for 24 hours; until then it can only say it failed
 * to load the list. So release this plugin only after SadAnalytics Pro is listed. After
 * the opt-in or a skip the SDK lands on this top-level menu's page, the SadAnalytics
 * dashboard, by default.
 *
 * Skipped under the WordPress PHPUnit suite (WP_TESTS_DOMAIN defined), so the suites,
 * the add-on's included (its test bootstrap requires this file), run SadAnalytics without
 * the Freemius SDK. The add-on skips its own SDK the same way, which is what keeps
 * SadAnalytics_Pro_Licence at its no-Freemius default there. The real SDK behaviour is
 * checked live on the licensed dev site, not in unit tests.
 */
if ( ! defined( 'WP_TESTS_DOMAIN' ) && ! function_exists( 'sadanalytics_fs' ) ) {
	/**
	 * Accessor for this plugin's Freemius instance.
	 *
	 * @since 1.3.0
	 * @return Freemius
	 */
	function sadanalytics_fs() {
		global $sadanalytics_fs;

		if ( ! isset( $sadanalytics_fs ) ) {
			require_once dirname( __FILE__ ) . '/vendor/freemius/start.php';

			$sadanalytics_fs = fs_dynamic_init(
				array(
					'id'               => '39878',
					'slug'             => 'sad-subscription-analytics',
					'premium_slug'     => 'sad-subscription-analytics-premium',
					'type'             => 'plugin',
					'public_key'       => 'pk_459e369bdadd9eb1d5a1cb321bc5b',
					'is_premium'       => false,
					'has_addons'       => true,
					'has_paid_plans'   => false,
					'is_org_compliant' => true,
					'menu'             => array(
						'slug'        => 'sad-subscription-analytics',
						'account'     => false,
						'contact'     => false,
						'support'     => false,
						'addons'      => true,
						'pricing'     => false,
						'affiliation' => false,
					),
				)
			);
		}

		return $sadanalytics_fs;
	}

	// Init Freemius.
	sadanalytics_fs();
	// Signal to the SadAnalytics Pro add-on that the parent SDK is initiated.
	do_action( 'sadanalytics_fs_loaded' );
}

/**
 * Database version for migrations.
 *
 * v1.6 (Phase 11 consolidated 11+11a+11b+11c) ships no migration code.
 * Fresh-install path only: drop wp_sadanalytics_* tables and reactivate.
 * The activator self-check refuses activation on pre-1.6 schema.
 *
 * v1.12 (audit Batch B2.1): wp_sadanalytics_sync_jobs gains a real indexed
 * run_id VARCHAR(36) column + idx_run_id + idx_provider_id (provider_id,id);
 * wp_sadanalytics_subscription_events gains idx_sub_occurred (subscription_id,occurred_at).
 * Applied in-place via ensure_schema() with a SHOW-guarded run_migrations()
 * block (dbDelta is unreliable adding a plain column/KEY to an existing table
 * on some MySQL builds).
 *
 * v1.13 (audit Batch B4 follow-up): wp_sadanalytics_payments gains
 * idx_customer_status (customer_id,status,amount), making the Customers
 * report's indexed correlated LTV subquery (SUM(amount) over
 * status='succeeded') a covering, index-only scan rather than a
 * customer_id-only scan with PK lookups. Applied in-place via
 * ensure_schema() with the same SHOW-guarded run_migrations() pattern as v1.12.
 *
 * v1.14 (report default-sort follow-up): wp_sadanalytics_payments gains
 * idx_payment_date (payment_date), backing the Transactions report's
 * payment_date DESC default sort across all providers. Applied in-place
 * via ensure_schema() with the same SHOW-guarded run_migrations() pattern
 * as v1.12/v1.13.
 *
 * v1.15 (index hygiene): drops the redundant single-column provider_id /
 * customer_id keys on wp_sadanalytics_payments (both are leftmost-prefix subsets of
 * existing composites, so the optimizer already serves them off those) to
 * cut write amplification with no read regression. SHOW-guarded DROP KEY.
 *
 * v1.16 (customer-accuracy foreground sync, perf prerequisite): wp_sadanalytics_pattern_ignores
 * gains KEY customer_id (customer_id), backing the per-customer NOT EXISTS
 * guard in SadAnalytics_Model_Customer::prune_no_activity() with an index instead of a
 * full-table scan. Applied in-place via ensure_schema() with the same
 * SHOW-guarded run_migrations() pattern as v1.12-v1.15.
 *
 * v1.17 (referral-source data foundation): wp_sadanalytics_customers gains
 * referral_source VARCHAR(100) NULL DEFAULT NULL -- an owner-entered "where
 * did this customer come from" attribute, never written by any provider
 * sync (SadAnalytics_Model_Customer::upsert_batch() never includes it in its row
 * arrays, so SadAnalytics_DB_Helper::bulk_upsert()'s derived UPDATE set can never
 * touch it -- the same mechanism that protects wp_user_id). Applied
 * in-place via ensure_schema() with the same SHOW-guarded run_migrations()
 * pattern as v1.12-v1.16.
 *
 * v1.18 (referral-source index): wp_sadanalytics_customers gains
 * KEY idx_referral_source (referral_source), backing the equality filter
 * (c.referral_source = %s) added alongside the pre-freeze fix pass. Does
 * not serve the group-by dimension (a COALESCE expression -- functional
 * indexes need MySQL 8.0.13+, past this project's 5.7 floor) or sorting
 * (the column is deliberately not in sortable_columns()). Applied in-place
 * via ensure_schema() with the same SHOW-guarded run_migrations() pattern
 * as v1.12-v1.18.
 *
 * v1.19 (DDL corrections create_tables() cannot deliver to an existing
 * install): (a) explicit ENGINE=InnoDB on every SadAnalytics table -- dbDelta() parses
 * columns and keys and ignores CREATE TABLE *table options* entirely, so the
 * clause in create_tables() only ever reaches FRESH installs, and a server
 * with a MyISAM default silently produced non-transactional tables under a
 * plugin whose write-back path depends on transactions; (b) drops the
 * deprecated display width on wp_sadanalytics_subscriptions.cancel_at_period_end so it
 * matches its sibling booleans and this project's dbDelta formatting rule.
 * Both arms probe INFORMATION_SCHEMA first, and that guard is load-bearing
 * rather than stylistic: ALTER TABLE ... ENGINE=InnoDB rebuilds the whole
 * table even when it is already InnoDB, so an unguarded loop would rewrite
 * every payment row on every upgrade. A FAILED probe returns WP_Error rather
 * than being read as "nothing to do", so the stored version stays unbumped
 * and the step retries. See SadAnalytics_Activator::migrate_1_19().
 *
 * ⚠ THIS LIST IS A SECOND COPY. docs/reference.md carries the same account and
 * is the stated authority on technical facts -- but it is NOT tracked in this
 * repository, so it cannot simply be pointed at from here. Whichever is edited,
 * edit both: this list silently stopped at v1.18 while the constant below read
 * 1.19, and that is what two copies cost.
 */
define( 'SADANALYTICS_DB_VERSION', '1.19' );

/**
 * Pricing-logic version (Part 2 — launch correctness hardening).
 *
 * Bump this integer whenever the monthly_amount computation changes materially.
 * SadAnalytics_Model_Subscription::maybe_arm_recompute() compares it against that
 * PROVIDER's entry in the stored provider_id => version map at sync start, and
 * arms the one-shot amount_changed suppression for any provider that already
 * holds subscription rows and has not yet seen the new logic.
 *
 * @since 1.1.0
 * @since 1.2.34 Compared per provider (the stored option was a single scalar).
 * @since 1.2.34 Gated on the provider holding rows (was a completed full job).
 */
define( 'SADANALYTICS_PRICING_LOGIC_VERSION', 2 ); // bump whenever monthly_amount computation changes materially

/**
 * Beta-build flag (Stage 2.5). The default for error reporting on an install
 * that has never saved the setting. False in the public build: a new install
 * reports nothing until the site owner turns it on (Settings, then Diagnostics),
 * as WordPress.org requires. An install activated during the beta keeps the value
 * the activator saved then.
 *
 * @since 1.1.0
 * @since 1.3.0 False (was true for the private beta).
 */
if ( ! defined( 'SADANALYTICS_BETA_MODE' ) ) {
	define( 'SADANALYTICS_BETA_MODE', false );
}

/**
 * Sentry DSN for the opt-in error feed (Stage 2.5). A Sentry DSN is send-only
 * and safe to embed in distributed code. Reporting still only fires when the
 * site owner has opted in (Settings, then Diagnostics) and PII is scrubbed.
 *
 * @since 1.1.0
 */
if ( ! defined( 'SADANALYTICS_SENTRY_DSN' ) ) {
	define( 'SADANALYTICS_SENTRY_DSN', 'https://d3892b784b8461c08bc94beff27bb9c8@o4511529394962432.ingest.de.sentry.io/4511529402499152' );
}

/**
 * Plugin directory path.
 */
define( 'SADANALYTICS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/**
 * Plugin directory URL.
 */
define( 'SADANALYTICS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Plugin basename.
 */
define( 'SADANALYTICS_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Minimum PHP version.
 */
define( 'SADANALYTICS_MIN_PHP_VERSION', '7.4' );

/**
 * PHP extensions SadAnalytics cannot run without: curl and mbstring for the bundled
 * Stripe SDK, and openssl for encrypting the stored API key. (WordPress itself
 * requires json.) Checked right after the PHP version, below.
 *
 * @since 1.3.1
 */
define( 'SADANALYTICS_REQUIRED_PHP_EXTENSIONS', array( 'curl', 'mbstring', 'openssl' ) );

/**
 * Minimum WordPress version: the bundled Action Scheduler 4.2 requires 6.9.
 */
define( 'SADANALYTICS_MIN_WP_VERSION', '6.9' );

/**
 * The WordPress.org review form, opened by the review notice (shown once the
 * install is seven days old and has completed a sync). It depends only on the
 * plugin slug, so it is correct before the listing is approved.
 *
 * @since 1.0.0
 * @since 1.3.0 The WordPress.org review form (was a placeholder on sadanalytics.com).
 */
define( 'SADANALYTICS_REVIEW_URL', 'https://wordpress.org/support/plugin/sad-subscription-analytics/reviews/#new-post' );

/**
 * Check PHP version before proceeding.
 */
if ( version_compare( PHP_VERSION, SADANALYTICS_MIN_PHP_VERSION, '<' ) ) {
	add_action( 'admin_notices', 'sadanalytics_php_version_notice' );
	return;
}

/**
 * Check the PHP extensions before proceeding: without one, the plugin would fail
 * later, with a fatal error when a key is saved or Stripe is called.
 */
if ( array() !== sadanalytics_missing_php_extensions() ) {
	add_action( 'admin_notices', 'sadanalytics_php_extensions_notice' );
	return;
}

/**
 * The required PHP extensions this server does not have.
 *
 * @since 1.3.1
 * @param string[] $required The extensions to check (SADANALYTICS_REQUIRED_PHP_EXTENSIONS).
 * @return string[] The missing ones, in the order given.
 */
function sadanalytics_missing_php_extensions( array $required = SADANALYTICS_REQUIRED_PHP_EXTENSIONS ): array {
	$missing = array();
	foreach ( $required as $extension ) {
		if ( ! extension_loaded( $extension ) ) {
			$missing[] = $extension;
		}
	}
	return $missing;
}

/**
 * Display the missing PHP extensions error notice.
 *
 * @since 1.3.1
 * @param string[]|string $missing The missing extensions; anything else (WordPress
 *                                 passes an empty string) means work them out.
 * @return void
 */
function sadanalytics_php_extensions_notice( $missing = '' ) {
	if ( ! is_array( $missing ) ) {
		$missing = sadanalytics_missing_php_extensions();
	}
	if ( array() === $missing ) {
		return;
	}
	?>
	<div class="notice notice-error">
		<p>
			<?php
			printf(
				/* translators: %s: comma-separated list of PHP extension names */
				esc_html__( 'Sad Subscription Analytics needs these PHP extensions, which this server does not have: %s. Ask your host to enable them.', 'sad-subscription-analytics' ),
				esc_html( implode( ', ', $missing ) )
			);
			?>
		</p>
	</div>
	<?php
}

/**
 * Display PHP version error notice.
 *
 * @since 1.0.0
 * @return void
 */
function sadanalytics_php_version_notice() {
	?>
	<div class="notice notice-error">
		<p>
			<?php
			printf(
				/* translators: 1: Required PHP version, 2: Current PHP version */
				esc_html__( 'Sad Subscription Analytics requires PHP %1$s or higher. You are running PHP %2$s. Please upgrade your PHP version.', 'sad-subscription-analytics' ),
				esc_html( SADANALYTICS_MIN_PHP_VERSION ),
				esc_html( PHP_VERSION )
			);
			?>
		</p>
	</div>
	<?php
}

/**
 * Display notice when Composer dependencies are missing.
 *
 * @since 1.0.0
 * @return void
 */
function sadanalytics_missing_composer_deps_notice() {
	echo '<div class="notice notice-error"><p>' . esc_html__( 'Sad Subscription Analytics: Composer dependencies missing. Run composer install.', 'sad-subscription-analytics' ) . '</p></div>';
}

/**
 * Display notice when Action Scheduler is missing from the vendor directory.
 *
 * @since 1.0.0
 * @return void
 */
function sadanalytics_missing_action_scheduler_notice() {
	echo '<div class="notice notice-error"><p>' . esc_html__( 'Sad Subscription Analytics: Action Scheduler not found. Please reinstall the plugin.', 'sad-subscription-analytics' ) . '</p></div>';
}

/**
 * Load Composer dependencies (Stripe SDK, Action Scheduler, etc.)
 * before the SadAnalytics autoloader so Composer classes are available to all SadAnalytics classes.
 */
if ( file_exists( SADANALYTICS_PLUGIN_DIR . 'vendor/autoload.php' ) ) {
	require_once SADANALYTICS_PLUGIN_DIR . 'vendor/autoload.php';

	// Bootstrap bundled Action Scheduler. AS uses its own highest-version-wins
	// loading system, so this is safe even when WooCommerce is also active.
	$sadanalytics_as_file = SADANALYTICS_PLUGIN_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
	if ( file_exists( $sadanalytics_as_file ) ) {
		require_once $sadanalytics_as_file;
	} else {
		add_action( 'admin_notices', 'sadanalytics_missing_action_scheduler_notice' );
		return;
	}
} else {
	add_action( 'admin_notices', 'sadanalytics_missing_composer_deps_notice' );
	return;
}

/**
 * Plugin version.
 *
 * Defined only once every guard above has passed (PHP version, PHP extensions,
 * Composer, Action Scheduler): SadAnalytics Pro takes this constant as the sign that
 * the core has loaded, so defining it before a guard returned would let Pro run
 * against a core whose classes never loaded (a fatal error on every request).
 */
define( 'SADANALYTICS_VERSION', '1.3.2' );

/**
 * Load the autoloader.
 */
require_once SADANALYTICS_PLUGIN_DIR . 'includes/class-sadanalytics-autoloader.php';

/**
 * Initialize the autoloader.
 */
SadAnalytics_Autoloader::init();

/**
 * Load the shared execution-budget trait before any batch-processor or
 * post-sync class is instantiated. The autoloader only resolves class-sadanalytics-*
 * and interface-sadanalytics-* filenames; trait-sadanalytics-* files must be required explicitly.
 */
require_once SADANALYTICS_PLUGIN_DIR . 'includes/trait-sadanalytics-execution-budget.php';

/**
 * Load global functions + plugin constants (SADANALYTICS_DEFAULT_TRIAL_ROLE,
 * SADANALYTICS_TRIAL_ROLE_BANNED_CAPS, sadanalytics_now_utc(), sadanalytics_get_majority_currency(),
 * sadanalytics_get_eligible_trial_roles(), etc.) BEFORE the activation hook is
 * registered so SadAnalytics_Activator::set_default_options() can reference these
 * constants on first activation. (SadAnalytics_Core::init_hooks() also loads this
 * file later — require_once makes the second load a no-op.)
 */
require_once SADANALYTICS_PLUGIN_DIR . 'includes/functions.php';

/**
 * Run activation tasks.
 *
 * @since 1.0.0
 * @return void
 */
function sadanalytics_activate() {
	SadAnalytics_Activator::activate();
}
register_activation_hook( __FILE__, 'sadanalytics_activate' );

/**
 * Run deactivation tasks.
 *
 * @since 1.0.0
 * @return void
 */
function sadanalytics_deactivate() {
	SadAnalytics_Deactivator::deactivate();
}
register_deactivation_hook( __FILE__, 'sadanalytics_deactivate' );

/**
 * Check database version and run migrations if needed.
 *
 * @since 1.0.0
 * @return void
 */
function sadanalytics_check_db_version() {
	// Only run schema-altering migrations in admin or WP-Cron contexts,
	// never on unauthenticated front-end requests.
	if ( ! is_admin() && ! wp_doing_cron() ) {
		return;
	}

	// ensure_schema() is a no-op when already current, and otherwise runs
	// create_tables() (dbDelta) + run_migrations() under an atomic lock.
	SadAnalytics_Activator::ensure_schema();
}
// Priority 10: DB migrations run before Core init at priority 20.
add_action( 'plugins_loaded', 'sadanalytics_check_db_version', 10 );

/**
 * Redundant, non-authoritative upgrade trigger. When this fires the OLD plugin
 * version is still loaded in memory, so it runs the PREVIOUS ensure_schema() — it
 * must never do anything destructive the old code could do. The authoritative
 * mechanism for the new schema is sadanalytics_check_db_version() on the next load (trigger 2).
 *
 * @since 1.1.0
 * @param object $upgrader   WP_Upgrader instance.
 * @param array  $hook_extra Extra arguments passed to the upgrader.
 * @return void
 */
function sadanalytics_on_plugin_updated( $upgrader, $hook_extra ) {
	if ( ! is_array( $hook_extra ) || empty( $hook_extra['plugins'] ) ) {
		return;
	}
	if ( in_array( SADANALYTICS_PLUGIN_BASENAME, (array) $hook_extra['plugins'], true ) ) {
		SadAnalytics_Activator::ensure_schema();
	}
}
add_action( 'upgrader_process_complete', 'sadanalytics_on_plugin_updated', 10, 2 );

/**
 * Initialize the plugin.
 *
 * @since 1.0.0
 * @return SadAnalytics_Core
 */
function sadanalytics(): SadAnalytics_Core {
	return SadAnalytics_Core::instance();
}

// Priority 20: Core initialises after migrations have run at priority 10.
add_action( 'plugins_loaded', 'sadanalytics', 20 );
