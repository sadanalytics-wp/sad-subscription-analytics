<?php
/**
 * Settings page template.
 *
 * ⚠ THE TAB ROSTER IS NOT LISTED HERE, DELIBERATELY. This docblock used to
 * enumerate it and had rotted to FIVE while the page rendered SEVEN -- two tabs
 * were added and the prose was not. SadAnalytics_Admin_Pages::settings_tabs()
 * is the roster: every panel this page can activate is a key in it, plus General,
 * which is the default the lookup falls through to rather than a key of its own.
 * Read it there; a second copy here can only drift again.
 *
 * @package Sad_Subscription_Analytics
 * @var array $sadanalytics_settings Plugin settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! isset( $sadanalytics_settings ) ) {
	return;
}

// General tab.
$sadanalytics_majority_currency       = $sadanalytics_settings['majority_currency']               ?? '';
$sadanalytics_debug_mode              = (bool) ( $sadanalytics_settings['debug_mode']                      ?? false );
$sadanalytics_multi_currency_detected = ! empty( $sadanalytics_settings['multi_currency_detected'] );
$sadanalytics_freecurrencyapi_key     = $sadanalytics_settings['freecurrencyapi_key']              ?? '';
$sadanalytics_selected_trial_roles             = sadanalytics_get_trial_roles(); // selected role slugs (multi).
$sadanalytics_eligible_trial_roles    = sadanalytics_get_eligible_trial_roles();
// Admin-managed referral-source list. Always read via get_list() -- never
// get_option( SadAnalytics_Referral_Source::OPTION ) directly (see the class docblock:
// the option row does not exist on a site that upgraded in place).
$sadanalytics_referral_source_list        = SadAnalytics_Referral_Source::get_list();
$sadanalytics_exempt_accounts         = SadAnalytics_Exempt_Accounts::get_list();
$sadanalytics_target_mrr              = (int) ( $sadanalytics_settings['target_mrr'] ?? 0 );

// Data Sync tab.
$sadanalytics_sync_frequency            = $sadanalytics_settings['sync_frequency']                    ?? 'daily';
$sadanalytics_historical_sync_months    = SadAnalytics_Sync_Settings::get_historical_months();
$sadanalytics_pattern_detection_enabled = (bool) ( $sadanalytics_settings['pattern_detection_enabled']         ?? true );

// Email Digest tab.
$sadanalytics_digest_enabled   = (bool) ( $sadanalytics_settings['digest_enabled']    ?? false );
// ⚠ THE DEFAULT HERE IS '', NOT get_option( 'admin_email' ). It fires only when
// the key is ABSENT, which the activator's seed normally prevents; what it stops
// is the field inventing an address the stored setting does not hold, on the one
// install where that seed never ran. @since 1.2.36
$sadanalytics_digest_recipient = $sadanalytics_settings['digest_recipient'] ?? '';
$sadanalytics_digest_day       = (int) ( $sadanalytics_settings['digest_day']  ?? 1 );
$sadanalytics_digest_hour      = (int) ( $sadanalytics_settings['digest_hour'] ?? 8 );
?>

<div class="wrap sadanalytics-settings-wrap">

	<?php
	if ( ! $sadanalytics_is_configured ) :
		// Phase 13 M3 — replaces the old .sadanalytics-config-banner block. JS hash-deep-link
		// handler in admin-settings.js now targets [data-notice-id="not_configured"] a.
		$sadanalytics_not_configured_msg = sprintf(
			wp_kses(
				// ⚠ THE RULE FOR TRANSLATORS COMMENTS, AND THIS IS THE ONLY PLACE
				// IT IS WRITTEN DOWN. Put it directly above __(), never above the
				// wp_kses() or sprintf() wrapping it: string extractors attach a
				// comment to the gettext call that IMMEDIATELY follows, so an
				// intervening call can send it nowhere and translators then get
				// the string with no explanation of its placeholder.
				//
				// ⚠ NOT UNIVERSALLY FOLLOWED HERE, AND THAT IS RECORDED RATHER
				// THAN CLAIMED FIXED. A sweep of admin/ + includes/ found sites
				// whose comment sits above an enclosing `echo esc_html( sprintf(`
				// instead. Whether those actually lose the comment depends on the
				// extractor and was NOT tested, so they are neither corrected nor
				// pronounced broken here. Reproduce with a scan for "translators:"
				// asserting the next non-blank line is a gettext call.
				//
				// This lived on the digest template's footer until 1.2.36, which
				// deleted it along with the construct it described.
				// @since 1.2.36 Rehomed here.
				/* translators: %s: link to Payment Providers settings tab */
				__( 'Sad Subscription Analytics needs to be configured. %s to connect your payment provider.', 'sad-subscription-analytics' ),
				array( 'a' => array( 'href' => array() ) )
			),
			'<a href="' . esc_url( sadanalytics_settings_url( 'providers' ) ) . '">' . esc_html__( 'Go to Settings', 'sad-subscription-analytics' ) . '</a>'
		);
		sadanalytics_notice( array(
			'notice_id'  => SadAnalytics_Notice::ID_NOT_CONFIGURED,
			'type'       => 'warning',
			'message'    => $sadanalytics_not_configured_msg,
			'allow_html' => true,
		) );
	endif;
	?>

	<?php
	// Persistent SadAnalytics header partial. The settings sub-tabs now live in the
	// header's contextual sub-nav (Admin UI Redesign); the in-page tab strip
	// is gone. The active sub-leaf + active panel both derive from ?tab so a
	// deep link lands on the right panel without JS.
	// ⚠ No count here, on purpose: this comment carried one and it had rotted,
	// which is the exact failure this file's docblock warns about. The roster
	// is SadAnalytics_Admin_Pages::settings_tabs(), which the header reads too.
	$sadanalytics_active_tab = 'settings';
	include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/sadanalytics-header.php';

	// The header just set $sadanalytics_settings_tabs from the nav model it rendered,
	// so the panel opened here is the leaf it highlighted. Built here only if it
	// did not (it always does on this page, whose leaf is in the settings group).
	if ( empty( $sadanalytics_settings_tabs ) ) {
		$sadanalytics_settings_tabs = SadAnalytics_Admin_Pages::settings_tabs();
	}
	$sadanalytics_settings_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$sadanalytics_active_panel = isset( $sadanalytics_settings_tabs[ $sadanalytics_settings_tab ] ) ? $sadanalytics_settings_tabs[ $sadanalytics_settings_tab ]['panel'] : SadAnalytics_Admin_Pages::SETTINGS_PANEL_GENERAL;
	?>

	<div class="sadanalytics-settings-page">

		<header class="sadanalytics-report-head">
			<div class="sadanalytics-page-caption"><?php esc_html_e( 'Settings', 'sad-subscription-analytics' ); ?></div>
			<h1 class="sadanalytics-page-title"><?php esc_html_e( 'Settings', 'sad-subscription-analytics' ); ?></h1>
			<p class="sadanalytics-page-sub"><?php esc_html_e( 'Configuration for how SadAnalytics connects, syncs, and reports back.', 'sad-subscription-analytics' ); ?></p>
		</header>

		<!-- ── Panels (driven by the header sub-nav, admin-settings.js) ──── -->
		<div class="sadanalytics-panels">

			<!-- General -->
			<div id="sadanalytics-panel-general" class="sadanalytics-panel<?php echo ( 'sadanalytics-panel-general' === $sadanalytics_active_panel ) ? ' sadanalytics-is-active' : ''; ?>"
				role="tabpanel" aria-labelledby="tab-general">
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/tabs/tab-general.php'; ?>
			</div>

			<!-- Payment Providers -->
			<div id="sadanalytics-panel-providers" class="sadanalytics-panel<?php echo ( 'sadanalytics-panel-providers' === $sadanalytics_active_panel ) ? ' sadanalytics-is-active' : ''; ?>"
				role="tabpanel" aria-labelledby="tab-providers">
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/tabs/tab-providers.php'; ?>
			</div>

			<!-- Data Sync -->
			<div id="sadanalytics-panel-sync" class="sadanalytics-panel<?php echo ( 'sadanalytics-panel-sync' === $sadanalytics_active_panel ) ? ' sadanalytics-is-active' : ''; ?>"
				role="tabpanel" aria-labelledby="tab-sync">
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/tabs/tab-sync.php'; ?>
			</div>

			<!-- Email Digest -->
			<div id="sadanalytics-panel-digest" class="sadanalytics-panel<?php echo ( 'sadanalytics-panel-digest' === $sadanalytics_active_panel ) ? ' sadanalytics-is-active' : ''; ?>"
				role="tabpanel" aria-labelledby="tab-digest">
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/tabs/tab-email-digest.php'; ?>
			</div>

			<!-- Diagnostics -->
			<div id="sadanalytics-panel-diagnostics" class="sadanalytics-panel<?php echo ( 'sadanalytics-panel-diagnostics' === $sadanalytics_active_panel ) ? ' sadanalytics-is-active' : ''; ?>"
				role="tabpanel" aria-labelledby="tab-diagnostics">
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/tabs/tab-diagnostics.php'; ?>
			</div>

			<?php
			// Panels another plugin adds through a settings leaf of the
			// sadanalytics_report_nav_items filter (see settings_tabs()).
			foreach ( $sadanalytics_settings_tabs as $sadanalytics_extra_tab => $sadanalytics_extra_entry ) :
				if ( ! empty( $sadanalytics_extra_entry['core'] ) ) {
					continue;
				}
				$sadanalytics_extra_tab   = (string) $sadanalytics_extra_tab; // A tab PHP reads as an integer, such as '7', is an integer key.
				$sadanalytics_extra_panel = $sadanalytics_extra_entry['panel'];
				?>
				<div id="<?php echo esc_attr( $sadanalytics_extra_panel ); ?>" class="sadanalytics-panel<?php echo ( $sadanalytics_extra_panel === $sadanalytics_active_panel ) ? ' sadanalytics-is-active' : ''; ?>"
					role="tabpanel" aria-labelledby="tab-<?php echo esc_attr( $sadanalytics_extra_tab ); ?>">
					<?php
					/**
					 * Fires inside a Settings panel that another plugin added
					 * through a settings leaf of the sadanalytics_report_nav_items
					 * filter, so that plugin prints the panel's content. Fires
					 * once per added panel; a listener checks the tab.
					 *
					 * @since 1.3.3
					 * @param array $context {
					 *     @type string $tab      The panel's ?tab= value.
					 *     @type string $panel_id The panel's element id.
					 * }
					 */
					do_action(
						'sadanalytics_render_settings_panel',
						array(
							'tab'      => $sadanalytics_extra_tab,
							'panel_id' => $sadanalytics_extra_panel,
						)
					);
					?>
				</div>
			<?php endforeach; ?>

		</div><!-- .sadanalytics-panels -->

		<!-- Sticky Save Bar -->
		<div class="sadanalytics-set-bar">
			<span id="sadanalytics-save-status"></span>
			<button type="button" class="sadanalytics-plain-btn" id="sadanalytics-settings-cancel"><?php esc_html_e( 'Cancel', 'sad-subscription-analytics' ); ?></button>
			<button type="button" id="sadanalytics-save-settings" class="sadanalytics-plain-btn sadanalytics-primary">
				<?php esc_html_e( 'Save changes', 'sad-subscription-analytics' ); ?>
			</button>
		</div>

	</div><!-- .sadanalytics-settings-page -->

	</div><!-- .sadanalytics-shell (opened in sadanalytics-header.php) -->
</div><!-- .wrap.sadanalytics-settings-wrap -->
