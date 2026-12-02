<?php
/**
 * Onboarding wizard — Step: Initial sync.
 *
 * Terminal step. Shows two sub-states:
 *  - Idle: historical-window select + "Start initial sync" button.
 *  - Progress: striped progress bar + record count (shown by JS after sync starts).
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_historical_sync_months = SadAnalytics_Sync_Settings::get_historical_months();

// Connected provider display name — resolved provider-agnostically. Use the
// onboarding-supported (credential-based) provider, NOT just any active one, so a
// credential-free provider (the manual source) does not get named as the sync source.
// Before the provider is connected, fall back to the first supported type, then a
// generic label. The provider name string itself lives only in the provider class.
$sadanalytics_provider = sadanalytics()->provider_manager->get_active_onboarding_provider();
if ( null === $sadanalytics_provider ) {
	$sadanalytics_supported_types = SadAnalytics_Provider_Manager::get_supported_provider_types();
	if ( ! empty( $sadanalytics_supported_types ) ) {
		$sadanalytics_provider = sadanalytics()->provider_manager->get_provider( reset( $sadanalytics_supported_types ) );
	}
}
$sadanalytics_provider_name = ( $sadanalytics_provider instanceof SadAnalytics_Provider_Interface )
	? $sadanalytics_provider->get_name()
	: __( 'your payment provider', 'sad-subscription-analytics' );

// Friendly window phrase (e.g. "2 years") for the lead sentence; the JS swaps
// it in place when the dropdown changes. Falls back to the month-count label.
$sadanalytics_duration_phrases = SadAnalytics_Sync_Settings::historical_duration_phrases();
$sadanalytics_month_labels     = SadAnalytics_Sync_Settings::historical_months_options();
if ( isset( $sadanalytics_duration_phrases[ $sadanalytics_historical_sync_months ] ) ) {
	$sadanalytics_duration_label = $sadanalytics_duration_phrases[ $sadanalytics_historical_sync_months ];
} elseif ( isset( $sadanalytics_month_labels[ $sadanalytics_historical_sync_months ] ) ) {
	$sadanalytics_duration_label = $sadanalytics_month_labels[ $sadanalytics_historical_sync_months ];
} else {
	$sadanalytics_duration_label = '';
}
?>
<section class="sadanalytics-onboarding-step"
	data-step="<?php echo esc_attr( SadAnalytics_Onboarding_State::STEP_SYNC ); ?>"
	<?php if ( $sadanalytics_current_step !== SadAnalytics_Onboarding_State::STEP_SYNC ) : ?>hidden<?php endif; ?>>

	<!-- ── Idle sub-state ── -->
	<div class="sadanalytics-onboarding-sync-idle" data-sync-state="idle">

		<div class="sadanalytics-onboarding-body">

			<div class="sadanalytics-onboarding-icon sadanalytics-onboarding-icon--primary" aria-hidden="true">
				<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
					<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4.03 3-9 3S3 13.66 3 12"/><path d="M3 5v14c0 1.66 4.03 3 9 3s9-1.34 9-3V5"/>
				</svg>
			</div>

			<h2 class="sadanalytics-onboarding-title" id="sadanalytics-onboarding-current-title">
				<?php esc_html_e( 'Initial sync', 'sad-subscription-analytics' ); ?>
			</h2>
			<p class="sadanalytics-onboarding-lead">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: historical window phrase such as "2 years"; 2: payment provider name such as Stripe. */
						esc_html__( "We'll pull the last %1\$s of payments data from %2\$s. This will take 2–10 minutes depending on volume.", 'sad-subscription-analytics' ),
						'<span data-sadanalytics-sync-duration>' . esc_html( $sadanalytics_duration_label ) . '</span>',
						esc_html( $sadanalytics_provider_name )
					),
					array( 'span' => array( 'data-sadanalytics-sync-duration' => array() ) )
				);
				?>
			</p>

			<div class="sadanalytics-onboarding-field sadanalytics-onboarding-field--narrow">
				<label class="sadanalytics-onboarding-field-label" for="sadanalytics-onboarding-history">
					<?php esc_html_e( 'Historical window', 'sad-subscription-analytics' ); ?>
				</label>
				<div class="sadanalytics-onboarding-select-wrap">
					<select id="sadanalytics-onboarding-history" name="historical_sync_months" class="sadanalytics-onboarding-select">
						<?php foreach ( SadAnalytics_Sync_Settings::historical_months_options() as $sadanalytics_months => $sadanalytics_history_label ) : ?>
							<option value="<?php echo esc_attr( $sadanalytics_months ); ?>" <?php selected( $sadanalytics_historical_sync_months, $sadanalytics_months ); ?>>
								<?php echo esc_html( $sadanalytics_history_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>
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
			<button type="button" class="sadanalytics-btn sadanalytics-btn-primary sadanalytics-onboarding-start-sync">
				<?php esc_html_e( 'Start initial sync', 'sad-subscription-analytics' ); ?>
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
					<path d="M5 12h14M12 5l7 7-7 7"/>
				</svg>
			</button>
		</div>

	</div><!-- .sadanalytics-onboarding-sync-idle -->

	<!-- ── Progress sub-state (shown by JS after sync starts) ── -->
	<div class="sadanalytics-onboarding-sync-progress" data-sync-state="progress" hidden>

		<div class="sadanalytics-onboarding-body">

			<div class="sadanalytics-onboarding-icon sadanalytics-onboarding-icon--primary sadanalytics-onboarding-icon--spinning" aria-hidden="true">
				<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
					<path d="M21 2v6h-6"/><path d="M3 12a9 9 0 0 1 15-6.7L21 8"/><path d="M3 22v-6h6"/><path d="M21 12a9 9 0 0 1-15 6.7L3 16"/>
				</svg>
			</div>

			<h2 class="sadanalytics-onboarding-title" id="sadanalytics-onboarding-current-title">
				<?php esc_html_e( 'Syncing your data…', 'sad-subscription-analytics' ); ?>
			</h2>
			<p class="sadanalytics-onboarding-lead sadanalytics-onboarding-sync-step-label">
				<?php esc_html_e( 'Starting…', 'sad-subscription-analytics' ); ?>
			</p>

			<div class="sadanalytics-onboarding-progress-wrap">
				<div class="sadanalytics-onboarding-progress-meta">
					<span class="sadanalytics-onboarding-progress-records"><span data-sadanalytics-sync-count>0</span> <?php esc_html_e( 'records', 'sad-subscription-analytics' ); ?></span>
					<span class="sadanalytics-onboarding-progress-pct"></span>
				</div>
				<div class="sadanalytics-onboarding-progress-track">
					<div class="sadanalytics-onboarding-progress-fill"></div>
				</div>
				<p class="sadanalytics-onboarding-progress-note">
					<?php esc_html_e( 'Data sync started. It will continue in the background. You can click Close to go to the SadAnalytics Dashboard.', 'sad-subscription-analytics' ); ?>
				</p>
			</div>

		</div><!-- .sadanalytics-onboarding-body -->

		<div class="sadanalytics-onboarding-foot sadanalytics-onboarding-foot--center">
			<button type="button" class="sadanalytics-btn sadanalytics-btn-secondary sadanalytics-onboarding-close-dashboard">
				<?php esc_html_e( 'Close & open dashboard', 'sad-subscription-analytics' ); ?>
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
					<path d="M5 12h14M12 5l7 7-7 7"/>
				</svg>
			</button>
		</div>

	</div><!-- .sadanalytics-onboarding-sync-progress -->

</section>
