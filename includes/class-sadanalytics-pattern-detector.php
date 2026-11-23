<?php
/**
 * Pattern detector — scans payment history for recurring subscription patterns.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Pattern_Detector
 *
 * Detects recurring payment patterns in wp_sadanalytics_payments and writes synthetic
 * wp_sadanalytics_subscriptions rows with source = SadAnalytics_Subscription_Source::DETECTED.
 *
 * All methods are static (matches SadAnalytics_Cohort_Calculator pattern from Phase 12).
 * Algorithm parameters are class constants; developer-facing filters override
 * the defaults without exposing them as admin settings.
 *
 * Detection algorithm:
 *   1. Fetch tombstones (q1) and eligible payments (q2) — outside transaction.
 *   2. Group payments per customer in PHP using seed-anchored amount matching
 *      + strict per-interval consistency. No queries.
 *   3. Bulk-write detected rows inside a single MySQL transaction (q3–q6).
 *   4. Fire hooks; return stats.
 *
 * @since 1.0.0
 */
class SadAnalytics_Pattern_Detector {

	// -------------------------------------------------------------------------
	// Algorithm constants — override via filters, not admin settings.
	// -------------------------------------------------------------------------

	/**
	 * Amount tolerance: ±1% of the seed payment amount.
	 *
	 * Filterable via sadanalytics_pattern_amount_tolerance.
	 *
	 * @since 1.0.0
	 * @var float
	 */
	const AMOUNT_TOLERANCE = 0.01;

	/**
	 * Minimum number of payments required to qualify as a recurring pattern.
	 *
	 * Filterable via sadanalytics_pattern_min_occurrences.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const MIN_OCCURRENCES = 3;

	/**
	 * Shortest cycle, in days, the detector will believe is a billing period.
	 *
	 * A product decision: SadAnalytics treats anything billed more often than weekly as
	 * one-off payments, whatever a provider allows. A chain whose median gap is
	 * more than one day under this (see is_below_interval_floor()) is left as
	 * one-off payments. On PDW, three refunded test charges made over
	 * three days had been chained into a subscription billed "every 1 day"
	 * worth AU$1,825 a month.
	 *
	 * Filterable via sadanalytics_pattern_min_interval_days; read through
	 * min_interval_days(), and compared through is_below_interval_floor(),
	 * which admits one day of whole-day truncation.
	 *
	 * @since 1.2.37
	 * @var int
	 */
	const MIN_INTERVAL_DAYS = 7;

	/**
	 * Hard time cap in seconds. Detection aborts + rolls back if exceeded.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const HARD_CAP_SECONDS = 300;

	/**
	 * Soft warning threshold in seconds. Logs via sadanalytics_debug_log but continues.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const SOFT_WARN_SECONDS = 60;

	/**
	 * Prefix for synthetic provider_subscription_id values.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const SYNTHETIC_ID_PREFIX = 'sadanalytics_detected_';

	/**
	 * Maximum number of payment link pairs per CASE-WHEN UPDATE statement.
	 * Prevents max_allowed_packet overflow on large datasets.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const CASE_WHEN_BATCH_SIZE = 500;

	/** Late-tolerance floor in days (B8 — absorbs dunning/Smart-Retries). @since 1.1.0 */
	const LATE_GRACE_FLOOR_DAYS = 14;
	/** Late-tolerance scale factor of the cycle length (B8). @since 1.1.0 */
	const LATE_GRACE_FACTOR = 0.10;

	/**
	 * Early-tolerance FLOOR in days: the minimum window for accepting a
	 * slightly-early payment into a chain, regardless of interval length.
	 * Dominates for short cycles (weekly, daily) so the task-19b fix below
	 * cannot silently widen them. @since 1.1.0
	 */
	const EARLY_TOLERANCE_DAYS = 2;

	/**
	 * Early-tolerance scale factor of the cycle length, mirroring
	 * LATE_GRACE_FACTOR's shape (task 19b). @since 1.2.31
	 */
	const EARLY_GRACE_FACTOR = 0.10;

	/**
	 * Early-tolerance CEILING in days. Unlike late grace (which absorbs
	 * dunning/Smart-Retries and legitimately scales with cycle length), the
	 * early side only absorbs calendar month-length variance — the gap
	 * between a 31-day inferred interval and a 28-day February is never more
	 * than 3 days, REGARDLESS of interval length. Scaling EARLY_GRACE_FACTOR
	 * without a ceiling would give an annual (365-day) cycle a ~37-day early
	 * window, which is not justified by the underlying cause and risks
	 * merging genuinely distinct cycles. @since 1.2.31
	 */
	const EARLY_GRACE_CAP_DAYS = 5;

	/** Distinct customers processed per resumable detect batch. @since 1.1.0 */
	const DETECT_CUSTOMER_BATCH = 200;

	// -------------------------------------------------------------------------
	// Period-label day ranges (inclusive).
	// -------------------------------------------------------------------------

	/** @since 1.0.0 @var int */
	const MONTHLY_MIN = 28;
	/** @since 1.0.0 @var int */
	const MONTHLY_MAX = 31;
	/** @since 1.0.0 @var int */
	const QUARTERLY_MIN = 88;
	/** @since 1.0.0 @var int */
	const QUARTERLY_MAX = 92;
	/** @since 1.0.0 @var int */
	const HALFYEARLY_MIN = 178;
	/** @since 1.0.0 @var int */
	const HALFYEARLY_MAX = 184;
	/** @since 1.0.0 @var int */
	const ANNUAL_MIN = 363;
	/** @since 1.0.0 @var int */
	const ANNUAL_MAX = 367;

	/**
	 * sadanalytics_settings key that enables/disables detection.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const SETTING_ENABLED = 'pattern_detection_enabled';

	/**
	 * event_type value written for synthetic birth events.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const EVENT_TYPE_CREATED = SadAnalytics_Event_Type::CREATED;

	/**
	 * event_type value written when a detected subscription lapses.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const EVENT_TYPE_CANCELLED = SadAnalytics_Event_Type::CANCELLED;

	// -------------------------------------------------------------------------
	// Hook registration.
	// -------------------------------------------------------------------------

	/**
	 * Register hooks. Called from SadAnalytics_Core during plugin boot.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function init() {
		// Detection is triggered by SadAnalytics_Post_Sync (the `detect` stage), which
		// calls detect_batch() in a resumable Action Scheduler action.
		// No additional hooks required at boot time.
	}

	// -------------------------------------------------------------------------
	// Public helper statics.
	// -------------------------------------------------------------------------

	/**
	 * Pattern signature — the tombstone/identity granularity. customer + currency
	 * + amount. NOT interval (B3: median drift must not change identity), NOT the
	 * lifecycle (a tombstone suppresses all lifecycles of a pattern).
	 *
	 * @since 1.1.0
	 * @param int    $customer_id  Internal customer row ID.
	 * @param string $currency     ISO 4217 currency code.
	 * @param int    $amount_cents Per-cycle amount in cents.
	 * @return string Signature string.
	 */
	public static function pattern_signature( $customer_id, $currency, $amount_cents ) {
		return (int) $customer_id . '|' . strtolower( (string) $currency ) . '|' . (int) $amount_cents;
	}

	/**
	 * Lifecycle label — a UNIQUE, human-readable provider_subscription_id for a
	 * detected row. No longer a matching key (B3 matches by payment set), only a
	 * label; collisions are broken by the caller with a numeric suffix.
	 *
	 * @since 1.1.0
	 * @param int    $customer_id        Internal customer row ID.
	 * @param string $currency           ISO 4217 currency code.
	 * @param int    $amount_cents       Per-cycle amount in cents.
	 * @param string $first_payment_date MySQL datetime of the first payment in the chain.
	 * @return string Lifecycle label string prefixed with SYNTHETIC_ID_PREFIX.
	 */
	public static function lifecycle_label( $customer_id, $currency, $amount_cents, $first_payment_date ) {
		$ymd = preg_replace( '/[^0-9]/', '', substr( (string) $first_payment_date, 0, 10 ) );
		return self::SYNTHETIC_ID_PREFIX . (int) $customer_id . '_' . strtolower( (string) $currency ) . '_' . (int) $amount_cents . '_' . $ymd;
	}

	/**
	 * Late-grace window in days for a given cycle: max(floor, round(interval*factor)).
	 * Unifies B8 (chain-continuation tolerance) and B1 (lapse threshold). Filterable.
	 *
	 * @since 1.1.0
	 * @param int $interval_days Cycle length in days.
	 * @return int Grace window in days.
	 */
	public static function late_grace_days( $interval_days ) {
		$interval_days = max( 1, (int) $interval_days );
		// Per-request cache keyed by interval: the grouper calls this once per candidate
		// per seed, but the input space is tiny (only real billing intervals appear), so
		// the apply_filters() hash-walk is paid once per distinct interval, not per call.
		static $cache = array();
		if ( ! isset( $cache[ $interval_days ] ) ) {
			$grace = max( self::LATE_GRACE_FLOOR_DAYS, (int) round( $interval_days * self::LATE_GRACE_FACTOR ) );
			/**
			 * Filters the late-grace window (days) for a detected cycle.
			 *
			 * @since 1.1.0
			 * @param int $grace         Computed grace in days.
			 * @param int $interval_days Cycle length in days.
			 */
			$cache[ $interval_days ] = (int) apply_filters( 'sadanalytics_pattern_lapse_grace', $grace, $interval_days );
		}
		return $cache[ $interval_days ];
	}

	/**
	 * Early-tolerance window in days for a given cycle:
	 * max(floor, min(round(interval*factor), cap)). Mirrors late_grace_days()'s
	 * shape (task 19b — the early side was previously a flat, non-proportional
	 * EARLY_TOLERANCE_DAYS constant, so a monthly chain inferred at a 31-day
	 * interval dropped its February payment, which arrives up to 3 days early
	 * against that interval). The floor keeps short cycles (weekly, daily)
	 * byte-identical to the pre-fix behaviour; the cap keeps long cycles
	 * (quarterly, annual) from acquiring an unjustified wide window, since the
	 * underlying cause — calendar month-length variance — does not grow with
	 * interval length the way dunning/Smart-Retries does on the late side.
	 * Filterable.
	 *
	 * @since 1.2.31
	 * @param int $interval_days Cycle length in days.
	 * @return int Early-tolerance window in days.
	 */
	public static function early_grace_days( $interval_days ) {
		$interval_days = max( 1, (int) $interval_days );
		// Per-request cache keyed by interval, same rationale as late_grace_days():
		// the grouper calls this once per candidate per seed, but the input space
		// is tiny (only real billing intervals appear), so the apply_filters()
		// hash-walk is paid once per distinct interval, not per call.
		static $cache = array();
		if ( ! isset( $cache[ $interval_days ] ) ) {
			$scaled = (int) round( $interval_days * self::EARLY_GRACE_FACTOR );
			$capped = min( $scaled, self::EARLY_GRACE_CAP_DAYS );
			$grace  = max( self::EARLY_TOLERANCE_DAYS, $capped );
			/**
			 * Filters the early-tolerance window (days) for accepting a
			 * slightly-early payment into a detected cycle.
			 *
			 * @since 1.2.31
			 * @param int $grace         Computed early-tolerance in days.
			 * @param int $interval_days Cycle length in days.
			 */
			$cache[ $interval_days ] = (int) apply_filters( 'sadanalytics_pattern_early_grace', $grace, $interval_days );
		}
		return $cache[ $interval_days ];
	}

	/**
	 * Whether a detected chain has lapsed: now is past last_payment + interval + grace.
	 *
	 * @since 1.1.0
	 * @param int $last_payment_ts Unix ts of the last linked payment.
	 * @param int $interval_days   Cycle length in days.
	 * @param int $now_ts          Current unix ts.
	 * @return bool True when the chain is considered lapsed.
	 */
	public static function is_lapsed( $last_payment_ts, $interval_days, $now_ts ) {
		$threshold = (int) $last_payment_ts + ( ( (int) $interval_days + self::late_grace_days( $interval_days ) ) * DAY_IN_SECONDS );
		return (int) $now_ts > $threshold;
	}

	/**
	 * Whether $candidate is within ±AMOUNT_TOLERANCE of $seed cents.
	 *
	 * @since 1.1.0
	 * @param int $seed      Reference amount in cents.
	 * @param int $candidate Amount to check in cents.
	 * @return bool True when within tolerance.
	 */
	public static function amount_within_tolerance( $seed, $candidate ) {
		// Per-request cache: this fires once per payment in every band scan, so resolve
		// the filtered tolerance a single time per request rather than per comparison.
		static $tol = null;
		if ( null === $tol ) {
			$tol = (float) apply_filters( 'sadanalytics_pattern_amount_tolerance', self::AMOUNT_TOLERANCE );
		}
		$seed = (int) $seed;
		return abs( (int) $candidate - $seed ) <= $seed * $tol;
	}

	/**
	 * The interval floor in days, after the filter. Never below 1.
	 *
	 * Not cached, unlike amount_within_tolerance(), late_grace_days() and
	 * early_grace_days(): it is read once per candidate try and once per
	 * active detected row in the sweep, never per payment, so there is nothing
	 * to save, and a process-lifetime static would pin the first value across
	 * test classes (the recorded landmine), where one test lowers the floor
	 * by filter right after another used the default.
	 *
	 * @since 1.2.37
	 * @return int
	 */
	public static function min_interval_days() {
		/**
		 * Filters the shortest cycle length (days) a detected pattern may have.
		 *
		 * @since 1.2.37
		 * @param int $days Default MIN_INTERVAL_DAYS.
		 */
		return max( 1, (int) apply_filters( 'sadanalytics_pattern_min_interval_days', self::MIN_INTERVAL_DAYS ) );
	}

	/**
	 * Whether a stored or inferred interval is under the floor.
	 *
	 * The single seam both chain_payments() and sweep_lapsed() read. It admits
	 * ONE day under min_interval_days(): interval_days is a median of
	 * whole-day gaps (DateInterval->days), so a genuine weekly plan whose
	 * renewals run a few minutes early measures 6 days 23 hours, which is 6.
	 * Without the allowance the floor would refuse, and the sweep delete, real
	 * weekly revenue. At the default floor a six-day median is accepted and a
	 * five-day one is not. The allowance is a workaround for that truncation,
	 * which also understates the stored interval (and so overstates the
	 * monthly amount) of a drifting chain; docs/OPEN-ITEMS.md carries it.
	 *
	 * The threshold never drops below 1, so a zero-day median (same-day
	 * duplicate charges) is refused at every floor, including a floor of 1
	 * set by filter. That was the grouper's only floor before 1.2.37.
	 *
	 * @since 1.2.37
	 * @param int $interval_days Whole-day interval.
	 * @return bool True when the interval is too short to be a billing period.
	 */
	public static function is_below_interval_floor( $interval_days ) {
		return (int) $interval_days < max( 1, self::min_interval_days() - 1 );
	}

	/**
	 * Return a human-readable label for a detected interval.
	 *
	 * Named labels are returned for standard billing periods only:
	 *   28–31 days  → Monthly
	 *   88–92 days  → Quarterly
	 *   178–184 days → Half-yearly
	 *   363–367 days → Annual
	 *   Everything else → "every N days"
	 *
	 * @since 1.0.0
	 * @param int $interval_days Detected interval in days.
	 * @return string Translated label.
	 */
	public static function format_interval_label( $interval_days ) {
		$d = (int) $interval_days;

		if ( $d >= self::MONTHLY_MIN && $d <= self::MONTHLY_MAX ) {
			return __( 'Monthly', 'sad-subscription-analytics' );
		}
		if ( $d >= self::QUARTERLY_MIN && $d <= self::QUARTERLY_MAX ) {
			return __( 'Quarterly', 'sad-subscription-analytics' );
		}
		if ( $d >= self::HALFYEARLY_MIN && $d <= self::HALFYEARLY_MAX ) {
			return __( 'Half-yearly', 'sad-subscription-analytics' );
		}
		if ( $d >= self::ANNUAL_MIN && $d <= self::ANNUAL_MAX ) {
			return __( 'Annual', 'sad-subscription-analytics' );
		}

		/* translators: %d: number of days between recurring payments */
		return sprintf( _n( 'every %d day', 'every %d days', $d, 'sad-subscription-analytics' ), $d );
	}

	/**
	 * Cadence-chaining grouper (B7 + B8). Pure.
	 *
	 * For one (customer, currency) payment list (sorted by date,id, native-linked
	 * already excluded): for each seed, ENUMERATE candidate cycle lengths, build a
	 * chain per candidate with a capped acceptance window, and select by
	 * (regularity, then chain length, then smaller interval). interval_days is
	 * recomputed from the chosen chain's own gaps. Off-cadence payments (stray
	 * one-offs, an interleaved second sub) are left for the next seed. A gap beyond
	 * expected+capped_grace ends a chain (= lifecycle boundary). Each chain of
	 * >= $min_occurrences becomes a detected lifecycle.
	 *
	 * @since 1.1.0
	 * @since 1.2.37 Rows may carry 'is_refunded' (absent = 0): a refunded charge
	 *               never seeds and never counts toward $min_occurrences. Chains
	 *               under the interval floor are refused, see is_below_interval_floor().
	 * @param array $payments        [ ['payment_id','amount_cents','payment_date'[,'is_refunded']], ... ] sorted.
	 * @param int   $min_occurrences Minimum UNREFUNDED chain length.
	 * @return array List of chains.
	 */
	public static function chain_payments( array $payments, $min_occurrences ) {
		$min_occurrences = max( 2, (int) $min_occurrences );
		$n = count( $payments );
		$consumed = array_fill( 0, $n, false );
		$utc = self::utc();
		$chains = array();

		for ( $seed = 0; $seed < $n; $seed++ ) {
			// A refunded charge never seeds a chain: money the customer got
			// back is not the start of a subscription. It can still join a
			// chain seeded by an unrefunded charge before it.
			if ( $consumed[ $seed ] || ! empty( $payments[ $seed ]['is_refunded'] ) ) {
				continue;
			}
			$seed_amount = (int) $payments[ $seed ]['amount_cents'];

			// Same-amount, unconsumed candidate indices from the seed onward.
			$band = array();
			for ( $i = $seed; $i < $n; $i++ ) {
				if ( ! $consumed[ $i ] && self::amount_within_tolerance( $seed_amount, (int) $payments[ $i ]['amount_cents'] ) ) {
					$band[] = $i;
				}
			}
			if ( count( $band ) < $min_occurrences ) {
				$consumed[ $seed ] = true;
				continue;
			}

			// Candidate cycle lengths: distinct seed-to-next-few gaps (covers the true
			// interval AND any interleaved half-interval — never a single band median).
			$candidates = self::candidate_intervals( $payments, $band, $utc );
			if ( empty( $candidates ) ) {
				$consumed[ $seed ] = true;
				continue;
			}

			// One try per candidate (tries_for() carries the refund rule).
			$tries = self::tries_for( $payments, $band, $candidates, $min_occurrences, $utc );
			if ( empty( $tries ) ) {
				$consumed[ $seed ] = true;
				continue;
			}

			// Choose among the at-or-above-floor tries FIRST; the sub-floor
			// tries only name the cluster. Comparing everything at once let a
			// daily cluster beat a monthly try on regularity and then lose,
			// within score_better()'s half-day epsilon, to a bimonthly subsample
			// the monthly try would have beaten head to head (the epsilon is not
			// transitive), which read twelve monthly charges as two bimonthly
			// subscriptions.
			$below = array();
			$above = array();
			foreach ( $tries as $try ) {
				if ( $try['below'] ) {
					$below[] = $try;
				} else {
					$above[] = $try;
				}
			}
			$cluster = empty( $below ) ? array() : self::best_try( $below )['idx'];

			if ( ! empty( $cluster ) ) {
				// Both guards run BEFORE the second look is gated, or a five-day
				// cluster's ten-day subsamples count as alternatives, the guard
				// then empties them, and the cluster is consumed with the first
				// charge of the monthly plan behind it. The length bar applies
				// to the first look too: three strays before a separate monthly
				// plan gave a first-look [seed, 1st, 2nd] that split the plan.
				$plan_len = self::plan_length_behind( $payments, $band, $cluster, $min_occurrences );
				$above    = self::longer_than( self::alternatives_to( $above, $cluster ), $plan_len );

				// A daily cluster beside a monthly subscription's first charge:
				// consuming that charge with the cluster starts the subscription
				// a month late or, at exactly MIN_OCCURRENCES, loses it. The
				// seed's candidates are its gaps to the next four band members,
				// so a cluster that wide hides the longer cycle; look once more,
				// at the gaps to the first band members OUTSIDE the cluster.
				if ( empty( $above ) ) {
					$above = self::longer_than(
						self::alternatives_to( self::second_look_tries( $payments, $band, $cluster, $candidates, $min_occurrences ), $cluster ),
						$plan_len
					);
				}
			}

			if ( empty( $above ) ) {
				// Nothing clears the floor: consume the cluster WHOLE, not just
				// its seed. Seed-only consumption re-seeded the rest one at a
				// time, quadratically, and let one of them start an irregular
				// longer chain from itself. The cluster's charges stay one-off.
				foreach ( $cluster as $idx ) {
					$consumed[ $idx ] = true;
				}
				continue;
			}
			$best      = self::best_try( $above );
			$chain_idx = $best['idx'];
			// interval_days is the CHOSEN chain's own median gap (score_chain()
			// computes it), never the band's: a stray same-amount one-off would
			// otherwise inflate the stored interval.
			$interval = $best['score']['interval'];

			// Task 19c (B18) — half-interval ambiguity, LEFT UNCHANGED, undetected.
			// A prior pass through this task added an 'ambiguous_half_interval'
			// flag + a sadanalytics_pattern_ambiguous_merge_detected hook here, gated on
			// whether the chosen chain ALSO decomposes into two independently-valid
			// chains at double its interval. Review found that check fires on
			// ANY perfectly regular chain of length >= 2*min_occurrences — i.e. on
			// ordinary, healthy weekly/biweekly/semi-monthly subscriptions, not
			// just the rare antiphase-merge coincidence — because decomposability
			// is a generic property of arithmetic progressions, not a signal
			// specific to the bug. A narrower "was the length tie-break actually
			// load-bearing" check was then tried (score_better() tie margin, not
			// mere decomposability) and traced against the same fixtures: it ALSO
			// fires identically on weekly/biweekly/genuine-semi-monthly, because in
			// noiseless data (which every literal-date test fixture in this suite
			// necessarily is) the winning candidate's regularity is EXACTLY tied
			// with the double-interval candidate's for every sufficiently long,
			// perfectly regular chain — legitimate or not. No signal available at
			// this call site (dates, amounts, regularity, length, or the tie-break
			// mechanics that decided between them) discriminates the two cases.
			// The flag/hook were therefore REMOVED rather than shipped noisy; see
			// docs/reference.md's Known Issues section for the documented,
			// permanent limitation. Full trace: task-19c-report.md.

			// Materialise the chain; mark its members consumed.
			$pids = array();
			$first = $last = null;
			foreach ( $chain_idx as $idx ) {
				$consumed[ $idx ] = true;
				$pids[] = (int) $payments[ $idx ]['payment_id'];
				$pd = $payments[ $idx ]['payment_date'];
				if ( null === $first || $pd < $first ) { $first = $pd; }
				if ( null === $last  || $pd > $last )  { $last  = $pd; }
			}
			$chains[] = array(
				'payment_ids'        => $pids,
				'amount_cents'       => $seed_amount,
				'interval_days'      => $interval,
				'first_payment_date' => $first,
				'last_payment_date'  => $last,
			);
		}

		return $chains;
	}

	/**
	 * Build, gate and score one try per candidate cycle length. Pure.
	 *
	 * A refunded charge never counts toward $min_occurrences (and never seeds,
	 * see chain_payments()), but it stays in the cadence so a refund INSIDE a
	 * real chain does not split it: the first cut of the refund rule dropped
	 * refunded charges from the scan and turned Jan-Jul monthly with April
	 * refunded into a bimonthly chain at half the MRR. The floor verdict is
	 * taken once here, per try.
	 *
	 * @since 1.2.37
	 * @param array        $payments        The sorted payment rows.
	 * @param int[]        $band            Same-amount indices, seed first.
	 * @param int[]        $candidates      Cycle lengths in days.
	 * @param int          $min_occurrences Minimum unrefunded members.
	 * @param DateTimeZone $utc             UTC.
	 * @return array List of ['idx' => int[], 'score' => array, 'below' => bool].
	 */
	private static function tries_for( array $payments, array $band, array $candidates, $min_occurrences, DateTimeZone $utc ) {
		$tries = array();
		foreach ( $candidates as $cand ) {
			$chain_try = self::build_chain( $payments, $band, $cand, $utc );
			if ( self::count_unrefunded( $payments, $chain_try ) < $min_occurrences ) {
				continue;
			}
			$score   = self::score_chain( $payments, $chain_try, $utc );
			$tries[] = array(
				'idx'   => $chain_try,
				'score' => $score,
				'below' => self::is_below_interval_floor( $score['interval'] ),
			);
		}
		return $tries;
	}

	/**
	 * The second look past a sub-floor cluster: above-floor tries from the
	 * seed at the gaps to the first band members OUTSIDE the cluster. Pure.
	 * The caller applies alternatives_to() and longer_than() to the result,
	 * as it does to the first look.
	 *
	 * @since 1.2.37
	 * @param array        $payments        The sorted payment rows.
	 * @param int[]        $band            Same-amount indices, seed first.
	 * @param int[]        $cluster         The sub-floor cluster's indices (seed included).
	 * @param int[]        $candidates      Cycle lengths already tried from the seed.
	 * @param int          $min_occurrences Minimum unrefunded members.
	 * @return array Above-floor tries from the seed at the new candidates, unguarded.
	 */
	private static function second_look_tries( array $payments, array $band, array $cluster, array $candidates, $min_occurrences ) {
		$utc  = self::utc(); // Not a parameter: the tree's five-parameter ceiling (test-parameter-tails-db.php).
		$rest = array_merge( array( $band[0] ), array_values( array_diff( $band, $cluster ) ) );
		if ( count( $rest ) < $min_occurrences ) {
			return array();
		}
		$more  = array_diff( self::candidate_intervals( $payments, $rest, $utc ), $candidates );
		$tries = array();
		foreach ( self::tries_for( $payments, $band, $more, $min_occurrences, $utc ) as $try ) {
			if ( ! $try['below'] ) {
				$tries[] = $try;
			}
		}
		return $tries;
	}

	/**
	 * How long a chain the charges behind a sub-floor cluster form on their
	 * own, seeded from the first of them. Pure.
	 *
	 * An alternative to consuming the cluster must be LONGER than this, or
	 * the seed is not that plan's first charge but a subsample of it, or a
	 * stray bolted onto its front. Ten dailies then a weekly plan gave the
	 * seed gaps of 14, 21 and 28 to the weekly charges, never 7, so a
	 * fortnightly [seed, 1st, 3rd] cleared the floor at half the plan's
	 * MRR; three strays before a separate monthly plan gave a first-look
	 * [seed, 1st, 2nd] that split the plan. Both looks read this bar. A plan
	 * too short to chain leaves the bar at zero, so any above-floor
	 * alternative passes.
	 *
	 * @since 1.2.37
	 * @param array $payments        The sorted payment rows.
	 * @param int[] $band            Same-amount indices, seed first.
	 * @param int[] $cluster         The sub-floor cluster's indices (seed included).
	 * @param int   $min_occurrences Minimum unrefunded members.
	 * @return int Members in the longest above-floor chain, or 0.
	 */
	private static function plan_length_behind( array $payments, array $band, array $cluster, $min_occurrences ) {
		$utc       = self::utc();
		$plan_band = array_values( array_diff( $band, $cluster ) );
		if ( count( $plan_band ) < $min_occurrences ) {
			return 0; // Nothing behind the cluster can chain (and candidate_intervals() needs a member).
		}
		$plan_len = 0;
		foreach ( self::tries_for( $payments, $plan_band, self::candidate_intervals( $payments, $plan_band, $utc ), $min_occurrences, $utc ) as $try ) {
			if ( ! $try['below'] ) {
				$plan_len = max( $plan_len, count( $try['idx'] ) );
			}
		}
		return $plan_len;
	}

	/**
	 * The zone every gap is measured in. Memoised for the process: a
	 * DateTimeZone has no state a test or a filter can change, so this is not
	 * the recorded process-lifetime-static landmine (that is about values a
	 * later test expects to have moved).
	 *
	 * @since 1.2.37
	 * @return DateTimeZone
	 */
	private static function utc() {
		static $utc = null;
		if ( null === $utc ) {
			$utc = new DateTimeZone( 'UTC' );
		}
		return $utc;
	}

	/**
	 * The tries with more members than $plan_len. Pure.
	 *
	 * @since 1.2.37
	 * @param array $tries    Tries, each with an 'idx' list.
	 * @param int   $plan_len The bar from plan_length_behind().
	 * @return array
	 */
	private static function longer_than( array $tries, $plan_len ) {
		$kept = array();
		foreach ( $tries as $try ) {
			if ( count( $try['idx'] ) > $plan_len ) {
				$kept[] = $try;
			}
		}
		return $kept;
	}

	/**
	 * The tries that are genuine alternatives to a sub-floor cluster. Pure.
	 *
	 * A subsample of the cluster (every other five-day charge read as a
	 * ten-day cycle) is the same cluster, not an alternative. An alternative
	 * shares only the seed with it.
	 *
	 * @since 1.2.37
	 * @param array $tries   Tries, each with an 'idx' list.
	 * @param int[] $cluster The sub-floor cluster's indices (seed included).
	 * @return array The tries sharing at most one index with the cluster.
	 */
	private static function alternatives_to( array $tries, array $cluster ) {
		$alternatives = array();
		foreach ( $tries as $try ) {
			if ( count( array_intersect( $try['idx'], $cluster ) ) <= 1 ) {
				$alternatives[] = $try;
			}
		}
		return $alternatives;
	}

	/**
	 * The best of a list of chain tries by score_better(). Pure.
	 *
	 * @since 1.2.37
	 * @param array $tries Non-empty list of ['idx' => int[], 'score' => array].
	 * @return array The winning try.
	 */
	private static function best_try( array $tries ) {
		$best = null;
		foreach ( $tries as $try ) {
			if ( null === $best || self::score_better( $try['score'], $best['score'] ) ) {
				$best = $try;
			}
		}
		return $best;
	}

	/**
	 * How many of a chain's members are unrefunded. Pure.
	 *
	 * @since 1.2.37
	 * @param array $payments The sorted payment rows chain_payments() received.
	 * @param int[] $indices  Indices into $payments.
	 * @return int
	 */
	private static function count_unrefunded( array $payments, array $indices ) {
		$n = 0;
		foreach ( $indices as $idx ) {
			if ( empty( $payments[ $idx ]['is_refunded'] ) ) {
				$n++;
			}
		}
		return $n;
	}

	/**
	 * Distinct candidate cycle lengths (days): gaps from the band's first member to
	 * each of the next few members (covers the real interval AND any interleaved
	 * half-interval). Pure.
	 *
	 * @since 1.1.0
	 */
	private static function candidate_intervals( array $payments, array $band, DateTimeZone $utc ) {
		$first = new DateTime( $payments[ $band[0] ]['payment_date'], $utc );
		$cands = array();
		$limit = min( 5, count( $band ) );
		for ( $k = 1; $k < $limit; $k++ ) {
			$d = (int) $first->diff( new DateTime( $payments[ $band[ $k ] ]['payment_date'], $utc ) )->days;
			if ( $d >= 1 ) {
				$cands[ $d ] = true;
			}
		}
		return array_keys( $cands );
	}

	/**
	 * Build a chain over $band at a candidate cadence with a CAPPED acceptance window.
	 * Returns the chain's band-index list. Pure.
	 *
	 * Window: [expected - early_grace_days($cand), expected + capped_grace], where
	 * capped_grace = min( late_grace_days($cand), $cand - early_grace_days($cand) - 1 )
	 * so that for short cycles consecutive billing slots stay distinguishable
	 * (B8 caveat). The early bound is interval-aware (task 19b) so it absorbs
	 * natural calendar month-length variance instead of a flat constant.
	 *
	 * @since 1.1.0
	 */
	private static function build_chain( array $payments, array $band, $cand, DateTimeZone $utc ) {
		$cand       = (int) $cand;
		$early_days = self::early_grace_days( $cand );
		$grace      = min( self::late_grace_days( $cand ), max( 0, $cand - $early_days - 1 ) );
		$chain = array( $band[0] );
		try {
			$expected = ( new DateTime( $payments[ $band[0] ]['payment_date'], $utc ) )->modify( "+{$cand} days" );
			for ( $k = 1; $k < count( $band ); $k++ ) {
				$idx   = $band[ $k ];
				$dt    = new DateTime( $payments[ $idx ]['payment_date'], $utc );
				$early = ( clone $expected )->modify( '-' . $early_days . ' days' );
				$lateb = ( clone $expected )->modify( "+{$grace} days" );
				if ( $dt < $early ) {
					continue; // off-cadence early — leave for the next seed.
				}
				if ( $dt <= $lateb ) {
					// The first band member in the window takes the slot, refunded
					// or not: a refunded charge re-charged days later keeps the
					// slot and the re-charge is a one-off (no MRR moves). A rule
					// handing the slot to the re-charge was tried in 1.2.37 and
					// withdrawn; docs/OPEN-ITEMS.md records why.
					$chain[]  = $idx;
					$expected = ( clone $dt )->modify( "+{$cand} days" );
					continue;
				}
				break; // gap beyond capped grace — chain ends (lifecycle boundary).
			}
		} catch ( Exception $e ) {
			return array( $band[0] );
		}
		return $chain;
	}

	/**
	 * Score a chain by REGULARITY first (mean absolute gap deviation from the median,
	 * in days), then length, then smaller interval. Pure.
	 *
	 * @since 1.1.0
	 * @return array{dev:float,len:int,interval:int}
	 */
	private static function score_chain( array $payments, array $chain_idx, DateTimeZone $utc ) {
		$interval = self::infer_interval_days( $payments, $chain_idx, $utc );
		$gaps = array();
		$prev = null;
		foreach ( $chain_idx as $idx ) {
			$dt = new DateTime( $payments[ $idx ]['payment_date'], $utc );
			if ( null !== $prev ) {
				$gaps[] = (int) $prev->diff( $dt )->days;
			}
			$prev = $dt;
		}
		$dev = 0.0;
		if ( $gaps ) {
			$sorted = $gaps;
			sort( $sorted );
			$c = count( $sorted );
			$median = ( 0 === $c % 2 )
				? ( $sorted[ $c / 2 - 1 ] + $sorted[ $c / 2 ] ) / 2
				: $sorted[ (int) floor( $c / 2 ) ];
			foreach ( $gaps as $g ) {
				$dev += abs( $g - $median );
			}
			$dev /= count( $gaps );
		}
		return array( 'dev' => $dev, 'len' => count( $chain_idx ), 'interval' => $interval );
	}

	/**
	 * "Is $a a better score than $b": regularity (within a 0.5-day epsilon), then a
	 * longer chain (defeats subsampled every-other-cycle chains), then a smaller
	 * interval (determinism). Pure.
	 *
	 * @since 1.1.0
	 */
	private static function score_better( array $a, array $b ) {
		$eps = 0.5; // days
		if ( $a['dev'] < $b['dev'] - $eps ) { return true; }
		if ( $a['dev'] > $b['dev'] + $eps ) { return false; }
		if ( $a['len'] !== $b['len'] ) { return $a['len'] > $b['len']; }
		return $a['interval'] < $b['interval'];
	}

	/**
	 * Median consecutive day-gap across a set of indices. Pure.
	 *
	 * @since 1.1.0
	 */
	private static function infer_interval_days( array $payments, array $indices, DateTimeZone $utc ) {
		$gaps = array();
		$prev = null;
		foreach ( $indices as $idx ) {
			$dt = new DateTime( $payments[ $idx ]['payment_date'], $utc );
			if ( null !== $prev ) {
				$gaps[] = (int) $prev->diff( $dt )->days;
			}
			$prev = $dt;
		}
		if ( empty( $gaps ) ) {
			return 0;
		}
		sort( $gaps );
		$c = count( $gaps );
		return ( 0 === $c % 2 )
			? (int) round( ( $gaps[ $c / 2 - 1 ] + $gaps[ $c / 2 ] ) / 2 )
			: $gaps[ (int) floor( $c / 2 ) ];
	}

	/**
	 * Partition a chain's payments into frozen (linked to a cancelled detected row,
	 * never moved) and free (unlinked, or linked to an active detected row). Pure.
	 *
	 * @since 1.1.0
	 * @param int[] $chain_pids Payment ids in the chain.
	 * @param array $linkage    payment_id => ['sub_id'=>?int,'status'=>?string,'source'=>?string].
	 * @return array{frozen:int[],free:int[],active_sub_ids:int[]}
	 */
	public static function partition_payments( array $chain_pids, array $linkage ) {
		$frozen = array();
		$free   = array();
		$active = array();
		foreach ( $chain_pids as $pid ) {
			$pid  = (int) $pid;
			$info = isset( $linkage[ $pid ] ) ? $linkage[ $pid ] : array( 'sub_id' => null, 'status' => null, 'source' => null );
			$is_detected  = ( SadAnalytics_Subscription_Source::DETECTED === $info['source'] );
			$is_cancelled = ( SadAnalytics_Subscription_Status::CANCELLED === $info['status'] );
			if ( $is_detected && $is_cancelled ) {
				$frozen[] = $pid;
				continue;
			}
			$free[] = $pid;
			if ( $is_detected && ! $is_cancelled && $info['sub_id'] ) {
				$active[ (int) $info['sub_id'] ] = true;
			}
		}
		return array(
			'frozen'         => $frozen,
			'free'           => $free,
			'active_sub_ids' => array_keys( $active ),
		);
	}

	/**
	 * Decide done-state + next cursor after a batch of customer IDs.
	 * Fewer IDs than the limit means the eligible set is exhausted.
	 *
	 * @since 1.1.0
	 * @param int[] $customer_ids Customer IDs processed this batch (ascending).
	 * @param int   $limit        Requested batch size.
	 * @param int   $prev_cursor  Cursor before this batch (returned when empty).
	 * @return array { done: bool, cursor: int }
	 */
	public static function advance_cursor( array $customer_ids, int $limit, int $prev_cursor = 0 ): array {
		if ( empty( $customer_ids ) ) {
			return array(
				'done'   => true,
				'cursor' => $prev_cursor,
			);
		}
		$last = (int) end( $customer_ids );
		return array(
			'done'   => count( $customer_ids ) < $limit,
			'cursor' => $last,
		);
	}

	// -------------------------------------------------------------------------
	// Detection entry point.
	// -------------------------------------------------------------------------

	/**
	 * Flip stale active detected subscriptions to cancelled (B1), and hard-delete
	 * active detected rows the detector would refuse to build today (safety
	 * net). Runs after bulk_write().
	 *
	 * The safety net removes, without a churn event, any active detected row
	 * that has no unrefunded payment linked (the original zero-payment case,
	 * widened to rows whose payments were all refunded) or whose stored interval
	 * is_below_interval_floor(). Both shapes are rows the detector would not
	 * build from their payments today: rows built before the matching rule
	 * existed, and rows whose every payment was refunded after detection.
	 * Detection itself never revisits them:
	 * bulk_write() reconciles by payment set, so a chain that is no longer
	 * built is a no-op there, and without this net such a row would sit active
	 * until the lapse threshold flipped it to cancelled and recorded churn that
	 * never happened. Their payments are unlinked by supersede_rows().
	 *
	 * The lapse date still runs from the last payment of ANY refund state: a
	 * refunded renewal shows the customer is on the cadence, and measuring
	 * from the last unrefunded one (the first cut) would have cancelled a row
	 * with a partly refunded latest renewal weeks before its next was due.
	 *
	 * @since 1.1.0
	 * @since 1.2.37 Rows with no unrefunded payment, and rows under the
	 *               interval floor, are removed by the safety net.
	 * @param int $provider_id Provider row ID.
	 * @return int Number of rows flipped to cancelled.
	 */
	public static function sweep_lapsed( $provider_id ) {
		global $wpdb;
		$now_ts  = strtotime( sadanalytics_now_utc() . ' UTC' );
		$now_str = sadanalytics_now_utc();
		$subs    = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$pays    = SadAnalytics_DB_Helper::table( 'payments' );

		// Active detected rows + MAX(payment_date) of ALL their linked payments
		// (the lapse date) + how many of those are unrefunded (zero is the
		// safety net's refund case; a LEFT JOIN with no payments sums to NULL,
		// hence the COALESCE). The NULL last_pd check below is not redundant
		// with live_count: payment_date is nullable, so a row whose linked
		// charges all lack a date has a live_count and no last_pd.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.id, s.provider_subscription_id, s.interval_days,
			        MAX(p.payment_date) AS last_pd,
			        COALESCE(SUM(p.is_refunded = 0), 0) AS live_count
			   FROM %i s
			   LEFT JOIN %i p ON p.subscription_id = s.id
			  WHERE s.provider_id = %d AND s.source = %s AND s.status = %s
			  GROUP BY s.id, s.provider_subscription_id, s.interval_days",
			$subs, $pays, $provider_id, SadAnalytics_Subscription_Source::DETECTED, SadAnalytics_Subscription_Status::ACTIVE
		), ARRAY_A );

		// Collect the lapsed + safety-net rows, then flush each set in one
		// statement. The three id sets are disjoint (a row is deleted, or
		// lapsed, or neither) and nothing here reads a row it just wrote, so the
		// batched flush reproduces the per-row outcome exactly.
		$delete_ids    = array(); // Safety-net rows -> hard-delete, no churn event.
		$cancel_at     = array(); // sub_id => cancelled_at (drives the CASE-WHEN UPDATE).
		$cancel_events = array(); // Bulk cancellation-event rows.

		foreach ( (array) $rows as $r ) {
			$sub_id = (int) $r['id'];
			if ( null === $r['last_pd'] || 0 === (int) $r['live_count'] || self::is_below_interval_floor( $r['interval_days'] ) ) {
				$delete_ids[] = $sub_id;
				continue;
			}
			$last_ts = strtotime( $r['last_pd'] . ' UTC' );
			if ( ! self::is_lapsed( $last_ts, (int) $r['interval_days'], $now_ts ) ) {
				continue;
			}
			$cancelled_at         = gmdate( 'Y-m-d H:i:s', $last_ts + ( (int) $r['interval_days'] * DAY_IN_SECONDS ) );
			$cancel_at[ $sub_id ] = $cancelled_at;
			$cancel_events[]      = self::cancelled_event_row( $provider_id, $sub_id, (string) $r['provider_subscription_id'], $cancelled_at, $now_str );
		}

		// One accumulated supersede for every safety-net row.
		if ( ! empty( $delete_ids ) ) {
			self::supersede_rows( $delete_ids );
		}

		// One CASE-WHEN cancel UPDATE (per-row cancelled_at) + chunked bulk event INSERT.
		if ( ! empty( $cancel_at ) ) {
			self::bulk_cancel_lapsed( $subs, $cancel_at, $now_str );
			self::bulk_insert_events( $cancel_events );
		}

		return count( $cancel_at );
	}

	/**
	 * Bulk-insert subscription-event rows, chunked at CASE_WHEN_BATCH_SIZE to
	 * stay under max_allowed_packet on large detect runs (the same guardrail the
	 * CASE-WHEN updates use). Single source for the two detector event flushes.
	 *
	 * @since 1.2.7
	 * @param array $rows Column => value event rows for SadAnalytics_DB_Helper::bulk_insert().
	 * @return int|WP_Error 0 on success, WP_Error on the first failing chunk.
	 */
	private static function bulk_insert_events( array $rows ) {
		if ( empty( $rows ) ) {
			return 0;
		}
		$table = SadAnalytics_DB_Helper::table( 'subscription_events' );
		foreach ( array_chunk( $rows, self::CASE_WHEN_BATCH_SIZE ) as $chunk ) {
			$result = SadAnalytics_DB_Helper::bulk_insert( $chunk, $table );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return 0;
	}

	/**
	 * Flip a set of lapsed detected rows to cancelled in one chunked CASE-WHEN
	 * UPDATE. status/cancellation_reason/updated_at are constant across the set;
	 * only cancelled_at varies per row, so it becomes the CASE arm. Best-effort
	 * (sweep_lapsed runs outside the reconciliation transaction, matching the
	 * pre-batch per-row update which also ignored the write result).
	 *
	 * @since 1.2.7
	 * @param string $table     Full subscriptions table name.
	 * @param array  $cancel_at sub_id => cancelled_at MySQL datetime.
	 * @param string $now_str   Current UTC MySQL datetime.
	 * @return void
	 */
	private static function bulk_cancel_lapsed( $table, array $cancel_at, $now_str ) {
		global $wpdb;

		foreach ( array_chunk( $cancel_at, self::CASE_WHEN_BATCH_SIZE, true ) as $chunk ) {
			$args = array( SadAnalytics_Subscription_Status::CANCELLED );
			foreach ( $chunk as $id => $at ) {
				$args[] = (int) $id;
				$args[] = $at;
			}
			$args[] = SadAnalytics_Subscription_Status::REASON_LAPSED;
			$args[] = $now_str;
			$ids    = array_map( 'intval', array_keys( $chunk ) );

			// One CASE arm per row: the arms bind the (sub id, cancelled_at) pairs above.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i
				SET status = %s,
				    cancelled_at = CASE id ' . implode( ' ', array_fill( 0, count( $chunk ), 'WHEN %d THEN %s' ) ) . ' END,
				    cancellation_reason = %s,
				    updated_at = %s
				WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
					array_values( array_merge( array( $table ), $args, $ids ) )
				)
			);
		}
	}

	/**
	 * Sum a bulk_write() result into a running totals array, initialising any
	 * missing keys to 0. Operates over the four real bulk_write stat keys.
	 *
	 * Exposed as public so the post-sync orchestrator (SadAnalytics_Post_Sync) can
	 * normalise the finalize-step stats without duplicating the key list here.
	 *
	 * @since 1.1.0
	 * @access public
	 * @param array $totals Running totals (may be empty).
	 * @param array $result A single bulk_write() stats array.
	 * @return array Merged totals with all four count keys present.
	 */
	public static function merge_stats( array $totals, array $result ) {
		$keys = array( 'patterns_inserted', 'patterns_updated', 'patterns_skipped', 'patterns_written' );
		foreach ( $keys as $key ) {
			$totals[ $key ] = ( isset( $totals[ $key ] ) ? (int) $totals[ $key ] : 0 ) + ( isset( $result[ $key ] ) ? (int) $result[ $key ] : 0 );
		}
		return $totals;
	}

	/**
	 * Process one resumable slice of detection: a window of distinct eligible
	 * customers. Each customer window is grouped + written in its own transaction,
	 * looping windows until the wall-clock deadline is reached or the eligible set
	 * is exhausted. sweep_lapsed() is the CALLER's responsibility once done.
	 *
	 * Returns { done: bool, cursor: int, stats: array } on success — stats carries
	 * the four bulk_write keys summed across the processed windows (plus
	 * status='disabled' when detection is off). Returns WP_Error on DB/hard-cap
	 * failure (the failed window's transaction rolls back; the caller reports it).
	 *
	 * @since 1.1.0
	 * @param int   $provider_id Provider row ID.
	 * @param int   $cursor      Last customer_id processed (0 to start).
	 * @param float $deadline    microtime(true) wall-clock deadline.
	 * @return array|WP_Error { done, cursor, stats } or WP_Error.
	 */
	public static function detect_batch( $provider_id, $cursor, $deadline ) {
		$provider_id = (int) $provider_id;
		$cursor      = (int) $cursor;

		if ( ! sadanalytics()->get_setting( self::SETTING_ENABLED, true ) ) {
			return array(
				'done'   => true,
				'cursor' => $cursor,
				'stats'  => array( 'status' => 'disabled' ),
			);
		}

		$min_occurrences = max( 2, (int) apply_filters( 'sadanalytics_pattern_min_occurrences', self::MIN_OCCURRENCES ) );
		$tombstones      = SadAnalytics_Model_Pattern_Ignore::find_signatures( $provider_id );

		/**
		 * Filters the number of distinct customers processed per resumable batch.
		 *
		 * @since 1.1.0
		 * @param int $limit Customer batch size. Default DETECT_CUSTOMER_BATCH.
		 */
		$limit = max( 1, (int) apply_filters( 'sadanalytics_detect_customer_batch', self::DETECT_CUSTOMER_BATCH ) );

		$totals = array();

		do {
			$customer_ids = self::fetch_eligible_customer_ids( $provider_id, $min_occurrences, $cursor, $limit );
			if ( empty( $customer_ids ) ) {
				return array(
					'done'   => true,
					'cursor' => $cursor,
					'stats'  => $totals,
				);
			}

			// Per-window grouping uses a fresh wall-clock start so a single window's
			// soft-warn / hard-cap timing checks measure that window only.
			$window_start = microtime( true );
			$build        = self::fetch_and_group_for_customers( $provider_id, $min_occurrences, $tombstones, $window_start, $customer_ids );
			if ( is_wp_error( $build ) ) {
				return $build;
			}

			if ( ! empty( $build ) ) {
				$result = SadAnalytics_DB_Helper::transaction( function () use ( $build, $provider_id ) {
					return self::bulk_write( $build, $provider_id, microtime( true ) );
				} );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$totals = self::merge_stats( $totals, $result );
			}

			$adv    = self::advance_cursor( $customer_ids, $limit, $cursor );
			$cursor = $adv['cursor'];
			if ( $adv['done'] ) {
				return array(
					'done'   => true,
					'cursor' => $cursor,
					'stats'  => $totals,
				);
			}
		} while ( microtime( true ) < $deadline );

		return array(
			'done'   => false,
			'cursor' => $cursor,
			'stats'  => $totals,
		);
	}

	/**
	 * Run pattern detection for a provider and write synthetic subscription rows.
	 *
	 * Invoked by SadAnalytics_Post_Sync (the `detect` stage) via detect_batch(), which
	 * runs as a resumable Action Scheduler action. Each call processes one batch
	 * and reschedules itself until detection is complete, then the orchestrator
	 * advances to the next stage (metrics). The batch boundary is invisible to
	 * callers (identical detected rows, same return shape, same hook contract as
	 * the pre-batch implementation). The Action Scheduler worker context sets
	 * set_time_limit(0), so the 5-minute hard cap is a safety net only.
	 *
	 * NOTE: No production caller — the async post-sync pipeline uses
	 * detect_batch(). Retained for dev/test and the reconciliation tooling.
	 *
	 * Returns an assoc array of stats on success, or WP_Error on hard-cap abort.
	 * When pattern_detection_enabled is false, returns early with ['status' => 'disabled'].
	 *
	 * @since 1.0.0
	 * @param int $provider_id Provider row ID to scan.
	 * @return array|WP_Error Stats array or WP_Error on failure.
	 */
	public static function detect_all( $provider_id ) {
		$provider_id = (int) $provider_id;
		$start       = microtime( true );

		// Run every eligible customer window in one call (no time-slicing here).
		$batch = self::detect_batch( $provider_id, 0, PHP_INT_MAX );

		if ( is_wp_error( $batch ) ) {
			/**
			 * Fires when pattern detection fails (hard cap or DB error).
			 *
			 * @since 1.0.0
			 * @param array $context Error context: 'error', 'elapsed_seconds'.
			 * @param int   $provider_id Provider ID.
			 */
			do_action( 'sadanalytics_pattern_detection_failed', array(
				'error'           => $batch->get_error_message(),
				'elapsed_seconds' => round( microtime( true ) - $start, 2 ),
			), $provider_id );
			return $batch;
		}

		$stats = isset( $batch['stats'] ) && is_array( $batch['stats'] ) ? $batch['stats'] : array();

		// Disabled — preserve the original early-exit payload + hook.
		if ( isset( $stats['status'] ) && 'disabled' === $stats['status'] ) {
			$skipped = array(
				'patterns_inserted' => 0,
				'patterns_updated'  => 0,
				'patterns_skipped'  => 0,
				'patterns_written'  => 0,
				'status'            => 'disabled',
			);
			/**
			 * Fires when pattern detection completes (including when disabled or nothing to write).
			 *
			 * Always fires with the same key set:
			 *   patterns_inserted int   — rows newly inserted.
			 *   patterns_updated  int   — existing rows updated.
			 *   patterns_skipped  int   — chains that were no-ops (dead/frozen).
			 *   patterns_written  int   — total rows touched (inserted + updated).
			 *   status            string — present only on early-exit paths ('disabled', 'nothing_to_write').
			 *
			 * @since 1.0.0
			 * @param array $stats       Summary stats array (see above).
			 * @param int   $provider_id Provider ID.
			 */
			do_action( 'sadanalytics_pattern_detection_completed', $skipped, $provider_id );
			return $skipped;
		}

		// Normalise the four count keys (a no-write run leaves $stats empty).
		$result = self::merge_stats( array(), $stats );

		// Nothing written across all windows — preserve the 'nothing_to_write' payload.
		if ( 0 === $result['patterns_inserted'] && 0 === $result['patterns_updated'] && 0 === $result['patterns_written'] && 0 === $result['patterns_skipped'] ) {
			$result['status'] = 'nothing_to_write';
			do_action( 'sadanalytics_pattern_detection_completed', $result, $provider_id );
			return $result;
		}

		// B1 — lapse sweep runs after the reconciliation commit(s), before metrics.
		self::sweep_lapsed( $provider_id );

		/**
		 * Fires once after all detected patterns have been written successfully.
		 * See the 'disabled' path above for the full payload documentation.
		 *
		 * @since 1.0.0
		 * @param array $stats       Summary stats: patterns_inserted, patterns_updated, patterns_skipped, patterns_written.
		 * @param int   $provider_id Provider ID.
		 */
		do_action( 'sadanalytics_pattern_detection_completed', $result, $provider_id );
		return $result;
	}

	// -------------------------------------------------------------------------
	// Private: data fetch + in-memory grouping (outside transaction).
	// -------------------------------------------------------------------------

	/**
	 * Fetch + group eligible payments, optionally SCOPED to a set of customer IDs.
	 *
	 * When $customer_ids is empty this is the whole-provider scan, which has no
	 * production caller: detect_batch() returns before the call when it has no ids
	 * (kept, and covered by tests/integration/test-sql-coverage-detector-db.php).
	 * When non-empty, an `AND p.customer_id IN (...)` clause
	 * is added to the OUTER WHERE — the eligibility subquery stays BYTE-IDENTICAL, so
	 * the union of all batches' eligible sets equals the unscoped eligible set. All
	 * bucketing (per customer|currency), native-source exclusion, chain_payments(),
	 * tombstone filtering, and the soft-warn / hard-cap timing checks are preserved.
	 *
	 * Refunds (1.2.37). The eligibility subquery counts only UNREFUNDED
	 * payments, so a customer needs $min_occurrences of them; the outer scan
	 * keeps refunded rows and passes `is_refunded` through, because
	 * chain_payments() needs them in the cadence while refusing to seed from
	 * them or count them (the adjudication is in tries_for()'s docblock). The
	 * subquery's condition is a consistency twin of the grouper's minimum (a
	 * wrongly eligible customer still yields no chain), kept so eligibility
	 * means the same thing here and in fetch_eligible_customer_ids().
	 *
	 * @since 1.1.0
	 * @since 1.2.37 Refunded payments excluded from eligibility and carried
	 *               through the scan.
	 * @param int   $provider_id     Provider ID.
	 * @param int   $min_occurrences Minimum payments to qualify.
	 * @param array $tombstones      Signature hashmap from find_signatures().
	 * @param float $start           microtime(true) at entry.
	 * @param int[] $customer_ids    Customer IDs to scope to (empty = whole provider).
	 * @return array|WP_Error Grouped pattern build list, or WP_Error on hard cap.
	 */
	private static function fetch_and_group_for_customers( $provider_id, $min_occurrences, array $tombstones, $start, array $customer_ids ) {
		global $wpdb;

		// Guest charges (no customer) are stored with customer_id = 0 (see
		// SadAnalytics_Model_Payment). They must never be grouped into a detected
		// subscription: the unscoped path ($customer_ids empty) would otherwise
		// chain unrelated same-amount guest payments into a false sub on
		// customer 0 and inflate MRR. Both the eligibility subquery and the outer
		// scan therefore exclude customer_id = 0. The production batch path is
		// already protected by its keyset cursor (customer_id > cursor, starting 0).
		//
		// The statement is written out once per shape, the whole provider and a
		// list of customers. Both bind these three tables and five values first,
		// in this order; the scoped shape binds the customer ids after them. The two
		// literals must stay identical apart from the customer-id term of the outer
		// WHERE (tests/test-sql-seams-detector.php holds them to that).
		$args = array(
			SadAnalytics_DB_Helper::table( 'payments' ),
			SadAnalytics_DB_Helper::table( 'subscriptions' ),
			SadAnalytics_DB_Helper::table( 'payments' ),
			$provider_id,
			SadAnalytics_Payment_Status::SUCCEEDED,
			$min_occurrences,
			$provider_id,
			SadAnalytics_Payment_Status::SUCCEEDED,
		);

		if ( empty( $customer_ids ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- eight placeholders and the eight values in $args; the sniff counts the one array as one replacement.
					'SELECT p.customer_id,
		        p.id AS payment_id,
		        p.amount AS amount_cents,
		        p.currency,
		        p.payment_date,
		        p.is_refunded,
		        p.subscription_id,
		        p.is_subscription_payment,
		        s.source AS sub_source
		   FROM %i p
		   LEFT JOIN %i s
		          ON p.subscription_id = s.id
		  INNER JOIN (
		      SELECT customer_id, currency
		        FROM %i
		       WHERE provider_id = %d
		         AND status = %s
		         AND is_refunded = 0
		         AND customer_id > 0
		       GROUP BY customer_id, currency
		      HAVING COUNT(*) >= %d
		  ) elig ON elig.customer_id = p.customer_id AND elig.currency = p.currency
		  WHERE p.provider_id = %d
		    AND p.status = %s
		    AND p.customer_id > 0
		  ORDER BY p.customer_id ASC, p.currency ASC, p.payment_date ASC, p.id ASC',
					$args
				),
				ARRAY_A
			);
		} else {
			$customer_ids = array_map( 'intval', $customer_ids );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT p.customer_id,
		        p.id AS payment_id,
		        p.amount AS amount_cents,
		        p.currency,
		        p.payment_date,
		        p.is_refunded,
		        p.subscription_id,
		        p.is_subscription_payment,
		        s.source AS sub_source
		   FROM %i p
		   LEFT JOIN %i s
		          ON p.subscription_id = s.id
		  INNER JOIN (
		      SELECT customer_id, currency
		        FROM %i
		       WHERE provider_id = %d
		         AND status = %s
		         AND is_refunded = 0
		         AND customer_id > 0
		       GROUP BY customer_id, currency
		      HAVING COUNT(*) >= %d
		  ) elig ON elig.customer_id = p.customer_id AND elig.currency = p.currency
		  WHERE p.provider_id = %d
		    AND p.status = %s
		    AND p.customer_id > 0 AND p.customer_id IN (' . implode( ', ', array_fill( 0, count( $customer_ids ), '%d' ) ) . ')
		  ORDER BY p.customer_id ASC, p.currency ASC, p.payment_date ASC, p.id ASC',
					array_values( array_merge( $args, $customer_ids ) )
				),
				ARRAY_A
			);
		}

		if ( ! is_array( $rows ) ) {
			return array();
		}

		// Soft warning check.
		$elapsed = microtime( true ) - $start;
		if ( $elapsed >= self::SOFT_WARN_SECONDS ) {
			sadanalytics_debug_log( sprintf( 'SadAnalytics_Pattern_Detector: soft warning — %.1fs elapsed after payment fetch for provider %d.', $elapsed, $provider_id ) );
		}
		if ( $elapsed >= self::HARD_CAP_SECONDS ) {
			return new WP_Error( 'sadanalytics_pattern_hard_cap', __( 'Pattern detection exceeded the 5-minute hard cap during payment fetch.', 'sad-subscription-analytics' ) );
		}

		// Bucket by (customer_id|currency); EXCLUDE native-linked payments upstream
		// (PRESERVE INVARIANT — confirmed DETECTED->NATIVE subs stay immune to
		// re-detection; the frozen/free partition handles cancelled DETECTED rows only).
		$buckets = array();
		foreach ( $rows as $row ) {
			if ( SadAnalytics_Subscription_Source::NATIVE === $row['sub_source'] ) {
				continue;
			}
			$key            = (int) $row['customer_id'] . '|' . strtolower( (string) $row['currency'] );
			$buckets[ $key ][] = $row;
		}

		$build = array();
		foreach ( $buckets as $bucket_payments ) {
			if ( microtime( true ) - $start >= self::HARD_CAP_SECONDS ) {
				return new WP_Error( 'sadanalytics_pattern_hard_cap', __( 'Pattern detection exceeded the 5-minute hard cap during grouping.', 'sad-subscription-analytics' ) );
			}
			$customer_id = (int) $bucket_payments[0]['customer_id'];
			$currency    = (string) $bucket_payments[0]['currency'];

			foreach ( self::chain_payments( $bucket_payments, $min_occurrences ) as $chain ) {
				$sig = self::pattern_signature( $customer_id, $currency, $chain['amount_cents'] );
				if ( self::is_tombstoned( $sig, $chain['amount_cents'], $tombstones ) ) {
					continue;
				}
				$chain['customer_id'] = $customer_id;
				$chain['currency']    = $currency;
				$chain['signature']   = $sig;
				$build[]              = $chain;
			}
		}

		return $build;
	}

	/**
	 * Distinct eligible customer IDs above a cursor. Eligibility matches the
	 * synchronous path EXACTLY: per (customer_id, currency) HAVING COUNT >= n over
	 * succeeded, unrefunded payments. The keyset cursor (customer_id > $cursor,
	 * ORDER ASC, LIMIT) makes the scan resumable without LIMIT/OFFSET drift.
	 *
	 * @since 1.1.0
	 * @since 1.2.37 Refunded payments excluded, matching fetch_and_group_for_customers().
	 * @param int $provider_id     Provider ID.
	 * @param int $min_occurrences Minimum payments to qualify.
	 * @param int $cursor          Last customer_id processed (exclusive lower bound).
	 * @param int $limit           Maximum customer IDs to return.
	 * @return int[] Ascending customer IDs.
	 */
	private static function fetch_eligible_customer_ids( $provider_id, $min_occurrences, $cursor, $limit ) {
		global $wpdb;

		$payments = SadAnalytics_DB_Helper::table( 'payments' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT customer_id FROM (
				     SELECT customer_id, currency
				       FROM %i
				      WHERE provider_id = %d
				        AND status = %s
				        AND is_refunded = 0
				      GROUP BY customer_id, currency
				     HAVING COUNT(*) >= %d
				 ) elig
				 WHERE customer_id > %d
				 ORDER BY customer_id ASC
				 LIMIT %d",
				$payments,
				(int) $provider_id,
				SadAnalytics_Payment_Status::SUCCEEDED,
				(int) $min_occurrences,
				(int) $cursor,
				(int) $limit
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	// -------------------------------------------------------------------------
	// Private: bulk DB writes (inside transaction).
	// -------------------------------------------------------------------------

	/**
	 * Reconcile detected subscriptions against the freshly-grouped chains (B3).
	 *
	 * Called inside SadAnalytics_DB_Helper::transaction(). Returns stats array on success
	 * or WP_Error (which triggers ROLLBACK) on hard-cap or DB failure.
	 *
	 * Identity is the free/frozen payment-set partition, not a synthetic id:
	 *  - frozen  = payments linked to a CANCELLED detected row (a closed lifecycle);
	 *              never moved, so the re-insert/erase loop is impossible.
	 *  - free    = unlinked payments, or payments linked to an ACTIVE detected row.
	 * Each chain's free set either (a) is empty -> dead chain re-detected -> no-op,
	 * (b) has an active survivor row -> update it + relink its free payments, or
	 * (c) has no active survivor -> a new detected lifecycle over the free set.
	 *
	 * @since 1.0.0
	 * @param array $build       Chain build list from fetch_and_group_for_customers().
	 * @param int   $provider_id Provider ID.
	 * @param float $start       microtime(true) at detect_all() entry.
	 * @return array|WP_Error Stats or WP_Error.
	 */
	private static function bulk_write( array $build, $provider_id, $start ) {

		if ( ( microtime( true ) - $start ) >= self::HARD_CAP_SECONDS ) {
			return new WP_Error( 'sadanalytics_pattern_hard_cap', __( 'Pattern detection exceeded the 5-minute hard cap before bulk write.', 'sad-subscription-analytics' ) );
		}

		// q1 — batched linkage for every payment across all chains.
		$all_pids = array();
		foreach ( $build as $chain ) {
			foreach ( $chain['payment_ids'] as $pid ) {
				$all_pids[ (int) $pid ] = true;
			}
		}
		$all_pids = array_keys( $all_pids );
		$linkage  = self::load_payment_linkage( $provider_id, $all_pids );

		// q2 -- the provider's synthetic label set, loaded LAZILY on first use.
		//
		// ⚠⚠ LAZY, NOT UNCONDITIONAL, AND THAT IS THE WHOLE POINT OF THE CHANGE.
		// Only branch (c) below ("no active survivor -> new lifecycle") mints a
		// label. After the first detect run almost every chain takes branch (b),
		// so an unconditional load would make a MATURE install pay a QUERY per
		// window that the pre-task code never paid at all, on a provider whose
		// detected set is empty and whose answer is therefore always "none".
		// Replacing a per-chain query with a per-window one is only a win when a
		// chain actually needs it.
		// ⚠ NO ROW FIGURE HERE, ON PURPOSE. The one that stood here counted the
		// provider's SUBSCRIPTIONS, but existing_label_set() is scoped to the
		// synthetic prefix and can never load them: the same commit added the
		// scoping and wrote the figure the scoping falsified. The cost being
		// avoided is the QUERY, not the rows.
		$label_set = null;

		$now   = sadanalytics_now_utc();
		$stats = array(
			'patterns_inserted' => 0,
			'patterns_updated'  => 0,
			'patterns_skipped'  => 0,
			'patterns_written'  => 0,
		);

		// Deferred, batched writes flushed once after the loop. Payment ids are
		// globally disjoint across chains (chain_payments consumes each payment
		// exactly once), so the pid -> sub_id relink map is an order-independent
		// pure function and the created-event set is one row per new sub. The
		// row-level writes (insert / update-survivor / supersede) stay per-chain
		// and IN ORDER below, so every id-dependent read (relink/event consume
		// this chain's fresh insert_id) is unchanged.
		//
		// ⚠ unique_label() USED TO BE ONE OF THOSE ORDER-DEPENDENT READS -- it
		// queried the database per chain and therefore saw prior inserts. Task 60
		// replaced that with $label_set, which existing_label_set() loads at most
		// once per window (see its docblock -- it owns this fact and states it
		// more precisely than a copy here could), and which is MUTATED as each
		// label is minted, so the ordering guarantee is preserved in memory
		// instead of by a query. A read-only cache here would silently collide.
		$relink_map     = array(); // payment_id => target subscription_id.
		$created_events = array(); // Bulk created-event rows for new lifecycles.

		foreach ( $build as $chain ) {
			if ( ( microtime( true ) - $start ) >= self::HARD_CAP_SECONDS ) {
				return new WP_Error( 'sadanalytics_pattern_hard_cap', __( 'Pattern detection exceeded the 5-minute hard cap during reconciliation.', 'sad-subscription-analytics' ) );
			}
			$part = self::partition_payments( $chain['payment_ids'], $linkage );

			// (a) Free set empty -> dead chain re-detected -> no-op.
			if ( empty( $part['free'] ) ) {
				$stats['patterns_skipped']++;
				continue;
			}

			$earliest_free = self::earliest_payment_date( $part['free'], $linkage );
			$monthly       = self::monthly_amount_from_interval( $chain['amount_cents'], $chain['interval_days'] );
			$plan_name     = self::plan_name_from_payments( $part['free'], $linkage );

			if ( ! empty( $part['active_sub_ids'] ) ) {
				// (b) Active survivor = lowest id.
				$survivor = min( $part['active_sub_ids'] );
				$others   = array_diff( $part['active_sub_ids'], array( $survivor ) );

				$survivor_fields = array(
					'currency'       => $chain['currency'],
					'amount'         => $chain['amount_cents'],
					'interval_days'  => $chain['interval_days'],
					'interval_count' => $chain['interval_days'],
					'monthly_amount' => $monthly,
					'started_at'     => $earliest_free,
					'updated_at'     => $now,
				);
				// ONLY WHEN THIS CHAIN ACTUALLY HAS A NAME. Writing '' unconditionally
				// would blank a good existing name every time a chain's payments carry
				// none, and because the column is NOT NULL DEFAULT '' there is no null
				// available to mean "no opinion".
				if ( '' !== $plan_name ) {
					$survivor_fields['plan_name'] = $plan_name;
				}
				$updated = self::update_detected_row( $survivor, $survivor_fields );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
				foreach ( $part['free'] as $pid ) {
					$relink_map[ (int) $pid ] = $survivor;
				}
				if ( $others ) {
					$superseded = self::supersede_rows( $others );
					if ( is_wp_error( $superseded ) ) {
						return $superseded;
					}
				}
				self::fire_pattern_detected( $survivor, $chain, $provider_id );
				$stats['patterns_updated']++;
			} else {
				// (c) No active survivor -> new lifecycle over the free set.
				if ( null === $label_set ) {
					$label_set = self::existing_label_set( $provider_id );
				}
				$label  = self::unique_label( $label_set, $chain['customer_id'], $chain['currency'], $chain['amount_cents'], $earliest_free );
				$new_id = self::insert_detected_row( $provider_id, array(
					'customer_id'              => $chain['customer_id'],
					'provider_subscription_id' => $label,
					'status'                   => SadAnalytics_Subscription_Status::ACTIVE,
					'amount'                   => $chain['amount_cents'],
					'currency'                 => $chain['currency'],
					'interval_unit'            => 'day',
					'interval_count'           => $chain['interval_days'],
					'monthly_amount'           => $monthly,
					'interval_days'            => $chain['interval_days'],
					'source'                   => SadAnalytics_Subscription_Source::DETECTED,
					// plan_id is deliberately NOT set: compute_plan_breakdown() keys
					// MRR-by-plan on plan_id and skips '', so inventing one here would
					// move a published money figure as a side effect of naming a row.
					'plan_name'                => $plan_name,
					'started_at'               => $earliest_free,
					'created_at'               => $now,
					'updated_at'               => $now,
				) );
				if ( is_wp_error( $new_id ) ) {
					return $new_id;
				}
				foreach ( $part['free'] as $pid ) {
					$relink_map[ (int) $pid ] = $new_id;
				}
				$created_events[] = self::created_event_row( $provider_id, $new_id, $label, $earliest_free, $now );
				self::fire_pattern_detected( $new_id, $chain, $provider_id );
				$stats['patterns_inserted']++;
			}
			$stats['patterns_written']++;
		}

		// Flush the deferred writes once. Both target rows that already exist (the
		// per-chain inserts/updates ran in the loop above); disjoint tables +
		// disjoint keys make the order between them immaterial. Either failure
		// returns WP_Error, which rolls the whole reconciliation back.
		$relinked = self::flush_relinks( $relink_map, $start );
		if ( is_wp_error( $relinked ) ) {
			return $relinked;
		}
		if ( ! empty( $created_events ) ) {
			$inserted = self::bulk_insert_events( $created_events );
			if ( is_wp_error( $inserted ) ) {
				return $inserted;
			}
		}

		// NOTE: do NOT fire sadanalytics_pattern_detection_completed here — detect_all() fires it once.
		return $stats;
	}

	/**
	 * Fire the per-pattern sadanalytics_pattern_detected hook for a reconciled chain.
	 *
	 * @since 1.1.0
	 * @param int   $sub_id      Detected subscription row id.
	 * @param array $chain       Chain build row.
	 * @param int   $provider_id Provider ID.
	 * @return void
	 */
	private static function fire_pattern_detected( $sub_id, array $chain, $provider_id ) {
		/**
		 * Fires once per detected pattern after all DB writes within the transaction.
		 *
		 * Listeners that issue DB queries should use sadanalytics_pattern_detection_completed
		 * instead to avoid re-introducing N+1 patterns.
		 *
		 * @since 1.0.0
		 * @param array $payload     { subscription_id, occurrence_count, amount_cents, interval_days, first_payment_date, last_payment_date, customer_id }
		 * @param int   $provider_id Provider ID.
		 */
		do_action( 'sadanalytics_pattern_detected', array(
			'subscription_id'    => (int) $sub_id,
			'occurrence_count'   => count( $chain['payment_ids'] ),
			'amount_cents'       => (int) $chain['amount_cents'],
			'interval_days'      => (int) $chain['interval_days'],
			'first_payment_date' => $chain['first_payment_date'],
			'last_payment_date'  => $chain['last_payment_date'],
			'customer_id'        => (int) $chain['customer_id'],
		), (int) $provider_id );
	}

	/**
	 * Load each payment's subscription linkage in one batched SELECT.
	 *
	 * @since 1.1.0
	 * @param int   $provider_id Provider ID.
	 * @param int[] $pids        Payment ids.
	 * @return array payment_id => ['sub_id'=>?int,'status'=>?string,'source'=>?string,'payment_date'=>?string,'product_label'=>?string].
	 */
	private static function load_payment_linkage( $provider_id, array $pids ) {
		global $wpdb;

		if ( empty( $pids ) ) {
			return array();
		}

		$args = array_values(
			array_merge(
				array( SadAnalytics_DB_Helper::table( 'payments' ), SadAnalytics_DB_Helper::table( 'subscriptions' ), (int) $provider_id ),
				array_map( 'intval', $pids )
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.id AS payment_id,
				        p.payment_date,
				        p.product_label,
				        p.subscription_id,
				        s.status,
				        s.source
				   FROM %i p
				   LEFT JOIN %i s
				          ON p.subscription_id = s.id
				  WHERE p.provider_id = %d
				    AND p.id IN (' . implode( ', ', array_fill( 0, count( $pids ), '%d' ) ) . ')',
				$args
			),
			ARRAY_A
		);

		$linkage = array();
		foreach ( $pids as $pid ) {
			$linkage[ (int) $pid ] = array( 'sub_id' => null, 'status' => null, 'source' => null, 'payment_date' => null, 'product_label' => null );
		}
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$linkage[ (int) $row['payment_id'] ] = array(
					'sub_id'        => null !== $row['subscription_id'] ? (int) $row['subscription_id'] : null,
					'status'        => $row['status'],
					'source'        => $row['source'],
					'payment_date'  => $row['payment_date'],
					'product_label' => $row['product_label'],
				);
			}
		}
		return $linkage;
	}

	/**
	 * MIN(payment_date) among a chain's FREE payments (the lifecycle start). Pure —
	 * reads the payment dates already loaded by load_payment_linkage(), so no per-chain
	 * query runs inside the reconciliation transaction.
	 *
	 * @since 1.1.0
	 * @param int[] $free_pids Free payment ids.
	 * @param array $linkage   payment_id => [...,'payment_date'=>?string] from load_payment_linkage().
	 * @return string|null MySQL datetime of the earliest free payment.
	 */
	private static function earliest_payment_date( array $free_pids, array $linkage ) {
		$dates = array();
		foreach ( $free_pids as $pid ) {
			$pid = (int) $pid;
			if ( isset( $linkage[ $pid ]['payment_date'] ) && null !== $linkage[ $pid ]['payment_date'] ) {
				$dates[] = $linkage[ $pid ]['payment_date'];
			}
		}
		return empty( $dates ) ? null : min( $dates );
	}

	/**
	 * The plan name for a chain, taken from the labels its payments carry.
	 *
	 * ⚠ THE RULE IS "THE LATEST **LABELLED** PAYMENT WINS", which is not the
	 * same as "the label of the latest payment". They differ exactly when a
	 * chain is partly labelled -- every chain on a site that gains labelling
	 * mid-history -- and the second reading would let a later unlabelled charge
	 * silently blank a name an earlier one supplied.
	 *
	 * Latest rather than earliest is a CHOICE and both are defensible: latest
	 * means a renamed plan carries its subscription with it, which is what an
	 * admin doing the renaming expects to see. Stated here, once, because the
	 * alternative is equally arguable and the next reader will otherwise infer
	 * a rule from behaviour.
	 *
	 * ⚠ RETURNS '' AND NEVER NULL. plan_name is `VARCHAR(255) NOT NULL`, and
	 * $wpdb->insert writes a literal NULL for a PHP null, which MySQL rejects,
	 * which returns WP_Error, which rolls back the whole customer window and
	 * burns the detect stage's retries. A null here would not blank one name --
	 * it would stop pattern detection for the entire provider, on every run.
	 * Nothing between here and MySQL catches it: insert_detected_row()'s format
	 * map falls through to '%s' for any unlisted column.
	 *
	 * Pure -- reads only what load_payment_linkage() already fetched, so no
	 * per-chain query runs inside the reconciliation transaction. Mirrors
	 * earliest_payment_date() above, deliberately.
	 *
	 * @since 1.2.35
	 * @param array $free_pids Payment ids in this chain's free set.
	 * @param array $linkage   Map from load_payment_linkage().
	 * @return string Plan name, or '' when no payment carries one.
	 */
	private static function plan_name_from_payments( array $free_pids, array $linkage ) {
		$best_date  = null;
		$best_pid   = 0;
		$best_label = '';
		foreach ( $free_pids as $pid ) {
			$pid   = (int) $pid;
			$label = isset( $linkage[ $pid ]['product_label'] ) ? $linkage[ $pid ]['product_label'] : null;
			if ( ! is_string( $label ) || '' === $label ) {
				continue;
			}
			$date = isset( $linkage[ $pid ]['payment_date'] ) ? $linkage[ $pid ]['payment_date'] : null;
			if ( null === $date ) {
				continue;
			}
			// Ties broken on the higher payment id so two same-instant payments
			// cannot make the result depend on row order.
			if ( null === $best_date || $date > $best_date || ( $date === $best_date && $pid > $best_pid ) ) {
				$best_date  = $date;
				$best_pid   = $pid;
				$best_label = $label;
			}
		}
		return $best_label;
	}

	/**
	 * Update mutable fields on a surviving detected subscription row.
	 *
	 * @since 1.1.0
	 * @param int   $sub_id Subscription row id.
	 * @param array $fields Column => value map (currency, amount, interval_days, interval_count, monthly_amount, started_at, updated_at).
	 * @return null|WP_Error Null on success, WP_Error on DB failure.
	 */
	private static function update_detected_row( $sub_id, array $fields ) {
		global $wpdb;

		$formats = array(
			'currency'       => '%s',
			'amount'         => '%d',
			'interval_days'  => '%d',
			'interval_count' => '%d',
			'monthly_amount' => '%d',
			'plan_name'      => '%s',
			'started_at'     => '%s',
			'updated_at'     => '%s',
		);
		$ordered_formats = array();
		foreach ( $fields as $col => $val ) {
			$ordered_formats[] = isset( $formats[ $col ] ) ? $formats[ $col ] : '%s';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			SadAnalytics_DB_Helper::table( 'subscriptions' ),
			$fields,
			array( 'id' => (int) $sub_id ),
			$ordered_formats,
			array( '%d' )
		);
		if ( false === $result ) {
			return new WP_Error(
				'sadanalytics_pattern_update_failed',
				__( 'Failed to update detected subscription row.', 'sad-subscription-analytics' )
			);
		}
		return null;
	}

	/**
	 * Link every accumulated payment to its detected subscription in one chunked
	 * CASE-WHEN UPDATE. Sets subscription_id (per row, via the CASE arm) AND
	 * is_subscription_payment = 1 (REQUIRED for the recurring/one-off cash split).
	 * Payment ids are globally disjoint across chains, so the pid -> sub_id map is
	 * conflict-free and the batched result equals the pre-batch per-chain relinks.
	 * Chunked at CASE_WHEN_BATCH_SIZE with a per-chunk hard-cap re-check.
	 *
	 * @since 1.2.7
	 * @param array $relink_map payment_id => target subscription row id.
	 * @param float $start      microtime(true) at detect_all() entry.
	 * @return true|WP_Error True on success, WP_Error on hard-cap abort or DB failure.
	 */
	private static function flush_relinks( array $relink_map, $start ) {
		global $wpdb;

		if ( empty( $relink_map ) ) {
			return true;
		}

		$table = SadAnalytics_DB_Helper::table( 'payments' );
		foreach ( array_chunk( $relink_map, self::CASE_WHEN_BATCH_SIZE, true ) as $chunk ) {
			if ( ( microtime( true ) - $start ) >= self::HARD_CAP_SECONDS ) {
				return new WP_Error( 'sadanalytics_pattern_hard_cap', __( 'Pattern detection exceeded the 5-minute hard cap during payment link update.', 'sad-subscription-analytics' ) );
			}
			$args = array();
			foreach ( $chunk as $pid => $sub_id ) {
				$args[] = (int) $pid;
				$args[] = (int) $sub_id;
			}
			$ids = array_map( 'intval', array_keys( $chunk ) );
			// One CASE arm per payment: the arms bind the (payment id, sub id) pairs above.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$query_result = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i
				SET subscription_id = CASE id ' . implode( ' ', array_fill( 0, count( $chunk ), 'WHEN %d THEN %d' ) ) . ' END,
				    is_subscription_payment = 1
				WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
					array_values( array_merge( array( $table ), $args, $ids ) )
				)
			);
			if ( false === $query_result ) {
				return new WP_Error(
					'sadanalytics_pattern_relink_failed',
					__( 'Failed to relink payments to detected subscription.', 'sad-subscription-analytics' )
				);
			}
		}
		return true;
	}

	/**
	 * Hard-DELETE detected rows + their events, and unlink their payments. No
	 * churn event: callers pass duplicate-healing removals and sweep_lapsed()'s
	 * safety-net rows, neither of which is a lifecycle ending.
	 *
	 * The unlink runs first so no payment is ever left pointing at a deleted
	 * row. For bulk_write()'s duplicates the deferred relink flush then moves
	 * the chain's payments onto the survivor by payment id, so the order is
	 * immaterial for those; a payment linked to a duplicate but NOT in the
	 * chain used to keep its dangling link and is now unlinked, which is the
	 * one behaviour change on that path. For the sweep's rows the unlink is
	 * the whole point, since the detector has already refused to rebuild them.
	 *
	 * @since 1.1.0
	 * @since 1.2.37 Unlinks the rows' payments before deleting.
	 * @param int[] $ids Subscription row ids to remove.
	 * @return null|WP_Error Null on success, WP_Error on DB failure.
	 */
	private static function supersede_rows( array $ids ) {
		global $wpdb;

		if ( empty( $ids ) ) {
			return null;
		}
		$ids = array_map( 'intval', $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$r0 = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET subscription_id = NULL, is_subscription_payment = 0 WHERE subscription_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_values( array_merge( array( SadAnalytics_DB_Helper::table( 'payments' ) ), $ids ) )
			)
		);
		if ( false === $r0 ) {
			return new WP_Error(
				'sadanalytics_pattern_supersede_failed',
				__( 'Failed to unlink payments from removed detected subscription rows.', 'sad-subscription-analytics' )
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$r1 = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE subscription_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_values( array_merge( array( SadAnalytics_DB_Helper::table( 'subscription_events' ) ), $ids ) )
			)
		);
		if ( false === $r1 ) {
			return new WP_Error(
				'sadanalytics_pattern_supersede_failed',
				__( 'Failed to delete events for superseded detected subscription rows.', 'sad-subscription-analytics' )
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$r2 = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_values( array_merge( array( SadAnalytics_DB_Helper::table( 'subscriptions' ) ), $ids ) )
			)
		);
		if ( false === $r2 ) {
			return new WP_Error(
				'sadanalytics_pattern_supersede_failed',
				__( 'Failed to delete superseded detected subscription rows.', 'sad-subscription-analytics' )
			);
		}
		return null;
	}

	/**
	 * Insert a new detected subscription row.
	 *
	 * @since 1.1.0
	 * @param int   $provider_id Provider ID.
	 * @param array $fields      Column => value map for the detected row.
	 * @return int|WP_Error New row id or WP_Error on insert failure.
	 */
	private static function insert_detected_row( $provider_id, array $fields ) {
		global $wpdb;

		$row = array_merge( array( 'provider_id' => (int) $provider_id ), $fields );

		$formats = array(
			'provider_id'              => '%d',
			'customer_id'              => '%d',
			'provider_subscription_id' => '%s',
			'status'                   => '%s',
			'amount'                   => '%d',
			'currency'                 => '%s',
			'interval_unit'            => '%s',
			'interval_count'           => '%d',
			'monthly_amount'           => '%d',
			'interval_days'            => '%d',
			'plan_name'                => '%s',
			'source'                   => '%s',
			'started_at'               => '%s',
			'created_at'               => '%s',
			'updated_at'               => '%s',
		);
		$ordered_formats = array();
		foreach ( $row as $col => $val ) {
			$ordered_formats[] = isset( $formats[ $col ] ) ? $formats[ $col ] : '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert( SadAnalytics_DB_Helper::table( 'subscriptions' ), $row, $ordered_formats );
		if ( false === $ok ) {
			return new WP_Error( 'sadanalytics_pattern_insert_failed', __( 'Failed to insert a detected subscription row.', 'sad-subscription-analytics' ) );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Build the synthetic birth/created-event row for a new detected lifecycle.
	 * metadata always carries from_value (explicit null) per the Phase 9 contract.
	 * Pure — the caller bulk-inserts the accumulated rows in one statement.
	 *
	 * @since 1.2.7
	 * @param int    $provider_id Provider ID.
	 * @param int    $sub_id      Subscription row id.
	 * @param string $psid        provider_subscription_id (the lifecycle label).
	 * @param string $occurred_at MySQL datetime of the first free payment.
	 * @param string $now         Current UTC MySQL datetime.
	 * @return array Column => value row for SadAnalytics_DB_Helper::bulk_insert().
	 */
	private static function created_event_row( $provider_id, $sub_id, $psid, $occurred_at, $now ) {
		return array(
			'provider_id'              => (int) $provider_id,
			'subscription_id'          => (int) $sub_id,
			'provider_subscription_id' => $psid,
			'event_type'               => self::EVENT_TYPE_CREATED,
			'occurred_at'              => $occurred_at,
			'metadata'                 => sadanalytics_encode_metadata( array( 'from_value' => null, 'to_value' => SadAnalytics_Subscription_Status::ACTIVE ) ),
			'created_at'               => $now,
		);
	}

	/**
	 * Build the synthetic cancellation-event row for a lapsed detected lifecycle.
	 * metadata always carries from_value per the Phase 9 contract. Pure — the
	 * caller bulk-inserts the accumulated rows in one statement.
	 *
	 * @since 1.2.7
	 * @param int    $provider_id  Provider ID.
	 * @param int    $sub_id       Subscription row id.
	 * @param string $psid         provider_subscription_id (the lifecycle label).
	 * @param string $cancelled_at MySQL datetime when the lifecycle is considered ended.
	 * @param string $now          Current UTC MySQL datetime.
	 * @return array Column => value row for SadAnalytics_DB_Helper::bulk_insert().
	 */
	private static function cancelled_event_row( $provider_id, $sub_id, $psid, $cancelled_at, $now ) {
		return array(
			'provider_id'              => (int) $provider_id,
			'subscription_id'          => (int) $sub_id,
			'provider_subscription_id' => $psid,
			'event_type'               => self::EVENT_TYPE_CANCELLED,
			'occurred_at'              => $cancelled_at,
			'metadata'                 => sadanalytics_encode_metadata( array( 'from_value' => SadAnalytics_Subscription_Status::ACTIVE, 'to_value' => SadAnalytics_Subscription_Status::CANCELLED ) ),
			'created_at'               => $now,
		);
	}

	/**
	 * Set key for a provider_subscription_id, folded so that membership testing
	 * APPROXIMATES how `uk_subscription` compares it.
	 *
	 * `isset()` is byte-exact and the unique key is not, so membership testing has
	 * to fold or the set reports a label FREE that the database may reject.
	 *
	 * ⚠⚠ THIS FOLD IS A HEURISTIC, NOT A MODEL OF THE COLLATION, AND IT IS WRONG
	 * IN BOTH DIRECTIONS. It makes the common case cheap -- at most one lazy load
	 * per `bulk_write()` window, sometimes none, instead of a query per chain --
	 * and it does not decide correctness. Too WIDE, it mints a spare `_2`, which
	 * is harmless. Too NARROW, it reports a label FREE that the column already
	 * owns, the INSERT is rejected and that customer window rolls back.
	 *
	 * ⚠ CORRECTNESS DOES NOT REST ON IT. `insert_detected_row()` checks the
	 * INSERT's return and yields `WP_Error`, so SadAnalytics itself cannot write a wrong
	 * row. The cost of being wrong is that detection never gets past that window:
	 * the collision is deterministic, so every customer from it onward stays
	 * undetected on this run and every later one.
	 *
	 * ⚠⚠⚠ DO NOT DESCRIBE THE COLLATION HERE, IN ANY FORM. Thirteen rounds tried
	 * -- which characters fold, which collations apply, what the rejection costs
	 * downstream -- and **execution falsified every single version**, each time
	 * against a collation or a character the previous one had not considered.
	 * Scoped tightly enough to be true, the claim became near-tautological. This
	 * docblock is not a specification of UCA weighting, not a character list, and
	 * not a post-sync narrative; every attempt to make it one has shipped a
	 * falsehood.
	 *
	 * ⚠ The measurements, the collations tested and the round-by-round record are
	 * in the phase-5 review ledger (working tree only; `docs/` is gitignored).
	 * That is where a correction belongs. **Do not restate any of this at a call
	 * site** -- every recurrence so far was a copy drifting from its twin.
	 *
	 * @since 1.2.34
	 * @param string $label Raw provider_subscription_id.
	 * @return string Normalised set key.
	 */
	private static function label_key( $label ) {
		return rtrim( strtolower( (string) $label ) );
	}

	/**
	 * Every provider_subscription_id already owned by this provider, as a set
	 * (label => true) for membership testing in PHP.
	 *
	 * Loaded at most ONCE per bulk_write() WINDOW and then maintained in memory,
	 * replacing a per-chain existence probe. Same shape as
	 * SadAnalytics_Manual_Entry::existing_dedupe_keys().
	 *
	 * ⚠ SCOPED TO THE SYNTHETIC PREFIX, WHICH IS EXACTLY EQUIVALENT AND MUCH
	 * SMALLER. unique_label() only ever tests lifecycle_label() output or
	 * `base . '_' . $n`, and lifecycle_label() always prefixes
	 * SYNTHETIC_ID_PREFIX -- so no label it can construct is excluded by the
	 * LIKE. On a real provider it therefore loads only the detector's own
	 * synthetic rows, not the whole subscription table. No digits: the pair of
	 * figures that stood here and in bulk_write() disagreed with each other and
	 * with the LIKE, and both belonged to one install at one moment.
	 *
	 * @since 1.2.34
	 * @param int $provider_id Provider ID.
	 * @return array<string,bool>
	 */
	private static function existing_label_set( $provider_id ) {
		global $wpdb;

		$provider_id = (int) $provider_id;
		if ( $provider_id <= 0 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$labels = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT provider_subscription_id FROM %i WHERE provider_id = %d AND provider_subscription_id LIKE %s',
				SadAnalytics_DB_Helper::table( 'subscriptions' ),
				$provider_id,
				$wpdb->esc_like( self::SYNTHETIC_ID_PREFIX ) . '%'
			)
		);

		// ⚠⚠ NORMALISED, BECAUSE THE COMPARISON MOVED FROM SQL TO PHP. The probe
		// this replaced let the COLUMN decide what counted as the same id;
		// `isset()` is byte-exact and does not. Only an externally-created row
		// can differ that way (every label the detector writes is lowercase and
		// unpadded), but this is a no-behaviour-change task and that fold is the
		// contract.
		// ⚠ label_key()'s docblock owns why this fold exists and what it costs in
		// each direction. It deliberately does NOT specify the collation -- do not
		// add one here either, and do not restate the rest: every recurrence so
		// far was a copy drifting from its twin.
		$set = array();
		foreach ( (array) $labels as $label ) {
			$set[ self::label_key( (string) $label ) ] = true;
		}
		return $set;
	}

	/**
	 * A provider-unique lifecycle label. Starts from lifecycle_label(); appends
	 * _2, _3, … until the label is unowned.
	 *
	 * ⚠⚠ `$labels` IS TAKEN BY REFERENCE AND THE MINTED LABEL IS ADDED TO IT.
	 * That is not an optimisation, it is the correctness contract. Until task 60
	 * this method re-queried the database on every call, so a label minted and
	 * inserted for one chain was visible to the next -- which `bulk_write()`'s own
	 * docblock records as "unique_label sees prior inserts". A set loaded once and
	 * only READ would lose that: two chains sharing a base label would both mint
	 * it, and `uk_subscription (provider_id, provider_subscription_id)` would
	 * reject the second insert -- failing the WINDOW rather than dropping one row.
	 * ⚠ See label_key() for what that costs; do not restate it here.
	 *
	 * ⚠ THE PROVIDER ID IS GONE FROM THE SIGNATURE ON PURPOSE. The set is already
	 * scoped to one provider by existing_label_set(), so carrying it here would
	 * be a second, unchecked source of truth for the same scope -- and would put
	 * this method at six parameters, which task 59's census forbids.
	 *
	 * ⚠ THE SET TRACKS INSERTS, NOT DELETES. supersede_rows() hard-deletes
	 * duplicate rows inside the same loop and the set is not decremented, so a
	 * label freed by a duplicate-heal AFTER the set was loaded is not reused: the
	 * old per-chain probe would have handed it back, this returns `_2`. (A heal
	 * BEFORE the load -- possible now that the load is lazy -- is simply absent
	 * from the set and is reusable.) Both orders are unique and lose nothing: the
	 * difference is only which unused label a new lifecycle receives, and it needs
	 * the same customer, currency, amount and earliest-free day to arise at all.
	 *
	 * @since 1.1.0
	 * @since 1.2.34 Takes the provider's label set by reference instead of
	 *               issuing one existence query per call (phase-5 task 60).
	 * @param array  $labels             Provider label set (label => true), BY REFERENCE.
	 * @param int    $customer_id        Customer row id.
	 * @param string $currency           ISO 4217 currency code.
	 * @param int    $amount             Per-cycle amount in cents.
	 * @param string $first_payment_date MySQL datetime of the first free payment.
	 * @return string Unique provider_subscription_id label.
	 */
	private static function unique_label( array &$labels, $customer_id, $currency, $amount, $first_payment_date ) {
		$base  = self::lifecycle_label( $customer_id, $currency, $amount, $first_payment_date );
		$label = $base;
		$n     = 1;
		while ( isset( $labels[ self::label_key( $label ) ] ) ) {
			$n++;
			$label = $base . '_' . $n;
		}

		$labels[ self::label_key( $label ) ] = true;
		return $label;
	}

	// -------------------------------------------------------------------------
	// Private: calculation helpers.
	// -------------------------------------------------------------------------

	/**
	 * Compute a monthly-normalised amount in cents from a per-cycle amount.
	 *
	 * Delegates to sadanalytics_monthly_amount() (day branch: 365/12) so detected
	 * subscriptions use the same formula as native subscriptions (B11).
	 *
	 * @since 1.0.0
	 * @param int $amount_cents  Per-cycle amount in cents.
	 * @param int $interval_days Cycle length in days.
	 * @return int Monthly amount in cents (rounded to nearest integer).
	 */
	private static function monthly_amount_from_interval( $amount_cents, $interval_days ) {
		return sadanalytics_monthly_amount( $amount_cents, 'day', max( 1, (int) $interval_days ) );
	}

	/**
	 * Whether a chain's pattern is tombstoned, matching amount within tolerance
	 * (B2/B3 — a later lifecycle can seed a cent off within the 1% band).
	 *
	 * @since 1.1.0
	 * @param string $signature   "customer|currency|amount" from pattern_signature().
	 * @param int    $amount      Chain amount cents.
	 * @param array  $tombstones  "customer|currency" => int[] amounts.
	 * @return bool
	 */
	public static function is_tombstoned( $signature, $amount, array $tombstones ) {
		$parts  = explode( '|', $signature );
		$prefix = $parts[0] . '|' . $parts[1]; // customer|currency
		if ( empty( $tombstones[ $prefix ] ) ) {
			return false;
		}
		foreach ( $tombstones[ $prefix ] as $t_amount ) {
			if ( self::amount_within_tolerance( $amount, (int) $t_amount ) ) {
				return true;
			}
		}
		return false;
	}
}
