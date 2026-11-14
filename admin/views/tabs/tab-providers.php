<?php
/**
 * Settings tab — Payment Providers.
 *
 * Outputs the Payment Providers panel which includes the per-provider
 * connection card(s) via the connection-status partial.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="sadanalytics-set-wrap">
	<div class="sadanalytics-set-section">
		<div class="sadanalytics-set-h" style="margin-bottom:4px"><?php esc_html_e( 'Payment Providers', 'sad-subscription-analytics' ); ?></div>
		<p class="sadanalytics-set-desc" style="margin-bottom:18px"><?php esc_html_e( 'Connect one or more payment providers to begin syncing subscription data.', 'sad-subscription-analytics' ); ?></p>
		<?php include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/connection-status.php'; ?>
	</div>
</div>
