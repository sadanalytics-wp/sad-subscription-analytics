<?php
/**
 * First-sync results panel: show/hide decision and persistent per-user dismiss.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_First_Sync_Panel
 *
 * Owns the small amount of state behind the dashboard's first-sync results panel
 * (spec section 13 acquisition surface 1, tracker 1A.23): whether it should show
 * for a given user, and a PERSISTENT per-user dismissal.
 *
 * The dismissal is a plain user-meta flag, NOT the onboarding wizard's per-session
 * skip (SadAnalytics_User_Pref::META_KEY_ONBOARDING_SKIPPED): once a user dismisses this
 * panel it must never reappear for them, whereas the onboarding skip lapses at
 * the user's next login by design. Registered in SadAnalytics_Data_Keys::USER_META so
 * uninstall cleans it up. The same flag also hides the dashboard hint
 * (admin/views/shared/pro-adds-hint.php), which lists the same gaps, so one
 * Dismiss hides both.
 *
 * PROVIDER-AGNOSTIC: this class knows nothing about any provider. The panel's
 * findings are gathered from the generic SadAnalytics_Gap_Detectors registry by the
 * panel partials (admin/views/shared/first-sync-panel.php and the findings
 * fragment it includes, or the AJAX endpoint renders), never here.
 *
 * @since 1.3.0
 */
class SadAnalytics_First_Sync_Panel {

	/**
	 * User-meta key holding the persistent per-user dismissal flag. A truthy
	 * value means the user has dismissed the panel for good (and with it the
	 * dashboard hint -- see the class docblock).
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const META_KEY_DISMISSED = 'sadanalytics_first_sync_panel_dismissed';

	/**
	 * Whether a user has permanently dismissed the first-sync panel.
	 *
	 * @since 1.3.0
	 * @param int $user_id User to check.
	 * @return bool True when the dismissal flag is set for the user.
	 */
	public static function is_dismissed( $user_id ) {
		return (bool) get_user_meta( (int) $user_id, self::META_KEY_DISMISSED, true );
	}

	/**
	 * Permanently dismiss the first-sync panel for a user.
	 *
	 * @since 1.3.0
	 * @param int $user_id User to dismiss the panel for.
	 * @return bool True when the dismissal flag was newly written or changed;
	 *              false when it was already set (an idempotent re-dismiss) or the
	 *              write failed. The caller discards this -- dismissal is one-way.
	 */
	public static function dismiss( $user_id ) {
		return (bool) update_user_meta( (int) $user_id, self::META_KEY_DISMISSED, 1 );
	}

	/**
	 * Whether the first-sync results panel shell should render for a user.
	 *
	 * True once a sync has completed IN THIS INSTALL EPOCH
	 * (SadAnalytics_Onboarding_State::sync_has_run_this_install(), derived from live state
	 * rather than a stored flag) AND the user has not dismissed the panel.
	 *
	 * Query-free on the warm dashboard path for a user who can manage SadAnalytics:
	 * sync_has_run_this_install() is memoized per request and is already computed
	 * before this partial renders. SadAnalytics_Onboarding_Wizard::should_render() (on
	 * admin_enqueue_scripts, earlier in the same request) calls
	 * SadAnalytics_Onboarding_State::is_complete(), which reaches the SYNC step when every
	 * earlier step is complete; otherwise the wizard renders, and the SadAnalytics header's
	 * Setup Wizard progress (SadAnalytics_Onboarding_State::step_progress(), in
	 * admin/views/partials/sadanalytics-header.php) evaluates every step, SYNC included.
	 * The dismissal read is served from WordPress's already-primed user-meta
	 * cache on an admin request. For a view-only user neither runs, so the first
	 * call here normally pays the sync-state read (one or two queries). The
	 * exception is a request where SadAnalytics_Onboarding_Wizard's admin_init step-flag
	 * seeding (maybe_seed_step_flag()) reads it first, which happens only while a
	 * step-flag option is still unset. Once per request either way, since the
	 * result is memoized. (The coarse detector COUNTS the panel shows are deferred
	 * to the AJAX fetch and never computed here.)
	 *
	 * @since 1.3.0
	 * @param int $user_id Current user.
	 * @return bool
	 */
	public static function should_show( $user_id ) {
		return SadAnalytics_Onboarding_State::sync_has_run_this_install()
			&& ! self::is_dismissed( $user_id );
	}
}
