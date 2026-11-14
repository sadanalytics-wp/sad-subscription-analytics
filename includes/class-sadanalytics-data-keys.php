<?php
/**
 * Canonical registry of SadAnalytics option + user-meta keys, for exact-key uninstall
 * cleanup (no foreign-prefix wildcard deletes) and the anti-rot test.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Canonical list of every WordPress option and user-meta key written by SadAnalytics.
 *
 * Used by uninstall.php to delete exactly the plugin's own data without
 * touching foreign plugins that happen to share the sadanalytics_ prefix.
 *
 * Add an entry here whenever a new option or user-meta key is introduced.
 * The test-uninstall-key-registry.php anti-rot test will fail if any key
 * written in includes/ or admin/ is absent from these lists.
 *
 * NOTE: Transients (sadanalytics_digest_retry_state, sadanalytics_digest_lock,
 * sadanalytics_majority_currency_checked, sadanalytics_db_upgrade_lock timeout, etc.) are NOT
 * listed here. They self-expire and are covered by the dedicated
 * `_transient_sadanalytics_%` LIKE delete in uninstall.php.
 *
 * @since 1.1.0
 */
class SadAnalytics_Data_Keys {

	/**
	 * Every sadanalytics_* option_name key the plugin writes.
	 *
	 * Sourced from constants:
	 *   SadAnalytics_Core::OPTION_SETTINGS            = 'sadanalytics_settings'
	 *   SadAnalytics_Core::OPTION_DB_VERSION          = 'sadanalytics_db_version'
	 *   SadAnalytics_Core::OPTION_ACTIVATED_AT        = 'sadanalytics_activated_at'
	 *   SadAnalytics_Core::OPTION_EXCHANGE_RATES      = 'sadanalytics_exchange_rates'
	 *   SadAnalytics_Activator::UPGRADE_LOCK_OPTION   = 'sadanalytics_db_upgrade_lock'
	 *   SadAnalytics_Admin::OPTION_REVIEW_DISMISSED   = 'sadanalytics_review_dismissed'
	 *   SadAnalytics_Admin::OPTION_HAS_COMPLETED_SYNC = 'sadanalytics_has_completed_sync'
	 *   SadAnalytics_Metrics_Calculator::OPTION_MRR_EXCLUDED_COUNT  = 'sadanalytics_mrr_excluded_count' (per-provider count map)
	 *   SadAnalytics_Metrics_Calculator::OPTION_UNPRICEABLE_COUNT   = 'sadanalytics_unpriceable_count'  (per-provider count map)
	 *   SadAnalytics_Report_Cache::VERSION_OPTION     = 'sadanalytics_report_cache_version'
	 *   SadAnalytics_Model_Subscription::OPTION_RECOMPUTE_PENDING   = 'sadanalytics_pricing_recompute_pending' (per-provider flag map)
	 *   SadAnalytics_Model_Subscription::OPTION_PRICING_LOGIC_VERSION = 'sadanalytics_pricing_logic_version' (per-provider version map)
	 *   SadAnalytics_Post_Sync::OPTION_INCOMPLETE                     = 'sadanalytics_post_sync_incomplete'
	 *   SadAnalytics_Connector_Registry::OPTION_DISABLED             = 'sadanalytics_connectors_disabled'
	 *   SadAnalytics_Connector_Registry::OPTION_IGNORE               = 'sadanalytics_pmpro_test_ignore'
	 *   Legacy connector options (no live reader; retained for uninstall of old installs):
	 *     'sadanalytics_connectors_enabled', 'sadanalytics_connectors_autoseen'
	 *   SadAnalytics_Sync_Reconciler::OPTION_RESUME                  = 'sadanalytics_sync_resume'    (non-autoloaded; per-provider pointer map)
	 *   SadAnalytics_Sync_Reconciler::OPTION_ACTIVE                  = 'sadanalytics_sync_active'    (autoloaded flag; set in start_sync, deleted in clear_pointer)
	 *   SadAnalytics_Onboarding_State::OPTION_TRIAL_ROLES_ONBOARDED  = 'sadanalytics_trial_roles_onboarded'
	 *   SadAnalytics_Onboarding_State::OPTION_TARGET_MRR_ONBOARDED   = 'sadanalytics_target_mrr_onboarded'
	 *   SadAnalytics_Onboarding_State::OPTION_INSTALL_EPOCH          = 'sadanalytics_install_epoch' (written in
	 *       SadAnalytics_Activator::activate() only when sadanalytics_settings is absent -- a genuinely fresh
	 *       options-state install, never on a routine reactivate/update)
	 *   SadAnalytics_Referral_Source::OPTION                         = 'sadanalytics_referral_sources' (add_option on fresh activate() only, existing-wins;
	 *       NOT written on an in-place upgrade -- see SadAnalytics_Referral_Source::get_list(), the only supported read path)
	 *   SadAnalytics_Core::OPTION_PROVIDER_RECONNECT_REQUIRED        = 'sadanalytics_provider_reconnect_required'
	 *   SadAnalytics_Exempt_Accounts::OPTION                         = 'sadanalytics_exempt_accounts'
	 * Literal:
	 *   'sadanalytics_installed_at'              (RETIRED 1.2.34: no longer written -- it recorded the same
	 *                                   fact as SadAnalytics_Core::OPTION_ACTIVATED_AT. Kept in this list on
	 *                                   purpose: every existing install still has one, and dropping
	 *                                   it here would strand the row forever)
	 *   'sadanalytics_access'                    (the Access list: written by SadAnalytics Pro since 1.3.0, whose
	 *                                   SadAnalytics_Pro_Access::OPTION the core cannot see; until then by
	 *                                   the core. Kept here so deleting SadAnalytics with its data removes it)
	 * A key belongs under this heading when no live class constant carries its
	 * value -- that is the only test. ⚠ Grouping does not decide it: the legacy
	 * connector pair listed under "Sourced from constants" above is filed there
	 * for topical adjacency and has no constant either, so do not read this
	 * heading as the complete set of literals. 'sadanalytics_provider_reconnect_required'
	 * moved the other way, up to the constants list, because
	 * SadAnalytics_Core::OPTION_PROVIDER_RECONNECT_REQUIRED does carry its value.
	 *
	 * @since 1.1.0
	 * @var string[]
	 */
	const OPTIONS = array(
		'sadanalytics_settings',
		'sadanalytics_db_version',
		'sadanalytics_activated_at',
		'sadanalytics_exchange_rates',
		'sadanalytics_db_upgrade_lock',
		'sadanalytics_review_dismissed',
		'sadanalytics_has_completed_sync',
		'sadanalytics_access',
		'sadanalytics_mrr_excluded_count',
		'sadanalytics_unpriceable_count',
		'sadanalytics_report_cache_version',
		'sadanalytics_pricing_recompute_pending',
		'sadanalytics_pricing_logic_version',
		'sadanalytics_installed_at',
		'sadanalytics_provider_reconnect_required',
		'sadanalytics_post_sync_incomplete',
		'sadanalytics_connectors_enabled',
		'sadanalytics_connectors_disabled',
		'sadanalytics_pmpro_test_ignore',
		'sadanalytics_connectors_autoseen',
		'sadanalytics_sync_resume',
		'sadanalytics_sync_active',
		'sadanalytics_trial_roles_onboarded',
		'sadanalytics_target_mrr_onboarded',
		'sadanalytics_referral_sources',
		'sadanalytics_exempt_accounts',
		'sadanalytics_install_epoch',
	);

	/**
	 * Every sadanalytics_* user-meta key the plugin writes.
	 *
	 * Sourced from constants:
	 *   SadAnalytics_User_Pref::META_KEY_DATE_RANGE          = 'sadanalytics_user_date_range'
	 *   SadAnalytics_User_Pref::META_KEY_DISMISSED_NOTICES   = 'sadanalytics_user_dismissed_notices'
	 *   SadAnalytics_User_Pref::META_KEY_ONBOARDING_SKIPPED  = 'sadanalytics_onboarding_skipped'
	 *   SadAnalytics_First_Sync_Panel::META_KEY_DISMISSED    = 'sadanalytics_first_sync_panel_dismissed'
	 * Legacy (no live writer; retained so uninstall cleans pre-removal installs):
	 *   'sadanalytics_user_collapsed_sections' (the removed section-fold pref)
	 *
	 * @since 1.1.0
	 * @var string[]
	 */
	const USER_META = array(
		'sadanalytics_user_date_range',
		'sadanalytics_user_collapsed_sections',
		'sadanalytics_user_dismissed_notices',
		'sadanalytics_onboarding_skipped',
		'sadanalytics_first_sync_panel_dismissed',
	);
}
