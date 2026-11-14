<?php
/**
 * Pure customer-drawer insight helpers: tenure, reactivation history, and
 * churn-risk signals. All-static and side-effect free (no WordPress
 * functions, no $wpdb) so the logic is directly unit-testable — the AJAX
 * endpoint (SadAnalytics_Ajax_Handler::handle_get_customer_detail()) does the DB work
 * and server-side date formatting; this class only reasons over the
 * already-fetched subscription rows it is handed.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.2.30
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Customer_Insights
 *
 * @since 1.2.30
 */
class SadAnalytics_Customer_Insights {

	/**
	 * Seconds in a day. A literal (not the WP DAY_IN_SECONDS constant) so this
	 * class has zero WordPress dependency and stays trivially unit-testable.
	 *
	 * @since 1.2.30
	 * @var int
	 */
	const DAY_SECONDS = 86400;

	/**
	 * Risk-signal type slugs. The PHP↔template contract: risk_signals() emits
	 * them and the drawer template (drawer-body.php, PHP-rendered) matches on
	 * them — constants so neither side can drift on a raw literal.
	 *
	 * @since 1.2.30
	 */
	const SIGNAL_PAST_DUE         = 'past_due';
	const SIGNAL_CANCEL_SCHEDULED = 'cancel_scheduled';
	const SIGNAL_FAILED_PAYMENTS  = 'failed_payments';

	/**
	 * Whole days between the customer's earliest subscription start and $now.
	 * "How long have they been a member" — spans every subscription regardless
	 * of status, so a cancel-and-return customer's tenure counts from their
	 * very first start, not their most recent one.
	 *
	 * @since 1.2.30
	 * @param array<int,array<string,mixed>> $subs Subscription rows; each needs a
	 *                                              'started_at' key ('Y-m-d H:i:s'|null|'').
	 * @param string                          $now  Current time 'Y-m-d H:i:s' (UTC).
	 * @return int|null Whole days, or null when no row has a usable started_at.
	 */
	public static function tenure_days( array $subs, $now ) {
		$earliest_ts = null;
		foreach ( $subs as $sub ) {
			$started = isset( $sub['started_at'] ) ? $sub['started_at'] : null;
			if ( empty( $started ) ) {
				continue;
			}
			$ts = strtotime( $started . ' UTC' );
			if ( false === $ts ) {
				continue;
			}
			if ( null === $earliest_ts || $ts < $earliest_ts ) {
				$earliest_ts = $ts;
			}
		}
		if ( null === $earliest_ts ) {
			return null;
		}
		$now_ts = strtotime( $now . ' UTC' );
		if ( false === $now_ts ) {
			return null;
		}
		return (int) floor( ( $now_ts - $earliest_ts ) / self::DAY_SECONDS );
	}

	/**
	 * Comeback history: one entry per subscription that counts as a
	 * reactivation (a fresh start after the customer had fully lapsed).
	 *
	 * The per-pair "does this start count as a comeback" decision requires
	 * BOTH halves of the production rule, and each half is pinned to its own
	 * production twin so this drawer list can never disagree with the Revenue
	 * movement report (Q1) or {@see SadAnalytics_Report_Reactivation}, which gate on
	 * exactly these same two conditions ANDed together
	 * (`includes/class-sadanalytics-report-reactivation.php`, `from_sql()`):
	 *
	 *  1. A prior cancellation strictly before this start — delegated ENTIRELY
	 *     to the existing pure oracle {@see SadAnalytics_Report_Revenue::is_reactivation()}
	 *     (includes/class-sadanalytics-report-revenue.php), the deliberately-kept
	 *     unit-test twin of the `</NULL` comparison.
	 *  2. NO other subscription still active at this start — this method's
	 *     `has_overlap()` helper is the PHP twin of the SQL fragment
	 *     {@see SadAnalytics_Report_Revenue::has_active_overlap_sql()}, mirrored
	 *     condition-for-condition: another row `O` overlaps candidate `C` when
	 *     `O.started_at <= C.started_at AND ( O.cancelled_at IS NULL OR O.cancelled_at > C.started_at )`.
	 *
	 * A candidate is a reactivation only when (1) is true AND (2) is false —
	 * a still-active (never-cancelled) OR not-yet-cancelled-by-then OTHER
	 * subscription that started at or before the candidate means the customer
	 * never actually fully lapsed, even if some earlier, unrelated subscription
	 * of theirs did.
	 *
	 * Algorithm: sort the rows by `started_at` ascending, then walk them in
	 * order, tracking TWO running values.
	 *
	 *  - The GATE fed to the oracle is the running MIN of prior cancellations,
	 *    which is byte-for-byte the SQL's `prior.min_cancel < s.started_at`.
	 *    It was a running MAX until 1.2.31, which is strictly stronger
	 *    (min <= max), so the drawer silently omitted comebacks both reports
	 *    counted whenever another subscription cancelled at EXACTLY the
	 *    candidate's start -- a same-second cancel-and-restart, which
	 *    plan-switch flows produce routinely.
	 *  - The DISPLAYED departure date stays the running MAX, i.e. the most
	 *    recent prior cancellation. In the divergent case the caption reads
	 *    "Left 5 Jun, returned 5 Jun", which looks odd but is literally true;
	 *    showing the older gate-satisfying cancellation instead would read more
	 *    cleanly while hiding a period the customer was actually subscribed.
	 *
	 * The overlap check, unlike either running value, scans the FULL row set
	 * (matching the SQL's unrestricted `customer_id` scan). A row starting
	 * after the candidate cannot cancel before it in well-formed data, so the
	 * running window and the SQL agree without a full rescan for the gate.
	 *
	 * @since 1.2.30
	 * @param array<int,array<string,mixed>> $subs Subscription rows; each needs
	 *                                              'started_at' and 'cancelled_at'
	 *                                              (either may be null/empty).
	 * @return array<int,array{left:string,returned:string}> Oldest-to-newest by 'returned'.
	 */
	public static function reactivation_gaps( array $subs ) {
		$dated = array();
		foreach ( $subs as $sub ) {
			$started = isset( $sub['started_at'] ) ? $sub['started_at'] : null;
			if ( empty( $started ) ) {
				continue;
			}
			$dated[] = array(
				'started_at'   => (string) $started,
				'cancelled_at' => empty( $sub['cancelled_at'] ) ? null : (string) $sub['cancelled_at'],
			);
		}

		usort(
			$dated,
			function ( $a, $b ) {
				$a_ts = strtotime( $a['started_at'] . ' UTC' );
				$b_ts = strtotime( $b['started_at'] . ' UTC' );
				if ( $a_ts === $b_ts ) {
					return 0;
				}
				return ( $a_ts < $b_ts ) ? -1 : 1;
			}
		);

		$gaps            = array();
		$prior_cancelled = null; // Running MAX: the most recent prior cancellation, DISPLAYED as the departure date.
		$earliest_cancel = null; // Running MIN: the GATE, byte-for-byte the SQL's prior.min_cancel.
		foreach ( $dated as $index => $sub ) {
			if ( SadAnalytics_Report_Revenue::is_reactivation( $sub['started_at'], $earliest_cancel )
				&& ! self::has_overlap( $dated, $index, $sub['started_at'] )
			) {
				$gaps[] = array(
					'left'     => $prior_cancelled,
					'returned' => $sub['started_at'],
				);
			}
			if ( null !== $sub['cancelled_at'] ) {
				$cancel_ts = strtotime( $sub['cancelled_at'] . ' UTC' );
				if ( null === $prior_cancelled || $cancel_ts > strtotime( $prior_cancelled . ' UTC' ) ) {
					$prior_cancelled = $sub['cancelled_at'];
				}
				if ( null === $earliest_cancel || $cancel_ts < strtotime( $earliest_cancel . ' UTC' ) ) {
					$earliest_cancel = $sub['cancelled_at'];
				}
			}
		}
		return $gaps;
	}

	/**
	 * PHP twin of {@see SadAnalytics_Report_Revenue::has_active_overlap_sql()}, mirrored
	 * condition-for-condition: does any OTHER row in $dated overlap $started_at
	 * (started at or before it, and either never cancelled or cancelled after
	 * it)? Scoped to a single customer's rows already (the caller never mixes
	 * customers), so "another row" is identity by array index rather than the
	 * SQL's `o.id <> outer.id`.
	 *
	 * @since 1.2.30
	 * @param array<int,array{started_at:string,cancelled_at:?string}> $dated       All of the customer's dated rows.
	 * @param int                                                       $index       Index of the candidate row within $dated (excluded from the scan).
	 * @param string                                                    $started_at Candidate row's started_at.
	 * @return bool
	 */
	private static function has_overlap( array $dated, $index, $started_at ) {
		$candidate_ts = strtotime( $started_at . ' UTC' );
		foreach ( $dated as $i => $other ) {
			if ( $i === $index ) {
				continue;
			}
			$other_started_ts = strtotime( $other['started_at'] . ' UTC' );
			if ( $other_started_ts > $candidate_ts ) {
				continue;
			}
			if ( null === $other['cancelled_at'] || strtotime( $other['cancelled_at'] . ' UTC' ) > $candidate_ts ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Concrete churn-risk SIGNALS only (no predictive score — deliberately
	 * deferred to a later version): a currently past-due subscription, a
	 * subscription scheduled to cancel at period end, and/or recent failed
	 * payments. Order is stable: past_due, then cancel_scheduled, then
	 * failed_payments.
	 *
	 * @since 1.2.30
	 * @since 1.2.31 Added the required $now parameter; a cancel_scheduled signal
	 *               now requires a FUTURE cancel_at on a non-cancelled row.
	 * @param array<int,array<string,mixed>> $subs       Subscription rows; each needs
	 *                                                    'status', 'cancel_at_period_end',
	 *                                                    and 'cancel_at'.
	 * @param int                             $failed_90d Count of failed payments in the
	 *                                                     trailing 90 days (caller-computed).
	 * @param string                          $now        Current time 'Y-m-d H:i:s' (UTC).
	 * @return array<int,array{type:string,date:?string,count:?int}>
	 */
	public static function risk_signals( array $subs, $failed_90d, $now ) {
		$signals      = array();
		$has_past_due = false;
		$cancel_at    = null;
		$now_ts       = strtotime( (string) $now . ' UTC' );

		foreach ( $subs as $sub ) {
			$status = isset( $sub['status'] ) ? (string) $sub['status'] : '';
			if ( SadAnalytics_Subscription_Status::PAST_DUE === $status ) {
				$has_past_due = true;
			}
			if ( empty( $sub['cancel_at_period_end'] ) || empty( $sub['cancel_at'] ) ) {
				continue;
			}
			// A row that already finished cancelling keeps both fields at the
			// provider, so an unguarded read shows a churned customer a
			// permanent past-dated "risk". The PENDING status filter in
			// SadAnalytics_CSV_Export::build_customers_where() guards the same future-date
			// condition (cancel_at >= UTC_TIMESTAMP()) AND carries the identical
			// status exclusion (since 1.2.31), so an early-cancelled row with a
			// stale future cancel_at is excluded from both this signal and the
			// Pending filter that backs the Customers list, CSV and summary cards.
			if ( SadAnalytics_Subscription_Status::CANCELLED === $status ) {
				continue;
			}
			$candidate_ts = strtotime( (string) $sub['cancel_at'] . ' UTC' );
			if ( false === $candidate_ts || false === $now_ts || $candidate_ts < $now_ts ) {
				continue;
			}
			$candidate = (string) $sub['cancel_at'];
			// Earliest wins: the soonest departure is the one at risk.
			if ( null === $cancel_at || $candidate_ts < strtotime( $cancel_at . ' UTC' ) ) {
				$cancel_at = $candidate;
			}
		}

		if ( $has_past_due ) {
			$signals[] = array(
				'type'  => self::SIGNAL_PAST_DUE,
				'date'  => null,
				'count' => null,
			);
		}
		if ( null !== $cancel_at ) {
			$signals[] = array(
				'type'  => self::SIGNAL_CANCEL_SCHEDULED,
				'date'  => $cancel_at,
				'count' => null,
			);
		}
		if ( (int) $failed_90d >= 1 ) {
			$signals[] = array(
				'type'  => self::SIGNAL_FAILED_PAYMENTS,
				'date'  => null,
				'count' => (int) $failed_90d,
			);
		}

		return $signals;
	}
}
