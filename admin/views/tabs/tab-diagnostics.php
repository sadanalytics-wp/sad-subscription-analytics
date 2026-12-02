<?php
/**
 * Settings tab -- Diagnostics (Stage 2.4). Grouped error list and Clear button.
 *
 * Reads the last 100 grouped error records from SadAnalytics_Error_Store (if available)
 * and renders them in a WP widefat table with level, message, file location,
 * occurrence count, and last-seen timestamp.
 *
 * The Sentry opt-in toggle is appended to this file in Stage 2.5.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_errors   = class_exists( 'SadAnalytics_Error_Store' ) ? SadAnalytics_Error_Store::get_grouped( 100 ) : array();
$sadanalytics_date_fmt = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

// Stage 2.5 — error-reporting (Sentry) opt-in. Defaults to SADANALYTICS_BETA_MODE (false in
// the public build) when the setting has never been saved. Persisted via the shared Settings save flow; the
// save handler reads the checkbox state by id, so no hidden companion input is needed.
$sadanalytics_settings_opt   = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
$sadanalytics_beta_default   = defined( 'SADANALYTICS_BETA_MODE' ) ? (bool) SADANALYTICS_BETA_MODE : false;
$sadanalytics_report_enabled = isset( $sadanalytics_settings_opt[ SadAnalytics_Sentry_Reporter::SETTING_KEY ] ) ? (bool) $sadanalytics_settings_opt[ SadAnalytics_Sentry_Reporter::SETTING_KEY ] : $sadanalytics_beta_default;
?>
<div class="sadanalytics-set-wrap">
	<div class="sadanalytics-set-section sadanalytics-set-card">
		<div class="sadanalytics-set-card-pad">
			<div class="sadanalytics-set-h"><?php esc_html_e( 'Error reporting', 'sad-subscription-analytics' ); ?></div>
			<p class="sadanalytics-set-desc"><?php esc_html_e( 'Send a copy of errors that happen inside this plugin to the developer, to help fix them faster. Off by default. Before a report is sent, email addresses, your payment provider\'s secret keys and account ID, and this server\'s WordPress and plugin folder paths are removed from its text, and fields named for personal details or secrets (such as names, phone numbers and passwords) are blanked.', 'sad-subscription-analytics' ); ?></p>

			<div class="sadanalytics-set-divider" style="margin-top:20px;border-top:0;padding-top:0;">
				<div style="display:flex; align-items:flex-start; gap:16px;">
					<label class="sadanalytics-toggle">
						<input type="checkbox" id="sadanalytics-error-reporting" name="error_reporting_enabled" value="1" <?php checked( $sadanalytics_report_enabled ); ?>>
						<span class="sadanalytics-toggle-track"></span>
					</label>
					<div>
						<div style="font-weight:600;color:var(--sadanalytics-ink-900)"><?php esc_html_e( 'Send error reports to the developer', 'sad-subscription-analytics' ); ?></div>
						<p class="sadanalytics-set-field-hint"><?php esc_html_e( 'A report holds the error message, where in the plugin it happened, what the plugin was doing, and the plugin and PHP versions. It can quote an ID from your payment provider, such as a customer or subscription ID.', 'sad-subscription-analytics' ); ?></p>
					</div>
				</div>
			</div>
		</div>
	</div>

	<div class="sadanalytics-set-section sadanalytics-set-card">
		<div class="sadanalytics-set-card-pad">
			<div class="sadanalytics-set-h"><?php esc_html_e( 'Data removal', 'sad-subscription-analytics' ); ?></div>
			<p class="sadanalytics-set-desc"><?php esc_html_e( 'Control whether plugin data is removed when the plugin is deleted.', 'sad-subscription-analytics' ); ?></p>

			<div class="sadanalytics-set-divider" style="margin-top:20px;border-top:0;padding-top:0;">
				<div style="display:flex; align-items:flex-start; gap:16px;">
					<label class="sadanalytics-toggle">
						<input type="checkbox" id="sadanalytics-delete-data-on-uninstall" name="delete_data_on_uninstall" value="1" <?php checked( ! empty( $sadanalytics_settings_opt['delete_data_on_uninstall'] ) ); ?>>
						<span class="sadanalytics-toggle-track"></span>
					</label>
					<div>
						<div style="font-weight:600;color:var(--sadanalytics-ink-900)"><?php esc_html_e( 'Remove all SadAnalytics data when the plugin is deleted', 'sad-subscription-analytics' ); ?></div>
						<p class="sadanalytics-set-field-hint"><?php esc_html_e( 'Off by default. When on, deleting the plugin permanently drops all SadAnalytics tables and settings, and they cannot be recovered.', 'sad-subscription-analytics' ); ?></p>
					</div>
				</div>
			</div>
		</div>
	</div>

	<?php
	// Freemius's Account page is kept out of the SadAnalytics menu (see the plugin file's
	// SDK bootstrap), so it is linked from here. Only a site connected to Freemius has one.
	$sadanalytics_account_url = SadAnalytics_Freemius::account_url();
	if ( '' !== $sadanalytics_account_url ) :
		?>
		<div class="sadanalytics-set-section sadanalytics-set-card">
			<div class="sadanalytics-set-card-pad">
				<div class="sadanalytics-set-h"><?php esc_html_e( 'Account', 'sad-subscription-analytics' ); ?></div>
				<p class="sadanalytics-set-desc"><?php esc_html_e( 'This site is connected to Freemius. Your account page shows your account details and lets you disconnect this site. The Opt Out or Opt In link under Sad Subscription Analytics on the Plugins page changes what this site shares. Even so, while this site stays connected, Freemius still receives this plugin\'s version, the Freemius code\'s version, whether the plugin is active and the site\'s web address each time the plugin is activated or updated, and it is told when the plugin is deactivated. Disconnecting the site stops this.', 'sad-subscription-analytics' ); ?></p>

				<div class="sadanalytics-set-divider" style="margin-top:20px;border-top:0;padding-top:0;">
					<a class="sadanalytics-plain-btn" href="<?php echo esc_url( $sadanalytics_account_url ); ?>"><?php esc_html_e( 'Open account page', 'sad-subscription-analytics' ); ?></a>
				</div>
			</div>
		</div>
	<?php endif; ?>

	<div class="sadanalytics-set-section sadanalytics-set-card">
		<div class="sadanalytics-set-card-pad">
			<div class="sadanalytics-set-h"><?php esc_html_e( 'Diagnostics', 'sad-subscription-analytics' ); ?></div>
			<p class="sadanalytics-set-desc"><?php esc_html_e( 'Recent errors captured inside Sad Subscription Analytics. Other plugins and WordPress core are not affected by this list.', 'sad-subscription-analytics' ); ?></p>

			<?php if ( empty( $sadanalytics_errors ) ) : ?>
				<p class="sadanalytics-u-muted"><?php esc_html_e( 'No errors recorded. Nice and quiet.', 'sad-subscription-analytics' ); ?></p>
			<?php else : ?>
				<table class="widefat striped sadanalytics-diag-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Level', 'sad-subscription-analytics' ); ?></th>
							<th><?php esc_html_e( 'Message', 'sad-subscription-analytics' ); ?></th>
							<th><?php esc_html_e( 'Location', 'sad-subscription-analytics' ); ?></th>
							<th><?php esc_html_e( 'Count', 'sad-subscription-analytics' ); ?></th>
							<th><?php esc_html_e( 'Last seen', 'sad-subscription-analytics' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $sadanalytics_errors as $sadanalytics_err ) :
							$sadanalytics_file = (string) $sadanalytics_err['file'];
							// Show only the plugin-relative path to keep the column readable.
							$sadanalytics_rel  = ( '' !== $sadanalytics_file && defined( 'SADANALYTICS_PLUGIN_DIR' ) && 0 === strpos( $sadanalytics_file, SADANALYTICS_PLUGIN_DIR ) )
								? substr( $sadanalytics_file, strlen( SADANALYTICS_PLUGIN_DIR ) )
								: $sadanalytics_file;
							$sadanalytics_last = strtotime( (string) $sadanalytics_err['last_seen'] );
							?>
							<tr>
								<td><span class="sadanalytics-diag-level sadanalytics-diag-<?php echo esc_attr( $sadanalytics_err['level'] ); ?>"><?php echo esc_html( $sadanalytics_err['level'] ); ?></span></td>
								<td><?php echo esc_html( $sadanalytics_err['message'] ); ?></td>
								<td><code><?php echo esc_html( $sadanalytics_rel ); ?><?php echo (int) $sadanalytics_err['line'] > 0 ? esc_html( ':' . (int) $sadanalytics_err['line'] ) : ''; ?></code></td>
								<td><?php echo esc_html( number_format_i18n( (int) $sadanalytics_err['occurrences'] ) ); ?></td>
								<td><?php echo $sadanalytics_last ? esc_html( date_i18n( $sadanalytics_date_fmt, $sadanalytics_last ) ) : ''; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<p class="sadanalytics-diag-actions">
					<button type="button" class="sadanalytics-plain-btn" id="sadanalytics-clear-errors"><?php esc_html_e( 'Clear all errors', 'sad-subscription-analytics' ); ?></button>
					<span id="sadanalytics-clear-errors-status" class="sadanalytics-u-muted"></span>
				</p>
			<?php endif; ?>
		</div>
	</div>
</div>
