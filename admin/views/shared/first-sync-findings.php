<?php
/**
 * First-sync results panel FINDINGS fragment (tracker 1A.23, spec section 13
 * acquisition surface 1).
 *
 * Rendered by SadAnalytics_Ajax_Handler::handle_get_first_sync_gaps() and injected into
 * the panel shell's [data-sadanalytics-first-sync-wrap] body by admin-dashboard.js. This
 * is where the coarse detector COUNTS are computed -- deferred here off the warm
 * dashboard render (see first-sync-panel.php) and paid inside the AJAX request,
 * within the section 9.5 AJAX budget.
 *
 * Reads SadAnalytics_Gap_Detectors::detected() -- or the list the panel shell already
 * holds, when the shell includes it -- and, for each open gap, renders one
 * generic row: the detector's label(), its count() (via number_format_i18n(),
 * omitted when the detector's count() is null) and a CTA <a> to its cta_url().
 * When no gap is open it renders a benign "nothing else to import" completion
 * note, never an empty capture -- and the panel shell includes this fragment
 * directly for that case, so the note needs no AJAX round trip.
 *
 * PROVIDER-AGNOSTIC by construction -- it echoes only the generic
 * SadAnalytics_Gap_Detector_Interface surface, so every host-plugin specific stays inside
 * its own detector and none is named here.
 *
 * Lives in admin/views/shared/ (not admin/views/partials/) for the same reason
 * as first-sync-panel.php: to stay outside SadAnalytics_Partial_Scope's characterization
 * walk so the class golden does not move.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The open gaps on this install. count() IS called below for each one (unlike
// the warm dashboard hint, which is detect()-only): the rows render only inside
// the AJAX fetch, so the coarse counts are affordable there. When the shell
// includes this fragment on the warm render it has already set the list, empty,
// so the fragment returns at the note before the per-row count() calls below;
// the AJAX handler includes it from its own scope, where the list is unset.
if ( ! isset( $sadanalytics_first_sync_gaps ) ) {
	$sadanalytics_first_sync_gaps = SadAnalytics_Gap_Detectors::detected();
}

if ( empty( $sadanalytics_first_sync_gaps ) ) :
	?>
	<p class="sadanalytics-first-sync-done"><?php esc_html_e( 'Your first sync is complete. There is nothing else to import right now.', 'sad-subscription-analytics' ); ?></p>
	<?php
	return;
endif;
?>
<p class="sadanalytics-first-sync-intro"><?php esc_html_e( 'Your first sync is complete. SadAnalytics Pro would also import and manage this activity the free core can only glimpse:', 'sad-subscription-analytics' ); ?></p>
<ul class="sadanalytics-first-sync-list">
	<?php foreach ( $sadanalytics_first_sync_gaps as $sadanalytics_first_sync_gap ) : ?>
		<li class="sadanalytics-first-sync-row">
			<span class="sadanalytics-first-sync-label">
				<?php
				echo esc_html( $sadanalytics_first_sync_gap->label() );
				$sadanalytics_first_sync_count = $sadanalytics_first_sync_gap->count();
				if ( null !== $sadanalytics_first_sync_count ) {
					echo ' <span class="sadanalytics-first-sync-count">' . esc_html( number_format_i18n( (int) $sadanalytics_first_sync_count ) ) . '</span>';
				}
				?>
			</span>
			<a class="sadanalytics-pro-hint-cta" href="<?php echo esc_url( $sadanalytics_first_sync_gap->cta_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See what Pro adds', 'sad-subscription-analytics' ); ?></a>
		</li>
	<?php endforeach; ?>
</ul>
