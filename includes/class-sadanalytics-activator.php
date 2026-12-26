<?php
/**
 * Plugin activation handler.
 *
 * @package Sad_Subscription_Analytics
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the activator creates and migrates SadAnalytics' own tables and reads their live schema, so it queries them directly and never through a cache.

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Activator
 *
 * Handles plugin activation tasks including database table creation.
 */
class SadAnalytics_Activator {

	/**
	 * TTL (seconds) after which an upgrade lock is considered abandoned (crash/OOM)
	 * and may be stolen. 15 minutes — far longer than any real ensure_schema() run.
	 *
	 * @since 1.1.0
	 * @var int
	 */
	const UPGRADE_LOCK_TTL = 900;

	/** @since 1.1.0 @var string */
	const UPGRADE_LOCK_OPTION = 'sadanalytics_db_upgrade_lock';

	/**
	 * Run activation tasks.
	 *
	 * @since 1.0.0
	 * @since 1.2.33 The fallback OPTION_DB_VERSION stamp below now writes only
	 *               when the option is absent, instead of unconditionally --
	 *               see the inline comment at that line for why.
	 * @since 1.3.0  Probes for a first install for a new purpose:
	 *               is_first_install() lets a first install skip the upgrade
	 *               migrations, which patch old schemas and old rows.
	 * @since 1.3.0  Stamps the install epoch before ensure_schema(), whose
	 *               migrate_1_5 writes sadanalytics_settings, so a reinstall over
	 *               leftover tables gets its epoch.
	 * @return void
	 */
	public static function activate() {
		self::check_single_site();
		self::check_wp_version();
		self::check_db_server_version();
		self::check_pre_v16_schema();

		// Read BEFORE create_tables(), which is what makes the tables exist.
		$first_install = self::is_first_install();

		// Stamp the install epoch ONLY when sadanalytics_settings is genuinely absent --
		// a true first activation, or a reinstall over wp_sadanalytics_* tables that
		// survived a prior uninstall (uninstall.php only drops data when
		// delete_data_on_uninstall was opted in, and options can end up wiped
		// independently, e.g. a fresh WordPress install reusing a database that
		// still carries the old plugin tables). MUST run before anything here writes
		// sadanalytics_settings: migrate_1_5 inside ensure_schema() below, and
		// set_default_options(). A routine reactivate/update never re-stamps it
		// (sadanalytics_settings already exists), so leftover completed sync rows from
		// THIS SAME install keep correctly satisfying the onboarding SYNC step. See
		// SadAnalytics_Onboarding_State::sync_has_run_this_install().
		if ( false === get_option( SadAnalytics_Core::OPTION_SETTINGS, false ) ) {
			update_option( SadAnalytics_Onboarding_State::OPTION_INSTALL_EPOCH, sadanalytics_now_utc() );
		}

		// Always run — dbDelta is idempotent and creates any missing tables/columns.
		self::create_tables();
		self::check_v17_schema();

		// A first install has just been given the current schema by create_tables(),
		// so it has nothing to migrate: stamping the version makes ensure_schema()
		// below a no-op. The migrations patch OLD schemas and OLD rows. Run on a
		// first install they stopped at the v1.3 step on SQLite (WordPress
		// Playground has no JSON_UNQUOTE(), so activation died there).
		if ( $first_install ) {
			update_option( SadAnalytics_Core::OPTION_DB_VERSION, SADANALYTICS_DB_VERSION );
		}

		// Run migrations + version bump through the shared, locked path.
		// NOTE: ensure_schema() calls create_tables() again — intentional and harmless
		// (dbDelta is idempotent). Do NOT "optimise away" the create_tables() above; on a
		// fresh install (installed === SADANALYTICS_DB_VERSION) ensure_schema() is a no-op, so the
		// explicit create_tables() + check_v17_schema() is what builds + verifies the schema.
		$migration_result = self::ensure_schema();
		if ( is_wp_error( $migration_result ) ) {
			wp_die(
				esc_html( $migration_result->get_error_message() ),
				esc_html__( 'Database Migration Error', 'sad-subscription-analytics' ),
				array( 'back_link' => true )
			);
		}

		self::set_default_options();

		// Seed the admin-managed referral-source list once. add_option() (not
		// update_option()) so a re-activation never clobbers an admin's
		// customised list -- existing-wins.
		add_option( SadAnalytics_Referral_Source::OPTION, SadAnalytics_Referral_Source::defaults() );

		// ensure_schema() bumps the version itself on success, and a first install
		// was stamped above. This fallback covers only the narrow case where
		// OPTION_DB_VERSION has never been written, is_first_install() said no
		// (tables already on disk, or its probe failed), and ensure_schema()
		// above found the upgrade lock held: by a concurrent request, or by a
		// crashed run's lock no older than UPGRADE_LOCK_TTL.
		// ⚠ Stamping here then skips the migrations for good. That is safe for a
		// schema create_tables() just built, but leftover tables from an earlier
		// install can hold old rows a migration would fix (migrate_1_3 rewrites
		// event timestamps). The fallback predates the first-install stamp and is
		// kept unchanged; docs/OPEN-ITEMS.md records the gap. It must NOT run when the
		// option already holds a value: if another request is mid-upgrade (or
		// its migration later fails with a WP_Error), ensure_schema()
		// deliberately leaves that value unbumped so a later load retries it --
		// stamping it here unconditionally would permanently defeat that retry.
		if ( false === get_option( SadAnalytics_Core::OPTION_DB_VERSION, false ) ) {
			update_option( SadAnalytics_Core::OPTION_DB_VERSION, SADANALYTICS_DB_VERSION );
		}

		if ( ! get_option( SadAnalytics_Core::OPTION_ACTIVATED_AT ) ) {
			update_option( SadAnalytics_Core::OPTION_ACTIVATED_AT, sadanalytics_now_utc() );
		}

		$settings  = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		$frequency = isset( $settings['sync_frequency'] ) ? $settings['sync_frequency'] : 'daily';
		SadAnalytics_Core::reschedule_daily_sync( $frequency );

		// Phase 18 — schedule the digest cron if enabled and not already scheduled.
		if ( ! empty( $settings['digest_enabled'] )
			&& ! empty( $settings['digest_day'] )
			&& isset( $settings['digest_hour'] )
			&& false === wp_next_scheduled( SadAnalytics_Email_Digest::CRON_HOOK )
		) {
			wp_schedule_event(
				SadAnalytics_Email_Digest::next_event_timestamp(
					(int) $settings['digest_day'],
					(int) $settings['digest_hour']
				),
				'weekly',
				SadAnalytics_Email_Digest::CRON_HOOK
			);
		}

		// On (re)activation, always invalidate every cached report payload so any
		// freshly-deployed logic is never masked by a pre-activation cache.
		// The upgrade path (ensure_schema()) does the same for version-change loads.
		if ( class_exists( 'SadAnalytics_Report_Cache' ) ) {
			SadAnalytics_Report_Cache::bump_version();
		}

		// A fresh install has no sadanalytics_exchange_rates row yet (it is written lazily
		// by the sync manager on the first multi-currency detection) — seed it
		// autoloaded so the very first row is already 'yes' and never needs the
		// upgrade-path flip below. Existing rows are left untouched here.
		if ( false === get_option( SadAnalytics_Core::OPTION_EXCHANGE_RATES, false ) ) {
			add_option( SadAnalytics_Core::OPTION_EXCHANGE_RATES, array(), '', 'yes' );
		}

		// Defensive backstop, idempotent: on a real version-changing upgrade
		// ensure_schema() above already ran this (it acquired the upgrade
		// lock and completed the migration), so this is a harmless repeat.
		// It matters when ensure_schema() returned early because ANOTHER
		// concurrent request held the upgrade lock (see acquire_upgrade_lock())
		// -- this request would otherwise finish activate() without the flip
		// ever running for it. See flip_hot_options_autoload() (audit B1.4).
		self::flip_hot_options_autoload();

		// Targeted cache clear — do NOT call wp_cache_flush() which nukes every
		// plugin's cache on persistent-object-cache hosts (Redis/Memcached).
		wp_cache_delete( SadAnalytics_Core::CACHE_KEY_IS_CONFIGURED, SadAnalytics_Core::CACHE_GROUP );

		// Clear every user's per-session onboarding-skip flag so a (re)activation
		// always re-presents onboarding. Without this a stale flag from an earlier
		// session (it is otherwise only cleared on the next wp_login, and plugin
		// deletion does not purge it unless data-on-uninstall was opted in) would
		// suppress the auto-open even though we redirect to the dashboard.
		delete_metadata( 'user', 0, SadAnalytics_User_Pref::META_KEY_ONBOARDING_SKIPPED, '', true );

		// Trigger a one-shot redirect to the SadAnalytics dashboard on the next admin page
		// load. SadAnalytics_Admin::maybe_redirect_to_onboarding() reads the flag and says
		// when it does not redirect.
		set_transient( SadAnalytics_Admin::TRANSIENT_ACTIVATION_REDIRECT, 1, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Refuse activation on Multisite. The plugin is single-site only — no
	 * switch_to_blog(), no network options, no per-subsite scheduling.
	 *
	 * Network activation would run activate() once (main site) and leave
	 * subsites without default options or cron, i.e. undefined behaviour.
	 * Rather than half-support it, we stop cleanly with a clear message.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private static function check_single_site() {
		if ( ! is_multisite() ) {
			return;
		}

		deactivate_plugins( SADANALYTICS_PLUGIN_BASENAME );

		wp_die(
			esc_html__( 'Sad Subscription Analytics is a single-site plugin and does not support WordPress Multisite, so it cannot be activated on a Multisite network.', 'sad-subscription-analytics' ),
			esc_html__( 'Multisite Not Supported', 'sad-subscription-analytics' ),
			array( 'back_link' => true )
		);
	}

	/**
	 * Check WordPress version compatibility.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private static function check_wp_version() {
		global $wp_version;

		if ( version_compare( $wp_version, SADANALYTICS_MIN_WP_VERSION, '<' ) ) {
			deactivate_plugins( SADANALYTICS_PLUGIN_BASENAME );
			wp_die(
				sprintf(
					/* translators: 1: Required WordPress version, 2: Current WordPress version */
					esc_html__( 'Sad Subscription Analytics requires WordPress %1$s or higher. You are running WordPress %2$s.', 'sad-subscription-analytics' ),
					esc_html( SADANALYTICS_MIN_WP_VERSION ),
					esc_html( $wp_version )
				),
				esc_html__( 'Plugin Activation Error', 'sad-subscription-analytics' ),
				array( 'back_link' => true )
			);
		}
	}

	/**
	 * Whether the DB server meets SadAnalytics' JSON-function requirement.
	 *
	 * MySQL >= 5.7 or MariaDB >= 10.2. Uses the RAW server-version string from
	 * $wpdb->db_server_info() — NOT $wpdb->db_version(), which strips MariaDB's
	 * "5.5.5-" replication prefix and would falsely read MariaDB 10.6 as MySQL 5.5.
	 * Fails open on an unparseable string (runtime JSON support is the real gate).
	 *
	 * @since 1.1.0
	 * @param string $server_info Raw server version, e.g. "5.5.5-10.6.16-MariaDB" or "8.0.36".
	 * @return bool True if supported (or unparseable).
	 */
	public static function db_server_meets_requirement( $server_info ) {
		$server_info = (string) $server_info;

		if ( false !== stripos( $server_info, 'mariadb' ) ) {
			// Strip the optional "5.5.5-" replication-compat prefix, then read the version.
			$stripped = preg_replace( '/^5\.5\.5-/', '', $server_info );
			if ( preg_match( '/(\d+\.\d+(?:\.\d+)?)/', $stripped, $m ) ) {
				return version_compare( $m[1], '10.2', '>=' );
			}
			return true; // MariaDB but unparseable — fail open.
		}

		if ( preg_match( '/(\d+\.\d+(?:\.\d+)?)/', $server_info, $m ) ) {
			return version_compare( $m[1], '5.7', '>=' );
		}

		return true; // Unparseable — fail open.
	}

	/**
	 * Refuse activation when the DB server lacks JSON-function support.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private static function check_db_server_version() {
		global $wpdb;

		$info = method_exists( $wpdb, 'db_server_info' ) ? $wpdb->db_server_info() : '';
		if ( self::db_server_meets_requirement( $info ) ) {
			return;
		}

		deactivate_plugins( SADANALYTICS_PLUGIN_BASENAME );
		wp_die(
			sprintf(
				/* translators: %s: detected database server version string. */
				esc_html__( 'Sad Subscription Analytics requires MySQL 5.7+ or MariaDB 10.2+ (for JSON functions). Detected: %s. Please upgrade your database server.', 'sad-subscription-analytics' ),
				esc_html( $info )
			),
			esc_html__( 'Plugin Activation Error', 'sad-subscription-analytics' ),
			array( 'back_link' => true )
		);
	}

	/**
	 * Refuse activation if a pre-v1.6 schema is on disk.
	 *
	 * v1.6 requires `wp_sadanalytics_metrics.value` to be `BIGINT NULL` so insufficient-data
	 * rate rows can persist as SQL NULL. `dbDelta()` does not relax a column from
	 * NOT NULL to NULL — so an in-place upgrade from v1.5 would silently leave the
	 * column NOT NULL and the calculator would fail at sync time with a constraint
	 * violation. Catch that case here with a clear admin error directing the
	 * operator to drop tables and reactivate.
	 *
	 * Fresh installs (table missing) are allowed through — create_tables() will
	 * build the correct schema.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private static function check_pre_v16_schema() {
		global $wpdb;

		$table = SadAnalytics_DB_Helper::table( 'metrics' );

		// Single query against information_schema:
		//   NULL          → table or column does not exist (fresh install) — proceed.
		//   'YES'         → v1.6+ schema (column already nullable) — proceed.
		//   'NO'          → pre-v1.6 schema, abort with admin error.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$is_nullable = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
				 WHERE TABLE_SCHEMA = DATABASE()
				   AND TABLE_NAME = %s
				   AND COLUMN_NAME = 'value'",
				$table
			)
		);

		if ( 'NO' !== $is_nullable ) {
			return;
		}

		// Build the table-name list outside the translatable string so the message
		// stays valid as tables are added/renamed and translations don't need re-fuzzying.
		//
		// ⚠ FROM THE SINGLE SOURCE, NEVER BY HAND. This mapped
		// `$wpdb->prefix . $name` over a hand-written list that omitted the `sadanalytics_`
		// segment, so the abort said `DROP TABLE wp_customers, wp_subscriptions,
		// ...` -- tables this plugin does not own. An operator following it would
		// have targeted the wrong names and still not fixed the mismatch the
		// message exists to fix.
		//
		// ⚠ AND THE LIST MUST BE DROPPED WITH `IF EXISTS`, WHICH IS WHY THE
		// STRING BELOW SAYS SO. This runs BEFORE create_tables(), against the
		// on-disk pre-v1.6 schema, and the canonical list includes tables that
		// postdate it -- pattern_ignores is v1.7, errors is v1.8. Without
		// `IF EXISTS` the statement fails with ER_NO_SUCH_TABLE, and MySQL 8.0's
		// atomic DDL then drops NOTHING, leaving the user exactly where they
		// started. The hand list did not have this problem only because it
		// happened to name the v1.5 table set; reading the single source is still
		// right, but it moves the correctness into the `IF EXISTS`.
		//
		// Scope, so nobody hand-adds to it again: this names every CURRENT table,
		// not everything SadAnalytics ever created. The legacy sadanalytics_sync_log is dropped by
		// v1.5's own migration. Adding a name by hand here reintroduces the exact
		// defect this line removed.
		$drop_targets = implode( ', ', SadAnalytics_DB_Helper::all_table_names() );

		wp_die(
			wp_kses_post( sprintf(
				/* translators: %s: comma-separated list of SadAnalytics table names to drop. */
				__( 'Sad Subscription Analytics: schema mismatch. The <code>wp_sadanalytics_metrics.value</code> column is <code>NOT NULL</code> but plugin v1.6 requires it to be nullable. <code>dbDelta()</code> cannot relax this constraint in place, so an upgrade migration is not supported for this change. Please drop the SadAnalytics tables manually (<code>DROP TABLE IF EXISTS %s</code>) and reactivate the plugin. This will recreate the schema at version 1.6 with the correct column types.', 'sad-subscription-analytics' ),
				esc_html( $drop_targets )
			) ),
			esc_html__( 'SadAnalytics Activation: Schema Drop Required', 'sad-subscription-analytics' ),
			array( 'back_link' => true )
		);
	}

	/**
	 * Verify the v1.7-introduced schema is in place after create_tables() (still required at v1.8+).
	 *
	 * Three checks: (a) wp_sadanalytics_pattern_ignores table exists; (b) ENGINE=InnoDB on
	 * all three transactional tables; (c) interval_days column exists on
	 * wp_sadanalytics_subscriptions. Refuses activation with an admin error if any fail.
	 * The checks run after create_tables() so they catch environments where the
	 * DB server overrides ENGINE=InnoDB at the server level.
	 *
	 * Note: the v1.8 wp_sadanalytics_errors table is intentionally NOT hard-checked here
	 * because the error store degrades gracefully (class_exists guard + silent bail
	 * in SadAnalytics_Error_Store) if the table is missing; it does not need a hard gate at
	 * activation time.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private static function check_v17_schema() {
		global $wpdb;

		// (a) Pattern ignores table must exist.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$table_exists = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				SadAnalytics_DB_Helper::table( 'pattern_ignores' )
			)
		);
		if ( ! $table_exists ) {
			wp_die(
				esc_html__( 'Sad Subscription Analytics: wp_sadanalytics_pattern_ignores table was not created. Drop all SadAnalytics tables and reactivate the plugin.', 'sad-subscription-analytics' ),
				esc_html__( 'SadAnalytics Activation: Schema Error', 'sad-subscription-analytics' ),
				array( 'back_link' => true )
			);
		}

		// (b) All three transactional tables must use InnoDB.
		$transactional = array( 'subscriptions', 'payments', 'pattern_ignores' );
		foreach ( $transactional as $short ) {
			$full_name = SadAnalytics_DB_Helper::table( $short );
			// Shares one reader with the v1.19 migration's engine loop; the two
			// carried character-identical SQL and had already drifted apart on
			// case sensitivity. POLICY stays here and differs deliberately: this
			// is an activation gate, so anything other than a confirmed InnoDB --
			// including an absent table or a failed probe -- refuses activation,
			// whereas the migration skips an absent table and reports a failed
			// probe as a WP_Error.
			//
			// The DECISION is unchanged in all four input cases (InnoDB / other
			// engine / absent / probe failed). The user-visible MESSAGE did change
			// in one of them: on a failed probe the "found:" clause now carries the
			// MySQL error text where it used to be empty. That is an improvement,
			// it is esc_html()'d, and it is only reachable by a user who can
			// activate plugins -- but it IS a change, and the first draft of this
			// comment claimed only policy was preserved.
			$engine = SadAnalytics_DB_Helper::table_engine( $short );
			if ( is_wp_error( $engine ) ) {
				$engine = $engine->get_error_message();
			}
			if ( 'InnoDB' !== $engine ) {
				wp_die(
					wp_kses_post( sprintf(
						/* translators: 1: table name, 2: current engine, 3: table name repeated for ALTER TABLE example */
						__( 'Sad Subscription Analytics: <code>%1$s</code> is not using the InnoDB storage engine (found: %2$s). SadAnalytics requires InnoDB on transactional tables. Convert via <code>ALTER TABLE %3$s ENGINE=InnoDB</code> and reactivate.', 'sad-subscription-analytics' ),
						esc_html( $full_name ),
						esc_html( (string) $engine ),
						esc_html( $full_name )
					) ),
					esc_html__( 'SadAnalytics Activation: InnoDB Required', 'sad-subscription-analytics' ),
					array( 'back_link' => true )
				);
			}
		}

		// (c) interval_days column must exist on wp_sadanalytics_subscriptions.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$column_exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'interval_days'",
				SadAnalytics_DB_Helper::table( 'subscriptions' )
			)
		);
		if ( ! $column_exists ) {
			wp_die(
				esc_html__( 'Sad Subscription Analytics: interval_days column is missing from wp_sadanalytics_subscriptions. Drop all SadAnalytics tables and reactivate the plugin.', 'sad-subscription-analytics' ),
				esc_html__( 'SadAnalytics Activation: Schema Error', 'sad-subscription-analytics' ),
				array( 'back_link' => true )
			);
		}
	}

	/**
	 * Whether this activation is the plugin's first on the site: no stored DB
	 * version and no SadAnalytics table on disk. Must run BEFORE create_tables().
	 *
	 * Both halves, deliberately. Tables left by an earlier install (an uninstall
	 * that kept the data, then the options wiped) carry an old schema and old
	 * rows, so they still go through the migrations; and a stored version means
	 * an upgrade, whatever is on disk. The LIKE pattern also matches tables
	 * SadAnalytics no longer creates, and any such table means an earlier
	 * install too. A failed probe answers "not a first install", so the doubt
	 * goes to running the migrations, which every install did before this check.
	 *
	 * The answer is read from wpdb::query()'s return, the matched row count,
	 * rather than from $wpdb->last_error: query() returns false on every failure
	 * path, including the two that return before it resets last_error (no
	 * connection, and a `query` filter that blanks the SQL).
	 *
	 * @since 1.3.0
	 * @return bool
	 */
	private static function is_first_install(): bool {
		global $wpdb;

		if ( false !== get_option( SadAnalytics_Core::OPTION_DB_VERSION, false ) ) {
			return false;
		}

		// table( '' ) is "{prefix}sadanalytics_", the prefix every table shares.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$matched = $wpdb->query( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( SadAnalytics_DB_Helper::table( '' ) ) . '%' ) );

		return 0 === $matched;
	}

	/**
	 * Create or upgrade all plugin tables via dbDelta.
	 *
	 * Safe to call repeatedly — dbDelta only adds missing columns/tables.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'providers' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_type VARCHAR(20) NOT NULL,
  label VARCHAR(100) NOT NULL DEFAULT '',
  settings LONGTEXT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  last_sync_at DATETIME DEFAULT NULL,
  last_sync_status VARCHAR(20) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_provider_type (provider_type)
) ENGINE=InnoDB $charset_collate;";

		$sql .= "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'customers' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id BIGINT UNSIGNED NOT NULL,
  provider_customer_id VARCHAR(255) NOT NULL,
  email VARCHAR(255) NOT NULL DEFAULT '',
  name VARCHAR(255) NOT NULL DEFAULT '',
  wp_user_id BIGINT UNSIGNED DEFAULT NULL,
  user_match_source VARCHAR(20) NULL DEFAULT NULL,
  referral_source VARCHAR(100) NULL DEFAULT NULL,
  currency VARCHAR(3) NOT NULL DEFAULT '',
  metadata LONGTEXT DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_customer (provider_id,provider_customer_id),
  KEY provider_id (provider_id),
  KEY wp_user_id (wp_user_id),
  KEY idx_referral_source (referral_source)
) ENGINE=InnoDB $charset_collate;";

		$sql .= "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'subscriptions' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id BIGINT UNSIGNED NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  provider_subscription_id VARCHAR(255) NOT NULL,
  plan_id VARCHAR(255) NOT NULL DEFAULT '',
  plan_name VARCHAR(255) NOT NULL DEFAULT '',
  status VARCHAR(20) NOT NULL,
  amount BIGINT NOT NULL DEFAULT 0,
  currency VARCHAR(3) NOT NULL DEFAULT 'USD',
  interval_unit VARCHAR(20) NOT NULL DEFAULT '',
  interval_count INT NOT NULL DEFAULT 1,
  monthly_amount BIGINT NOT NULL DEFAULT 0,
  trial_end DATETIME DEFAULT NULL,
  started_at DATETIME DEFAULT NULL,
  current_period_start DATETIME DEFAULT NULL,
  current_period_end DATETIME DEFAULT NULL,
  cancelled_at DATETIME DEFAULT NULL,
  ended_at DATETIME DEFAULT NULL,
  cancel_at_period_end TINYINT NOT NULL DEFAULT 0,
  cancel_at DATETIME DEFAULT NULL,
  resumes_at DATETIME DEFAULT NULL,
  cancellation_reason VARCHAR(50) DEFAULT NULL,
  source VARCHAR(20) NOT NULL DEFAULT 'native',
  interval_days INT NULL DEFAULT NULL,
  metadata LONGTEXT DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_subscription (provider_id,provider_subscription_id),
  KEY provider_id (provider_id),
  KEY customer_id (customer_id),
  KEY status (status),
  KEY source (source),
  KEY idx_provider_started (provider_id,started_at),
  KEY idx_provider_cancelled (provider_id,cancelled_at)
) ENGINE=InnoDB $charset_collate;";

		$sql .= "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'subscription_events' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id BIGINT UNSIGNED NOT NULL,
  subscription_id BIGINT UNSIGNED DEFAULT NULL,
  provider_subscription_id VARCHAR(255) NOT NULL,
  event_type VARCHAR(50) NOT NULL,
  occurred_at DATETIME NOT NULL,
  metadata LONGTEXT DEFAULT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_event (provider_id,provider_subscription_id,event_type,occurred_at),
  KEY subscription_id (subscription_id),
  KEY idx_sub_occurred (subscription_id,occurred_at)
) ENGINE=InnoDB $charset_collate;";

		// Phase 14 added KEY idx_customer_payment_date — the Customers list windowed
		// MAX(payment_date) subquery + the customer-drawer last-20-payments query
		// both run index-only against it. ⚠ THIS COMMENT USED TO SAY THE SINGLE-COLUMN
		// KEY customer_id WAS KEPT AND THAT DROPPING IT WAS LEFT TO A FUTURE PASS. It
		// was dropped at v1.15, and is absent from the DDL directly below -- the
		// composite covers the same prefix. docs/reference.md §4 was right about this
		// and the code comment was wrong.
		$sql .= "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'payments' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id BIGINT UNSIGNED NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  subscription_id BIGINT UNSIGNED DEFAULT NULL,
  provider_payment_id VARCHAR(255) NOT NULL,
  amount BIGINT NOT NULL DEFAULT 0,
  currency VARCHAR(3) NOT NULL DEFAULT 'USD',
  status VARCHAR(50) NOT NULL,
  is_subscription_payment TINYINT NOT NULL DEFAULT 0,
  is_refunded TINYINT NOT NULL DEFAULT 0,
  refunded_amount BIGINT DEFAULT NULL,
  payment_date DATETIME DEFAULT NULL,
  product_label VARCHAR(255) DEFAULT NULL,
  payment_method VARCHAR(30) DEFAULT NULL,
  metadata LONGTEXT DEFAULT NULL,
  synced_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_payment (provider_id,provider_payment_id),
  KEY idx_provider_date (provider_id,payment_date),
  KEY idx_payment_date (payment_date),
  KEY idx_customer_payment_date (customer_id,payment_date),
  KEY idx_customer_status (customer_id,status,amount),
  KEY subscription_id (subscription_id),
  KEY currency (currency),
  KEY idx_product_label (product_label(100)),
  KEY idx_payment_method (payment_method)
) ENGINE=InnoDB $charset_collate;";

		$sql .= "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'invoices' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id BIGINT UNSIGNED NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  subscription_id BIGINT UNSIGNED DEFAULT NULL,
  provider_invoice_id VARCHAR(255) NOT NULL,
  amount_due BIGINT NOT NULL DEFAULT 0,
  amount_paid BIGINT NOT NULL DEFAULT 0,
  currency VARCHAR(3) NOT NULL DEFAULT 'USD',
  status VARCHAR(50) NOT NULL,
  billing_reason VARCHAR(100) DEFAULT NULL,
  invoice_date DATETIME NOT NULL,
  attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  payment_recovered TINYINT NOT NULL DEFAULT 0,
  metadata LONGTEXT DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_invoice (provider_id,provider_invoice_id),
  KEY provider_id (provider_id),
  KEY idx_provider_invoice_date (provider_id,invoice_date),
  KEY customer_id (customer_id),
  KEY subscription_id (subscription_id)
) ENGINE=InnoDB $charset_collate;";

		// wp_sadanalytics_sync_log was eliminated in DB v1.5 — wp_sadanalytics_sync_jobs already carries
		// every field that the legacy log table did (status, started_at, completed_at,
		// items_processed, error_message). Incremental sync now anchors to the last
		// completed sync_jobs row directly.
		$sql .= "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id BIGINT UNSIGNED DEFAULT NULL,
  sync_type VARCHAR(50) NOT NULL DEFAULT 'full',
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  total_steps INT NOT NULL DEFAULT 0,
  completed_steps INT NOT NULL DEFAULT 0,
  current_step VARCHAR(50) DEFAULT NULL,
  step_cursor VARCHAR(255) DEFAULT NULL,
  since_utc VARCHAR(255) DEFAULT NULL,
  started_at DATETIME DEFAULT NULL,
  completed_at DATETIME DEFAULT NULL,
  items_processed INT NOT NULL DEFAULT 0,
  items_failed INT NOT NULL DEFAULT 0,
  error_count INT NOT NULL DEFAULT 0,
  max_retries INT NOT NULL DEFAULT 3,
  error_message TEXT DEFAULT NULL,
  metadata LONGTEXT DEFAULT NULL,
  run_id VARCHAR(36) DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  KEY idx_job_provider_status (provider_id,status),
  KEY idx_run_id (run_id),
  KEY idx_provider_id (provider_id,id)
) ENGINE=InnoDB $charset_collate;";

		// NOTE: uk_metric is defined here in create_tables() (Phase 5) rather than in a
		// Phase 11 migration. When Phase 11 adds metric-calculation logic it must NOT try
		// to ADD UNIQUE KEY uk_metric — the key already exists on every install.
		$sql .= "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'metrics' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id BIGINT UNSIGNED NOT NULL,
  metric_key VARCHAR(60) NOT NULL,
  period_start DATE NOT NULL,
  currency VARCHAR(3) NOT NULL DEFAULT 'USD',
  value BIGINT NULL DEFAULT NULL,
  metadata LONGTEXT DEFAULT NULL,
  calculated_at DATETIME DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_metric (provider_id,metric_key,period_start,currency),
  KEY provider_id (provider_id)
) ENGINE=InnoDB $charset_collate;";

		$sql .= "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'cohorts' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id BIGINT UNSIGNED NOT NULL,
  cohort_month VARCHAR(7) NOT NULL,
  period_offset INT NOT NULL DEFAULT 0,
  subscribers_start INT UNSIGNED NOT NULL DEFAULT 0,
  subscribers_retained INT UNSIGNED DEFAULT NULL,
  revenue_retained BIGINT DEFAULT NULL,
  retention_rate DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_cohort (provider_id,cohort_month,period_offset),
  KEY provider_id (provider_id)
) ENGINE=InnoDB $charset_collate;";

		// DB v1.7: tombstone table for user-dismissed detected patterns.
		// Explicit ENGINE=InnoDB required — the transactional write-back path and
		// the activator self-check both depend on it.
		$sql .= "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'pattern_ignores' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id INT UNSIGNED NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  amount_cents BIGINT NOT NULL DEFAULT 0,
  currency VARCHAR(3) NOT NULL DEFAULT '',
  interval_days INT NOT NULL DEFAULT 0,
  ignored_at DATETIME NOT NULL,
  ignored_by_user_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_pattern (provider_id,customer_id,amount_cents,interval_days),
  KEY customer_id (customer_id)
) ENGINE=InnoDB $charset_collate;";

		// DB v1.8 (Stage 2.4): grouped error store. UNIQUE signature so an error
		// storm bumps occurrences on one row. Explicit ENGINE=InnoDB.
		$sql .= "CREATE TABLE " . SadAnalytics_DB_Helper::table( 'errors' ) . " (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  signature CHAR(32) NOT NULL,
  level VARCHAR(20) NOT NULL DEFAULT 'error',
  message TEXT NOT NULL,
  file VARCHAR(255) NOT NULL DEFAULT '',
  line INT UNSIGNED NOT NULL DEFAULT 0,
  context LONGTEXT DEFAULT NULL,
  occurrences INT UNSIGNED NOT NULL DEFAULT 1,
  first_seen DATETIME NOT NULL,
  last_seen DATETIME NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uk_signature (signature),
  KEY idx_last_seen (last_seen)
) ENGINE=InnoDB $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( $sql );
	}

	/**
	 * Set default plugin options.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private static function set_default_options() {
		$default_settings = array(
			'sync_frequency'                          => 'daily',
			'historical_sync_months'                  => SadAnalytics_Sync_Settings::DEFAULT_HISTORICAL_MONTHS,
			'pattern_detection_enabled'               => true,
			'digest_enabled'                          => false,
			'digest_recipient'                        => get_option( 'admin_email' ),
			'digest_day'                              => 1,
			'digest_hour'                             => 8,
			'debug_mode'                              => false,
			'majority_currency'                       => '',
			'trial_role'                              => SADANALYTICS_DEFAULT_TRIAL_ROLE,
			'trial_roles'                             => array( SADANALYTICS_DEFAULT_TRIAL_ROLE ),
			SadAnalytics_Sentry_Reporter::SETTING_KEY => false,
			'delete_data_on_uninstall'                => false,
			'target_mrr'                              => 0,
		);

		/**
		 * Filters the default plugin settings applied on first activation.
		 *
		 * @param array $default_settings Default settings map keyed by setting name.
		 */
		$default_settings = apply_filters( 'sadanalytics_settings_defaults', $default_settings );

		$existing = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}
		// Existing values take precedence; new keys from $default_settings fill any gaps.
		update_option( SadAnalytics_Core::OPTION_SETTINGS, array_merge( $default_settings, $existing ) );
	}

	/**
	 * Idempotently bring the schema up to the code's SADANALYTICS_DB_VERSION.
	 *
	 * Safe to call on every load: returns immediately when the stored version
	 * already matches. On a version change it runs create_tables() (dbDelta —
	 * additive-safe) followed by run_migrations() for non-additive steps, then
	 * bumps the stored version. Guarded by an atomic, self-healing lock so two
	 * concurrent requests cannot run migrations in parallel.
	 *
	 * This is the in-place update path: file replacement bumps SADANALYTICS_DB_VERSION in
	 * code, and the next admin/cron load reconciles the live schema to it WITHOUT
	 * requiring a manual reactivate.
	 *
	 * @since 1.1.0
	 * @return ?WP_Error Null on success/no-op, WP_Error on migration failure.
	 */
	public static function ensure_schema() {
		$installed = get_option( SadAnalytics_Core::OPTION_DB_VERSION, '0' );
		if ( ! version_compare( $installed, SADANALYTICS_DB_VERSION, '<' ) ) {
			return null; // Already current — no-op, no lock needed.
		}

		if ( ! self::acquire_upgrade_lock() ) {
			return null; // Another request holds a fresh lock; it will finish the work.
		}

		try {
			self::create_tables();
			$result = self::run_migrations( $installed );
			if ( is_wp_error( $result ) ) {
				return $result; // Leave version unbumped so a later load retries.
			}
			update_option( SadAnalytics_Core::OPTION_DB_VERSION, SADANALYTICS_DB_VERSION );

			// Invalidate every cached report payload so freshly-deployed logic
			// (e.g. currency-converted totals) is not masked by pre-upgrade cache.
			if ( class_exists( 'SadAnalytics_Report_Cache' ) ) {
				SadAnalytics_Report_Cache::bump_version();
			}

			// One-time upgrade flip (audit B1.4): both hot-path options already
			// exist on every pre-upgrade install with autoload='no'. Runs on
			// every version-changing upgrade (idempotent) rather than being
			// tied to one specific version number.
			self::flip_hot_options_autoload();

			return null;
		} finally {
			self::release_upgrade_lock();
		}
	}

	/**
	 * Flip the two hot-path options to autoload = yes.
	 *
	 * sadanalytics_report_cache_version is read via SadAnalytics_Report_Cache::version() on
	 * every report/dashboard-flow request; sadanalytics_exchange_rates is read via
	 * get_option() on every multi-currency report summary. Both already exist
	 * on every pre-upgrade install with autoload='no', and a plain add_option()
	 * seed is a no-op once the row already exists, so an EXISTING row must be
	 * actively reset: wp_set_option_autoload() (WP 6.4+) or, on older cores,
	 * delete_option() + add_option() with autoload='yes'. Reading the option
	 * back and writing an identical value keeps this idempotent and safe to
	 * call on every activation/upgrade.
	 *
	 * @since 1.2.13
	 * @return void
	 */
	public static function flip_hot_options_autoload(): void {
		$options = array( SadAnalytics_Core::OPTION_EXCHANGE_RATES );
		// Guarded like every other SadAnalytics_Report_Cache touch in this file -- the
		// ones in activate() and ensure_schema(); named, not numbered, because
		// the numbers that stood here were stale when written and phase 5's
		// run_migrations() extraction moved one of them further still.
		// The reason for the guard: the reports subsystem may not be loaded on every request
		// this runs from, so skip the option entirely rather than fatal.
		if ( class_exists( 'SadAnalytics_Report_Cache' ) ) {
			$options[] = SadAnalytics_Report_Cache::VERSION_OPTION;
		}
		foreach ( $options as $name ) {
			// false sentinel matches the same existence-check idiom used by
			// bump_version() and the exchange-rates seed above -- both option
			// values (int / array) are never legitimately stored as false.
			$current = get_option( $name, false );
			if ( false === $current ) {
				continue; // Not present yet; created autoloaded on first write.
			}
			if ( function_exists( 'wp_set_option_autoload' ) ) {
				wp_set_option_autoload( $name, true ); // WP 6.4+.
				continue;
			}
			// WP 6.0-6.3: delete + re-add is the only way to flip an existing row.
			delete_option( $name );
			add_option( $name, $current, '', 'yes' );
		}
	}

	/**
	 * Acquire the upgrade lock atomically, stealing an abandoned one.
	 *
	 * add_option() returns false if the row already exists (atomic insert), so
	 * only one request wins a fresh lock. If that insert fails, a crashed holder
	 * may have left a stale lock — steal it (delete + re-acquire) when older than
	 * UPGRADE_LOCK_TTL, otherwise yield to the live holder.
	 *
	 * @since 1.1.0
	 * @return bool True if this request now holds the lock.
	 */
	private static function acquire_upgrade_lock() {
		$now = time();
		// autoload 'no' so the lock never sticks in the alloptions cache.
		if ( add_option( self::UPGRADE_LOCK_OPTION, (string) $now, '', 'no' ) ) {
			return true;
		}
		$existing = get_option( self::UPGRADE_LOCK_OPTION, '' );
		if ( self::should_steal_lock( $existing, $now ) ) {
			delete_option( self::UPGRADE_LOCK_OPTION );
			return (bool) add_option( self::UPGRADE_LOCK_OPTION, (string) $now, '', 'no' );
		}
		return false;
	}

	/**
	 * Release the upgrade lock.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private static function release_upgrade_lock() {
		delete_option( self::UPGRADE_LOCK_OPTION );
	}

	/**
	 * The migration steps run_migrations() runs, in ORDER, keyed by the DB
	 * version below which each must run.
	 *
	 * ⚠ NOT in version order, and that is not a typo -- `1.5` really does precede
	 * `1.3`, exactly as the eleven inline guards did before Task 54 extracted
	 * them. Reordering them is a behaviour change, not a tidy-up.
	 *
	 * ⚠ THIS TABLE IS THE ONLY THING THAT MAKES A STEP RUN. A method that exists
	 * but is missing here never executes, on every install, silently -- so
	 * tests/integration/test-activator-migration-steps-db.php asserts by
	 * REFLECTION that this map and the set of migrate_* methods are the same set.
	 *
	 * ⚠ THE EXTRACTION CONTRACT, stated once here rather than repeated on all
	 * eleven steps. Each migrate_x_y() body is the corresponding if-block's body,
	 * moved verbatim and dedented by exactly one tab. Measured at execution:
	 * **329 body lines, of which 317 are non-blank; all 329 align, 0 text
	 * differences, every line uniformly -1 tab.** ⚠ Both figures describe the same
	 * run and an earlier draft used them interchangeably without saying which set
	 * each counted -- 329 is every line, 317 excludes the 12 blanks. A count is
	 * not a population; say which. This paragraph and the two below record the
	 * 1.2.34 extraction: the 1.3.2 SQL conversion later rewrote
	 * these bodies' SQL (table names through `%i`), so they are no longer verbatim.
	 *
	 * Each step gains exactly two statements it did not have -- a `global $wpdb;`
	 * and a trailing `return null;` -- and all 21 error returns moved with the
	 * rest, unchanged in TEXT. ⚠ They are NOT byte-identical to the statements
	 * they replaced: measured, 0 of 21 match byte for byte, because each lost the
	 * same single leading tab as every other body line. Only their destination
	 * changed -- they now return to run_migrations(), which checks and forwards.
	 *
	 * ⚠ 21 COUNTS BRANCHES, NOT SPELLINGS. Twenty are `return new WP_Error(`;
	 * the twenty-first is `return $sadanalytics_engine;` in migrate_1_19, forwarding a
	 * WP_Error already held in a variable. A `new WP_Error(` needle finds 20 and
	 * reads this figure as wrong.
	 *
	 * @since 1.2.34
	 * @var array<string,string>
	 */
	const MIGRATION_STEPS = array(
		'1.5'   => 'migrate_1_5',
		'1.3'   => 'migrate_1_3',
		'1.9'   => 'migrate_1_9',
		'1.12'  => 'migrate_1_12',
		'1.13'  => 'migrate_1_13',
		'1.14'  => 'migrate_1_14',
		'1.15'  => 'migrate_1_15',
		'1.16'  => 'migrate_1_16',
		'1.17'  => 'migrate_1_17',
		'1.18'  => 'migrate_1_18',
		'1.19'  => 'migrate_1_19',
		'1.20'  => 'migrate_1_20',
	);

	/**
	 * Migration step for DB version 1.5.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_5(): ?WP_Error {
		global $wpdb;

		// Drop the redundant sync_log table — every column it carried already
		// lives in wp_sadanalytics_sync_jobs. Incremental sync now reads sync_jobs directly.
		$result = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', SadAnalytics_DB_Helper::table( 'sync_log' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $result ) {
			return new WP_Error( 'sadanalytics_migration_1_5', __( 'SadAnalytics v1.5 migration failed dropping wp_sadanalytics_sync_log.', 'sad-subscription-analytics' ) );
		}

		// Drop legacy single-column indexes on sync_jobs that are replaced by
		// the composite idx_job_provider_status (provider_id, status). dbDelta
		// adds the new index but never removes obsolete ones — handle it here.
		$existing = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', SadAnalytics_DB_Helper::table( 'sync_jobs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( is_array( $existing ) ) {
			if ( in_array( 'provider_id', $existing, true ) ) {
				$result = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX provider_id', SadAnalytics_DB_Helper::table( 'sync_jobs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				if ( false === $result ) {
					return new WP_Error( 'sadanalytics_migration_1_5', __( 'SadAnalytics v1.5 migration failed dropping legacy provider_id index on wp_sadanalytics_sync_jobs.', 'sad-subscription-analytics' ) );
				}
			}
			if ( in_array( 'status', $existing, true ) ) {
				$result = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX status', SadAnalytics_DB_Helper::table( 'sync_jobs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				if ( false === $result ) {
					return new WP_Error( 'sadanalytics_migration_1_5', __( 'SadAnalytics v1.5 migration failed dropping legacy status index on wp_sadanalytics_sync_jobs.', 'sad-subscription-analytics' ) );
				}
			}
		}

		// Move cached exchange-rate state out of sadanalytics_settings into its own option.
		// 2-arg update_option (no explicit false): sadanalytics_exchange_rates is a
		// hot-path read (audit B1.4) autoloaded via flip_hot_options_autoload();
		// forcing autoload=false here would fight that on any install that
		// still has pre-1.5 settings to migrate.
		$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		if ( is_array( $settings ) && ( isset( $settings['exchange_rates'] ) || isset( $settings['exchange_rates_updated_at'] ) ) ) {
			update_option( SadAnalytics_Core::OPTION_EXCHANGE_RATES, array(
				'rates'      => isset( $settings['exchange_rates'] ) ? $settings['exchange_rates'] : array(),
				'updated_at' => isset( $settings['exchange_rates_updated_at'] ) ? $settings['exchange_rates_updated_at'] : '',
			) );
			unset( $settings['exchange_rates'], $settings['exchange_rates_updated_at'] );
		}

		// Rename the double-prefixed runtime flag inside sadanalytics_settings.
		if ( is_array( $settings ) && array_key_exists( 'sadanalytics_multi_currency_detected', $settings ) ) {
			$settings['multi_currency_detected'] = (bool) $settings['sadanalytics_multi_currency_detected'];
			unset( $settings['sadanalytics_multi_currency_detected'] );
		}

		if ( is_array( $settings ) ) {
			update_option( SadAnalytics_Core::OPTION_SETTINGS, $settings );
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.3.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_3(): ?WP_Error {
		global $wpdb;

		// Fix birth event timestamps: set occurred_at = started_at for events
		// that were incorrectly written with sync time on sites running Phase 7.
		// JSON_VALID() guard prevents JSON_EXTRACT mismatch on NULL/corrupt metadata.
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prepare(
				"UPDATE %i e
				 INNER JOIN %i s
				     ON s.provider_id = e.provider_id
				     AND s.provider_subscription_id = e.provider_subscription_id
				 SET e.occurred_at = s.started_at
				 WHERE e.event_type = %s
				   AND JSON_VALID(e.metadata) = 1
				   AND JSON_UNQUOTE( JSON_EXTRACT( e.metadata, '$.from_value' ) ) IS NULL
				   AND s.started_at IS NOT NULL",
				SadAnalytics_DB_Helper::table( 'subscription_events' ),
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				'created'
			)
		);
		if ( false === $result ) {
			return new WP_Error( 'sadanalytics_migration_1_3', __( 'SadAnalytics v1.3 migration failed on birth event timestamp fix.', 'sad-subscription-analytics' ) );
		}

		// Fix cancellation event timestamps: set occurred_at = cancelled_at.
		// Guard e.occurred_at != s.cancelled_at skips already-corrected rows (idempotent).
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prepare(
				"UPDATE %i e
				 INNER JOIN %i s
				     ON s.provider_id = e.provider_id
				     AND s.provider_subscription_id = e.provider_subscription_id
				 SET e.occurred_at = s.cancelled_at
				 WHERE e.event_type = %s
				   AND JSON_VALID(e.metadata) = 1
				   AND JSON_UNQUOTE( JSON_EXTRACT( e.metadata, '$.from_value' ) ) = %s
				   AND JSON_UNQUOTE( JSON_EXTRACT( e.metadata, '$.to_value' ) ) = %s
				   AND s.cancelled_at IS NOT NULL
				   AND e.occurred_at != s.cancelled_at",
				SadAnalytics_DB_Helper::table( 'subscription_events' ),
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				'cancelled',
				'active',
				'cancelled'
			)
		);
		if ( false === $result ) {
			return new WP_Error( 'sadanalytics_migration_1_3', __( 'SadAnalytics v1.3 migration failed on cancellation event timestamp fix.', 'sad-subscription-analytics' ) );
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.9.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_9(): ?WP_Error {
		global $wpdb;

		// Backfill currency on tombstones created before v1.9 (majority-currency era),
		// so find_signatures() keys ("customer|currency") still match.
		$majority = sadanalytics_get_majority_currency();
		$result   = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			"UPDATE %i SET currency = %s WHERE currency = ''",
			SadAnalytics_DB_Helper::table( 'pattern_ignores' ),
			$majority
		) );
		if ( false === $result ) {
			return new WP_Error( 'sadanalytics_migration_1_9', __( 'SadAnalytics v1.9 migration failed backfilling tombstone currency.', 'sad-subscription-analytics' ) );
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.12.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_12(): ?WP_Error {
		global $wpdb;

		$jobs = SadAnalytics_DB_Helper::table( 'sync_jobs' );

		// dbDelta is unreliable adding a plain column/KEY to an existing table on
		// some MySQL builds — verify and add explicitly.
		$cols = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $jobs ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( is_array( $cols ) && ! in_array( 'run_id', $cols, true ) ) {
			$result = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN run_id VARCHAR(36) DEFAULT NULL', $jobs ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( false === $result ) {
				return new WP_Error( 'sadanalytics_migration_1_12', __( 'SadAnalytics v1.12 migration failed adding run_id column.', 'sad-subscription-analytics' ) );
			}
		}

		// Index adds: check each return; a failed ALTER must surface as WP_Error so
		// ensure_schema() leaves the version unbumped and retries (otherwise the
		// install records "1.12 done" with a missing index and a silent perf regression).
		$idx = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $jobs ), 2 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Key_name column.
		if ( is_array( $idx ) && ! in_array( 'idx_run_id', $idx, true ) ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY idx_run_id (run_id)', $jobs ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return new WP_Error( 'sadanalytics_migration_1_12', __( 'SadAnalytics v1.12 migration failed adding idx_run_id.', 'sad-subscription-analytics' ) );
			}
		}
		if ( is_array( $idx ) && ! in_array( 'idx_provider_id', $idx, true ) ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY idx_provider_id (provider_id,id)', $jobs ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return new WP_Error( 'sadanalytics_migration_1_12', __( 'SadAnalytics v1.12 migration failed adding idx_provider_id.', 'sad-subscription-analytics' ) );
			}
		}

		// Backfill run_id from the metadata JSON for existing jobs (no data loss;
		// old jobs without a run token stay NULL and use the single-job fallback).
		// JSON_VALID guard mirrors the v1.3 migration above: a NULL/corrupt metadata
		// value passed to JSON_EXTRACT throws ER_INVALID_JSON_TEXT, which would return
		// false here and WP_Error the activation, so only valid-JSON rows are touched.
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prepare(
				"UPDATE %i
			 SET run_id = JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.run_id'))
			 WHERE run_id IS NULL
			   AND JSON_VALID(metadata) = 1
			   AND JSON_EXTRACT(metadata, '$.run_id') IS NOT NULL",
				$jobs
			)
		);
		if ( false === $result ) {
			return new WP_Error( 'sadanalytics_migration_1_12', __( 'SadAnalytics v1.12 migration failed backfilling run_id.', 'sad-subscription-analytics' ) );
		}

		// Events composite index.
		$ev   = SadAnalytics_DB_Helper::table( 'subscription_events' );
		$eidx = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $ev ), 2 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Key_name column.
		if ( is_array( $eidx ) && ! in_array( 'idx_sub_occurred', $eidx, true ) ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY idx_sub_occurred (subscription_id,occurred_at)', $ev ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return new WP_Error( 'sadanalytics_migration_1_12', __( 'SadAnalytics v1.12 migration failed adding idx_sub_occurred.', 'sad-subscription-analytics' ) );
			}
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.13.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_13(): ?WP_Error {
		global $wpdb;

		// dbDelta is unreliable adding a plain KEY to an existing table on some
		// MySQL builds — verify and add explicitly (same pattern as v1.12 above).
		$pay  = SadAnalytics_DB_Helper::table( 'payments' );
		$pidx = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $pay ), 2 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Key_name column.
		if ( is_array( $pidx ) && ! in_array( 'idx_customer_status', $pidx, true ) ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY idx_customer_status (customer_id,status,amount)', $pay ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return new WP_Error( 'sadanalytics_migration_1_13', __( 'SadAnalytics v1.13 migration failed adding idx_customer_status.', 'sad-subscription-analytics' ) );
			}
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.14.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_14(): ?WP_Error {
		global $wpdb;

		// dbDelta is unreliable adding a plain KEY to an existing table on some
		// MySQL builds — verify and add explicitly (same pattern as v1.12/v1.13).
		// Backs the Transactions report's payment_date DESC default sort so an
		// all-provider list does a backward index scan + LIMIT instead of a filesort.
		$pay  = SadAnalytics_DB_Helper::table( 'payments' );
		$pidx = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $pay ), 2 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Key_name column.
		if ( is_array( $pidx ) && ! in_array( 'idx_payment_date', $pidx, true ) ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY idx_payment_date (payment_date)', $pay ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return new WP_Error( 'sadanalytics_migration_1_14', __( 'SadAnalytics v1.14 migration failed adding idx_payment_date.', 'sad-subscription-analytics' ) );
			}
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.15.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_15(): ?WP_Error {
		global $wpdb;

		// Drop the single-column provider_id / customer_id keys on wp_sadanalytics_payments:
		// both are strict leftmost-prefix subsets of composites already present
		// (provider_id -> uk_payment + idx_provider_date; customer_id ->
		// idx_customer_payment_date + idx_customer_status), so the optimizer already
		// serves any single-column lookup off those. Dropping them removes write
		// amplification with no read regression. SHOW-guarded + idempotent.
		$pay  = SadAnalytics_DB_Helper::table( 'payments' );
		$pidx = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $pay ), 2 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Key_name column.
		if ( is_array( $pidx ) ) {
			foreach ( array( 'provider_id', 'customer_id' ) as $sadanalytics_dead_key ) {
				if ( in_array( $sadanalytics_dead_key, $pidx, true ) ) {
					if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP KEY %i', $pay, $sadanalytics_dead_key ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						return new WP_Error( 'sadanalytics_migration_1_15', __( 'SadAnalytics v1.15 migration failed dropping a redundant payments index.', 'sad-subscription-analytics' ) );
					}
				}
			}
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.16.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_16(): ?WP_Error {
		global $wpdb;

		// dbDelta is unreliable adding a plain KEY to an existing table on some
		// MySQL builds — verify and add explicitly (same pattern as v1.12-v1.15).
		// Backs SadAnalytics_Model_Customer::prune_no_activity()'s pattern_ignore guard
		// (a per-customer NOT EXISTS check in the post-sync metrics stage) with
		// an index instead of a full-table scan.
		$ign = SadAnalytics_DB_Helper::table( 'pattern_ignores' );
		$idx = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $ign ), 2 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Key_name column.
		if ( is_array( $idx ) && ! in_array( 'customer_id', $idx, true ) ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY customer_id (customer_id)', $ign ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return new WP_Error( 'sadanalytics_migration_1_16', __( 'SadAnalytics v1.16 migration failed adding customer_id index on wp_sadanalytics_pattern_ignores.', 'sad-subscription-analytics' ) );
			}
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.17.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_17(): ?WP_Error {
		global $wpdb;

		// Owner-entered customer attribute; additive. Guarded because dbDelta
		// is unreliable altering existing tables on some MySQL builds.
		$cust   = SadAnalytics_DB_Helper::table( 'customers' );
		$column = $wpdb->get_var( $wpdb->prepare(
			"SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'referral_source'",
			$cust
		) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( null === $column ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN referral_source VARCHAR(100) NULL DEFAULT NULL AFTER user_match_source', $cust ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return new WP_Error( 'sadanalytics_migration_1_17', __( 'SadAnalytics v1.17 migration failed adding referral_source on wp_sadanalytics_customers.', 'sad-subscription-analytics' ) );
			}
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.18.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_18(): ?WP_Error {
		global $wpdb;

		// Follows the v1.16 precedent, not v1.17: v1.17 probed
		// INFORMATION_SCHEMA.COLUMNS because it added a COLUMN, whereas
		// v1.14 (add key), v1.15 (drop key) and v1.16 (add key) used SHOW
		// INDEX because they touched INDEXES. This adds an index.
		//
		// Do not rely on dbDelta() alone: its index comparison is
		// unreliable on some MySQL builds (see the v1.12 note). This block
		// is also self-healing -- the SHOW INDEX guard simply no-ops if
		// dbDelta() happened to create the index first.
		//
		// Honest scope of the benefit: this index serves the equality
		// filter (c.referral_source = %s). It does NOT serve the group-by
		// dimension, which is COALESCE(NULLIF(c.referral_source,''),'') --
		// a functional expression, and functional indexes need MySQL
		// 8.0.13+ against this project's 5.7 floor. Nor does it serve
		// sorting: the column is deliberately not in sortable_columns().
		$cust = SadAnalytics_DB_Helper::table( 'customers' );
		$idx  = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $cust ), 2 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Key_name column.
		if ( is_array( $idx ) && ! in_array( 'idx_referral_source', $idx, true ) ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY idx_referral_source (referral_source)', $cust ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return new WP_Error( 'sadanalytics_migration_1_18', __( 'SadAnalytics v1.18 migration failed adding idx_referral_source on wp_sadanalytics_customers.', 'sad-subscription-analytics' ) );
			}
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.19.
	 *
	 * See MIGRATION_STEPS for the extraction contract this step was moved under.
	 *
	 * @since 1.2.34
	 * @since 1.3.0  The column probe's failure message keeps the MySQL error: it
	 *               is captured before the message is translated, which could
	 *               reset it.
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_19(): ?WP_Error {
		global $wpdb;

		// Two DDL corrections that create_tables() alone CANNOT deliver to an
		// existing install:
		//
		// (a) ENGINE=InnoDB. dbDelta() parses columns and keys and ignores
		//     CREATE TABLE *table options* entirely, so adding the clause to
		//     create_tables() only ever reaches FRESH installs. 9 of the 11
		//     tables carried no explicit engine and inherited the server
		//     default -- InnoDB on any MySQL 5.5+/MariaDB, which is why this
		//     has never bitten, but a server configured with a MyISAM default
		//     silently produced non-transactional tables under a plugin whose
		//     write-back path depends on transactions.
		//
		// (b) cancel_at_period_end was TINYINT(1) while every sibling boolean
		//     column (is_subscription_payment, is_refunded, payment_recovered)
		//     is a bare TINYINT. Display widths are deprecated in MySQL 8 and
		//     banned by this project's dbDelta formatting rule.
		//
		// BOTH are guarded by an INFORMATION_SCHEMA probe first, and that is
		// load-bearing rather than stylistic: ALTER TABLE ... ENGINE=InnoDB
		// REBUILDS the entire table even when it is already InnoDB, so an
		// unguarded loop would rewrite every payment row on every upgrade.
		// After the probe this block is a no-op on effectively every install.
		foreach ( SadAnalytics_DB_Helper::TABLE_SHORT_NAMES as $sadanalytics_short ) {
			$sadanalytics_full   = SadAnalytics_DB_Helper::table( $sadanalytics_short );
			$sadanalytics_engine = SadAnalytics_DB_Helper::table_engine( $sadanalytics_short );

			// A FAILED probe must not be read as "nothing to do". Both cases
			// surface as null from $wpdb->get_var(), and treating a failure as
			// an absence would let this block complete, return success, and
			// bump the stored version past its own retry gate having converted
			// nothing -- silently and permanently.
			if ( is_wp_error( $sadanalytics_engine ) ) {
				return $sadanalytics_engine;
			}
			// null => table genuinely absent; create_tables() above owns that.
			if ( null === $sadanalytics_engine || 0 === strcasecmp( 'InnoDB', $sadanalytics_engine ) ) {
				continue;
			}

			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ENGINE=InnoDB', $sadanalytics_full ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				// Name the manual command, mirroring check_v17_schema(). A
				// rebuild of a large table can outlast max_execution_time, and
				// the version deliberately stays unbumped so the next load
				// retries -- which without this instruction is an invisible
				// loop that restarts the same multi-minute rebuild on every
				// admin request.
				return new WP_Error(
					'sadanalytics_migration_1_19',
					sprintf(
						/* translators: 1: database table name, 2: the same table name, for the ALTER TABLE example. */
						__( 'SadAnalytics v1.19 migration failed converting %1$s to the InnoDB storage engine. If this repeats, run it manually: ALTER TABLE %2$s ENGINE=InnoDB', 'sad-subscription-analytics' ),
						$sadanalytics_full,
						$sadanalytics_full
					)
				);
			}
		}

		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );
		// COLUMN_TYPE (not DATA_TYPE) — DATA_TYPE returns bare 'tinyint' for
		// both forms and so cannot tell them apart.
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$col_type = $wpdb->get_var( $wpdb->prepare(
			"SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'cancel_at_period_end'",
			$subs
		) );
		// Same absent-vs-failed distinction as the engine probe above, and
		// captured before the __() below, which can run a query that resets
		// last_error (tests/test-last-error-capture.php says how).
		$last_error = (string) $wpdb->last_error;
		if ( '' !== $last_error ) {
			return new WP_Error(
				'sadanalytics_migration_1_19',
				sprintf(
					/* translators: 1: database table name, 2: MySQL error message. */
					__( 'SadAnalytics v1.19 migration could not read the cancel_at_period_end column type on %1$s: %2$s', 'sad-subscription-analytics' ),
					$subs,
					$last_error
				)
			);
		}
		if ( null !== $col_type && 0 === strcasecmp( 'tinyint(1)', (string) $col_type ) ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY cancel_at_period_end TINYINT NOT NULL DEFAULT 0', $subs ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return new WP_Error(
					'sadanalytics_migration_1_19',
					sprintf(
						/* translators: %s: database table name. */
						__( 'SadAnalytics v1.19 migration failed removing the cancel_at_period_end display width on %s.', 'sad-subscription-analytics' ),
						$subs
					)
				);
			}
		}

		return null;
	}

	/**
	 * Migration step for DB version 1.20.
	 *
	 * Clears the stored cohorts. 1.3.5 changed who belongs to one, and a stored cohort
	 * size is never overwritten, so the old sizes would stay for good. They are computed
	 * figures: the next WP-Cron run queues a recalculation that rebuilds them, and so
	 * does the next sync. WP-Cron rather than Action Scheduler, because this step runs
	 * before init on an in-place update and after it on an activation, and Action
	 * Scheduler may not be ready in either.
	 *
	 * @since 1.3.5
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	private static function migrate_1_20(): ?WP_Error {
		global $wpdb;

		$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', SadAnalytics_DB_Helper::table( 'cohorts' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( false === $result ) {
			return new WP_Error( 'sadanalytics_migration_1_20', __( 'SadAnalytics v1.20 migration failed clearing the stored cohorts.', 'sad-subscription-analytics' ) );
		}
		wp_schedule_single_event( time(), SadAnalytics_Recalc::RECALC_ALL_CRON_HOOK );

		return null;
	}

	/**
	 * Run database migrations for the given installed version.
	 *
	 * dbDelta is idempotent and handles all structural changes; this method
	 * carries only the non-additive steps it cannot do. ensure_schema() runs both
	 * on every load, so an in-place file update needs no manual reactivate.
	 *
	 * ⚠ STOPS AT THE FIRST FAILING STEP and returns its WP_Error, so
	 * ensure_schema() leaves SadAnalytics_Core::OPTION_DB_VERSION unbumped and a later
	 * load retries. That is the whole safety property of this method, and it is
	 * what tests/integration/test-activator-migration-steps-db.php pins.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 Body extracted to one migrate_x_y() per version step, driven
	 *               by the MIGRATION_STEPS map (phase-5 Task 54). Every statement
	 *               moved verbatim; see MIGRATION_STEPS, which states the
	 *               extraction contract and its measurement once rather than
	 *               repeating them at each site it covers.
	 * @param string $from_version Installed DB version before this activation.
	 * @return ?WP_Error Null on success, WP_Error on failure.
	 */
	public static function run_migrations( string $from_version ): ?WP_Error {
		foreach ( self::MIGRATION_STEPS as $version => $method ) {
			if ( ! version_compare( $from_version, $version, '<' ) ) {
				continue;
			}

			$result = self::$method();
			if ( is_wp_error( $result ) ) {
				// Stop at the first failure and hand it back, so ensure_schema()
				// leaves the stored version unbumped and a later load retries.
				return $result;
			}
		}

		return null;
	}

	/**
	 * Whether an existing upgrade lock may be stolen (its holder crashed without
	 * releasing it). True when the lock value is non-numeric/empty or older than TTL.
	 *
	 * @since 1.1.0
	 * @param mixed $lock_value Stored lock value (a unix timestamp string, or garbage).
	 * @param int   $now        Current unix timestamp.
	 * @return bool
	 */
	public static function should_steal_lock( $lock_value, $now ) {
		if ( ! is_numeric( $lock_value ) ) {
			return true;
		}
		return ( (int) $now - (int) $lock_value ) > self::UPGRADE_LOCK_TTL;
	}
}
