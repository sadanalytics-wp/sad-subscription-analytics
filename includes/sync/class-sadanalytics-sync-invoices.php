<?php
/**
 * Invoice sync batch processor.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Sync_Invoices
 *
 * Fetches invoices from the active provider and upserts them into
 * wp_sadanalytics_invoices. Flags payment_recovered on retried-then-paid invoices.
 *
 * This is the final fetch step in the sync chain. on_complete() calls the
 * base class behaviour: transitions the job to processing and fires
 * sadanalytics_sync_fetch_completed. The SadAnalytics_Post_Sync orchestrator takes over from
 * there (detect, link, match, metrics, cohorts and history, as separate
 * Action Scheduler stages). sadanalytics_sync_completed fires later, at true
 * completion, from SadAnalytics_Post_Sync::finalize().
 *
 * @since 1.0.0
 */
class SadAnalytics_Sync_Invoices extends SadAnalytics_Batch_Processor {

	/**
	 * Action Scheduler hook name for this batch step.
	 */
	const HOOK = 'sadanalytics_sync_invoices_batch';

	/**
	 * Step label written to wp_sadanalytics_sync_jobs.current_step.
	 */
	const STEP = 'invoices';

	/**
	 * @var SadAnalytics_Model_Invoice
	 */
	private $model;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->model = new SadAnalytics_Model_Invoice();
	}

	/**
	 * @since 1.0.0
	 * @return string
	 */
	protected function get_action_hook(): string {
		return self::HOOK;
	}

	/**
	 * Fetch one page of invoices and upsert via SadAnalytics_Invoice model.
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

		$api_result = $provider->fetch_invoices(
			array(
				'cursor'        => $params['cursor'] ?? null,
				'limit'         => $this->get_batch_size(),
				'created_after' => SadAnalytics_Sync_Manager::effective_created_after(
					(int) ( $params['created_after'] ?? 0 ),
					'invoices',
					// In-flight AS actions queued before this deploy lack 'type'; default to full (the wider, safe window). Do not "simplify" this default away.
					(string) ( $params['type'] ?? SadAnalytics_Sync_Job::TYPE_FULL ),
					time()
				),
			)
		);

		if ( is_wp_error( $api_result ) ) {
			throw SadAnalytics_Sync_Exception::from_wp_error( $api_result ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed raw: a job row stores it sanitize_text_field()ed, the error store scrub()s it, and the Diagnostics tab esc_html()s it.
		}

		$count       = 0;
		$batch       = array();
		$last_cursor = $params['cursor'] ?? null;

		foreach ( $api_result['data'] as $invoice ) {
			$batch[]     = $invoice;
			$last_cursor = $invoice['provider_invoice_id'] ?? $last_cursor;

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
	 * Final step — fire sadanalytics_batch_completed then delegate to base class.
	 *
	 * Hook firing order (important for listeners):
	 *   1. `sadanalytics_batch_completed` — fires first, signals this step is done.
	 *      Listeners may inspect the job row; it is still in 'running' status here.
	 *   2. `sadanalytics_sync_fetch_completed` — fired by parent::on_complete(), which
	 *      transitions the job to 'processing'. The SadAnalytics_Post_Sync orchestrator
	 *      then runs the derived post-fetch work (detect→link→match→metrics→cohorts→history)
	 *      as a chain of Action Scheduler stages, and fires sadanalytics_sync_completed
	 *      once that chain is fully complete.
	 *
	 * {@inheritdoc}
	 *
	 * @since 1.0.0
	 */
	protected function on_complete( int $job_id, array $params ): void {
		/** @see SadAnalytics_Sync_Subscriptions::on_complete() for hook documentation. */
		do_action( 'sadanalytics_batch_completed', array(
			'job_id' => $job_id,
			'step'   => self::STEP,
		) );

		parent::on_complete( $job_id, $params );
	}

}
