<?php
/**
 * Sync status pill — state-to-class mapping and render helper.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Sync_Pill
 *
 * Maps sync job lifecycle states to v3 CSS pill class names and renders
 * the pill HTML used by the persistent SadAnalytics header partial. CSS class names
 * were PRESERVED from Phase 8 through Phase 13 (only the color palette
 * changed); Phase 3c (@since 1.2.33) renamespaced them under sadanalytics-*.
 *
 * Used by admin/views/partials/sadanalytics-header.php to render the initial pill state
 * server-side. admin-shell.js maintains its own status-to-class map when it
 * re-renders the pill after an AJAX status fetch.
 *
 * @since 1.0.0
 */
class SadAnalytics_Sync_Pill {

	/**
	 * Map of wp_sadanalytics_sync_jobs.status → CSS pill class, used by render_pill().
	 *
	 * Must stay in step with admin-shell.js's STATE_CLASSES list, which builds
	 * its class as 'sadanalytics-is-' + state from the AJAX status response. That map has
	 * always carried all six states; this one omitted STATUS_PROCESSING, so the
	 * SERVER-RENDERED initial pill fell through to CLASS_NEVER for the entire
	 * post-sync chain — which is the state SadAnalytics_Post_Sync runs every one of its
	 * stages in — until the first poll corrected it client-side.
	 *
	 * SYMPTOM STATED PRECISELY: only the CLASS was wrong, so the pill showed the
	 * grey never-synced colour and lost its pulsing dot (admin-shell.css:113 vs
	 * :116/:118). render_pill() emits the literal "Sync status" for EVERY state,
	 * so no user ever saw the words "Never synced" server-rendered — an earlier
	 * draft of this docblock said they did.
	 *
	 * The .sadanalytics-sync-pill.sadanalytics-is-processing rule already existed in
	 * assets/css/admin-shell.css; only this map was short.
	 *
	 * @since 1.0.0
	 * @since 1.2.33 Added STATUS_PROCESSING, which was missing.
	 */
	const STATE_TO_CLASS = array(
		SadAnalytics_Sync_Job::STATUS_PENDING    => 'sadanalytics-is-syncing',
		SadAnalytics_Sync_Job::STATUS_RUNNING    => 'sadanalytics-is-syncing',
		SadAnalytics_Sync_Job::STATUS_PROCESSING => 'sadanalytics-is-processing',
		SadAnalytics_Sync_Job::STATUS_COMPLETED  => 'sadanalytics-is-success',
		SadAnalytics_Sync_Job::STATUS_FAILED     => 'sadanalytics-is-failed',
		SadAnalytics_Sync_Job::STATUS_CANCELLED  => 'sadanalytics-is-cancelled',
	);

	/**
	 * CSS class used when no job exists or the status is unknown.
	 *
	 * @since 1.0.0
	 */
	const CLASS_NEVER = 'sadanalytics-is-never';

	/**
	 * Render the sync pill HTML for the persistent header partial.
	 *
	 * @since 1.0.0
	 * @param array|null $job_row Row from wp_sadanalytics_sync_jobs (assoc array), or null for never-synced.
	 * @return string HTML.
	 */
	public static function render_pill( $job_row = null ) {
		$class = self::CLASS_NEVER;
		$state = 'never';

		if ( is_array( $job_row ) && ! empty( $job_row['status'] ) ) {
			$state = (string) $job_row['status'];
			if ( isset( self::STATE_TO_CLASS[ $state ] ) ) {
				$class = self::STATE_TO_CLASS[ $state ];
			}
		}

		return sprintf(
			'<span class="sadanalytics-sync-pill %s" data-state="%s"><span class="sadanalytics-sync-pill-dot" aria-hidden="true"></span><span class="sadanalytics-sync-pill-text">%s</span></span>',
			esc_attr( $class ),
			esc_attr( $state ),
			esc_html__( 'Sync status', 'sad-subscription-analytics' )
		);
	}
}
