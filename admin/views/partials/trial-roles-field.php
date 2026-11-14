<?php
/**
 * Shared trial-roles multi-select field (role chips).
 *
 * Included by the Settings General tab and the onboarding trial-roles step so
 * the two selectors never drift.
 *
 * ⚠ This partial can legitimately render TWICE on one page. The Settings
 * General panel renders it inline, and SadAnalytics_Onboarding_Wizard::maybe_render()
 * renders the wizard (including this step) into admin_footer whenever
 * onboarding is incomplete -- including on the Settings page itself. Any code
 * that collects `trial_roles[]` MUST scope its selector to its own container
 * (#sadanalytics-panel-general for Settings, the step element for the wizard), or it
 * reads both sets and a deselection in one cannot persist.
 *
 * Variables expected in scope:
 *   @var array<string,string> $sadanalytics_eligible_trial_roles Role slug => display name (capability-filtered).
 *   @var string[]             $sadanalytics_trial_roles      Currently-selected role slugs.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.2.28
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_eligible = ( isset( $sadanalytics_eligible_trial_roles ) && is_array( $sadanalytics_eligible_trial_roles ) ) ? $sadanalytics_eligible_trial_roles : array();
$sadanalytics_selected = ( isset( $sadanalytics_trial_roles ) && is_array( $sadanalytics_trial_roles ) ) ? $sadanalytics_trial_roles : array();
?>
<div class="sadanalytics-role-chips" role="group" aria-label="<?php esc_attr_e( 'Trial roles', 'sad-subscription-analytics' ); ?>">
	<?php foreach ( $sadanalytics_eligible as $sadanalytics_slug => $sadanalytics_label ) : ?>
		<label class="sadanalytics-role-chip">
			<input type="checkbox" name="trial_roles[]" value="<?php echo esc_attr( $sadanalytics_slug ); ?>" <?php checked( in_array( (string) $sadanalytics_slug, $sadanalytics_selected, true ) ); ?>>
			<svg class="sadanalytics-role-chip-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>
			<?php echo esc_html( $sadanalytics_label ); ?>
		</label>
	<?php endforeach; ?>
</div>
