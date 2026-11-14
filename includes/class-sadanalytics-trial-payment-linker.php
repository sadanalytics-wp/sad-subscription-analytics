<?php
/**
 * Trial payment linkage (temporal fallback): a post-sync stage that repairs the
 * subscription_id on a paid-trialing subscription's prepaid charge when the
 * provider recorded it as a standalone charge with no invoice -> subscription
 * link (e.g. a PMPro/MemberPress "Classic"-style prepaid trial). Once linked,
 * the existing revenue-consistency engine (mrr_contributing_sql()/
 * paid_covering(), LTV, cohorts, NRR) picks the charge up unchanged — no metric
 * definition changes are needed.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.2.27
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL here interpolates only table names (SadAnalytics_DB_Helper::table() and core tables, from $wpdb->prefix) and fixed fragments built from class constants; every value is a $wpdb->prepare() placeholder.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Trial_Payment_Linker
 *
 * @since 1.2.27
 */
class SadAnalytics_Trial_Payment_Linker {

	/**
	 * Default +/- window (days) around a trialing subscription's anchor within
	 * which a same-customer unlinked charge is considered a candidate match.
	 * Filterable via sadanalytics_trial_link_window_days.
	 *
	 * @since 1.2.27
	 */
	const DEFAULT_WINDOW_DAYS = 3;

	/**
	 * Trialing subscriptions examined per resumable slice of link_batch().
	 * Filterable via sadanalytics_link_batch.
	 *
	 * @since 1.2.31
	 */
	const LINK_BATCH = 200;

	/**
	 * Payment link writes flushed per CASE-WHEN UPDATE statement, mirroring
	 * SadAnalytics_Pattern_Detector::CASE_WHEN_BATCH_SIZE so a slice larger than the
	 * filtered sadanalytics_link_batch default still bounds a single statement's size.
	 *
	 * @since 1.2.31
	 */
	const LINK_WRITE_BATCH = 500;

	/**
	 * Pure greedy nearest-candidate 1:1 matcher.
	 *
	 * For each trialing subscription (processed in the given array order —
	 * callers pass ascending subscription id for determinism), among
	 * same-customer candidates within [anchor_ts - window, anchor_ts + window]
	 * not already claimed by an earlier subscription in this call, picks the one
	 * NEAREST the anchor and marks it used. A candidate can be assigned to at
	 * most one subscription; a subscription with no in-window candidate gets
	 * nothing. This is a greedy-by-processing-order match, not a globally
	 * optimal assignment — an earlier subscription can claim a candidate that
	 * would have been a better match for a later one. Amount-agnostic by design
	 * (immune to tax/discount/setup-fee differences between the subscription's
	 * monthly_amount and the actual charge).
	 *
	 * @since 1.2.27
	 * @param array<int,array{id:int,customer_id:int,anchor_ts:int}>  $trialing    Trialing subscriptions, in processing order.
	 * @param array<int,array{payment_id:int,customer_id:int,ts:int}> $candidates  Unlinked candidate charges.
	 * @param int                                                     $window_days +/- window in whole days (clamped to >= 0).
	 * @return array<int,int> Map of payment_id => subscription_id.
	 */
	public static function choose_links( array $trialing, array $candidates, int $window_days ): array {
		$window = max( 0, $window_days ) * DAY_IN_SECONDS;

		// Bucket candidates by customer once so each sub only scans its own customer's
		// charges (avoids an O(subs x all-candidates) rescan on large providers).
		$by_customer = array();
		foreach ( $candidates as $candidate ) {
			$by_customer[ (int) $candidate['customer_id'] ][] = $candidate;
		}

		$used  = array();
		$links = array();

		foreach ( $trialing as $sub ) {
			$sub_id  = (int) $sub['id'];
			$cust_id = (int) $sub['customer_id'];
			$anchor  = (int) $sub['anchor_ts'];

			$best_payment_id = null;
			$best_gap        = null;

			$cust_candidates = isset( $by_customer[ $cust_id ] ) ? $by_customer[ $cust_id ] : array();
			foreach ( $cust_candidates as $candidate ) {
				$payment_id = (int) $candidate['payment_id'];

				if ( isset( $used[ $payment_id ] ) ) {
					continue;
				}

				$gap = abs( (int) $candidate['ts'] - $anchor );
				if ( $gap > $window ) {
					continue;
				}

				if ( null === $best_gap || $gap < $best_gap ) {
					$best_gap        = $gap;
					$best_payment_id = $payment_id;
				}
			}

			if ( null !== $best_payment_id ) {
				$links[ $best_payment_id ] = $sub_id;
				$used[ $best_payment_id ]  = true;
			}
		}

		return $links;
	}

	/**
	 * Resolve a subscription's linkage anchor: current_period_start when
	 * non-empty, else started_at. Pure.
	 *
	 * @since 1.2.27
	 * @param string|null $current_period_start 'Y-m-d H:i:s' UTC, or empty/null.
	 * @param string|null $started_at           'Y-m-d H:i:s' UTC, or empty/null.
	 * @return int Unix timestamp, or 0 when neither value is resolvable.
	 */
	private static function resolve_anchor_ts( ?string $current_period_start, ?string $started_at ): int {
		$value = ! empty( $current_period_start ) ? $current_period_start : $started_at;
		if ( empty( $value ) ) {
			return 0;
		}
		$ts = strtotime( $value . ' UTC' );
		return false !== $ts ? $ts : 0;
	}

	/**
	 * Link paid-trialing subscriptions' prepaid charges for one provider,
	 * running link_batch() to completion.
	 *
	 * Loop-to-completion wrapper around the resumable link_batch(): direct
	 * callers and tests get the same "run everything now" behaviour they
	 * always had, and sadanalytics_trial_payments_linked still fires exactly ONCE per
	 * run with the accumulated run total, never once per slice. The post-sync
	 * STAGE_LINK stage does NOT call this method — it calls link_batch()
	 * directly with a real wall-clock budget deadline and accumulates the
	 * running total itself across Action Scheduler actions (see
	 * SadAnalytics_Post_Sync::run_one()'s STAGE_LINK case), firing the same hook once
	 * the whole run (not just one slice) is done.
	 *
	 * @since 1.2.27
	 * @since 1.2.31 Rewritten as a wrapper around the now cursor-resumable
	 *               link_batch(); previously this was one bounded set-based
	 *               pass per provider (mirrors STAGE_COHORTS/STAGE_HISTORY).
	 *               Self-healing either way: the payment upsert re-derives
	 *               subscription_id from the provider's own invoice link
	 *               every sync.
	 * @since 1.3.0 No longer self-healing: the payment upsert keeps a link the
	 *              provider does not report (SadAnalytics_Model_Payment::KEEP_LINK_ON_RESAVE),
	 *              so a link this class writes persists, and the trial fee stays
	 *              a subscription payment after the trial converts (a re-save
	 *              used to turn it back into a one-off).
	 * @param int $provider_id Provider row id.
	 * @return int Number of payment rows linked.
	 */
	public static function link_all( int $provider_id ): int {
		/**
		 * Whether the trial-payment-linkage post-sync stage runs at all.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'sadanalytics_trial_link_enabled', true ) ) {
			return 0;
		}

		if ( $provider_id <= 0 ) {
			return 0;
		}

		$count  = 0;
		$cursor = 0;
		do {
			// PHP_INT_MAX: no deadline. This wrapper runs to completion for
			// direct callers and tests (mirrors SadAnalytics_Pattern_Detector::
			// detect_all()'s use of the same sentinel). The post-sync stage
			// uses link_batch() with a real budget deadline instead.
			$res    = self::link_batch( $provider_id, $cursor, PHP_INT_MAX );
			$count += (int) $res['carry']['linked'];
			$cursor = (int) $res['cursor'];
		} while ( empty( $res['done'] ) );

		/**
		 * Fires after the trial-payment-linkage stage runs for a provider, once
		 * per run regardless of how many links were written or how many slices
		 * the run took (parity with the sibling sadanalytics_pattern_detection_completed
		 * in SadAnalytics_Post_Sync::run_one()).
		 *
		 * The key is `linked`, while the sibling sadanalytics_user_matching_complete uses
		 * `matched_count`. Considered and kept: `linked` is not a loose choice,
		 * it mirrors the internal slice contract this number is accumulated
		 * from — link_batch() returns `carry['linked']`, and SadAnalytics_Post_Sync
		 * resumes from `state['payload']['linked']`. Renaming only the hook key
		 * would put the public name out of step with the internal one it is
		 * copied from, and that internal key is pinned by
		 * tests/integration/test-postsync-resume-link-db.php, which exists
		 * because a plan-provided consumer once read a non-existent top-level
		 * `linked` key and silently got 0.
		 *
		 * @since 1.2.27
		 * @since 1.2.33 Payload reshaped from ( int, int ) to an assoc array.
		 * @param array $payload {
		 *     @type int $linked Number of payment rows linked (0 when none).
		 * }
		 * @param int   $provider_id Provider row id.
		 */
		do_action(
			'sadanalytics_trial_payments_linked',
			array( 'linked' => $count ),
			$provider_id
		);

		return $count;
	}

	/**
	 * Link one bounded slice of trialing subscriptions' prepaid charges.
	 *
	 * Resumable twin of link_all(). Walks trialing subscriptions ordered by
	 * id, so `cursor` is the last subscription id examined (matching or not
	 * matching a real candidate — an unresolvable-anchor row still advances
	 * the cursor so it is never re-examined forever). Loops slices until the
	 * wall-clock deadline is reached or the eligible set is exhausted,
	 * mirroring SadAnalytics_Pattern_Detector::detect_batch()'s contract exactly.
	 *
	 * Only ever touches payments that are currently unlinked; an
	 * already-linked payment is never re-pointed, and the NOT EXISTS guard in
	 * the slice query means a subscription linked by an earlier slice (or an
	 * earlier attempt at the same slice) drops out of the candidate set on
	 * its own, so a replayed slice is idempotent.
	 *
	 * @since 1.2.31
	 * @param int   $provider_id Provider row id.
	 * @param int   $cursor      Last subscription id processed (0 to start).
	 * @param float $deadline    microtime(true) wall-clock deadline.
	 * @return array { done: bool, cursor: int, carry: array{ linked: int } }
	 */
	public static function link_batch( int $provider_id, int $cursor, $deadline ): array {
		global $wpdb;

		$subs_table      = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$pay_table       = SadAnalytics_DB_Helper::table( 'payments' );
		$trialing_status = SadAnalytics_Subscription_Status::TRIALING;

		/**
		 * Trialing subscriptions examined per resumable slice.
		 *
		 * @since 1.2.31
		 * @param int $limit Default self::LINK_BATCH.
		 */
		$limit  = max( 1, (int) apply_filters( 'sadanalytics_link_batch', self::LINK_BATCH ) );
		$linked = 0;

		do {
			// The only change from the original single-pass query: the
			// id-range predicate and the LIMIT. Everything downstream is the
			// pre-1.2.31 apply_links() logic, now link_rows(), operating on
			// this slice's rows only.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$trialing_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.id, s.customer_id, s.current_period_start, s.started_at
					 FROM {$subs_table} s
					 WHERE s.provider_id = %d AND s.status = '{$trialing_status}'
					   AND s.id > %d
					   AND NOT EXISTS (
					       SELECT 1 FROM {$pay_table} p
					       WHERE p.subscription_id = s.id AND p.status = %s AND p.is_refunded = 0
					   )
					 ORDER BY s.id ASC
					 LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					$provider_id,
					$cursor,
					SadAnalytics_Payment_Status::SUCCEEDED,
					$limit
				),
				ARRAY_A
			);

			if ( empty( $trialing_rows ) ) {
				return array(
					'done'   => true,
					'cursor' => $cursor,
					'carry'  => array( 'linked' => $linked ),
				);
			}

			$slice_ids = array();
			foreach ( $trialing_rows as $row ) {
				$slice_ids[] = (int) $row['id'];
			}
			// Reuses the detector's tested cursor rule rather than restating it.
			// Unlike SadAnalytics_Pattern_Detector::detect_batch(), this loop does NOT
			// early-return on advance_cursor()'s `done` flag: a short (< limit)
			// window that lands exactly as the deadline expires would otherwise
			// report done=true without the caller ever having had a chance to
			// see a genuinely-empty confirming query. Falling through to the
			// deadline check and letting the NEXT slice's empty-result branch
			// (above) be the sole source of `done => true` costs at most one
			// extra indexed SELECT per run and is what the oracle test in
			// tests/integration/test-postsync-resume-link-db.php exercises.
			$cursor = (int) SadAnalytics_Pattern_Detector::advance_cursor( $slice_ids, $limit, $cursor )['cursor'];

			$linked += self::link_rows( $provider_id, $trialing_rows );
		} while ( microtime( true ) < $deadline );

		return array(
			'done'   => false,
			'cursor' => $cursor,
			'carry'  => array( 'linked' => $linked ),
		);
	}

	/**
	 * Find-and-link candidate charges for one slice of already-fetched
	 * trialing subscription rows. Extracted from the pre-1.2.31 apply_links()
	 * so link_batch() can hand it one slice at a time instead of it selecting
	 * the whole provider's trialing set itself; the matching/writing logic is
	 * unchanged.
	 *
	 * @since 1.2.31
	 * @param int   $provider_id   Provider row id (already validated > 0).
	 * @param array $trialing_rows Rows from link_batch()'s slice SELECT: each
	 *                             { id, customer_id, current_period_start, started_at }.
	 * @return int Number of payment rows linked (0 on any empty-set short-circuit).
	 */
	private static function link_rows( int $provider_id, array $trialing_rows ): int {
		global $wpdb;

		$pay_table = SadAnalytics_DB_Helper::table( 'payments' );

		$trialing     = array();
		$customer_ids = array();
		foreach ( $trialing_rows as $row ) {
			$anchor_ts = self::resolve_anchor_ts( $row['current_period_start'], $row['started_at'] );
			if ( 0 === $anchor_ts ) {
				continue;
			}
			$cust_id    = (int) $row['customer_id'];
			$trialing[] = array(
				'id'          => (int) $row['id'],
				'customer_id' => $cust_id,
				'anchor_ts'   => $anchor_ts,
			);
			$customer_ids[ $cust_id ] = true;
		}

		if ( empty( $trialing ) ) {
			return 0;
		}

		$customer_ids = array_keys( $customer_ids );
		$placeholders = SadAnalytics_DB_Helper::placeholders( count( $customer_ids ), '%d' );
		$args         = array_merge( array( $provider_id, SadAnalytics_Payment_Status::SUCCEEDED ), $customer_ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$candidate_rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the replacements are passed as one array, which the sniff counts as one, and the IN list's placeholders come from SadAnalytics_DB_Helper::placeholders(), one per value, which it cannot see.
				"SELECT id AS payment_id, customer_id, payment_date
				 FROM {$pay_table}
				 WHERE provider_id = %d AND status = %s AND is_refunded = 0
				   AND subscription_id IS NULL
				   AND customer_id IN ({$placeholders})
				 ORDER BY payment_date ASC, id ASC",
				$args
			),
			ARRAY_A
		);

		if ( empty( $candidate_rows ) ) {
			return 0;
		}

		$candidates = array();
		foreach ( $candidate_rows as $row ) {
			if ( empty( $row['payment_date'] ) ) {
				continue;
			}
			$ts = strtotime( $row['payment_date'] . ' UTC' );
			if ( false === $ts ) {
				continue;
			}
			$candidates[] = array(
				'payment_id'  => (int) $row['payment_id'],
				'customer_id' => (int) $row['customer_id'],
				'ts'          => $ts,
			);
		}

		if ( empty( $candidates ) ) {
			return 0;
		}

		/**
		 * The +/- window (days) around a trialing subscription's anchor within
		 * which an unlinked same-customer charge is considered a match.
		 *
		 * @param int $window_days Default 3.
		 */
		$window_days = (int) apply_filters( 'sadanalytics_trial_link_window_days', self::DEFAULT_WINDOW_DAYS );

		$links = self::choose_links( $trialing, $candidates, $window_days );

		return self::bulk_link_payments( $pay_table, $links );
	}

	/**
	 * Write every payment => subscription link chosen for a slice in one (or
	 * a few, chunked) UPDATE statement instead of one UPDATE per link.
	 *
	 * CLAUDE.md, binding: "No queries inside loops. Batch SELECT before,
	 * batch INSERT/UPDATE after." The pre-1.2.31 apply_links() issued one
	 * SadAnalytics_DB_Helper::update_row() per linked payment, unbounded in the number
	 * of links — invisible on a 6-row PDW slice, but exactly what would
	 * exhaust the resumable stage's execution budget on a large store.
	 *
	 * Chunked at LINK_WRITE_BATCH so a filtered sadanalytics_link_batch larger than the
	 * default cannot build one unbounded CASE-WHEN statement.
	 *
	 * @since 1.2.31
	 * @param string $pay_table Full payments table name.
	 * @param int[]  $links     Map of payment_id => subscription_id (may be empty).
	 * @return int Number of payment rows linked.
	 */
	private static function bulk_link_payments( string $pay_table, array $links ): int {
		if ( empty( $links ) ) {
			return 0;
		}

		global $wpdb;

		$linked = 0;

		foreach ( array_chunk( $links, self::LINK_WRITE_BATCH, true ) as $chunk ) {
			$cases = array();
			$args  = array();
			foreach ( $chunk as $payment_id => $sub_id ) {
				$cases[] = 'WHEN %d THEN %d';
				$args[]  = (int) $payment_id;
				$args[]  = (int) $sub_id;
			}
			$ids  = array_map( 'intval', array_keys( $chunk ) );
			$in   = SadAnalytics_DB_Helper::placeholders( count( $ids ), '%d' );
			$args = array_merge( $args, $ids );

			$sql = "UPDATE {$pay_table}
				SET subscription_id = CASE id " . implode( ' ', $cases ) . ' END,
				    is_subscription_payment = 1
				WHERE id IN (' . $in . ')';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare( $sql, $args )
			);

			if ( false !== $result ) {
				$linked += count( $chunk );
			}
		}

		return $linked;
	}
}
