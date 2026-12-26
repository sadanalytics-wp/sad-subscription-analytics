<?php
/**
 * Dashboard "Trial -> paid conversion" panel (Admin UI Redesign). Shows the
 * WP-signup conversion rate (of the WordPress users who registered 30-90 days
 * ago holding a selected Trial Role, how many became paying customers; driven
 * by the Trial Roles multi-select in Settings -> General) and, beside it, the
 * provider trial rate (native provider trials that became paying).
 *
 * Expects in scope: $sadanalytics_conv_bps (int|null rate in basis points),
 * $sadanalytics_conv_meta (array: numerator, denominator, trial_roles, insufficient_data),
 * $sadanalytics_prov_conv_bps (int|null provider trial rate in basis points).
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_conv_meta     = isset( $sadanalytics_conv_meta ) && is_array( $sadanalytics_conv_meta ) ? $sadanalytics_conv_meta : array();
$sadanalytics_conv_bps      = isset( $sadanalytics_conv_bps ) ? $sadanalytics_conv_bps : null;
$sadanalytics_prov_conv_bps = isset( $sadanalytics_prov_conv_bps ) ? $sadanalytics_prov_conv_bps : null;

$sadanalytics_conv_num   = isset( $sadanalytics_conv_meta['numerator'] ) ? (int) $sadanalytics_conv_meta['numerator'] : 0;
$sadanalytics_conv_denom = isset( $sadanalytics_conv_meta['denominator'] ) ? (int) $sadanalytics_conv_meta['denominator'] : 0;
$sadanalytics_conv_short = ! empty( $sadanalytics_conv_meta['insufficient_data'] ) || null === $sadanalytics_conv_bps;

// Map the selected role slugs to display names for the trial-accounts caption.
$sadanalytics_conv_roles    = ( isset( $sadanalytics_conv_meta['trial_roles'] ) && is_array( $sadanalytics_conv_meta['trial_roles'] ) ) ? $sadanalytics_conv_meta['trial_roles'] : array();
$sadanalytics_eligible_map  = sadanalytics_get_eligible_trial_roles();
$sadanalytics_role_labels   = array();
foreach ( $sadanalytics_conv_roles as $sadanalytics_role_slug ) {
	$sadanalytics_role_labels[] = isset( $sadanalytics_eligible_map[ $sadanalytics_role_slug ] ) ? $sadanalytics_eligible_map[ $sadanalytics_role_slug ] : $sadanalytics_role_slug;
}
if ( ! $sadanalytics_role_labels ) {
	$sadanalytics_roles_text = __( 'No trial role is selected.', 'sad-subscription-analytics' );
} elseif ( 1 === count( $sadanalytics_role_labels ) ) {
	/* translators: %s: name of the WordPress role selected as the trial role. */
	$sadanalytics_roles_text = sprintf( __( 'WordPress users with the %s role.', 'sad-subscription-analytics' ), $sadanalytics_role_labels[0] );
} else {
	/* translators: %s: comma-separated list of the WordPress role names selected as trial roles. */
	$sadanalytics_roles_text = sprintf( __( 'WordPress users with one of these roles: %s.', 'sad-subscription-analytics' ), implode( ', ', $sadanalytics_role_labels ) );
}

$sadanalytics_customers_url = admin_url( 'admin.php?page=' . SadAnalytics_Admin_Pages::SLUG_CONVERSIONS );
?>
<section class="sadanalytics-band">
	<div class="sadanalytics-band-head">
		<div class="sadanalytics-sec-head-l">
			<h3 class="sadanalytics-sec-name"><?php esc_html_e( 'Trial → paid conversion', 'sad-subscription-analytics' ); ?></h3>
			<span class="sadanalytics-sec-tag"><?php esc_html_e( 'Last 90 days', 'sad-subscription-analytics' ); ?></span>
		</div>
		<a class="sadanalytics-sec-report" href="<?php echo esc_url( $sadanalytics_customers_url ); ?>"><?php esc_html_e( 'View conversions', 'sad-subscription-analytics' ); ?> &rarr;</a>
	</div>
	<div class="sadanalytics-band-body">
		<div class="sadanalytics-metrics sadanalytics-cols-4">
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'WordPress signup rate', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'wp-signup-rate' ); ?></div>
				<div class="sadanalytics-metric-value">
					<?php
					if ( $sadanalytics_conv_short ) {
						echo '<span class="sadanalytics-empty">&mdash;</span>';
					} else {
						echo esc_html( sadanalytics_format_bps( $sadanalytics_conv_bps, 1 ) );
					}
					?>
				</div>
				<div class="sadanalytics-metric-sub"><?php esc_html_e( 'Free accounts that became paying customers.', 'sad-subscription-analytics' ); ?></div>
			</div>
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'Trial accounts', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'trial-accounts' ); ?></div>
				<div class="sadanalytics-metric-value"><?php echo esc_html( number_format_i18n( $sadanalytics_conv_denom ) ); ?></div>
				<div class="sadanalytics-metric-sub"><?php echo esc_html( $sadanalytics_roles_text ); ?></div>
			</div>
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'Converted to paid', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'converted-to-paid' ); ?></div>
				<div class="sadanalytics-metric-value"><?php echo esc_html( number_format_i18n( $sadanalytics_conv_num ) ); ?></div>
				<div class="sadanalytics-metric-sub"><?php esc_html_e( 'Made a payment after signing up.', 'sad-subscription-analytics' ); ?></div>
			</div>
			<div class="sadanalytics-metric">
				<div class="sadanalytics-metric-label"><?php esc_html_e( 'Provider trial rate', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'provider-trial-rate' ); ?></div>
				<div class="sadanalytics-metric-value">
					<?php
					if ( null === $sadanalytics_prov_conv_bps ) {
						echo '<span class="sadanalytics-empty">&mdash;</span>';
					} else {
						echo esc_html( sadanalytics_format_bps( $sadanalytics_prov_conv_bps, 1 ) );
					}
					?>
				</div>
				<div class="sadanalytics-metric-sub"><?php esc_html_e( 'Native provider trials that became paying.', 'sad-subscription-analytics' ); ?></div>
			</div>
		</div>
	</div>
</section>
