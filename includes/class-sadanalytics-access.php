<?php
/**
 * Access control for SadAnalytics admin surfaces.
 *
 * Two capabilities are granted dynamically via the user_has_cap filter and are
 * never persisted onto roles or users:
 *   - sadanalytics_view_analytics   : reports + read endpoints.
 *   - sadanalytics_manage_analytics : settings, providers, sync, manual payments.
 *
 * The core grants both to every user with manage_options and to nobody else.
 * Choosing who can see SadAnalytics is SadAnalytics Pro's (1.3.0): its own user_has_cap filter
 * runs after this one and applies the Access list it keeps. The core keeps no
 * list and holds no code that waits for the add-on; until 1.3.0 the list, its
 * store and its enforcement lived here.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.2.23
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SadAnalytics access-control capability resolver.
 *
 * @since 1.2.23
 * @since 1.3.0 The Access list (store, resolver, escape-hatch filter) moved to
 *              SadAnalytics Pro; this class grants the capabilities by manage_options.
 */
class SadAnalytics_Access {

	/** @since 1.2.23 */
	const CAP_VIEW   = 'sadanalytics_view_analytics';
	/** @since 1.2.23 */
	const CAP_MANAGE = 'sadanalytics_manage_analytics';

	/**
	 * Register the capability resolver. Called from SadAnalytics_Core outside is_admin()
	 * so the caps resolve for admin pages, AJAX, and cron-adjacent contexts.
	 *
	 * @since 1.2.23
	 * @return void
	 */
	public static function init() {
		add_filter( 'user_has_cap', array( __CLASS__, 'filter_user_has_cap' ), 10, 4 );
	}

	/**
	 * The user_has_cap resolver (named callback, removable): both SadAnalytics
	 * capabilities for a user with manage_options. Zero queries.
	 *
	 * @since 1.2.23
	 * @since 1.3.0 Returns at once unless the check involves one of SadAnalytics' two
	 *              capabilities. user_has_cap runs for every capability check,
	 *              front end included, and the map it returns serves only the
	 *              check in hand, so nothing else needs SadAnalytics' capabilities added.
	 *              This keeps is_enforced()'s filter, and the admin class it
	 *              loads, off every other check.
	 * @since 1.3.0 Grants by manage_options alone; SadAnalytics Pro's own filter applies
	 *              its Access list after this one (is_enforced() went with it).
	 * @param array   $allcaps The user's capability map.
	 * @param array   $caps    Required primitive caps.
	 * @param array   $args    [ requested_cap, user_id, ... ] (unused).
	 * @param WP_User $user    The user being checked (unused).
	 * @return array
	 */
	public static function filter_user_has_cap( $allcaps, $caps, $args, $user ) {
		$caps = (array) $caps;
		if ( ! in_array( self::CAP_VIEW, $caps, true ) && ! in_array( self::CAP_MANAGE, $caps, true ) ) {
			return $allcaps;
		}
		if ( ! empty( $allcaps['manage_options'] ) ) {
			$allcaps[ self::CAP_VIEW ]   = true;
			$allcaps[ self::CAP_MANAGE ] = true;
		}
		return $allcaps;
	}

	/**
	 * Whether the current user can view SadAnalytics.
	 *
	 * @since 1.2.23
	 * @return bool
	 */
	public static function current_user_can_view() {
		return current_user_can( self::CAP_VIEW );
	}

	/**
	 * Whether the current user can manage SadAnalytics configuration.
	 *
	 * @since 1.2.23
	 * @return bool
	 */
	public static function current_user_can_manage() {
		return current_user_can( self::CAP_MANAGE );
	}
}
