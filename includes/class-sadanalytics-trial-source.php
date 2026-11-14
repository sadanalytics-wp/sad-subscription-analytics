<?php
/**
 * Trial-origin vocabulary for the Conversions report: how a customer qualified
 * as a trial that converted to paid. Single source for the filter chip, the
 * group-by, and the row badge.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Trial_Source
 *
 * @since 1.1.0
 */
class SadAnalytics_Trial_Source {

	const PROVIDER  = 'provider';
	const WORDPRESS = 'wordpress';
	const BOTH      = 'both';

	/** URL query param for the trial-source filter chip. */
	const URL_PARAM = 'trial_source';

	/**
	 * slug => translated label.
	 *
	 * @since 1.1.0
	 * @return array<string,string>
	 */
	public static function options() {
		return array(
			self::PROVIDER  => __( 'Provider trial', 'sad-subscription-analytics' ),
			self::WORDPRESS => __( 'WordPress role', 'sad-subscription-analytics' ),
			self::BOTH      => __( 'Both', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Label for a slug (falls back to the raw slug).
	 *
	 * @since 1.1.0
	 * @param string $slug Source slug.
	 * @return string
	 */
	public static function label_for( $slug ) {
		$opts = self::options();
		return isset( $opts[ $slug ] ) ? $opts[ $slug ] : (string) $slug;
	}

	/**
	 * Whether a slug is a known trial source.
	 *
	 * @since 1.1.0
	 * @param string $slug Candidate.
	 * @return bool
	 */
	public static function is_valid( $slug ) {
		return array_key_exists( (string) $slug, self::options() );
	}

	/**
	 * SQL CASE expression resolving a row to its trial-source slug. Single source
	 * for the Conversions report's select expression and the trial-source
	 * group-by, so the two cannot drift. Assumes the query exposes the derived
	 * `conv.source_provider` / `conv.source_wp` flags (built by
	 * SadAnalytics_Report_Conversions::from_sql()). Contains no user input.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public static function sql_case_expr() {
		return "CASE WHEN conv.source_provider = 1 AND conv.source_wp = 1 THEN '" . self::BOTH
			. "' WHEN conv.source_provider = 1 THEN '" . self::PROVIDER
			. "' ELSE '" . self::WORDPRESS . "' END";
	}
}
