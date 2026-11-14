<?php
/**
 * Dashboard "What changed" flow panel (Admin UI Redesign). Renders the range's
 * movement (net new MRR, new customers, cancellations split, cash collected
 * split). Each of the four top cards carries a delta vs the comparison window
 * with no caption: the Dashboard shows the period's and the comparison's dates
 * once, beside their dropdowns (1.3.0; New customers alone compared before,
 * with the dates under it). Works at first paint AND as the sadanalytics_get_flow AJAX
 * fragment, so it reads only its injected scope.
 *
 * Expects in scope: $sadanalytics_flow ({ current, prior }), $sadanalytics_dash_currency,
 * $sadanalytics_range_preset, $sadanalytics_range_start, $sadanalytics_range_end.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_flow = isset( $sadanalytics_flow ) && is_array( $sadanalytics_flow ) ? $sadanalytics_flow : array();
$sadanalytics_now  = isset( $sadanalytics_flow['current'] ) && is_array( $sadanalytics_flow['current'] ) ? $sadanalytics_flow['current'] : array();
$sadanalytics_was  = isset( $sadanalytics_flow['prior'] ) && is_array( $sadanalytics_flow['prior'] ) ? $sadanalytics_flow['prior'] : array();
$sadanalytics_ccy  = isset( $sadanalytics_dash_currency ) ? (string) $sadanalytics_dash_currency : sadanalytics_get_majority_currency();

$sadanalytics_get = static function ( $arr, $key ) {
	return isset( $arr[ $key ] ) ? (int) $arr[ $key ] : 0;
};

// One card's delta vs the comparison window, the change alone.
$sadanalytics_delta = static function ( $key, $current, $baseline, $is_currency, $good_up ) use ( $sadanalytics_ccy ) {
	return sadanalytics_render_delta( array(
		'current'     => $current,
		'baseline'    => $baseline,
		'is_currency' => $is_currency,
		'good_up'     => $good_up,
		'currency'    => $sadanalytics_ccy,
		'key'         => $key,
	) );
};
$sadanalytics_cancelled = static function ( $arr ) use ( $sadanalytics_get ) {
	return $sadanalytics_get( $arr, 'cancellations_voluntary' ) + $sadanalytics_get( $arr, 'cancellations_involuntary' );
};

$sadanalytics_report_url = add_query_arg(
	array(
		'page'  => SadAnalytics_Admin_Pages::SLUG_REVENUE,
		'range' => isset( $sadanalytics_range_preset ) ? $sadanalytics_range_preset : '',
		'start' => isset( $sadanalytics_range_start ) ? $sadanalytics_range_start : '',
		'end'   => isset( $sadanalytics_range_end ) ? $sadanalytics_range_end : '',
	),
	admin_url( 'admin.php' )
);
?>
<section class="sadanalytics-band">
	<div class="sadanalytics-band-head">
		<div class="sadanalytics-sec-head-l">
			<h3 class="sadanalytics-sec-name"><?php esc_html_e( 'What changed', 'sad-subscription-analytics' ); ?></h3>
			<span class="sadanalytics-sec-tag sadanalytics-flow"><?php esc_html_e( 'Over a period', 'sad-subscription-analytics' ); ?></span>
			<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/dashboard/period-tag.php'; ?>
		</div>
		<a class="sadanalytics-sec-report" href="<?php echo esc_url( $sadanalytics_report_url ); ?>"><?php esc_html_e( 'View report', 'sad-subscription-analytics' ); ?> &rarr;</a>
	</div>
	<div class="sadanalytics-band-body">
		<div class="sadanalytics-metrics sadanalytics-cols-4">
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'Cash collected', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'cash-collected' ); ?></div>
				<div class="sadanalytics-metric-value"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_get( $sadanalytics_now, 'cash_total' ), $sadanalytics_ccy ) ); ?></div>
				<div class="sadanalytics-metric-sub">
					<?php
					echo esc_html( sprintf(
						/* translators: 1: cash from new customers, 2: cash from returning customers */
						__( '%1$s new, %2$s returning', 'sad-subscription-analytics' ),
						sadanalytics_format_currency( $sadanalytics_get( $sadanalytics_now, 'cash_new' ), $sadanalytics_ccy ),
						sadanalytics_format_currency( $sadanalytics_get( $sadanalytics_now, 'cash_returning' ), $sadanalytics_ccy )
					) );
					?>
				</div>
				<?php echo wp_kses_post( $sadanalytics_delta( 'cash_total', $sadanalytics_get( $sadanalytics_now, 'cash_total' ), $sadanalytics_get( $sadanalytics_was, 'cash_total' ), true, true ) ); ?>
			</div>
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'New customers', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'new-customers' ); ?></div>
				<div class="sadanalytics-metric-value"><?php echo esc_html( number_format_i18n( $sadanalytics_get( $sadanalytics_now, 'new_customers' ) ) ); ?></div>
				<?php echo wp_kses_post( $sadanalytics_delta( 'new_customers', $sadanalytics_get( $sadanalytics_now, 'new_customers' ), $sadanalytics_get( $sadanalytics_was, 'new_customers' ), false, true ) ); ?>
			</div>
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'Cancellations', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'cancellations' ); ?></div>
				<div class="sadanalytics-metric-value"><?php echo esc_html( number_format_i18n( $sadanalytics_cancelled( $sadanalytics_now ) ) ); ?></div>
				<div class="sadanalytics-metric-sub">
					<?php
					echo esc_html( sprintf(
						/* translators: 1: voluntary cancellation count, 2: involuntary cancellation count */
						__( '%1$s voluntary, %2$s involuntary', 'sad-subscription-analytics' ),
						number_format_i18n( $sadanalytics_get( $sadanalytics_now, 'cancellations_voluntary' ) ),
						number_format_i18n( $sadanalytics_get( $sadanalytics_now, 'cancellations_involuntary' ) )
					) );
					?>
				</div>
				<?php echo wp_kses_post( $sadanalytics_delta( 'cancellations', $sadanalytics_cancelled( $sadanalytics_now ), $sadanalytics_cancelled( $sadanalytics_was ), false, false ) ); ?>
			</div>
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'New Customers MRR', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'new-customers-mrr' ); ?></div>
				<div class="sadanalytics-metric-value"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_get( $sadanalytics_now, 'mv_new' ), $sadanalytics_ccy ) ); ?></div>
				<?php
				// No baseline when the cached payload predates the prior window's new MRR
				// (a cache filled before 1.3.0): the delta then renders its empty
				// placeholder rather than the whole figure as growth.
				$sadanalytics_was_new = isset( $sadanalytics_was['mv_new'] ) ? (int) $sadanalytics_was['mv_new'] : null;
				echo wp_kses_post( $sadanalytics_delta( 'mv_new', $sadanalytics_get( $sadanalytics_now, 'mv_new' ), $sadanalytics_was_new, true, true ) );
				?>
			</div>
		</div>

		<div class="sadanalytics-flow-mv">
			<div class="sadanalytics-flow-mv-label"><?php esc_html_e( 'MRR movement', 'sad-subscription-analytics' ); ?></div>
			<div class="sadanalytics-metrics sadanalytics-cols-5">
				<div class="sadanalytics-metric">
					<div class="sadanalytics-metric-label"><?php esc_html_e( 'Reactivation', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'mv-reactivation' ); ?></div>
					<div class="sadanalytics-metric-value"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_get( $sadanalytics_now, 'mv_reactivation' ), $sadanalytics_ccy ) ); ?></div>
				</div>
				<div class="sadanalytics-metric">
					<div class="sadanalytics-metric-label"><?php esc_html_e( 'Expansion', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'mv-expansion' ); ?></div>
					<div class="sadanalytics-metric-value"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_get( $sadanalytics_now, 'mv_expansion' ), $sadanalytics_ccy ) ); ?></div>
				</div>
				<div class="sadanalytics-metric">
					<div class="sadanalytics-metric-label"><?php esc_html_e( 'Contraction', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'mv-contraction' ); ?></div>
					<div class="sadanalytics-metric-value"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_get( $sadanalytics_now, 'mv_contraction' ), $sadanalytics_ccy ) ); ?></div>
				</div>
				<div class="sadanalytics-metric">
					<div class="sadanalytics-metric-label"><?php esc_html_e( 'Churn', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'mv-churn' ); ?></div>
					<div class="sadanalytics-metric-value"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_get( $sadanalytics_now, 'mv_churn' ), $sadanalytics_ccy ) ); ?></div>
				</div>
				<div class="sadanalytics-metric">
					<div class="sadanalytics-metric-label"><?php esc_html_e( 'Net new MRR', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'net-new-mrr' ); ?></div>
					<div class="sadanalytics-metric-value"><?php echo esc_html( sadanalytics_format_currency( $sadanalytics_get( $sadanalytics_now, 'mv_net_new' ), $sadanalytics_ccy ) ); ?></div>
				</div>
			</div>
		</div>
		<p class="sadanalytics-flow-formula sadanalytics-u-muted"><?php esc_html_e( 'Net new MRR = New Customers MRR + Reactivation + Expansion − Contraction − Churn', 'sad-subscription-analytics' ); ?></p>
		<?php
		// The snapshot-vs-movement reconciliation residual ("Unattributed") is shown
		// on the Revenue report, where the monthly table gives it context. On this
		// single-period dashboard band it is mostly the basis difference between the
		// raw monthly-amount opening and the official MRR snapshot (trials, paused,
		// discounts), so it is intentionally not surfaced here. The value is still in
		// the cached flow payload ('mv_unattributed') for anyone who needs it.
		?>
	</div>
</section>
