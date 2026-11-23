<?php
/**
 * Shared database helpers.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_DB_Helper
 *
 * Static SQL helpers shared by all sync models.
 * Centralises the bulk-INSERT/UPSERT, placeholder-building, and FK lookup
 * patterns that were previously copy-pasted across SadAnalytics_Model_Subscription,
 * SadAnalytics_Model_Payment, SadAnalytics_Model_Invoice, and SadAnalytics_Sync_Customers.
 *
 * @since 1.0.0
 */
class SadAnalytics_DB_Helper {

	/**
	 * Strict identifier pattern for unquoted SQL identifiers.
	 *
	 * The names it checks reach SQL as %i placeholders (in update_row()'s SET
	 * list too, since 1.3.2), except in
	 * SadAnalytics_Model_Customer::activity_exists_sql(), which writes a validated
	 * table alias unquoted. Restricting to [A-Za-z_][A-Za-z0-9_]* eliminates any
	 * SQL-injection vector even if a future caller lets user input flow into
	 * column names, and keeps each name a plain identifier, which %i quotes
	 * exactly as backticks would.
	 */
	const IDENT_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

	/**
	 * Default chunk size for model upsert_batch() implementations. Bounds the
	 * fetch_id_map() IN-list and the multi-row INSERT statement so a single
	 * sync page from a large-catalogue provider (e.g. bulk PMPro imports)
	 * cannot exceed MySQL's max_allowed_packet. Result is identical to an
	 * unchunked run; only the number/size of statements changes.
	 *
	 * @since 1.2.7
	 */
	const UPSERT_CHUNK_SIZE = 1000;

	/**
	 * Canonical list of SadAnalytics table short names (without the wpdb prefix).
	 *
	 * Single source of truth used by the activator self-check, the uninstall
	 * script, and any future schema audit. Order intentionally mirrors the
	 * dependency order used by dbDelta().
	 *
	 * @since 1.0.0
	 */
	const TABLE_SHORT_NAMES = array(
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
	);

	/**
	 * Validate a SQL identifier (table or column name).
	 *
	 * @since 1.0.0
	 * @param string $ident Identifier to validate.
	 * @return bool True when the name is a plain identifier: safe as a %i
	 *              argument, between backticks, or as an unquoted alias.
	 */
	public static function is_valid_ident( $ident ) {
		return is_string( $ident ) && (bool) preg_match( self::IDENT_PATTERN, $ident );
	}

	/**
	 * Build a comma-separated string of N placeholders of the given type.
	 *
	 * Replaces the `implode( ', ', array_fill( 0, count(...), '%s' ) )` idiom
	 * repeated across models, the metrics reader, and the calculator's IN-clause
	 * builders.
	 *
	 * ⚠ DO NOT CALL IT FROM INSIDE THE SQL TEXT OF A STATEMENT. The wordpress.org
	 * review flags a call to the plugin's own function there, so a statement
	 * writes its list inline, `implode( ', ', array_fill( 0, count( $bound ), '%s' ) )`,
	 * with `$bound` among the prepare() arguments; INLINE_IN_LIST_SITES in
	 * tests/test-db-helper-placeholders.php pins the converted sites. This helper
	 * stays, with its signature and behaviour, for other uses and for the
	 * SadAnalytics Pro add-on, which calls it.
	 *
	 * @since 1.0.0
	 * @param int    $n    Number of placeholders required (clamped to >= 0).
	 * @param string $type Placeholder type: '%s' (default) or '%d'.
	 * @return string Empty string when $n is 0, otherwise e.g. "%s, %s, %s".
	 */
	public static function placeholders( $n, $type = '%s' ) {
		$n = max( 0, (int) $n );
		if ( 0 === $n ) {
			return '';
		}
		return implode( ', ', array_fill( 0, $n, $type ) );
	}

	/**
	 * Fully-qualified SadAnalytics table name (with the wpdb prefix).
	 *
	 * Wraps the `"{$wpdb->prefix}sadanalytics_{$short}"` idiom in one place.
	 *
	 * @since 1.0.0
	 * @param string $short Short table name (e.g. 'subscriptions').
	 * @return string Full table name, e.g. 'wp_sadanalytics_subscriptions'.
	 */
	public static function table( $short ) {
		global $wpdb;
		return $wpdb->prefix . 'sadanalytics_' . $short;
	}

	/**
	 * Fully-qualified list of every SadAnalytics table in canonical order.
	 *
	 * @since 1.0.0
	 * @return string[] Table names ready for `DROP TABLE IF EXISTS`.
	 */
	public static function all_table_names() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$names = array();
		foreach ( self::TABLE_SHORT_NAMES as $short ) {
			$names[] = self::table( $short );
		}
		$cache = $names;
		return $cache;
	}

	/**
	 * Storage engine of one SadAnalytics table, as reported by INFORMATION_SCHEMA.
	 *
	 * Extracted because two production call sites read this with
	 * character-identical SQL -- SadAnalytics_Activator::check_v17_schema()'s activation
	 * gate and the v1.19 run_migrations() converter -- and had already drifted
	 * apart on case sensitivity before the duplication was noticed.
	 *
	 * THE THREE-WAY RETURN IS THE POINT. `$wpdb->get_var()` yields null both
	 * when a table is genuinely absent AND when the query itself failed
	 * (INFORMATION_SCHEMA access restricted, connection dropped mid-loop).
	 * Collapsing those is how a migration silently "succeeds" having converted
	 * nothing and then bumps the stored DB version past its own retry gate, so
	 * a failed probe is reported as a WP_Error and an absent table as null.
	 *
	 * Uses an exact TABLE_NAME equality predicate deliberately: that is
	 * MySQL's documented fast path for INFORMATION_SCHEMA, and it keeps the
	 * cost proportional to the one table matched rather than to every table on
	 * the server -- which matters on shared hosts with thousands of them.
	 *
	 * @since 1.2.33
	 * @since 1.3.0 The failure message keeps the MySQL error: it is captured
	 *              before the message is translated, which could reset it.
	 * @param string $short Short table name, e.g. 'payments'.
	 * @return string|null|WP_Error Engine name, null when the table does not
	 *                              exist, WP_Error when the probe failed.
	 */
	public static function table_engine( $short ) {
		global $wpdb;

		$full = self::table( $short );

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$engine = $wpdb->get_var( $wpdb->prepare(
			'SELECT ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
			$full
		) );

		// Captured before the __() below, which can run a query that resets
		// last_error (tests/test-last-error-capture.php says how).
		$last_error = (string) $wpdb->last_error;
		if ( '' !== $last_error ) {
			return new WP_Error(
				'sadanalytics_table_engine_probe_failed',
				sprintf(
					/* translators: 1: database table name, 2: MySQL error message. */
					__( 'Could not read the storage engine for %1$s: %2$s', 'sad-subscription-analytics' ),
					$full,
					$last_error
				)
			);
		}

		return ( null === $engine ) ? null : (string) $engine;
	}

	/**
	 * Resolve a list of provider-side IDs to internal SadAnalytics row IDs.
	 *
	 * Used by every model that needs to translate Stripe-side identifiers
	 * (customer, subscription, invoice) back into SadAnalytics primary keys before an
	 * INSERT. Returns a `provider_value => internal_id` map.
	 *
	 * @since 1.0.0
	 * @param string $table         Full table name (use SadAnalytics_DB_Helper::table()).
	 * @param string $key_column    Column holding the provider-side identifier.
	 * @param int    $provider_id   SadAnalytics providers.id value.
	 * @param array  $key_values    List of provider-side identifiers to look up.
	 * @return array<string,int> Provider identifier => SadAnalytics row id (empty when $key_values is empty).
	 */
	public static function fetch_id_map( $table, $key_column, $provider_id, array $key_values ) {
		global $wpdb;

		if ( empty( $key_values ) ) {
			return array();
		}

		if ( ! self::is_valid_ident( $table ) || ! self::is_valid_ident( $key_column ) ) {
			return array();
		}

		// A list (array_values()): prepare() matches each %i to its argument by key.
		$args = array_values( array_merge( array( $key_column, $table, (int) $provider_id, $key_column ), $key_values ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT id, %i AS k FROM %i WHERE provider_id = %d AND %i IN (' . implode( ', ', array_fill( 0, count( $key_values ), '%s' ) ) . ')',
				$args
			),
			ARRAY_A
		);

		$map = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$map[ (string) $row['k'] ] = (int) $row['id'];
			}
		}
		return $map;
	}

	/**
	 * Execute a bulk INSERT (optionally with ON DUPLICATE KEY UPDATE) in one query.
	 *
	 * Null values become SQL NULL. Integer values use the %d placeholder;
	 * all other values use %s. All rows must share the same keys.
	 *
	 * When $on_duplicate_update is provided, the statement becomes
	 * `INSERT … ON DUPLICATE KEY UPDATE col = VALUES(col), …` and behaves as
	 * a bulk UPSERT. Mutually exclusive with $ignore. A column named in
	 * $update_expressions is set to that expression instead of VALUES(col).
	 *
	 * @since 1.0.0
	 * @since 1.3.0 $update_expressions.
	 * @param array  $rows                Rows to insert.
	 * @param string $table               Full table name including prefix.
	 * @param bool   $ignore              Use INSERT IGNORE to skip duplicate-key violations silently.
	 * @param array  $on_duplicate_update Column names to update from VALUES() on duplicate key.
	 * @param array  $update_expressions  Column => SQL expression overriding VALUES(col) on
	 *                                    duplicate key. Trusted SQL from a class constant,
	 *                                    never built from input.
	 * @return int|WP_Error Number of rows affected, or WP_Error on DB failure.
	 */
	public static function bulk_insert( array $rows, string $table, bool $ignore = false, array $on_duplicate_update = array(), array $update_expressions = array() ) {
		global $wpdb;

		if ( empty( $rows ) ) {
			return 0;
		}

		if ( ! self::is_valid_ident( $table ) ) {
			return new WP_Error( 'sadanalytics_invalid_table', 'Invalid table identifier.' );
		}

		$columns = array_keys( $rows[0] );
		foreach ( $columns as $col ) {
			if ( ! self::is_valid_ident( $col ) ) {
				return new WP_Error( 'sadanalytics_invalid_column', 'Invalid column identifier: ' . $col );
			}
		}

		$placeholders = array();
		$values       = array();

		foreach ( $rows as $row ) {
			$row_ph = array();
			foreach ( $columns as $col ) {
				$val = isset( $row[ $col ] ) ? $row[ $col ] : null;
				if ( null === $val ) {
					$row_ph[] = 'NULL';
				} else {
					$row_ph[] = is_int( $val ) ? '%d' : '%s';
					$values[] = $val;
				}
			}
			$placeholders[] = '(' . implode( ', ', $row_ph ) . ')';
		}

		$val_list = implode( ', ', $placeholders );

		$update_clause = '';
		$update_args   = array();
		if ( ! empty( $on_duplicate_update ) && ! $ignore ) {
			$update_sets = array();
			foreach ( $on_duplicate_update as $col ) {
				if ( ! self::is_valid_ident( $col ) ) {
					return new WP_Error( 'sadanalytics_invalid_column', 'Invalid column identifier: ' . $col );
				}
				if ( isset( $update_expressions[ $col ] ) ) {
					$update_sets[] = "%i = {$update_expressions[ $col ]}";
					$update_args[] = $col;
				} else {
					$update_sets[] = '%i = VALUES(%i)';
					$update_args[] = $col;
					$update_args[] = $col;
				}
			}
			$update_clause = ' ON DUPLICATE KEY UPDATE ' . implode( ', ', $update_sets );
		}

		// In placeholder order: the table, the columns, the values, then the
		// update set's columns. A list (array_values()): prepare() matches each %i
		// to its argument by key.
		$args = array_values( array_merge( array( $table ), $columns, $values, $update_args ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the VALUES groups and the ON DUPLICATE KEY UPDATE set are built above, per row and per column: %d, %s or a literal NULL (which prepare() cannot bind) for each value, and %i = VALUES(%i), or %i = the column's $update_expressions entry (constant SQL from a caller's class constant), for each updated column. Every name is a %i placeholder, so $args holds one replacement per placeholder, which the sniff cannot count inside an array.
		if ( $ignore ) {
			$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (' . implode( ', ', array_fill( 0, count( $columns ), '%i' ) ) . ') VALUES ' . $val_list,
					$args
				)
			);
		} else {
			$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					'INSERT INTO %i (' . implode( ', ', array_fill( 0, count( $columns ), '%i' ) ) . ') VALUES ' . $val_list . $update_clause,
					$args
				)
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( false === $result ) {
			return new WP_Error( 'sadanalytics_bulk_insert_failed', $wpdb->last_error );
		}

		return (int) $result;
	}

	/**
	 * Bulk UPSERT: insert new rows and update existing ones (matched on a UNIQUE
	 * KEY) in a single INSERT … ON DUPLICATE KEY UPDATE.
	 *
	 * The update set is derived as every column present in the rows EXCEPT the
	 * natural-key columns and `created_at`. That keeps the first-seen time intact
	 * on update and removes the need for each caller to hand-maintain a parallel
	 * "columns to update" list — a list that silently rots when a new column is
	 * added to the row but forgotten in the list (it would insert fine yet never
	 * update on re-sync). All rows must share the same keys.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 $update_expressions.
	 * @param array    $rows               Rows to upsert.
	 * @param string   $table              Full table name including prefix.
	 * @param string[] $key_columns        UNIQUE KEY columns to match on (excluded from the update set).
	 * @param array    $update_expressions Column => trusted SQL expression used instead of
	 *                                     VALUES(col) when the row exists (see bulk_insert()).
	 * @return int|WP_Error Rows affected, or WP_Error on DB failure.
	 */
	public static function bulk_upsert( array $rows, string $table, array $key_columns, array $update_expressions = array() ) {
		if ( empty( $rows ) ) {
			return 0;
		}
		$exclude     = array_merge( $key_columns, array( 'created_at' ) );
		$update_cols = array_values( array_diff( array_keys( $rows[0] ), $exclude ) );
		return self::bulk_insert( $rows, $table, false, $update_cols, $update_expressions );
	}

	/**
	 * Update a single row by its primary key.
	 *
	 * Builds the SET clause directly so PHP null values map to SQL NULL rather
	 * than empty string (which $wpdb->update() would produce). Integer values
	 * use the %d placeholder; all other non-null values use %s.
	 *
	 * @since 1.0.0
	 * @since 1.3.2 Each column name is a %i placeholder, bound before its value, not
	 *              written into the SQL text; the SQL MySQL receives is unchanged.
	 * @param string $table  Full table name including prefix.
	 * @param array  $data   Column => value pairs to update.
	 * @param int    $row_id Primary key (id column) value.
	 * @return int|WP_Error Rows updated (0 if data unchanged), or WP_Error on DB failure.
	 */
	public static function update_row( string $table, array $data, int $row_id ) {
		global $wpdb;

		if ( ! self::is_valid_ident( $table ) ) {
			return new WP_Error( 'sadanalytics_invalid_table', 'Invalid table identifier.' );
		}

		$sets   = array();
		$values = array();

		foreach ( $data as $col => $val ) {
			if ( ! self::is_valid_ident( $col ) ) {
				return new WP_Error( 'sadanalytics_invalid_column', 'Invalid column identifier: ' . $col );
			}
			// A null value stays the literal NULL, which prepare() cannot bind.
			$values[] = $col;
			if ( null === $val ) {
				$sets[] = '%i = NULL';
			} else {
				$sets[]   = '%i = ' . ( is_int( $val ) ? '%d' : '%s' );
				$values[] = $val;
			}
		}

		if ( empty( $sets ) ) {
			return 0;
		}

		$values[] = $row_id;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the SET list is built above, one column at a time from $data's keys (each checked by is_valid_ident()): %i = NULL for a null value, which prepare() cannot bind, and %i = %d or %i = %s otherwise. The table and every column are %i placeholders, so the array holds one replacement per placeholder, which the sniff cannot count.
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE `id` = %d',
				array_values( array_merge( array( $table ), $values ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( false === $result ) {
			return new WP_Error( 'sadanalytics_update_row_failed', $wpdb->last_error );
		}

		return (int) $result;
	}

	/**
	 * Run a callable inside a MySQL transaction, rolling back on Throwable.
	 *
	 * Phase 15's pattern detector wraps its bulk-write phase in this helper;
	 * Phase 12's cohort calculator could use it for the multi-row upsert too.
	 *
	 * @since 1.0.0
	 * @param callable $fn Callable to execute. Return value bubbles up unchanged.
	 * @return mixed|WP_Error Whatever $fn returned, or WP_Error on rollback.
	 */
	public static function transaction( callable $fn ) {
		global $wpdb;

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		try {
			$result = $fn();
			if ( is_wp_error( $result ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				return $result;
			}
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return $result;
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error( 'sadanalytics_transaction_failed', $e->getMessage() );
		}
	}
}
