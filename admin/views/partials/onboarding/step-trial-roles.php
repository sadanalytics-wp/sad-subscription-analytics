<?php
/**
 * Onboarding wizard — Step: Trial roles (optional, skippable).
 *
 * Lets the user pick which WordPress roles represent trial members, powering the
 * Trial to paid conversion metric. Save-and-continue or Skip both advance to the
 * Sync step and mark the step handled (SadAnalytics_Onboarding_State::OPTION_TRIAL_ROLES_ONBOARDED).
 *
 * Variables available from maybe_render():
 *   @var string $sadanalytics_current_step Current step slug.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.2.28
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Source the selection through the same helper the Settings page uses
// (settings-page.php:24), so the two selectors cannot diverge. Falls back to
// SADANALYTICS_DEFAULT_TRIAL_ROLE when nothing is saved yet, giving a sensible default
// pre-selection on a fresh install.
$sadanalytics_eligible_trial_roles = sadanalytics_get_eligible_trial_roles();
$sadanalytics_trial_roles      = sadanalytics_get_trial_roles();
?>
<section class="sadanalytics-onboarding-step"
	data-step="<?php echo esc_attr( SadAnalytics_Onboarding_State::STEP_TRIAL_ROLES ); ?>"
	<?php if ( $sadanalytics_current_step !== SadAnalytics_Onboarding_State::STEP_TRIAL_ROLES ) : ?>hidden<?php endif; ?>>

	<div class="sadanalytics-onboarding-body">

		<div class="sadanalytics-onboarding-icon sadanalytics-onboarding-icon--primary" aria-hidden="true">
			<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
				<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>
			</svg>
		</div>

		<h2 class="sadanalytics-onboarding-title" id="sadanalytics-onboarding-current-title">
			<?php esc_html_e( 'Which roles are trial members?', 'sad-subscription-analytics' ); ?>
		</h2>

		<p class="sadanalytics-onboarding-lead">
			<?php esc_html_e( 'Pick the WordPress role(s) that represent a free or trial member. They power the Trial to paid conversion metric on your dashboard. You can change this any time under Settings. This step is optional.', 'sad-subscription-analytics' ); ?>
		</p>

		<div class="sadanalytics-onboarding-field">
			<?php require SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/trial-roles-field.php'; ?>
		</div>

		<div class="sadanalytics-onboarding-inline-error" role="alert" aria-live="assertive" hidden></div>

	</div><!-- .sadanalytics-onboarding-body -->

	<div class="sadanalytics-onboarding-foot">
		<button type="button" class="sadanalytics-btn sadanalytics-btn-ghost sadanalytics-btn-sm sadanalytics-onboarding-trial-roles-skip">
			<?php esc_html_e( 'Skip for now', 'sad-subscription-analytics' ); ?>
		</button>
		<button type="button" class="sadanalytics-btn sadanalytics-btn-primary sadanalytics-onboarding-trial-roles-save">
			<?php esc_html_e( 'Save and continue', 'sad-subscription-analytics' ); ?>
		</button>
	</div>
</section>
