<?php
/**
 * Cohorts — Phase 13 M5 full template.
 *
 * Render budget: 3 DB queries (snapshot×2 + user-meta warm-up).
 * Heatmap data, cohort table, cancellation reasons all load via post-render AJAX.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_active_tab = 'cohorts';

$sadanalytics__ctx          = SadAnalytics_Admin_Pages::page_context();
$sadanalytics_is_configured = $sadanalytics__ctx['is_configured'];

$sadanalytics_snapshot            = array();
$sadanalytics_retention_90day = array();
$sadanalytics_currency            = sadanalytics_get_majority_currency();

if ( $sadanalytics_is_configured ) {
	$sadanalytics_cohorts_data    = SadAnalytics_Page_Data::cohorts( $sadanalytics_currency );
	$sadanalytics_snapshot            = $sadanalytics_cohorts_data['snapshot'];
	$sadanalytics_retention_90day = $sadanalytics_cohorts_data['sadanalytics_retention_90day'];
}
// User-meta object cache already warmed by SadAnalytics_Admin_Pages::page_context() above.

// get_combined_snapshot() returns a FLAT [ key => int|null ] map (unlike the nested
// get_snapshot() shape), so read keys directly via this local closure.
$sadanalytics_dash_v = static function ( $key, $default = null ) use ( $sadanalytics_snapshot ) {
	return ( isset( $sadanalytics_snapshot[ $key ] ) && null !== $sadanalytics_snapshot[ $key ] ) ? $sadanalytics_snapshot[ $key ] : $default;
};
?>
<div class="wrap">
	<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/sadanalytics-header.php'; ?>

	<div class="sadanalytics-cohorts">

		<header class="sadanalytics-cohorts-header">
			<div class="sadanalytics-page-caption">
				<?php
				echo esc_html( sprintf(
					/* translators: %s: today's date */
					_x( 'COHORTS · %s', 'page caption', 'sad-subscription-analytics' ),
					date_i18n( get_option( 'date_format' ) )
				) );
				?>
			</div>
			<h1 class="sadanalytics-page-title"><?php esc_html_e( 'How well are members sticking around?', 'sad-subscription-analytics' ); ?></h1>
			<p class="sadanalytics-page-sub"><?php esc_html_e( 'How long members stay after signing up, and why some leave.', 'sad-subscription-analytics' ); ?></p>
		</header>

		<?php if ( ! $sadanalytics_is_configured ) : ?>
			<div class="sadanalytics-empty-state">
				<p><?php esc_html_e( 'Connect a payment provider in Settings to populate cohort retention metrics.', 'sad-subscription-analytics' ); ?></p>
			</div>
		<?php else : ?>

			<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/cohorts/hero.php'; ?>
			<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/cohorts/heatmap.php'; ?>
			<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/cohorts/callouts.php'; ?>
			<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/cohorts/why-leaving.php'; ?>

			<footer class="sadanalytics-cohorts-footer">
				<?php
				// Reuse the sync-job row already fetched by the shell partial
				// to stay within the 3-query render budget for Cohorts.
				$sadanalytics_last_terminal_states = SadAnalytics_Sync_Job::TERMINAL_STATUSES;
				if ( $sadanalytics_header_job_row
					&& in_array( $sadanalytics_header_job_row['status'], $sadanalytics_last_terminal_states, true )
					&& ! empty( $sadanalytics_header_job_row['completed_at'] )
				) {
					// Same conversion as the Dashboard footer, through the same
					// helper -- this line carried an identical copy of the same
					// date_i18n() defect. @since 1.2.35
					echo esc_html( sprintf(
						/* translators: %s: last sync date+time */
						__( 'Cohorts update with each successful sync. Last synced %s.', 'sad-subscription-analytics' ),
						sadanalytics_format_site_datetime( $sadanalytics_header_job_row['completed_at'], sadanalytics_site_datetime_format() )
					) );
				}
				?>
			</footer>

		<?php endif; ?>

	</div><!-- .sadanalytics-cohorts -->
	</div><!-- .sadanalytics-shell (opened in sadanalytics-header.php) -->
</div><!-- .wrap -->
