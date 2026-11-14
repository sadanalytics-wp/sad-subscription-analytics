<?php
/**
 * Invoice model — bulk upsert.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Model_Invoice
 *
 * Handles bulk upsert of wp_sadanalytics_invoices.
 *
 * payment_recovered is set when attempt_count > 1 and status = 'paid' (a previously
 * failed invoice was ultimately recovered). customer_id and subscription_id FKs are
 * resolved via batch SELECT queries.
 *
 * @since 1.0.0
 */
class SadAnalytics_Model_Invoice {

	/**
	 * Upsert a batch of normalized invoice records.
	 *
	 * Internally chunked at SadAnalytics_DB_Helper::UPSERT_CHUNK_SIZE records: the
	 * customer/subscription id-map lookups and the bulk upsert both run once
	 * per chunk rather than once for the whole batch, bounding both the
	 * fetch_id_map() IN-list and the multi-row INSERT against
	 * max_allowed_packet. Result is identical to an unchunked run.
	 *
	 * @since 1.0.0
	 * @param int   $provider_id DB row ID from wp_sadanalytics_providers.
	 * @param array $records     Normalized invoice arrays from the provider.
	 * @return int Number of records processed.
	 */
	public function upsert_batch( int $provider_id, array $records ): int {
		if ( empty( $records ) ) {
			return 0;
		}

		$now   = sadanalytics_now_utc();
		$table = SadAnalytics_DB_Helper::table( 'invoices' );

		foreach ( array_chunk( $records, SadAnalytics_DB_Helper::UPSERT_CHUNK_SIZE ) as $chunk ) {
			// No pre-SELECT on provider_invoice_id: the bulk ON DUPLICATE KEY UPDATE
			// below resolves new-vs-existing via UNIQUE KEY uk_invoice. The customer +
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
				$piid            = $record['provider_invoice_id'];
				$customer_id     = isset( $customer_id_map[ $record['provider_customer_id'] ?? '' ] ) ? $customer_id_map[ $record['provider_customer_id'] ] : 0;
				$subscription_id = isset( $sub_id_map[ $record['provider_subscription_id'] ?? '' ] ) ? $sub_id_map[ $record['provider_subscription_id'] ] : null;
				$billing_reason  = isset( $record['billing_reason'] ) ? $record['billing_reason'] : '';

				// Derive payment_recovered from attempt_count + status. Ignoring whatever
				// the provider sends here is intentional — keeps the rule consistent across
				// providers and prevents inconsistencies like payment_recovered=1 on an
				// unpaid invoice.
				$attempt_count = (int) ( isset( $record['attempt_count'] ) ? $record['attempt_count'] : 0 );
				$status        = (string) $record['status'];
				$row = array(
					'provider_id'         => $provider_id,
					'customer_id'         => $customer_id,
					'subscription_id'     => $subscription_id,
					'provider_invoice_id' => $piid,
					'amount_due'          => (int) $record['amount_due'],
					'amount_paid'         => (int) ( isset( $record['amount_paid'] ) ? $record['amount_paid'] : 0 ),
					'currency'            => sadanalytics_normalize_currency( isset( $record['currency'] ) ? $record['currency'] : null ),
					'status'              => $status,
					'billing_reason'      => $billing_reason ?: null,
					'attempt_count'       => $attempt_count,
					'payment_recovered'   => ( $attempt_count > 1 && 'paid' === $status ) ? 1 : 0,
					'invoice_date'        => $record['invoice_date'],
					'metadata'            => sadanalytics_encode_metadata( isset( $record['metadata'] ) ? $record['metadata'] : null ),
					'updated_at'          => $now,
					'created_at'          => $now,
				);

				$rows[] = $row;
			}

			// Single bulk upsert per chunk (matched on uk_invoice): new rows
			// insert, existing rows update every provider-owned column;
			// created_at is preserved.
			$result = SadAnalytics_DB_Helper::bulk_upsert( $rows, $table, array( 'provider_id', 'provider_invoice_id' ) );
			if ( is_wp_error( $result ) ) {
				sadanalytics_debug_log( sprintf( 'bulk upsert failed for sadanalytics_invoices (%d rows): %s', count( $rows ), $result->get_error_message() ) );
			}
		}

		return count( $records );
	}
}
