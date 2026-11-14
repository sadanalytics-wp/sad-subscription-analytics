<?php
/**
 * Customer sync batch processor.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Sync_Customers
 *
 * Fetches customers from the active provider and upserts them into
 * wp_sadanalytics_customers. Extends SadAnalytics_Batch_Processor for cursor, retry,
 * and time/memory guard handling.
 *
 * @since 1.0.0
 */
class SadAnalytics_Sync_Customers extends SadAnalytics_Batch_Processor {

	/**
	 * Action Scheduler hook name for this batch step.
	 */
	const HOOK = 'sadanalytics_sync_customers_batch';

	/**
	 * Step label written to wp_sadanalytics_sync_jobs.current_step.
	 */
	const STEP = 'customers';

	/**
	 * @since 1.0.0
	 * @return string
	 */
	protected function get_action_hook(): string {
		return self::HOOK;
	}

	/**
	 * Fetch one page of customers and upsert into wp_sadanalytics_customers.
	 *
	 * {@inheritdoc}
	 *
	 * @since 1.0.0
	 */
	protected function process_batch( array $params ): array {
		$job_id      = (int) $params['job_id'];
		$provider_id = (int) $params['provider_id'];

		SadAnalytics_Sync_Job::set_current_step( $job_id, self::STEP );

		$provider = $this->resolve_provider( $provider_id );
		if ( ! $provider ) {
			throw new \RuntimeException( sprintf( 'Provider not found for provider_id %d', (int) $provider_id ) );
		}

		$api_result = $provider->fetch_customers( array(
			'cursor'        => isset( $params['cursor'] ) ? $params['cursor'] : null,
			'limit'         => $this->get_batch_size(),
			'created_after' => SadAnalytics_Sync_Manager::effective_created_after(
				(int) ( isset( $params['created_after'] ) ? $params['created_after'] : 0 ),
				'customers',
				// In-flight AS actions queued before this deploy lack 'type'; default to full (the wider, safe window). Do not "simplify" this default away.
				(string) ( isset( $params['type'] ) ? $params['type'] : SadAnalytics_Sync_Job::TYPE_FULL ),
				time()
			),
		) );

		if ( is_wp_error( $api_result ) ) {
			throw SadAnalytics_Sync_Exception::from_wp_error( $api_result ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed raw: a job row stores it sanitize_text_field()ed, the error store scrub()s it, and the Diagnostics tab esc_html()s it.
		}

		$now         = sadanalytics_now_utc();
		$batch       = array();
		$last_cursor = isset( $params['cursor'] ) ? $params['cursor'] : null;

		foreach ( $api_result['data'] as $customer ) {
			$batch[]     = $customer;
			$last_cursor = isset( $customer['provider_customer_id'] ) ? $customer['provider_customer_id'] : '';

			if ( ! $this->is_time_safe() || ! $this->is_memory_safe() ) {
				$this->upsert_customers( $provider_id, $batch, $now );
				return array(
					'cursor'   => $last_cursor,
					'has_more' => true,
					'count'    => count( $batch ),
				);
			}
		}

		$this->upsert_customers( $provider_id, $batch, $now );

		return array(
			'cursor'   => $api_result['cursor'],
			'has_more' => $api_result['has_more'],
			'count'    => count( $batch ),
		);
	}

	/**
	 * Chain to the subscriptions batch step when all customer pages are done.
	 *
	 * {@inheritdoc}
	 *
	 * @since 1.0.0
	 */
	protected function on_complete( int $job_id, array $params ): void {
		SadAnalytics_Sync_Job::increment_completed_step( $job_id );
		/** @see SadAnalytics_Sync_Subscriptions::on_complete() for hook documentation. */
		do_action( 'sadanalytics_batch_completed', array(
			'job_id' => $job_id,
			'step'   => self::STEP,
		) );
		$this->chain_to( SadAnalytics_Sync_Subscriptions::HOOK, $job_id, $params );
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Upsert a batch of customer records.
	 *
	 * @since 1.0.0
	 * @param int    $provider_id
	 * @param array  $customers   Normalized customer arrays.
	 * @param string $now         UTC datetime string.
	 * @return void
	 */
	private function upsert_customers( int $provider_id, array $customers, string $now ): void {
		// Single source of the customer upsert (matched on uk_customer; preserves
		// wp_user_id / user_match_source). Shared with the subscription + payment
		// backfill via SadAnalytics_Model_Customer::upsert_from_records().
		SadAnalytics_Model_Customer::upsert_batch( $provider_id, $customers, $now );
	}
}
