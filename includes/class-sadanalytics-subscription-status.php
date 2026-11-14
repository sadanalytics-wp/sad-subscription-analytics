<?php
/**
 * Subscription status — 6 lifecycle states + synthetic Pending.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Subscription_Status
 *
 * Status constants matching `wp_sadanalytics_subscriptions.status` column values, plus
 * the synthetic PENDING status used by the Customers status filter whitelist.
 *
 * PENDING isn't stored in the DB — it's derived at query time from
 *   `cancel_at_period_end = 1 AND cancel_at >= NOW()`
 * Only the Customers report offers it as a box; see
 * SadAnalytics_Report_Subscriptions::status_options() for why Subscriptions does not.
 *
 * Phase-5 task 47 converted the internal call sites: 47 raw literals across
 * eight files now read these constants, and 7 more read SadAnalytics_Payment_Status's.
 * What remains a literal is deliberate and judged per site -- a third party's
 * vocabulary (PMPro's order and membership statuses, Stripe's single-L
 * `canceled`), frozen activator DDL and migrations, and several other
 * vocabularies that merely share a spelling with this one: the sync-job
 * statuses, the public hook names, the manual-cancel input reasons, the
 * event-type set, the provider-connection statuses, a risk-signal slug and a UI
 * dot state -- plus plain array keys.
 *
 * @since 1.0.0
 */
class SadAnalytics_Subscription_Status {

	const ACTIVE    = 'active';
	const TRIALING  = 'trialing';
	const PAST_DUE  = 'past_due';
	const PAUSED    = 'paused';
	const CANCELLED = 'cancelled';

	/**
	 * The SIXTH value in SadAnalytics' RECOGNISED `wp_sadanalytics_subscriptions.status`
	 * vocabulary: dunning has run out of retries. Together with PAST_DUE it is
	 * SadAnalytics_Metrics_Calculator::DUNNING_STATUSES, whose consumers are listed once
	 * on the `sadanalytics_register_providers` contract in SadAnalytics_Core -- not repeated here,
	 * because that list is already duplicated in two places and they have drifted.
	 *
	 * "Recognised", not "the values the column can hold": the column is
	 * VARCHAR(20) with no constraint, and an unrecognised provider status is
	 * stored VERBATIM.
	 *
	 * ⚠ DELIBERATELY ABSENT FROM all_statuses(), which is a FILTER whitelist and
	 * not the column's vocabulary. That array feeds SadAnalytics_Report::status_options(),
	 * which renders the status filter chips, and resolve(), which validates each
	 * ?status= slug of the customer filter. Adding UNPAID there would give the
	 * Customers filter an Unpaid box, which
	 * Test_Report_Status_List::test_unpaid_is_its_own_box_on_subscriptions_only
	 * guards against.
	 *
	 * ⚠ "Absent from all_statuses()" does NOT mean "never rendered", and UNPAID
	 * itself is the case in point: SadAnalytics_Report_Subscriptions::status_options()
	 * adds it as a box of its own. CURRENT, the other status constant that
	 * is_valid() rejects, has not been a status option since 1.2.38; it survives
	 * as the Subscriptions report's default and the dashboard drill-down alias.
	 * A declared constant that is_valid() rejects is this class's house style,
	 * not an incoherence.
	 *
	 * Declared by phase-5 task 47. Before it, DUNNING_STATUSES matched this value
	 * as a raw literal while every other status it names was a constant, so the
	 * class under-declared its own vocabulary against the `sadanalytics_register_providers`
	 * contract in SadAnalytics_Core, which names all six.
	 *
	 * @since 1.2.33
	 */
	const UNPAID = 'unpaid';

	/**
	 * Synthetic status sentinel for the Subscriptions report: the "current"
	 * subscriber population (active + trialing + past_due). Resolved to an IN-list
	 * in the report WHERE builder; never stored in the DB column.
	 *
	 * @since 1.2.1
	 */
	const CURRENT = 'current';

	/**
	 * Stored cancellation_reason codes. PAYMENT_FAILED / PAYMENT_DISPUTED are the
	 * involuntary-churn set recognised by SadAnalytics_Metrics_Calculator::involuntary_cancellation_sql();
	 * VOLUNTARY is the default reason for a user-initiated cancellation. Single
	 * source so the manual writer and the churn classifier cannot drift.
	 *
	 * @since 1.1.0
	 */
	const REASON_PAYMENT_FAILED   = 'payment_failed';
	const REASON_PAYMENT_DISPUTED = 'payment_disputed';
	const REASON_VOLUNTARY        = 'voluntary';

	/**
	 * Detected-subscription lapse: payments stopped past the grace window. Inferred,
	 * not a real cancellation signal — classified as VOLUNTARY (not in the
	 * involuntary set), labelled distinctly so inferred lapses are identifiable.
	 *
	 * @since 1.1.0
	 */
	const REASON_LAPSED           = 'lapsed';

	/**
	 * Synthetic status — represents `cancel_at_period_end = 1 AND cancel_at >= NOW()`.
	 *
	 * The customer filter's query layer (SadAnalytics_CSV_Export::build_customers_where())
	 * translates this slug to its own pending-cancellation clause, which reads
	 * the customer's latest subscription and excludes one already cancelled;
	 * see that method. The slug never appears in the underlying DB column.
	 *
	 * @since 1.0.0
	 */
	const PENDING = 'pending';

	/**
	 * URL query parameter that carries the active status filter.
	 *
	 * @since 1.0.0
	 */
	const URL_PARAM = 'status';

	/**
	 * All recognized status slugs (including synthetic PENDING).
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function all_statuses() {
		return array(
			self::ACTIVE,
			self::TRIALING,
			self::PAST_DUE,
			self::PAUSED,
			self::CANCELLED,
			self::PENDING,
		);
	}

	/**
	 * Pure: is this a recognized status slug (DB or synthetic)?
	 *
	 * @since 1.0.0
	 * @param string $status Status slug.
	 * @return bool
	 */
	public static function is_valid( $status ) {
		return in_array( (string) $status, self::all_statuses(), true );
	}

	/**
	 * Resolve a URL-supplied status value against the whitelist.
	 *
	 * Empty / unknown values resolve to empty string (meaning "no filter").
	 *
	 * @since 1.0.0
	 * @param string|null $url_value Raw value from $_GET.
	 * @param string      $default   Fallback when input is missing or unknown.
	 * @return string Validated status slug, or $default.
	 */
	public static function resolve( $url_value, $default = '' ) {
		$slug = is_string( $url_value ) ? strtolower( trim( $url_value ) ) : '';
		return self::is_valid( $slug ) ? $slug : (string) $default;
	}

	/**
	 * Display label for a status slug.
	 *
	 * @since 1.0.0
	 * @param string $status Status slug.
	 * @return string Translated label.
	 */
	public static function label_for( $status ) {
		switch ( $status ) {
			case self::ACTIVE:
				return __( 'Active', 'sad-subscription-analytics' );
			case self::TRIALING:
				return __( 'Trialing', 'sad-subscription-analytics' );
			case self::PAST_DUE:
				return __( 'Past due', 'sad-subscription-analytics' );
			case self::PAUSED:
				return __( 'Paused', 'sad-subscription-analytics' );
			case self::CANCELLED:
				return __( 'Cancelled', 'sad-subscription-analytics' );
			case self::PENDING:
				return __( 'Pending cancellation', 'sad-subscription-analytics' );
			default:
				return '';
		}
	}
}
