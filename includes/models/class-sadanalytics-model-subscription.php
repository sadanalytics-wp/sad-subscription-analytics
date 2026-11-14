<?php
/**
 * Subscription model — upsert and event detection.
 *
 * @package Sad_Subscription_Analytics
 */
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL here interpolates only table names (SadAnalytics_DB_Helper::table() and core tables, from $wpdb->prefix) and fixed fragments built from class constants; every value is a $wpdb->prepare() placeholder.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Model_Subscription
 *
 * Handles bulk upsert of wp_sadanalytics_subscriptions and writes subscription events
 * to wp_sadanalytics_subscription_events whenever a status or plan change is detected.
 *
 * @since 1.0.0
 */
class SadAnalytics_Model_Subscription {

	/**
	 * Option key: armed when a pricing-logic upgrade requires a one-shot
	 * suppression of amount_changed events on the next full recompute.
	 *
	 * Holds a provider_id => 1 map, not a scalar. Read it through
	 * amount_events_suppressed(), clear it through clear_recompute_suppression().
	 *
	 * @since 1.1.0
	 * @since 1.2.34 Per-provider map (was a single site-wide flag).
	 */
	const OPTION_RECOMPUTE_PENDING = 'sadanalytics_pricing_recompute_pending';

	/**
	 * Option key: the last pricing-logic version seen by each PROVIDER.
	 * Compared against SADANALYTICS_PRICING_LOGIC_VERSION at sync start.
	 *
	 * Holds a provider_id => version map, not a scalar. ⚠ A pre-1.2.34 scalar is
	 * still honoured as a FLOOR across every provider — see maybe_arm_recompute().
	 *
	 * @since 1.1.0
	 * @since 1.2.34 Per-provider map (was a single site-wide scalar).
	 */
	const OPTION_PRICING_LOGIC_VERSION = 'sadanalytics_pricing_logic_version';

	/**
	 * Upsert a batch of normalized subscription records.
	 *
	 * Detects status_change and plan_change events by comparing incoming data
	 * against existing DB rows. New subscriptions that already appear cancelled
	 * receive a bootstrapped historical status_change event.
	 *
	 * Internally chunked at SadAnalytics_DB_Helper::UPSERT_CHUNK_SIZE records — the
	 * whole per-record pipeline (id-map lookups, row/event build, bulk upsert,
	 * event subscription_id resolution, event insert) runs once per chunk
	 * rather than once for the whole batch, bounding every IN-list and
	 * multi-row statement against max_allowed_packet. Chunk boundaries never
	 * split a single record's row/event pair, so the result is identical to
	 * an unchunked run.
	 *
	 * @since 1.0.0
	 * @param int    $provider_id DB row ID from wp_sadanalytics_providers.
	 * @param array  $records     Normalized subscription arrays from the provider.
	 * @param string $now         UTC datetime string for created_at / updated_at.
	 * @return int Number of records processed.
	 */
	public function upsert_batch( int $provider_id, array $records, string $now ): int {
		if ( empty( $records ) ) {
			return 0;
		}

		foreach ( array_chunk( $records, SadAnalytics_DB_Helper::UPSERT_CHUNK_SIZE ) as $chunk ) {
			$this->upsert_chunk( $provider_id, $chunk, $now );
		}

		return count( $records );
	}

	/**
	 * Upsert a single chunk of subscription records (see upsert_batch()).
	 *
	 * ⚠ STATUS IS STORED VERBATIM. This layer is provider-agnostic and does not
	 * translate any provider's vocabulary -- that is each provider's own job, at
	 * its own boundary. It used to carry a second copy of Stripe's
	 * `canceled` -> `cancelled` translation, which hard-coded one provider's
	 * spelling into code serving all of them and put the rule in two places that
	 * could drift.
	 *
	 * Verified before removing it, BY INGRESS PATH rather than by matching the
	 * literal:
	 *
	 *   - upsert_batch() is called from production code in exactly one place,
	 *     SadAnalytics_Sync_Subscriptions::process_batch() (two call sites, the budget-yield
	 *     exit and the normal one). The dev seeder in scripts/ also calls it, but
	 *     scripts/ is excluded from the release ZIP and emits `cancelled` directly.
	 *   - Stripe translates at its own boundary; a non-Stripe connector's
	 *     offline reader can only produce 'active' or 'cancelled' -- by
	 *     construction it has no other return value; the manual provider
	 *     returns no subscription records at all.
	 *   - SadAnalytics_Manual_Entry and SadAnalytics_Pattern_Detector write this table DIRECTLY,
	 *     bypassing this method, and use SadAnalytics_Subscription_Status constants.
	 *
	 * ⚠ TWO FILTER ROUTES CAN STILL DELIVER AN UNTRANSLATED STATUS, and the
	 * deleted copy was incidentally catching both:
	 *   - `sadanalytics_normalize_subscription` fires on the Stripe record AFTER the
	 *     translation, so a callback may set any status it likes. ⚠ AND IT
	 *     TAKES THE WHOLE RECORD, NOT JUST ITS STATUS:
	 *     `apply_filters( 'sadanalytics_normalize_subscription', $data, … )` hands over
	 *     every field, so a callback can put anything in any of them --
	 *     including the DATE fields resolve_birth_occurred_at() reads, which
	 *     is why that method points HERE rather than restating it. ⚠ THREE
	 *     DRAFTS FILED THIS IN THE WRONG PLACE: the pointer named this block
	 *     while the sentence sat in the list above it, so the two halves of
	 *     one adjudication named two different blocks in the same file;
	 *   - `sadanalytics_active_providers` can inject a virtual provider that the sync path
	 *     uses without it ever passing through `sadanalytics_register_providers`.
	 * Both are filters doing exactly what filters are for, and the old ternary
	 * only ever covered one spelling of one provider's vocabulary, so it was never
	 * the guard it looked like. The contract is documented on all three hooks.
	 *
	 * (An earlier draft said "ONE ROUTE" and named only the first.)
	 *
	 * @since 1.2.7
	 * @since 1.2.34 The customer-id map, the birth timestamp, both writes and the
	 *               bootstrap id back-fill are private seams. The per-record event
	 *               construction deliberately did NOT move: every candidate block
	 *               reads six or seven distinct locals, and a seam declaring six
	 *               parameters is the shape the next task exists to remove.
	 * @param int    $provider_id DB row ID from wp_sadanalytics_providers.
	 * @param array  $records     Normalized subscription arrays (one chunk).
	 * @param string $now         UTC datetime string for created_at / updated_at.
	 * @return void
	 */
	private function upsert_chunk( int $provider_id, array $records, string $now ): void {
		$subs_table   = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$events_table = SadAnalytics_DB_Helper::table( 'subscription_events' );

		$customer_id_map = self::fetch_customer_id_map( $provider_id, $records );
		$existing_map = $this->fetch_existing( $provider_id, array_column( $records, 'provider_subscription_id' ) );

		$rows   = array();
		$events = array();

		foreach ( $records as $record ) {
			$psid        = $record['provider_subscription_id'];
			$customer_id = isset( $customer_id_map[ $record['provider_customer_id'] ?? '' ] ) ? $customer_id_map[ $record['provider_customer_id'] ] : 0;

			$monthly = isset( $record['monthly_amount'] )
				? (int) $record['monthly_amount']
				: $this->compute_monthly_amount(
					(int) $record['amount'],
					(string) ( isset( $record['interval_unit'] ) ? $record['interval_unit'] : '' ),
					(int) ( isset( $record['interval_count'] ) ? $record['interval_count'] : 1 )
				);

			$row = array(
				'provider_id'              => $provider_id,
				'customer_id'              => $customer_id,
				'provider_subscription_id' => $psid,
				'source'                   => isset( $record['source'] ) ? $record['source'] : 'native',
				'status'                   => $record['status'],
				'plan_id'                  => isset( $record['plan_id'] ) ? $record['plan_id'] : '',
				'plan_name'                => isset( $record['plan_name'] ) ? $record['plan_name'] : null,
				'amount'                   => (int) $record['amount'],
				'monthly_amount'           => $monthly,
				'currency'                 => sadanalytics_normalize_currency( isset( $record['currency'] ) ? $record['currency'] : null ),
				'interval_unit'            => isset( $record['interval_unit'] ) ? $record['interval_unit'] : '',
				'interval_count'           => (int) ( isset( $record['interval_count'] ) ? $record['interval_count'] : 1 ),
				'trial_end'                => isset( $record['trial_end'] ) ? $record['trial_end'] : null,
				'started_at'               => isset( $record['started_at'] ) ? $record['started_at'] : null,
				'current_period_start'     => isset( $record['current_period_start'] ) ? $record['current_period_start'] : null,
				'current_period_end'       => isset( $record['current_period_end'] ) ? $record['current_period_end'] : null,
				'cancelled_at'             => isset( $record['cancelled_at'] ) ? $record['cancelled_at'] : null,
				'ended_at'                 => isset( $record['ended_at'] ) ? $record['ended_at'] : null,
				'cancel_at_period_end'     => ! empty( $record['cancel_at_period_end'] ) ? 1 : 0,
				'cancel_at'                => isset( $record['cancel_at'] ) ? $record['cancel_at'] : null,
				'resumes_at'               => isset( $record['resumes_at'] ) ? $record['resumes_at'] : null,
				'cancellation_reason'      => isset( $record['cancellation_reason'] ) ? $record['cancellation_reason'] : null,
				'metadata'                 => sadanalytics_encode_metadata( isset( $record['metadata'] ) ? $record['metadata'] : null ),
				'updated_at'               => $now,
				'created_at'               => $now,
			);

			$rows[] = $row;

			if ( isset( $existing_map[ $psid ] ) ) {
				$existing = $existing_map[ $psid ];

				// Status change event — occurred_at uses the most accurate available timestamp.
				if ( $existing['status'] !== $row['status'] ) {
					$events[] = array(
						'provider_id'              => $provider_id,
						'subscription_id'          => (int) $existing['id'],
						'provider_subscription_id' => $psid,
						'event_type'               => SadAnalytics_Event_Type::STATUS_CHANGED,
						'occurred_at'              => $this->resolve_status_change_time(
							$existing['status'],
							$row['status'],
							$record,
							$now
						),
						'metadata'                 => wp_json_encode( array(
							'from_value' => $existing['status'],
							'to_value'   => $row['status'],
						) ),
						'created_at'               => $now,
					);
				}

				// Plan change event — detected by plan_id, not amount.
				$existing_plan = isset( $existing['plan_id'] ) ? $existing['plan_id'] : '';
				if ( ! empty( $record['plan_id'] ) && $existing_plan !== $record['plan_id'] ) {
					$events[] = array(
						'provider_id'              => $provider_id,
						'subscription_id'          => (int) $existing['id'],
						'provider_subscription_id' => $psid,
						'event_type'               => SadAnalytics_Event_Type::PLAN_CHANGED,
						'occurred_at'              => isset( $record['current_period_start'] ) ? $record['current_period_start'] : $now,
						'metadata'                 => wp_json_encode( array(
							'from_value'  => $existing_plan,
							'to_value'    => $record['plan_id'],
							'from_amount' => isset( $existing['monthly_amount'] ) ? (int) $existing['monthly_amount'] : 0,
							'to_amount'   => (int) $monthly,
							'currency'    => sadanalytics_normalize_currency( isset( $record['currency'] ) ? $record['currency'] : null ),
						) ),
						'created_at'               => $now,
					);
				}

				// Amount change on the SAME plan (B9) — seat/quantity/price moves the
				// monthly amount without a plan_id change. Suppressed for metered subs.
				$old_monthly = isset( $existing['monthly_amount'] ) ? (int) $existing['monthly_amount'] : 0;
				$same_plan   = ( $existing_plan === ( isset( $record['plan_id'] ) ? $record['plan_id'] : '' ) );
				$is_metered  = ! empty( $record['is_metered'] );
				if ( $same_plan && self::should_emit_amount_changed( $old_monthly, (int) $monthly, $is_metered, self::amount_events_suppressed( $provider_id ) ) ) {
					$events[] = array(
						'provider_id'              => $provider_id,
						'subscription_id'          => (int) $existing['id'],
						'provider_subscription_id' => $psid,
						'event_type'               => SadAnalytics_Event_Type::AMOUNT_CHANGED,
						'occurred_at'              => isset( $record['current_period_start'] ) ? $record['current_period_start'] : $now,
						'metadata'                 => wp_json_encode( array(
							'from_value'  => $existing_plan,
							'to_value'    => $existing_plan,
							'from_amount' => $old_monthly,
							'to_amount'   => (int) $monthly,
							'currency'    => sadanalytics_normalize_currency( isset( $record['currency'] ) ? $record['currency'] : null ),
						) ),
						'created_at'               => $now,
					);
				}
			} else {
				// Bootstrap events for every subscription seen for the first time,
				// INCLUDING paused (it was active before pausing, so it still gets a
				// birth event; there is no separate pause event as no paused_at column
				// exists). subscription_id is 0 here; a second-pass SELECT resolves it
				// after bulk INSERT.
				$birth_occurred_at = self::resolve_birth_occurred_at( $record, $psid, $now );

				$birth_to_value = ( SadAnalytics_Subscription_Status::TRIALING === $row['status'] )
					? SadAnalytics_Subscription_Status::TRIALING
					: SadAnalytics_Subscription_Status::ACTIVE;

				$events[] = array(
					'provider_id'              => $provider_id,
					'subscription_id'          => 0,
					'provider_subscription_id' => $psid,
					'event_type'               => SadAnalytics_Event_Type::CREATED,
					'occurred_at'              => $birth_occurred_at,
					'metadata'                 => wp_json_encode( array(
						'from_value' => null,
						'to_value'   => $birth_to_value,
					) ),
					'created_at'               => $now,
				);

				// The WRITE half of the involuntary-churn pair: this event is
				// what SadAnalytics_Metrics_Calculator::involuntary_cancellation_sql()
				// later matches on to_value. Both halves read the same
				// DUNNING_STATUSES so widening the set cannot move one without
				// the other.
				if ( in_array( $row['status'], SadAnalytics_Metrics_Calculator::DUNNING_STATUSES, true ) ) {
					// Historical timestamp (dunning began around the current period
					// start), NOT $now: a $now stamp can misclassify an old-dunning
					// cancel as involuntary within 30 days of the first sync.
					$dunning_at = isset( $record['current_period_start'] ) ? $record['current_period_start'] : $birth_occurred_at;
					$events[]   = array(
						'provider_id'              => $provider_id,
						'subscription_id'          => 0,
						'provider_subscription_id' => $psid,
						'event_type'               => SadAnalytics_Event_Type::STATUS_CHANGED,
						'occurred_at'              => $dunning_at,
						'metadata'                 => wp_json_encode( array(
							'from_value' => SadAnalytics_Subscription_Status::ACTIVE,
							'to_value'   => $row['status'],
						) ),
						'created_at'               => $now,
					);
				}

				if ( SadAnalytics_Subscription_Status::CANCELLED === $row['status'] && ! empty( $record['cancelled_at'] ) ) {
					$events[] = array(
						'provider_id'              => $provider_id,
						'subscription_id'          => 0,
						'provider_subscription_id' => $psid,
						'event_type'               => SadAnalytics_Event_Type::CANCELLED,
						'occurred_at'              => $record['cancelled_at'],
						'metadata'                 => wp_json_encode( array(
							'from_value' => SadAnalytics_Subscription_Status::ACTIVE,
							'to_value'   => SadAnalytics_Subscription_Status::CANCELLED,
						) ),
						'created_at'               => $now,
					);
				}
			}
		}

		$write_result = self::write_subscription_rows( $rows, $subs_table );

		$events = self::resolve_bootstrap_event_ids( $events, $write_result, $subs_table, $provider_id );

		self::write_subscription_events( $events, $events_table );
	}

	/**
	 * Resolve every provider customer id in this chunk to its local row id.
	 *
	 * One query for the whole chunk: a per-record lookup here is the classic
	 * query-inside-a-loop this project bans.
	 *
	 * @since 1.2.34
	 * @param int   $provider_id Provider row ID.
	 * @param array $records     Normalized subscription arrays (one chunk).
	 * @return array Map of provider_customer_id => local customer id.
	 */
	private static function fetch_customer_id_map( int $provider_id, array $records ): array {
		$customer_id_map = SadAnalytics_DB_Helper::fetch_id_map(
			SadAnalytics_DB_Helper::table( 'customers' ),
			'provider_customer_id',
			$provider_id,
			sadanalytics_extract_unique( $records, 'provider_customer_id' )
		);

		return $customer_id_map;
	}

	/**
	 * When a subscription seen for the first time came into existence.
	 *
	 * started_at, else current_period_start, else the sync time -- and the last
	 * of those is logged, because a provider record with neither is a data
	 * defect that would otherwise book the subscription into the wrong history
	 * month silently.
	 *
	 * @since 1.2.34
	 * @param array  $record One normalized subscription record.
	 * @param mixed  $psid   Provider subscription id, for the log line. Untyped on
	 *                       purpose: it arrives straight from the provider record
	 *                       with no cast, and sprintf() accepts what it accepts.
	 * @param string $now    UTC datetime string for this sync run.
	 * @return mixed 'Y-m-d H:i:s' UTC in practice; untyped -- see below.
	 *
	 * ⚠ NO `: string` RETURN DECLARATION, DELIBERATELY. The value can come
	 * straight from a provider record via the `sadanalytics_normalize_subscription`
	 * filter, and a declaration would newly fatal on anything not string-
	 * coercible where the pre-extraction code passed it through. That the filter
	 * can set any FIELD of the record to anything it likes is adjudicated on
	 * upsert_chunk() itself, in the TWO FILTER ROUTES block, whose worked example
	 * is the status field. ⚠ Narrowing this sentence to "status" made the
	 * citation literally accurate and stopped it supporting the claim above it,
	 * which is about a DATE. This points there rather than restating it, and
	 * rather than pointing across files at the history fetchers, whose conclusion
	 * is the same but whose mechanism is a null from get_results().
	 */
	private static function resolve_birth_occurred_at( array $record, $psid, string $now ) {
		$birth_occurred_at = isset( $record['started_at'] ) ? $record['started_at']
			: ( isset( $record['current_period_start'] ) ? $record['current_period_start'] : null );
		if ( null === $birth_occurred_at ) {
			$birth_occurred_at = $now;
			sadanalytics_debug_log( sprintf( 'Subscription %s has no started_at — using sync time for birth event.', $psid ) );
		}

		return $birth_occurred_at;
	}

	/**
	 * Bulk-upsert this chunk's subscription rows.
	 *
	 * Returns the write result rather than a bool so resolve_bootstrap_event_ids()
	 * can skip the id back-fill when the write failed -- the ids do not exist yet.
	 * upsert_chunk() itself does not branch on it; it only passes it along.
	 *
	 * @since 1.2.34
	 * @param array  $rows       Rows to upsert.
	 * @param string $subs_table Subscriptions table name.
	 * @return int|WP_Error Rows affected, or the write error.
	 */
	private static function write_subscription_rows( array $rows, string $subs_table ) {
		// Single bulk upsert (matched on uk_subscription): new rows insert,
		// existing rows update every provider-owned column in one query;
		// created_at is preserved. The event diff in upsert_chunk() captured the
		// pre-write state before this call, so it is unaffected by this write.
		$write_result = SadAnalytics_DB_Helper::bulk_upsert( $rows, $subs_table, array( 'provider_id', 'provider_subscription_id' ) );
		if ( is_wp_error( $write_result ) ) {
			sadanalytics_debug_log( sprintf( 'bulk upsert failed for sadanalytics_subscriptions (%d rows): %s', count( $rows ), $write_result->get_error_message() ) );
		}

		return $write_result;
	}

	/**
	 * Back-fill subscription_id on the bootstrap events of newly inserted subs.
	 *
	 * ⚠ THIS FAILS SILENTLY WHEN IT FAILS. Bootstrap events are queued with
	 * subscription_id = 0 because the row they describe does not exist yet. An
	 * event left at 0 still INSERTS -- nothing errors and nothing warns -- and
	 * the metrics reader simply never matches it, so created/cancelled history
	 * thins out with no symptom at the write end.
	 *
	 * @since 1.2.34
	 * @param array           $events       Queued events.
	 * @param int|WP_Error    $write_result Result of the row upsert.
	 * @param string          $subs_table   Subscriptions table name.
	 * @param int             $provider_id  Provider row ID.
	 * @return array The events, with subscription_id resolved where possible.
	 */
	private static function resolve_bootstrap_event_ids( array $events, $write_result, string $subs_table, int $provider_id ): array {
		// Second pass: resolve subscription_id for the bootstrap events of newly
		// inserted subs in one query (they were queued with subscription_id = 0).
		// Only runs when the write succeeded — if it failed the IDs don't exist yet.
		if ( ! is_wp_error( $write_result ) ) {
			$unresolved_psids = array();
			foreach ( $events as $event ) {
				if ( 0 === $event['subscription_id'] ) {
					$unresolved_psids[] = $event['provider_subscription_id'];
				}
			}

			if ( ! empty( $unresolved_psids ) ) {
				$id_map = SadAnalytics_DB_Helper::fetch_id_map( $subs_table, 'provider_subscription_id', $provider_id, array_values( array_unique( $unresolved_psids ) ) );
				foreach ( $events as &$event ) {
					if ( 0 === $event['subscription_id'] ) {
						$event['subscription_id'] = isset( $id_map[ $event['provider_subscription_id'] ] ) ? $id_map[ $event['provider_subscription_id'] ] : 0;
					}
				}
				unset( $event );
			}
		}

		return $events;
	}

	/**
	 * Bulk-insert this chunk's subscription events, if there are any.
	 *
	 * @since 1.2.34
	 * @param array  $events       Events to insert.
	 * @param string $events_table Subscription-events table name.
	 * @return void
	 */
	private static function write_subscription_events( array $events, string $events_table ): void {
		if ( ! empty( $events ) ) {
			$events_result = SadAnalytics_DB_Helper::bulk_insert( $events, $events_table, true );
			if ( is_wp_error( $events_result ) ) {
				sadanalytics_debug_log( sprintf( 'bulk_insert failed for sadanalytics_subscription_events (%d events): %s', count( $events ), $events_result->get_error_message() ) );
			}
		}
	}

	/**
	 * Whether to emit an amount_changed event (B9). False when suppressed (a
	 * one-shot pricing-logic recompute, so a mass amount change does not register
	 * as movement), when metered, or when the amount did not actually change.
	 *
	 * @since 1.1.0
	 * @param int  $old_amount Existing monthly amount cents.
	 * @param int  $new_amount New monthly amount cents.
	 * @param bool $is_metered  Whether the sub is usage/metered.
	 * @param bool $suppressed  Whether emission is suppressed for this sync run.
	 * @return bool
	 */
	public static function should_emit_amount_changed( $old_amount, $new_amount, $is_metered, $suppressed = false ) {
		if ( $suppressed || $is_metered ) {
			return false;
		}
		return (int) $old_amount !== (int) $new_amount;
	}

	/**
	 * Whether amount_changed emission is suppressed for THIS provider (a one-shot
	 * after a pricing-logic upgrade).
	 *
	 * ⚠ PER PROVIDER SINCE 1.2.34, AND THE GLOBAL VERSION WAS A LIVE BUG. Both
	 * options were single global scalars, and SadAnalytics_Metrics_Calculator::calculate_all()
	 * deletes the flag at the end of a provider's metrics stage — so whichever
	 * provider finished first spent the one-shot for every other. The provider
	 * still mid-fetch then emitted an amount_changed for every row whose monthly
	 * amount moved purely because the pricing arithmetic changed, into the history
	 * and MRR-change surfaces. ⚠ It does NOT require the providers to sync one
	 * after another: start_sync_for_all_active() creates all their jobs in one
	 * request under a shared run_id, so their Action Scheduler chains interleave.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 Scoped to one provider (was a single global flag).
	 * @param int $provider_id Provider row ID.
	 * @return bool
	 */
	public static function amount_events_suppressed( int $provider_id ): bool {
		$map = get_option( self::OPTION_RECOMPUTE_PENDING, array() );
		return is_array( $map ) && ! empty( $map[ $provider_id ] );
	}

	/**
	 * Clear THIS provider's suppression once its rows have been recomputed.
	 *
	 * The one-shot is spent per provider, not per site. Deleting the option
	 * outright when the last provider clears keeps the healthy case free of a
	 * stray row, matching what the scalar write did.
	 *
	 * ⚠ NO STALE-PROVIDER PRUNE, DELIBERATELY, AND THE ASYMMETRY IS THE DECISION.
	 * SadAnalytics_Metrics_Calculator::write_provider_count() — the per-provider map written
	 * in the same release — prunes disconnected providers, because its value is
	 * SUMMED and a stale key inflates a user-facing number forever. This value is
	 * read per provider and never summed, so a stale key is inert for everyone
	 * else. The one case it costs: a provider armed and then disconnected before
	 * its metrics stage keeps its key, and its first sync back suppresses real
	 * amount changes until that sync's metrics stage clears it. Self-correcting
	 * after one sync, and a prune would put a query on a path that has none.
	 *
	 * @since 1.2.34
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	public static function clear_recompute_suppression( int $provider_id ): void {
		$raw = get_option( self::OPTION_RECOMPUTE_PENDING, false );
		if ( ! is_array( $raw ) ) {
			// Pre-1.2.34 scalar, or nothing armed. Fix-forward (D8): a legacy
			// scalar is dropped rather than migrated, and the next sync arms
			// per provider.
			if ( false !== $raw ) {
				delete_option( self::OPTION_RECOMPUTE_PENDING );
			}
			return;
		}

		unset( $raw[ $provider_id ] );

		if ( empty( $raw ) ) {
			delete_option( self::OPTION_RECOMPUTE_PENDING );
			return;
		}
		update_option( self::OPTION_RECOMPUTE_PENDING, $raw, true );
	}

	/**
	 * Arm the one-shot recompute suppression when THIS provider crosses the
	 * pricing-logic version boundary.
	 *
	 * Called at sync start so the flag is set before any recompute, regardless of
	 * request type. Only EXISTING installs (a prior sync has run, so rows exist
	 * that will be recomputed) are armed; a genuinely fresh install has no rows to
	 * misread and is never armed. Pre-this-batch installs have no stored version
	 * (reads as 0) and hold rows, so they ARE armed.
	 *
	 * ⚠ THE VERSION IS KEYED PER PROVIDER TOO, AND THAT IS LOAD-BEARING RATHER
	 * THAN SYMMETRY. start_sync() calls this once per provider inside a single
	 * request. With a global version scalar the first call bumped it and the
	 * second returned early, so the second provider would never arm at all —
	 * making a per-provider flag strictly worse than the global one it replaced.
	 * Each provider crosses the boundary once, on its own first sync after the bump.
	 *
	 * @since 1.1.0
	 * @since 1.2.34 Scoped to one provider (both options were global scalars).
	 * @param int $provider_id Provider row ID.
	 * @return void
	 */
	public static function maybe_arm_recompute( int $provider_id ): void {
		$raw  = get_option( self::OPTION_PRICING_LOGIC_VERSION, array() );
		$seen = is_array( $raw ) ? $raw : array();

		// ⚠ A PRE-1.2.34 SCALAR FLOORS EVERY PROVIDER, AND DISCARDING IT IS A BUG.
		// The scalar is the version the WHOLE install had already seen. Treating
		// it as "nobody has seen anything" makes the 1.2.34 UPGRADE ITSELF read as
		// a pricing-logic bump: every provider on every existing install arms on
		// its next sync with no bump at all, and that sync's REAL amount_changed
		// events are suppressed and permanently lost — the row is written with the
		// new amount, so the following sync sees no diff left to detect. An
		// earlier draft did exactly that while its comment claimed the opposite.
		$floor = is_array( $raw ) ? 0 : (int) $raw;

		if ( max( (int) ( $seen[ $provider_id ] ?? 0 ), $floor ) >= (int) SADANALYTICS_PRICING_LOGIC_VERSION ) {
			return;
		}

		// ⚠ ASK THE QUESTION THE ARMING RULE ACTUALLY DEPENDS ON: does this provider
		// hold rows that the new logic will recompute? Nothing else is equivalent,
		// and two earlier drafts each got this wrong in a different direction.
		//
		//  - SadAnalytics_Sync_Job::has_run() is SITE-WIDE, so a provider connected AFTER
		//    the bump — whose rows were fetched under the new logic from the start
		//    — was armed on another provider's history.
		//  - SadAnalytics_Sync_Job::has_completed_full() is per provider but too NARROW, and
		//    it fails in states that hold rows: a full sync stalled in `processing`
		//    (which HAS_RUN_STATUSES counts and this does not), and — reachably, on
		//    any long-lived install — after SadAnalytics_Sync_Manager::sweep_old_jobs() has
		//    retired the original completed full job under JOBS_RETENTION_DAYS /
		//    JOBS_KEEP_PER_PROVIDER. Both leave real rows unsuppressed, which is the
		//    exact event this method exists to prevent. ⚠ And it is unrecoverable:
		//    the version stamp below is written whether or not arming happened, so a
		//    provider that misses its one chance never gets another.
		//
		// The subscriptions table answers it directly and cannot rot. The version
		// gate above returns first, so this runs only when a provider crosses the
		// boundary — its first sync ever, or its first after a bump. That includes
		// every onboarding sync, so it is not the rarity "crossing path" suggests.
		global $wpdb;
		$this_provider_has_rows = null !== $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT 1 FROM ' . SadAnalytics_DB_Helper::table( 'subscriptions' ) . ' WHERE provider_id = %d LIMIT 1',
			$provider_id
		) );

		// ⚠ get_var() returns null for a FAILED query as well as an empty result. Not
		// arming is the safe half; stamping the version anyway is not, because the
		// stamp is what makes a miss permanent — the same unrecoverability this gate
		// rejects has_completed_full() for. Bail before the stamp so the next sync
		// retries. (Same shape as sweep_old_jobs()'s last_error check.)
		if ( '' !== $wpdb->last_error ) {
			return;
		}

		if ( $this_provider_has_rows ) {
			$armed = get_option( self::OPTION_RECOMPUTE_PENDING, array() );
			if ( ! is_array( $armed ) ) {
				$armed = array();
			}
			$armed[ $provider_id ] = 1;
			// $autoload passed explicitly so omitting it cannot cost update_option()
			// an extra SELECT to re-derive its heuristic. ⚠ Kept TRUE only to preserve
			// the pre-1.2.34 default — unlike the counters in
			// SadAnalytics_Metrics_Calculator, neither of these options is read on a page load,
			// so that class's "the admin notice reads them every request" reasoning
			// does NOT transfer here.
			update_option( self::OPTION_RECOMPUTE_PENDING, $armed, true );
		}

		$seen[ $provider_id ] = (int) SADANALYTICS_PRICING_LOGIC_VERSION;
		update_option( self::OPTION_PRICING_LOGIC_VERSION, $seen, true );
	}

	/**
	 * Compute the monthly normalised amount in cents.
	 *
	 * @since 1.0.0
	 * @param int    $amount         Charge amount in cents.
	 * @param string $interval_unit  'day' | 'week' | 'month' | 'year'.
	 * @param int    $interval_count Number of units per billing cycle.
	 * @return int Monthly amount in cents.
	 */
	public function compute_monthly_amount( int $amount, string $interval_unit = '', int $interval_count = 1 ): int {
		return sadanalytics_monthly_amount( $amount, $interval_unit, $interval_count );
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Resolve the best available timestamp for a status-change event.
	 *
	 * Using sync time ($now) as occurred_at would place the event at today even when
	 * the status changed days ago. Provider-supplied timestamps are used when available:
	 *   cancelled  → cancelled_at
	 *   active (from trialing) → trial_end
	 *   all others → current_period_start (start of current billing cycle)
	 *
	 * @since 1.0.0
	 * @param string $from_status Previous status string.
	 * @param string $to_status   New status string.
	 * @param array  $record      Normalized subscription record.
	 * @param string $now         Fallback UTC datetime string.
	 * @return string UTC datetime string.
	 */
	private function resolve_status_change_time( string $from_status, string $to_status, array $record, string $now ): string {
		if ( SadAnalytics_Subscription_Status::CANCELLED === $to_status && ! empty( $record['cancelled_at'] ) ) {
			return $record['cancelled_at'];
		}

		if ( SadAnalytics_Subscription_Status::ACTIVE === $to_status && SadAnalytics_Subscription_Status::TRIALING === $from_status && ! empty( $record['trial_end'] ) ) {
			return $record['trial_end'];
		}

		return isset( $record['current_period_start'] ) ? $record['current_period_start'] : $now;
	}

	/**
	 * Fetch existing subscription rows for the batch (need status + plan_id + amount,
	 * which fetch_id_map doesn't return — so this stays a custom query).
	 *
	 * @since 1.0.0
	 * @param int   $provider_id
	 * @param array $provider_sub_ids
	 * @return array Map of provider_subscription_id => row, carrying every column
	 *               the SELECT below names: id, provider_subscription_id, status,
	 *               amount, monthly_amount, plan_id. ⚠ This list used to omit
	 *               monthly_amount, which is the one upsert_chunk() diffs to
	 *               decide whether to emit an AMOUNT_CHANGED event -- i.e. the
	 *               field a reader is most likely to come here to check.
	 */
	private function fetch_existing( int $provider_id, array $provider_sub_ids ): array {
		global $wpdb;

		$provider_sub_ids = array_values( array_unique( array_filter( $provider_sub_ids ) ) );
		if ( empty( $provider_sub_ids ) ) {
			return array();
		}

		$placeholders = SadAnalytics_DB_Helper::placeholders( count( $provider_sub_ids ) );
		$table        = SadAnalytics_DB_Helper::table( 'subscriptions' );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT id, provider_subscription_id, status, amount, monthly_amount, plan_id
				 FROM `{$table}`
				 WHERE provider_id = %d
				   AND provider_subscription_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( array( $provider_id ), $provider_sub_ids )
			),
			ARRAY_A
		);

		$map = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$map[ $row['provider_subscription_id'] ] = $row;
			}
		}

		return $map;
	}
}
