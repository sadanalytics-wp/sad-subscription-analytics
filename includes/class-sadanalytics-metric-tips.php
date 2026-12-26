<?php
/**
 * Short metric tooltips — single source of truth for the hover "?" tips shown
 * next to dashboard, cohort, and report metric labels.
 *
 * These are 1-2 sentence plain-English explanations rendered straight into the
 * tooltip bubble by sadanalytics_metric_tip(), so no JS or JS-localized dictionary is
 * needed.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Metric_Tips
 *
 * @since 1.1.0
 */
class SadAnalytics_Metric_Tips {

	/**
	 * Per-request memoized dictionary.
	 *
	 * @since 1.1.0
	 * @var array<string,string>|null
	 */
	private static $cached = null;

	/**
	 * The short-tip dictionary: slug => one or two plain-English sentences.
	 *
	 * @since 1.1.0
	 * @return array<string,string>
	 */
	public static function all() {
		if ( null !== self::$cached ) {
			return self::$cached;
		}

		self::$cached = array(
			// Hero / stock band.
			'mrr'                 => __( 'Monthly recurring revenue: the predictable revenue your active subscriptions bill each month. One-off and lifetime payments are not included.', 'sad-subscription-analytics' ),
			'active-subscribers'  => __( 'Subscriptions that are currently active, trialing, or past due. Paused and cancelled subscriptions are excluded.', 'sad-subscription-analytics' ),
			'avg-ltv'             => __( 'Average lifetime value: the total revenue a typical customer brings in over their whole relationship with you.', 'sad-subscription-analytics' ),
			'customers'           => __( 'Everyone with a subscription or a payment on record, even if they cancelled or the payment failed.', 'sad-subscription-analytics' ),
			'at-risk-mrr'         => __( 'Monthly recurring revenue from subscriptions whose payment has failed and has not yet been recovered.', 'sad-subscription-analytics' ),

			// Retention strip / revenue retention.
			'retention-90'        => __( 'Of the customers who signed up, the share still subscribed 90 days later. Comes from the cohort engine, so the period control does not change it.', 'sad-subscription-analytics' ),
			'nrr-live'            => __( "Live net revenue retention: last month's revenue base re-measured today (renewals kept, churn removed, upgrades/downgrades applied), divided by that base's starting MRR. Excludes brand-new customers, so it isolates retention of existing revenue.", 'sad-subscription-analytics' ),
			'avg-tenure'          => __( 'The average number of months a customer stays subscribed before cancelling.', 'sad-subscription-analytics' ),

			// Flow band ("What changed").
			'cash-collected'      => __( 'The actual money received in this period (all successful charges minus refunds), including one-off and annual payments. This is cash in the door, not recurring run-rate.', 'sad-subscription-analytics' ),
			'new-customers'       => __( 'Customers who made their first payment in this period. If someone subscribed before your stored payments begin, they count on the day they subscribed instead.', 'sad-subscription-analytics' ),
			'cancellations'       => __( 'Subscriptions that cancelled in this period, split into voluntary (chose to leave) and involuntary (failed payment).', 'sad-subscription-analytics' ),
			'new-customers-mrr'   => __( 'The monthly recurring revenue added by new subscriptions that started in this period. It is a per-month figure and excludes one-off sales, so it is much smaller than new cash collected.', 'sad-subscription-analytics' ),

			// MRR movement.
			'mv-reactivation'     => __( 'Monthly recurring revenue from customers who had cancelled earlier and started a new subscription in this period.', 'sad-subscription-analytics' ),
			'mv-expansion'        => __( 'Extra monthly recurring revenue from existing customers upgrading or adding to their plan.', 'sad-subscription-analytics' ),
			'mv-contraction'      => __( 'Monthly recurring revenue lost when existing customers downgrade to a cheaper plan.', 'sad-subscription-analytics' ),
			'mv-churn'            => __( 'Monthly recurring revenue lost from subscriptions that cancelled in this period.', 'sad-subscription-analytics' ),
			'net-new-mrr'         => __( 'The net change in monthly recurring revenue: new + reactivation + expansion, minus contraction and churn.', 'sad-subscription-analytics' ),

			// Churn band.
			'voluntary-churn'     => __( 'The share of subscribers who actively chose to cancel during the period.', 'sad-subscription-analytics' ),
			'involuntary-churn'   => __( 'The share of subscribers lost to failed payments during the period.', 'sad-subscription-analytics' ),
			'mrr-churn'           => __( 'The share of monthly recurring revenue lost to cancellations during the period.', 'sad-subscription-analytics' ),

			// Upcoming band.
			'expected-renewal'    => __( 'Money expected from active subscriptions scheduled to renew in the selected window.', 'sad-subscription-analytics' ),
			'renewals-due'        => __( 'How many active subscriptions are scheduled to renew in the selected window.', 'sad-subscription-analytics' ),

			// Conversion band.
			'wp-signup-rate'      => __( 'Of the WordPress accounts in a trial role that signed up 30 to 90 days ago, the share that went on to make a successful payment.', 'sad-subscription-analytics' ),
			'trial-accounts'     => __( 'WordPress users in a trial role who signed up 30 to 90 days ago, whether or not they went on to pay.', 'sad-subscription-analytics' ),
			'converted-to-paid'   => __( 'Of those trial accounts, the ones that went on to make a successful payment.', 'sad-subscription-analytics' ),
			'provider-trial-rate' => __( 'The share of native payment-provider trials that converted into paying subscriptions.', 'sad-subscription-analytics' ),

			// Report summary cards.
			'churned-mrr'         => __( 'Monthly recurring revenue lost to cancellations over the selected range.', 'sad-subscription-analytics' ),
			'one-off-revenue'     => __( 'Cash from one-time and lifetime purchases, which add no recurring revenue.', 'sad-subscription-analytics' ),
			'ending-mrr'          => __( 'Total monthly recurring revenue at the end of the range.', 'sad-subscription-analytics' ),
			'recovery-rate'       => __( 'Of the invoices in the selected range that needed a retry, the share that were paid in the end.', 'sad-subscription-analytics' ),
			'recovered-revenue'   => __( 'Money collected on invoices in the selected range that failed at first and were paid later.', 'sad-subscription-analytics' ),
			'still-at-risk'       => __( 'Money from failed payments that is still unpaid and not yet recovered.', 'sad-subscription-analytics' ),
			'reactivations-count' => __( 'Customers who cancelled earlier and came back with a new subscription in the range.', 'sad-subscription-analytics' ),
			'reactivated-mrr'     => __( 'Monthly recurring revenue from customers who came back in the range. Counted separately from new MRR.', 'sad-subscription-analytics' ),
			'total-customers'     => __( 'Every customer matching your current filters, counted across all dates rather than the selected range.', 'sad-subscription-analytics' ),
			'new-in-range'        => __( 'Customers who made their first payment in the selected range. If someone subscribed before your stored payments begin, they count on the day they subscribed instead.', 'sad-subscription-analytics' ),
			'active-count'        => __( 'Customers whose current subscription is active, trialing or past due.', 'sad-subscription-analytics' ),
			'unmatched'           => __( 'Paying customers whose email does not match a WordPress user account.', 'sad-subscription-analytics' ),
			'gross-revenue'       => __( 'Total successful payment volume in the range, before refunds.', 'sad-subscription-analytics' ),
			'refunds'             => __( 'Money refunded to customers in the range.', 'sad-subscription-analytics' ),
			'net-revenue'         => __( 'Payment volume after subtracting refunds.', 'sad-subscription-analytics' ),
			'transaction-count'   => __( 'The number of payments in the range.', 'sad-subscription-analytics' ),
			'subs-active'         => __( 'Of the subscriptions that started in this range, how many are still active today (counting trialing and past due), not cancelled.', 'sad-subscription-analytics' ),
			'subs-started'        => __( 'Subscriptions that started in this range.', 'sad-subscription-analytics' ),
			'subs-cancelled'      => __( 'Of the subscriptions that started in this range, how many have since cancelled.', 'sad-subscription-analytics' ),
			'subs-mrr'            => __( 'Monthly recurring revenue from the subscriptions that started in this range and are still active. Not your total MRR.', 'sad-subscription-analytics' ),
			'conversions-range'   => __( 'Trial accounts that converted to paying customers inside the selected range.', 'sad-subscription-analytics' ),
			'conv-provider-rate'  => __( 'Of the native provider trials that ended in the selected range, the share that became paying customers.', 'sad-subscription-analytics' ),
			'conv-wp-rate'        => __( 'Of the trial-role WordPress signups in the selected range, the share that have converted so far. Recent ranges read low because new signups have not had time to convert.', 'sad-subscription-analytics' ),

			// Report column headers.
			'revenue-adjustments' => __( 'The part of the month\'s change in MRR that the other columns don\'t show. Usually it comes from subscriptions that were paused or resumed, from cancellations (Churn counts them on the day they were requested, while MRR keeps them until the paid period ends) and from trials that have not paid yet.', 'sad-subscription-analytics' ),
		);

		return self::$cached;
	}

	/**
	 * The tip text for a slug, or '' if unknown.
	 *
	 * @since 1.1.0
	 * @param string $slug Tip slug.
	 * @return string
	 */
	public static function text( $slug ) {
		$all = self::all();
		return isset( $all[ $slug ] ) ? $all[ $slug ] : '';
	}
}
