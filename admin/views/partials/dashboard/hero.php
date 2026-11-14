<?php
/**
 * Dashboard stock panel (Admin UI Redesign): "Where the business stands" — the
 * MRR serif hero + ARR and ARPU feet on the left, a 2x2 metric grid on the right (active
 * subscribers, average LTV, customers, at-risk MRR). Reads the multi-source
 * aggregate snapshot. This partial calls no metrics reader itself; its caller
 * dashboard-page.php assembles the scope, most of it out of one
 * SadAnalytics_Page_Data::dashboard() call which in turn gets the snapshot and the
 * per-provider MRR split from a single
 * SadAnalytics_Metrics_Reader::get_dashboard_metric_bundle(). ⚠ NOT ALL OF THE SCOPE
 * COMES FROM THERE: $sadanalytics_dash_currency is an INPUT to dashboard() rather than
 * one of its returns, and dashboard-page.php resolves $sadanalytics_target_mrr itself.
 * ⚠ THE MEMBERSHIP IS DELIBERATELY NOT LISTED HERE. Two successive attempts to
 * enumerate it were wrong — the first claimed every variable came from
 * dashboard(), the second partitioned six and omitted a seventh that does.
 * Read dashboard-page.php, which is the file that actually assembles it. No range
 * control on the live figures themselves — "as of today", never refetches. A
 * separate "Compare to" control (panel head, 1.2.24+) drives only the per-metric
 * delta captions + sparklines below each figure, via its own AJAX scope.
 *
 * ⚠ AN "Expects in scope:" LIST USED TO FOLLOW THIS PARAGRAPH, AND IT HAD THE
 * SAME DEFECT: six names, omitting $sadanalytics_dash_retention, which this file reads
 * (see the retention block below) and which SadAnalytics_Page_Data::dashboard() does
 * return — so the docblock declared the membership unlisted and then listed it,
 * wrongly. It is gone. dashboard-page.php assembles the scope and is the only
 * place that cannot drift from it.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_snap = isset( $sadanalytics_dash_snapshot ) && is_array( $sadanalytics_dash_snapshot ) ? $sadanalytics_dash_snapshot : array();
$sadanalytics_cur  = isset( $sadanalytics_dash_currency ) ? (string) $sadanalytics_dash_currency : sadanalytics_get_majority_currency();
// Target-MRR (Task 19): defaults to 0/unset when the caller hasn't set it, same
// isset-guard convention as every other scope var normalized in this block.
$sadanalytics_target_mrr = isset( $sadanalytics_target_mrr ) ? (int) $sadanalytics_target_mrr : 0;

$sadanalytics_mrr  = ( isset( $sadanalytics_snap['mrr'] ) && null !== $sadanalytics_snap['mrr'] ) ? (int) $sadanalytics_snap['mrr'] : 0;
$sadanalytics_arr  = ( isset( $sadanalytics_snap['arr'] ) && null !== $sadanalytics_snap['arr'] ) ? (int) $sadanalytics_snap['arr'] : $sadanalytics_mrr * 12;
$sadanalytics_subs = ( isset( $sadanalytics_snap['active_subscriptions'] ) && null !== $sadanalytics_snap['active_subscriptions'] ) ? (int) $sadanalytics_snap['active_subscriptions'] : 0;
$sadanalytics_ltv  = ( isset( $sadanalytics_snap['ltv'] ) && null !== $sadanalytics_snap['ltv'] ) ? (int) $sadanalytics_snap['ltv'] : null;
$sadanalytics_arpu = ( isset( $sadanalytics_snap['arpu'] ) && null !== $sadanalytics_snap['arpu'] ) ? (int) $sadanalytics_snap['arpu'] : null;
$sadanalytics_risk = ( isset( $sadanalytics_snap['failed_payment_revenue_at_risk'] ) && null !== $sadanalytics_snap['failed_payment_revenue_at_risk'] ) ? (int) $sadanalytics_snap['failed_payment_revenue_at_risk'] : 0;
$sadanalytics_cust = isset( $sadanalytics_dash_customers_total ) ? (int) $sadanalytics_dash_customers_total : 0;

// Comparable-periods hero deltas (Task 2.3): current/baseline money+count values
// from SadAnalytics_Metrics_Reader::get_comparison_bundle(), keyed by SadAnalytics_Comparable_History::KEY_*.
// $sadanalytics_cmp_bundle is populated by dashboard-page.php before this partial is included.
$sadanalytics_cmp             = isset( $sadanalytics_cmp_bundle ) && is_array( $sadanalytics_cmp_bundle ) ? $sadanalytics_cmp_bundle : array();
$sadanalytics_cmp_current     = isset( $sadanalytics_cmp['current'] ) && is_array( $sadanalytics_cmp['current'] ) ? $sadanalytics_cmp['current'] : array();
$sadanalytics_cmp_baseline    = isset( $sadanalytics_cmp['baseline'] ) && is_array( $sadanalytics_cmp['baseline'] ) ? $sadanalytics_cmp['baseline'] : array();
// Single source shared with the AJAX fragment (SadAnalytics_Ajax_Handler::handle_get_hero_compare())
// so first paint and a "Compare to" basis switch can never drift on which keys
// are money vs count, which direction is favorable, or the month shown beside
// the dropdown. $sadanalytics_base_month is optional scope: if a caller supplies one it
// must be the same CMP_PREVIOUS basis $sadanalytics_cmp_bundle above was built from, or
// the month label and the deltas describe different periods. Absent, it is
// recomputed here from that same basis. The deltas carry no caption (1.3.0).
$sadanalytics_hero_specs      = SadAnalytics_Ajax_Handler::hero_delta_specs();
$sadanalytics_cmp_base_month  = isset( $sadanalytics_base_month ) ? (string) $sadanalytics_base_month : SadAnalytics_Report_Range::baseline_month( SadAnalytics_Report_Range::CMP_PREVIOUS, gmdate( 'Y-m-01' ) );
$sadanalytics_cmp_month_label = SadAnalytics_Ajax_Handler::compare_month_label( $sadanalytics_cmp_base_month );

// DRILL-DOWN CONTRACT: every hero figure that has a twin summary card on its
// destination must pre-apply filters so that card equals the figure exactly.
// Subscription + MRR figures link to Subscriptions(status=current, all-time): the
// Subscriptions card = active_subscriptions and the MRR card = headline MRR.
// At-risk MRR links to Subscriptions filtered to the dunning statuses the
// figure itself is summed over, so the MRR card = At-risk MRR. The report
// expands nothing on a status's behalf -- a ticked box means exactly its own
// slug -- so the only way the destination can match the figure is for the URL
// to name every status it means, as a STATUS_LIST_SEPARATOR list. That also
// leaves the link self-describing and the destination's status checkboxes
// ticked to exactly what its table shows.
// Customers is a twin-card figure too, and this comment used to omit it. It
// links to Customers(all-time, no other filter), whose summary()'s last card
// ("Total, all dates") counts the same population by the same rule: both sides
// require SadAnalytics_Model_Customer::activity_exists_sql(), the report through
// SadAnalytics_CSV_Export::build_customers_where() and the figure through
// SadAnalytics_Metrics_Reader::count_customers_total(), which is what the published
// customer_count metric this partial reads was computed from.
// ⚠ THE TWO RECONCILE ONLY WHILE EVERY PROVIDER IS CONNECTED. The dashboard
// count additionally requires an ACTIVE provider; the report applies a provider
// filter only when the user asks for one, so a disconnected provider's
// customers leave the figure and stay in the list. That gap is adjudicated on
// activity_exists_sql() itself -- read it there, do not restate it here.
// Figures with no twin card (Avg LTV, ARPU, retention) are navigational only.
$sadanalytics_admin_base    = admin_url( 'admin.php' );
$sadanalytics_all_time      = SadAnalytics_Report_Range::PRESET_ALL_TIME;
// The MRR hero number and the Subscriptions count card both drill into the same
// Subscriptions(current, all-time) view, where the MRR card and the Subscriptions
// count each reconcile to the dashboard.
$sadanalytics_subs_current_url = add_query_arg(
	array(
		'page'                             => SadAnalytics_Admin_Pages::SLUG_SUBSCRIPTIONS,
		SadAnalytics_Subscription_Status::URL_PARAM => SadAnalytics_Subscription_Status::CURRENT,
		SadAnalytics_Admin_Pages::URL_PARAM_RANGE   => $sadanalytics_all_time,
	),
	$sadanalytics_admin_base
);
$sadanalytics_revenue_url   = add_query_arg( array( 'page' => SadAnalytics_Admin_Pages::SLUG_REVENUE ), $sadanalytics_admin_base );
$sadanalytics_customers_url = add_query_arg(
	array( 'page' => SadAnalytics_Admin_Pages::SLUG_CUSTOMERS, SadAnalytics_Admin_Pages::URL_PARAM_RANGE => $sadanalytics_all_time ),
	$sadanalytics_admin_base
);
// At-risk MRR drills down to the subscriptions behind it: Subscriptions report,
// pre-filtered to every dunning status, over all time. Derived from
// DUNNING_STATUSES, the same constant the figure is summed over, so widening
// that set moves the figure and this link together with no edit here.
$sadanalytics_risk_url = add_query_arg(
	array(
		'page'                             => SadAnalytics_Admin_Pages::SLUG_SUBSCRIPTIONS,
		SadAnalytics_Subscription_Status::URL_PARAM => implode( SadAnalytics_Report::STATUS_LIST_SEPARATOR, SadAnalytics_Metrics_Calculator::DUNNING_STATUSES ),
		SadAnalytics_Admin_Pages::URL_PARAM_RANGE   => $sadanalytics_all_time,
	),
	$sadanalytics_admin_base
);

// Retention strip (folded into the hero's right column). Rates are never blended
// across providers, so each is a list filtered to providers that have a value;
// it collapses to one figure when a single provider has data.
$sadanalytics_ret_rows = ( isset( $sadanalytics_dash_retention ) && is_array( $sadanalytics_dash_retention ) )
	? array_values( array_filter( $sadanalytics_dash_retention, static function ( $r ) {
		return isset( $r['retention_bps'] ) && null !== $r['retention_bps'];
	} ) )
	: array();
// Every active provider's row (not just those with a published retention_bps),
// so the empty-state branch below can read the reason from the metadata of a
// row that failed to publish (@since 1.2.30).
$sadanalytics_ret_all = ( isset( $sadanalytics_dash_retention ) && is_array( $sadanalytics_dash_retention ) ) ? $sadanalytics_dash_retention : array();
$sadanalytics_cohorts_url = admin_url( 'admin.php?page=' . SadAnalytics_Admin_Pages::SLUG_COHORTS );
// Retention rate deltas (Task 4.1; basis-following since 1.2.24's
// caveat fix below). $sadanalytics_ret_rows carries provider_type + name
// but never a raw provider_id -- SadAnalytics_Metrics_Reader's pure slicer
// (retention_from_map()) deliberately keys its
// output by name/type, not id, so the reconciliation golden fixture stays
// id-agnostic. Resolve provider_type -> provider_id here instead, from the SAME
// SadAnalytics_Provider_Manager::get_active_providers() instance cache
// get_dashboard_metric_bundle() already warmed earlier in this request (memoized
// per request) -- so this costs no new query. Each rendered rate delta carries
// a composite "<rate_key>:<pid>" data-sadanalytics-delta hook (e.g. "retention_history:5")
// so the SAME AJAX swap loop that already replaces the money deltas also swaps
// these when the hero "Compare to" basis changes --
// SadAnalytics_Ajax_Handler::handle_get_hero_compare() merges rate deltas into the same
// keyed $deltas map using the identical "<rate_key>:<pid>" scheme (pid resolved
// there from the same get_active_providers() instance set), so first paint and
// the AJAX fragment can never target different elements.
$sadanalytics_provider_ids_by_type = array();
$sadanalytics_active_for_rates     = sadanalytics()->provider_manager ? sadanalytics()->provider_manager->get_active_providers() : array();
if ( ! is_wp_error( $sadanalytics_active_for_rates ) && is_array( $sadanalytics_active_for_rates ) ) {
	foreach ( $sadanalytics_active_for_rates as $sadanalytics_prov_type => $sadanalytics_prov_instance ) {
		$sadanalytics_provider_ids_by_type[ (string) $sadanalytics_prov_type ] = (int) $sadanalytics_prov_instance->get_provider_id();
	}
}
$sadanalytics_rate_delta = static function ( $sadanalytics_provider_type, $sadanalytics_rate_key ) use ( $sadanalytics_provider_ids_by_type, $sadanalytics_cmp ) {
	$sadanalytics_pid  = isset( $sadanalytics_provider_ids_by_type[ $sadanalytics_provider_type ] ) ? $sadanalytics_provider_ids_by_type[ $sadanalytics_provider_type ] : 0;
	$sadanalytics_rate = isset( $sadanalytics_cmp['rates'][ $sadanalytics_pid ][ $sadanalytics_rate_key ] ) ? $sadanalytics_cmp['rates'][ $sadanalytics_pid ][ $sadanalytics_rate_key ] : array();
	return sadanalytics_render_delta( array(
		'current'     => isset( $sadanalytics_rate['current'] ) ? $sadanalytics_rate['current'] : null,
		'baseline'    => isset( $sadanalytics_rate['baseline'] ) ? $sadanalytics_rate['baseline'] : null,
		'is_currency' => false,
		'good_up'     => true,
		// Composite key so SadAnalytics_Ajax_Handler::handle_get_hero_compare()'s single
		// $deltas map (and the existing generic JS swap loop) can target this
		// exact per-provider rate figure. @since 1.2.24
		'key'         => $sadanalytics_rate_key . ':' . $sadanalytics_pid,
	) );
};
?>
<section class="sadanalytics-band">
	<div class="sadanalytics-band-head">
		<div class="sadanalytics-sec-head-l">
			<h3 class="sadanalytics-sec-name"><?php esc_html_e( 'Where the business stands', 'sad-subscription-analytics' ); ?></h3>
			<span class="sadanalytics-sec-tag sadanalytics-live"><?php echo esc_html( sprintf( /* translators: %s: today's date, with a short month name (e.g. "Oct 17, 2026"). */ __( 'As of %s · Live', 'sad-subscription-analytics' ), date_i18n( SadAnalytics_Report_Range::short_date_format() ) ) ); ?></span>
			<span class="sadanalytics-shared-period-label"><?php esc_html_e( 'Compare to', 'sad-subscription-analytics' ); ?></span>
			<span class="sadanalytics-sec-control" data-sadanalytics-compare-period>
				<?php
				// Hero comparisons are always month-granular (spec 5.1), so this
				// explicitly requests the compare-mode picker's 'month' label set
				// (Last month / Same month last year / Pick a month) rather than
				// relying on the picker's own default -- explicit here, same as
				// every other scope var on this line, so a later reorder of the
				// dashboard's includes can never bleed the flow band's 'period' set
				// (dashboard-page.php) in here. See range-picker.php's docblock.
				$sadanalytics_range_mode     = 'compare';
				$sadanalytics_range_forward  = false;
				$sadanalytics_range_preset   = SadAnalytics_Report_Range::CMP_PREVIOUS;
				$sadanalytics_range_start    = '';
				$sadanalytics_range_end      = '';
				$sadanalytics_compare_labels = 'month';
				include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/range-picker.php';
				?>
			</span>
			<span class="sadanalytics-period-dates" data-sadanalytics-hero-compare-dates><?php echo esc_html( $sadanalytics_cmp_month_label ); ?></span>
		</div>
	</div>
	<div class="sadanalytics-band-body">
		<div class="sadanalytics-stock">
			<div class="sadanalytics-stock-hero">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'Monthly recurring revenue', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'mrr' ); ?></div>
				<div class="sadanalytics-hero-num sadanalytics-is-mrr"><a class="sadanalytics-hero-num-link" href="<?php echo esc_url( $sadanalytics_subs_current_url ); ?>"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_mrr, $sadanalytics_cur ) ); ?></a></div>
				<div class="sadanalytics-hero-sub">
					<?php
					/* translators: %s: number of subscriptions */
					echo esc_html( sprintf( _n( 'Across %s subscription.', 'Across %s subscriptions.', $sadanalytics_subs, 'sad-subscription-analytics' ), number_format_i18n( $sadanalytics_subs ) ) );
					?>
				</div>
				<?php
				echo wp_kses_post( sadanalytics_render_delta( array(
					'current'     => isset( $sadanalytics_cmp_current[ SadAnalytics_Comparable_History::KEY_MRR ] ) ? $sadanalytics_cmp_current[ SadAnalytics_Comparable_History::KEY_MRR ] : null,
					'baseline'    => isset( $sadanalytics_cmp_baseline[ SadAnalytics_Comparable_History::KEY_MRR ] ) ? $sadanalytics_cmp_baseline[ SadAnalytics_Comparable_History::KEY_MRR ] : null,
					'is_currency' => $sadanalytics_hero_specs[ SadAnalytics_Comparable_History::KEY_MRR ]['is_currency'],
					'good_up'     => $sadanalytics_hero_specs[ SadAnalytics_Comparable_History::KEY_MRR ]['good_up'],
					'currency'    => $sadanalytics_cur,
					'key'         => SadAnalytics_Comparable_History::KEY_MRR,
				) ) );
				?>
				<div class="sadanalytics-spark-wrap"><canvas class="sadanalytics-spark" data-sadanalytics-spark="<?php echo esc_attr( SadAnalytics_Comparable_History::KEY_MRR ); ?>" height="28" aria-hidden="true"></canvas></div>
				<?php
				// Target MRR (Task 19): one slot, two states. Unset -> an
				// unobtrusive "Set a target" link; set -> the gap-to-target
				// caption (sadanalytics_render_target_gap(), functions.php). Both open
				// the SAME modal (dashboard/target-modal.php, wired in
				// admin-dashboard.js), so the hero never shows two controls.
				// Deliberately placed here (after the MRR sparkline, before the
				// conditional .sadanalytics-mrr-split below, which only renders with 2+
				// providers), so this is the only slot with a guaranteed fixed
				// predecessor. The billing-period pie that used to follow moved
				// out of the hero into dashboard/splits-band.php (@since 1.2.32).
				?>
				<div class="sadanalytics-mrr-target-row">
					<?php if ( (int) $sadanalytics_target_mrr > 0 ) : ?>
						<button type="button" class="sadanalytics-mrr-target-open" data-sadanalytics-target-open>
							<?php echo wp_kses_post( sadanalytics_render_target_gap( (int) $sadanalytics_mrr, (int) $sadanalytics_target_mrr, $sadanalytics_cur ) ); ?>
						</button>
					<?php else : ?>
						<button type="button" class="sadanalytics-mrr-target-open sadanalytics-mrr-target-unset" data-sadanalytics-target-open><?php esc_html_e( 'Set a target', 'sad-subscription-analytics' ); ?></button>
					<?php endif; ?>
				</div>
				<?php
				// Per-provider MRR breakdown (Stripe / PMPro / Manual ...). Shown only
				// when 2+ providers contribute MRR, since a single provider would just
				// repeat the headline. Each row drills into that provider's
				// Subscriptions report (over all time), where the MRR card reconciles.
				$sadanalytics_mrr_split = ( isset( $sadanalytics_dash_mrr_split ) && is_array( $sadanalytics_dash_mrr_split ) ) ? $sadanalytics_dash_mrr_split : array();
				if ( count( $sadanalytics_mrr_split ) >= 2 ) :
					?>
					<ul class="sadanalytics-mrr-split">
						<?php foreach ( $sadanalytics_mrr_split as $sadanalytics_split_row ) : ?>
							<?php
							$sadanalytics_split_url = add_query_arg(
								array(
									'page'                              => SadAnalytics_Admin_Pages::SLUG_SUBSCRIPTIONS,
									SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER => $sadanalytics_split_row['provider_type'],
									SadAnalytics_Subscription_Status::URL_PARAM  => SadAnalytics_Subscription_Status::CURRENT,
									SadAnalytics_Admin_Pages::URL_PARAM_RANGE    => $sadanalytics_all_time,
								),
								$sadanalytics_admin_base
							);
							$sadanalytics_split_subs = isset( $sadanalytics_split_row['subscriptions'] ) ? (int) $sadanalytics_split_row['subscriptions'] : 0;
							/* translators: %s: number of subscriptions for this provider */
							$sadanalytics_split_subs_label = sprintf( _n( '%s subscription', '%s subscriptions', $sadanalytics_split_subs, 'sad-subscription-analytics' ), number_format_i18n( $sadanalytics_split_subs ) );
							?>
							<li class="sadanalytics-mrr-split-row">
								<span class="sadanalytics-mrr-split-label">
									<a class="sadanalytics-mrr-split-name sadanalytics-metric-value-link" href="<?php echo esc_url( $sadanalytics_split_url ); ?>"><?php echo esc_html( $sadanalytics_split_row['name'] ); ?></a>
									<span class="sadanalytics-mrr-split-count"><?php echo esc_html( $sadanalytics_split_subs_label ); ?></span>
								</span>
								<a class="sadanalytics-mrr-split-val sadanalytics-mono sadanalytics-metric-value-link" href="<?php echo esc_url( $sadanalytics_split_url ); ?>"><?php echo esc_html( sadanalytics_format_currency( (int) $sadanalytics_split_row['mrr'], $sadanalytics_cur ) ); ?></a>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<div class="sadanalytics-stock-foot">
					<span><?php esc_html_e( 'Annual run rate · 12 × MRR', 'sad-subscription-analytics' ); ?></span>
					<span class="sadanalytics-mono"><a class="sadanalytics-metric-value-link" href="<?php echo esc_url( $sadanalytics_revenue_url ); ?>"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_arr, $sadanalytics_cur ) ); ?></a></span>
				</div>
				<?php // ARPU (1.3.0): snapshot['arpu'], set by SadAnalytics_Metrics_Reader::with_combined_arpu(). ?>
				<div class="sadanalytics-stock-foot">
					<span><?php esc_html_e( 'ARPU · MRR ÷ paying customers', 'sad-subscription-analytics' ); ?></span>
					<span class="sadanalytics-mono">
						<?php if ( null === $sadanalytics_arpu ) : ?>
							<span class="sadanalytics-empty">&mdash;</span>
						<?php else : ?>
							<a class="sadanalytics-metric-value-link" href="<?php echo esc_url( $sadanalytics_customers_url ); ?>"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_arpu, $sadanalytics_cur ) ); ?></a>
						<?php endif; ?>
					</span>
				</div>
			</div>
			<div class="sadanalytics-stock-right">
				<div class="sadanalytics-stock-grid">
					<div class="sadanalytics-metric">
						<div class="sadanalytics-metric-label"><?php esc_html_e( 'Subscriptions', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'active-subscribers' ); ?></div>
						<div class="sadanalytics-metric-value"><a class="sadanalytics-metric-value-link" href="<?php echo esc_url( $sadanalytics_subs_current_url ); ?>"><?php echo esc_html( number_format_i18n( $sadanalytics_subs ) ); ?></a></div>
						<?php
						echo wp_kses_post( sadanalytics_render_delta( array(
							'current'     => isset( $sadanalytics_cmp_current[ SadAnalytics_Comparable_History::KEY_SUBS ] ) ? $sadanalytics_cmp_current[ SadAnalytics_Comparable_History::KEY_SUBS ] : null,
							'baseline'    => isset( $sadanalytics_cmp_baseline[ SadAnalytics_Comparable_History::KEY_SUBS ] ) ? $sadanalytics_cmp_baseline[ SadAnalytics_Comparable_History::KEY_SUBS ] : null,
							'is_currency' => $sadanalytics_hero_specs[ SadAnalytics_Comparable_History::KEY_SUBS ]['is_currency'],
							'good_up'     => $sadanalytics_hero_specs[ SadAnalytics_Comparable_History::KEY_SUBS ]['good_up'],
							'currency'    => $sadanalytics_cur,
							'key'         => SadAnalytics_Comparable_History::KEY_SUBS,
						) ) );
						?>
						<div class="sadanalytics-spark-wrap"><canvas class="sadanalytics-spark" data-sadanalytics-spark="<?php echo esc_attr( SadAnalytics_Comparable_History::KEY_SUBS ); ?>" height="28" aria-hidden="true"></canvas></div>
					</div>
					<div class="sadanalytics-metric">
						<div class="sadanalytics-metric-label"><?php esc_html_e( 'Avg lifetime value', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'avg-ltv' ); ?></div>
						<div class="sadanalytics-metric-value"><?php echo ( null === $sadanalytics_ltv ) ? '<span class="sadanalytics-empty">&mdash;</span>' : '<a class="sadanalytics-metric-value-link" href="' . esc_url( $sadanalytics_customers_url ) . '">' . esc_html( sadanalytics_format_currency( $sadanalytics_ltv, $sadanalytics_cur ) ) . '</a>'; ?></div>
						<div class="sadanalytics-metric-sub"><?php echo ( null === $sadanalytics_ltv ) ? esc_html__( 'Needs more closed history.', 'sad-subscription-analytics' ) : esc_html__( 'Per customer, all-time.', 'sad-subscription-analytics' ); ?></div>
						<?php
						echo wp_kses_post( sadanalytics_render_delta( array(
							'current'     => isset( $sadanalytics_cmp_current[ SadAnalytics_Comparable_History::KEY_LTV ] ) ? $sadanalytics_cmp_current[ SadAnalytics_Comparable_History::KEY_LTV ] : null,
							'baseline'    => isset( $sadanalytics_cmp_baseline[ SadAnalytics_Comparable_History::KEY_LTV ] ) ? $sadanalytics_cmp_baseline[ SadAnalytics_Comparable_History::KEY_LTV ] : null,
							'is_currency' => $sadanalytics_hero_specs[ SadAnalytics_Comparable_History::KEY_LTV ]['is_currency'],
							'good_up'     => $sadanalytics_hero_specs[ SadAnalytics_Comparable_History::KEY_LTV ]['good_up'],
							'currency'    => $sadanalytics_cur,
							'key'         => SadAnalytics_Comparable_History::KEY_LTV,
						) ) );
						?>
						<div class="sadanalytics-spark-wrap"><canvas class="sadanalytics-spark" data-sadanalytics-spark="<?php echo esc_attr( SadAnalytics_Comparable_History::KEY_LTV ); ?>" height="28" aria-hidden="true"></canvas></div>
					</div>
					<div class="sadanalytics-metric">
						<div class="sadanalytics-metric-label"><?php esc_html_e( 'Customers', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'customers' ); ?></div>
						<div class="sadanalytics-metric-value"><a class="sadanalytics-metric-value-link" href="<?php echo esc_url( $sadanalytics_customers_url ); ?>"><?php echo esc_html( number_format_i18n( $sadanalytics_cust ) ); ?></a></div>
						<?php
						echo wp_kses_post( sadanalytics_render_delta( array(
							'current'     => isset( $sadanalytics_cmp_current[ SadAnalytics_Comparable_History::KEY_CUSTOMERS ] ) ? $sadanalytics_cmp_current[ SadAnalytics_Comparable_History::KEY_CUSTOMERS ] : null,
							'baseline'    => isset( $sadanalytics_cmp_baseline[ SadAnalytics_Comparable_History::KEY_CUSTOMERS ] ) ? $sadanalytics_cmp_baseline[ SadAnalytics_Comparable_History::KEY_CUSTOMERS ] : null,
							'is_currency' => $sadanalytics_hero_specs[ SadAnalytics_Comparable_History::KEY_CUSTOMERS ]['is_currency'],
							'good_up'     => $sadanalytics_hero_specs[ SadAnalytics_Comparable_History::KEY_CUSTOMERS ]['good_up'],
							'currency'    => $sadanalytics_cur,
							'key'         => SadAnalytics_Comparable_History::KEY_CUSTOMERS,
						) ) );
						?>
						<div class="sadanalytics-spark-wrap"><canvas class="sadanalytics-spark" data-sadanalytics-spark="<?php echo esc_attr( SadAnalytics_Comparable_History::KEY_CUSTOMERS ); ?>" height="28" aria-hidden="true"></canvas></div>
					</div>
					<div class="sadanalytics-metric">
						<div class="sadanalytics-metric-label"><?php esc_html_e( 'At-risk MRR', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'at-risk-mrr' ); ?></div>
						<div class="sadanalytics-metric-value"><a class="sadanalytics-metric-value-link" href="<?php echo esc_url( $sadanalytics_risk_url ); ?>"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_risk, $sadanalytics_cur ) ); ?></a></div>
						<div class="sadanalytics-metric-sub"><a class="sadanalytics-metric-sub-link" href="<?php echo esc_url( $sadanalytics_risk_url ); ?>"><?php esc_html_e( 'View at-risk subscriptions', 'sad-subscription-analytics' ); ?> &rarr;</a></div>
						<?php
						echo wp_kses_post( sadanalytics_render_delta( array(
							'current'     => isset( $sadanalytics_cmp_current[ SadAnalytics_Comparable_History::KEY_AT_RISK ] ) ? $sadanalytics_cmp_current[ SadAnalytics_Comparable_History::KEY_AT_RISK ] : null,
							'baseline'    => isset( $sadanalytics_cmp_baseline[ SadAnalytics_Comparable_History::KEY_AT_RISK ] ) ? $sadanalytics_cmp_baseline[ SadAnalytics_Comparable_History::KEY_AT_RISK ] : null,
							'is_currency' => $sadanalytics_hero_specs[ SadAnalytics_Comparable_History::KEY_AT_RISK ]['is_currency'],
							'good_up'     => $sadanalytics_hero_specs[ SadAnalytics_Comparable_History::KEY_AT_RISK ]['good_up'],
							'currency'    => $sadanalytics_cur,
							'key'         => SadAnalytics_Comparable_History::KEY_AT_RISK,
						) ) );
						?>
						<div class="sadanalytics-spark-wrap"><canvas class="sadanalytics-spark" data-sadanalytics-spark="<?php echo esc_attr( SadAnalytics_Comparable_History::KEY_AT_RISK ); ?>" height="28" aria-hidden="true"></canvas></div>
					</div>
				</div>
				<div class="sadanalytics-stock-retention">
					<div class="sadanalytics-stock-retention-grid">
						<div class="sadanalytics-metric">
							<div class="sadanalytics-metric-label"><?php esc_html_e( '90-day retention', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'retention-90' ); ?></div>
							<?php if ( empty( $sadanalytics_ret_rows ) ) : ?>
								<div class="sadanalytics-metric-value"><span class="sadanalytics-empty">&mdash;</span></div>
								<div class="sadanalytics-metric-sub">
									<?php
									$sadanalytics_ret_reasons = array();
									foreach ( $sadanalytics_ret_all as $sadanalytics_rr_row ) {
										$sadanalytics_m = isset( $sadanalytics_rr_row['meta'] ) ? $sadanalytics_rr_row['meta'] : null;
										if ( ! is_array( $sadanalytics_m ) || empty( $sadanalytics_m['insufficient_data'] ) ) {
											continue;
										}
										$sadanalytics_reason = '';
										// Guard every field this branch reads: a partial metadata
										// payload must fall back to the generic caption below, never
										// print an undefined-index "0 of the 0 subscribers needed."
										if ( isset( $sadanalytics_m['cohort_count'], $sadanalytics_m['min_cohort_threshold'], $sadanalytics_m['pooled_subscribers'], $sadanalytics_m['min_sample_threshold'] ) ) {
											if ( (int) $sadanalytics_m['cohort_count'] < (int) $sadanalytics_m['min_cohort_threshold'] ) {
												$sadanalytics_reason = sprintf(
													/* translators: %s: minimum cohort count */
													__( 'Fewer than %s measurable cohorts yet.', 'sad-subscription-analytics' ),
													number_format_i18n( (int) $sadanalytics_m['min_cohort_threshold'] )
												);
											} else {
												$sadanalytics_reason = sprintf(
													/* translators: 1: pooled subscriber count, 2: required minimum */
													__( 'Sample too small: %1$s of the %2$s subscribers needed.', 'sad-subscription-analytics' ),
													number_format_i18n( (int) $sadanalytics_m['pooled_subscribers'] ),
													number_format_i18n( (int) $sadanalytics_m['min_sample_threshold'] )
												);
											}
										}
										if ( '' === $sadanalytics_reason ) {
											continue;
										}
										// Attribute each reason to its provider. Without this, a
										// multi-provider install shows one unattributed sentence and
										// the reader cannot tell which provider it describes.
										$sadanalytics_label         = isset( $sadanalytics_rr_row['name'] ) ? (string) $sadanalytics_rr_row['name'] : '';
										$sadanalytics_ret_reasons[] = ( '' !== $sadanalytics_label )
											? sprintf(
												/* translators: 1: provider name, 2: why retention could not be published. */
												__( '%1$s: %2$s', 'sad-subscription-analytics' ),
												$sadanalytics_label,
												$sadanalytics_reason
											)
											: $sadanalytics_reason;
									}
									$sadanalytics_ret_reason = implode( ' ', $sadanalytics_ret_reasons );
									echo esc_html( '' !== $sadanalytics_ret_reason ? $sadanalytics_ret_reason : __( 'Not enough history yet.', 'sad-subscription-analytics' ) );
									?>
								</div>
							<?php elseif ( 1 === count( $sadanalytics_ret_rows ) ) : ?>
								<div class="sadanalytics-metric-value"><a class="sadanalytics-metric-value-link" href="<?php echo esc_url( $sadanalytics_cohorts_url ); ?>"><?php echo esc_html( sadanalytics_format_bps( $sadanalytics_ret_rows[0]['retention_bps'], 1 ) ); ?></a></div>
								<div class="sadanalytics-metric-sub">
									<?php
									$sadanalytics_m     = isset( $sadanalytics_ret_rows[0]['meta'] ) ? $sadanalytics_ret_rows[0]['meta'] : null;
									$sadanalytics_n_sub = ( is_array( $sadanalytics_m ) && isset( $sadanalytics_m['pooled_subscribers'] ) ) ? (int) $sadanalytics_m['pooled_subscribers'] : (int) $sadanalytics_ret_rows[0]['base_count'];
									// 6 = the pre-adaptive fixed lookback; a wider window is worth calling out.
									if ( is_array( $sadanalytics_m ) && isset( $sadanalytics_m['window_months'] ) && (int) $sadanalytics_m['window_months'] > 6 ) {
										/* translators: 1: subscriber count, 2: month count */
										echo esc_html( sprintf( _n( 'Of %1$s subscriber over %2$s months.', 'Of %1$s subscribers over %2$s months.', $sadanalytics_n_sub, 'sad-subscription-analytics' ), number_format_i18n( $sadanalytics_n_sub ), number_format_i18n( (int) $sadanalytics_m['window_months'] ) ) );
									} else {
										/* translators: %s: pooled subscriber count for the retention figure */
										echo esc_html( sprintf( _n( 'Of %s pooled subscriber.', 'Of %s pooled subscribers.', $sadanalytics_n_sub, 'sad-subscription-analytics' ), number_format_i18n( $sadanalytics_n_sub ) ) );
									}
									?>
								</div>
								<?php echo wp_kses_post( $sadanalytics_rate_delta( $sadanalytics_ret_rows[0]['provider_type'], SadAnalytics_Comparable_History::KEY_RETENTION ) ); ?>
							<?php else : ?>
								<div class="sadanalytics-metric-value-list">
									<?php foreach ( $sadanalytics_ret_rows as $sadanalytics_r ) : ?>
										<span class="sadanalytics-ret-mini"><strong><?php echo esc_html( sadanalytics_format_bps( $sadanalytics_r['retention_bps'], 1 ) ); ?></strong> <?php echo esc_html( $sadanalytics_r['name'] ); ?> <?php echo wp_kses_post( $sadanalytics_rate_delta( $sadanalytics_r['provider_type'], SadAnalytics_Comparable_History::KEY_RETENTION ) ); ?></span>
									<?php endforeach; ?>
								</div>
							<?php endif; ?>
						</div>
						<?php $sadanalytics_nrr_live = isset( $sadanalytics_cmp['live_nrr_bps'] ) ? $sadanalytics_cmp['live_nrr_bps'] : null; ?>
						<div class="sadanalytics-metric">
							<div class="sadanalytics-metric-label"><?php esc_html_e( 'Net revenue retention (live)', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'nrr-live' ); ?></div>
							<?php if ( null === $sadanalytics_nrr_live ) : ?>
								<div class="sadanalytics-metric-value"><span class="sadanalytics-empty">&mdash;</span></div>
								<div class="sadanalytics-metric-sub"><?php esc_html_e( 'Needs a prior month of history.', 'sad-subscription-analytics' ); ?></div>
							<?php else : ?>
								<div class="sadanalytics-metric-value"><?php echo esc_html( sadanalytics_format_bps( $sadanalytics_nrr_live, 1 ) ); ?></div>
								<div class="sadanalytics-metric-sub"><?php esc_html_e( "Last month's revenue base, re-measured now.", 'sad-subscription-analytics' ); ?></div>
							<?php endif; ?>
						</div>
						<?php
						// NOTE (2026-07-13): the "Gross revenue retention (lagging cohorts)"
						// metric block was removed from display here per request. It showed
						// Stripe at 109.3% despite the tooltip claiming GRR never exceeds
						// 100% -- a real inconsistency that was never resolved. The underlying
						// computation (grr_bps/nrr_bps) has since been removed entirely
						// (review-implementation, 2026-08); there is nothing left to re-add.
						?>
					</div>
				</div>
			</div>
		</div>
	</div>
</section>
