<?php
/**
 * Subscription event types — the `wp_sadanalytics_subscription_events.event_type` column
 * vocabulary, and its single source.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.2.33
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The five values the `event_type` column may hold.
 *
 * SadAnalytics_Activator::migrate_1_3() matches the column against its own
 * 'created' and 'cancelled' literals and is deliberately left alone: a
 * migration must keep meaning what it meant when it ran.
 *
 * ⚠ THESE ARE DATABASE CONTENTS. The strings are the contract, not the constant
 * names: rows already written carry the value, so changing one orphans them. A
 * rename here needs a migration, which is why tests/test-event-type-single-source.php
 * pins the literals as
 * absolutes rather than comparing constants to each other.
 *
 * @since 1.2.33
 */
class SadAnalytics_Event_Type {

	/**
	 * A subscription's birth event.
	 *
	 * @since 1.2.33
	 * @var string
	 */
	const CREATED = 'created';

	/**
	 * A subscription's cancellation event.
	 *
	 * @since 1.2.33
	 * @var string
	 */
	const CANCELLED = 'cancelled';

	/**
	 * A status transition, e.g. active -> past_due. Carries from_value/to_value.
	 *
	 * @since 1.2.33
	 * @var string
	 */
	const STATUS_CHANGED = 'status_changed';

	/**
	 * A plan change. Read by the point-in-time MRR reconstruction.
	 *
	 * @since 1.2.33
	 * @var string
	 */
	const PLAN_CHANGED = 'plan_changed';

	/**
	 * An amount change on the same plan. Read alongside PLAN_CHANGED.
	 *
	 * @since 1.2.33
	 * @var string
	 */
	const AMOUNT_CHANGED = 'amount_changed';

	/**
	 * The change events that move a subscription's monetary value.
	 *
	 * Read together at every point-in-time site: the amount at a given month is
	 * reconstructed by walking these in occurred_at order. THREE of the four
	 * IN-list readers want exactly this pair -- the fourth wants LIFECYCLE_TYPES
	 * instead. (An earlier draft of this line said "all four readers want exactly
	 * this pair", which is wrong in both halves: the number is three, and the
	 * fourth reader wants the other set.)
	 *
	 * @since 1.2.33
	 * @var string[]
	 */
	const VALUE_CHANGE_TYPES = array( self::PLAN_CHANGED, self::AMOUNT_CHANGED );

	/**
	 * The events that describe a subscription's lifecycle state.
	 *
	 * @since 1.2.33
	 * @var string[]
	 */
	const LIFECYCLE_TYPES = array( self::CREATED, self::STATUS_CHANGED, self::CANCELLED );

	/**
	 * Every recognised event type, in declaration order.
	 *
	 * @since 1.2.33
	 * @return string[]
	 */
	public static function all() {
		return array(
			self::CREATED,
			self::CANCELLED,
			self::STATUS_CHANGED,
			self::PLAN_CHANGED,
			self::AMOUNT_CHANGED,
		);
	}

	/*
	 * No is_valid() here, deliberately. The first draft had one, mirroring
	 * SadAnalytics_Subscription_Status -- but that sibling's exists because resolve()
	 * calls it, and this one had ZERO callers and no test. A de-duplication task
	 * is the wrong place to add unused public API; add it when something needs
	 * it, with the caller that motivated it.
	 */

	/**
	 * A quoted, comma-separated list for a SQL `IN ( … )` clause.
	 *
	 * Mirrors SadAnalytics_Metrics_Calculator::at_risk_statuses_in_sql() exactly, including
	 * its no-space-after-comma spelling, so the two read the same way at a call
	 * site. Values are constants declared in this file and never user input, but
	 * they go through esc_sql() regardless because the result is interpolated
	 * rather than bound.
	 *
	 * @since 1.2.33
	 * @param string[] $types Event types.
	 * @return string
	 */
	public static function in_sql( array $types ) {
		return "'" . implode( "','", array_map( 'esc_sql', $types ) ) . "'";
	}
}
