<?php
/**
 * Uninstall handler.
 *
 * Fired when the plugin is deleted via the WordPress admin.
 * Removes all plugin data including database tables and options.
 *
 * @package Sad_Subscription_Analytics
 */

// Exit if not called by WordPress.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

/**
 * Opt-in data removal. Default OFF so "delete + reinstall" troubleshooting never
 * destroys data a fresh sync cannot bring back, such as the referral sources an
 * admin tagged. Read directly (autoloading is not
 * guaranteed during uninstall).
 */
$sadanalytics_settings = get_option( 'sadanalytics_settings', array() );
if ( empty( $sadanalytics_settings['delete_data_on_uninstall'] ) ) {
	return;
}

/**
 * Drop all plugin database tables.
 *
 * Listed explicitly (rather than via SadAnalytics_DB_Helper) because uninstall.php runs
 * standalone — class autoloading is not guaranteed. Includes:
 *  - All current v1.20 tables (v1.19 changed engine/column DDL only and v1.20 stored rows only; neither added one).
 *  - `wp_sadanalytics_sync_log` (legacy v1.4, dropped in v1.5; cleaned up here for older installs).
 *  - `wp_sadanalytics_cancellation_survey` (never shipped in v1.0; defensive drop for early dev installs).
 */
$sadanalytics_tables = array(
	'providers',
	'customers',
	'subscriptions',
	'subscription_events',
	'payments',
	'invoices',
	'sync_jobs',
	'metrics',
	'cohorts',
	'pattern_ignores',
	'errors',
	// legacy / future:
	'sync_log',
	'cancellation_survey',
);

foreach ( $sadanalytics_tables as $sadanalytics_short ) {
	$sadanalytics_table = $wpdb->prefix . 'sadanalytics_' . $sadanalytics_short;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $sadanalytics_table ) );
}

/**
 * Delete plugin options — exact keys only, no wildcard.
 *
 * Using the SadAnalytics_Data_Keys registry prevents accidentally deleting a foreign
 * plugin's options that happen to share the sadanalytics_ prefix. require_once is safe
 * here because the file has no WP-API calls at class-definition time and the
 * ABSPATH guard inside it is satisfied (WP_UNINSTALL_PLUGIN is defined, and
 * ABSPATH is defined before uninstall.php is invoked by WordPress).
 */
require_once __DIR__ . '/includes/class-sadanalytics-data-keys.php';

foreach ( SadAnalytics_Data_Keys::OPTIONS as $sadanalytics_opt ) {
	delete_option( $sadanalytics_opt );
}

/**
 * Delete plugin transients.
 *
 * Transients are stored in the options table under _transient_* keys. They
 * self-expire, so a known-named namespace LIKE is safe and bounded — it will
 * never match a foreign plugin's keys unless that plugin also uses the sadanalytics_
 * transient namespace (which would be a bug in that plugin, not in SadAnalytics).
 */
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_sadanalytics_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_sadanalytics_' ) . '%'
	)
);

/**
 * Delete plugin user meta — exact keys only, no wildcard.
 *
 * delete_user_meta() requires a $user_id, so a direct SQL DELETE is the only
 * way to clear a meta key for every user at once without loading all user IDs.
 */
foreach ( SadAnalytics_Data_Keys::USER_META as $sadanalytics_meta ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = %s", $sadanalytics_meta ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
}

/**
 * Clear any Action Scheduler entries for SadAnalytics.
 * Prefer the AS API; fall back to a direct delete when AS is not loaded.
 */
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'sadanalytics-sync' );
} elseif ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'actionscheduler_actions' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->prepare(
			"DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE hook LIKE %s",
			$wpdb->esc_like( 'sadanalytics_' ) . '%'
		)
	);
}

/**
 * Clear scheduled WP-Cron events.
 * AS entries are cleared above; this catches WP-Cron events whose option-name
 * lives in the `cron` option key (not sadanalytics_*-prefixed).
 * Hardcoded here because SadAnalytics_Core may not be loaded during uninstall.
 */
wp_clear_scheduled_hook( 'sadanalytics_daily_sync' );
wp_clear_scheduled_hook( 'sadanalytics_monthly_full_sync' );

/**
 * Targeted cache invalidation.
 *
 * Do NOT call wp_cache_flush() — on persistent-cache hosts (Redis / Memcached)
 * that nukes every other plugin's cache including sessions, post caches, and
 * user caches. SadAnalytics only caches a small set of keys in its own 'sadanalytics' group;
 * delete them explicitly. Hardcoded here because the constant classes may not
 * be autoloaded during uninstall.
 */
wp_cache_delete( 'sadanalytics_is_configured', 'sadanalytics' );
wp_cache_delete( 'sadanalytics_latest_job_id', 'sadanalytics' );
