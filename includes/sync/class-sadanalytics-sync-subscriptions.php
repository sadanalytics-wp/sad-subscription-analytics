<?php
/**
 * Subscription sync batch processor.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Sync_Subscriptions
 *
 * Fetches subscriptions from the active provider and upserts them into
 * wp_sadanalytics_subscriptions. Detects status and plan changes via SadAnalytics_Subscription,
 * writing events to wp_sadanalytics_subscription_events.
 *
 * Subscriptions are fetched without a created_after filter — active subscribers
 * may predate the historical limit and must not be excluded from MRR calculations.
 *
 * on_complete() chains to SadAnalytics_Sync_Payments instead of marking the job done.
 *
 * @since 1.0.0
 */
class SadAnalytics_Sync_Subscriptions extends SadAnalytics_Batch_Processor {

	/**
	 * Action Scheduler hook name for this batch step.
	 */
	const HOOK = 'sadanalytics_sync_subscriptions_batch';

	/**
	 * Step label written to wp_sadanalytics_sync_jobs.current_step.
	 */
	const STEP = 'subscriptions';

	/**
	 * Model for upsert and event detection.
	 *
	 * @var SadAnalytics_Model_Subscription
	 */
	private $model;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->model = new SadAnalytics_Model_Subscription();
	}

	/**
	 * @since 1.0.0
	 * @return string
	 */
	protected function get_action_hook(): string {
		return self::HOOK;
	}

	/**
	 * Fetch one page of subscriptions and upsert via SadAnalytics_Subscription model.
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

		// No created_after — subscriptions are always fetched in full.
		$api_result = $provider->fetch_subscriptions(
			array(
				'cursor' => $params['cursor'] ?? null,
				'limit'  => $this->get_batch_size(),
			)
		);

		if ( is_wp_error( $api_result ) ) {
			throw SadAnalytics_Sync_Exception::from_wp_error( $api_result ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed raw: a job row stores it sanitize_text_field()ed, the error store scrub()s it, and the Diagnostics tab esc_html()s it.
		}

		// Backfill customers from the page's expanded customer objects (and strip the
		// transient `customer` key) BEFORE upserting subscriptions, so customer_id
		// resolves instead of orphaning to 0.
		$this->backfill_customers( (int) $params['provider_id'], $api_result['data'] );

		$now         = sadanalytics_now_utc();
		$count       = 0;
		$batch       = array();
		$last_cursor = $params['cursor'] ?? null;

		foreach ( $api_result['data'] as $subscription ) {
			// Append BEFORE the guard so $last_cursor advances even if we bail.
			// Otherwise the guard returns the previous page's cursor and Stripe
			// re-fetches the same page next AS action — infinite loop on slow hosts.
			$batch[]     = $subscription;
			$last_cursor = $subscription['provider_subscription_id'] ?? $last_cursor;

			if ( ! $this->is_time_safe() || ! $this->is_memory_safe() ) {
				if ( ! empty( $batch ) ) {
					$count += $this->model->upsert_batch( (int) $params['provider_id'], $batch, $now );
				}
				return array(
					'cursor'   => $last_cursor,
					'has_more' => true,
					'count'    => $count,
				);
			}
		}

		if ( ! empty( $batch ) ) {
			$count += $this->model->upsert_batch( (int) $params['provider_id'], $batch, $now );
		}

		return array(
			'cursor'   => $api_result['cursor'],
			'has_more' => $api_result['has_more'],
			'count'    => $count,
		);
	}

	/**
	 * Chain to the payments batch step when all subscription pages are done.
	 *
	 * {@inheritdoc}
	 *
	 * @since 1.0.0
	 */
	protected function on_complete( int $job_id, array $params ): void {
		SadAnalytics_Sync_Job::increment_completed_step( $job_id );
		/**
		 * Fires when a batch step completes all its pages.
		 *
		 * @since 1.0.0
		 * @since 1.2.33 Payload reshaped from ( int, string ) to an assoc array;
		 *                the step key is named `step`, not `step_name`.
		 * @param array $payload {
		 *     @type int    $job_id Sync job ID.
		 *     @type string $step   Step label (e.g. 'subscriptions').
		 * }
		 */
		do_action( 'sadanalytics_batch_completed', array(
			'job_id' => $job_id,
			'step'   => self::STEP,
		) );
		$this->chain_to( SadAnalytics_Sync_Payments::HOOK, $job_id, $params );
	}

}
