<?php
/**
 * WP-Cron health check.
 *
 * SadAnalytics' background work (data sync + email digests) is driven by WP-Cron, which
 * only fires when the site receives a request. On low-traffic sites WP-Cron can
 * fall hours behind, silently delaying syncs and reports. This helper detects
 * that lag so the admin can be nudged to set up a real server cron, and only
 * then — a healthy site (or one already draining via an external cron) shows no
 * overdue events and is never nagged.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Cron_Health
 *
 * All-static. Pure lag math is split from the WP-touching readers so it can be
 * unit-tested without a WordPress runtime.
 *
 * @since 1.1.0
 */
class SadAnalytics_Cron_Health {

	/**
	 * Default lag threshold in seconds (2 hours). Far beyond normal WP-Cron
	 * jitter, so an actively-visited site never trips it; only a site whose cron
	 * has genuinely stalled shows an event this overdue.
	 *
	 * @since 1.1.0
	 */
	const DEFAULT_THRESHOLD = 7200;

	/**
	 * Largest overdue amount (seconds) across a list of scheduled-event timestamps.
	 *
	 * Pure. Returns the age of the EARLIEST past-due timestamp (the worst lag);
	 * future timestamps and non-positive values are ignored. 0 when nothing is
	 * overdue.
	 *
	 * @since 1.1.0
	 * @param array $timestamps Unix timestamps (event due times).
	 * @param int   $now        Current Unix timestamp.
	 * @return int Seconds the worst-overdue event is late, or 0.
	 */
	public static function worst_overdue_seconds( array $timestamps, int $now ): int {
		$worst = 0;
		foreach ( $timestamps as $ts ) {
			$ts = (int) $ts;
			if ( $ts > 0 && $ts < $now ) {
				$worst = max( $worst, $now - $ts );
			}
		}
		return $worst;
	}

	/**
	 * Pure: is the worst overdue amount at or beyond the lag threshold?
	 *
	 * @since 1.1.0
	 * @param int $worst_overdue_seconds Output of worst_overdue_seconds().
	 * @param int $threshold             Lag threshold in seconds.
	 * @return bool
	 */
	public static function is_lagging( int $worst_overdue_seconds, int $threshold ): bool {
		return $threshold > 0 && $worst_overdue_seconds >= $threshold;
	}

	/**
	 * Whether the cron-health notice should be shown on this site right now.
	 *
	 * True only when WP-Cron is measurably behind: the oldest due event in the
	 * cron array (which includes Action Scheduler's own minute-by-minute queue
	 * runner) is overdue by at least the threshold. Result is memoised per
	 * request — the notice is evaluated on every SadAnalytics admin page load.
	 *
	 * @since 1.1.0
	 * @return bool
	 */
	public static function should_show_notice(): bool {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}

		/**
		 * Filter the WP-Cron lag threshold (seconds) before the health notice fires.
		 *
		 * @since 1.1.0
		 * @param int $threshold Default DEFAULT_THRESHOLD (2 hours).
		 */
		$threshold = (int) apply_filters( 'sadanalytics_cron_lag_threshold', self::DEFAULT_THRESHOLD );

		$cached = self::is_lagging( self::worst_cron_overdue_seconds(), $threshold );
		return $cached;
	}

	/**
	 * Read the live WP-Cron array and return the worst overdue amount (seconds).
	 *
	 * The cron array is a cheap option read (no DB query of its own). Its keys are
	 * the scheduled-event timestamps; the recurring Action Scheduler queue runner
	 * lives here too, so a stalled queue surfaces as an overdue key. 0 when the
	 * cron array is empty or cron is keeping up.
	 *
	 * @since 1.1.0
	 * @return int
	 */
	private static function worst_cron_overdue_seconds(): int {
		if ( ! function_exists( '_get_cron_array' ) ) {
			return 0;
		}
		$crons = _get_cron_array();
		if ( ! is_array( $crons ) || empty( $crons ) ) {
			return 0;
		}
		return self::worst_overdue_seconds( array_keys( $crons ), time() );
	}
}
