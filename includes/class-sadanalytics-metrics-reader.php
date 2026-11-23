<?php
/**
 * Metrics reader — read-only API over wp_sadanalytics_metrics.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Metrics_Reader
 *
 * Read-only API for the dashboard, weekly digest, and any future consumer. The
 * dashboard's ≤5-DB-queries-per-render budget assumes this reader; do not
 * query `wp_sadanalytics_metrics` directly from view code.
 *
 * @since 1.0.0
 */
class SadAnalytics_Metrics_Reader {

	/**
	 * Additive/headline stock metric keys summed (or LTV-weighted) into the
	 * dashboard aggregate snapshot. The real stored keys, verified against
	 * wp_sadanalytics_metrics.
	 *
	 * @since 1.3.0 paying_subscribers added, for the hero's ARPU (with_combined_arpu()).
	 * @var string[]
	 */
	const SNAPSHOT_KEYS = array( 'mrr', 'arr', 'active_subscribers', 'active_subscriptions', 'paying_subscribers', 'ltv', 'failed_payment_revenue_at_risk' );

	/**
	 * Snapshot keys that SUM across providers (additive amounts/counts).
	 *
	 * @since 1.2.0
	 * @var string[]
	 */
	const ADDITIVE_SNAPSHOT_KEYS = array(
		'mrr', 'arr', 'active_subscribers', 'active_subscriptions', 'failed_payment_revenue_at_risk',
		'paying_subscribers', 'new_subscribers_7d', 'cancellations_7d',
		'net_new_subscribers_7d', 'pending_cancellations_count', 'mrr_paused',
	);

	/**
	 * Snapshot keys combined as a subscriber-weighted average (per-customer rates).
	 *
	 * @since 1.2.0
	 * @var string[]
	 */
	const WEIGHTED_SNAPSHOT_KEYS = array( 'ltv', 'avg_customer_tenure_months' );

	/**
	 * Get a single metric value.
	 *
	 * Returns NULL when no row exists, OR when the row's value column is SQL NULL
	 * (insufficient-data rate rows persisted in v1.6+).
	 *
	 * @since 1.0.0
	 * @param int    $provider_id  Provider row ID.
	 * @param string $metric_key   Metric key.
	 * @param string $period_start Y-m-d string.
	 * @param string $currency     ISO 4217 code.
	 * @return int|null
	 */
	public function get( int $provider_id, string $metric_key, string $period_start, string $currency ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT value FROM %i
				 WHERE provider_id = %d
				   AND metric_key = %s
				   AND period_start = %s
				   AND currency = %s
				 LIMIT 1",
				SadAnalytics_DB_Helper::table( 'metrics' ),
				$provider_id,
				$metric_key,
				$period_start,
				strtoupper( $currency )
			)
		);
		return ( null === $value ) ? null : (int) $value;
	}

	/**
	 * Get every dashboard metric in two queries (monthly + as-of-today).
	 *
	 * Monthly metrics use first-of-current-month period_start.
	 * As-of-today metrics use MAX(period_start) per key so the most recent value
	 * is returned regardless of which calendar day the last sync ran.
	 *
	 * @since 1.0.0
	 * @param int    $provider_id Provider row ID.
	 * @param string $currency    ISO 4217 code.
	 * @return array<string, array{value: ?int, metadata: array}> Keyed by metric_key.
	 */
	public function get_snapshot( int $provider_id, string $currency ): array {
		global $wpdb;
		$currency = strtoupper( $currency );

		$out = array();

		// Query 1 — monthly metrics for the current month.
		$monthly_keys = SadAnalytics_Metrics_Calculator::monthly_keys();
		if ( ! empty( $monthly_keys ) ) {
			$month_start = gmdate( 'Y-m-01' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT metric_key, value, metadata FROM %i
					 WHERE provider_id = %d
					   AND currency = %s
					   AND period_start = %s
					   AND metric_key IN (" . implode( ', ', array_fill( 0, count( $monthly_keys ), '%s' ) ) . ')',
					array_values( array_merge( array( SadAnalytics_DB_Helper::table( 'metrics' ), $provider_id, $currency, $month_start ), $monthly_keys ) )
				),
				ARRAY_A
			);
			$out = array_merge( $out, self::key_rows_by_metric( $rows ) );
		}

		// Query 2 — as-of-today metrics via MAX(period_start) per key.
		$daily_keys = SadAnalytics_Metrics_Calculator::as_of_today_keys();
		if ( ! empty( $daily_keys ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT m.metric_key, m.value, m.metadata
					 FROM %i m
					 WHERE m.provider_id = %d
					   AND m.currency = %s
					   AND m.metric_key IN (" . implode( ', ', array_fill( 0, count( $daily_keys ), '%s' ) ) . ")
					   AND m.period_start = (
					     SELECT MAX(m2.period_start) FROM %i m2
					     WHERE m2.provider_id = m.provider_id
					       AND m2.currency    = m.currency
					       AND m2.metric_key  = m.metric_key
					   )",
					array_values( array_merge( array( SadAnalytics_DB_Helper::table( 'metrics' ), $provider_id, $currency ), $daily_keys, array( SadAnalytics_DB_Helper::table( 'metrics' ) ) ) )
				),
				ARRAY_A
			);
			$out = array_merge( $out, self::key_rows_by_metric( $rows ) );
		}

		return $out;
	}

	/**
	 * One-query dashboard metric bundle (Stage 1.5.1 consolidation). Resolves the
	 * active providers once, runs ONE "latest value per (provider, metric_key)"
	 * query over the union of every dashboard stock key, plus ONE cohort base-count
	 * query, then derives all four dashboard shapes via the pure slicers above.
	 * Replaces the four separate per-shape reader methods that each ran their own
	 * "latest snapshot per provider" query, collapsing 5 metrics reads to 1 (+1
	 * cohorts read). Snapshot sums additive metrics + subscriber-weights LTV;
	 * mrr_by_provider / retention are per-provider (never
	 * blended). All in the display (majority) currency.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 The snapshot carries `paying_subscribers`, read in the same
	 *              metrics query, and the `arpu` computed from it (with_combined_arpu()).
	 * @param string $currency Display (majority) currency.
	 * @return array{snapshot:array,mrr_by_provider:array,retention:array}
	 */
	public function get_dashboard_metric_bundle( string $currency ): array {
		$currency = strtoupper( $currency );

		list( $ids, $meta ) = $this->active_provider_meta();
		if ( empty( $ids ) ) {
			return array(
				'snapshot'        => self::with_combined_arpu( array_fill_keys( self::SNAPSHOT_KEYS, null ) ),
				'mrr_by_provider' => array(),
				'retention'       => array(),
			);
		}

		$keys     = array_merge( self::SNAPSHOT_KEYS, array( SadAnalytics_Cohort_Calculator::RETENTION_90DAY_METRIC_KEY ) );
		$latest   = $this->latest_metric_map(
			$keys,
			$currency,
			$ids,
			// The one metric whose metadata the dashboard renders (hero empty-state).
			array( SadAnalytics_Cohort_Calculator::RETENTION_90DAY_METRIC_KEY )
		);
		$map      = $latest['values'];
		$meta_map = $latest['meta'];
		$base     = $this->cohort_base_counts( $ids );

		return array(
			'snapshot'        => self::with_combined_arpu( self::aggregate_snapshot_from_map( $map, self::SNAPSHOT_KEYS ) ),
			'mrr_by_provider' => self::mrr_by_provider_from_map( $map, $meta ),
			'retention'       => self::retention_from_map( $map, $base, $meta, $ids, $meta_map ),
		);
	}

	/**
	 * Combined snapshot across all active providers: additive metrics summed,
	 * ltv + tenure subscriber-weighted, arpu recomputed from the combined totals.
	 * Powers the single-figure surfaces (Retention hero, weekly digest) that must
	 * reflect every provider rather than one. Empty (all null) when no provider is
	 * active.
	 *
	 * @since 1.2.0
	 * @param string $currency Display (majority) currency.
	 * @return array<string,int|null>
	 */
	public function get_combined_snapshot( string $currency ): array {
		$keys = array_merge( self::ADDITIVE_SNAPSHOT_KEYS, self::WEIGHTED_SNAPSHOT_KEYS );

		list( $ids ) = $this->active_provider_meta();
		if ( empty( $ids ) ) {
			return self::with_combined_arpu( array_fill_keys( $keys, null ) );
		}

		$latest = $this->latest_metric_map( $keys, strtoupper( $currency ), $ids );

		return self::with_combined_arpu( self::aggregate_snapshot_from_map( $latest['values'], $keys ) );
	}

	/**
	 * A combined snapshot plus its `arpu`: combined MRR over combined paying
	 * customers (combined_arpu()), both summed from the stored per-provider
	 * metrics. The one place `arpu` is set, for the Dashboard bundle and the
	 * weekly email's snapshot alike, so the two compute it identically (the
	 * email is a weekly snapshot, so they can differ only by when they ran). Pure.
	 *
	 * @since 1.3.0
	 * @param array $snap Aggregated snapshot carrying `mrr` and `paying_subscribers`.
	 * @return array The snapshot with `arpu` set (null when no one pays).
	 */
	private static function with_combined_arpu( array $snap ): array {
		$snap['arpu'] = self::combined_arpu(
			(int) ( isset( $snap['mrr'] ) ? $snap['mrr'] : 0 ),
			(int) ( isset( $snap['paying_subscribers'] ) ? $snap['paying_subscribers'] : 0 )
		);
		return $snap;
	}

	/**
	 * Combined cohort heatmap across all active providers, last 12 cohort months.
	 * Returns the same per-month shape the JS heatmap renderer consumes.
	 *
	 * @since 1.2.0
	 * @return array<int,array<string,mixed>>
	 */
	public function get_combined_cohort_matrix(): array {
		global $wpdb;
		list( $ids ) = $this->active_provider_meta();
		if ( empty( $ids ) ) {
			return array();
		}
		$cohorts = SadAnalytics_DB_Helper::table( 'cohorts' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cohort_month, period_offset,
				        SUM(subscribers_start) AS ss,
				        SUM(subscribers_retained) AS sr
				 FROM %i
				 WHERE provider_id IN (" . implode( ', ', array_fill( 0, count( $ids ), '%s' ) ) . ")
				   AND cohort_month >= DATE_FORMAT( DATE_SUB( UTC_TIMESTAMP(), INTERVAL 12 MONTH ), '%%Y-%%m' )
				 GROUP BY cohort_month, period_offset",
				array_values( array_merge( array( $cohorts ), $ids ) )
			),
			ARRAY_A
		);
		return self::combine_cohort_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Pure: pivot pre-pooled cohort rows into the heatmap shape. Each input row is
	 * one (cohort_month, period_offset) already SUMmed across providers with keys
	 * ss (subscribers_start), sr (subscribers_retained, may be null).
	 *
	 * Cohort maturity is calendar-based, so a (month, offset) group's sr is null only
	 * when every contributing provider is not-reached there; otherwise it is the SUM.
	 *
	 * @since 1.2.0
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	public static function combine_cohort_rows( array $rows ): array {
		$by_month = array();
		foreach ( $rows as $r ) {
			$month = (string) $r['cohort_month'];
			if ( ! isset( $by_month[ $month ] ) ) {
				$by_month[ $month ] = array(
					'cohort_month' => $month,
					'started'      => 0,
					'm1'           => null,
					'm3'           => null,
					'm6'           => null,
					'm12'          => null,
				);
			}
			$offset = (int) $r['period_offset'];
			$ss     = (int) $r['ss'];
			if ( 0 === $offset ) {
				$by_month[ $month ]['started'] = $ss;
				continue;
			}
			$keys    = array( 1 => 'm1', 3 => 'm3', 6 => 'm6', 12 => 'm12' );
			if ( ! isset( $keys[ $offset ] ) ) {
				continue;
			}
			$reached = array_key_exists( 'sr', $r ) && null !== $r['sr'];
			if ( ! $reached ) {
				$rate = null;
			} else {
				$rate = $ss > 0 ? round( (int) $r['sr'] / max( 1, $ss ) * 100, 4 ) : 0.0;
			}
			$by_month[ $month ][ $keys[ $offset ] ] = $rate;
		}
		$out = array_values( $by_month );
		usort( $out, array( __CLASS__, 'sort_cohort_month_desc' ) );
		return $out;
	}

	/**
	 * usort comparator: cohort_month descending. Named per the no-closure rule.
	 *
	 * @since 1.2.0
	 * @param array $a Row with string 'cohort_month'.
	 * @param array $b Row with string 'cohort_month'.
	 * @return int
	 */
	public static function sort_cohort_month_desc( array $a, array $b ): int {
		return strcmp( (string) $b['cohort_month'], (string) $a['cohort_month'] );
	}

	/**
	 * Combined 90-day retention across active providers: pool mature M3 cohort
	 * rows (one per cohort_month, SUMmed across providers), bounded to the
	 * trailing RETENTION_90DAY_MAX_MONTHS window, and apply the same adaptive
	 * pooling + publish gates the per-provider metric uses (pool_retention_90day()).
	 *
	 * @since 1.2.0
	 * @return array{value_bps:?int,insufficient_data:bool,cohort_count:int,pooled_subscribers:int,pooled_retained:int,window_months:int}
	 */
	public function get_combined_retention_90day(): array {
		global $wpdb;
		list( $ids ) = $this->active_provider_meta();
		if ( empty( $ids ) ) {
			return self::pool_retention_90day( array() );
		}
		$cohorts     = SadAnalytics_DB_Helper::table( 'cohorts' );
		// Single source with the per-provider calculator (SadAnalytics_Cohort_Calculator::
		// retention_window_start_month(), @since 1.2.30) so the 24-month cap
		// cannot silently diverge between the two paths.
		$since_month = SadAnalytics_Cohort_Calculator::retention_window_start_month();
		$args        = array_values(
			array_merge(
				array( $cohorts, SadAnalytics_Cohort_Calculator::RETENTION_90DAY_PERIOD ),
				$ids,
				array( $since_month )
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cohort_month,
				        SUM(subscribers_start) AS ss,
				        SUM(subscribers_retained) AS sr
				 FROM %i
				 WHERE period_offset = %d
				   AND provider_id IN (" . implode( ', ', array_fill( 0, count( $ids ), '%s' ) ) . ")
				   AND subscribers_retained IS NOT NULL
				   AND cohort_month >= %s
				 GROUP BY cohort_month
				 ORDER BY cohort_month DESC",
				$args
			),
			ARRAY_A
		);
		return self::pool_retention_90day( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Pure: pool mature M3 cohort rows into a single 90-day retention rate (bps),
	 * applying the same adaptive-lookback gates as the per-provider metric via
	 * SadAnalytics_Cohort_Calculator::pool_adaptive(): rows are consumed newest-first
	 * until at least RETENTION_90DAY_MIN_COHORTS cohort-months AND
	 * RETENTION_90DAY_MIN_SUBSCRIBERS pooled subscribers are met. Returns
	 * value_bps = null with insufficient_data when a gate is not met even after
	 * every given row is pooled.
	 *
	 * @since 1.2.0
	 * @param array<int,array<string,mixed>> $rows Newest-first rows: cohort_month, ss (start), sr (retained).
	 * @return array{value_bps:?int,insufficient_data:bool,cohort_count:int,pooled_subscribers:int,pooled_retained:int,window_months:int}
	 */
	public static function pool_retention_90day( array $rows ): array {
		$pool = SadAnalytics_Cohort_Calculator::pool_adaptive(
			$rows,
			SadAnalytics_Cohort_Calculator::RETENTION_90DAY_MIN_SUBSCRIBERS,
			SadAnalytics_Cohort_Calculator::RETENTION_90DAY_MIN_COHORTS
		);
		return array(
			'value_bps'          => $pool['rate_bps'],
			'insufficient_data'  => $pool['insufficient'],
			'cohort_count'       => $pool['cohort_count'],
			'pooled_subscribers' => $pool['total_start'],
			'pooled_retained'    => $pool['total_retained'],
			'window_months'      => $pool['window_months'],
		);
	}

	/**
	 * Resolve the active providers into [ ordered ids, meta-by-id ], where meta is
	 * [ provider_id => [ provider_type, name ] ] with provider-agnostic names
	 * (get_name()). Returns [ [], [] ] when the provider manager is unavailable.
	 *
	 * @since 1.1.0
	 * @return array{0:int[],1:array<int,array{provider_type:string,name:string}>}
	 */
	private function active_provider_meta(): array {
		$providers = sadanalytics()->provider_manager ? sadanalytics()->provider_manager->get_active_providers() : array();
		$ids       = array();
		$meta      = array();
		foreach ( $providers as $provider ) {
			$pid = (int) $provider->get_provider_id();
			if ( $pid <= 0 ) {
				continue;
			}
			$ids[]        = $pid;
			$meta[ $pid ] = array(
				'provider_type' => (string) $provider->get_provider_type(),
				'name'          => (string) $provider->get_name(),
			);
		}
		return array( $ids, $meta );
	}

	/**
	 * Latest stored value per (provider, metric_key) for the given keys, currency,
	 * and provider ids, as [ 'values' => [ provider_id => [ metric_key => int ] ],
	 * 'meta' => [ provider_id => [ metric_key => decoded_metadata_array ] ] ].
	 * Single source of the "latest snapshot row per provider" query the dashboard
	 * shapes derive from. NULL values are omitted from the value map (callers
	 * treat absence as null). The metadata side-channel is opt-in per key via
	 * $meta_keys (the caller names which metrics' metadata it renders,
	 * @since 1.2.30) so no other key pays for decoding metadata it never reads.
	 *
	 * @since 1.1.0
	 * @param string[] $metric_keys  Metric keys to fetch.
	 * @param string   $currency     Display (majority) currency, already upper-cased.
	 * @param int[]    $provider_ids Active provider ids to scope to.
	 * @param string[] $meta_keys    Metric keys whose metadata should also be
	 *                               decoded into 'meta' (default none).
	 * @return array{values:array<int,array<string,int>>,meta:array<int,array<string,array>>}
	 */
	private function latest_metric_map( array $metric_keys, string $currency, array $provider_ids, array $meta_keys = array() ): array {
		global $wpdb;
		if ( empty( $metric_keys ) || empty( $provider_ids ) ) {
			return array(
				'values' => array(),
				'meta'   => array(),
			);
		}
		$metrics = SadAnalytics_DB_Helper::table( 'metrics' );

		// The metadata column is only decoded for the caller-named $meta_keys, so
		// it is selected via a scoped CASE rather than unconditionally per row.
		// Two statements, one per shape of that column (NULL, or the CASE over
		// $meta_keys), identical otherwise; exactly one of them runs. prepare() picks
		// the %i arguments by array key, so the CASE shape needs array_values(): its
		// caller-named $meta_keys come before the two tables, and a string-keyed
		// array there would escape a value as an identifier and a table as a value.
		// In the NULL shape the tables are always keys 0 and 1; it wraps too, so that
		// every argument array beside a %i is a list.
		if ( empty( $meta_keys ) ) {
			$args = array_values( array_merge( array( $metrics, $metrics ), $metric_keys, array( $currency ), $provider_ids, array( $currency ), $provider_ids ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT m.provider_id, m.metric_key, m.value, NULL AS metadata
			FROM %i m
			INNER JOIN (
				SELECT provider_id, metric_key, MAX(period_start) AS mx
				FROM %i
				WHERE metric_key IN (" . implode( ', ', array_fill( 0, count( $metric_keys ), '%s' ) ) . ") AND currency = %s AND provider_id IN (" . implode( ', ', array_fill( 0, count( $provider_ids ), '%s' ) ) . ")
				GROUP BY provider_id, metric_key
			) latest
				ON latest.provider_id = m.provider_id
				AND latest.metric_key = m.metric_key
				AND latest.mx = m.period_start
			WHERE m.currency = %s AND m.provider_id IN (" . implode( ', ', array_fill( 0, count( $provider_ids ), '%s' ) ) . ')',
					$args
				),
				ARRAY_A
			);
		} else {
			$args = array_values( array_merge( $meta_keys, array( $metrics, $metrics ), $metric_keys, array( $currency ), $provider_ids, array( $currency ), $provider_ids ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT m.provider_id, m.metric_key, m.value, CASE WHEN m.metric_key IN (" . implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) ) . ") THEN m.metadata ELSE NULL END AS metadata
			FROM %i m
			INNER JOIN (
				SELECT provider_id, metric_key, MAX(period_start) AS mx
				FROM %i
				WHERE metric_key IN (" . implode( ', ', array_fill( 0, count( $metric_keys ), '%s' ) ) . ") AND currency = %s AND provider_id IN (" . implode( ', ', array_fill( 0, count( $provider_ids ), '%s' ) ) . ")
				GROUP BY provider_id, metric_key
			) latest
				ON latest.provider_id = m.provider_id
				AND latest.metric_key = m.metric_key
				AND latest.mx = m.period_start
			WHERE m.currency = %s AND m.provider_id IN (" . implode( ', ', array_fill( 0, count( $provider_ids ), '%s' ) ) . ')',
					$args
				),
				ARRAY_A
			);
		}

		$map      = array();
		$meta_map = array();
		foreach ( (array) $rows as $r ) {
			// Only $meta_keys rows can carry non-NULL metadata (the CASE above).
			if ( null !== $r['metadata'] ) {
				$meta_map[ (int) $r['provider_id'] ][ (string) $r['metric_key'] ] = sadanalytics_decode_metadata( $r['metadata'] );
			}
			if ( null === $r['value'] ) {
				continue;
			}
			$map[ (int) $r['provider_id'] ][ (string) $r['metric_key'] ] = (int) $r['value'];
		}
		return array(
			'values' => $map,
			'meta'   => $meta_map,
		);
	}

	/**
	 * Cohort base counts (members entering the cohort, period_offset 0) per
	 * provider, as [ provider_id => base_count ], for the given active ids.
	 *
	 * @since 1.1.0
	 * @param int[] $provider_ids Active provider ids.
	 * @return array<int,int>
	 */
	private function cohort_base_counts( array $provider_ids ): array {
		global $wpdb;
		if ( empty( $provider_ids ) ) {
			return array();
		}
		$cohorts = SadAnalytics_DB_Helper::table( 'cohorts' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT provider_id, SUM(subscribers_start) AS base_count
				 FROM %i
				 WHERE period_offset = 0 AND provider_id IN (" . implode( ', ', array_fill( 0, count( $provider_ids ), '%s' ) ) . ")
				 GROUP BY provider_id",
				array_values( array_merge( array( $cohorts ), $provider_ids ) )
			),
			ARRAY_A
		);
		$base = array();
		foreach ( (array) $rows as $r ) {
			$base[ (int) $r['provider_id'] ] = (int) $r['base_count'];
		}
		return $base;
	}

	/**
	 * Monthly series for an additive metric, SUMmed across active providers
	 * (Stage 1.5.1). Valid only for additive amounts such as 'mrr'. Powers the
	 * dashboard MRR trend + the Revenue report's true Ending-MRR seam.
	 *
	 * @since 1.1.0
	 * @param string $metric_key Additive metric key (e.g. 'mrr').
	 * @param string $currency   Display (majority) currency.
	 * @return array<int,array{period_start:string,value:int}>
	 */
	public function get_aggregate_history( string $metric_key, string $currency ): array {
		global $wpdb;
		// The active-provider subquery, written inline: SadAnalytics_Provider_Manager::ids_with_status_sql() says why.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT period_start, SUM(value) AS total
				 FROM %i
				 WHERE metric_key = %s
				   AND currency = %s
				   AND value IS NOT NULL
				   AND provider_id IN ( SELECT id FROM %i WHERE status = %s )
				 GROUP BY period_start
				 ORDER BY period_start ASC",
				SadAnalytics_DB_Helper::table( 'metrics' ),
				$metric_key,
				strtoupper( $currency ),
				SadAnalytics_DB_Helper::table( 'providers' ),
				SadAnalytics_Provider_Base::STATUS_ACTIVE
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'period_start' => (string) $row['period_start'],
				'value'        => (int) $row['total'],
			);
		}
		return $out;
	}

	/**
	 * usort comparator: MRR descending. Named (not a closure) so it stays
	 * removable/testable and matches the codebase's no-anonymous-callback rule.
	 *
	 * @since 1.1.0
	 * @param array $a Row with int 'mrr'.
	 * @param array $b Row with int 'mrr'.
	 * @return int
	 */
	public static function sort_by_mrr_desc( array $a, array $b ): int {
		return (int) $b['mrr'] - (int) $a['mrr'];
	}

	/**
	 * Total customer count across all active providers (Stage 1.5.1 dashboard hero).
	 *
	 * @since 1.1.0
	 * @return int
	 */
	public function count_customers_total(): int {
		global $wpdb;
		$act = SadAnalytics_Model_Customer::activity_exists_sql( 'c' );
		// The active-provider subquery, written inline: SadAnalytics_Provider_Manager::ids_with_status_sql() says why.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$act} is SadAnalytics_Model_Customer::activity_exists_sql(), the shared customer-activity rule, kept as one definition; the tables and the status are placeholders.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i c
				 WHERE c.provider_id IN ( SELECT id FROM %i WHERE status = %s )
				   AND {$act}",
				SadAnalytics_DB_Helper::table( 'customers' ),
				SadAnalytics_DB_Helper::table( 'providers' ),
				SadAnalytics_Provider_Base::STATUS_ACTIVE
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Read the combined dashboard extras published by
	 * SadAnalytics_Metrics_Calculator::publish_combined_dashboard_metrics() under the
	 * sentinel provider_id 0. Reads the LATEST row per key via MAX(period_start)
	 * (not `= today`) so a render on any day before the next sync has run still
	 * returns the most recently published value instead of nothing. Mirrors
	 * get_snapshot()'s as-of-today query shape + reuses key_rows_by_metric() for
	 * the row-to-map decoding (same value/metadata shape).
	 *
	 * Cold-start fallback: on a site whose sentinel rows have never been published
	 * (e.g. immediately after this feature deploys, before the next sync reaches
	 * STAGE_METRICS), each key is individually live-computed instead of returning
	 * a blank/zero value — otherwise the dashboard would regress to 0/blank until
	 * the next sync. The presence check is on the metric_key ENTRY in the map
	 * (`array_key_exists`), not the value: a row that exists with a SQL NULL value
	 * (e.g. insufficient-data) is a legitimate published signal and must NOT
	 * trigger the live fallback.
	 *
	 * @since 1.2.7
	 * @since 1.2.32 Added the 'referral_sources' key (task 2, customer-sources-pie).
	 * @since 1.2.34 Added billing_periods_published / referral_sources_published.
	 *               They report whether the metric ROW EXISTS, which is a
	 *               different question from whether its breakdown is empty --
	 *               read the note beside them below before using either.
	 * @param string $currency Majority currency.
	 * @return array{trial_conversion_bps:?int,wp_signup_conversion:array,customer_count:int,billing_periods:array,billing_periods_published:bool,referral_sources:array,referral_sources_published:bool}
	 */
	public function get_combined_dashboard_extras( string $currency ): array {
		global $wpdb;
		$currency = strtoupper( $currency );
		$pid      = SadAnalytics_Metrics_Calculator::PROVIDER_ID_COMBINED;
		$keys     = array(
			SadAnalytics_Metrics_Calculator::METRIC_TRIAL_CONV_COMBINED,
			SadAnalytics_Metrics_Calculator::METRIC_WP_SIGNUP_COMBINED,
			SadAnalytics_Metrics_Calculator::METRIC_CUSTOMER_COUNT,
			SadAnalytics_Metrics_Calculator::METRIC_BILLING_PERIODS,
			SadAnalytics_Metrics_Calculator::METRIC_REFERRAL_SOURCES,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.metric_key, m.value, m.metadata
				 FROM %i m
				 WHERE m.provider_id = %d
				   AND m.currency    = %s
				   AND m.metric_key  IN (" . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ")
				   AND m.period_start = (
				     SELECT MAX(m2.period_start) FROM %i m2
				     WHERE m2.provider_id = m.provider_id
				       AND m2.currency    = m.currency
				       AND m2.metric_key  = m.metric_key
				   )",
				array_merge( array( SadAnalytics_DB_Helper::table( 'metrics' ), $pid, $currency ), $keys, array( SadAnalytics_DB_Helper::table( 'metrics' ) ) )
			),
			ARRAY_A
		);
		$map = self::key_rows_by_metric( $rows );

		$tk = SadAnalytics_Metrics_Calculator::METRIC_TRIAL_CONV_COMBINED;
		$wk = SadAnalytics_Metrics_Calculator::METRIC_WP_SIGNUP_COMBINED;
		$ck = SadAnalytics_Metrics_Calculator::METRIC_CUSTOMER_COUNT;

		// array_key_exists (not isset/truthiness): a published row with a SQL NULL
		// value must be honored as-is, not treated as "no row" and re-computed live.
		$trial_conversion_bps = array_key_exists( $tk, $map )
			? $map[ $tk ]['value']
			: SadAnalytics_Metrics_Calculator::trial_conversion_bps_combined();

		if ( array_key_exists( $wk, $map ) ) {
			$wp_signup_conversion = array(
				'rate_bps' => $map[ $wk ]['value'],
				'meta'     => $map[ $wk ]['metadata'],
			);
		} else {
			$wp_signup_conversion = SadAnalytics_Metrics_Calculator::wp_signup_conversion_combined();
		}

		$customer_count = array_key_exists( $ck, $map )
			? (int) $map[ $ck ]['value']
			: $this->count_customers_total();

		$bp_key = SadAnalytics_Metrics_Calculator::METRIC_BILLING_PERIODS;
		// key_rows_by_metric() already decoded metadata to an array; use it directly
		// (no re-decode). No live-compute fallback here (unlike the 3 keys above):
		// this metric has no cheap live-equivalent read path, so until it is
		// published the dashboard has no figures to break down.
		//
		// ⚠ "UNPUBLISHED" AND "PUBLISHED BUT EMPTY" ARE DIFFERENT FACTS AND THE
		// CALLER MUST BE ABLE TO TELL THEM APART. Both arrive here as an empty
		// array, but one means "not calculated yet" and the other means "there is
		// genuinely nothing in this breakdown". Reporting the second when the
		// first is true tells a site with hundreds of active subscriptions that it
		// has none -- reachable on every first sync, because the fetch stage writes
		// customers before SadAnalytics_Post_Sync reaches STAGE_METRICS, and again on any
		// install whose post-sync chain aborted after fetch. The customer count
		// cannot stand in for this: it live-computes when ITS row is absent (above)
		// while these two do not, so the three disagree in exactly that window.
		$billing_published = array_key_exists( $bp_key, $map );
		$billing_periods   = ( $billing_published && is_array( $map[ $bp_key ]['metadata'] ) ) ? $map[ $bp_key ]['metadata'] : array();

		$rs_key = SadAnalytics_Metrics_Calculator::METRIC_REFERRAL_SOURCES;
		// Same shape as billing_periods above, and published SEPARATELY: this key
		// only exists @since 1.2.32, so an install upgraded from an earlier version
		// has billing rows and no referral row until its next sync. One shared
		// "have the metrics run" flag would be wrong for exactly that site.
		$referral_published = array_key_exists( $rs_key, $map );
		$referral_sources   = ( $referral_published && is_array( $map[ $rs_key ]['metadata'] ) )
			? $map[ $rs_key ]['metadata']
			: array(
				'by_mrr'                      => array(),
				'by_count'                    => array(),
				'tagged_in_pie'               => 0,
				'tagged_without_subscription' => 0,
			);
		// total_customers rides the already-fetched customer_count value rather
		// than adding a query of its own.
		$referral_sources['total_customers'] = $customer_count;

		return array(
			'trial_conversion_bps'       => $trial_conversion_bps,
			'wp_signup_conversion'       => $wp_signup_conversion,
			'customer_count'             => $customer_count,
			'billing_periods'            => $billing_periods,
			'billing_periods_published'  => $billing_published,
			'referral_sources'           => $referral_sources,
			'referral_sources_published' => $referral_published,
		);
	}

	/**
	 * Hero comparison bundle: current + baseline per combined money/count key, the
	 * full sparkline series (sentinel-0 rows), and per-provider rate current/baseline.
	 * ONE query (pre-resolved provider id list), wrapped in SadAnalytics_Report_Cache so a
	 * warm dashboard re-render is a cache hit.
	 *
	 * @since 1.2.24
	 * @param string $currency       Majority currency.
	 * @param string $current_month  Y-m-01.
	 * @param string $baseline_month Y-m-01.
	 * @return array{current:array<string,?int>,baseline:array<string,?int>,series:array<string,array<string,int>>,rates:array<int,array<string,array<string,int>>>,live_nrr_bps:?int}
	 */
	public function get_comparison_bundle( string $currency, string $current_month, string $baseline_month ): array {
		$currency = strtoupper( $currency );
		$ck       = array( 'cur' => $currency, 'c' => $current_month, 'b' => $baseline_month );
		$cached   = SadAnalytics_Report_Cache::get( 'dash:compare', $ck );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$money_keys = array_merge( SadAnalytics_Comparable_History::COMBINED_ADDITIVE_KEYS, SadAnalytics_Comparable_History::COMBINED_WEIGHTED_KEYS );
		/**
		 * Filters the comparable money/count metric key set read by
		 * get_comparison_bundle().
		 *
		 * @since 1.2.24
		 * @param string[] $money_keys Comparable money/count metric keys (SadAnalytics_Comparable_History::KEY_* values).
		 */
		$money_keys = (array) apply_filters( 'sadanalytics_comparable_metric_keys', $money_keys );
		$rate_keys  = SadAnalytics_Comparable_History::FORWARD_RATE_KEYS;
		// $all_keys is used ONLY for the metric_key IN (...) fetch below -- KEY_NRR_LIVE
		// must never be added to $money_keys / $rate_keys / COMBINED_ADDITIVE_KEYS (that
		// would leak it into the $current/$baseline series or corrupt
		// publish_combined_history()'s additive summing).
		$all_keys = array_merge( $money_keys, $rate_keys, array( SadAnalytics_Comparable_History::KEY_NRR_LIVE ) );

		$from = gmdate( 'Y-m-01', strtotime( $current_month . ' -' . ( SadAnalytics_Comparable_History::WINDOW_MONTHS - 1 ) . ' months UTC' ) );
		$lo   = min( $from, $baseline_month );

		list( $ids, ) = $this->active_provider_meta();
		$prov_ids     = array_merge( array( SadAnalytics_Metrics_Calculator::PROVIDER_ID_COMBINED ), $ids );
		$args         = array_values( array_merge( array( SadAnalytics_DB_Helper::table( 'metrics' ) ), $prov_ids, $all_keys, array( $currency, $lo, $current_month ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT provider_id, metric_key, period_start, value
				 FROM %i
				 WHERE provider_id IN (" . implode( ', ', array_fill( 0, count( $prov_ids ), '%s' ) ) . ") AND metric_key IN (" . implode( ', ', array_fill( 0, count( $all_keys ), '%s' ) ) . ") AND currency = %s
				   AND value IS NOT NULL AND period_start BETWEEN %s AND %s
				 ORDER BY period_start ASC",
				$args
			),
			ARRAY_A
		);

		$combined = SadAnalytics_Metrics_Calculator::PROVIDER_ID_COMBINED;
		$series   = array();
		$rates    = array();
		$live_nrr = null;
		foreach ( (array) $rows as $r ) {
			$pid = (int) $r['provider_id'];
			$key = (string) $r['metric_key'];
			$mo  = (string) $r['period_start'];
			$val = (int) $r['value'];
			if ( $pid === $combined && in_array( $key, $money_keys, true ) ) {
				$series[ $key ][ $mo ] = $val;
			} elseif ( in_array( $key, $rate_keys, true ) ) {
				$slot = ( $mo === $current_month ) ? 'current' : ( ( $mo === $baseline_month ) ? 'baseline' : '' );
				if ( '' !== $slot ) {
					$rates[ $pid ][ $key ][ $slot ] = $val;
				}
			} elseif ( $pid === $combined && SadAnalytics_Comparable_History::KEY_NRR_LIVE === $key && $mo === $current_month ) {
				$live_nrr = $val;
			}
		}

		$current  = array();
		$baseline = array();
		foreach ( $money_keys as $k ) {
			$current[ $k ]  = isset( $series[ $k ][ $current_month ] ) ? (int) $series[ $k ][ $current_month ] : null;
			$baseline[ $k ] = isset( $series[ $k ][ $baseline_month ] ) ? (int) $series[ $k ][ $baseline_month ] : null;
		}
		$out = array(
			'current'      => $current,
			'baseline'     => $baseline,
			'series'       => $series,
			'rates'        => $rates,
			'live_nrr_bps' => $live_nrr,
		);
		SadAnalytics_Report_Cache::set( 'dash:compare', $ck, $out );
		return $out;
	}

	// -------------------------------------------------------------------------
	// Dashboard slicers — pure derivations from a single metric map
	// ( [ provider_id => [ metric_key => int ] ] ). One SQL query (latest_metric_map)
	// produces the map; these reproduce the per-shape PHP that used to live inline
	// in the four separate dashboard-only reader methods, so the dashboard derives
	// every shape from one read instead of four.
	// -------------------------------------------------------------------------

	/**
	 * Sum additive snapshot metrics across providers and subscriber-weight the LTV
	 * average. Pure. LTV is weighted by each provider's active_subscribers; with no
	 * subscriber weights it falls back to a simple mean.
	 *
	 * @since 1.1.0
	 * @param array $map  [ provider_id => [ metric_key => int ] ].
	 * @param array $keys Snapshot metric keys to return (others ignored).
	 * @return array<string,int|null>
	 */
	public static function aggregate_snapshot_from_map( array $map, array $keys ): array {
		$out      = array_fill_keys( $keys, null );
		$additive = array_values( array_intersect( self::ADDITIVE_SNAPSHOT_KEYS, $keys ) );
		$weighted = array_values( array_intersect( self::WEIGHTED_SNAPSHOT_KEYS, $keys ) );

		// Per weighted key: [ weighted_sum, weight, simple_sum, count ].
		$wacc = array();
		foreach ( $weighted as $wk ) {
			$wacc[ $wk ] = array( 0, 0, 0, 0 );
		}

		foreach ( $map as $metrics ) {
			foreach ( $additive as $k ) {
				if ( isset( $metrics[ $k ] ) ) {
					$out[ $k ] = (int) ( null === $out[ $k ] ? 0 : $out[ $k ] ) + (int) $metrics[ $k ];
				}
			}
			$subs = isset( $metrics['active_subscribers'] ) ? (int) $metrics['active_subscribers'] : 0;
			foreach ( $weighted as $wk ) {
				if ( ! isset( $metrics[ $wk ] ) ) {
					continue;
				}
				$wacc[ $wk ][0] += (int) $metrics[ $wk ] * $subs;
				$wacc[ $wk ][1] += $subs;
				$wacc[ $wk ][2] += (int) $metrics[ $wk ];
				$wacc[ $wk ][3] += 1;
			}
		}

		foreach ( $weighted as $wk ) {
			list( $wsum, $weight, $simple, $count ) = $wacc[ $wk ];
			if ( $count > 0 ) {
				$out[ $wk ] = $weight > 0
					? (int) round( $wsum / $weight )
					: (int) round( $simple / $count );
			}
		}

		return $out;
	}

	/**
	 * Combined ARPU in cents = combined MRR / combined paying subscribers.
	 * Returns null when there are no paying subscribers. Pure.
	 *
	 * @since 1.2.0
	 * @param int $mrr_cents          Combined MRR (cents).
	 * @param int $paying_subscribers Combined distinct paying customers.
	 * @return int|null
	 */
	public static function combined_arpu( int $mrr_cents, int $paying_subscribers ): ?int {
		if ( $paying_subscribers <= 0 ) {
			return null;
		}
		return (int) round( $mrr_cents / max( 1, $paying_subscribers ) );
	}

	/**
	 * Per-provider MRR + subscriber rows (MRR descending), omitting providers with
	 * zero/absent MRR or no metadata. Pure.
	 *
	 * @since 1.1.0
	 * @param array $map  [ provider_id => [ metric_key => int ] ].
	 * @param array $meta [ provider_id => [ provider_type, name ] ].
	 * @return array<int,array{provider_type:string,name:string,mrr:int,subscriptions:int}>
	 */
	public static function mrr_by_provider_from_map( array $map, array $meta ): array {
		$out = array();
		foreach ( $map as $pid => $vals ) {
			$mrr = isset( $vals['mrr'] ) ? (int) $vals['mrr'] : 0;
			if ( $mrr <= 0 || ! isset( $meta[ $pid ] ) ) {
				continue;
			}
			$out[] = array(
				'provider_type' => $meta[ $pid ]['provider_type'],
				'name'          => $meta[ $pid ]['name'],
				'mrr'           => $mrr,
				'subscriptions' => isset( $vals['active_subscriptions'] ) ? (int) $vals['active_subscriptions'] : 0,
			);
		}
		usort( $out, array( __CLASS__, 'sort_by_mrr_desc' ) );
		return $out;
	}

	/**
	 * Per-provider 90-day retention rows, one per active provider id, pairing the
	 * latest retention_90day with the cohort base count. null retention where
	 * absent. `meta` carries the retention_90day metadata (cohort_count,
	 * pooled_subscribers, window_months, thresholds, insufficient_data) decoded
	 * by latest_metric_map(), or null when the provider has no such row yet --
	 * lets the dashboard hero explain a "not enough history" empty state with
	 * the real reason instead of a generic caption (@since 1.2.30). Pure.
	 *
	 * @since 1.1.0
	 * @param array $map      [ provider_id => [ metric_key => int ] ].
	 * @param array $base     [ provider_id => base_count ].
	 * @param array $meta     [ provider_id => [ provider_type, name ] ].
	 * @param array $ids      Ordered active provider ids.
	 * @param array $meta_map [ provider_id => [ metric_key => decoded_metadata_array ] ], @since 1.2.30.
	 * @return array<int,array{provider_type:string,name:string,retention_bps:?int,base_count:int,meta:?array}>
	 */
	public static function retention_from_map( array $map, array $base, array $meta, array $ids, array $meta_map = array() ): array {
		$out = array();
		foreach ( $ids as $pid ) {
			$out[] = array(
				'provider_type' => $meta[ $pid ]['provider_type'],
				'name'          => $meta[ $pid ]['name'],
				'retention_bps' => isset( $map[ $pid ]['retention_90day'] ) ? (int) $map[ $pid ]['retention_90day'] : null,
				'base_count'    => isset( $base[ $pid ] ) ? (int) $base[ $pid ] : 0,
				'meta'          => isset( $meta_map[ $pid ]['retention_90day'] ) && is_array( $meta_map[ $pid ]['retention_90day'] )
					? $meta_map[ $pid ]['retention_90day'] : null,
			);
		}
		return $out;
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Key metric rows by metric_key: the value as an int (NULL kept as null) and the
	 * metadata decoded.
	 *
	 * Its callers, get_snapshot() (twice) and get_combined_dashboard_extras(), run
	 * their own prepared statements and hand it the rows. Until 1.3.2 it was
	 * fetch_keyed_rows( $prepared_sql ) and ran the query itself; the wordpress.org
	 * review flags SQL a method receives as a parameter.
	 *
	 * @since 1.3.2
	 * @param array|null $rows Rows from $wpdb->get_results( …, ARRAY_A ), each with
	 *                         metric_key, value and metadata.
	 * @return array<string, array{value: ?int, metadata: array}>
	 */
	private static function key_rows_by_metric( $rows ): array {
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['metric_key'] ] = array(
				'value'    => ( null === $row['value'] ) ? null : (int) $row['value'],
				'metadata' => sadanalytics_decode_metadata( $row['metadata'] ),
			);
		}
		return $out;
	}

}
