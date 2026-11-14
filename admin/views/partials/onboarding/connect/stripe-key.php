<?php
/**
 * Onboarding wizard — Stripe connect partial.
 *
 * Included by step-connect.php via SadAnalytics_Provider_Manager::get_onboarding_partial().
 * Contains only Stripe-specific markup: icon, heading, API key input, privacy callout.
 * Back / Continue buttons are rendered by the parent step-connect.php wrapper.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<!-- Stripe gradient icon square -->
<div class="sadanalytics-onboarding-icon sadanalytics-onboarding-icon--stripe" aria-hidden="true">
	<svg width="26" height="26" viewBox="0 0 32 32" fill="none" aria-hidden="true">
		<path d="M14.31 12.17c0-1.07.88-1.48 2.33-1.48 2.08 0 4.71.63 6.79 1.76V6.5C21.2 5.57 18.48 5 15.76 5 9.55 5 5.5 8.14 5.5 12.51c0 6.9 9.5 5.8 9.5 8.77 0 1.27-1.1 1.68-2.63 1.68-2.28 0-5.2-.94-7.5-2.2v5.99C6.9 27.72 9.76 28.5 12.64 28.5c6.37 0 10.75-3.05 10.75-7.5-.03-7.44-9.08-6.12-9.08-8.83z" fill="white"/>
	</svg>
</div>

<h2 class="sadanalytics-onboarding-title" id="sadanalytics-onboarding-current-title">
	<?php esc_html_e( 'Connect Stripe', 'sad-subscription-analytics' ); ?>
</h2>
<p class="sadanalytics-onboarding-lead">
	<?php esc_html_e( "Paste your Stripe secret key. We'll verify it and start pulling your subscription data.", 'sad-subscription-analytics' ); ?>
</p>
<p class="sadanalytics-onboarding-lead">
	<?php
	echo wp_kses(
		/* translators: the phrase "Live / Test" is emphasised. */
		__( 'We will detect <strong>Live / Test</strong> mode from the key you paste.', 'sad-subscription-analytics' ),
		array( 'strong' => array() )
	);
	?>
</p>

<div class="sadanalytics-onboarding-field">
	<label class="sadanalytics-onboarding-field-label" for="sadanalytics-onboarding-api-key">
		<?php esc_html_e( 'Secret key', 'sad-subscription-analytics' ); ?>
	</label>
	<input type="password"
		id="sadanalytics-onboarding-api-key"
		name="api_key"
		class="sadanalytics-onboarding-input sadanalytics-input--mono"
		placeholder="sk_live_…"
		autocomplete="off"
		spellcheck="false">
	<div class="sadanalytics-onboarding-key-meta">
		<span class="sadanalytics-onboarding-mode-badge" data-mode="" aria-live="polite" hidden></span>
		<span class="sadanalytics-onboarding-field-hint">
			<?php
			printf(
				wp_kses(
					/* translators: link to the Stripe dashboard API keys page */
					__( "<a href=\"https://dashboard.stripe.com/apikeys\" target=\"_blank\" rel=\"noopener noreferrer\">Get your Stripe API key</a>", 'sad-subscription-analytics' ),
					array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
				)
			);
			?>
		</span>
	</div>
</div>

<!-- Privacy reassurance pill -->
<div class="sadanalytics-onboarding-privacy">
	<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
		<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
	</svg>
	<span><?php echo esc_html( SadAnalytics_Provider_Stripe::connect_privacy_copy() ); ?></span>
</div>
