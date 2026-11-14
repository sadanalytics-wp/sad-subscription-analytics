<?php
/**
 * Settings tab — Email Digest (Admin UI Redesign card style).
 *
 * Enable toggle, recipient addresses, send day/hour, Test Send / Preview, the
 * next-scheduled callout, and the preview modal. All control ids are preserved
 * so the admin-email-digest.js wiring is unchanged.
 *
 * Variables inherited from settings-page.php:
 *   @var bool   $sadanalytics_digest_enabled
 *   @var string $sadanalytics_digest_recipient
 *   @var int    $sadanalytics_digest_day
 *   @var int    $sadanalytics_digest_hour
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_next_scheduled  = wp_next_scheduled( SadAnalytics_Email_Digest::CRON_HOOK );
$sadanalytics_retry_scheduled = wp_next_scheduled( SadAnalytics_Email_Digest::RETRY_CRON_HOOK );
$sadanalytics_day_names       = array(
	1 => __( 'Monday',    'sad-subscription-analytics' ),
	2 => __( 'Tuesday',   'sad-subscription-analytics' ),
	3 => __( 'Wednesday', 'sad-subscription-analytics' ),
	4 => __( 'Thursday',  'sad-subscription-analytics' ),
	5 => __( 'Friday',    'sad-subscription-analytics' ),
	6 => __( 'Saturday',  'sad-subscription-analytics' ),
	7 => __( 'Sunday',    'sad-subscription-analytics' ),
);
?>
<div class="sadanalytics-set-wrap">
	<div class="sadanalytics-set-section sadanalytics-set-card">
		<div class="sadanalytics-set-card-pad">

			<div style="display:flex;align-items:flex-start;gap:16px;">
				<div style="flex:1;min-width:0;">
					<div class="sadanalytics-set-h"><?php esc_html_e( 'Email Digest', 'sad-subscription-analytics' ); ?></div>
					<p class="sadanalytics-set-desc"><?php esc_html_e( 'Receive a weekly summary of your subscription metrics delivered straight to your inbox.', 'sad-subscription-analytics' ); ?></p>
				</div>
				<label class="sadanalytics-toggle">
					<input type="checkbox" id="sadanalytics-digest-enabled" name="digest_enabled" <?php checked( $sadanalytics_digest_enabled ); ?>>
					<span class="sadanalytics-toggle-track"></span>
				</label>
			</div>

			<?php
			sadanalytics_notice( array(
				'notice_id'   => SadAnalytics_Notice::ID_DIGEST_NO_RECIPIENT,
				'type'        => 'warning',
				'message'     => __( 'Enter at least one email address to receive the digest.', 'sad-subscription-analytics' ),
				'dismissible' => false,
			) );
			?>

			<div class="sadanalytics-set-row">
				<div class="sadanalytics-set-field">
					<label class="sadanalytics-set-field-label" for="sadanalytics-digest-recipient"><?php esc_html_e( 'Recipient emails', 'sad-subscription-analytics' ); ?></label>
					<?php
					// ⚠ THE PLACEHOLDER IS AN EXAMPLE, NOT THE ADMIN ADDRESS. It used
					// to be get_option( 'admin_email' ), which showed a real address
					// in the greyed-out slot that means "nothing is stored here" --
					// so an empty field looked like the admin was still going to get
					// it. Since 1.2.36 only stored addresses are mailed.
					//
					// ⚠ THIS DOES NOT MEAN THE ADMIN IS NEVER A RECIPIENT.
					// SadAnalytics_Activator::set_default_options() still seeds
					// digest_recipient FROM admin_email, so a fresh install really
					// does mail the admin -- as a stored, deletable value shown in
					// the box above, which is the whole point. @since 1.2.36
					?>
					<input type="text" id="sadanalytics-digest-recipient" name="digest_recipient" class="input" value="<?php echo esc_attr( $sadanalytics_digest_recipient ); ?>" autocomplete="off" placeholder="<?php esc_attr_e( 'name@example.com, name2@example.com', 'sad-subscription-analytics' ); ?>">
					<span class="sadanalytics-set-field-hint"><?php esc_html_e( 'Comma-separated email addresses. Only the addresses listed here receive the digest.', 'sad-subscription-analytics' ); ?></span>
				</div>

				<div class="sadanalytics-set-field">
					<label class="sadanalytics-set-field-label" for="sadanalytics-digest-day"><?php esc_html_e( 'Send day', 'sad-subscription-analytics' ); ?></label>
					<select id="sadanalytics-digest-day" name="digest_day" class="sadanalytics-select">
						<?php
						foreach ( $sadanalytics_day_names as $sadanalytics_value => $sadanalytics_label ) {
							printf( '<option value="%d" %s>%s</option>', (int) $sadanalytics_value, selected( $sadanalytics_digest_day, $sadanalytics_value, false ), esc_html( $sadanalytics_label ) );
						}
						?>
					</select>
					<span class="sadanalytics-set-field-hint"><?php esc_html_e( 'Day of the week on which the digest is sent.', 'sad-subscription-analytics' ); ?></span>
				</div>
			</div>

			<div class="sadanalytics-set-row" style="grid-template-columns:1fr">
				<div class="sadanalytics-set-field" style="max-width:360px">
					<label class="sadanalytics-set-field-label" for="sadanalytics-digest-hour"><?php esc_html_e( 'Send hour (site timezone)', 'sad-subscription-analytics' ); ?></label>
					<select id="sadanalytics-digest-hour" name="digest_hour" class="sadanalytics-select">
						<?php
						for ( $sadanalytics_h = 0; $sadanalytics_h <= 23; $sadanalytics_h++ ) {
							printf( '<option value="%d" %s>%02d:00</option>', (int) $sadanalytics_h, selected( $sadanalytics_digest_hour, $sadanalytics_h, false ), (int) $sadanalytics_h );
						}
						?>
					</select>
					<span class="sadanalytics-set-field-hint"><?php esc_html_e( 'Time of day (site timezone) when the digest email is dispatched.', 'sad-subscription-analytics' ); ?></span>
				</div>
			</div>

			<div class="sadanalytics-digest-actions" style="margin-top:22px">
				<button type="button" id="sadanalytics-digest-send-test" class="sadanalytics-plain-btn">
					<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 00-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 01-3.4 0"/></svg>
					<?php esc_html_e( 'Send test email now', 'sad-subscription-analytics' ); ?>
				</button>
				<button type="button" id="sadanalytics-digest-preview" class="sadanalytics-plain-btn sadanalytics-link">
					<?php esc_html_e( 'Preview content', 'sad-subscription-analytics' ); ?>
				</button>
			</div>

			<?php if ( $sadanalytics_next_scheduled || $sadanalytics_retry_scheduled ) : ?>
			<div class="sadanalytics-digest-scheduled-callout">
				<?php if ( $sadanalytics_next_scheduled ) : ?>
				<span class="sadanalytics-digest-next-label"><?php esc_html_e( 'Next scheduled:', 'sad-subscription-analytics' ); ?></span>
				<span class="sadanalytics-digest-next-value" data-timestamp="<?php echo esc_attr( (string) $sadanalytics_next_scheduled ); ?>"><?php echo esc_html( date_i18n( 'D M j · g:i A', $sadanalytics_next_scheduled ) ); ?></span>
				<?php endif; ?>
				<?php if ( $sadanalytics_retry_scheduled ) : ?>
				<span class="sadanalytics-digest-retry-label">&middot; <?php esc_html_e( 'Retry pending:', 'sad-subscription-analytics' ); ?></span>
				<span class="sadanalytics-digest-retry-value" data-timestamp="<?php echo esc_attr( (string) $sadanalytics_retry_scheduled ); ?>"><?php echo esc_html( date_i18n( 'D M j · g:i A', $sadanalytics_retry_scheduled ) ); ?></span>
				<?php endif; ?>
			</div>
			<?php endif; ?>

		</div>
	</div>
</div>

<!-- Preview modal (hidden until Preview button is clicked) -->
<div id="sadanalytics-digest-preview-modal" class="sadanalytics-digest-preview-modal" role="dialog" aria-modal="true" aria-labelledby="sadanalytics-digest-preview-title" hidden>
	<div class="sadanalytics-digest-preview-backdrop"></div>
	<div class="sadanalytics-digest-preview-panel">
		<div class="sadanalytics-digest-preview-header">
			<span id="sadanalytics-digest-preview-title" class="sadanalytics-digest-preview-title"><?php esc_html_e( 'Digest Preview', 'sad-subscription-analytics' ); ?></span>
			<button type="button" class="sadanalytics-digest-preview-close" aria-label="<?php esc_attr_e( 'Close preview', 'sad-subscription-analytics' ); ?>">
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/shared/close-icon.php'; ?>
			</button>
		</div>
		<iframe id="sadanalytics-digest-preview-iframe" class="sadanalytics-digest-preview-iframe" title="<?php esc_attr_e( 'Email digest preview', 'sad-subscription-analytics' ); ?>" sandbox="allow-same-origin"></iframe>
	</div>
</div>
