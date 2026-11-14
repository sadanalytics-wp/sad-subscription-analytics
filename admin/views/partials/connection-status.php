<?php
/**
 * Provider cards partial — Payment Providers section.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="sadanalytics-provider-grid">

	<!-- Stripe -->
	<div class="sadanalytics-provider-card" data-provider="stripe">
		<div class="sadanalytics-card-head">
			<div class="sadanalytics-card-identity">
				<div class="sadanalytics-provider-icon sadanalytics-provider-icon--stripe">S</div>
				<div>
					<div class="sadanalytics-card-name">Stripe</div>
					<div class="sadanalytics-card-sub"><?php esc_html_e( 'Payment processor', 'sad-subscription-analytics' ); ?></div>
				</div>
			</div>
			<span class="sadanalytics-badge sadanalytics-badge--none" id="sadanalytics-stripe-status">
				<?php esc_html_e( 'Not Connected', 'sad-subscription-analytics' ); ?>
			</span>
		</div>

		<div class="sadanalytics-card-body sadanalytics-provider-body">

			<!-- Environment segmented control -->
			<div class="sadanalytics-field">
				<span class="sadanalytics-field-label"><?php esc_html_e( 'Environment', 'sad-subscription-analytics' ); ?></span>
				<div class="sadanalytics-seg">
					<input type="radio" name="stripe_mode" id="sadanalytics-stripe-mode-test" value="test" checked>
					<label class="sadanalytics-seg-label" for="sadanalytics-stripe-mode-test"><?php esc_html_e( 'Test', 'sad-subscription-analytics' ); ?></label>
					<input type="radio" name="stripe_mode" id="sadanalytics-stripe-mode-live" value="live">
					<label class="sadanalytics-seg-label" for="sadanalytics-stripe-mode-live"><?php esc_html_e( 'Live', 'sad-subscription-analytics' ); ?></label>
				</div>
				<span class="sadanalytics-field-hint"><?php esc_html_e( 'Use Test to verify with sandbox data before going live.', 'sad-subscription-analytics' ); ?></span>
			</div>

			<!-- API Key -->
			<div class="sadanalytics-field">
				<label class="sadanalytics-field-label" for="sadanalytics-stripe-api-key">
					<?php esc_html_e( 'Secret API Key', 'sad-subscription-analytics' ); ?>
				</label>
				<div class="sadanalytics-input-wrap" id="sadanalytics-key-input-wrap">
					<input
						type="password"
						id="sadanalytics-stripe-api-key"
						name="stripe_api_key"
						class="sadanalytics-input sadanalytics-input--password"
						placeholder="sk_test_..."
						autocomplete="off"
						spellcheck="false"
					>
					<button type="button" class="sadanalytics-pw-toggle" aria-label="<?php esc_attr_e( 'Toggle key visibility', 'sad-subscription-analytics' ); ?>">
						<svg class="sadanalytics-icon-eye" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true">
							<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>
						</svg>
						<svg class="sadanalytics-icon-eye-off" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true" style="display:none;">
							<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/>
							<line x1="1" y1="1" x2="23" y2="23"/>
						</svg>
					</button>
				</div>

				<!-- Shown when a key is already saved. Displays a masked version only — the full key never reaches the browser. -->
				<div class="sadanalytics-masked-key-row" id="sadanalytics-masked-key-row" style="display:none;">
					<span class="sadanalytics-masked-key" id="sadanalytics-masked-key"></span>
					<button type="button" id="sadanalytics-change-key" class="sadanalytics-btn-link">
						<?php esc_html_e( 'Change key', 'sad-subscription-analytics' ); ?>
					</button>
				</div>
				<span class="sadanalytics-field-hint">
					<?php
					printf(
						wp_kses(
							/* translators: %s: link to Stripe dashboard */
							__( 'Find your keys in the %s. Only the Secret Key is required.', 'sad-subscription-analytics' ),
							array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
						),
						'<a href="' . esc_url( 'https://dashboard.stripe.com/apikeys' ) . '" target="_blank" rel="noopener noreferrer">' .
						esc_html__( 'Stripe Dashboard', 'sad-subscription-analytics' ) .
						'</a>'
					);
					?>
				</span>
				<span class="sadanalytics-field-hint">
					<?php
					printf(
						wp_kses(
							/* translators: %s: link to Stripe restricted keys documentation */
							__( 'Prefer a restricted key (rk_…)? %s', 'sad-subscription-analytics' ),
							array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
						),
						'<a href="' . esc_url( 'https://docs.stripe.com/keys/restricted-api-keys' ) . '" target="_blank" rel="noopener noreferrer">' .
						esc_html__( 'Learn more &rarr;', 'sad-subscription-analytics' ) .
						'</a>'
					);
					?>
				</span>

				<div class="sadanalytics-mismatch" id="sadanalytics-key-mismatch" style="display:none;" role="alert">
					<svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
						<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
						<line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
					</svg>
					<?php esc_html_e( 'This key does not match the selected environment. Check your key or switch environments.', 'sad-subscription-analytics' ); ?>
				</div>
			</div>

		</div><!-- .sadanalytics-card-body -->

		<div class="sadanalytics-card-foot sadanalytics-provider-actions">
			<button type="button" id="sadanalytics-test-connection" class="sadanalytics-btn sadanalytics-btn-secondary">
				<?php esc_html_e( 'Test Connection', 'sad-subscription-analytics' ); ?>
			</button>
			<button type="button" id="sadanalytics-connect-provider" class="sadanalytics-btn sadanalytics-btn-primary">
				<?php esc_html_e( 'Connect', 'sad-subscription-analytics' ); ?>
			</button>
			<button type="button" id="sadanalytics-disconnect-provider" class="sadanalytics-btn sadanalytics-btn-danger" style="display:none;">
				<?php esc_html_e( 'Disconnect', 'sad-subscription-analytics' ); ?>
			</button>
		</div>
	</div><!-- .sadanalytics-provider-card[stripe] -->

	<!-- PayPal — Coming Soon -->
	<div class="sadanalytics-provider-card" data-provider="paypal" aria-disabled="true">
		<div class="sadanalytics-coming-overlay" aria-hidden="true">
			<span class="sadanalytics-coming-badge"><?php esc_html_e( 'Coming Soon', 'sad-subscription-analytics' ); ?></span>
		</div>

		<div class="sadanalytics-card-head">
			<div class="sadanalytics-card-identity">
				<div class="sadanalytics-provider-icon sadanalytics-provider-icon--paypal">P</div>
				<div>
					<div class="sadanalytics-card-name">PayPal</div>
					<div class="sadanalytics-card-sub"><?php esc_html_e( 'Payment processor', 'sad-subscription-analytics' ); ?></div>
				</div>
			</div>
		</div>

		<div class="sadanalytics-card-body">
			<p style="font-size:13px;color:var(--sadanalytics-text-3);margin:0;line-height:1.65;">
				<?php esc_html_e( 'PayPal support is planned for a future release. No action required. This provider will appear fully configurable here once available.', 'sad-subscription-analytics' ); ?>
			</p>
		</div>
	</div><!-- .sadanalytics-provider-card[paypal] -->

</div><!-- .sadanalytics-provider-grid -->

<!-- Provider request callout -->
<div class="sadanalytics-provider-callout">
	<div class="sadanalytics-callout-icon" aria-hidden="true">
		<svg fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24">
			<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/>
		</svg>
	</div>
	<span class="sadanalytics-callout-text">
		<?php esc_html_e( 'Need a provider or a feature that is not here? Tell us.', 'sad-subscription-analytics' ); ?>
	</span>
	<?php
	// By email (1.3.0): there is no voting page yet. A mailto link opens the
	// mail app, so it takes no target. It goes to the general support address.
	$sadanalytics_suggest_url = 'mailto:support@sadanalytics.com?subject=' . rawurlencode( __( 'SadAnalytics feature suggestion', 'sad-subscription-analytics' ) );
	?>
	<a href="<?php echo esc_url( $sadanalytics_suggest_url ); ?>" class="sadanalytics-callout-link">
		<?php esc_html_e( 'Suggest a feature', 'sad-subscription-analytics' ); ?>
		<svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.25" viewBox="0 0 24 24" aria-hidden="true">
			<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>
		</svg>
	</a>
</div>
