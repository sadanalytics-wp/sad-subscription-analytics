<?php
/**
 * Dashboard acquisition hint: "what SadAnalytics Pro adds" (tracker 1A.22, spec section
 * 13 acquisition surface 2).
 *
 * Reads SadAnalytics_Gap_Detectors::detected() -- the detectors whose detect() is true --
 * and renders one row for each: the detector's label() and a CTA <a> to its
 * cta_url().
 * PROVIDER-AGNOSTIC by construction -- it echoes only the generic
 * SadAnalytics_Gap_Detector_Interface surface, so every host-plugin specific stays inside
 * its own detector and none is named here. When no detector detects a gap the
 * partial renders NOTHING, so a common free install with no gaps shows no empty
 * box.
 *
 * It also renders NOTHING once the current user has dismissed the first-sync
 * panel: one Dismiss hides both (see SadAnalytics_First_Sync_Panel). admin-dashboard.js
 * hides this box by its data-sadanalytics-pro-hint hook the moment the panel is
 * dismissed; this check keeps it hidden on every later load.
 *
 * BUDGET: only detect()/label()/cta_url() are called on the warm dashboard path,
 * never count(). One detector's detect() rides SadAnalytics_Dashboard_Flow::upcoming()'s
 * already-cached read and the other's is a host-plugin-active check plus a key
 * lookup on the filtered connector list; the dismissal read is user meta, which
 * WordPress has already cached for the current user. So the hint adds ZERO
 * queries even where a query-bearing detector is present, pinned by this
 * partial's own warm-render test (test-pro-adds-hint-db.php); the dashboard's
 * read-path budget (test-batch-b-dashboard-budget-db.php) does not render the
 * hint and cannot see it. The coarse per-gap counts belong to the non-warm
 * acquisition surfaces (the first-sync panel and the digest), not the warm
 * dashboard.
 *
 * Lives in admin/views/shared/, not admin/views/partials/, because
 * SadAnalytics_Partial_Scope::all_renderable() discovers partials from disk and a new
 * file there would move the characterization class golden -- the same reason
 * admin/views/shared/pro-placeholder.php and filter-multi.php are here.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Hidden once this user has dismissed the first-sync panel (see SadAnalytics_First_Sync_Panel).
if ( SadAnalytics_First_Sync_Panel::is_dismissed( get_current_user_id() ) ) {
	return;
}

// The open gaps on this install. detected() asks detect() only -- see the
// BUDGET note above for why count() is never called here.
$sadanalytics_pro_hint_gaps = SadAnalytics_Gap_Detectors::detected();

// Empty state: no detected gap means no box at all.
if ( empty( $sadanalytics_pro_hint_gaps ) ) {
	return;
}
?>
<section class="sadanalytics-band sadanalytics-pro-hint" data-sadanalytics-pro-hint>
	<div class="sadanalytics-band-head">
		<div class="sadanalytics-sec-head-l">
			<h3 class="sadanalytics-sec-name"><?php esc_html_e( 'What SadAnalytics Pro adds', 'sad-subscription-analytics' ); ?></h3>
			<span class="sadanalytics-sec-tag sadanalytics-ahead"><?php esc_html_e( 'Upgrade', 'sad-subscription-analytics' ); ?></span>
		</div>
	</div>
	<div class="sadanalytics-band-body">
		<p class="sadanalytics-pro-hint-intro"><?php esc_html_e( 'SadAnalytics Pro turns what the free core can only glimpse into full reports and imports.', 'sad-subscription-analytics' ); ?></p>
		<ul class="sadanalytics-pro-hint-list">
			<?php foreach ( $sadanalytics_pro_hint_gaps as $sadanalytics_pro_hint_gap ) : ?>
				<li class="sadanalytics-pro-hint-row">
					<span class="sadanalytics-pro-hint-label"><?php echo esc_html( $sadanalytics_pro_hint_gap->label() ); ?></span>
					<a class="sadanalytics-pro-hint-cta" href="<?php echo esc_url( $sadanalytics_pro_hint_gap->cta_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See what Pro adds', 'sad-subscription-analytics' ); ?></a>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
</section>
