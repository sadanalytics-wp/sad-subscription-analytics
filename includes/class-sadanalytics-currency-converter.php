<?php
/**
 * Native-currency -> majority-currency converter shared by the Dashboard metrics
 * calculator and the report totals. Loads the cached exchange-rate table from the
 * sadanalytics_exchange_rates option (foreign units per 1 majority unit) and converts by
 * dividing. Any amount whose currency is not the majority and has no positive rate
 * (including empty-string currency) is unconvertible and recorded via the excluded
 * counters so callers can surface a note.
 *
 * @package Sad_Subscription_Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Currency converter.
 *
 * @since 1.2.7
 */
class SadAnalytics_Currency_Converter {

	/**
	 * Uppercase majority (display) currency.
	 *
	 * @var string
	 */
	private $majority;

	/**
	 * Smallest-unit decimal places of the majority currency (0 or 2). Fixed for the
	 * converter's lifetime, so it is resolved once in the constructor.
	 *
	 * @var int
	 */
	private $majority_decimals;

	/**
	 * Rate table: uppercase ISO code => float (foreign per 1 majority).
	 *
	 * @var array<string,float>
	 */
	private $rates;

	/**
	 * Count of unconvertible amounts/rows seen.
	 *
	 * @var int
	 */
	private $excluded_count = 0;

	/**
	 * Set of distinct unconvertible currency codes seen (code => true).
	 *
	 * @var array<string,bool>
	 */
	private $excluded_currencies = array();

	/**
	 * @since 1.2.7
	 * @param string     $majority Majority currency; defaults to sadanalytics_get_majority_currency().
	 * @param array|null $rates    Injected rate table for tests; null loads the option.
	 */
	public function __construct( $majority = '', $rates = null ) {
		$this->majority          = ( '' !== $majority ) ? strtoupper( $majority ) : strtoupper( sadanalytics_get_majority_currency() );
		$this->majority_decimals = sadanalytics_currency_decimals( $this->majority );
		$this->rates             = is_array( $rates ) ? self::normalise_rates( $rates ) : self::load_rates();
	}

	/**
	 * Load + decode the sadanalytics_exchange_rates option into a normalised rate table.
	 * This is the SINGLE rate loader for the plugin (the metrics calculator
	 * delegates here — see SadAnalytics_Metrics_Calculator).
	 *
	 * @since 1.2.7
	 * @return array<string,float>
	 */
	public static function load_rates() {
		$payload = get_option( 'sadanalytics_exchange_rates', array() );
		if ( ! is_array( $payload ) || ! isset( $payload['rates'] ) || ! is_array( $payload['rates'] ) ) {
			return array();
		}
		return self::normalise_rates( $payload['rates'] );
	}

	/**
	 * Normalise a raw rate map to uppercase codes with float values.
	 *
	 * @since 1.2.7
	 * @param array $rates Raw code => rate map.
	 * @return array<string,float>
	 */
	private static function normalise_rates( array $rates ) {
		$out = array();
		foreach ( $rates as $code => $rate ) {
			if ( is_string( $code ) && is_numeric( $rate ) ) {
				$out[ strtoupper( $code ) ] = (float) $rate;
			}
		}
		return $out;
	}

	/**
	 * Record a currency as unconvertible (bumps the excluded tally) without converting
	 * an amount. For callers that have already checked has_rate() and want to record
	 * an excluded currency once without passing a dummy amount through to_majority().
	 *
	 * @since 1.2.7
	 * @since 1.2.11 Promoted to public so report callers can record directly.
	 * @param string $code Currency code (may be empty).
	 * @return void
	 */
	public function record_excluded( $code ) {
		++$this->excluded_count;
		$code = strtoupper( (string) $code );
		if ( '' !== $code ) {
			// Keyed set so repeated exclusions of the same currency don't grow the
			// array unbounded across a per-row summing loop.
			$this->excluded_currencies[ $code ] = true;
		}
	}

	/**
	 * Convert native cents to majority cents.
	 *
	 * A stored rate is whole foreign units per 1 whole majority unit, while the
	 * input/output are in each currency's SMALLEST unit. When the source and
	 * majority currencies differ in decimal places (e.g. JPY has 0, USD has 2) the
	 * conversion must scale by 10^(majority_decimals - from_decimals) so the factor
	 * does not cancel incorrectly. For same-decimal pairs the factor is 1 (the common
	 * path, which short-circuits below). The cross-decimal gap is always a factor of
	 * 100 (2 - 0), applied as exact integer arithmetic.
	 *
	 * @since 1.2.7
	 * @since 1.2.12 Scale across differing decimal conventions (zero-decimal currencies).
	 * @param int    $cents Amount in $from smallest units.
	 * @param string $from  ISO 4217 code.
	 * @return int|null Converted majority smallest units, or null when unconvertible.
	 */
	public function to_majority( $cents, $from ) {
		$cents = (int) $cents;
		if ( 0 === $cents ) {
			return 0;
		}
		$from = strtoupper( (string) $from );
		if ( $from === $this->majority ) {
			return $cents;
		}
		$rate = isset( $this->rates[ $from ] ) ? (float) $this->rates[ $from ] : 0.0;
		if ( $rate <= 0.0 ) {
			$this->record_excluded( $from );
			return null;
		}
		$scale = $this->majority_decimals - sadanalytics_currency_decimals( $from );
		if ( 0 === $scale ) {
			return (int) round( $cents / $rate );
		}
		$factor = pow( 10, abs( $scale ) ); // 100 for the 0<->2 decimal gap.
		return ( $scale > 0 )
			? (int) round( $cents * $factor / $rate )
			: (int) round( $cents / ( $factor * $rate ) );
	}

	/**
	 * Whether a currency can be converted to majority. Empty string is NOT
	 * convertible (matches convert_to_majority()).
	 *
	 * @since 1.2.7
	 * @param string $code ISO 4217 code.
	 * @return bool
	 */
	public function has_rate( $code ) {
		$code = strtoupper( (string) $code );
		if ( $code === $this->majority ) {
			return true;
		}
		return isset( $this->rates[ $code ] ) && (float) $this->rates[ $code ] > 0.0;
	}

	/**
	 * Sum one or more money columns across per-currency grouped rows, converting
	 * each row once. A row whose currency is unconvertible is skipped (counted as
	 * ONE excluded row regardless of how many money columns it has).
	 *
	 * @since 1.2.7
	 * @param array    $rows      Rows each carrying $cur_col + the money keys (native cents).
	 * @param string[] $money_keys Money column keys to total.
	 * @param string   $cur_col   Currency column key (default 'cur').
	 * @return array <key> => int totals, plus '_excluded_currencies' => string[].
	 */
	public function sum_columns_by_currency( array $rows, array $money_keys, $cur_col = 'cur' ) {
		$out = array_fill_keys( $money_keys, 0 );
		foreach ( $rows as $r ) {
			$cur = isset( $r[ $cur_col ] ) ? (string) $r[ $cur_col ] : '';
			if ( ! $this->has_rate( $cur ) ) {
				$this->record_excluded( $cur );
				continue;
			}
			foreach ( $money_keys as $k ) {
				$conv = $this->to_majority( isset( $r[ $k ] ) ? (int) $r[ $k ] : 0, $cur );
				$out[ $k ] += ( null !== $conv ) ? $conv : 0;
			}
		}
		$out['_excluded_currencies'] = $this->excluded_currencies();
		return $out;
	}

	/**
	 * @since 1.2.7
	 * @return string Uppercase majority currency.
	 */
	public function majority() {
		return $this->majority;
	}

	/**
	 * @since 1.2.7
	 * @return int Total unconvertible amounts/rows seen.
	 */
	public function excluded_count() {
		return $this->excluded_count;
	}

	/**
	 * @since 1.2.7
	 * @return string[] Distinct unconvertible currency codes.
	 */
	public function excluded_currencies() {
		return array_keys( $this->excluded_currencies );
	}

	/**
	 * Build the user-facing "amounts excluded from totals" note. Currency-worded
	 * so it reads correctly for both per-row and pre-aggregated reports.
	 *
	 * @since 1.2.7
	 * @param string[] $currencies Distinct excluded currency codes.
	 * @return string Translated note, or '' when empty.
	 */
	public static function excluded_note( array $currencies ) {
		$currencies = array_values( array_unique( array_filter( $currencies ) ) );
		if ( empty( $currencies ) ) {
			return '';
		}
		return sprintf(
			/* translators: %s: comma-separated currency codes with no exchange rate */
			__( 'Amounts in %s excluded from totals: no exchange rate.', 'sad-subscription-analytics' ),
			implode( ', ', $currencies )
		);
	}
}
