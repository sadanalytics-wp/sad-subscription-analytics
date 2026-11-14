<?php
/**
 * Report live-aggregate transient cache + monotonic cache version.
 *
 * Report endpoints run live aggregate queries cached in transients. The cache
 * key folds in a monotonic version integer that is bumped on every completed
 * sync, so one sync silently invalidates every report transient at once without
 * enumerating them. A short TTL is the backstop.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Cache
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Cache {

	/** Option holding the monotonic cache version (bumped on every completed sync). */
	const VERSION_OPTION = 'sadanalytics_report_cache_version';

	/** Transient TTL (seconds). Short backstop; the version bump is the real invalidator. */
	const TTL = 600;

	/**
	 * Build a deterministic, length-safe transient key.
	 *
	 * The key folds report id + version + sorted filter parts and md5-hashes the
	 * payload so the transient option name stays well within WP's 172-char limit.
	 *
	 * @since 1.1.0
	 * @param string $report_id Report slug.
	 * @param array  $parts     Filter/range/group parts (order-independent).
	 * @param int    $version   Cache version integer.
	 * @return string
	 */
	public static function build_key( $report_id, array $parts, $version ) {
		ksort( $parts );
		$payload = wp_json_encode( array( (string) $report_id, (int) $version, $parts ) );
		return 'sadanalytics_rpt_' . md5( (string) $payload );
	}

	/**
	 * Current cache version (defaults to 1).
	 *
	 * @since 1.1.0
	 * @return int
	 */
	public static function version() {
		return max( 1, (int) get_option( self::VERSION_OPTION, 1 ) );
	}

	/**
	 * Bump the cache version. Hooked to sadanalytics_sync_completed; invalidates every
	 * report transient at once (the version is folded into every key).
	 *
	 * Read on every report/CSV/dashboard-flow request via version(), so it is
	 * autoloaded (perf, audit B1.4): the very first creation seeds it directly
	 * with autoload=yes; every later bump uses a 2-arg update_option(), which
	 * preserves whatever autoload the row already has (rather than forcing it
	 * back to 'no', which would silently undo the one-time upgrade flip in
	 * SadAnalytics_Activator::flip_hot_options_autoload() on the next sync).
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public static function bump_version() {
		$next = self::version() + 1;
		if ( false === get_option( self::VERSION_OPTION, false ) ) {
			add_option( self::VERSION_OPTION, $next, '', 'yes' );
			return;
		}
		update_option( self::VERSION_OPTION, $next );
	}

	/**
	 * Read a cached report payload.
	 *
	 * @since 1.1.0
	 * @param string $report_id Report slug.
	 * @param array  $parts     Key parts.
	 * @return array|false Cached payload, or false on miss.
	 */
	public static function get( $report_id, array $parts ) {
		return get_transient( self::build_key( $report_id, $parts, self::version() ) );
	}

	/**
	 * Store a report payload.
	 *
	 * @since 1.1.0
	 * @param string $report_id Report slug.
	 * @param array  $parts     Key parts.
	 * @param array  $payload   Data to cache.
	 * @return void
	 */
	public static function set( $report_id, array $parts, array $payload ) {
		set_transient( self::build_key( $report_id, $parts, self::version() ), $payload, self::TTL );
	}
}
