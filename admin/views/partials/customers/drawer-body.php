<?php
/**
 * Customer drawer wp.template — populated by SadAnalytics.CustomerDrawer.open()
 * with the response from sadanalytics_get_customer_detail.
 *
 * Every DB-derived string flows through `<%- value %>` (escape-on-print)
 * so a customer email containing `<script>...</script>` renders as literal
 * text, never executes. URL fields go through `<%- url %>` in href attrs;
 * the server builds them and passes them through esc_url_raw()
 * (SadAnalytics_Ajax_Handler::add_customer_urls()), which refuses unsafe schemes.
 *
 * Sections (top → bottom):
 *   1. Header (avatar + name + email + provider + WP match status + referral
 *      source — an editable <select> for a manage-tier user, read-only text
 *      otherwise; a value the admin has since removed from the managed list
 *      still displays, appended as an extra selected option, so it is never
 *      silently hidden or overwritten by accident)
 *   2. Lifetime value (LTV stat)
 *   2a. Insights — tenure, reactivation history, risk signals (1.2.30).
 *       Omitted entirely when there is nothing to show (no tenure AND no
 *       reactivations AND no signals); each of the three pieces inside it is
 *       ALSO independently hidden when empty — no "no reactivations"
 *       placeholder, no empty signal row.
 *   3. Active subscriptions
 *   4. Cancellation reasons (rollup)
 *   5. Last 20 payments
 *   6. Detection context (only when has_detected = true)
 *   7. Footer links (Edit WP user + Open in provider dashboard)
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable Generic.PHP.DisallowAlternativePHPTags.MaybeASPOpenTagFound -- the template below uses Underscore template tags inside a text/html script block; PHP never parses them.
?>
<script type="text/html" id="tmpl-sadanalytics-customer-drawer">
	<div class="sadanalytics-drawer-section sadanalytics-drawer-header-section">
		<div class="sadanalytics-drawer-avatar" aria-hidden="true">
			<%- ( data.customer.email || '?' ).charAt(0).toUpperCase() %>
		</div>
		<div class="sadanalytics-drawer-identity">
			<# if ( data.customer.name ) { #>
				<div class="sadanalytics-drawer-name"><%- data.customer.name %></div>
			<# } #>
			<div class="sadanalytics-drawer-email"><%- data.customer.email %></div>
			<div class="sadanalytics-drawer-provider-row">
				<# if ( data.customer.provider_type ) { #>
					<span class="sadanalytics-provider-mark sadanalytics-pv-<%- data.customer.provider_type %>" title="<%- data.customer.provider_type %>">
						<%- data.customer.provider_type.charAt(0).toUpperCase() %>
					</span>
				<# } #>
				<# if ( data.customer.wp_display_name ) { #>
					<span class="sadanalytics-drawer-wp-match">
						<?php esc_html_e( 'Linked to', 'sad-subscription-analytics' ); ?>
						<strong><%- data.customer.wp_display_name %></strong>
					</span>
				<# } else { #>
					<span class="sadanalytics-drawer-wp-unmatched">
						<em><?php esc_html_e( 'Not linked to a WordPress account', 'sad-subscription-analytics' ); ?></em>
					</span>
				<# } #>
			</div>
			<div class="sadanalytics-drawer-referral-row">
				<span class="sadanalytics-drawer-referral-label">
					<?php esc_html_e( 'Referral source', 'sad-subscription-analytics' ); ?>
				</span>
				<# if ( window.sadanalyticsCustomerDrawer && window.sadanalyticsCustomerDrawer.canManage ) { #>
					<# var referralSources = ( window.sadanalyticsCustomerDrawer && window.sadanalyticsCustomerDrawer.referralSources ) || []; #>
					<# var currentReferral = data.customer.referral_source || ''; #>
					<# var referralKnown   = ( '' === currentReferral ) || ( -1 !== _.indexOf( referralSources, currentReferral ) ); #>
					<select class="sadanalytics-drawer-referral-select" data-sadanalytics-referral-select data-sadanalytics-referral-customer="<%- data.customer.id %>">
						<option value=""<# if ( '' === currentReferral ) { #> selected<# } #>>
							<?php esc_html_e( '(none)', 'sad-subscription-analytics' ); ?>
						</option>
						<# _.each( referralSources, function ( source ) { #>
							<option value="<%- source %>"<# if ( source === currentReferral ) { #> selected<# } #>><%- source %></option>
						<# } ); #>
						<# if ( ! referralKnown ) { #>
							<option value="<%- currentReferral %>" selected><%- currentReferral %></option>
						<# } #>
					</select>
				<# } else { #>
					<span class="sadanalytics-drawer-referral-value">
						<# if ( data.customer.referral_source ) { #>
							<%- data.customer.referral_source %>
						<# } else { #>
							&mdash;
						<# } #>
					</span>
				<# } #>
			</div>
		</div>
	</div>

	<div class="sadanalytics-drawer-section sadanalytics-drawer-ltv-section">
		<div class="sadanalytics-drawer-ltv-label"><?php esc_html_e( 'Lifetime value', 'sad-subscription-analytics' ); ?></div>
		<div class="sadanalytics-drawer-ltv-value"><%- data.customer.ltv_display %></div>
		<div class="sadanalytics-drawer-ltv-sub">
			<?php esc_html_e( 'Total successful payments minus refunds, all time.', 'sad-subscription-analytics' ); ?>
		</div>
	</div>

	<#
		var sadanalyticsInsights   = data.insights || {};
		var sadanalyticsReactList  = sadanalyticsInsights.reactivations || [];
		var sadanalyticsSignalList = sadanalyticsInsights.signals || [];
	#>
	<# if ( sadanalyticsInsights.tenure_label || sadanalyticsReactList.length > 0 || sadanalyticsSignalList.length > 0 ) { #>
		<div class="sadanalytics-drawer-section sadanalytics-drawer-insights-section">
			<# if ( sadanalyticsInsights.tenure_label ) { #>
				<div class="sadanalytics-drawer-tenure">
					<?php esc_html_e( 'Member for', 'sad-subscription-analytics' ); ?>
					<%- sadanalyticsInsights.tenure_label %>
				</div>
			<# } #>
			<# if ( sadanalyticsReactList.length > 0 ) { #>
				<h4 class="sadanalytics-drawer-insights-subtitle">
					<?php esc_html_e( 'Came back', 'sad-subscription-analytics' ); ?>
				</h4>
				<ul class="sadanalytics-drawer-reactivation-list">
					<# _.each( sadanalyticsReactList, function ( r ) { #>
						<li>
							<?php
							// PHP-rendered template, so the translated sprintf-style format
							// string is emitted as a JS literal here; the substitution stays
							// template-side (String.replace) since the values are only known
							// once the drawer data has loaded.
							?>
							<%- '<?php echo esc_js( /* translators: %1$s: date the customer left, %2$s: date they returned. */ __( 'Left %1$s · returned %2$s', 'sad-subscription-analytics' ) ); ?>'.replace( '%1$s', r.left ).replace( '%2$s', r.returned ) %>
						</li>
					<# } ); #>
				</ul>
			<# } #>
			<# if ( sadanalyticsSignalList.length > 0 ) { #>
				<ul class="sadanalytics-drawer-signal-list">
					<# _.each( sadanalyticsSignalList, function ( s ) { #>
						<li class="sadanalytics-drawer-signal sadanalytics-is-warn">
							<# if ( '<?php echo esc_js( SadAnalytics_Customer_Insights::SIGNAL_PAST_DUE ); ?>' === s.type ) { #>
								<?php esc_html_e( 'Past due now', 'sad-subscription-analytics' ); ?>
							<# } else if ( '<?php echo esc_js( SadAnalytics_Customer_Insights::SIGNAL_CANCEL_SCHEDULED ); ?>' === s.type ) { #>
								<?php /* translators: %1$s: the scheduled cancellation date. */ ?>
								<%- '<?php echo esc_js( __( 'Cancels on %1$s', 'sad-subscription-analytics' ) ); ?>'.replace( '%1$s', s.date ) %>
							<# } else if ( '<?php echo esc_js( SadAnalytics_Customer_Insights::SIGNAL_FAILED_PAYMENTS ); ?>' === s.type ) { #>
								<?php
								// The count is only known client-side (s.count, from the
								// loaded drawer payload), so PHP cannot pick the plural form
								// with _n() at render time. Both grammatical forms are
								// resolved (translated) here in PHP -- same as every other
								// string in this file -- and the template picks between the
								// two literals with a plain count check once the count is
								// known. This is not a full CLDR plural-category selector
								// (that would need a JS-side plural runtime this plugin does
								// not have -- see Task 19 for the broader JS i18n work).
								//
								// The check below compares against s.count_raw, NOT s.count.
								// s.count is a number_format_i18n() DISPLAY STRING (e.g.
								// "1,234", for the %1$s substitution below) -- comparing it
								// with `1 === s.count` can never match, since a number is
								// never strictly equal to a string, so the singular branch
								// was unreachable for every count, including 1 (fix round 1,
								// task 35). s.count_raw is the untouched int the AJAX handler
								// sends alongside it specifically so this check has a value
								// it can trust.
								?>
								<# if ( 1 === s.count_raw ) { #>
									<?php /* translators: %1$s: number of failed payments in the last 90 days (this branch is always exactly 1). */ ?>
									<%- '<?php echo esc_js( __( '%1$s failed payment in 90 days', 'sad-subscription-analytics' ) ); ?>'.replace( '%1$s', s.count ) %>
								<# } else { #>
									<?php /* translators: %1$s: number of failed payments in the last 90 days. */ ?>
									<%- '<?php echo esc_js( __( '%1$s failed payments in 90 days', 'sad-subscription-analytics' ) ); ?>'.replace( '%1$s', s.count ) %>
								<# } #>
							<# } #>
						</li>
					<# } ); #>
				</ul>
			<# } #>
		</div>
	<# } #>

	<# if ( data.active_subs && data.active_subs.length > 0 ) { #>
		<div class="sadanalytics-drawer-section">
			<h3 class="sadanalytics-drawer-section-title"><?php esc_html_e( 'Active subscriptions', 'sad-subscription-analytics' ); ?></h3>
			<# var sourceConstants = window.sadanalyticsSubscriptionSource || null; #>
			<ul class="sadanalytics-drawer-sub-list">
				<# _.each( data.active_subs, function ( sub ) { #>
					<li class="sadanalytics-drawer-sub-item">
						<div class="sadanalytics-drawer-sub-plan"><%- sub.plan_name || '<?php echo esc_js( __( '(unnamed plan)', 'sad-subscription-analytics' ) ); ?>' %></div>
						<div class="sadanalytics-drawer-sub-meta">
							<span class="sadanalytics-status-pill sadanalytics-st-<%- (sub.status || '').replace(/_/g, '-') %>">
								<span class="sadanalytics-status-pill-dot" aria-hidden="true"></span>
								<span class="sadanalytics-status-pill-text"><%- sub.status_label %></span>
							</span>
							<span class="sadanalytics-drawer-sub-amount"><%- sub.monthly_amount_display %>/mo</span>
							<# if ( sub.is_detected ) { #>
								<span class="sadanalytics-detected-badge"><?php esc_html_e( 'Detected', 'sad-subscription-analytics' ); ?></span>
							<# } #>
						</div>
						<# if ( sourceConstants && sub.source === sourceConstants.DETECTED ) { #>
							<div class="sadanalytics-detection-context" data-sub-id="<%- sub.id %>">
								<div class="sadanalytics-detection-meta">
									<%- sub.amount_display %> &middot; <%- sub.interval_label %>
								</div>
								<# if ( sub.started_at ) { #>
									<div class="sadanalytics-detection-dates">
										<%- sub.started_at.substring( 0, 10 ) %>
										<# if ( sub.cancel_at ) { #>
											&ndash; <%- sub.cancel_at.substring( 0, 10 ) %>
										<# } #>
									</div>
								<# } #>
								<div class="sadanalytics-detection-actions">
									<button type="button" class="sadanalytics-btn js-sadanalytics-confirm-detected" data-sub-id="<%- sub.id %>">
										<?php esc_html_e( 'Confirm as subscription', 'sad-subscription-analytics' ); ?>
									</button>
									<button type="button" class="sadanalytics-btn sadanalytics-btn--ghost js-sadanalytics-mark-one-time" data-sub-id="<%- sub.id %>">
										<?php esc_html_e( 'Mark as one-time', 'sad-subscription-analytics' ); ?>
									</button>
								</div>
							</div>
						<# } #>
					</li>
				<# } ); #>
			</ul>
		</div>
	<# } #>

	<# if ( data.cancel_reasons && data.cancel_reasons.length > 0 ) { #>
		<div class="sadanalytics-drawer-section">
			<h3 class="sadanalytics-drawer-section-title"><?php esc_html_e( 'Cancellation reasons', 'sad-subscription-analytics' ); ?></h3>
			<ul class="sadanalytics-drawer-cancel-reasons">
				<# _.each( data.cancel_reasons, function ( r ) { #>
					<li>
						<span class="sadanalytics-drawer-cancel-reason-label"><%- r.reason %></span>
						<span class="sadanalytics-drawer-cancel-reason-count"><%- r.count %></span>
					</li>
				<# } ); #>
			</ul>
		</div>
	<# } #>

	<# if ( data.payments && data.payments.length > 0 ) { #>
		<div class="sadanalytics-drawer-section">
			<h3 class="sadanalytics-drawer-section-title"><?php esc_html_e( 'Last 20 payments', 'sad-subscription-analytics' ); ?></h3>
			<table class="sadanalytics-drawer-payments-table">
				<tbody>
					<# _.each( data.payments, function ( p ) { #>
						<tr>
							<td class="sadanalytics-drawer-payment-date">
								<%- ( new Date( p.payment_date.replace(' ', 'T') + 'Z' ) ).toLocaleDateString( undefined, { month: 'short', day: 'numeric', year: 'numeric' } ) %>
							</td>
							<td>
								<span class="sadanalytics-drawer-payment-type <# if ( p.is_subscription_payment ) { #>sadanalytics-is-recurring<# } else { #>sadanalytics-is-one-off<# } #>">
									<%- p.type_label %>
								</span>
							</td>
							<td class="sadanalytics-drawer-payment-amount <# if ( p.amount_cents < 0 ) { #>sadanalytics-amount-negative<# } #>">
								<%- p.amount_display %>
							</td>
							<td class="sadanalytics-drawer-payment-status">
								<span class="sadanalytics-status-badge sadanalytics-st-<%- (p.status || '').replace(/_/g, '-') %>"><%- p.status_label %></span>
							</td>
						</tr>
					<# } ); #>
				</tbody>
			</table>
		</div>
	<# } #>

	<# if ( data.has_detected ) { #>
		<div class="sadanalytics-drawer-section sadanalytics-drawer-detection-notice">
			<p class="sadanalytics-drawer-detection-hint">
				<?php esc_html_e( 'One or more subscriptions above were detected from recurring payment patterns. Use Confirm or Mark as one-time to review each one.', 'sad-subscription-analytics' ); ?>
			</p>
		</div>
	<# } #>

	<div class="sadanalytics-drawer-section sadanalytics-drawer-footer-section">
		<# if ( data.customer.wp_edit_url ) { #>
			<a class="sadanalytics-drawer-footer-link" href="<%- data.customer.wp_edit_url %>" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'Edit WP account', 'sad-subscription-analytics' ); ?> &#8599;
			</a>
		<# } #>
		<# if ( data.customer.provider_customer_url ) { #>
			<a class="sadanalytics-drawer-footer-link" href="<%- data.customer.provider_customer_url %>" target="_blank" rel="noopener noreferrer">
				<?php
				// The provider name is a client-side template token, so it must stay
				// a literal <%- %> placeholder. Wrapping it in esc_html()/sprintf()
				// would escape the `<` to &lt; at PHP render time and break the
				// underscore escape delimiter, so keep the label static + the token raw.
				echo esc_html__( 'Open in', 'sad-subscription-analytics' );
				?> <%- data.customer.provider_type %> &#8599;
			</a>
		<# } #>
	</div>
</script>
