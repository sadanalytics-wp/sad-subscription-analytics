<?php
/**
 * Comparable monthly metric history: reconstruction (MRR/subscriptions/customers,
 * reusing the pinned engine's helpers), forward-only snapshots (LTV/at-risk/
 * subscribers/retention, plus the independent nrr_live), combined-sentinel publish,
 * and a single-pass post-sync worker. Independent of calculate_all() so the reconciliation-pinned
 * path is untouched; the current month is sourced from calculate_all()'s live
 * rows so it equals the hero exactly.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.2.24
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Comparable_History
 *
 * @since 1.2.24
 */
class SadAnalytics_Comparable_History {

	/**
	 * Months in a FULL rebuild window. A throttled (not-due) run writes 1 month.
	 *
	 * @since 1.2.24
	 * @var int
	 */
	const WINDOW_MONTHS = 24;

	/**
	 * `metric_key` for monthly MRR. Referenced from outside this class.
	 *
	 * @since 1.2.24
	 * @var string
	 */
	const KEY_MRR = 'mrr_history';

	/**
	 * `metric_key` for the monthly subscription count.
	 *
	 * @since 1.2.24
	 * @var string
	 */
	const KEY_SUBS = 'subscriptions_history';

	/**
	 * `metric_key` for the monthly customer count.
	 *
	 * @since 1.2.24
	 * @var string
	 */
	const KEY_CUSTOMERS = 'customers_history';

	/**
	 * `metric_key` for monthly LTV.
	 *
	 * @since 1.2.24
	 * @var string
	 */
	const KEY_LTV = 'ltv_history';

	/**
	 * `metric_key` for the monthly at-risk MRR.
	 *
	 * @since 1.2.24
	 * @var string
	 */
	const KEY_AT_RISK = 'at_risk_history';

	/**
	 * `metric_key` for the monthly subscriber count. Used inside this class as
	 * the weight for the LTV combination.
	 *
	 * @since 1.2.24
	 * @var string
	 */
	const KEY_SUBSCRIBERS = 'subscribers_history';

	/**
	 * `metric_key` for monthly retention, a RATE.
	 *
	 * @since 1.2.24
	 * @var string
	 */
	const KEY_RETENTION = 'retention_history';

	/**
	 * `metric_key` for live net revenue retention.
	 *
	 * @since 1.2.27
	 * @var string
	 */
	const KEY_NRR_LIVE = 'nrr_live';

	/**
	 * Rate-valued keys. Read separately from the money keys because a rate cannot
	 * be summed across providers.
	 *
	 * @since 1.2.24
	 * @var string[]
	 */
	const FORWARD_RATE_KEYS = array( self::KEY_RETENTION );

	/**
	 * Keys SUMMED across active providers by publish_combined_history().
	 *
	 * @since 1.2.24
	 * @var string[]
	 */
	const COMBINED_ADDITIVE_KEYS = array( self::KEY_MRR, self::KEY_SUBS, self::KEY_CUSTOMERS, self::KEY_AT_RISK );

	/**
	 * Keys combined as a WEIGHTED average rather than a sum.
	 *
	 * @since 1.2.24
	 * @var string[]
	 */
	const COMBINED_WEIGHTED_KEYS = array( self::KEY_LTV );

	/**
	 * PREFIX for the per-provider daily throttle transient; the provider id is
	 * appended. See full_rebuild_due() for how it is consulted.
	 *
	 * @since 1.2.24
	 * @var string
	 */
	const TRANSIENT_LAST_FULL = 'sadanalytics_comparable_last_full_';

	/**
	 * The trailing $n calendar months, oldest first.
	 *
	 * @since 1.2.24
	 * @param int $n Number of months (>= 1).
	 * @return array<int,array{start:string,end:string}> Y-m-01 start, Y-m-t end.
	 */
	public static function history_months( int $n ): array {
		$n    = max( 1, $n );
		$out  = array();
		$base = strtotime( 'first day of this month 00:00:00 UTC' );
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			$ts    = strtotime( "-{$i} months", $base );
			$out[] = array(
				'start' => gmdate( 'Y-m-01', $ts ),
				'end'   => gmdate( 'Y-m-t', $ts ),
			);
		}
		return $out;
	}

	/**
	 * Build the per-run invariant bundle every row() call takes.
	 *
	 * ⚠ THIS EXISTS FOR THE KEY NAMES, NOT FOR THE LINE COUNT. The same three-key
	 * literal was assembled at five sites in this class; a mistyped key in any one
	 * of them yields a silent `null` in a metrics column, which is precisely the
	 * failure mode task 59 set out to remove. One builder makes the key spelling
	 * single-source.
	 *
	 * @since 1.2.34
	 * @param int    $provider_id Provider id, or PROVIDER_ID_COMBINED.
	 * @param string $currency    Currency (uppercased by row()).
	 * @param string $now         UTC datetime stamped onto every row in the run.
	 * @return array{provider_id:int,currency:string,now:string}
	 */
	private static function stamp( int $provider_id, string $currency, string $now ): array {
		return array(
			'provider_id' => $provider_id,
			'currency'    => $currency,
			'now'         => $now,
		);
	}

	/**
	 * Build one sadanalytics_metrics upsert row.
	 *
	 * ⚠ WHY THE FIRST THREE PARAMETERS BECAME ONE ARRAY. The pre-task signature
	 * was `( int, string $key, string $period_start, string $currency, ?int,
	 * string $now, string $metadata )` -- THREE adjacent `string`s followed later
	 * by a second adjacent pair. Every one of the eight call sites passes them
	 * positionally, so any transposition inside either run type-checks cleanly
	 * and writes a plausible wrong metrics row: a value filed under the wrong
	 * key, or a period_start in the currency column.
	 *
	 * ⚠ `?int $value` SAT BETWEEN `$currency` AND `$now`, so the swap surface was
	 * two separate runs rather than one adjacent pair.
	 *
	 * `$provider_id`, `$currency` and `$now` are invariant for a whole run -- and
	 * at the call sites that sit in loops they are loop invariants --
	 * while `$key`, `$period_start` and `$value` vary per row. Bundling exactly
	 * the invariants removes both swap runs and stops the same three values being
	 * re-spelled on every line.
	 *
	 * @since 1.2.24
	 * @since 1.2.34 The three per-run invariants are taken as one `$stamp` array
	 *               rather than three positional scalars (phase-5 task 59).
	 * @param array    $stamp        Per-run invariants: { provider_id: int (or
	 *                               PROVIDER_ID_COMBINED), currency: string
	 *                               (uppercased here), now: string UTC datetime }.
	 * @param string   $key          Metric key.
	 * @param string   $period_start Y-m-01.
	 * @param int|null $value        Value.
	 * @param string   $metadata     Optional JSON metadata (e.g. compute_live_nrr()'s numer/denom).
	 * @return array<string,mixed>
	 */
	private static function row( array $stamp, string $key, string $period_start, ?int $value, string $metadata = '' ): array {
		return array(
			'provider_id'   => $stamp['provider_id'],
			'metric_key'    => $key,
			'period_start'  => $period_start,
			'currency'      => strtoupper( $stamp['currency'] ),
			'value'         => $value,
			'metadata'      => $metadata,
			'calculated_at' => $stamp['now'],
		);
	}

	/**
	 * Load the subscription rows in a reconstruction window: started on or before
	 * $started_at_max and not over before $ended_at_min (long-dead subs pruned in SQL;
	 * when a sub is over is sub_active_at()'s rule). Single source for
	 * reconstruct_range(), compute_live_nrr() and
	 * SadAnalytics_Metrics_Calculator::fetch_history_active_universe().
	 *
	 * @since 1.2.27
	 * @since 1.3.5  Keeps a sub that is set to cancel until it ends. Public, for the
	 *               calculator.
	 * @param int    $provider_id    Provider row id.
	 * @param string $started_at_max 'Y-m-d H:i:s' upper bound for started_at.
	 * @param string $ended_at_min   'Y-m-d H:i:s' lower bound for the end of a cancelled sub.
	 * @return array<int,array<string,mixed>>
	 */
	public static function load_subs_window( int $provider_id, string $started_at_max, string $ended_at_min ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, status, monthly_amount, currency, interval_unit, interval_count, started_at, cancelled_at, ended_at
				 FROM %i
				 WHERE provider_id = %d AND started_at <= %s
				   AND ( status <> %s OR cancelled_at IS NULL OR cancelled_at >= %s OR ended_at >= %s )",
				SadAnalytics_DB_Helper::table( 'subscriptions' ), $provider_id, $started_at_max,
				SadAnalytics_Subscription_Status::CANCELLED, $ended_at_min, $ended_at_min
			),
			ARRAY_A
		);
	}

	/**
	 * Reconstruct MRR / subscription-count / customer-count for the given months
	 * and write per-provider rows (majority currency). Loads its inputs ONCE.
	 * Closed months use point-in-time reconstruction (reusing the pinned engine's
	 * helpers); the current month's MRR + subscription count are copied from the
	 * live mrr/active_subscriptions rows so they equal the hero, while the customer
	 * count (like every month) uses the first-seen cumulative, so no-activity records
	 * cannot create a false current-month jump. One row per month.
	 *
	 * @since 1.2.24
	 * @param int                                       $provider_id Provider row id.
	 * @param array<int,array{start:string,end:string}> $months      Months to write.
	 * @param string                                    $currency    Majority currency.
	 * @param array|null                                $inputs      Optional pre-loaded
	 *                                                                SadAnalytics_Metrics_Calculator::load_history_inputs()
	 *                                                                bundle so a caller that also needs the maps
	 *                                                                elsewhere in the same request can share one
	 *                                                                load; loaded standalone when null (the current
	 *                                                                run_stage / test / external callers).
	 * @return void
	 */
	public static function reconstruct_range( int $provider_id, array $months, string $currency, ?array $inputs = null ): void {
		if ( empty( $months ) ) {
			return;
		}
		$currency  = strtoupper( $currency );
		$converter = new SadAnalytics_Currency_Converter( $currency );
		$cur_month = gmdate( 'Y-m-01' );
		$first     = $months[0]['start'];
		$last_end  = $months[ count( $months ) - 1 ]['end'];

		// Load-once inputs.
		$subs = self::load_subs_window( $provider_id, $last_end . ' 23:59:59', $first . ' 00:00:00' );
		// Reuse the shared bundle when the caller (run_stage) supplies it; otherwise
		// load standalone (test / external callers).
		$inputs   = ( null !== $inputs ) ? $inputs : SadAnalytics_Metrics_Calculator::load_history_inputs( $provider_id );
		$events   = $inputs['amounts'];
		$statuses = $inputs['statuses'];
		$payments = $inputs['payments'];
		$grace    = $inputs['grace'];
		$cum      = self::customer_first_seen_cumulative( $provider_id );

		// Live current-month values (R8.3: MAX(period_start), not a pinned Y-m-01).
		$live_mrr  = self::latest_metric_value( $provider_id, 'mrr', $currency );
		$live_subs = self::latest_metric_value( $provider_id, 'active_subscriptions', $currency );

		$rows  = array();
		$now   = sadanalytics_now_utc();
		// One stamp for the whole run: provider, currency and timestamp are
		// invariant across every month, so a per-month row cannot disagree.
		$stamp = self::stamp( $provider_id, $currency, $now );
		foreach ( $months as $m ) {
			if ( $m['start'] === $cur_month ) {
				$mrr   = ( null !== $live_mrr ) ? (int) $live_mrr : 0;
				$count = ( null !== $live_subs ) ? (int) $live_subs : 0;
				// Customer count uses the SAME first-seen cumulative as closed months
				// (see the else branch), NOT a live COUNT(*) of sadanalytics_customers: that
				// would count no-activity records (e.g. registered users who never
				// subscribed or paid) only in the current month, producing a false
				// month-on-month jump on sites with such records.
				$custs = self::cumulative_at( $cum, $m['start'] );
			} else {
				$end_ts = strtotime( $m['end'] . ' 23:59:59 UTC' );
				$mrr    = 0;
				$count  = 0;
				foreach ( $subs as $s ) {
					if ( ! SadAnalytics_Metrics_Calculator::sub_active_at( $s, $m['end'] ) ) {
						continue;
					}

					$sid        = (int) $s['id'];
					$sub_events = isset( $statuses[ $sid ] ) ? $statuses[ $sid ] : array();
					// subscriptions_history counts subscriber-equivalent statuses at the
					// anchor, via the SAME status resolution history_mrr_contributes()
					// uses below: a resolved status of null (no status events, a past
					// month) preserves date-based inclusion, since the sub already
					// passed the date-active guard above; a resolved non-null status
					// must be one of SUBSCRIBER_STATUSES, so a sub whose recorded
					// events show it was paused/unpaid/cancelled at this anchor drops
					// out of the count (review-implementation Task 12, Fix 2). An
					// event-less paused sub still counts here, by design (see
					// resolve_history_status()'s docblock) -- this is not a full
					// status-event reconstruction, only the cheap correct proxy.
					$resolved_st = SadAnalytics_Metrics_Calculator::resolve_history_status( $s, $end_ts, false, $sub_events );
					if ( null === $resolved_st || in_array( $resolved_st, SadAnalytics_Metrics_Calculator::SUBSCRIBER_STATUSES, true ) ) {
						$count++;
					}

					if ( ! SadAnalytics_Metrics_Calculator::history_mrr_contributes(
						$s,
						$end_ts,
						false,
						array(
							'statuses' => $sub_events,
							'payments' => isset( $payments[ $sid ] ) ? $payments[ $sid ] : array(),
							'grace'    => $grace,
						)
					) ) {
						continue;
					}

					$evs  = isset( $events[ $sid ] ) ? $events[ $sid ] : array();
					$pit  = SadAnalytics_Metrics_Calculator::amount_at_month( $evs, $end_ts, (int) $s['monthly_amount'] );
					$conv = $converter->to_majority( $pit, (string) $s['currency'] );
					if ( null !== $conv ) {
						$mrr += $conv;
					}
				}
				$custs = self::cumulative_at( $cum, $m['start'] );
			}
			$rows[] = self::row( $stamp, self::KEY_MRR, $m['start'], $mrr );
			$rows[] = self::row( $stamp, self::KEY_SUBS, $m['start'], $count );
			$rows[] = self::row( $stamp, self::KEY_CUSTOMERS, $m['start'], $custs );
		}
		SadAnalytics_DB_Helper::bulk_upsert(
			$rows,
			SadAnalytics_DB_Helper::table( 'metrics' ),
			array( 'provider_id', 'metric_key', 'period_start', 'currency' )
		);
	}

	/**
	 * Compute + store a TRUE live net-revenue-retention for one provider: the prior
	 * period's contributing revenue base, re-measured now (retained -> full, churned ->
	 * $0, expanded -> higher current amount), divided by that base's starting MRR. New
	 * logos (started after the prior month-end) are excluded because they were never in
	 * the base. Reuses the Phase-2 reconstruction so it is definition-consistent.
	 *
	 * @since 1.2.27
	 * @param int         $provider_id Provider row id.
	 * @param string      $currency    Majority currency.
	 * @param array|null  $inputs      Optional pre-loaded SadAnalytics_Metrics_Calculator::load_history_inputs()
	 *                                 bundle (shared with reconstruct_range() by run_stage()); loaded
	 *                                 standalone when null (test / external callers).
	 * @return void
	 */
	public static function compute_live_nrr( int $provider_id, string $currency, ?array $inputs = null ): void {
		$currency  = strtoupper( $currency );
		$converter = new SadAnalytics_Currency_Converter( $currency );
		$months    = self::history_months( 2 ); // [prior, current]
		if ( count( $months ) < 2 ) {
			return;
		}
		$baseline_start  = $months[0]['start'];
		$baseline_end    = $months[0]['end'];
		$baseline_end_ts = strtotime( $baseline_end . ' 23:59:59 UTC' );
		$now_ts          = strtotime( sadanalytics_now_utc() . ' UTC' );
		$current_month   = $months[1]['start'];

		// Candidate base: subs that started on or before the prior month-end AND were not
		// over before the prior month started (prune long-dead subs in SQL, matching
		// reconstruct_range(), instead of loading + discarding them).
		$subs = self::load_subs_window( $provider_id, $baseline_end . ' 23:59:59', $baseline_start . ' 00:00:00' );
		// Reuse the shared bundle from run_stage when supplied (avoids re-scanning the same
		// maps the history stage already loaded); load standalone otherwise (test callers).
		$inputs   = ( null !== $inputs ) ? $inputs : SadAnalytics_Metrics_Calculator::load_history_inputs( $provider_id );
		$statuses = $inputs['statuses'];
		$payments = $inputs['payments'];
		$amounts  = $inputs['amounts'];
		$grace    = $inputs['grace'];

		$denom = 0;
		$numer = 0;
		foreach ( (array) $subs as $s ) {
			if ( ! SadAnalytics_Metrics_Calculator::sub_active_at( $s, $baseline_end ) ) {
				continue;
			}
			$sid = (int) $s['id'];
			$ev  = isset( $amounts[ $sid ] ) ? $amounts[ $sid ] : array();

			// Both history_mrr_contributes() calls below evaluate the SAME
			// subscription at two different anchors, so its inputs are assembled
			// once per sub rather than re-sliced per call.
			$hist_ctx = array(
				'statuses' => isset( $statuses[ $sid ] ) ? $statuses[ $sid ] : array(),
				'payments' => isset( $payments[ $sid ] ) ? $payments[ $sid ] : array(),
				'grace'    => $grace,
			);

			// In the base = contributing at the prior month-end.
			if ( ! SadAnalytics_Metrics_Calculator::history_mrr_contributes( $s, $baseline_end_ts, false, $hist_ctx ) ) {
				continue;
			}
			$base_conv = $converter->to_majority(
				SadAnalytics_Metrics_Calculator::amount_at_month( $ev, $baseline_end_ts, (int) $s['monthly_amount'] ),
				(string) $s['currency']
			);
			if ( null === $base_conv ) {
				continue; // unconvertible: drop from BOTH sides so the ratio stays clean.
			}
			$denom += $base_conv;

			// Re-measure the SAME sub now (retained/expanded/contracted; churned -> skip).
			if ( SadAnalytics_Metrics_Calculator::history_mrr_contributes( $s, $now_ts, true, $hist_ctx ) ) {
				$now_conv = $converter->to_majority(
					SadAnalytics_Metrics_Calculator::amount_at_month( $ev, $now_ts, (int) $s['monthly_amount'] ),
					(string) $s['currency']
				);
				if ( null !== $now_conv ) {
					$numer += $now_conv;
				}
			}
		}

		$bps  = ( $denom > 0 ) ? (int) round( $numer / $denom * 10000 ) : null;
		// numer/denom are read back by publish_combined_live_nrr(); no other metadata is
		// consumed, so keep it minimal (YAGNI). Uses the shared row() builder (see row()).
		$meta = (string) wp_json_encode( array( 'numer' => $numer, 'denom' => $denom ) );
		SadAnalytics_DB_Helper::bulk_upsert(
			array( self::row(
				self::stamp( $provider_id, $currency, sadanalytics_now_utc() ),
				self::KEY_NRR_LIVE,
				$current_month,
				$bps,
				$meta
			) ),
			SadAnalytics_DB_Helper::table( 'metrics' ),
			array( 'provider_id', 'metric_key', 'period_start', 'currency' )
		);
	}

	/**
	 * Combined live NRR under PROVIDER_ID_COMBINED: sum numer/denom across active
	 * providers' current-month nrr_live rows, recompute the ratio. Idempotent.
	 *
	 * @since 1.2.27
	 * @param string $currency Majority currency.
	 * @return void
	 */
	public static function publish_combined_live_nrr( string $currency ): void {
		global $wpdb;
		$currency = strtoupper( $currency );
		$month    = gmdate( 'Y-m-01' );
		// The active-provider subquery, written inline: SadAnalytics_Provider_Manager::ids_with_status_sql() says why.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT metadata FROM %i
				 WHERE metric_key = %s AND currency = %s AND period_start = %s
				   AND provider_id IN ( SELECT id FROM %i WHERE status = %s )",
				SadAnalytics_DB_Helper::table( 'metrics' ), self::KEY_NRR_LIVE, $currency, $month, SadAnalytics_DB_Helper::table( 'providers' ), SadAnalytics_Provider_Base::STATUS_ACTIVE
			),
			ARRAY_A
		);
		$numer = 0;
		$denom = 0;
		foreach ( (array) $rows as $r ) {
			$meta = json_decode( (string) $r['metadata'], true );
			if ( is_array( $meta ) ) {
				$numer += isset( $meta['numer'] ) ? (int) $meta['numer'] : 0;
				$denom += isset( $meta['denom'] ) ? (int) $meta['denom'] : 0;
			}
		}
		$bps = ( $denom > 0 ) ? (int) round( $numer / $denom * 10000 ) : null;
		$now = sadanalytics_now_utc();
		SadAnalytics_DB_Helper::bulk_upsert(
			array( self::row(
				self::stamp( SadAnalytics_Metrics_Calculator::PROVIDER_ID_COMBINED, $currency, $now ),
				self::KEY_NRR_LIVE,
				$month,
				$bps
			) ),
			SadAnalytics_DB_Helper::table( 'metrics' ),
			array( 'provider_id', 'metric_key', 'period_start', 'currency' )
		);
	}

	/**
	 * Latest non-null value of a per-provider metric (MAX(period_start)).
	 *
	 * @since 1.2.24
	 * @param int    $provider_id Provider id.
	 * @param string $key         Metric key.
	 * @param string $currency    Uppercase currency.
	 * @return string|null Raw DB value (numeric string) or null.
	 */
	private static function latest_metric_value( int $provider_id, string $key, string $currency ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT value FROM %i
				 WHERE provider_id = %d AND metric_key = %s AND currency = %s AND value IS NOT NULL
				 ORDER BY period_start DESC LIMIT 1",
				SadAnalytics_DB_Helper::table( 'metrics' ), $provider_id, $key, $currency
			)
		);
	}

	/**
	 * Customer first-seen as a cumulative [Y-m-01 => running total] map. First-seen
	 * = earliest of the customer's first subscription start / first payment date
	 * (created_at is sync time, unusable). Two set-based queries, merged + prefix-summed.
	 *
	 * @since 1.2.24
	 * @param int $provider_id Provider id.
	 * @return array<string,int>
	 */
	private static function customer_first_seen_cumulative( int $provider_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$sub_min = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT customer_id, MIN(started_at) AS first_seen
				 FROM %i
				 WHERE provider_id = %d AND customer_id > 0 GROUP BY customer_id",
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id
			),
			ARRAY_A
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$pay_min = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT customer_id, MIN(payment_date) AS first_seen
				 FROM %i
				 WHERE provider_id = %d AND customer_id > 0 GROUP BY customer_id",
				SadAnalytics_DB_Helper::table( 'payments' ),
				$provider_id
			),
			ARRAY_A
		);
		$earliest = array();
		foreach ( array_merge( (array) $sub_min, (array) $pay_min ) as $r ) {
			$cid = (int) $r['customer_id'];
			$fs  = (string) $r['first_seen'];
			if ( '' === $fs ) {
				continue;
			}
			if ( ! isset( $earliest[ $cid ] ) || $fs < $earliest[ $cid ] ) {
				$earliest[ $cid ] = $fs;
			}
		}
		$hist = array();
		foreach ( $earliest as $fs ) {
			$month          = substr( $fs, 0, 7 ) . '-01';
			$hist[ $month ] = isset( $hist[ $month ] ) ? $hist[ $month ] + 1 : 1;
		}
		ksort( $hist );
		$running = 0;
		$cum     = array();
		foreach ( $hist as $month => $n ) {
			$running     += $n;
			$cum[ $month ] = $running;
		}
		return $cum;
	}

	/**
	 * Cumulative customer count as of a month (last running total whose month <= $month).
	 *
	 * @since 1.2.24
	 * @param array<string,int> $cum   Ascending cumulative map.
	 * @param string            $month Y-m-01.
	 * @return int
	 */
	private static function cumulative_at( array $cum, string $month ): int {
		$total = 0;
		foreach ( $cum as $m => $v ) {
			if ( $m <= $month ) {
				$total = $v;
			} else {
				break;
			}
		}
		return $total;
	}

	/**
	 * Map of forward-only history key => source metric key (latest per provider).
	 * KEY_SUBSCRIBERS is the distinct-customer weight for combined LTV.
	 *
	 * @since 1.2.24
	 * @return array<string,string>
	 */
	private static function forward_source_map(): array {
		return array(
			self::KEY_LTV         => 'ltv',
			self::KEY_AT_RISK     => 'failed_payment_revenue_at_risk',
			self::KEY_SUBSCRIBERS => 'active_subscribers',
			self::KEY_RETENTION   => SadAnalytics_Cohort_Calculator::RETENTION_90DAY_METRIC_KEY,
		);
	}

	/**
	 * Snapshot the current values of the non-reconstructable metrics into a
	 * month-anchored row for the current month, via ONE correlated-MAX query.
	 *
	 * @since 1.2.24
	 * @param int    $provider_id Provider row id.
	 * @param string $currency    Majority currency.
	 * @return void
	 */
	public static function write_forward_snapshot( int $provider_id, string $currency ): void {
		global $wpdb;
		$currency = strtoupper( $currency );
		$month    = gmdate( 'Y-m-01' );
		$now      = sadanalytics_now_utc();
		$map      = self::forward_source_map();
		$src_keys = array_values( $map );
		$args     = array_merge(
			array( SadAnalytics_DB_Helper::table( 'metrics' ), $provider_id, $currency ),
			$src_keys,
			array( SadAnalytics_DB_Helper::table( 'metrics' ) ) // The MAX subquery's table.
		);

		// Latest non-null value per source key (value IS NOT NULL is INSIDE the MAX subquery).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$src_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.metric_key, m.value FROM %i m
				 WHERE m.provider_id = %d AND m.currency = %s AND m.metric_key IN (" . implode( ', ', array_fill( 0, count( $src_keys ), '%s' ) ) . ")
				   AND m.period_start = (
				       SELECT MAX(m2.period_start) FROM %i m2
				       WHERE m2.provider_id = m.provider_id AND m2.currency = m.currency
				         AND m2.metric_key = m.metric_key AND m2.value IS NOT NULL
				   )",
				$args
			),
			ARRAY_A
		);
		$by    = array_column( (array) $src_rows, 'value', 'metric_key' );
		$rows  = array();
		$stamp = self::stamp( $provider_id, $currency, $now );
		foreach ( $map as $dest => $src ) {
			if ( ! isset( $by[ $src ] ) || null === $by[ $src ] ) {
				continue;
			}
			$rows[] = self::row( $stamp, $dest, $month, (int) $by[ $src ] );
		}
		SadAnalytics_DB_Helper::bulk_upsert(
			$rows,
			SadAnalytics_DB_Helper::table( 'metrics' ),
			array( 'provider_id', 'metric_key', 'period_start', 'currency' )
		);
	}

	/**
	 * Publish combined-across-providers history under PROVIDER_ID_COMBINED:
	 * additive keys summed, KEY_LTV subscriber-weighted by KEY_SUBSCRIBERS.
	 * Idempotent; last writer wins (matches publish_combined_dashboard_metrics()).
	 *
	 * @since 1.2.24
	 * @param string $currency Majority currency.
	 * @return void
	 */
	public static function publish_combined_history( string $currency ): void {
		global $wpdb;
		$currency = strtoupper( $currency );
		$keys     = array_merge( self::COMBINED_ADDITIVE_KEYS, self::COMBINED_WEIGHTED_KEYS, array( self::KEY_SUBSCRIBERS ) );
		$args     = array_merge( array( SadAnalytics_DB_Helper::table( 'metrics' ) ), $keys, array( $currency, SadAnalytics_DB_Helper::table( 'providers' ), SadAnalytics_Provider_Base::STATUS_ACTIVE ) );

		// The active-provider subquery, written inline: SadAnalytics_Provider_Manager::ids_with_status_sql() says why.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT provider_id, metric_key, period_start, value
				 FROM %i
				 WHERE metric_key IN (" . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ") AND currency = %s AND value IS NOT NULL
				   AND provider_id IN ( SELECT id FROM %i WHERE status = %s )",
				$args
			),
			ARRAY_A
		);

		$additive = array(); // [month][key] => sum
		$byprov   = array(); // [month][provider][key] => value
		$weight   = array(); // [month][provider] => subscribers
		foreach ( (array) $rows as $r ) {
			$mo  = (string) $r['period_start'];
			$pid = (int) $r['provider_id'];
			$key = (string) $r['metric_key'];
			$val = (int) $r['value'];
			if ( self::KEY_SUBSCRIBERS === $key ) {
				$weight[ $mo ][ $pid ] = $val;
				continue;
			}
			// Written for every non-subscriber key, not just COMBINED_WEIGHTED_KEYS.
			// The per-provider VALUE is only ever read back below for weighted keys;
			// additive sums are served from $additive, not from here. But the array
			// key's EXISTENCE also seeds $byprov[$mo][$pid], which is what drives
			// month enumeration in the emit loop below. Do not gate this write to
			// weighted keys only -- that would silently drop combined rows for any
			// month that has additive data (e.g. MRR) but no LTV snapshot, which is
			// the normal case for every historical month (LTV is a current-month-only
			// forward snapshot; see write_forward_snapshot()).
			$byprov[ $mo ][ $pid ][ $key ] = $val;
			if ( in_array( $key, self::COMBINED_ADDITIVE_KEYS, true ) ) {
				$additive[ $mo ][ $key ] = ( isset( $additive[ $mo ][ $key ] ) ? $additive[ $mo ][ $key ] : 0 ) + $val;
			}
		}

		$now   = sadanalytics_now_utc();
		$comb  = SadAnalytics_Metrics_Calculator::PROVIDER_ID_COMBINED;
		$out   = array();
		// The combined sentinel, not a real provider id -- see PROVIDER_ID_COMBINED.
		$stamp = self::stamp( $comb, $currency, $now );
		foreach ( $byprov as $mo => $provs ) {
			foreach ( self::COMBINED_ADDITIVE_KEYS as $k ) {
				if ( isset( $additive[ $mo ][ $k ] ) ) {
					$out[] = self::row( $stamp, $k, $mo, (int) $additive[ $mo ][ $k ] );
				}
			}
			foreach ( self::COMBINED_WEIGHTED_KEYS as $wk ) {
				$wsum = 0;
				$wtot = 0;
				$sum  = 0;
				$cnt  = 0;
				foreach ( $provs as $pid => $vals ) {
					if ( ! isset( $vals[ $wk ] ) ) {
						continue;
					}
					$w     = isset( $weight[ $mo ][ $pid ] ) ? (int) $weight[ $mo ][ $pid ] : 0;
					$wsum += (int) $vals[ $wk ] * $w;
					$wtot += $w;
					$sum  += (int) $vals[ $wk ];
					$cnt++;
				}
				if ( $cnt > 0 ) {
					$value = ( $wtot > 0 ) ? (int) round( $wsum / $wtot ) : (int) round( $sum / $cnt );
					$out[] = self::row( $stamp, $wk, $mo, $value );
				}
			}
		}
		if ( ! empty( $out ) ) {
			SadAnalytics_DB_Helper::bulk_upsert(
				$out,
				SadAnalytics_DB_Helper::table( 'metrics' ),
				array( 'provider_id', 'metric_key', 'period_start', 'currency' )
			);
		}
	}

	/**
	 * Whether this provider has ANY comparable-history row yet (a permanent signal,
	 * unlike the daily throttle transient). False only before the provider's true
	 * first full build has ever written a KEY_MRR row.
	 *
	 * @since 1.2.24
	 * @param int $provider_id Provider id.
	 * @return bool
	 */
	private static function has_history( int $provider_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$has = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE provider_id = %d AND metric_key = %s LIMIT 1",
				SadAnalytics_DB_Helper::table( 'metrics' ), $provider_id, self::KEY_MRR
			)
		);
		return (bool) $has;
	}

	/**
	 * Whether a full (WINDOW_MONTHS) rebuild is due for this provider. True when the
	 * provider has no comparable history yet, or the per-provider daily throttle
	 * transient has expired.
	 *
	 * @since 1.2.24
	 * @param int $provider_id Provider id.
	 * @return bool
	 */
	public static function full_rebuild_due( int $provider_id ): bool {
		if ( ! self::has_history( $provider_id ) ) {
			return true;
		}
		return ! get_transient( self::TRANSIENT_LAST_FULL . $provider_id );
	}

	/**
	 * Mark this provider's full rebuild done for the day.
	 *
	 * @since 1.2.24
	 * @param int $provider_id Provider id.
	 * @return void
	 */
	public static function mark_full_rebuild_done( int $provider_id ): void {
		set_transient( self::TRANSIENT_LAST_FULL . $provider_id, 1, DAY_IN_SECONDS );
	}

	/**
	 * Make the next run_stage() of this provider rebuild every month, for a change that
	 * moves the closed ones too.
	 *
	 * @since 1.3.5
	 * @param int $provider_id Provider id.
	 * @return void
	 */
	public static function require_full_rebuild( int $provider_id ): void {
		delete_transient( self::TRANSIENT_LAST_FULL . $provider_id );
	}

	/**
	 * Single-pass STAGE_HISTORY worker for one provider. Full rebuild on first run
	 * / daily; current-month-only otherwise. Not cursor-resumable, by decision
	 * rather than omission -- self-heals on retry instead.
	 *
	 * Measured (Phase 3, spec L4/task 23) and rejected: reconstruct_range()'s
	 * cost is dominated by load_history_inputs()'s load-once SQL block; the
	 * month loop it then runs is pure PHP already bounded at WINDOW_MONTHS (24
	 * on a full rebuild, 1 otherwise). Slicing by month would multiply the
	 * load-once block by the slice count to bound a loop that is already
	 * bounded -- it cannot make a 24-iteration PHP loop cheaper, only pay for
	 * the SQL block repeatedly. See docs/reference.md for the recorded decision.
	 *
	 * @since 1.2.24
	 * @since 1.2.31 Docblock corrected: this no longer "matches the cohorts
	 *               stage model" -- cohorts became resumable this release
	 *               (STAGE_COHORTS). history stays one-shot on its own
	 *               measured grounds above, not by association with cohorts.
	 * @since 1.3.5  Takes the optional $inputs.
	 * @param int        $provider_id Provider row id.
	 * @param array|null $inputs      Optional pre-loaded SadAnalytics_Metrics_Calculator::load_history_inputs()
	 *                                bundle (shared with calculate_all() by SadAnalytics_Recalc::recalc());
	 *                                loaded here when null.
	 * @return void
	 */
	public static function run_stage( int $provider_id, ?array $inputs = null ): void {
		$currency = sadanalytics_get_majority_currency();
		// has_history() read ONCE here: $due and $first both derive from this
		// single permanent signal, captured BEFORE reconstruct_range() writes the
		// provider's first KEY_MRR row. $first must never be re-derived from the
		// daily throttle transient (TRANSIENT_LAST_FULL) -- that transient is
		// absent both on a true first build AND on every later day a rebuild
		// becomes due again, so it cannot tell the two apart. full_rebuild_due()
		// still performs its own has_history() read for its external/test callers;
		// that is unrelated to and unaffected by this local capture.
		$has      = self::has_history( $provider_id );
		$due      = ! $has || ! get_transient( self::TRANSIENT_LAST_FULL . $provider_id );
		$first    = ! $has;
		$months   = $due ? self::history_months( self::WINDOW_MONTHS ) : self::history_months( 1 );

		$inputs = $inputs ?? SadAnalytics_Metrics_Calculator::load_history_inputs( $provider_id );
		self::reconstruct_range( $provider_id, $months, $currency, $inputs );
		self::compute_live_nrr( $provider_id, $currency, $inputs );
		self::write_forward_snapshot( $provider_id, $currency );
		self::publish_combined_history( $currency );
		self::publish_combined_live_nrr( $currency );

		if ( $due ) {
			self::mark_full_rebuild_done( $provider_id );
			if ( $first ) {
				/**
				 * Fires once per provider after its first full comparable-history build.
				 *
				 * REGISTER THIS AT ARITY 2. The payload is intentionally empty —
				 * everything this hook carries is $provider_id, the SECOND
				 * argument. WordPress defaults add_action() to arity 1, so a
				 * listener that does not ask for two arguments receives array()
				 * and can reach nothing, silently. That exact shape already bit
				 * tests/integration/test-comparable-history-db.php.
				 *
				 * @since 1.2.24
				 * @since 1.2.33 Gained the (empty) leading array payload for
				 *                contract consistency; $provider_id moved second.
				 * @param array $payload     Empty; reserved for future fields.
				 * @param int   $provider_id Provider row id.
				 */
				do_action( 'sadanalytics_comparable_history_built', array(), $provider_id );
			}
		}
	}
}
