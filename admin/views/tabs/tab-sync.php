<?php
/**
 * Settings tab — Data Sync (Admin UI Redesign card style).
 *
 * Sync frequency, historical limit, pattern detection toggle, and the manual
 * sync trigger with progress bar. All control ids are preserved so the
 * admin-settings.js sync/progress wiring is unchanged.
 *
 * Variables inherited from settings-page.php:
 *   @var string $sadanalytics_sync_frequency
 *   @var int    $sadanalytics_historical_sync_months
 *   @var bool   $sadanalytics_pattern_detection_enabled
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="sadanalytics-set-wrap">
	<div class="sadanalytics-set-section sadanalytics-set-card">
		<div class="sadanalytics-set-card-pad">
			<div class="sadanalytics-set-h"><?php esc_html_e( 'Data Sync', 'sad-subscription-analytics' ); ?></div>
			<p class="sadanalytics-set-desc"><?php esc_html_e( 'Configure how and when subscription data is pulled from your connected providers.', 'sad-subscription-analytics' ); ?></p>

			<div class="sadanalytics-set-row">
				<div class="sadanalytics-set-field">
					<label class="sadanalytics-set-field-label" for="sadanalytics-sync-frequency"><?php esc_html_e( 'Sync frequency', 'sad-subscription-analytics' ); ?></label>
					<select id="sadanalytics-sync-frequency" name="sync_frequency" class="sadanalytics-select">
						<?php foreach ( SadAnalytics_Core::allowed_sync_frequencies() as $sadanalytics_slug => $sadanalytics_label ) : ?>
							<option value="<?php echo esc_attr( $sadanalytics_slug ); ?>" <?php selected( $sadanalytics_sync_frequency, $sadanalytics_slug ); ?>><?php echo esc_html( $sadanalytics_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="sadanalytics-set-field-hint"><?php esc_html_e( 'How often background syncs run automatically.', 'sad-subscription-analytics' ); ?></span>
				</div>

				<div class="sadanalytics-set-field">
					<label class="sadanalytics-set-field-label" for="sadanalytics-historical-limit"><?php esc_html_e( 'How far back to sync', 'sad-subscription-analytics' ); ?></label>
					<select id="sadanalytics-historical-limit" name="historical_sync_months" class="sadanalytics-select">
						<?php foreach ( SadAnalytics_Sync_Settings::historical_months_options() as $sadanalytics_months => $sadanalytics_label ) : ?>
							<option value="<?php echo esc_attr( $sadanalytics_months ); ?>" <?php selected( $sadanalytics_historical_sync_months, $sadanalytics_months ); ?>><?php echo esc_html( $sadanalytics_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="sadanalytics-set-field-hint"><?php esc_html_e( 'Applies to every full sync: the first one, Sync now and the monthly re-sync.', 'sad-subscription-analytics' ); ?></span>
				</div>
			</div>

			<div class="sadanalytics-set-divider" style="display:flex;align-items:flex-start;gap:16px;">
				<label class="sadanalytics-toggle">
					<input type="checkbox" id="sadanalytics-pattern-detection" name="pattern_detection_enabled" <?php checked( $sadanalytics_pattern_detection_enabled ); ?>>
					<span class="sadanalytics-toggle-track"></span>
				</label>
				<div>
					<div style="font-weight:600;color:var(--sadanalytics-ink-900)"><?php esc_html_e( 'Pattern detection', 'sad-subscription-analytics' ); ?></div>
					<p class="sadanalytics-set-field-hint"><?php esc_html_e( 'Detect recurring payments that do not use native subscriptions.', 'sad-subscription-analytics' ); ?></p>
				</div>
			</div>

			<div class="sadanalytics-set-divider">
				<span class="sadanalytics-set-field-label"><?php esc_html_e( 'Manual sync', 'sad-subscription-analytics' ); ?></span>
				<div class="sadanalytics-sync-manual-row" style="margin-top:10px">
					<button type="button" id="sadanalytics-manual-sync" class="sadanalytics-plain-btn sadanalytics-primary" disabled>
						<svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true">
							<path d="M21 2v6h-6M3 22v-6h6M3 11a9 9 0 0115-6.7L21 8M21 13a9 9 0 01-15 6.7L3 16"/>
						</svg>
						<?php esc_html_e( 'Sync now', 'sad-subscription-analytics' ); ?>
					</button>
					<button type="button" id="sadanalytics-cancel-sync" class="sadanalytics-plain-btn" style="display:none">
						<?php esc_html_e( 'Cancel sync', 'sad-subscription-analytics' ); ?>
					</button>
				</div>
				<div class="sadanalytics-progress-wrap" id="sadanalytics-sync-progress">
					<p class="sadanalytics-progress-label">
						<span id="sadanalytics-progress-count" data-sadanalytics-sync-count>0</span>
						<?php esc_html_e( 'records processed', 'sad-subscription-analytics' ); ?>
					</p>
					<div class="sadanalytics-progress-track">
						<div class="sadanalytics-progress-fill" id="sadanalytics-progress-fill"></div>
					</div>
					<p class="sadanalytics-progress-label" id="sadanalytics-progress-text"></p>
				</div>
			</div>
		</div>
	</div>
</div>
