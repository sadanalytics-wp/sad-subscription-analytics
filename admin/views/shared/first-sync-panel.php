<?php
/**
 * First-sync results panel SHELL (tracker 1A.23, spec section 13 acquisition
 * surface 1).
 *
 * A dashboard panel shown once a first sync has completed, until the current
 * user permanently dismisses it. It names what SadAnalytics Pro would additionally
 * import or manage -- but only the CHROME renders here (plus an "Upgrade" tag
 * while a gap is open, see below); the findings (which carry the coarse
 * detector COUNTS, and so a query) are loaded by admin-dashboard.js from the
 * sadanalytics_get_first_sync_gaps AJAX endpoint into the [data-sadanalytics-first-sync-wrap]
 * body below while a gap is open. With no gap open there is nothing to count:
 * the shell includes the findings fragment directly, which shows its "nothing
 * else to import" note, and leaves that body out, so the script makes no
 * request. That split keeps the warm dashboard render query-free for a user who
 * can manage SadAnalytics -- a view-only user normally pays one sync-state read for the
 * show check (see SadAnalytics_First_Sync_Panel::should_show() and docs/OPEN-ITEMS.md
 * section 2) -- and the "Upgrade" tag note below covers the gap check.
 *
 * Whether it renders at all is SadAnalytics_First_Sync_Panel::should_show(): a sync has
 * completed in this install epoch AND the user has not dismissed it. When it
 * should not show, the partial renders NOTHING (no empty box). Dismissing it
 * also hides the dashboard hint (see SadAnalytics_First_Sync_Panel).
 *
 * The "Upgrade" tag shows only while a gap is open (some detector's detect() is
 * true), so it never labels an install SadAnalytics Pro already covers, or one whose
 * findings will say there is nothing else to import. That gap check stays
 * query-free on the warm path: the only count() it reaches is through the
 * renewals detect(), which reads the upcoming() slot for
 * SadAnalytics_Page_Data::DASHBOARD_FORWARD_PRESET that SadAnalytics_Page_Data::dashboard_flow()
 * already loaded for the Upcoming band at the top of dashboard-page.php; the
 * hint below reads the same slot.
 *
 * PROVIDER-AGNOSTIC by construction: no provider is named here. The findings
 * fragment echoes only the generic SadAnalytics_Gap_Detector_Interface surface.
 *
 * Lives in admin/views/shared/, not admin/views/partials/, because
 * SadAnalytics_Partial_Scope::all_renderable() discovers partials from disk and a new
 * file there would move the characterization class golden -- the same reason
 * admin/views/shared/pro-adds-hint.php is here.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Show only after a first sync, and only until this user dismisses it. No
// output at all otherwise, so a common install never sees an empty box.
if ( ! SadAnalytics_First_Sync_Panel::should_show( get_current_user_id() ) ) {
	return;
}

// The "Upgrade" tag and the AJAX findings body show only while a gap is open --
// see the docblock above. The list is kept so the findings fragment, included
// below when no gap is open, reuses this answer instead of asking again.
$sadanalytics_first_sync_gaps     = SadAnalytics_Gap_Detectors::detected();
$sadanalytics_first_sync_gap_open = ! empty( $sadanalytics_first_sync_gaps );
?>
<section class="sadanalytics-band sadanalytics-first-sync-panel" data-sadanalytics-first-sync-panel>
	<div class="sadanalytics-band-head">
		<div class="sadanalytics-sec-head-l">
			<h3 class="sadanalytics-sec-name"><?php esc_html_e( 'Your first sync is complete', 'sad-subscription-analytics' ); ?></h3>
			<?php if ( $sadanalytics_first_sync_gap_open ) : ?>
				<span class="sadanalytics-sec-tag sadanalytics-ahead"><?php esc_html_e( 'Upgrade', 'sad-subscription-analytics' ); ?></span>
			<?php endif; ?>
		</div>
		<button type="button" class="sadanalytics-first-sync-dismiss" data-sadanalytics-first-sync-dismiss aria-label="<?php esc_attr_e( 'Dismiss this panel', 'sad-subscription-analytics' ); ?>"><?php esc_html_e( 'Dismiss', 'sad-subscription-analytics' ); ?></button>
	</div>
	<?php if ( $sadanalytics_first_sync_gap_open ) : ?>
		<div class="sadanalytics-band-body" data-sadanalytics-first-sync-wrap>
			<p class="sadanalytics-first-sync-loading"><?php esc_html_e( 'Checking what SadAnalytics Pro would add...', 'sad-subscription-analytics' ); ?></p>
		</div>
	<?php else : ?>
		<div class="sadanalytics-band-body">
			<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/shared/first-sync-findings.php'; ?>
		</div>
	<?php endif; ?>
</section>
