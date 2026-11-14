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
 * Before task 45 these were written at ten sites in three files: four through
 * constants that were declared TWICE under two different names
 * (SadAnalytics_Manual_Entry::EVENT_* and SadAnalytics_Pattern_Detector::EVENT_TYPE_*, both
 * spelling the same two values), and six as raw string literals in
 * SadAnalytics_Model_Subscription. Four more sites read them back as raw literals inside
 * SQL IN-lists. (SIX sites read the column in total: SadAnalytics_Activator also matches
 * `event_type = %s` at two sites, but those sit inside a frozen
 * version_compare-gated migration block and are deliberately left alone -- a
 * migration must keep meaning what it meant when it ran.) Three of the five types -- status_changed, plan_changed,
 * amount_changed -- had no constant anywhere.
 *
 * ⚠ THESE ARE DATABASE CONTENTS. The strings are the contract, not the constant
 * names: rows already written carry the value, so changing one orphans them. A
 * rename here needs a migration, which is why the test pins the literals as
 * absolutes rather than comparing constants to each other.
 *
 * ⚠ DO NOT USE THESE FOR THE MANUAL-RECORD HOOK NAMES. SadAnalytics_Manual_Entry has a
 * SEPARATE vocabulary for those, and the separation is deliberate --
 * SadAnalytics_Manual_Entry::after_mutation() builds `'sadanalytics_manual_record_' . $event`, so
 * that vocabulary is PUBLIC API while this one is a database detail. The two
 * sets share only `created` and `cancelled`; `status_changed`, `plan_changed`
 * and `amount_changed` never name a hook, and `updated`, `deleted`,
 * `renewal_marked_paid` and `cancellation_undone` never reach this column.
 * They overlap by coincidence. Deriving the hook names from here would
 * mean a database-motivated rename silently renaming a public hook for every
 * third-party listener.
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
