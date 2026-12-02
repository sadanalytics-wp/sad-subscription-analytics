<?php
/**
 * Persistent SadAnalytics admin header — included by every SadAnalytics admin page.
 *
 * Admin UI Redesign: a grouped top nav with an always-present
 * contextual sub-nav, mirrored 1:1 in the WP sidebar (see admin-shell.js for
 * the submenu group labels). Renders:
 *   - Top row: brand mark + serif title + version + sync pill (+ setup link)
 *   - Tab row: one tab per SadAnalytics_Admin_Pages::nav_model() group
 *   - Sub-nav row: the active group's leaves (always rendered, even for
 *     single-leaf groups, so content never shifts vertically between tabs)
 *
 * Expects the including page to provide:
 *   $sadanalytics_active_tab : string  The active LEAF id (e.g. 'dashboard', 'revenue',
 *                         'customers', 'subscriptions', 'transactions',
 *                         'cohorts', 'settings').
 *                         For Settings, the active sub-leaf is refined from
 *                         the ?tab query param.
 *
 * @package Sad_Subscription_Analytics
 * @var string $sadanalytics_active_tab
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_active_tab = isset( $sadanalytics_active_tab ) ? (string) $sadanalytics_active_tab : '';

// Fetch the latest sync job for the initial pill render in ONE query.
$sadanalytics_header_job_row = SadAnalytics_Sync_Job::find_latest_state();

// Inline line-icon paths (lifted from the design handoff icons.jsx). Used for
// the top-level group tabs.
$sadanalytics_nav_icons = array(
	'gauge'    => 'M12 13a3 3 0 003-3M3 12a9 9 0 0118 0M12 13l4-4',
	'dollar'   => 'M12 2v20M17 6.5C17 4.6 14.8 3.5 12 3.5S7 4.6 7 6.5s2 2.7 5 3.5 5 1.6 5 3.5-2.2 3-5 3-5-1.1-5-3',
	'users'    => 'M16 21v-2a4 4 0 00-8 0v2M12 11a4 4 0 100-8 4 4 0 000 8M22 21v-2a4 4 0 00-3-3.8M17 3.2a4 4 0 010 7.6',
	'repeat'   => 'M17 2l4 4-4 4M3 11V9a4 4 0 014-4h14M7 22l-4-4 4-4M21 13v2a4 4 0 01-4 4H3',
	'database' => 'M12 3c4.4 0 8 1.3 8 3s-3.6 3-8 3-8-1.3-8-3 3.6-3 8-3zM4 6v6c0 1.7 3.6 3 8 3s8-1.3 8-3V6M4 12v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6',
	'gear'     => 'M10.325 4.317c.426 -1.756 2.924 -1.756 3.35 0a1.724 1.724 0 0 0 2.573 1.066c1.543 -.94 3.31 .826 2.37 2.37a1.724 1.724 0 0 0 1.065 2.572c1.756 .426 1.756 2.924 0 3.35a1.724 1.724 0 0 0 -1.066 2.573c.94 1.543 -.826 3.31 -2.37 2.37a1.724 1.724 0 0 0 -2.572 1.065c-.426 1.756 -2.924 1.756 -3.35 0a1.724 1.724 0 0 0 -2.573 -1.066c-1.543 .94 -3.31 -.826 -2.37 -2.37a1.724 1.724 0 0 0 -1.065 -2.572c-1.756 -.426 -1.756 -2.924 0 -3.35a1.724 1.724 0 0 0 1.066 -2.573c-.94 -1.543 .826 -3.31 2.37 -2.37c1 .608 2.296 .07 2.572 -1.065z M9 12a3 3 0 1 0 6 0a3 3 0 0 0 -6 0',
);

$sadanalytics_nav = SadAnalytics_Admin_Pages::nav_model();

// Resolve the active leaf + owning group. The page passes a leaf id in
// $sadanalytics_active_tab; for Settings, refine to the sub-leaf from ?tab.
$sadanalytics_active_leaf  = $sadanalytics_active_tab;
$sadanalytics_active_group = '';
foreach ( $sadanalytics_nav as $sadanalytics_nav_loop_group_id => $sadanalytics_nav_loop_group ) {
	if ( isset( $sadanalytics_nav_loop_group['leaves'][ $sadanalytics_active_tab ] ) ) {
		$sadanalytics_active_group = $sadanalytics_nav_loop_group_id;
		break;
	}
}
// For Settings, the tab-to-leaf map is SadAnalytics_Admin_Pages::settings_tabs(), built
// from this same nav model; settings-page.php, which includes this file, opens its
// panel from the $sadanalytics_settings_tabs set here. A ?tab= it does not hold
// highlights General.
$sadanalytics_settings_tabs = array();
if ( 'settings' === $sadanalytics_active_group ) {
	$sadanalytics_settings_tabs = SadAnalytics_Admin_Pages::settings_tabs( $sadanalytics_nav );
	$sadanalytics_tab_param     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$sadanalytics_active_leaf   = isset( $sadanalytics_settings_tabs[ $sadanalytics_tab_param ] ) ? $sadanalytics_settings_tabs[ $sadanalytics_tab_param ]['leaf'] : 'settings';
}
// Leaf id => the tab and panel settings_tabs() gave it. In the Settings sub-nav a
// leaf this map holds links to its tab and toggles its panel, General's leaf
// toggles General, a leaf whose tab was refused is dropped, and any other leaf is a
// plain link to the Settings page. That holds for leaves another plugin adds to the
// settings group, for changes to an existing leaf's tab, panel or slug, and for a
// reordering of the settings leaves; a listener that removes this plugin's own
// leaves, reuses one of its leaf ids in another group or reshapes the groups is not
// supported (see the sadanalytics_report_nav_items docblock).
$sadanalytics_leaf_targets = array();
foreach ( $sadanalytics_settings_tabs as $sadanalytics_target_tab => $sadanalytics_target ) {
	$sadanalytics_leaf_targets[ $sadanalytics_target['leaf'] ] = array(
		'tab'   => (string) $sadanalytics_target_tab,
		'panel' => $sadanalytics_target['panel'],
	);
}
?>
<div class="sadanalytics-shell">

	<div class="sadanalytics-header">

		<div class="sadanalytics-header-top">
			<div class="sadanalytics-brand">
				<span class="sadanalytics-brand-mark" aria-hidden="true"><?php $sadanalytics_brand_mark_size = 30; include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/brand-mark.php'; ?></span>
				<span class="sadanalytics-brand-title"><?php esc_html_e( 'Sad Subscription Analytics', 'sad-subscription-analytics' ); ?></span>
			</div>
			<div class="sadanalytics-header-right">
				<?php if ( class_exists( 'SadAnalytics_Onboarding_Wizard' ) && SadAnalytics_Onboarding_Wizard::should_render() ) : ?>
					<?php $sadanalytics_ob_progress = SadAnalytics_Onboarding_State::step_progress(); ?>
					<button type="button" class="sadanalytics-setup-wizard-link sadanalytics-onboarding-launch">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
							<path d="M5 3v4M3 5h4M6 17v4M4 19h4M13 3l2.4 6.1L22 11.5l-6.6 2.4L13 21l-2.4-6.1L4 11.5l6.6-2.4z"/>
						</svg>
						<span class="sadanalytics-setup-wizard-label"><?php esc_html_e( 'Setup Wizard', 'sad-subscription-analytics' ); ?></span>
						<span class="sadanalytics-setup-wizard-progress">
							<?php
							printf(
								/* translators: 1: number of completed onboarding steps; 2: total number of steps. */
								esc_html__( '%1$d of %2$d steps done', 'sad-subscription-analytics' ),
								(int) $sadanalytics_ob_progress['done'],
								(int) $sadanalytics_ob_progress['total']
							);
							?>
						</span>
					</button>
				<?php endif; ?>
				<span class="sadanalytics-version"><?php echo esc_html( 'v' . SADANALYTICS_VERSION ); ?></span>
				<?php
				// Server-render the initial pill state. admin-shell.js re-renders
				// after AJAX status fetches.
				echo wp_kses_post( SadAnalytics_Sync_Pill::render_pill( $sadanalytics_header_job_row ) );
				?>
			</div>
		</div>

		<nav class="sadanalytics-tabs" aria-label="<?php esc_attr_e( 'SadAnalytics navigation', 'sad-subscription-analytics' ); ?>">
			<?php
			foreach ( $sadanalytics_nav as $sadanalytics_nav_loop_group_id => $sadanalytics_nav_loop_group ) :
				$sadanalytics_first_leaf = reset( $sadanalytics_nav_loop_group['leaves'] );
				// The Settings tab opens the Settings page, whatever slug its first leaf has.
				$sadanalytics_tab_url   = admin_url( 'admin.php?page=' . ( 'settings' === $sadanalytics_nav_loop_group_id ? SadAnalytics_Admin::SETTINGS_SLUG : $sadanalytics_first_leaf['slug'] ) );
				$sadanalytics_tab_class = 'sadanalytics-tab';
				if ( $sadanalytics_nav_loop_group_id === $sadanalytics_active_group ) {
					$sadanalytics_tab_class .= ' sadanalytics-is-active';
				}
				if ( 'settings' === $sadanalytics_nav_loop_group_id ) {
					$sadanalytics_tab_class .= ' sadanalytics-tab-settings';
				}
				$sadanalytics_icon_path = isset( $sadanalytics_nav_icons[ $sadanalytics_nav_loop_group['icon'] ] ) ? $sadanalytics_nav_icons[ $sadanalytics_nav_loop_group['icon'] ] : '';
				?>
				<a
					class="<?php echo esc_attr( $sadanalytics_tab_class ); ?>"
					href="<?php echo esc_url( $sadanalytics_tab_url ); ?>"
					data-group="<?php echo esc_attr( $sadanalytics_nav_loop_group_id ); ?>"
					<?php echo ( $sadanalytics_nav_loop_group_id === $sadanalytics_active_group ) ? 'aria-current="page"' : ''; ?>
				>
					<?php if ( $sadanalytics_icon_path ) : ?>
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?php echo esc_attr( $sadanalytics_icon_path ); ?>"/></svg>
					<?php endif; ?>
					<?php echo esc_html( $sadanalytics_nav_loop_group['label'] ); ?>
				</a>
			<?php endforeach; ?>
		</nav>

		<?php
		// Contextual sub-nav — ALWAYS rendered (even single-leaf groups) so the
		// page title/content never shifts vertically between tabs.
		$sadanalytics_nav_group   = isset( $sadanalytics_nav[ $sadanalytics_active_group ] ) ? $sadanalytics_nav[ $sadanalytics_active_group ] : reset( $sadanalytics_nav );
		$sadanalytics_is_settings = ( 'settings' === $sadanalytics_active_group );
		?>
		<div class="sadanalytics-subnav">
			<?php
			foreach ( $sadanalytics_nav_group['leaves'] as $sadanalytics_leaf_id => $sadanalytics_leaf ) :
				$sadanalytics_leaf_panel = '';
				// On Settings every leaf opens the Settings page, whatever slug the nav model gives it.
				$sadanalytics_leaf_url = admin_url( 'admin.php?page=' . ( $sadanalytics_is_settings ? SadAnalytics_Admin::SETTINGS_SLUG : $sadanalytics_leaf['slug'] ) );
				if ( $sadanalytics_is_settings ) {
					// Resolved by leaf id first, so a tab or panel a listener adds to or
					// removes from General's or a core leaf cannot hide it or point it
					// elsewhere.
					if ( isset( $sadanalytics_leaf_targets[ $sadanalytics_leaf_id ] ) ) {
						$sadanalytics_leaf_panel = $sadanalytics_leaf_targets[ $sadanalytics_leaf_id ]['panel'];
						$sadanalytics_leaf_url   = add_query_arg( 'tab', $sadanalytics_leaf_targets[ $sadanalytics_leaf_id ]['tab'], $sadanalytics_leaf_url );
					} elseif ( 'settings' === $sadanalytics_leaf_id ) {
						$sadanalytics_leaf_panel = SadAnalytics_Admin_Pages::SETTINGS_PANEL_GENERAL;
					} elseif ( isset( $sadanalytics_leaf['tab'] ) ) {
						// A leaf whose tab settings_tabs() refused has no panel to open.
						continue;
					}
				}
				$sadanalytics_leaf_is_active = ( (string) $sadanalytics_leaf_id === (string) $sadanalytics_active_leaf );
				$sadanalytics_leaf_class     = 'sadanalytics-subnav-item';
				if ( $sadanalytics_leaf_is_active ) {
					$sadanalytics_leaf_class .= ' sadanalytics-is-active';
				}
				?>
				<a
					class="<?php echo esc_attr( $sadanalytics_leaf_class ); ?>"
					href="<?php echo esc_url( $sadanalytics_leaf_url ); ?>"
					data-leaf="<?php echo esc_attr( $sadanalytics_leaf_id ); ?>"
					<?php if ( '' !== $sadanalytics_leaf_panel ) : ?>data-panel="<?php echo esc_attr( $sadanalytics_leaf_panel ); ?>"<?php endif; ?>
					<?php echo $sadanalytics_leaf_is_active ? 'aria-current="page"' : ''; ?>
				><?php echo esc_html( $sadanalytics_leaf['label'] ); ?></a>
			<?php endforeach; ?>
		</div>

	</div>

	<?php /* .sadanalytics-shell is intentionally left open here — each page template closes it after its content so the shell's full-page background + min-height covers everything below the header. */ ?>

