<?php
/**
 * Pure discount application for Stripe subscription/customer coupons.
 *
 * Item-level discounts exist in newer API versions; at the pinned 2023-10-16
 * a single sub->discount / customer->discount is correct. Revisit when
 * SadAnalytics_Provider_Stripe::API_VERSION bumps.
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Applies an active Stripe discount to a gross monthly amount.
 *
 * @since 1.0.0
 */
class SadAnalytics_Stripe_Discount {

	/**
	 * @since 1.0.0
	 * @since 1.2.34 The subscription's primary interval unit and count are taken
	 *               as one `$interval` array rather than two trailing scalars
	 *               (phase-5 task 59).
	 * @param int    $gross_monthly_cents Pre-discount monthly cents.
	 * @param mixed  $discount            Stripe discount object, or null.
	 * @param string $sub_currency        Subscription currency (lowercase 3-letter).
	 * @param int    $now                 Current UNIX timestamp.
	 * @param array  $interval            Subscription primary billing interval:
	 *                                    { unit: string, count: int }.
	 * @return int Net monthly cents (floored at 0).
	 */
	public static function apply( int $gross_monthly_cents, $discount, string $sub_currency, int $now, array $interval ): int {
		if ( ! is_object( $discount ) || empty( $discount->coupon ) || ! is_object( $discount->coupon ) ) {
			return $gross_monthly_cents;
		}
		$coupon   = $discount->coupon;
		$duration = isset( $coupon->duration ) ? (string) $coupon->duration : '';

		if ( 'once' === $duration ) {
			return $gross_monthly_cents;
		}
		if ( 'repeating' === $duration ) {
			$end = isset( $discount->end ) ? (int) $discount->end : 0;
			// A repeating discount is NOT assumed forever-active when `end` is absent:
			// derive its end from start + coupon.duration_in_months when possible.
			if ( $end <= 0 ) {
				$start  = isset( $discount->start ) ? (int) $discount->start : 0;
				$months = isset( $coupon->duration_in_months ) ? (int) $coupon->duration_in_months : 0;
				$end    = ( $start > 0 && $months > 0 ) ? (int) strtotime( "+{$months} months", $start ) : 0;
			}
			// Elapsed, or an end that cannot be determined at all: do not apply the
			// discount (avoids indefinitely discounting MRR on an incomplete object).
			if ( $end <= 0 || $end <= $now ) {
				return $gross_monthly_cents;
			}
		}

		if ( ! empty( $coupon->percent_off ) ) {
			$net = (int) round( $gross_monthly_cents * ( 1 - ( (float) $coupon->percent_off / 100 ) ) );
			return max( 0, $net );
		}

		if ( ! empty( $coupon->amount_off ) ) {
			// Only skip when the coupon explicitly carries a currency that differs from the subscription's.
			// No coupon currency = no restriction (apply regardless of subscription currency).
			if ( isset( $coupon->currency ) && '' !== $coupon->currency
				&& sadanalytics_normalize_currency( $sub_currency ) !== sadanalytics_normalize_currency( $coupon->currency )
			) {
				return $gross_monthly_cents;
			}
			$monthly_off = sadanalytics_monthly_amount( (int) $coupon->amount_off, $interval['unit'], $interval['count'] );
			return max( 0, $gross_monthly_cents - $monthly_off );
		}

		return $gross_monthly_cents;
	}
}
