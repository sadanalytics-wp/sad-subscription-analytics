<?php
/**
 * Shared report toolbar: range picker + filter chips + group-by + search, plus
 * an actions slot where the sadanalytics_report_toolbar action lets another
 * plugin print its own buttons.
 *
 * Expects in scope: $sadanalytics_report, $sadanalytics_report_filters, $sadanalytics_range_preset,
 * $sadanalytics_range_start, $sadanalytics_range_end, $sadanalytics_range_forward, $sadanalytics_group_current,
 * $sadanalytics_report_q.
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_group_labels = array(
	SadAnalytics_Report_Group::GROUP_PLAN           => __( 'Plan / product', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_STATUS         => __( 'Status', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_PROVIDER       => __( 'Source', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_SOURCE         => __( 'Source', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_INTERVAL       => __( 'Billing interval', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_TENURE_BAND    => __( 'Tenure', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_MONTH          => __( 'Month', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_TYPE           => __( 'Type', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_TENURE         => __( 'New vs returning', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_PAYMENT_METHOD => __( 'Payment method', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_REFERRAL       => __( 'Referral source', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_TRIAL_SOURCE   => __( 'Trial source', 'sad-subscription-analytics' ),
);
// A report labels the dimensions of its own (SadAnalytics_Report::group_options());
// `+` keeps the core label of every core dimension.
$sadanalytics_group_labels += (array) $sadanalytics_report->group_options();
$sadanalytics_group_id = 'sadanalytics-group-' . sanitize_html_class( $sadanalytics_report->id() );
?>
<div class="sadanalytics-report-toolbar" data-sadanalytics-report-toolbar data-report="<?php echo esc_attr( $sadanalytics_report->id() ); ?>">
	<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/range-picker.php'; ?>

	<div class="sadanalytics-report-filters">
		<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/report/filter-chips.php'; ?>
	</div>

	<?php $sadanalytics_group_fields = $sadanalytics_report->group_fields(); ?>
	<?php if ( ! empty( $sadanalytics_group_fields ) ) : ?>
		<div class="sadanalytics-report-groupby">
			<label class="sadanalytics-groupby-label" for="<?php echo esc_attr( $sadanalytics_group_id ); ?>"><?php esc_html_e( 'Group by', 'sad-subscription-analytics' ); ?></label>
			<select id="<?php echo esc_attr( $sadanalytics_group_id ); ?>" class="sadanalytics-groupby-select" data-sadanalytics-groupby>
				<option value=""><?php esc_html_e( 'None', 'sad-subscription-analytics' ); ?></option>
				<?php foreach ( $sadanalytics_group_fields as $sadanalytics_dim ) :
					$sadanalytics_dim_lbl = isset( $sadanalytics_group_labels[ $sadanalytics_dim ] ) ? $sadanalytics_group_labels[ $sadanalytics_dim ] : $sadanalytics_dim;
					?>
					<option value="<?php echo esc_attr( $sadanalytics_dim ); ?>"<?php selected( isset( $sadanalytics_group_current ) ? $sadanalytics_group_current : '', $sadanalytics_dim ); ?>><?php echo esc_html( $sadanalytics_dim_lbl ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
	<?php endif; ?>

	<div class="sadanalytics-report-search">
		<input type="search" class="sadanalytics-report-q" value="<?php echo esc_attr( isset( $sadanalytics_report_q ) ? $sadanalytics_report_q : '' ); ?>" placeholder="<?php esc_attr_e( 'Search', 'sad-subscription-analytics' ); ?>" data-sadanalytics-search>
	</div>

	<div class="sadanalytics-report-actions"><?php
		/**
		 * Fires in the report toolbar's actions slot, where another plugin prints
		 * extra buttons. Nothing listens in this plugin, so the slot is empty.
		 *
		 * @since 1.3.0
		 * @since 1.3.3 Its slot's class is .sadanalytics-report-actions.
		 * @param array $context { report: string, filters: array }.
		 */
		do_action( 'sadanalytics_report_toolbar', array( 'report' => $sadanalytics_report->id(), 'filters' => $sadanalytics_report_filters ) );
		?></div>
</div>
