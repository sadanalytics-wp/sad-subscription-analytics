<?php
/**
 * Deferred per-provider metrics/cohort recalculation engine.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Recalc
 *
 * Generic per-provider deferred-recalc engine. Any code that writes a
 * provider's rows outside a sync can enqueue it. SadAnalytics_Core::init_hooks()
 * registers self::RECALC_HOOK and self::RECALC_ALL_CRON_HOOK at boot;
 * SadAnalytics_Metrics_Calculator's detected-subscription write-backs and
 * SadAnalytics_Ajax_Handler's settings save enqueue it, and the activator's DB 1.20
 * step does through the WP-Cron event.
 *
 * @since 1.3.0
 */
class SadAnalytics_Recalc {

	/**
	 * One-off async recalc hook (Action Scheduler).
	 *
	 * The string value must stay exactly as it is, although it says "manual"
	 * and the engine is generic: Action Scheduler jobs already queued on
	 * existing installs are keyed on it, and a new value would orphan them.
	 *
	 * @since 1.3.0
	 */
	const RECALC_HOOK = 'sadanalytics_manual_recalc';

	/**
	 * One-off WP-Cron hook that runs enqueue_active_providers().
	 *
	 * For code that runs where Action Scheduler may not be ready, as in a database
	 * upgrade: WP-Cron can be scheduled at any point of a request.
	 *
	 * @since 1.3.5
	 */
	const RECALC_ALL_CRON_HOOK = 'sadanalytics_recalc_all';

	/**
	 * Schedule a provider's metrics/cohort recalc (async via Action Scheduler,
	 * or synchronously when AS is unavailable). Any code that writes a
	 * provider's rows outside a sync can call it. It is also the deferred-recalc
	 * entrypoint for any provider whose pattern detector write-back fires
	 * sadanalytics_subscription_source_changed / _deleted (see
	 * SadAnalytics_Metrics_Calculator::on_source_changed() / on_subscription_deleted()).
	 *
	 * @since 1.3.0
	 * @param int $provider_id Provider ID (a provider whose figures need recomputing,
	 *                         or the source provider of a detected-subscription
	 *                         write-back).
	 * @return void
	 */
	public static function enqueue_recalc( $provider_id ) {
		$provider_id = (int) $provider_id;
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::RECALC_HOOK, array( $provider_id ), SadAnalytics_Batch_Processor::AS_GROUP );
		} else {
			self::recalc( $provider_id );
		}
	}

	/**
	 * Schedule a recalc for every active provider, closed months of the comparison
	 * series included: whatever calls this has moved every figure. Also the callback of
	 * self::RECALC_ALL_CRON_HOOK.
	 *
	 * @since 1.3.5
	 * @return void
	 */
	public static function enqueue_active_providers(): void {
		$manager = sadanalytics()->provider_manager;
		foreach ( $manager ? $manager->get_active_provider_ids() : array() as $provider_id ) {
			SadAnalytics_Comparable_History::require_full_rebuild( $provider_id );
			self::enqueue_recalc( $provider_id );
		}
	}

	/**
	 * Recompute metrics + cohorts for a provider. RECALC_HOOK runs it, or
	 * enqueue_recalc() calls it inline when Action Scheduler is unavailable.
	 * Cohorts are invoked explicitly via
	 * SadAnalytics_Cohort_Calculator::on_metrics_calculated() right after the metrics
	 * pass (the auto-listener was removed in the async post-sync migration).
	 * Also runs the comparison series' stage and republishes the stored combined
	 * dashboard values. That stage rebuilds the current month only, unless its daily
	 * rebuild of every month is due (require_full_rebuild() makes it due).
	 *
	 * @since 1.3.0
	 * @since 1.3.5 Runs the comparison series' stage too, which waited for the next sync,
	 *              and loads the history inputs once for both passes that read them.
	 * @param int $provider_id Provider ID.
	 * @return void
	 */
	public static function recalc( $provider_id ) {
		$provider_id = (int) $provider_id;
		if ( $provider_id <= 0 ) {
			return;
		}
		( new SadAnalytics_User_Matcher() )->match_all( $provider_id );
		$inputs = SadAnalytics_Metrics_Calculator::load_history_inputs( $provider_id );
		( new SadAnalytics_Metrics_Calculator() )->calculate_all( $provider_id, $inputs );
		SadAnalytics_Cohort_Calculator::on_metrics_calculated( $provider_id );
		SadAnalytics_Comparable_History::run_stage( $provider_id, $inputs );
		SadAnalytics_Metrics_Calculator::publish_combined_dashboard_metrics( sadanalytics_get_majority_currency() );
		SadAnalytics_Report_Cache::bump_version();
	}
}
