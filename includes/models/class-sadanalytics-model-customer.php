<?php
/**
 * Customer model.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Model_Customer
 *
 * Thin read model for the wp_sadanalytics_customers table.
 * Provides a static finder for any phase that needs to load a single
 * customer row by primary key.
 *
 * @since 1.0.0
 */
class SadAnalytics_Model_Customer {

	/**
	 * Per-request lookup cache keyed by customer ID.
	 *
	 * List pages that render one row at a time can call find() per row.
	 * Without this cache that's one query per customer per render. Bounded
	 * at CACHE_MAX entries to prevent unbounded growth in long-running
	 * CLI/background workers; eldest half is dropped at the cap.
	 *
	 * @var array<int, array|null>
	 */
	private static $cache = array();

	/**
	 * Soft cap on the per-request cache. Each row carries a LONGTEXT metadata
	 * column, so the working-set ceiling matters.
	 */
	const CACHE_MAX = 500;

	/**
	 * Find a customer row by primary key.
	 *
	 * Selects all current columns explicitly — no SELECT * — so the result
	 * is predictable regardless of future schema additions. Cached for the
	 * lifetime of the request.
	 *
	 * @since 1.0.0
	 * @param int $id Customer row ID (primary key of wp_sadanalytics_customers).
	 * @return array|null Associative row array on success, null if not found.
	 */
	public static function find( int $id ): ?array {
		if ( array_key_exists( $id, self::$cache ) ) {
			return self::$cache[ $id ];
		}

		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT id,
				        provider_id,
				        provider_customer_id,
				        email,
				        name,
				        wp_user_id,
				        user_match_source,
				        referral_source,
				        currency,
				        metadata,
				        created_at,
				        updated_at
				 FROM %i
				 WHERE id = %d
				 LIMIT 1',
				SadAnalytics_DB_Helper::table( 'customers' ),
				(int) $id
			),
			ARRAY_A
		);

		if ( count( self::$cache ) >= self::CACHE_MAX ) {
			// Drop the eldest half, PRESERVING integer keys. array_splice() would
			// reindex the id-keyed cache to 0,1,2,..., so a later find($id) could
			// positionally collide and return a different customer's row.
			self::$cache = array_slice( self::$cache, (int) ( self::CACHE_MAX / 2 ), null, true );
		}

		self::$cache[ $id ] = $row ? $row : null;

		return self::$cache[ $id ];
	}

	/**
	 * SQL fragment: TRUE when the customer (aliased $alias) has ever had a
	 * subscription (any status) or a payment. Provider-agnostic: reads only the
	 * SadAnalytics normalized tables by customer_id. No user input, safe to interpolate.
	 *
	 * ⚠ IT IS THE SINGLE DEFINITION OF "HAS ACTIVITY", NOT OF "IS A CUSTOMER",
	 * AND THE DASHBOARD COUNT AND THE CUSTOMERS REPORT DO DRIFT. This docblock
	 * claimed they "can never drift"; they differ on PROVIDER STATUS.
	 * SadAnalytics_Metrics_Reader::count_customers_total() additionally requires
	 * `provider_id IN (active providers)`; SadAnalytics_CSV_Export::build_customers_where()
	 * applies a provider filter only when the user asks for one. So after a
	 * provider is disconnected -- which leaves its customer rows in place --
	 * the count reads 0 while the report still lists every one of them. That
	 * gap put a false sentence on the dashboard (see splits-band.php) and is
	 * why no caller may treat this fragment as "the population the user sees".
	 *
	 * @since 1.2.26
	 * @param string $alias Table alias for wp_sadanalytics_customers in the outer query.
	 * @return string
	 */
	public static function activity_exists_sql( $alias = 'c' ) {
		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$pay  = SadAnalytics_DB_Helper::table( 'payments' );
		// Reuse the codebase's canonical identifier validator (validate-and-reject),
		// falling back to the known-good default rather than mutating input.
		$a    = SadAnalytics_DB_Helper::is_valid_ident( $alias ) ? $alias : 'c';
		return "( EXISTS ( SELECT 1 FROM {$subs} sub_act WHERE sub_act.customer_id = {$a}.id )"
			. " OR EXISTS ( SELECT 1 FROM {$pay} pay_act WHERE pay_act.customer_id = {$a}.id ) )";
	}

	/**
	 * Delete this provider's customer rows that have NO subscription, payment,
	 * invoice, or pattern_ignore. The subscription/payment half reuses
	 * activity_exists_sql() (negated), so the ACTIVITY half cannot drift from
	 * the dashboard count and the Customers report. ⚠ THAT IS THE ONLY HALF
	 * THAT CANNOT. This docblock used to claim the three share a definition of
	 * "is a customer" and can never drift; they differ on PROVIDER SCOPE, three
	 * ways -- this method is per-provider, count_customers_total() is
	 * active-providers-only, and the Customers report applies no provider
	 * filter unless the user asks. See activity_exists_sql() above; that gap put
	 * a false sentence on the dashboard. The
	 * invoice + pattern_ignore guards are additional, deletion-only safeguards
	 * that keep open AR rows and "mark-as-one-time" tombstones from being
	 * orphaned. Per-provider so it never touches another provider's rows. Runs
	 * in the post-sync metrics stage, before metrics compute, so the count is
	 * computed on the pruned set. Provider-agnostic: all guards read the SadAnalytics
	 * normalized tables by customer_id.
	 *
	 * Connector contract: this rule (count + prune) is correct only while
	 * every provider (a) creates a customer row and (b) links its
	 * subscriptions and payments to that row's id via the shared
	 * SadAnalytics_Model_Customer::upsert_from_records() / SadAnalytics_Batch_Processor::backfill_customers()
	 * path. A provider that leaves activity with customer_id = 0 (an orphan)
	 * would make a real customer uncountable and prunable.
	 * tests/integration/test-customer-linkage-invariant-db.php guards this.
	 *
	 * @since 1.2.26
	 * @param int $provider_id Provider row id.
	 * @return int Rows deleted.
	 */
	public static function prune_no_activity( $provider_id ) {
		global $wpdb;
		$cust     = SadAnalytics_DB_Helper::table( 'customers' );
		$inv      = SadAnalytics_DB_Helper::table( 'invoices' );
		$ign      = SadAnalytics_DB_Helper::table( 'pattern_ignores' );
		$activity = self::activity_exists_sql( 'c' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$activity} is activity_exists_sql(), the single definition of "has activity" that the Customers report and the dashboard count share. It holds no placeholder and no %, so the %i after it bind in order; tests/test-db-helper-placeholders.php pins that.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query( $wpdb->prepare(
			"DELETE c FROM %i c
			 WHERE c.provider_id = %d
			   AND NOT {$activity}
			   AND NOT EXISTS ( SELECT 1 FROM %i i  WHERE i.customer_id  = c.id )
			   AND NOT EXISTS ( SELECT 1 FROM %i pi WHERE pi.customer_id = c.id )",
			$cust,
			(int) $provider_id,
			$inv,
			$ign
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return is_numeric( $deleted ) ? (int) $deleted : 0;
	}

	/**
	 * Pure: harvest de-duplicated customer sub-arrays from a batch of normalized
	 * records. A record carries a `customer` array only when its provider expanded
	 * the customer object (Stripe `data.customer`). Records without it (bare-id /
	 * guest) are skipped, as are blank provider_customer_id values.
	 *
	 * @since 1.2.0
	 * @param array<int,array<string,mixed>> $records Normalized subscription/payment records.
	 * @return array<int,array<string,mixed>> De-duped customer arrays (by provider_customer_id).
	 */
	public static function extract_customers( array $records ): array {
		$by_id = array();
		foreach ( $records as $record ) {
			if ( empty( $record['customer'] ) || ! is_array( $record['customer'] ) ) {
				continue;
			}
			$customer = $record['customer'];
			$pcid     = isset( $customer['provider_customer_id'] ) ? (string) $customer['provider_customer_id'] : '';
			if ( '' === $pcid || isset( $by_id[ $pcid ] ) ) {
				continue;
			}
			$by_id[ $pcid ] = $customer;
		}
		return array_values( $by_id );
	}

	/**
	 * Bulk-upsert customer rows, matched on (provider_id, provider_customer_id).
	 * Writes only email/name/currency/metadata/timestamps, so the UPDATE set
	 * derived by bulk_upsert never touches wp_user_id / user_match_source — the
	 * WP-user match survives re-syncs. Blank provider_customer_id rows are skipped.
	 *
	 * Internally chunked at SadAnalytics_DB_Helper::UPSERT_CHUNK_SIZE records per bulk
	 * statement (bounds the multi-row INSERT against max_allowed_packet on
	 * large batches); the result is identical to an unchunked run, only the
	 * number of statements changes. Each chunk's failure is logged and
	 * skipped independently so one bad chunk does not drop the others.
	 *
	 * @since 1.2.0
	 * @since 1.2.19 Returns count($customers) instead of the summed MySQL
	 *               affected-rows count, aligning with the other three models
	 *               (SadAnalytics_Model_Subscription / SadAnalytics_Model_Payment / SadAnalytics_Model_Invoice),
	 *               all of which return the record count processed.
	 * @param int                            $provider_id Provider row id.
	 * @param array<int,array<string,mixed>> $customers   Normalized customer arrays.
	 * @param string                         $now         UTC 'Y-m-d H:i:s'.
	 * @return int Number of records processed.
	 */
	public static function upsert_batch( int $provider_id, array $customers, string $now ): int {
		if ( empty( $customers ) ) {
			return 0;
		}
		$table = SadAnalytics_DB_Helper::table( 'customers' );
		foreach ( array_chunk( $customers, SadAnalytics_DB_Helper::UPSERT_CHUNK_SIZE ) as $chunk ) {
			$rows = array();
			foreach ( $chunk as $customer ) {
				$pcid = isset( $customer['provider_customer_id'] ) ? (string) $customer['provider_customer_id'] : '';
				// Skip a blank provider id — it carries no UNIQUE KEY identity.
				if ( '' === $pcid ) {
					continue;
				}
				$rows[] = array(
					'provider_id'          => $provider_id,
					'provider_customer_id' => $pcid,
					'email'                => isset( $customer['email'] ) ? $customer['email'] : '',
					'name'                 => isset( $customer['name'] ) ? $customer['name'] : '',
					'currency'             => sadanalytics_normalize_currency( isset( $customer['currency'] ) ? $customer['currency'] : null, '' ),
					'metadata'             => isset( $customer['metadata'] ) ? $customer['metadata'] : null,
					'created_at'           => $now,
					'updated_at'           => $now,
				);
			}
			if ( empty( $rows ) ) {
				continue;
			}
			$result = SadAnalytics_DB_Helper::bulk_upsert( $rows, $table, array( 'provider_id', 'provider_customer_id' ) );
			if ( is_wp_error( $result ) ) {
				sadanalytics_debug_log( sprintf( 'bulk upsert failed for sadanalytics_customers (%d rows): %s', count( $rows ), $result->get_error_message() ) );
			}
		}
		return count( $customers );
	}

	/**
	 * Harvest customers from a batch of normalized records and upsert them. Used by
	 * the subscription + payment sync to backfill customers that predate the
	 * customer-sync window (otherwise their records orphan with customer_id = 0).
	 *
	 * @since 1.2.0
	 * @since 1.2.19 Returns the number of distinct customers extracted from
	 *               $records (upsert_batch()'s record count), not affected-rows.
	 * @param int                            $provider_id Provider row id.
	 * @param array<int,array<string,mixed>> $records     Normalized subscription/payment records.
	 * @return int Number of distinct customers extracted and processed.
	 */
	public static function upsert_from_records( int $provider_id, array $records ): int {
		$customers = self::extract_customers( $records );
		if ( empty( $customers ) ) {
			return 0;
		}
		return self::upsert_batch( $provider_id, $customers, sadanalytics_now_utc() );
	}
}
