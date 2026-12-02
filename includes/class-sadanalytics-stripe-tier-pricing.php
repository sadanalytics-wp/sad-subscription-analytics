<?php
/**
 * Pure tiered-price math for Stripe `billing_scheme=tiered` prices (not metered).
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Computes the per-period gross cents for a tiered price at a given quantity.
 * Graduated and volume modes; integer cents (decimals rounded once per tier).
 *
 * @since 1.0.0
 */
class SadAnalytics_Stripe_Tier_Pricing {

	/**
	 * Compute the gross cents for one billing period given Stripe tier data.
	 *
	 * @since 1.0.0
	 * @param array  $tiers      List of tier arrays/objects: up_to (int|null|'inf'),
	 *                           unit_amount (int|null), unit_amount_decimal (string|null),
	 *                           flat_amount (int|null), flat_amount_decimal (string|null).
	 * @param string $tiers_mode 'graduated' | 'volume'.
	 * @param int    $quantity
	 * @return int Gross cents for one billing period.
	 */
	public static function price_cents( array $tiers, string $tiers_mode, int $quantity ): int {
		if ( $quantity < 1 || empty( $tiers ) ) {
			return 0;
		}

		if ( 'volume' === $tiers_mode ) {
			foreach ( $tiers as $tier ) {
				$up_to = self::up_to( $tier );
				if ( null === $up_to || $quantity <= $up_to ) {
					return self::flat( $tier ) + self::unit( $tier, $quantity );
				}
			}
			$last = end( $tiers );
			return self::flat( $last ) + self::unit( $last, $quantity );
		}

		// graduated — each tier's unit rate applies only to the units within that tier's band.
		$total     = 0;
		$remaining = $quantity;
		$prev      = 0;
		foreach ( $tiers as $tier ) {
			if ( $remaining <= 0 ) {
				break;
			}
			$up_to    = self::up_to( $tier );
			$capacity = ( null === $up_to ) ? $remaining : max( 0, $up_to - $prev );
			$units    = min( $remaining, $capacity );
			if ( $units > 0 ) {
				$total    += self::flat( $tier ) + self::unit( $tier, $units );
				$remaining -= $units;
			}
			if ( null !== $up_to ) {
				$prev = $up_to;
			}
		}
		return (int) $total;
	}

	/**
	 * Extract the up_to boundary from a tier.
	 *
	 * @since 1.0.0
	 * @param mixed $tier Tier array or object.
	 * @return int|null up_to in units, or null for the infinite final tier.
	 */
	private static function up_to( $tier ): ?int {
		$value = self::field( $tier, 'up_to' );
		if ( null === $value || 'inf' === $value ) {
			return null;
		}
		return (int) $value;
	}

	/**
	 * Compute the per-unit charge for a number of units in a tier.
	 *
	 * @since 1.0.0
	 * @param mixed $tier  Tier array or object.
	 * @param int   $units Number of units in this tier band.
	 * @return int Per-unit charge in cents (integer; decimals rounded once).
	 */
	private static function unit( $tier, int $units ): int {
		$amount = self::field( $tier, 'unit_amount' );
		if ( null !== $amount ) {
			return (int) $amount * (int) $units;
		}
		$decimal = self::field( $tier, 'unit_amount_decimal' );
		if ( null !== $decimal ) {
			return (int) round( (float) $decimal * (int) $units );
		}
		return 0;
	}

	/**
	 * Compute the flat charge for a tier.
	 *
	 * @since 1.0.0
	 * @param mixed $tier Tier array or object.
	 * @return int Flat charge in cents (integer; decimals rounded once).
	 */
	private static function flat( $tier ): int {
		$amount = self::field( $tier, 'flat_amount' );
		if ( null !== $amount ) {
			return (int) $amount;
		}
		$decimal = self::field( $tier, 'flat_amount_decimal' );
		if ( null !== $decimal ) {
			return (int) round( (float) $decimal );
		}
		return 0;
	}

	/**
	 * Read a field from a tier given as an array or an object (Stripe SDK style).
	 *
	 * @since 1.0.0
	 * @param mixed  $tier Tier array or object.
	 * @param string $key  Field name.
	 * @return mixed|null Field value, or null if absent.
	 */
	private static function field( $tier, string $key ) {
		if ( is_array( $tier ) ) {
			return array_key_exists( $key, $tier ) ? $tier[ $key ] : null;
		}
		if ( is_object( $tier ) && isset( $tier->{$key} ) ) {
			return $tier->{$key};
		}
		return null;
	}
}
