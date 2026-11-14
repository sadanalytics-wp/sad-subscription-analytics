<?php
/**
 * Onboarding wizard state reader.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Onboarding_State
 *
 * All-static, read-only. Defines step constants and resolves the active step
 * list at runtime. Completion is DERIVED from live site state (is_step_complete)
 * — provider connected, initial sync run — never from a stored flag, so it is
 * site-level: any admin who finishes setup completes it for everyone. The
 * exceptions are STEP_TRIAL_ROLES and STEP_TARGET_MRR, two skippable steps
 * each tracked by their own site option (OPTION_TRIAL_ROLES_ONBOARDED /
 * OPTION_TARGET_MRR_ONBOARDED) — for both, "the admin was asked" has no live
 * site-state signal of its own (skipping and choosing an empty/zero value are
 * both legitimate, indistinguishable outcomes). The only per-user persisted
 * bit is a "skipped this session" flag (is_skipped), written via
 * SadAnalytics_User_Pref::save() and cleared on wp_login.
 *
 * Step list in v1.0 is [STEP_CONNECT, STEP_TRIAL_ROLES?, STEP_TARGET_MRR,
 * STEP_SYNC] (trial roles only when the site has eligible roles to offer;
 * target MRR is always active).
 * STEP_PROVIDER_SELECT is added when 2+ providers are supported (future).
 *
 * @since 1.0.0
 */
class SadAnalytics_Onboarding_State {

	/**
	 * Step: provider selection (only active when 2+ providers are supported).
	 *
	 * @since 1.0.0
	 */
	const STEP_PROVIDER_SELECT = 'provider_select';

	/**
	 * Step: connect a payment provider (provider-agnostic).
	 *
	 * @since 1.0.0
	 */
	const STEP_CONNECT = 'connect';

	/**
	 * Step: configure and start the initial sync.
	 *
	 * @since 1.0.0
	 */
	const STEP_SYNC = 'sync';

	/**
	 * Step: choose which WordPress roles represent trial members (skippable).
	 *
	 * @since 1.2.28
	 */
	const STEP_TRIAL_ROLES = 'trial_roles';

	/**
	 * Site option flagging that trial-role onboarding has been handled (saved or
	 * skipped). Seeded from SadAnalytics_Sync_Job::has_run() so already-onboarded installs
	 * are auto-complete. Values: '1' handled, '0' pending.
	 *
	 * @since 1.2.28
	 */
	const OPTION_TRIAL_ROLES_ONBOARDED = 'sadanalytics_trial_roles_onboarded';

	/**
	 * Step: set a monthly recurring-revenue target (skippable, always active).
	 *
	 * @since 1.2.30
	 */
	const STEP_TARGET_MRR = 'target_mrr';

	/**
	 * Site option flagging that the target-MRR onboarding step has been handled
	 * (saved or skipped). Seeded from SadAnalytics_Sync_Job::has_run(), same rationale as
	 * OPTION_TRIAL_ROLES_ONBOARDED above: "the user was asked for a target" has
	 * no live site-state signal of its own, since both skipping and entering 0
	 * are legitimate outcomes indistinguishable from "never asked". Values:
	 * '1' handled, '0' pending.
	 *
	 * @since 1.2.30
	 */
	const OPTION_TARGET_MRR_ONBOARDED = 'sadanalytics_target_mrr_onboarded';

	/**
	 * Site option stamping the UTC moment SadAnalytics_Activator::activate() ran on a
	 * genuinely fresh options-state install (sadanalytics_settings absent at the start
	 * of activation) -- a true first install, or a reinstall over wp_sadanalytics_*
	 * tables that survived a prior uninstall (tables are dropped only when
	 * delete_data_on_uninstall was opted in; options can end up wiped anyway,
	 * e.g. a fresh WordPress install reusing a database that still carries the
	 * old plugin tables). Deliberately NOT stamped on a routine reactivate/
	 * update of an already-configured site (sadanalytics_settings already exists) --
	 * doing so would mark the SYNC step incomplete after every routine update
	 * (credentials survive so CONNECT stays complete, but no post-epoch sync
	 * exists yet) and wrongly re-open the wizard. See
	 * sync_has_run_this_install().
	 *
	 * @since 1.2.30
	 */
	const OPTION_INSTALL_EPOCH = 'sadanalytics_install_epoch';

	/**
	 * POST key for the dismiss/skip flag in sadanalytics_onboarding_update_state.
	 *
	 * Set by the wizard when it is dismissed (× close) or after the initial sync
	 * is kicked off; the handler persists the per-session skip flag. Completion
	 * itself is derived from site state, so no step value is persisted.
	 *
	 * @since 1.0.0
	 */
	const POST_KEY_COMPLETE = 'complete';

	/**
	 * Request-scoped memo for sync_has_run_this_install(). Mirrors
	 * SadAnalytics_Sync_Job::$has_run_cache -- step_progress() and current_step() each
	 * walk the FULL active-step list, and is_step_complete( STEP_SYNC ) is
	 * reached independently from both on every admin render while onboarding
	 * is open, so without this the underlying query/legacy has_run() call ran
	 * twice per page load.
	 *
	 * @since 1.2.30
	 * @var bool|null
	 */
	private static $sync_has_run_this_install_cache = null;

	// -------------------------------------------------------------------------
	// Step-list helpers
	// -------------------------------------------------------------------------

	/**
	 * Whether the provider-selection step is enabled for this install.
	 *
	 * True when 2+ provider types are supported. Always false in v1.0.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function is_provider_select_step_enabled() {
		return count( SadAnalytics_Provider_Manager::get_supported_provider_types() ) > 1;
	}

	/**
	 * Whether the trial-roles step is enabled for this install.
	 *
	 * Enabled only when the site has at least one eligible (non-admin) role to
	 * offer, so the wizard never shows an empty step.
	 *
	 * @since 1.2.28
	 * @return bool
	 */
	public static function is_trial_roles_step_enabled() {
		return ! empty( sadanalytics_get_eligible_trial_roles() );
	}

	/**
	 * Build the ordered list of active steps for the current install.
	 *
	 * In v1.0 returns [ STEP_CONNECT, STEP_SYNC ] (plus STEP_TRIAL_ROLES and
	 * STEP_TARGET_MRR between them). STEP_TRIAL_ROLES is conditional on the
	 * install having eligible roles; STEP_TARGET_MRR is always active (no
	 * enable gate — every install can set a revenue target). Provider-select
	 * step inserted when a second provider is supported — no code change needed
	 * here.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function resolve_active_steps() {
		$steps = array();

		if ( self::is_provider_select_step_enabled() ) {
			$steps[] = self::STEP_PROVIDER_SELECT;
		}

		$steps[] = self::STEP_CONNECT;

		if ( self::is_trial_roles_step_enabled() ) {
			$steps[] = self::STEP_TRIAL_ROLES;
		}

		$steps[] = self::STEP_TARGET_MRR;

		$steps[] = self::STEP_SYNC;

		return $steps;
	}

	/**
	 * All known step constants (for whitelist validation).
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function all_steps() {
		return array(
			self::STEP_PROVIDER_SELECT,
			self::STEP_CONNECT,
			self::STEP_TRIAL_ROLES,
			self::STEP_TARGET_MRR,
			self::STEP_SYNC,
		);
	}

	// -------------------------------------------------------------------------
	// State readers
	// -------------------------------------------------------------------------

	/**
	 * Whether a single onboarding step is satisfied by current site state.
	 *
	 * Provider-agnostic and stateless — read live from the database, never from
	 * a stored flag:
	 *  - CONNECT / PROVIDER_SELECT : a credential-based provider is connected
	 *                                (has_active_onboarding_provider()). Credential-free
	 *                                connectors (PMPro, manual) do NOT satisfy this, so a
	 *                                connector auto-enabling cannot skip the key-entry step.
	 *  - SYNC                      : a sync has completed IN THIS INSTALL EPOCH
	 *                                (sync_has_run_this_install()) -- a leftover
	 *                                completed job from a prior install (surviving
	 *                                tables + a reinstall) does not satisfy this.
	 *  - TRIAL_ROLES               : the OPTION_TRIAL_ROLES_ONBOARDED site option is
	 *                                truthy (a deliberate exception to the "never
	 *                                from a stored flag" rule above — there is
	 *                                no live state that means "the admin was asked").
	 *  - TARGET_MRR                : the OPTION_TARGET_MRR_ONBOARDED site option is
	 *                                truthy (same exception, same rationale: a
	 *                                revenue target being unset is ambiguous
	 *                                between "skipped" and "entered 0").
	 *
	 * @since 1.0.0
	 * @param string $step One of the STEP_* constants.
	 * @return bool
	 */
	public static function is_step_complete( $step ) {
		switch ( $step ) {
			case self::STEP_PROVIDER_SELECT:
			case self::STEP_CONNECT:
				// Null-guard provider_manager like SadAnalytics_Core::is_configured() does —
				// it can be unset very early in boot, before this is ever reachable.
				$pm = sadanalytics()->provider_manager;
				return $pm && $pm->has_active_onboarding_provider();
			case self::STEP_SYNC:
				return self::sync_has_run_this_install();
			case self::STEP_TRIAL_ROLES:
				return (bool) get_option( self::OPTION_TRIAL_ROLES_ONBOARDED, false );
			case self::STEP_TARGET_MRR:
				return (bool) get_option( self::OPTION_TARGET_MRR_ONBOARDED, false );
			default:
				return true;
		}
	}

	/**
	 * Whether a sync has run in THIS install epoch. Activation on a fresh
	 * options-state stamps OPTION_INSTALL_EPOCH; sync jobs left behind by a
	 * prior install no longer complete onboarding. Absent epoch = legacy
	 * behavior (SadAnalytics_Sync_Job::has_run(), no install scoping).
	 *
	 * Request-scoped memo (mirrors SadAnalytics_Sync_Job::has_run()): is_step_complete(
	 * STEP_SYNC ) is reached independently from both step_progress() and
	 * current_step() on every admin render while onboarding is open, so
	 * without it this ran its query (or the legacy has_run() call) twice per
	 * page load.
	 *
	 * @since 1.2.30
	 * @return bool
	 */
	public static function sync_has_run_this_install() {
		if ( null !== self::$sync_has_run_this_install_cache ) {
			return self::$sync_has_run_this_install_cache;
		}

		$epoch = get_option( self::OPTION_INSTALL_EPOCH, '' );
		if ( ! is_string( $epoch ) || '' === $epoch ) {
			self::$sync_has_run_this_install_cache = SadAnalytics_Sync_Job::has_run();
			return self::$sync_has_run_this_install_cache;
		}

		// A leftover running/pending/failed row from a PRIOR install must not
		// qualify (it has no completed_at, and the stale-job watchdog only
		// supersedes it during start_sync) -- so the epoch gate counts ONLY
		// completed work stamped after this install began. A first sync that is
		// mid-run therefore reads as not-yet-complete, which matches the wizard
		// UX (its sync step polls to completion).
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name comes from SadAnalytics_DB_Helper::table(); every value is a $wpdb->prepare() placeholder.
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT 1 FROM " . SadAnalytics_DB_Helper::table( 'sync_jobs' ) . "
				 WHERE status = %s AND completed_at IS NOT NULL AND completed_at >= %s
				 LIMIT 1",
				SadAnalytics_Sync_Job::STATUS_COMPLETED,
				$epoch
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::$sync_has_run_this_install_cache = (bool) $found;
		return self::$sync_has_run_this_install_cache;
	}

	/**
	 * Whether onboarding is complete for the site.
	 *
	 * Derived from real state: true only when every active step is satisfied.
	 * Site-level (not per-user) — any admin who finishes setup completes it for
	 * everyone. No stored completion flag is consulted.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function is_complete() {
		foreach ( self::resolve_active_steps() as $step ) {
			if ( ! self::is_step_complete( $step ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Resolve the step the wizard should open on: the first incomplete step.
	 *
	 * @since 1.0.0
	 * @return string Step slug.
	 */
	public static function current_step() {
		$steps = self::resolve_active_steps();
		foreach ( $steps as $step ) {
			if ( ! self::is_step_complete( $step ) ) {
				return $step;
			}
		}
		return end( $steps );
	}

	/**
	 * Onboarding progress as completed-of-total active steps.
	 *
	 * Drives the muted "x of y steps done" caption inside the header
	 * "Setup Wizard" link.
	 *
	 * @since 1.0.0
	 * @return array{ done: int, total: int }
	 */
	public static function step_progress() {
		$steps = self::resolve_active_steps();
		$done  = 0;
		foreach ( $steps as $step ) {
			if ( self::is_step_complete( $step ) ) {
				$done++;
			}
		}
		return array(
			'done'  => $done,
			'total' => count( $steps ),
		);
	}

	/**
	 * Whether the given admin has skipped auto-open for the current session.
	 *
	 * Per-user flag, set when the wizard is dismissed and cleared on wp_login.
	 * Suppresses only the auto-open — the "Setup Wizard" header link still
	 * reopens the wizard while this is set.
	 *
	 * @since 1.0.0
	 * @param int $user_id WP user ID.
	 * @return bool
	 */
	public static function is_skipped( $user_id ) {
		return (bool) get_user_meta( (int) $user_id, SadAnalytics_User_Pref::META_KEY_ONBOARDING_SKIPPED, true );
	}

	/**
	 * Resolve an unknown step URL value against a default.
	 *
	 * Whitelist helper — if $url_value is in all_steps() return it,
	 * otherwise return $default.
	 *
	 * @since 1.0.0
	 * @param string $url_value Raw value from URL/POST.
	 * @param string $default   Fallback step slug.
	 * @return string
	 */
	public static function resolve( $url_value, $default ) {
		return in_array( $url_value, self::all_steps(), true ) ? $url_value : $default;
	}
}
