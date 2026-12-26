<?php
/**
 * Settings tab — General (Admin UI Redesign card style).
 *
 * Primary currency (read-only, detected), optional exchange-rate API key (shown
 * only when multiple currencies are detected), Trial Roles multi-select chips
 * (power the Dashboard's Trial -> paid conversion metric), and Debug mode;
 * at its foot, the plain line naming the separate plugin, with a link to its page.
 *
 * Variables inherited from settings-page.php:
 *   @var bool     $sadanalytics_multi_currency_detected
 *   @var string   $sadanalytics_freecurrencyapi_key
 *   @var string   $sadanalytics_majority_currency
 *   @var bool     $sadanalytics_debug_mode
 *   @var string[] $sadanalytics_selected_trial_roles           Selected role slugs (multi-select).
 *   @var array    $sadanalytics_eligible_trial_roles  Role slug => display name (capability-filtered).
 *   @var string[] $sadanalytics_referral_source_list      Admin-managed referral-source list (SadAnalytics_Referral_Source::get_list()).
 *   @var string[] $sadanalytics_exempt_accounts       Exempted-account email list (SadAnalytics_Exempt_Accounts::get_list()).
 *   @var int      $sadanalytics_target_mrr            Monthly recurring-revenue target in cents; 0 = unset.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_trial_roles      = isset( $sadanalytics_selected_trial_roles ) && is_array( $sadanalytics_selected_trial_roles ) ? $sadanalytics_selected_trial_roles : array();
$sadanalytics_referral_sources = isset( $sadanalytics_referral_source_list ) && is_array( $sadanalytics_referral_source_list ) ? $sadanalytics_referral_source_list : array();
?>
<div class="sadanalytics-set-wrap">
	<div class="sadanalytics-set-section sadanalytics-set-card">
		<div class="sadanalytics-set-card-pad">
			<div class="sadanalytics-set-h"><?php esc_html_e( 'General', 'sad-subscription-analytics' ); ?></div>
			<p class="sadanalytics-set-desc"><?php esc_html_e( 'Overview of your data environment and global plugin behaviour.', 'sad-subscription-analytics' ); ?></p>

			<div class="sadanalytics-set-row" style="grid-template-columns:1fr">
				<div class="sadanalytics-set-field" style="max-width:640px">
					<span class="sadanalytics-set-field-label"><?php esc_html_e( 'Primary currency', 'sad-subscription-analytics' ); ?></span>
					<div class="sadanalytics-set-readonly">
						<?php echo $sadanalytics_majority_currency ? esc_html( strtoupper( $sadanalytics_majority_currency ) ) : esc_html__( 'Not yet detected. Run a sync first.', 'sad-subscription-analytics' ); ?>
					</div>
					<span class="sadanalytics-set-field-hint"><?php esc_html_e( 'Detected automatically from your payment data after the first sync. Used as the display currency across all analytics.', 'sad-subscription-analytics' ); ?></span>
				</div>
			</div>

			<?php if ( $sadanalytics_multi_currency_detected ) : ?>
				<div class="sadanalytics-set-row" style="grid-template-columns:1fr">
					<div class="sadanalytics-set-field" style="max-width:640px">
						<span class="sadanalytics-set-field-label" id="sadanalytics-fx-key-label"><?php esc_html_e( 'Exchange rate API key', 'sad-subscription-analytics' ); ?></span>
						<?php if ( $sadanalytics_freecurrencyapi_key ) : ?>
							<div id="sadanalytics-fx-masked-row" class="sadanalytics-masked-key-row">
								<span class="sadanalytics-masked-key">••••••••••••••••</span>
								<button type="button" id="sadanalytics-change-fx-key" class="sadanalytics-plain-btn sadanalytics-link"><?php esc_html_e( 'Change key', 'sad-subscription-analytics' ); ?></button>
							</div>
							<div id="sadanalytics-fx-key-wrap" style="display:none;">
								<input type="text" id="sadanalytics-freecurrencyapi-key" name="freecurrencyapi_key" class="input" value="" autocomplete="off" spellcheck="false" style="max-width:420px" placeholder="<?php esc_attr_e( 'fca_live_…', 'sad-subscription-analytics' ); ?>">
							</div>
						<?php else : ?>
							<div id="sadanalytics-fx-key-wrap">
								<input type="text" id="sadanalytics-freecurrencyapi-key" name="freecurrencyapi_key" class="input" value="" autocomplete="off" spellcheck="false" style="max-width:420px" placeholder="<?php esc_attr_e( 'fca_live_…', 'sad-subscription-analytics' ); ?>">
							</div>
						<?php endif; ?>
						<span class="sadanalytics-set-field-hint">
							<?php
							echo wp_kses_post( sprintf(
								/* translators: %s: Link to freecurrencyapi.com. */
								__( 'Get a free key at %s. The free tier supports up to 5,000 requests/month, enough for daily syncs.', 'sad-subscription-analytics' ),
								'<a href="https://freecurrencyapi.com" target="_blank" rel="noopener noreferrer">freecurrencyapi.com</a>'
							) );
							?>
						</span>
					</div>
				</div>
			<?php endif; ?>

			<div class="sadanalytics-set-row" style="grid-template-columns:1fr">
				<div class="sadanalytics-set-field" style="max-width:640px">
					<span class="sadanalytics-set-field-label"><?php esc_html_e( 'Trial roles', 'sad-subscription-analytics' ); ?></span>
					<?php require __DIR__ . '/../partials/trial-roles-field.php'; ?>
					<span class="sadanalytics-set-field-hint">
						<?php
						echo wp_kses(
							/* translators: %s: "Trial → paid conversion" in bold. */
							sprintf( __( 'The WordPress role(s) that represent a free / trial member. Select one or more. They power the %s metric on your Dashboard. Roles with administrative capabilities are automatically excluded.', 'sad-subscription-analytics' ),
								'<b>' . esc_html__( 'Trial → paid conversion', 'sad-subscription-analytics' ) . '</b>'
							),
							array( 'b' => array() )
						);
						?>
					</span>
				</div>
			</div>

			<div class="sadanalytics-set-row" style="grid-template-columns:1fr">
				<div class="sadanalytics-set-field" style="max-width:640px">
					<span class="sadanalytics-set-field-label"><?php esc_html_e( 'Referral sources', 'sad-subscription-analytics' ); ?></span>
					<textarea id="sadanalytics-referral-sources" class="input" rows="5" spellcheck="false"><?php echo esc_textarea( implode( "\n", $sadanalytics_referral_sources ) ); ?></textarea>
					<span class="sadanalytics-set-field-hint"><?php esc_html_e( 'One per line. These are the options you can assign to a customer in the customer panel. Removing a line does not clear customers already tagged with it.', 'sad-subscription-analytics' ); ?></span>
				</div>
			</div>

			<div class="sadanalytics-set-row" style="grid-template-columns:1fr">
				<div class="sadanalytics-set-field" style="max-width:640px">
					<span class="sadanalytics-set-field-label"><?php esc_html_e( 'Exempted accounts', 'sad-subscription-analytics' ); ?></span>
					<textarea id="sadanalytics-exempt-accounts" class="input" rows="5" spellcheck="false" autocomplete="off"><?php echo esc_textarea( implode( "\n", isset( $sadanalytics_exempt_accounts ) && is_array( $sadanalytics_exempt_accounts ) ? $sadanalytics_exempt_accounts : array() ) ); ?></textarea>
					<span class="sadanalytics-set-field-hint"><?php esc_html_e( 'One email per line. Everything the plugin holds for these accounts is removed and they are skipped by every sync. If you want to include transactions from an email address in this list again, remove the email and manually run a full sync from Settings. If any line is not a valid email address, clicking Save changes saves nothing until you fix it.', 'sad-subscription-analytics' ); ?></span>
				</div>
			</div>

			<div class="sadanalytics-set-row" style="grid-template-columns:1fr">
				<div class="sadanalytics-set-field" style="max-width:640px">
					<span class="sadanalytics-set-field-label"><?php esc_html_e( 'Target MRR', 'sad-subscription-analytics' ); ?></span>
					<input type="text" id="sadanalytics-target-mrr" class="input" inputmode="decimal" autocomplete="off" spellcheck="false" style="max-width:220px" value="<?php echo esc_attr( sadanalytics_cents_to_input_value( $sadanalytics_target_mrr, sadanalytics_get_majority_currency() ) ); ?>" placeholder="<?php esc_attr_e( '0.00', 'sad-subscription-analytics' ); ?>">
					<span class="sadanalytics-set-field-hint"><?php esc_html_e( 'Your monthly recurring revenue goal. Shown on the Dashboard as a gap-to-target. Set 0 to hide.', 'sad-subscription-analytics' ); ?></span>
				</div>
			</div>

			<div class="sadanalytics-set-divider">
				<div style="display:flex; align-items:flex-start; gap:16px;">
					<label class="sadanalytics-toggle">
						<input type="checkbox" id="sadanalytics-debug-mode" name="debug_mode" <?php checked( $sadanalytics_debug_mode ); ?>>
						<span class="sadanalytics-toggle-track"></span>
					</label>
					<div>
						<div style="font-weight:600;color:var(--sadanalytics-ink-900)"><?php esc_html_e( 'Debug mode', 'sad-subscription-analytics' ); ?></div>
						<p class="sadanalytics-set-field-hint"><?php esc_html_e( 'Log provider API errors and sync diagnostics to the PHP error log. Disable in production to keep logs clean.', 'sad-subscription-analytics' ); ?></p>
					</div>
				</div>
			</div>
		</div>
	</div>

	<p class="sadanalytics-set-desc">
		<?php esc_html_e( 'Sad Subscription Analytics Pro is a separate paid plugin that adds CSV export, an upcoming payments report, manual payments, access control and membership-plugin connectors.', 'sad-subscription-analytics' ); ?>
		<a href="<?php echo esc_url( sadanalytics_pro_url() ); ?>"><?php esc_html_e( 'About Sad Subscription Analytics Pro', 'sad-subscription-analytics' ); ?></a>
	</p>
</div>
