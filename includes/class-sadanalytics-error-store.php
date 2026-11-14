<?php
/**
 * Grouped error store (wp_sadanalytics_errors).
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL here interpolates only table names (SadAnalytics_DB_Helper::table() and core tables, from $wpdb->prefix) and fixed fragments built from class constants; every value is a $wpdb->prepare() placeholder.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Error_Store
 *
 * Writes captured errors to wp_sadanalytics_errors, grouped by a normalized signature so
 * an error storm increments one row's occurrences rather than bloating the
 * table. Read by the Diagnostics settings tab.
 *
 * @since 1.1.0
 */
class SadAnalytics_Error_Store {

	/**
	 * Short table name (see SadAnalytics_DB_Helper::table()).
	 *
	 * @since 1.1.0
	 */
	const TABLE = 'errors';

	/**
	 * Hard cap on stored signatures. Pruned oldest-first past this.
	 *
	 * @since 1.1.0
	 */
	const MAX_ROWS = 500;

	/**
	 * Pure: collapse run-specific noise (digit runs, whitespace) so similar
	 * messages group under one signature.
	 *
	 * @since 1.1.0
	 * @param string $message Raw message.
	 * @return string Normalized message.
	 */
	public static function normalize_message( $message ) {
		$message = (string) $message;
		$message = preg_replace( '/\d+/', '#', $message );
		$message = preg_replace( '/\s+/', ' ', $message );
		return trim( (string) $message );
	}

	/**
	 * Pure: 32-char grouping signature for an error.
	 *
	 * @since 1.1.0
	 * @param string $level   Severity label.
	 * @param string $message Message.
	 * @param string $file    File path.
	 * @param int    $line    Line.
	 * @return string md5 hex.
	 */
	public static function signature( $level, $message, $file, $line ) {
		return md5( $level . '|' . self::normalize_message( $message ) . '|' . $file . '|' . (int) $line );
	}

	/**
	 * Record an error, grouping by signature. INSERT ... ON DUPLICATE KEY UPDATE
	 * bumps occurrences + last_seen. Silently bails if the table is absent
	 * (pre-v1.8 install) — guarded by a try/catch in the caller fan-out.
	 *
	 * @since 1.1.0
	 * @param array $record Normalized record (level, message, file, line, context).
	 * @return void
	 */
	public static function record( array $record ) {
		global $wpdb;

		$level = isset( $record['level'] ) ? substr( (string) $record['level'], 0, 20 ) : 'error';
		// Scrub PII (emails, provider keys, sensitive-named context keys) BEFORE the
		// local INSERT, the same way the Sentry beacon does — the grouped error store
		// must not persist raw customer data.
		$message = SadAnalytics_Sentry_Reporter::scrub( isset( $record['message'] ) ? (string) $record['message'] : '' );
		$file    = isset( $record['file'] ) ? substr( (string) $record['file'], 0, 255 ) : '';
		$line    = isset( $record['line'] ) ? (int) $record['line'] : 0;
		$context = sadanalytics_encode_metadata( SadAnalytics_Sentry_Reporter::scrub( isset( $record['context'] ) ? $record['context'] : array() ) );
		$signature = self::signature( $level, $message, $file, $line );
		$now       = sadanalytics_now_utc();
		$table     = SadAnalytics_DB_Helper::table( self::TABLE );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (signature, level, message, file, line, context, occurrences, first_seen, last_seen)
				 VALUES (%s, %s, %s, %s, %d, %s, 1, %s, %s)
				 ON DUPLICATE KEY UPDATE occurrences = occurrences + 1, last_seen = VALUES(last_seen), message = VALUES(message), context = VALUES(context)",
				$signature,
				$level,
				$message,
				$file,
				$line,
				null === $context ? '' : $context,
				$now,
				$now
			)
		);

		// Prune only when a brand-new signature was inserted (rows_affected == 1)
		// to avoid a COUNT on every duplicate bump.
		if ( 1 === (int) $wpdb->rows_affected ) {
			self::maybe_prune();
		}
	}

	/**
	 * Delete oldest rows when the table exceeds MAX_ROWS.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private static function maybe_prune() {
		global $wpdb;
		$table = SadAnalytics_DB_Helper::table( self::TABLE );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		if ( $count <= self::MAX_ROWS ) {
			return;
		}
		$over = $count - self::MAX_ROWS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} ORDER BY last_seen ASC LIMIT %d", $over )
		);
	}

	/**
	 * Read grouped errors for the Diagnostics tab, newest activity first.
	 *
	 * @since 1.1.0
	 * @param int $limit Max rows.
	 * @return array Row arrays.
	 */
	public static function get_grouped( $limit = 100 ) {
		global $wpdb;
		$table = SadAnalytics_DB_Helper::table( self::TABLE );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, signature, level, message, file, line, context, occurrences, first_seen, last_seen
				 FROM {$table} ORDER BY last_seen DESC LIMIT %d",
				(int) $limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Clear all stored errors.
	 *
	 * @since 1.1.0
	 * @return int Rows deleted.
	 */
	public static function clear_all() {
		global $wpdb;
		$table = SadAnalytics_DB_Helper::table( self::TABLE );
		return (int) $wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}
