<?php
/**
 * Pattern ignore (tombstone) model.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Model_Pattern_Ignore
 *
 * Read/write interface for wp_sadanalytics_pattern_ignores — the tombstone table that
 * records admin decisions to dismiss a detected pattern. A tombstone prevents
 * re-detection of the same pattern on subsequent syncs.
 *
 * All methods are static. The per-request cache (keyed by provider_id) ensures
 * the SELECT against wp_sadanalytics_pattern_ignores fires at most once per PHP request,
 * regardless of how many times find_signatures() is called.
 *
 * @since 1.0.0
 */
class SadAnalytics_Model_Pattern_Ignore {

	/**
	 * Per-request cache of tombstone signature hashmaps, keyed by provider_id.
	 *
	 * Shape: provider_id => ( "customer_id|currency" => int[] amount_cents ).
	 *
	 * @since 1.0.0
	 * @var array<int, array<string, int[]>>
	 */
	private static $cache = array();

	/**
	 * Fetch all tombstone signatures for a provider as a per-(customer,currency) amount map.
	 *
	 * Returns an array keyed by "customer_id|currency" (lowercase), where each value
	 * is an array of tombstoned amount_cents values. Callers use
	 * SadAnalytics_Pattern_Detector::is_tombstoned() for O(n) tolerance-aware matching.
	 *
	 * Results are cached for the lifetime of the current PHP request. Call
	 * insert() to invalidate the cache entry for a provider.
	 *
	 * @since 1.0.0
	 * @param int $provider_id Provider ID to fetch tombstones for.
	 * @return array<string, int[]> Hashmap of "customer_id|currency" => int[] amount_cents.
	 */
	public static function find_signatures( $provider_id ) {
		$provider_id = (int) $provider_id;

		if ( isset( self::$cache[ $provider_id ] ) ) {
			return self::$cache[ $provider_id ];
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name comes from SadAnalytics_DB_Helper::table(); every value is a $wpdb->prepare() placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT customer_id, currency, amount_cents
				   FROM ' . SadAnalytics_DB_Helper::table( 'pattern_ignores' ) . '
				  WHERE provider_id = %d',
				$provider_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$map = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$key         = (int) $row['customer_id'] . '|' . strtolower( (string) $row['currency'] );
				$map[ $key ][] = (int) $row['amount_cents'];
			}
		}

		self::$cache[ $provider_id ] = $map;
		return $map;
	}

	/**
	 * Insert a tombstone row for a dismissed pattern.
	 *
	 * Invalidates the per-request cache for the provider so subsequent calls to
	 * find_signatures() reflect the newly inserted tombstone.
	 *
	 * @since 1.0.0
	 * @param array{
	 *     provider_id:        int,
	 *     customer_id:        int,
	 *     amount_cents:       int,
	 *     currency:           string,
	 *     interval_days:      int,
	 *     ignored_at:         string,
	 *     ignored_by_user_id: int
	 * } $args Tombstone data.
	 * @return int|WP_Error Inserted row ID on success, WP_Error on failure.
	 */
	public static function insert( array $args ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			SadAnalytics_DB_Helper::table( 'pattern_ignores' ),
			array(
				'provider_id'        => (int) $args['provider_id'],
				'customer_id'        => (int) $args['customer_id'],
				'amount_cents'       => (int) $args['amount_cents'],
				'currency'           => isset( $args['currency'] ) ? strtoupper( (string) $args['currency'] ) : '',
				'interval_days'      => (int) $args['interval_days'],
				'ignored_at'         => $args['ignored_at'],
				'ignored_by_user_id' => (int) $args['ignored_by_user_id'],
			),
			array( '%d', '%d', '%d', '%s', '%d', '%s', '%d' )
		);

		if ( false === $inserted ) {
			return new WP_Error(
				'sadanalytics_pattern_ignore_insert_failed',
				__( 'Failed to insert pattern tombstone.', 'sad-subscription-analytics' )
			);
		}

		self::invalidate_cache( (int) $args['provider_id'] );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Invalidate the per-request cache for a provider.
	 *
	 * @since 1.0.0
	 * @param int $provider_id Provider ID whose cache entry to clear.
	 * @return void
	 */
	private static function invalidate_cache( $provider_id ) {
		unset( self::$cache[ $provider_id ] );
	}
}
