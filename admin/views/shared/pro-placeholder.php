<?php
/**
 * Locked Pro-feature placeholder: rendered on a Pro feature's submenu page
 * when no active add-on claims it (SadAnalytics_Admin_Pages::unclaimed_features()).
 * Title, body and CTA link all come from the feature's descriptor
 * (SadAnalytics_Admin_Pages::pro_features()) -- this template owns no copy of its own
 * beyond the CTA button label.
 *
 * Renders inside the SadAnalytics shell like every SadAnalytics page (1.3.0): the header with
 * the feature's tab and sub-tab active, then the message in a card where the
 * report's table would be. It was a bare WordPress page, which dropped the
 * owner out of SadAnalytics' navigation.
 *
 * Lives in admin/views/shared/, not admin/views/partials/, because
 * SadAnalytics_Partial_Scope::all_renderable() discovers partials from disk and a new
 * file there would add an entry to the characterization class golden --
 * same reason admin/views/shared/filter-multi.php is here rather than there.
 *
 * Expects (set by SadAnalytics_Admin_Pages::render_pro_placeholder()):
 *   @var string $sadanalytics_active_tab     The feature's nav leaf id, for sadanalytics-header.php.
 *   @var string $sadanalytics_pp_title   Translated placeholder heading.
 *   @var string $sadanalytics_pp_body    Translated placeholder body copy.
 *   @var string $sadanalytics_pp_cta_url The "get Pro" link target.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap sadanalytics-pro-placeholder">
	<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/sadanalytics-header.php'; ?>

	<div class="sadanalytics-pro-placeholder-canvas">
		<div class="sadanalytics-card sadanalytics-pro-placeholder-card">
			<div class="sadanalytics-pro-placeholder-text">
				<h2 class="sadanalytics-pro-placeholder-title"><?php echo esc_html( $sadanalytics_pp_title ); ?></h2>
				<p class="sadanalytics-pro-placeholder-body"><?php echo esc_html( $sadanalytics_pp_body ); ?></p>
			</div>
			<a class="sadanalytics-pro-hint-cta" href="<?php echo esc_url( $sadanalytics_pp_cta_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Upgrade to SadAnalytics Pro', 'sad-subscription-analytics' ); ?></a>
		</div>
	</div><!-- .sadanalytics-pro-placeholder-canvas -->
	</div><!-- .sadanalytics-shell (opened in sadanalytics-header.php) -->
</div><!-- .wrap -->
