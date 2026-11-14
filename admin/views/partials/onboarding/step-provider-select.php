<?php
/**
 * Onboarding wizard — Step: Provider selection.
 *
 * Only emitted when SadAnalytics_Onboarding_State::is_provider_select_step_enabled() is true
 * (i.e. when 2+ providers are supported). Not rendered in v1.0 (Stripe only).
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="sadanalytics-onboarding-step"
	data-step="<?php echo esc_attr( SadAnalytics_Onboarding_State::STEP_PROVIDER_SELECT ); ?>"
	<?php if ( $sadanalytics_current_step !== SadAnalytics_Onboarding_State::STEP_PROVIDER_SELECT ) : ?>hidden<?php endif; ?>>

	<div class="sadanalytics-onboarding-body">

		<h2 class="sadanalytics-onboarding-title" id="sadanalytics-onboarding-current-title">
			<?php esc_html_e( 'Choose your payment provider', 'sad-subscription-analytics' ); ?>
		</h2>
		<p class="sadanalytics-onboarding-lead">
			<?php esc_html_e( 'Select the provider you want to connect first. You can add more later in Settings.', 'sad-subscription-analytics' ); ?>
		</p>

		<div class="sadanalytics-onboarding-provider-list">
			<?php foreach ( SadAnalytics_Provider_Manager::get_supported_provider_types() as $sadanalytics_provider_type ) : ?>
				<label class="sadanalytics-onboarding-provider-option">
					<input type="radio"
						name="sadanalytics_onboarding_provider"
						value="<?php echo esc_attr( $sadanalytics_provider_type ); ?>">
					<span class="sadanalytics-onboarding-provider-label">
						<?php echo esc_html( ucfirst( $sadanalytics_provider_type ) ); ?>
					</span>
				</label>
			<?php endforeach; ?>
		</div>

		<div class="sadanalytics-onboarding-inline-error" role="alert" aria-live="polite" hidden></div>

	</div><!-- .sadanalytics-onboarding-body -->

	<div class="sadanalytics-onboarding-foot">
		<button type="button" class="sadanalytics-btn sadanalytics-btn-ghost sadanalytics-btn-sm sadanalytics-onboarding-back">
			<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
				<path d="M19 12H5M12 19l-7-7 7-7"/>
			</svg>
			<?php esc_html_e( 'Back', 'sad-subscription-analytics' ); ?>
		</button>
		<button type="button" class="sadanalytics-btn sadanalytics-btn-primary sadanalytics-onboarding-continue">
			<?php esc_html_e( 'Continue', 'sad-subscription-analytics' ); ?>
			<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
				<path d="M5 12h14M12 5l7 7-7 7"/>
			</svg>
		</button>
	</div>

</section>
