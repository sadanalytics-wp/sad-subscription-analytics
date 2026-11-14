<?php
/**
 * Dashboard — Stage 1.5.1 three-tier redesign.
 *
 * Three tiers:
 *   1. Stock (hero + 90-day retention strip) — reads the multi-source aggregate
 *      snapshot, "as of today", no range control, never refetches.
 *   2. Flow (What changed + Churn) — driven by ONE shared period control; each band
 *      lives in a persistent wrapper whose inner section the AJAX endpoints swap.
 *   3. Looking ahead (Upcoming payments) — its own forward 7/30/90 control.
 *   Plus an MRR trend (own scope, client-rendered from the aggregate history).
 *
 * First-paint data + the AJAX fragments both flow through SadAnalytics_Dashboard_Flow +
 * SadAnalytics_Metrics_Reader, so the two render paths cannot drift.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_active_tab = 'dashboard';

$sadanalytics__ctx          = SadAnalytics_Admin_Pages::page_context();
$sadanalytics_is_configured = $sadanalytics__ctx['is_configured'];

$sadanalytics_dash_currency = sadanalytics_get_majority_currency();

// Trial -> paid conversion (per-provider WP-signup metric).
$sadanalytics_conv_bps       = null;
$sadanalytics_conv_meta      = array();
$sadanalytics_prov_conv_bps  = null;

// Stock-band data (no range).
$sadanalytics_dash_snapshot        = array();
$sadanalytics_dash_retention       = array();
$sadanalytics_dash_customers_total = 0;
$sadanalytics_dash_mrr_split       = array();
$sadanalytics_billing_periods      = array();
$sadanalytics_billing_published    = false;
$sadanalytics_referral_sources     = array();
$sadanalytics_referral_published   = false;
$sadanalytics_mrr_history          = array();
$sadanalytics_cmp_bundle           = array(
	'current'  => array(),
	'baseline' => array(),
	'series'   => array(),
	'rates'    => array(),
);

// Flow-band default range (shared control) + forward window (Upcoming control).
// Honors the user's saved range pref; the blanket backward default is Last 12 months.
// The forward window is the shared first-paint constant: the renewals gap
// detector counts over the same window, so the first-sync panel and the "What
// SadAnalytics Pro adds" hint read the slot dashboard_flow() loads below.
$sadanalytics_shared_preset = SadAnalytics_Report_Range::default_preset( SadAnalytics_Report_Range::PRESET_LAST_12 );
$sadanalytics_shared        = SadAnalytics_Report_Range::resolve_dates( $sadanalytics_shared_preset );
$sadanalytics_fwd_preset    = SadAnalytics_Page_Data::DASHBOARD_FORWARD_PRESET;
$sadanalytics_fwd           = SadAnalytics_Report_Range::resolve_forward( $sadanalytics_fwd_preset );

$sadanalytics_flow          = array( 'current' => array(), 'prior' => array() );
$sadanalytics_churn         = array();
$sadanalytics_upcoming      = array();
$sadanalytics_compare_label = '';

if ( $sadanalytics_is_configured ) {
	$sadanalytics_page_data = SadAnalytics_Page_Data::dashboard( $sadanalytics_dash_currency );

	$sadanalytics_dash_snapshot        = $sadanalytics_page_data['sadanalytics_dash_snapshot'];
	$sadanalytics_dash_retention       = $sadanalytics_page_data['sadanalytics_dash_retention'];
	$sadanalytics_dash_mrr_split       = $sadanalytics_page_data['sadanalytics_dash_mrr_split'];
	$sadanalytics_dash_customers_total = $sadanalytics_page_data['sadanalytics_dash_customers_total'];
	$sadanalytics_billing_periods      = $sadanalytics_page_data['sadanalytics_billing_periods'];
	$sadanalytics_referral_sources     = $sadanalytics_page_data['sadanalytics_referral_sources'];
	// Whether each breakdown metric ROW EXISTS, as distinct from being empty.
	// splits-band.php needs both to pick a truthful empty message. @since 1.2.34
	$sadanalytics_billing_published    = $sadanalytics_page_data['sadanalytics_billing_published'];
	$sadanalytics_referral_published   = $sadanalytics_page_data['sadanalytics_referral_published'];
	$sadanalytics_mrr_history          = $sadanalytics_page_data['sadanalytics_mrr_history'];
	$sadanalytics_cmp_bundle           = $sadanalytics_page_data['sadanalytics_cmp_bundle'];
	$sadanalytics_conv_bps             = $sadanalytics_page_data['sadanalytics_conv_bps'];
	$sadanalytics_conv_meta            = $sadanalytics_page_data['sadanalytics_conv_meta'];
	$sadanalytics_prov_conv_bps        = $sadanalytics_page_data['sadanalytics_prov_conv_bps'];

	// Range and comparison state stay in the template because they are view
	// state: the range comes from this user's SAVED preference (default_preset()
	// reads user meta) and the comparison basis is this template's own
	// first-paint default. ⚠ NOT from the request -- this file reads no
	// superglobal; the compare-mode toggle re-renders through the AJAX band
	// endpoints, which resolve their own windows and never reach here.
	// Flow-band default comparison window (partial-period aware, matches the
	// "Compare to" control's CMP_PREVIOUS default): "this month so far" compares
	// against the SAME elapsed days last month, not a full prior month, so the
	// dates shown beside the Compare to dropdown are accurate on first paint.
	$sadanalytics_flow_compare          = SadAnalytics_Report_Range::comparison_window(
		array( 'preset' => $sadanalytics_shared_preset, 'start' => $sadanalytics_shared['start'], 'end' => $sadanalytics_shared['end'] ),
		SadAnalytics_Report_Range::CMP_PREVIOUS
	);
	$sadanalytics_flow_compare['basis'] = SadAnalytics_Report_Range::CMP_PREVIOUS;
	$sadanalytics_compare_label         = $sadanalytics_flow_compare['label'];

	// The flow engine itself is NOT built here: a query object constructed
	// inside a template is unreachable by any test, so the only guard available
	// would have been a text scan (review section 8.2, phase-5 Task 52). The
	// windows above stay because they are view state; the engine goes because it
	// is not -- it queries on a cache miss, and which window reaches which of its
	// three calls is now assertable by value.
	$sadanalytics_flow_bands = SadAnalytics_Page_Data::dashboard_flow(
		$sadanalytics_shared['start'],
		$sadanalytics_shared['end'],
		$sadanalytics_flow_compare,
		$sadanalytics_fwd['start'],
		$sadanalytics_fwd['end']
	);

	$sadanalytics_flow     = $sadanalytics_flow_bands['sadanalytics_flow'];
	$sadanalytics_churn    = $sadanalytics_flow_bands['sadanalytics_churn'];
	$sadanalytics_upcoming = $sadanalytics_flow_bands['sadanalytics_upcoming'];
}

// Scope aliases the band partials read (shared between first paint + AJAX render).
$sadanalytics_range_preset = $sadanalytics_shared_preset;
$sadanalytics_range_start  = $sadanalytics_shared['start'];
$sadanalytics_range_end    = $sadanalytics_shared['end'];
?>
<div class="wrap">
	<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/sadanalytics-header.php'; ?>

	<div class="sadanalytics-dashboard sadanalytics-dashboard-v2">

		<header class="sadanalytics-dashboard-header">
			<div class="sadanalytics-page-caption">
				<?php
				echo esc_html( sprintf(
					/* translators: %s: today's date */
					_x( 'DASHBOARD · %s', 'page caption', 'sad-subscription-analytics' ),
					date_i18n( get_option( 'date_format' ) )
				) );
				?>
			</div>
			<h1 class="sadanalytics-page-title"><?php esc_html_e( 'Your business at a glance.', 'sad-subscription-analytics' ); ?></h1>
			<p class="sadanalytics-page-sub"><?php esc_html_e( 'A live view of your subscription revenue, retention, and recent movement.', 'sad-subscription-analytics' ); ?></p>
		</header>

		<?php if ( ! $sadanalytics_is_configured ) : ?>
			<div class="sadanalytics-empty-state">
				<p><?php esc_html_e( 'Connect a payment provider or add manual payments to populate the Dashboard.', 'sad-subscription-analytics' ); ?></p>
			</div>
		<?php else : ?>

			<?php
			// First-sync results panel (tracker 1A.23, spec section 13 surface 1):
			// a post-first-sync acquisition panel naming what SadAnalytics Pro would also
			// import/manage. Provider-agnostic and, for a user who can manage SadAnalytics,
			// query-free on the warm path (a view-only user normally pays one
			// sync-state read; see the shell) -- its findings and coarse counts
			// load over AJAX while a gap is open, and its gap check reads the
			// forward-window slot dashboard_flow() loaded above (see the shell's
			// own docblock). Renders nothing until a first sync completes, and
			// nothing once the current user dismisses it -- which also hides the
			// hint below.
			include SADANALYTICS_PLUGIN_DIR . 'admin/views/shared/first-sync-panel.php';
			?>

			<?php
			// Target MRR (Task 19): read from the ALREADY-loaded settings option --
			// SadAnalytics_Admin::admin_notices() (hooked on the `admin_notices` action,
			// which WordPress fires before this page's own render callback) already
			// calls get_option( SadAnalytics_Core::OPTION_SETTINGS ) on every SadAnalytics page, so
			// this read is served from WordPress's options cache, not a new query --
			// see the Dashboard query-budget ratchet, test-batch-b-dashboard-budget-db.php.
			$sadanalytics_target_mrr = (int) sadanalytics()->get_setting( 'target_mrr', 0 );

			// Tier 1 — Stock. The 90-day + revenue-retention figures now live inside
			// the hero's right column (see hero.php), not as standalone panels.
			include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/hero.php';
			// Splits band: the two breakdown pies (billing period, referral source)
			// formerly nested in the hero's left column now live here as their own
			// band, immediately below the hero. @since 1.2.32
			include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/splits-band.php';
			?>

			<?php
			// Tier 2 — Flow. ONE shared period control drives the two bands below it.
			// Explicitly reasserted (not just $sadanalytics_range_forward): the hero's "Compare
			// to" control (above) renders through this same partial in 'compare' mode
			// and would otherwise leave $sadanalytics_range_mode/$sadanalytics_range_preset/$sadanalytics_range_start/
			// $sadanalytics_range_end pointing at its own state for this include.
			$sadanalytics_range_mode    = 'range';
			$sadanalytics_range_forward = false;
			$sadanalytics_range_preset  = $sadanalytics_shared_preset;
			$sadanalytics_range_start   = $sadanalytics_shared['start'];
			$sadanalytics_range_end     = $sadanalytics_shared['end'];
			?>
			<div class="sadanalytics-shared-period" data-sadanalytics-shared-period>
				<span class="sadanalytics-shared-period-label"><?php esc_html_e( 'Period', 'sad-subscription-analytics' ); ?></span>
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/range-picker.php'; ?>
				<?php
				// Each dropdown's dates, shown once here rather than under every
				// figure (1.3.0). A Period or Compare to change re-renders the
				// bands, and admin-dashboard.js rewrites both labels from the flow
				// response's period_label and compare_label.
				?>
				<span class="sadanalytics-period-dates" data-sadanalytics-period-dates><?php echo esc_html( SadAnalytics_Report_Range::short_label( $sadanalytics_shared['start'], $sadanalytics_shared['end'] ) ); ?></span>
				<span class="sadanalytics-shared-period-label"><?php esc_html_e( 'Compare to', 'sad-subscription-analytics' ); ?></span>
				<span class="sadanalytics-sec-control" data-sadanalytics-flow-compare>
					<?php
					// The flow band compares over a PERIOD (the shared Period control
					// above can be a quarter, last-30, this-year, etc.), not always a
					// calendar month, so the reused compare-mode picker is asked for its
					// 'period' label set (Previous period / Same period last year /
					// Custom dates) instead of the hero's 'month' set -- see
					// range-picker.php's docblock. The data-range basis values are
					// identical either way; only the label text differs.
					$sadanalytics_range_mode     = 'compare';
					$sadanalytics_range_preset   = SadAnalytics_Report_Range::CMP_PREVIOUS;
					$sadanalytics_range_start    = '';
					$sadanalytics_range_end      = '';
					$sadanalytics_compare_labels = 'period';
					include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/range-picker.php';
					?>
				</span>
				<span class="sadanalytics-period-dates" data-sadanalytics-compare-dates><?php echo esc_html( $sadanalytics_compare_label ); ?></span>
			</div>

			<?php
			// The compare-mode include just above leaves $sadanalytics_range_mode/$sadanalytics_range_preset/
			// $sadanalytics_range_start/$sadanalytics_range_end/$sadanalytics_compare_labels pointing at ITS OWN state
			// (compare/CMP_PREVIOUS/''/'period'); re-assert the shared PERIOD scope here
			// since flow-band.php and churn-band.php's "View report" links read these vars,
			// and reset $sadanalytics_compare_labels back to the 'month' default so the flow band's
			// 'period' choice can never bleed into a later compare-mode include that forgets
			// to set it explicitly.
			$sadanalytics_range_mode     = 'range';
			$sadanalytics_range_forward  = false;
			$sadanalytics_range_preset   = $sadanalytics_shared_preset;
			$sadanalytics_range_start    = $sadanalytics_shared['start'];
			$sadanalytics_range_end      = $sadanalytics_shared['end'];
			$sadanalytics_compare_labels = 'month';
			?>
			<div data-sadanalytics-flow-wrap>
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/flow-band.php'; ?>
			</div>
			<div data-sadanalytics-churn-wrap>
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/churn-band.php'; ?>
			</div>

			<?php
			// Tier 3 — Looking ahead. The forward window control lives in the
			// band HEAD (like the handoff); the head is static so a body swap
			// never re-renders the picker. Only the .sadanalytics-band-body is the AJAX
			// fragment (data-sadanalytics-upcoming-wrap).
			$sadanalytics_range_mode    = 'range';
			$sadanalytics_range_forward = true;
			$sadanalytics_range_preset  = $sadanalytics_fwd_preset;
			$sadanalytics_range_start   = $sadanalytics_fwd['start'];
			$sadanalytics_range_end     = $sadanalytics_fwd['end'];
			$sadanalytics_upcoming_url  = add_query_arg(
				array(
					'page'  => SadAnalytics_Admin_Pages::SLUG_UPCOMING,
					'range' => $sadanalytics_fwd_preset,
					'start' => $sadanalytics_fwd['start'],
					'end'   => $sadanalytics_fwd['end'],
				),
				admin_url( 'admin.php' )
			);
			?>
			<section class="sadanalytics-band sadanalytics-upcoming-panel">
				<div class="sadanalytics-band-head">
					<div class="sadanalytics-sec-head-l">
						<h3 class="sadanalytics-sec-name"><?php esc_html_e( 'Upcoming payments', 'sad-subscription-analytics' ); ?></h3>
						<span class="sadanalytics-sec-tag sadanalytics-ahead"><?php esc_html_e( 'Looking ahead', 'sad-subscription-analytics' ); ?></span>
						<span class="sadanalytics-sec-control" data-sadanalytics-upcoming-period><?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/range-picker.php'; ?></span>
					</div>
					<a class="sadanalytics-sec-report" href="<?php echo esc_url( $sadanalytics_upcoming_url ); ?>"><?php esc_html_e( 'View report', 'sad-subscription-analytics' ); ?> &rarr;</a>
				</div>
				<div data-sadanalytics-upcoming-wrap>
					<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/upcoming-band.php'; ?>
				</div>
			</section>

			<?php
			// Acquisition hint (tracker 1A.22): "what SadAnalytics Pro adds", built from the
			// free gap detectors. Provider-agnostic and query-free on the warm path
			// (detect() only) -- see the partial's own docblock. Renders nothing when
			// no gap is detected, or once the current user has dismissed the
			// first-sync panel above.
			include SADANALYTICS_PLUGIN_DIR . 'admin/views/shared/pro-adds-hint.php';
			?>

			<?php
			// Trial -> paid conversion (all-providers metric; own scope).
			include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/conversion-band.php';
			?>

			<?php
			// MRR trend (own scope, client-rendered).
			include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/mrr-trend.php';
			?>

			<footer class="sadanalytics-dashboard-footer">
				<?php
				$sadanalytics_last_terminal_states = SadAnalytics_Sync_Job::TERMINAL_STATUSES;
				if ( isset( $sadanalytics_header_job_row )
					&& $sadanalytics_header_job_row
					&& in_array( $sadanalytics_header_job_row['status'], $sadanalytics_last_terminal_states, true )
					&& ! empty( $sadanalytics_header_job_row['completed_at'] )
				) {
					$sadanalytics_sync_settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
					$sadanalytics_frequency     = isset( $sadanalytics_sync_settings['sync_frequency'] ) ? $sadanalytics_sync_settings['sync_frequency'] : 'daily';
					$sadanalytics_freq_labels   = SadAnalytics_Core::allowed_sync_frequencies();
					$sadanalytics_freq_label    = isset( $sadanalytics_freq_labels[ $sadanalytics_frequency ] ) ? $sadanalytics_freq_labels[ $sadanalytics_frequency ] : $sadanalytics_freq_labels['daily'];
					// sadanalytics_format_site_datetime(), not date_i18n(): the stored
					// value is UTC and date_i18n() applies no offset to it, so
					// this line printed UTC while the header pill -- rendered in
					// JS with Intl -- printed local. On PDW they disagreed by
					// eleven hours on the same screen. @since 1.2.35
					echo esc_html( sprintf(
						/* translators: 1: last sync date+time, 2: sync schedule label (e.g. "Daily") */
						__( 'Last synced %1$s · Sync schedule: %2$s.', 'sad-subscription-analytics' ),
						sadanalytics_format_site_datetime( $sadanalytics_header_job_row['completed_at'], sadanalytics_site_datetime_format() ),
						$sadanalytics_freq_label
					) );
				}
				?>
			</footer>

			<?php
			// The page data admin-dashboard.js reads as soon as it runs. It is
			// attached to that script's handle with wp_add_inline_script(), which
			// prints it just before the script: the handle loads in the footer,
			// so it has not printed yet when this template runs.
			$sadanalytics_dash_data = array(
				'actions'         => array(
					'flow'                  => SadAnalytics_Ajax_Handler::ACTION_GET_FLOW,
					'churn'                 => SadAnalytics_Ajax_Handler::ACTION_GET_CHURN,
					'upcoming'              => SadAnalytics_Ajax_Handler::ACTION_GET_UPCOMING,
					'firstSyncGaps'         => SadAnalytics_Ajax_Handler::ACTION_GET_FIRST_SYNC_GAPS,
					'dismissFirstSyncPanel' => SadAnalytics_Ajax_Handler::ACTION_DISMISS_FIRST_SYNC_PANEL,
				),
				// Values arrive in MAJOR units, already scaled by the dashboard's
				// currency. The browser plots them as-is and does no arithmetic on
				// money -- see SadAnalytics_Page_Data::mrr_chart_series() for why this is not
				// an inline map any more.
				'mrrHistory'      => SadAnalytics_Page_Data::mrr_chart_series( $sadanalytics_mrr_history, $sadanalytics_dash_currency ),
				'compareSeries'   => $sadanalytics_cmp_bundle['series'],
				'compareAction'   => SadAnalytics_Ajax_Handler::ACTION_GET_HERO_COMPARE,
				// Target MRR modal (Task 19): shared endpoint (Task 17), no onboarding flag.
				'targetAction'    => SadAnalytics_Ajax_Handler::ACTION_SAVE_TARGET_MRR,
				'i18n'            => array(
					'mrrLabel'        => __( 'MRR', 'sad-subscription-analytics' ),
					'targetSaveError' => __( 'Could not save your target. Please try again.', 'sad-subscription-analytics' ),
				),
				'billingPeriods'  => array(
					// 'mrr' closure needs $sadanalytics_dash_currency imported (review I3).
					'mrr'   => array_map(
						static function ( $b ) use ( $sadanalytics_dash_currency ) {
							return array(
								'label' => (string) $b['label'],
								'value' => (int) $b['mrr'],
								'fmt'   => sadanalytics_format_currency( (int) $b['mrr'], $sadanalytics_dash_currency ),
							);
						},
						$sadanalytics_billing_periods
					),
					'count' => array_map(
						static function ( $b ) {
							return array(
								'label' => (string) $b['label'],
								'value' => (int) $b['count'],
								'fmt'   => number_format_i18n( (int) $b['count'] ),
							);
						},
						$sadanalytics_billing_periods
					),
					// No 'currency'/'i18n' keys: the JS reads only .mrr/.count; the title and
					// toggle labels are server-rendered in breakdown-pie.php (review simplification #2).
				),
				'referralSources' => array(
					// Unlike billingPeriods above, 'mrr' and 'count' are genuinely
					// DIFFERENT orderings -- each ranked by its own unit
					// (SadAnalytics_Metrics_Calculator::rank_and_merge_sources()) -- and each
					// row carries color_index straight through (present whenever the
					// source row does; omitted only if the row itself omits it, same
					// as the billing rows above never carrying it at all).
					'mrr'   => array_map(
						static function ( $s ) use ( $sadanalytics_dash_currency ) {
							$sadanalytics_rs_row = array(
								'label' => (string) $s['label'],
								'value' => (int) $s['mrr'],
								'fmt'   => sadanalytics_format_currency( (int) $s['mrr'], $sadanalytics_dash_currency ),
							);
							if ( isset( $s['color_index'] ) ) {
								$sadanalytics_rs_row['color_index'] = (int) $s['color_index'];
							}
							return $sadanalytics_rs_row;
						},
						isset( $sadanalytics_referral_sources['by_mrr'] ) && is_array( $sadanalytics_referral_sources['by_mrr'] ) ? $sadanalytics_referral_sources['by_mrr'] : array()
					),
					'count' => array_map(
						static function ( $s ) {
							$sadanalytics_rs_row = array(
								'label' => (string) $s['label'],
								'value' => (int) $s['count'],
								'fmt'   => number_format_i18n( (int) $s['count'] ),
							);
							if ( isset( $s['color_index'] ) ) {
								$sadanalytics_rs_row['color_index'] = (int) $s['color_index'];
							}
							return $sadanalytics_rs_row;
						},
						isset( $sadanalytics_referral_sources['by_count'] ) && is_array( $sadanalytics_referral_sources['by_count'] ) ? $sadanalytics_referral_sources['by_count'] : array()
					),
				),
			);

			wp_add_inline_script(
				SadAnalytics_Admin_Pages::DASHBOARD_HANDLE,
				'window.sadanalyticsDashboard = ' . wp_json_encode( $sadanalytics_dash_data ) . ';',
				'before'
			);
			?>

		<?php endif; ?>

	</div><!-- .sadanalytics-dashboard -->
	</div><!-- .sadanalytics-shell (opened in sadanalytics-header.php) -->

	<?php
	// Target MRR modal (Task 19): rendered as a page-level sibling AFTER
	// .sadanalytics-shell closes, same placement precedent as the Manual Payments modals
	// (admin/views/manual-page.php) -- see target-modal.php's docblock for why.
	if ( $sadanalytics_is_configured ) {
		include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/target-modal.php';
	}
	?>
</div><!-- .wrap -->
