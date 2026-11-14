<?php
/**
 * Shared report toolbar: range picker + filter chips + group-by + search, plus
 * the sadanalytics_report_toolbar seam where the SadAnalytics Pro add-on renders its Export CSV
 * button (the export moved out of the free core at Milestone 4b).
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
	SadAnalytics_Report_Group::GROUP_DUE_MONTH      => __( 'Due month', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_DUE_WEEK       => __( 'Due week', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_TYPE           => __( 'Type', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_TENURE         => __( 'New vs returning', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_PAYMENT_METHOD => __( 'Payment method', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_REFERRAL       => __( 'Referral source', 'sad-subscription-analytics' ),
	SadAnalytics_Report_Group::GROUP_TRIAL_SOURCE   => __( 'Trial source', 'sad-subscription-analytics' ),
);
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

	<div class="sadanalytics-report-export">
		<?php
		/**
		 * Fires in the report toolbar, where add-ons render extra buttons. The
		 * SadAnalytics Pro add-on's SadAnalytics_Report_Export listener renders the "Export CSV"
		 * button here (Milestone 4b). Without it, the free core renders the
		 * locked button below instead.
		 *
		 * @since 1.3.0
		 * @param array $context { report: string, filters: array }.
		 */
		do_action( 'sadanalytics_report_toolbar', array( 'report' => $sadanalytics_report->id(), 'filters' => $sadanalytics_report_filters ) );

		// Export is Pro (decision D3). While no add-on claims it, show a locked
		// button linking to the pricing page, as Manual Payments and Upcoming
		// Payments show locked pages (decision D5). It looks like Pro's working
		// button plus a lock and a Pro tag, and explains itself in the
		// Dashboard's explainer bubble (.sadanalytics-tip) on hover and keyboard focus.
		if ( ! SadAnalytics_Admin_Pages::is_feature_claimed( SadAnalytics_Admin_Pages::FEATURE_EXPORT ) ) :
			?>
			<span class="sadanalytics-tip sadanalytics-locked-tip"><a class="sadanalytics-btn sadanalytics-btn-ghost sadanalytics-btn-locked" href="<?php echo esc_url( sadanalytics_pro_url() ); ?>" target="_blank" rel="noopener noreferrer" aria-describedby="sadanalytics-export-locked-tip"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg><?php esc_html_e( 'Export CSV', 'sad-subscription-analytics' ); ?> <span class="sadanalytics-pro-tag"><?php esc_html_e( 'Pro', 'sad-subscription-analytics' ); ?></span></a><span class="sadanalytics-tip-bubble" role="tooltip" id="sadanalytics-export-locked-tip"><?php esc_html_e( 'Exporting to CSV is a Pro feature', 'sad-subscription-analytics' ); ?></span></span>
			<?php
		endif;
		?>
	</div>
</div>
