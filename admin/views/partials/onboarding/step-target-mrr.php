<?php
/**
 * Onboarding wizard — Step: Target MRR (optional, skippable, always active).
 *
 * Lets the user set a monthly recurring-revenue goal, shown on the Dashboard
 * as a gap-to-target (Task 19). Save-and-continue or Skip both advance to the
 * Sync step and mark the step handled
 * (SadAnalytics_Onboarding_State::OPTION_TARGET_MRR_ONBOARDED).
 *
 * Variables available from maybe_render():
 *   @var string $sadanalytics_current_step Current step slug.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.2.30
 * @since 1.3.5 The box opens with the saved target.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The saved target, printed as the Dashboard's target box prints it: empty when none
// is set, so the placeholder shows. (The Settings field prints 0.00 then.)
$sadanalytics_onboarding_settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
$sadanalytics_onboarding_target   = (int) ( $sadanalytics_onboarding_settings['target_mrr'] ?? 0 );
$sadanalytics_onboarding_value    = ( $sadanalytics_onboarding_target > 0 ) ? sadanalytics_cents_to_input_value( $sadanalytics_onboarding_target, sadanalytics_get_majority_currency() ) : '';
?>
<section class="sadanalytics-onboarding-step"
	data-step="<?php echo esc_attr( SadAnalytics_Onboarding_State::STEP_TARGET_MRR ); ?>"
	<?php if ( $sadanalytics_current_step !== SadAnalytics_Onboarding_State::STEP_TARGET_MRR ) : ?>hidden<?php endif; ?>>

	<div class="sadanalytics-onboarding-body">

		<div class="sadanalytics-onboarding-icon sadanalytics-onboarding-icon--primary" aria-hidden="true">
			<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
				<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>
			</svg>
		</div>

		<h2 class="sadanalytics-onboarding-title" id="sadanalytics-onboarding-current-title">
			<?php esc_html_e( 'Set a monthly revenue target', 'sad-subscription-analytics' ); ?>
		</h2>

		<p class="sadanalytics-onboarding-lead">
			<?php esc_html_e( 'Pick the monthly recurring revenue you are aiming for. SadAnalytics shows you the gap on your Dashboard. You can change or remove it any time in Settings.', 'sad-subscription-analytics' ); ?>
		</p>

		<div class="sadanalytics-onboarding-field sadanalytics-onboarding-field--narrow">
			<label class="sadanalytics-onboarding-field-label" for="sadanalytics-onboarding-target-mrr">
				<?php esc_html_e( 'Monthly target', 'sad-subscription-analytics' ); ?>
			</label>
			<input type="text"
				id="sadanalytics-onboarding-target-mrr"
				name="target_mrr"
				class="sadanalytics-onboarding-input"
				inputmode="decimal"
				autocomplete="off"
				spellcheck="false"
				value="<?php echo esc_attr( $sadanalytics_onboarding_value ); ?>"
				placeholder="<?php esc_attr_e( '0.00', 'sad-subscription-analytics' ); ?>">
			<span class="sadanalytics-onboarding-field-hint">
				<?php esc_html_e( 'Enter the amount in your own currency. Leave it blank (or 0) and skip if you would rather not set one now.', 'sad-subscription-analytics' ); ?>
			</span>
		</div>

		<div class="sadanalytics-onboarding-inline-error" role="alert" aria-live="assertive" hidden></div>

	</div><!-- .sadanalytics-onboarding-body -->

	<div class="sadanalytics-onboarding-foot">
		<button type="button" class="sadanalytics-btn sadanalytics-btn-ghost sadanalytics-btn-sm sadanalytics-onboarding-target-mrr-skip">
			<?php esc_html_e( 'Skip for now', 'sad-subscription-analytics' ); ?>
		</button>
		<button type="button" class="sadanalytics-btn sadanalytics-btn-primary sadanalytics-onboarding-target-mrr-save">
			<?php esc_html_e( 'Save and continue', 'sad-subscription-analytics' ); ?>
		</button>
	</div>
</section>
