<?php
/**
 * Shared report page body (Stage 1.5.1). Every pure report page is a thin wrapper
 * that sets $sadanalytics_report_slug (and $sadanalytics_active_tab) then includes this template, so all
 * report pages are identical by construction (toolbar + summary + grouped table +
 * pagination). First-render and AJAX-render both go through
 * SadAnalytics_Ajax_Handler::query_report() so the two cannot drift.
 *
 * Expects in scope:
 *   $sadanalytics_report_slug : string  Report id (a SadAnalytics_Admin_Pages::SLUG_* value).
 *   $sadanalytics_active_tab      : string  Header tab slug (optional).
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_report_slug = isset( $sadanalytics_report_slug ) ? (string) $sadanalytics_report_slug : '';

$sadanalytics__ctx          = SadAnalytics_Admin_Pages::page_context();
$sadanalytics_is_configured = $sadanalytics__ctx['is_configured'];

$sadanalytics_report = SadAnalytics_Report_Registry::get( $sadanalytics_report_slug );
if ( ! $sadanalytics_report ) {
	return;
}

// Sanitised filter state from $_GET (URL is the only source of truth). The same
// whitelist feeds the AJAX endpoint via collect_post_filters().
$sadanalytics_report_filters = SadAnalytics_Ajax_Handler::collect_get_filters( array_merge(
	$sadanalytics_report->filter_keys(),
	SadAnalytics_Admin_Pages::report_framework_params()
) );

// Toolbar display state. Preset + group come from the shared resolver (the same
// values query_report() will use), so the toolbar can't disagree with the data.
$sadanalytics_ctx           = $sadanalytics_report->resolve_context( $sadanalytics_report_filters );
$sadanalytics_range_preset  = $sadanalytics_ctx['preset'];
$sadanalytics_range_start   = isset( $sadanalytics_report_filters[ SadAnalytics_Admin_Pages::URL_PARAM_START ] ) ? $sadanalytics_report_filters[ SadAnalytics_Admin_Pages::URL_PARAM_START ] : '';
$sadanalytics_range_end     = isset( $sadanalytics_report_filters[ SadAnalytics_Admin_Pages::URL_PARAM_END ] ) ? $sadanalytics_report_filters[ SadAnalytics_Admin_Pages::URL_PARAM_END ] : '';
$sadanalytics_range_forward = $sadanalytics_report->is_forward();
$sadanalytics_group_current = $sadanalytics_ctx['group'];
$sadanalytics_report_q = isset( $sadanalytics_report_filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] ) ? $sadanalytics_report_filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] : '';
$sadanalytics_page     = max( 1, (int) ( isset( $sadanalytics_report_filters[ SadAnalytics_Admin_Pages::URL_PARAM_PAGED ] ) ? $sadanalytics_report_filters[ SadAnalytics_Admin_Pages::URL_PARAM_PAGED ] : 1 ) );

// The "Export CSV" button (and the nonce-signed export URL it used to build
// here) moved to the SadAnalytics Pro add-on at Milestone 4b: CSV export is Pro (D3).
// toolbar.php fires the sadanalytics_report_toolbar seam with the report id + filters, and
// the add-on's SadAnalytics_Report_Export listener renders the button when active. The
// free core registers no export route; toolbar.php shows a locked button.

// Single source of truth: first-render shares query_report() with the AJAX path,
// and both hand their result through the SAME scope builder so the two paths
// cannot drift in what they give the partials.
$sadanalytics_result = $sadanalytics_is_configured
	? SadAnalytics_Ajax_Handler::query_report( $sadanalytics_report, $sadanalytics_report_filters, $sadanalytics_page )
	: array( 'rows' => array(), 'total' => 0 );

$sadanalytics_scope = SadAnalytics_Page_Data::report_scope_from_result( $sadanalytics_report, $sadanalytics_result );

$sadanalytics_rows           = $sadanalytics_scope['sadanalytics_rows'];
$sadanalytics_group          = $sadanalytics_scope['sadanalytics_group'];
$sadanalytics_currency       = $sadanalytics_scope['sadanalytics_currency'];
$sadanalytics_summary        = $sadanalytics_scope['sadanalytics_summary'];
$sadanalytics_all_time_since = $sadanalytics_scope['sadanalytics_all_time_since'];
$sadanalytics_excluded_note  = $sadanalytics_scope['sadanalytics_excluded_note'];
// Active user-sort state (Task 23), stamped by query_report()'s $finish
// closure so the header sort buttons on first render agree exactly with what
// the query actually did (empty whenever a group is active or no sort was
// requested/whitelisted). Re-used unchanged by the AJAX rows renderer.
$sadanalytics_sort_key = $sadanalytics_scope['sadanalytics_sort_key'];
$sadanalytics_sort_dir = $sadanalytics_scope['sadanalytics_sort_dir'];
$sadanalytics_labels   = $sadanalytics_scope['sadanalytics_labels'];
?>
<div class="wrap">
	<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/sadanalytics-header.php'; ?>

	<div class="sadanalytics-report" data-sadanalytics-report-root data-report="<?php echo esc_attr( $sadanalytics_report->id() ); ?>">

		<header class="sadanalytics-report-head">
			<div class="sadanalytics-page-caption"><?php echo esc_html( $sadanalytics_labels['caption'] ); ?></div>
			<h1 class="sadanalytics-page-title"><?php echo esc_html( $sadanalytics_labels['title'] ); ?></h1>
			<p class="sadanalytics-page-sub"><em><?php echo esc_html( $sadanalytics_labels['sub'] ); ?></em></p>
		</header>

		<?php if ( ! $sadanalytics_is_configured ) : ?>
			<div class="sadanalytics-empty-state">
				<p><?php esc_html_e( 'Connect a payment provider or add manual payments to populate this report.', 'sad-subscription-analytics' ); ?></p>
			</div>
		<?php else : ?>
			<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/toolbar.php'; ?>

			<div data-sadanalytics-report-summary>
				<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/summary.php'; ?>
			</div>

			<div data-sadanalytics-report-rows>
				<?php
				if ( ! empty( $sadanalytics_result['collapsible'] ) ) {
					$sadanalytics_active_start = isset( $sadanalytics_result['start'] ) ? (string) $sadanalytics_result['start'] : '';
					$sadanalytics_active_end   = isset( $sadanalytics_result['end'] ) ? (string) $sadanalytics_result['end'] : '';
					include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/table-collapsible.php';
				} else {
					include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/table-grouped.php';
				}
				?>
			</div>

			<div data-sadanalytics-report-pagination>
				<?php
				if ( empty( $sadanalytics_result['collapsible'] ) ) {
					sadanalytics_pagination( array(
						'total'      => $sadanalytics_result['total'],
						'per_page'   => SadAnalytics_Report::PAGE_SIZE,
						'current'    => $sadanalytics_page,
						'base_url'   => admin_url( 'admin.php?page=' . $sadanalytics_report->id() ),
						'param_name' => SadAnalytics_Admin_Pages::URL_PARAM_PAGED,
						'query_args' => $sadanalytics_report_filters,
					) );
				}
				?>
			</div>

			<?php
			// Customer drawer shell + wp.template — only for reports whose rows
			// carry a customer cell (uses_customer_drawer(), true by default; e.g.
			// Revenue's movement aggregates opt out). A delegated click in
			// sadanalytics-customer-drawer.js opens it from any .sadanalytics-report-customer-link.
			if ( $sadanalytics_report->uses_customer_drawer() ) {
				sadanalytics_drawer();
				include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/customers/drawer-body.php';
			}
			?>
		<?php endif; ?>

	</div><!-- .sadanalytics-report -->
	</div><!-- .sadanalytics-shell (opened in sadanalytics-header.php) -->
</div><!-- .wrap -->
