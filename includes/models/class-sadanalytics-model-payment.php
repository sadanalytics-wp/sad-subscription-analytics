<?php
/**
 * Payment model — bulk upsert.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Model_Payment
 *
 * Handles bulk upsert of wp_sadanalytics_payments.
 *
 * Resolves the local customer_id and subscription_id FKs from their provider
 * counterparts in two batch SELECT queries rather than one query per record.
 *
 * @since 1.0.0
 */
class SadAnalytics_Model_Payment {

	/**
	 * On re-save, keep a payment's existing subscription link when the provider
	 * reports none, instead of overwriting it with NULL.
	 *
	 * SadAnalytics links payments the provider never tied to a subscription: the pattern
	 * detector links recurring one-off charges to the subscription it synthesises
	 * (and identifies that subscription by those links), and the trial linker
	 * links a trial fee. Overwriting the link on every re-save unlinked them, so
	 * each sync that re-saved them (a full sync: every payment in the
	 * historical-sync window, SadAnalytics_Sync_Settings::DEFAULT_HISTORICAL_MONTHS by
	 * default; the daily incremental: at least its look-back,
	 * SadAnalytics_Sync_Manager::LOOKBACK_DAYS) re-created the detected subscriptions
	 * involved, under a new label with a fresh created event
	 * (tests/integration/test-detected-resync-identity-db.php).
	 * The rule keys on the RESOLVED subscription id: a link to a subscription SadAnalytics
	 * holds replaces the stored one; a provider subscription SadAnalytics does not store
	 * (the Stripe provider skips incomplete ones) resolves to NULL and keeps the
	 * old link, as a trial-linker match does. A link SadAnalytics removes on purpose (mark
	 * as one-time, a superseded chain) stays removed, because NULL keeps NULL.
	 * MySQL applies these in column order, but each reads VALUES() and the row's
	 * own value, so the order does not matter.
	 *
	 * @since 1.3.0
	 * @var array<string,string> Column => trusted SQL for SadAnalytics_DB_Helper::bulk_upsert().
	 */
	const KEEP_LINK_ON_RESAVE = array(
		'subscription_id'         => 'COALESCE(VALUES(`subscription_id`), `subscription_id`)',
		'is_subscription_payment' => 'IF(VALUES(`subscription_id`) IS NULL, `is_subscription_payment`, VALUES(`is_subscription_payment`))',
	);

	/**
	 * Upsert a batch of normalized payment records.
	 *
	 * Internally chunked at SadAnalytics_DB_Helper::UPSERT_CHUNK_SIZE records: the
	 * customer/subscription id-map lookups and the bulk upsert both run once
	 * per chunk rather than once for the whole batch, bounding both the
	 * fetch_id_map() IN-list and the multi-row INSERT against
	 * max_allowed_packet. Result is identical to an unchunked run.
	 *
	 * @since 1.0.0
	 * @param int   $provider_id DB row ID from wp_sadanalytics_providers.
	 * @param array $records     Normalized payment arrays from the provider.
	 * @return int Number of records processed.
	 */
	public function upsert_batch( int $provider_id, array $records ): int {
		if ( empty( $records ) ) {
			return 0;
		}

		$now   = sadanalytics_now_utc();
		$table = SadAnalytics_DB_Helper::table( 'payments' );

		foreach ( array_chunk( $records, SadAnalytics_DB_Helper::UPSERT_CHUNK_SIZE ) as $chunk ) {
			// No pre-SELECT on provider_payment_id: the bulk ON DUPLICATE KEY UPDATE
			// below resolves new-vs-existing via UNIQUE KEY uk_payment. The customer +
			// subscription maps are still needed to resolve foreign keys.
			$customer_id_map = SadAnalytics_DB_Helper::fetch_id_map(
				SadAnalytics_DB_Helper::table( 'customers' ),
				'provider_customer_id',
				$provider_id,
				sadanalytics_extract_unique( $chunk, 'provider_customer_id' )
			);
			$sub_id_map = SadAnalytics_DB_Helper::fetch_id_map(
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				'provider_subscription_id',
				$provider_id,
				sadanalytics_extract_unique( $chunk, 'provider_subscription_id' )
			);

			$rows = array();

			foreach ( $chunk as $record ) {
				$ppid        = $record['provider_payment_id'];
				$customer_id = isset( $customer_id_map[ $record['provider_customer_id'] ?? '' ] ) ? $customer_id_map[ $record['provider_customer_id'] ] : 0;
				$sub_id      = isset( $sub_id_map[ $record['provider_subscription_id'] ?? '' ] ) ? $sub_id_map[ $record['provider_subscription_id'] ] : null;

				// Single source of truth: refunded_amount drives is_refunded.
				// Decouples the flag from any provider that may send the two values
				// inconsistently (e.g. is_refunded=true with refunded_amount=null).
				$refunded_amount = isset( $record['refunded_amount'] ) ? (int) $record['refunded_amount'] : 0;
				$is_refunded     = $refunded_amount > 0;

				$row = array(
					'provider_id'             => $provider_id,
					'customer_id'             => $customer_id,
					'subscription_id'         => $sub_id,
					'provider_payment_id'     => $ppid,
					'amount'                  => (int) $record['amount'],
					'currency'                => sadanalytics_normalize_currency( isset( $record['currency'] ) ? $record['currency'] : null ),
					'status'                  => $record['status'],
					'is_subscription_payment' => (int) ( isset( $record['is_subscription_payment'] ) ? $record['is_subscription_payment'] : 0 ),
					'is_refunded'             => $is_refunded ? 1 : 0,
					'refunded_amount'         => $is_refunded ? $refunded_amount : null,
					'payment_date'            => isset( $record['payment_date'] ) ? $record['payment_date'] : null,
					'product_label'           => ( isset( $record['product_label'] ) && is_string( $record['product_label'] ) && '' !== $record['product_label'] )
						? $record['product_label']
						: null,
					'payment_method'          => ( isset( $record['payment_method'] ) && is_string( $record['payment_method'] ) && '' !== $record['payment_method'] )
						? substr( $record['payment_method'], 0, 30 )
						: null,
					'metadata'                => sadanalytics_encode_metadata( isset( $record['metadata'] ) ? $record['metadata'] : null ),
					'synced_at'               => $now,
					'updated_at'              => $now,
					'created_at'              => $now,
				);

				$rows[] = $row;
			}

			// Single bulk upsert per chunk (matched on uk_payment): new rows
			// insert, existing rows update every provider-owned column, except
			// that a link the provider does not report is kept (see
			// KEEP_LINK_ON_RESAVE); created_at is preserved.
			$result = SadAnalytics_DB_Helper::bulk_upsert( $rows, $table, array( 'provider_id', 'provider_payment_id' ), self::KEEP_LINK_ON_RESAVE );
			if ( is_wp_error( $result ) ) {
				sadanalytics_debug_log( sprintf( 'bulk upsert failed for sadanalytics_payments (%d rows): %s', count( $rows ), $result->get_error_message() ) );
			}
		}

		return count( $records );
	}
}
