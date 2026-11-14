<?php
/**
 * Onboarding wizard — Step: Connect provider (generic wrapper).
 *
 * Receives $sadanalytics_connect_provider_type from wizard-modal.php's loop.
 * Resolves the provider-specific partial via SadAnalytics_Provider_Manager::get_onboarding_partial()
 * and includes it. No provider-specific markup lives in this file.
 *
 * @var string $sadanalytics_connect_provider_type Provider type slug, e.g. 'stripe'.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_connect_partial = SadAnalytics_Provider_Manager::get_onboarding_partial( $sadanalytics_connect_provider_type );
?>
<section class="sadanalytics-onboarding-step"
	data-step="<?php echo esc_attr( SadAnalytics_Onboarding_State::STEP_CONNECT ); ?>"
	data-provider="<?php echo esc_attr( $sadanalytics_connect_provider_type ); ?>"
	<?php if ( $sadanalytics_current_step !== SadAnalytics_Onboarding_State::STEP_CONNECT ) : ?>hidden<?php endif; ?>>

	<div class="sadanalytics-onboarding-body">

		<?php if ( $sadanalytics_connect_partial && file_exists( $sadanalytics_connect_partial ) ) : ?>
			<?php include $sadanalytics_connect_partial; ?>
		<?php endif; ?>

		<div class="sadanalytics-onboarding-inline-error" role="alert" aria-live="polite" hidden></div>

	</div><!-- .sadanalytics-onboarding-body -->

	<div class="sadanalytics-onboarding-foot">
		<?php
		// Show "Back" only when a step precedes Connect. In v1.0 Connect is the
		// first active step (Connect → Sync), so Back is hidden here; it returns
		// automatically if a step is ever enabled before Connect.
		$sadanalytics_connect_step_idx = array_search( SadAnalytics_Onboarding_State::STEP_CONNECT, $sadanalytics_active_steps, true );
		?>
		<?php if ( $sadanalytics_connect_step_idx > 0 ) : ?>
			<button type="button" class="sadanalytics-btn sadanalytics-btn-ghost sadanalytics-btn-sm sadanalytics-onboarding-back">
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
					<path d="M19 12H5M12 19l-7-7 7-7"/>
				</svg>
				<?php esc_html_e( 'Back', 'sad-subscription-analytics' ); ?>
			</button>
		<?php else : ?>
			<span></span>
		<?php endif; ?>
		<button type="button" class="sadanalytics-btn sadanalytics-btn-primary sadanalytics-onboarding-continue">
			<?php esc_html_e( 'Continue', 'sad-subscription-analytics' ); ?>
			<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
				<path d="M5 12h14M12 5l7 7-7 7"/>
			</svg>
		</button>
	</div>

</section>
