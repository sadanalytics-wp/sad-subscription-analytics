<?php
/**
 * Dashboard "Upcoming payments" panel BODY (Admin UI Redesign). The free core
 * renders the provider-agnostic renewals COUNT for a forward window (active
 * renewing subscriptions only) -- the §13 renewals gap hint. An add-on can add
 * metrics of its own beside it through the sadanalytics_dashboard_upcoming_metrics
 * action and widen the grid with the sadanalytics_dashboard_upcoming_columns filter;
 * SadAnalytics Pro adds its "Expected renewal cash" metric that way (1.3.0: the core no
 * longer holds that metric behind a check for the add-on). The payload the
 * action receives is the one cached SadAnalytics_Dashboard_Flow::upcoming() read, so an
 * add-on's metric adds no query. This is the AJAX-swapped fragment
 * (sadanalytics_get_upcoming); the panel shell + head (title, tag, forward range control,
 * View report link) live statically in dashboard-page.php so the range control
 * is never re-rendered by a swap.
 *
 * Expects in scope: $sadanalytics_upcoming ({ total_cents, count }), $sadanalytics_dash_currency.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_u   = isset( $sadanalytics_upcoming ) && is_array( $sadanalytics_upcoming ) ? $sadanalytics_upcoming : array();
$sadanalytics_ccy = isset( $sadanalytics_dash_currency ) ? (string) $sadanalytics_dash_currency : sadanalytics_get_majority_currency();
$sadanalytics_cnt = isset( $sadanalytics_u['count'] ) ? (int) $sadanalytics_u['count'] : 0;

/**
 * Filters how many columns the Upcoming payments metrics grid lays out: one
 * for the core's Renewals due, plus one per metric an add-on adds through
 * sadanalytics_dashboard_upcoming_metrics. Clamped to 1 to 4 (the sadanalytics-cols-N grid
 * classes in admin-dashboard.css go to 5; four metrics is this band's limit).
 *
 * @since 1.3.0
 * @param int $columns Column count. Default 1.
 */
$sadanalytics_upcoming_cols = min( 4, max( 1, (int) apply_filters( 'sadanalytics_dashboard_upcoming_columns', 1 ) ) );
?>
<div class="sadanalytics-band-body">
	<div class="sadanalytics-metrics <?php echo esc_attr( 'sadanalytics-cols-' . $sadanalytics_upcoming_cols ); ?>">
		<?php
		/**
		 * Fires inside the Upcoming payments metrics grid, before Renewals due,
		 * so an add-on can print metrics of its own (escaped by the add-on).
		 * SadAnalytics Pro prints its "Expected renewal cash" metric here.
		 *
		 * No $provider_id: the band combines every provider.
		 *
		 * @since 1.3.0
		 * @param array $payload {
		 *     @type array  $upcoming The band's cached SadAnalytics_Dashboard_Flow::upcoming()
		 *                            read: { total_cents, count }.
		 *     @type string $currency The Dashboard currency.
		 * }
		 */
		do_action(
			'sadanalytics_dashboard_upcoming_metrics',
			array(
				'upcoming' => $sadanalytics_u,
				'currency' => $sadanalytics_ccy,
			)
		);
		?>
		<div class="sadanalytics-metric">
			<div class="sadanalytics-metric-label"><?php esc_html_e( 'Renewals due', 'sad-subscription-analytics' ); ?><?php sadanalytics_metric_tip( 'renewals-due' ); ?></div>
			<div class="sadanalytics-metric-value"><?php echo esc_html( number_format_i18n( $sadanalytics_cnt ) ); ?></div>
			<div class="sadanalytics-metric-sub"><?php esc_html_e( 'Across the selected window.', 'sad-subscription-analytics' ); ?></div>
		</div>
	</div>
</div>
