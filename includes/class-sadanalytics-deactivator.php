<?php
/**
 * Plugin deactivation handler.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class SadAnalytics_Deactivator
 *
 * Handles plugin deactivation tasks.
 * Note: Data is retained on deactivation. Use uninstall.php for complete cleanup.
 */
class SadAnalytics_Deactivator {

    /**
     * Run deactivation tasks.
     *
     * @since 1.0.0
     * @return void
     */
    public static function deactivate() {
        // Cancel any pending or running Action Scheduler jobs in the sadanalytics-sync group.
        self::cancel_action_scheduler_jobs();

        // Clear scheduled cron events.
        self::clear_scheduled_events();

        // Clear any transients.
        self::clear_transients();
    }

    /**
     * Cancel all pending Action Scheduler actions in the sadanalytics-sync group.
     *
     * @since 1.0.0
     * @return void
     */
    private static function cancel_action_scheduler_jobs() {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( '', array(), SadAnalytics_Batch_Processor::AS_GROUP );
        }
    }

    /**
     * Clear all scheduled cron events.
     *
     * @since 1.0.0
     * @return void
     */
    private static function clear_scheduled_events() {
        // Hooks actually scheduled by the current codebase. Phase 16/18/19 will
        // add more — extend this list when each lands.
        $cron_hooks = array(
            SadAnalytics_Core::CRON_DAILY_SYNC,
            SadAnalytics_Core::CRON_MONTHLY_SYNC,
            SadAnalytics_Email_Digest::CRON_HOOK,
            SadAnalytics_Email_Digest::RETRY_CRON_HOOK,
            SadAnalytics_Sync_Reconciler::TICK_HOOK,
            SadAnalytics_Recalc::RECALC_ALL_CRON_HOOK,
        );

        foreach ( $cron_hooks as $hook ) {
            wp_clear_scheduled_hook( $hook );
        }
    }

    /**
     * Clear plugin transients.
     *
     * @since 1.0.0
     * @return void
     */
    private static function clear_transients() {
        global $wpdb;

        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                $wpdb->esc_like( '_transient_sadanalytics_' ) . '%',
                $wpdb->esc_like( '_transient_timeout_sadanalytics_' ) . '%'
            )
        );

        // Release the advance-lock so a re-activation cannot be stuck behind a
        // stale mutex from a sync that was mid-page when deactivation fired.
        delete_transient( SadAnalytics_Sync_Reconciler::LOCK_KEY );

        // Targeted invalidation only. wp_cache_flush() wipes site-wide object
        // cache (sessions, post cache, user cache) on persistent backends like
        // Redis/Memcached — unacceptable side effect from a plugin deactivation.
        wp_cache_delete( SadAnalytics_Core::CACHE_KEY_IS_CONFIGURED, SadAnalytics_Core::CACHE_GROUP );
    }
}
