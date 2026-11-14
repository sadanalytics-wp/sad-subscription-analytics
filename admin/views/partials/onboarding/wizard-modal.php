<?php
/**
 * Onboarding wizard modal.
 *
 * Rendered in admin_footer by SadAnalytics_Onboarding_Wizard::maybe_render().
 * The modal is hidden on output; JS removes the hidden attribute on DOMContentLoaded.
 *
 * Variables available from maybe_render():
 *   @var string $sadanalytics_current_step  Current step slug (from SadAnalytics_Onboarding_State).
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_active_steps      = SadAnalytics_Onboarding_State::resolve_active_steps();
$sadanalytics_current_step_idx  = array_search( $sadanalytics_current_step, $sadanalytics_active_steps, true );
$sadanalytics_total_steps       = count( $sadanalytics_active_steps );
?>
<div class="sadanalytics-onboarding-modal"
	role="dialog"
	aria-modal="true"
	aria-labelledby="sadanalytics-onboarding-current-title"
	data-current-step="<?php echo esc_attr( $sadanalytics_current_step ); ?>"
	hidden>

	<div class="sadanalytics-onboarding-backdrop"></div>

	<div class="sadanalytics-onboarding-panel">

		<button class="sadanalytics-onboarding-close"
			type="button"
			aria-label="<?php esc_attr_e( 'Close', 'sad-subscription-analytics' ); ?>">
			<svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden="true">
				<path d="M1 1l12 12M13 1L1 13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
			</svg>
		</button>

		<!-- Step dots + "Step N of M" label -->
		<div class="sadanalytics-onboarding-progress">
			<?php foreach ( $sadanalytics_active_steps as $sadanalytics_step_slug ) : ?>
				<?php
				$sadanalytics_step_idx = array_search( $sadanalytics_step_slug, $sadanalytics_active_steps, true );
				if ( $sadanalytics_step_slug === $sadanalytics_current_step ) {
					$sadanalytics_dot_state = 'active';
				} elseif ( $sadanalytics_step_idx < $sadanalytics_current_step_idx ) {
					$sadanalytics_dot_state = 'done';
				} else {
					$sadanalytics_dot_state = 'pending';
				}
				?>
				<span class="sadanalytics-onboarding-dot"
					data-step="<?php echo esc_attr( $sadanalytics_step_slug ); ?>"
					data-state="<?php echo esc_attr( $sadanalytics_dot_state ); ?>"
					<?php if ( 'active' === $sadanalytics_dot_state ) : ?>aria-current="step"<?php endif; ?>></span>
			<?php endforeach; ?>

			<span class="sadanalytics-onboarding-step-label" aria-hidden="true">
				<?php
				printf(
					/* translators: 1: current step number, 2: total number of steps. */
					esc_html__( 'Step %1$d of %2$d', 'sad-subscription-analytics' ),
					(int) ( $sadanalytics_current_step_idx + 1 ),
					(int) $sadanalytics_total_steps
				);
				?>
			</span>
		</div>

		<!-- Live region for screen-reader step announcements -->
		<div class="screen-reader-text"
			aria-live="polite"
			aria-atomic="true"
			data-sadanalytics-step-live-region></div>

		<!-- Step partials — JS toggles [hidden] on transitions -->

		<?php if ( SadAnalytics_Onboarding_State::is_provider_select_step_enabled() ) : ?>
			<?php include __DIR__ . '/step-provider-select.php'; ?>
		<?php endif; ?>

		<?php foreach ( SadAnalytics_Provider_Manager::get_supported_provider_types() as $sadanalytics_connect_provider_type ) : ?>
			<?php include __DIR__ . '/step-connect.php'; ?>
		<?php endforeach; ?>

		<?php if ( SadAnalytics_Onboarding_State::is_trial_roles_step_enabled() ) : ?>
			<?php include __DIR__ . '/step-trial-roles.php'; ?>
		<?php endif; ?>

		<?php include __DIR__ . '/step-target-mrr.php'; ?>

		<?php include __DIR__ . '/step-sync.php'; ?>

	</div><!-- .sadanalytics-onboarding-panel -->
</div><!-- .sadanalytics-onboarding-modal -->
