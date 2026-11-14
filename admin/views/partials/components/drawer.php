<?php
/**
 * Drawer shell — 460px right-side slide-in.
 *
 * Empty in Phase 13. Phase 14 (Customers + Transactions) fills it on
 * customer-row click via JS. Backdrop click / Escape close in M3 JS.
 *
 * Phase 13 M3.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sadanalytics_drawer' ) ) :
	/**
	 * Render the drawer shell. JS controls visibility via .is-open class.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	function sadanalytics_drawer() {
		?>
		<div class="sadanalytics-drawer-backdrop" data-sadanalytics-drawer-backdrop hidden></div>
		<aside class="sadanalytics-drawer" role="dialog" aria-modal="true" aria-hidden="true" data-sadanalytics-drawer>
			<button type="button" class="sadanalytics-drawer-close" data-sadanalytics-drawer-close aria-label="<?php esc_attr_e( 'Close', 'sad-subscription-analytics' ); ?>">&times;</button>
			<div class="sadanalytics-drawer-body" data-sadanalytics-drawer-body>
				<!-- JS injects content per consumer. -->
			</div>
		</aside>
		<?php
	}
endif;
