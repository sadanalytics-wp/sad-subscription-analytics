<?php
/**
 * Report registry: report id => SadAnalytics_Report instance.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Report_Registry
 *
 * @since 1.1.0
 */
class SadAnalytics_Report_Registry {

	/**
	 * Memoized report map.
	 *
	 * @var array<string,SadAnalytics_Report>|null
	 */
	private static $reports = null;

	/**
	 * Build (once per request) and return the report map. Filterable so addons
	 * can register reports. Each class is guarded by class_exists() so the
	 * registry is safe to ship before every report subclass lands.
	 *
	 * @since 1.1.0
	 * @return array<string,SadAnalytics_Report>
	 */
	public static function all() {
		if ( null !== self::$reports ) {
			return self::$reports;
		}
		$map     = array();
		// Upcoming Payments moved to the SadAnalytics Pro add-on (Milestone 4a / 1A.6): it
		// registers SadAnalytics_Report_Upcoming_Payments through the sadanalytics_reports filter
		// below, so it is absent from the free core's base list.
		$classes = array(
			'SadAnalytics_Report_Customers',
			'SadAnalytics_Report_Conversions',
			'SadAnalytics_Report_Subscriptions',
			'SadAnalytics_Report_Transactions',
			'SadAnalytics_Report_Revenue',
			'SadAnalytics_Report_Reactivation',
			'SadAnalytics_Report_Recovery',
		);
		foreach ( $classes as $class ) {
			if ( class_exists( $class ) ) {
				$report                 = new $class();
				$map[ $report->id() ]   = $report;
			}
		}

		/**
		 * Filters the registered report map (id => SadAnalytics_Report instance).
		 *
		 * @since 1.1.0
		 * @param array<string,SadAnalytics_Report> $map Report id => instance.
		 */
		self::$reports = apply_filters( 'sadanalytics_reports', $map );
		return self::$reports;
	}

	/**
	 * Resolve a report by id, or null.
	 *
	 * @since 1.1.0
	 * @param string $id Report id.
	 * @return SadAnalytics_Report|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}
}
