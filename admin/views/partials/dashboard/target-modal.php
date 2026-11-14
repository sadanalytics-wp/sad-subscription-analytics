<?php
/**
 * Dashboard hero — Target MRR modal (set / change / clear the target).
 *
 * Opened by the hero's "Set a target" link or its gap-to-target caption
 * (data-sadanalytics-target-open, hero.php), wired in admin-dashboard.js. Rendered as a
 * page-level sibling AFTER `.sadanalytics-shell` closes -- the same placement precedent
 * as the Manual Payments modals (admin/views/manual-page.php includes its
 * modal partials after `.sadanalytics-shell` closes too, still inside `.wrap`) -- which
 * is why `.sadanalytics-target-modal` must ALSO be added to admin-components.css's
 * form-control `:is(...)` scope lists alongside `.sadanalytics-onboarding-modal` /
 * `.sadanalytics-manual-modal`, or its input renders unstyled.
 *
 * Posts the shared SadAnalytics_Ajax_Handler::ACTION_SAVE_TARGET_MRR endpoint (Task 17)
 * WITHOUT the `onboarding` flag (that flag is the wizard step's path, Task 18),
 * then reloads the page on success so the hero re-renders server-side --
 * matches the Manual page's postReload convention and avoids a client-side
 * duplicate of sadanalytics_render_target_gap()'s formatting.
 *
 * Expects in scope (set earlier in dashboard-page.php's top-level script,
 * before this include -- an `include` shares the caller's variable scope, so
 * these are still visible here without being re-passed):
 *   $sadanalytics_target_mrr   : int    Current target in cents; 0 = unset.
 *   $sadanalytics_dash_currency: string ISO 4217 currency code (majority currency).
 *
 * @package Sad_Subscription_Analytics
 * @since 1.2.30
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_tm_target = isset( $sadanalytics_target_mrr ) ? (int) $sadanalytics_target_mrr : 0;
$sadanalytics_tm_cur    = isset( $sadanalytics_dash_currency ) ? (string) $sadanalytics_dash_currency : sadanalytics_get_majority_currency();
// Prefilled major-unit value via the shared editable-money formatter, also used
// by the Settings > General "Target MRR" field (tab-general.php). Scaled by the
// SAME currency the amount is stored and compared in, so the field round-trips
// losslessly on a zero-decimal site instead of showing a hundredth of the target.
$sadanalytics_tm_value = ( $sadanalytics_tm_target > 0 ) ? sadanalytics_cents_to_input_value( $sadanalytics_tm_target, $sadanalytics_tm_cur ) : '';
?>
<div id="sadanalytics-target-modal" class="sadanalytics-target-modal" role="dialog" aria-modal="true" aria-labelledby="sadanalytics-target-modal-title" hidden>
	<div class="sadanalytics-target-modal-backdrop" data-sadanalytics-target-close></div>
	<div class="sadanalytics-target-modal-panel">
		<div class="sadanalytics-target-modal-header">
			<span id="sadanalytics-target-modal-title" class="sadanalytics-target-modal-title"><?php esc_html_e( 'Set your MRR target', 'sad-subscription-analytics' ); ?></span>
			<button type="button" class="sadanalytics-target-modal-close" data-sadanalytics-target-close aria-label="<?php esc_attr_e( 'Close', 'sad-subscription-analytics' ); ?>">
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/shared/close-icon.php'; ?>
			</button>
		</div>
		<div class="sadanalytics-target-modal-body">
			<p class="sadanalytics-target-modal-lead">
				<?php esc_html_e( 'Pick the monthly recurring revenue you are aiming for. SadAnalytics shows the gap on your Dashboard. Leave it blank (or 0) and save to remove the target.', 'sad-subscription-analytics' ); ?>
			</p>
			<div class="sadanalytics-set-field">
				<label class="sadanalytics-set-field-label" for="sadanalytics-target-modal-input"><?php esc_html_e( 'Monthly target', 'sad-subscription-analytics' ); ?></label>
				<input type="text"
					id="sadanalytics-target-modal-input"
					class="input"
					inputmode="decimal"
					autocomplete="off"
					spellcheck="false"
					value="<?php echo esc_attr( $sadanalytics_tm_value ); ?>"
					placeholder="<?php esc_attr_e( '0.00', 'sad-subscription-analytics' ); ?>">
				<span class="sadanalytics-set-field-hint">
					<?php
					echo esc_html( sprintf(
						/* translators: %s: currency code, e.g. USD */
						__( 'Amount in %s.', 'sad-subscription-analytics' ),
						$sadanalytics_tm_cur
					) );
					?>
				</span>
			</div>
			<div class="sadanalytics-target-modal-error" data-sadanalytics-target-error role="alert" aria-live="assertive" hidden></div>
		</div>
		<div class="sadanalytics-target-modal-footer">
			<button type="button" class="sadanalytics-btn" data-sadanalytics-target-close><?php esc_html_e( 'Cancel', 'sad-subscription-analytics' ); ?></button>
			<button type="button" class="sadanalytics-btn sadanalytics-btn-primary" data-sadanalytics-target-save><?php esc_html_e( 'Save target', 'sad-subscription-analytics' ); ?></button>
		</div>
	</div>
</div>
