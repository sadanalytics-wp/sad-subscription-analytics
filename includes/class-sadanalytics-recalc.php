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
 * Generic per-provider deferred-recalc engine, extracted from SadAnalytics_Manual_Entry
 * (Milestone 3, task 1 of 5). SadAnalytics_Manual_Entry is dual-purpose: manual-entry
 * CRUD (moving to the SadAnalytics Pro add-on later) plus this recalc engine, which core
 * depends on unconditionally at boot (SadAnalytics_Core::init_hooks() registers
 * self::RECALC_HOOK) and from non-manual features (SadAnalytics_Metrics_Calculator's
 * detected-subscription write-backs, SadAnalytics_Ajax_Handler's exempt-accounts purge).
 * Extracting the engine into its own staying core class lets SadAnalytics_Manual_Entry
 * move to the add-on without fataling core.
 *
 * @since 1.3.0 Extracted from SadAnalytics_Manual_Entry.
 */
class SadAnalytics_Recalc {

	/**
	 * One-off async recalc hook (Action Scheduler).
	 *
	 * @since 1.1.0 As SadAnalytics_Manual_Entry::RECALC_HOOK.
	 * @since 1.3.0 Moved to SadAnalytics_Recalc. The string value is retained EXACTLY --
	 *              in-flight Action Scheduler jobs on production installs are
	 *              keyed on it, and renaming would orphan them -- even though
	 *              the engine is now generic rather than manual-entry-specific.
	 */
	const RECALC_HOOK = 'sadanalytics_manual_recalc';

	/**
	 * Schedule a provider's metrics/cohort recalc (async via Action Scheduler,
	 * or synchronously when AS is unavailable). Originally written for the
	 * manual provider (shared by SadAnalytics_Manual_Entry::after_mutation() and the CSV
	 * importer, which fires its own completion hook + ONE recalc per batch);
	 * since 1.2.14 it is also the shared deferred-recalc entrypoint for any
	 * provider whose pattern detector write-back fires
	 * sadanalytics_subscription_source_changed / _deleted (see
	 * SadAnalytics_Metrics_Calculator::on_source_changed() / on_subscription_deleted()).
	 *
	 * @since 1.1.0 As SadAnalytics_Manual_Entry::enqueue_recalc().
	 * @since 1.3.0 Extracted to SadAnalytics_Recalc (verbatim).
	 * @param int $provider_id Provider ID (manual, or the source provider of a
	 *                         detected-subscription write-back).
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
	 * Recompute metrics + cohorts for a provider (the manual provider, or any
	 * provider whose deferred recalc was enqueued via enqueue_recalc() above,
	 * since 1.2.14). Cohorts are invoked explicitly via
	 * SadAnalytics_Cohort_Calculator::on_metrics_calculated() right after the metrics
	 * pass (the auto-listener was removed in the async post-sync migration).
	 * Also republishes the stored combined dashboard values (B1.1) so the
	 * mutation refreshes the cross-provider figures the dashboard reads.
	 *
	 * @since 1.1.0 As SadAnalytics_Manual_Entry::recalc().
	 * @since 1.3.0 Extracted to SadAnalytics_Recalc (verbatim).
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
