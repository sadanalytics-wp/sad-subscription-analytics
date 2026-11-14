<?php
/**
 * Onboarding wizard renderer and asset loader.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Onboarding_Wizard
 *
 * All-static. Hooks into admin_footer to render the wizard modal markup and
 * admin_enqueue_scripts to load the wizard assets. Both hooks (and the
 * "Setup Wizard" header link) share one memoized should_render() check, which
 * is true for a user who can manage SadAnalytics, on a SadAnalytics page, while onboarding is
 * incomplete (derived from site state), except while the Freemius opt-in
 * shows. A separate should_auto_open() adds the per-user session-skip test
 * that decides whether the modal pops open on load versus waiting for the
 * header link.
 *
 * @since 1.0.0
 */
class SadAnalytics_Onboarding_Wizard {

	/**
	 * Request-scoped memoization cache for should_render().
	 *
	 * @var bool|null
	 */
	private static $should_render_cache = null;

	/**
	 * Register all wizard hooks with WordPress.
	 *
	 * Called from SadAnalytics_Core::init_hooks() inside is_admin() block.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_footer', array( __CLASS__, 'maybe_render' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'maybe_enqueue' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_seed_trial_roles_state' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_seed_target_mrr_state' ) );
	}

	/**
	 * Seed the trial-roles onboarding flag exactly once.
	 *
	 * Runs on admin_init. When the flag is absent (an install that predates this
	 * feature, or a brand-new install on its first admin load), it is initialized
	 * from live state: an install that has already run a sync IN THIS INSTALL
	 * EPOCH is treated as onboarded ('1') so the wizard does not reopen for it;
	 * a fresh install (or one whose only sync rows predate this install epoch --
	 * e.g. leftover wp_sadanalytics_sync_jobs rows from a prior install) is left pending
	 * ('0') so the step shows once reached. Once set, the value is never
	 * overwritten here.
	 *
	 * @since 1.2.28
	 * @return void
	 */
	public static function maybe_seed_trial_roles_state() {
		self::maybe_seed_step_flag( SadAnalytics_Onboarding_State::OPTION_TRIAL_ROLES_ONBOARDED );
	}

	/**
	 * Seed the target-MRR onboarding flag exactly once.
	 *
	 * Same rationale as maybe_seed_trial_roles_state() above; both delegate to
	 * maybe_seed_step_flag(), the ONE call site that decides "has a sync run in
	 * this install" for step seeding.
	 *
	 * @since 1.2.30
	 * @return void
	 */
	public static function maybe_seed_target_mrr_state() {
		self::maybe_seed_step_flag( SadAnalytics_Onboarding_State::OPTION_TARGET_MRR_ONBOARDED );
	}

	/**
	 * Seed a skippable onboarding step's handled flag exactly once.
	 *
	 * Shared body for the named admin_init seeders above (named public wrappers
	 * kept per the named-hook-callback rule). When the flag option is absent it
	 * is initialized from live state via
	 * SadAnalytics_Onboarding_State::sync_has_run_this_install(): an install that already
	 * ran a sync IN THIS INSTALL EPOCH is treated as onboarded ('1') so the step
	 * is never asked retroactively; a fresh install (or one whose only sync rows
	 * predate this install epoch) is left pending ('0') so the step shows once
	 * reached. Once set, the value is never overwritten here.
	 *
	 * @since 1.2.30
	 * @param string $option Flag option name (SadAnalytics_Onboarding_State::OPTION_*_ONBOARDED).
	 * @return void
	 */
	private static function maybe_seed_step_flag( $option ) {
		if ( false !== get_option( $option, false ) ) {
			return;
		}
		$seed = SadAnalytics_Onboarding_State::sync_has_run_this_install() ? '1' : '0';
		update_option( $option, $seed );
	}

	/**
	 * Persist the onboarding trial-roles choice and mark the step handled.
	 *
	 * On save (not skip) the eligible-filtered roles are merged into sadanalytics_settings
	 * (legacy trial_role key kept in sync, mirroring handle_save_settings). Either
	 * way the handled flag is set so the step will not reappear. This is a targeted
	 * write (trial roles only), so it deliberately does NOT run the settings-save
	 * reschedule / sadanalytics_save_settings_data path. Kept out of the AJAX/exit path so
	 * it is directly testable.
	 *
	 * @since 1.2.28
	 * @param array $roles Raw submitted role slugs (ignored when $skip is true).
	 * @param bool  $skip  Whether the user skipped the step.
	 * @return string[] The saved role slugs ([] when skipped).
	 */
	public static function persist_trial_roles_onboarding( array $roles, bool $skip ): array {
		$saved = array();

		if ( ! $skip ) {
			$saved    = sadanalytics_sanitize_trial_roles( $roles );
			$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
			if ( ! is_array( $settings ) ) {
				$settings = array();
			}
			// Sets trial_roles + keeps the legacy trial_role key in sync.
			$settings = sadanalytics_apply_trial_roles_to_settings( $settings, $saved );
			update_option( SadAnalytics_Core::OPTION_SETTINGS, $settings );
		}

		update_option( SadAnalytics_Onboarding_State::OPTION_TRIAL_ROLES_ONBOARDED, '1' );

		/**
		 * Fires after the onboarding trial-roles step is handled (saved or skipped).
		 *
		 * @since 1.2.28
		 * @since 1.2.33 Payload reshaped from ( string[], bool ) to an assoc array.
		 * @param array $payload {
		 *     @type string[] $roles Saved role slugs ([] when skipped).
		 *     @type bool     $skip  Whether the step was skipped.
		 * }
		 */
		do_action( 'sadanalytics_onboarding_trial_roles_saved', array(
			'roles' => $saved,
			'skip'  => $skip,
		) );

		return $saved;
	}

	/**
	 * Persist the onboarding target-MRR choice and mark the step handled.
	 *
	 * On save (not skip) the target is applied via the SINGLE persisting writer
	 * of the target_mrr settings key, sadanalytics_persist_target_mrr() -- mirrors
	 * persist_trial_roles_onboarding() above, and deliberately does NOT
	 * run the settings-save reschedule / sadanalytics_save_settings_data path. Either way
	 * (save or skip) the handled flag is set so the step will not reappear. This
	 * is the method SadAnalytics_Ajax_Handler::handle_save_target_mrr()'s onboarding
	 * branch delegates to -- the endpoint itself stays a thin AJAX shell.
	 *
	 * @since 1.2.30
	 * @param int  $cents Target MRR in cents (ignored when $skip is true).
	 * @param bool $skip  Whether the user skipped the step.
	 * @return void
	 */
	public static function persist_target_mrr_onboarding( int $cents, bool $skip ): void {
		if ( ! $skip ) {
			sadanalytics_persist_target_mrr( $cents );
		}

		update_option( SadAnalytics_Onboarding_State::OPTION_TARGET_MRR_ONBOARDED, '1' );

		/**
		 * Fires after the onboarding target-MRR step is handled (saved or skipped).
		 *
		 * @since 1.2.30
		 * @since 1.2.33 Payload reshaped from ( int, bool ) to an assoc array; the
		 *                cents key is named target_mrr_cents, not cents.
		 * @param array $payload {
		 *     @type int  $target_mrr_cents Target MRR in cents ($skip true means it was not applied).
		 *     @type bool $skip             Whether the step was skipped.
		 * }
		 */
		do_action( 'sadanalytics_onboarding_target_mrr_saved', array(
			'target_mrr_cents' => $cents,
			'skip'             => $skip,
		) );
	}

	/**
	 * Render the wizard modal into the admin footer when appropriate.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function maybe_render() {
		if ( ! self::should_render() ) {
			return;
		}

		$sadanalytics_current_step = SadAnalytics_Onboarding_State::current_step();

		include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/onboarding/wizard-modal.php';
	}

	/**
	 * Enqueue wizard assets when the modal will be shown.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function maybe_enqueue() {
		if ( ! self::should_render() ) {
			return;
		}

		wp_enqueue_style( 'sadanalytics-admin-onboarding' );
		wp_enqueue_script( 'sadanalytics-admin-onboarding' );

		wp_localize_script(
			'sadanalytics-admin-onboarding',
			'sadanalyticsOnboarding',
			array(
				'i18n'            => self::get_i18n_strings(),
				'providerKeys'    => self::get_provider_key_specs(),
				'durationPhrases' => SadAnalytics_Sync_Settings::historical_duration_phrases(),
				'autoOpen'        => self::should_auto_open(),
				'dashboardUrl'    => sadanalytics_dashboard_url(),
			)
		);
	}

	/**
	 * Per-provider onboarding key specs, keyed by provider type, for the wizard's
	 * client-side mode detection. Provider-supplied so the shared JS stays
	 * provider-agnostic.
	 *
	 * @since 1.0.0
	 * @return array<string,array> Provider type to key spec.
	 */
	private static function get_provider_key_specs() {
		$specs = array();
		foreach ( SadAnalytics_Provider_Manager::get_supported_provider_types() as $type ) {
			$spec = SadAnalytics_Provider_Manager::get_onboarding_key_spec( $type );
			if ( ! empty( $spec ) ) {
				$specs[ $type ] = $spec;
			}
		}
		return $specs;
	}

	/**
	 * Translatable strings for the onboarding JS.
	 *
	 * Localised onto the wizard script handle as window.sadanalyticsOnboarding.i18n so the
	 * client never hard-codes user-facing copy. Mirrors the wp_localize_script
	 * pattern used by SadAnalytics_Admin::get_settings_i18n().
	 *
	 * @since 1.0.0
	 * @return array<string,string> Map of JS key to translated string.
	 */
	private static function get_i18n_strings() {
		return array(
			'errSavingState'  => __( 'Error saving state.', 'sad-subscription-analytics' ),
			'errNetwork'      => __( 'Network error. Please try again.', 'sad-subscription-analytics' ),
			'errEnterKey'     => __( 'Please enter your API key.', 'sad-subscription-analytics' ),
			'errInvalidKey'   => __( 'That does not look like a valid key for this provider. Please check it and try again.', 'sad-subscription-analytics' ),
			'errConnTest'     => __( 'Connection test failed.', 'sad-subscription-analytics' ),
			'errConnect'      => __( 'Failed to connect provider.', 'sad-subscription-analytics' ),
			'errGeneric'      => __( 'An error occurred. Please try again.', 'sad-subscription-analytics' ),
			'errSaveSettings' => __( 'Failed to save settings.', 'sad-subscription-analytics' ),
			'errStartSync'    => __( 'Failed to start sync.', 'sad-subscription-analytics' ),
			'modeTest'        => __( 'Test mode', 'sad-subscription-analytics' ),
			'modeLive'        => __( 'Live mode', 'sad-subscription-analytics' ),
			/* translators: 1: current step number, 2: total number of steps. */
			'stepLabel'       => __( 'Step %1$d of %2$d', 'sad-subscription-analytics' ),
			'syncDoneTitle'   => __( 'Sync complete', 'sad-subscription-analytics' ),
			'syncFailedTitle' => __( 'Sync could not finish', 'sad-subscription-analytics' ),
			'syncCancelled'   => __( 'Sync cancelled', 'sad-subscription-analytics' ),
			'syncBackground'  => __( 'Still syncing in the background. You can close this and open the dashboard; it will keep running.', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Whether the wizard markup + "Setup Wizard" header link should render.
	 *
	 * True for a user who can manage SadAnalytics, on a SadAnalytics page, while onboarding is
	 * incomplete (derived from site state), except while the Freemius opt-in
	 * shows (1.3.0). Memoized
	 * per request — admin_enqueue_scripts, admin_footer, and the header partial
	 * all call this; the computation fires only once.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function should_render() {
		if ( null !== self::$should_render_cache ) {
			return self::$should_render_cache;
		}
		self::$should_render_cache = self::compute_should_render();
		return self::$should_render_cache;
	}

	/**
	 * Compute whether the wizard should render (called once per request).
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Not while the Freemius opt-in shows (SadAnalytics_Freemius::is_optin_screen()).
	 * @return bool
	 */
	private static function compute_should_render() {
		if ( wp_doing_ajax() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		if ( ! SadAnalytics_Access::current_user_can_manage() ) {
			return false;
		}
		if ( ! sadanalytics()->admin || ! sadanalytics()->admin->is_sadanalytics_page() ) {
			return false;
		}
		// The Freemius opt-in fills the dashboard until the owner answers it, and
		// the wizard would open on top and cover its buttons. It opens on the
		// next load instead, which is where the opt-in hands over (1.3.0).
		// is_sadanalytics_page() above is false without a current screen, so a screen exists here.
		if ( SadAnalytics_Freemius::is_optin_screen( (string) get_current_screen()->id ) ) {
			return false;
		}
		// Site-level + provider-agnostic: show while any onboarding step is
		// still unsatisfied (no provider connected, or initial sync not run).
		return ! SadAnalytics_Onboarding_State::is_complete();
	}

	/**
	 * Whether the wizard should auto-open (pop up) on this page load.
	 *
	 * True when it would render AND the current admin has not skipped it this
	 * session. A skipped admin still gets the header link; only the auto-open
	 * is suppressed until their next login.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function should_auto_open() {
		return self::should_render() && ! SadAnalytics_Onboarding_State::is_skipped( get_current_user_id() );
	}

	/**
	 * Clear a user's per-session onboarding-skip flag on login.
	 *
	 * Hooked to wp_login (registered in SadAnalytics_Core, outside is_admin) so the
	 * wizard re-evaluates real site state on each new session.
	 *
	 * @since 1.0.0
	 * @param string  $user_login The user login (unused).
	 * @param WP_User $user       The logged-in user.
	 * @return void
	 */
	public static function clear_session_skip( $user_login, $user ) {
		if ( $user instanceof WP_User ) {
			delete_user_meta( $user->ID, SadAnalytics_User_Pref::META_KEY_ONBOARDING_SKIPPED );
		}
	}
}
