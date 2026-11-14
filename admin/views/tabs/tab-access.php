<?php
/**
 * Settings tab -- Access: who can see SadAnalytics.
 *
 * Choosing who can see SadAnalytics is a Pro feature (1.3.0). While an add-on claims
 * SadAnalytics_Admin_Pages::FEATURE_ACCESS, this tab renders what it hooks onto
 * sadanalytics_settings_access_panel (SadAnalytics Pro's list, search and Remove buttons).
 * Otherwise it shows a locked card linking to SadAnalytics Pro: without it every
 * administrator can see SadAnalytics and nobody else can (SadAnalytics_Access).
 *
 * @package Sad_Subscription_Analytics
 * @since   1.2.23
 * @since   1.3.0 The list and its controls moved to SadAnalytics Pro; a locked card here.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Manage-tier only. The Settings menu already requires CAP_MANAGE, but guard the
// partial too in case it is ever included from another context.
if ( ! SadAnalytics_Access::current_user_can_manage() ) {
	return;
}

if ( SadAnalytics_Admin_Pages::is_feature_claimed( SadAnalytics_Admin_Pages::FEATURE_ACCESS ) ) {
	/**
	 * Fires inside the Settings Access tab while an add-on claims the `access`
	 * feature, so the add-on renders the tab's content. SadAnalytics Pro renders the
	 * Access list here.
	 *
	 * @since 1.3.0
	 */
	do_action( 'sadanalytics_settings_access_panel' );
	return;
}
?>
<div class="sadanalytics-set-wrap">
	<div class="sadanalytics-set-section sadanalytics-set-card" id="sadanalytics-access-locked">
		<div class="sadanalytics-set-card-pad">
			<div class="sadanalytics-set-h">
				<?php esc_html_e( 'Who can see SadAnalytics', 'sad-subscription-analytics' ); ?>
				<span class="sadanalytics-pro-tag"><?php esc_html_e( 'Pro', 'sad-subscription-analytics' ); ?></span>
			</div>
			<p class="sadanalytics-set-desc">
				<?php esc_html_e( 'Choosing who can see SadAnalytics is a Pro feature. Right now every administrator can see it and nobody else can. SadAnalytics Pro lets you pick the people who can, and give people who are not administrators view-only access.', 'sad-subscription-analytics' ); ?>
			</p>
			<a class="sadanalytics-pro-hint-cta" href="<?php echo esc_url( sadanalytics_pro_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Upgrade to SadAnalytics Pro', 'sad-subscription-analytics' ); ?></a>
		</div>
	</div>
</div>
