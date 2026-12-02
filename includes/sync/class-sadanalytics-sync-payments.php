<?php
/**
 * Payment sync batch processor.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Sync_Payments
 *
 * Fetches charges from the active provider and upserts them into
 * wp_sadanalytics_payments. Resolves customer and subscription FKs via SadAnalytics_Payment.
 *
 * on_complete() chains to SadAnalytics_Sync_Invoices instead of marking the job done.
 *
 * @since 1.0.0
 */
class SadAnalytics_Sync_Payments extends SadAnalytics_Batch_Processor {

	/**
	 * Action Scheduler hook name for this batch step.
	 */
	const HOOK = 'sadanalytics_sync_payments_batch';

	/**
	 * Step label written to wp_sadanalytics_sync_jobs.current_step.
	 */
	const STEP = 'payments';

	/**
	 * @var SadAnalytics_Model_Payment
	 */
	private $model;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->model = new SadAnalytics_Model_Payment();
	}

	/**
	 * @since 1.0.0
	 * @return string
	 */
	protected function get_action_hook(): string {
		return self::HOOK;
	}

	/**
	 * Fetch one page of payments and upsert via SadAnalytics_Payment model.
	 *
	 * {@inheritdoc}
	 *
	 * @since 1.0.0
	 */
	protected function process_batch( array $params ): array {
		SadAnalytics_Sync_Job::set_current_step( (int) $params['job_id'], self::STEP );

		$provider = $this->resolve_provider( (int) $params['provider_id'] );

		if ( ! $provider ) {
			throw new \RuntimeException(
				sprintf( 'Provider not found for provider_id %d', (int) $params['provider_id'] )
			);
		}

		$api_result = $provider->fetch_payments(
			array(
				'cursor'        => $params['cursor'] ?? null,
				'limit'         => $this->get_batch_size(),
				'created_after' => SadAnalytics_Sync_Manager::effective_created_after(
					(int) ( $params['created_after'] ?? 0 ),
					'charges',
					// In-flight AS actions queued before this deploy lack 'type'; default to full (the wider, safe window). Do not "simplify" this default away.
					(string) ( $params['type'] ?? SadAnalytics_Sync_Job::TYPE_FULL ),
					time()
				),
			)
		);

		if ( is_wp_error( $api_result ) ) {
			throw SadAnalytics_Sync_Exception::from_wp_error( $api_result ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed raw: a job row stores it sanitize_text_field()ed, the error store scrub()s it, and the Diagnostics tab esc_html()s it.
		}

		// Backfill customers from the page's expanded customer objects (and strip the
		// transient `customer` key) BEFORE upserting payments, so customer_id resolves
		// instead of orphaning to 0.
		$this->backfill_customers( (int) $params['provider_id'], $api_result['data'] );

		$count       = 0;
		$batch       = array();
		$last_cursor = $params['cursor'] ?? null;

		foreach ( $api_result['data'] as $payment ) {
			// Phase 11c: extract product_label for one-off charges only.
			// Subscription payments use plan_id / plan_name for grouping; product_label stays NULL.
			$payment['product_label'] = empty( $payment['is_subscription_payment'] )
				? $provider->extract_product_label( $payment )
				: null;

			// Drop transient fields after extraction — they're not persisted by the model.
			// Explicit cleanup avoids carrying large provider metadata blobs through $batch.
			// (`customer` was already stripped by backfill_customers() above.)
			// `level_name` is a transient field a provider's reader can set in
			// place of `description`; written literally, like its two neighbours,
			// so this generic layer names no provider.
			unset( $payment['description'], $payment['provider_metadata'], $payment['level_name'] );

			// Append + advance cursor BEFORE the guard so re-entry resumes at the next item,
			// not the same item that triggered the bail.
			$batch[]     = $payment;
			$last_cursor = $payment['provider_payment_id'] ?? $last_cursor;

			if ( ! $this->is_time_safe() || ! $this->is_memory_safe() ) {
				if ( ! empty( $batch ) ) {
					$count += $this->model->upsert_batch( (int) $params['provider_id'], $batch );
				}
				return array(
					'cursor'   => $last_cursor,
					'has_more' => true,
					'count'    => $count,
				);
			}
		}

		if ( ! empty( $batch ) ) {
			$count += $this->model->upsert_batch( (int) $params['provider_id'], $batch );
		}

		return array(
			'cursor'   => $api_result['cursor'],
			'has_more' => $api_result['has_more'],
			'count'    => $count,
		);
	}

	/**
	 * Chain to the invoices batch step when all payment pages are done.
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
		$this->chain_to( SadAnalytics_Sync_Invoices::HOOK, $job_id, $params );
	}

}
