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
 * registers self::RECALC_HOOK at boot; SadAnalytics_Metrics_Calculator's
 * detected-subscription write-backs and SadAnalytics_Ajax_Handler's settings
 * save enqueue it.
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
	 * Recompute metrics + cohorts for a provider. RECALC_HOOK runs it, or
	 * enqueue_recalc() calls it inline when Action Scheduler is unavailable.
	 * Cohorts are invoked explicitly via
	 * SadAnalytics_Cohort_Calculator::on_metrics_calculated() right after the metrics
	 * pass (the auto-listener was removed in the async post-sync migration).
	 * Also republishes the stored combined dashboard values, so a recalc
	 * refreshes the cross-provider figures the dashboard reads.
	 *
	 * @since 1.3.0
	 * @param int $provider_id Provider ID.
	 * @return void
	 */
	public static function recalc( $provider_id ) {
		$provider_id = (int) $provider_id;
		if ( $provider_id <= 0 ) {
			return;
		}
		( new SadAnalytics_User_Matcher() )->match_all( $provider_id );
		( new SadAnalytics_Metrics_Calculator() )->calculate_all( $provider_id );
		SadAnalytics_Cohort_Calculator::on_metrics_calculated( $provider_id );
		SadAnalytics_Metrics_Calculator::publish_combined_dashboard_metrics( sadanalytics_get_majority_currency() );
		SadAnalytics_Report_Cache::bump_version();
	}
}
