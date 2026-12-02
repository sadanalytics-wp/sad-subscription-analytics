<?php
/**
 * SadAnalytics' presentation of the bundled Freemius SDK.
 *
 * The SDK itself is initialised at the top of the plugin file (sadanalytics_fs()), with
 * the settings and filters that decide what it may contact
 * (SadAnalytics_Freemius_Privacy). This class only changes how it looks and reads:
 * SadAnalytics' copy on the opt-in screen, a stylesheet scoped to that screen, and the
 * account-page link the Settings page shows, since the SDK's Account entry is out of
 * the SadAnalytics menu. It also tells SadAnalytics' notice stripper which of
 * Freemius's notices are SadAnalytics' own (is_own_notice_callback()), keeps this
 * plugin's own Freemius notices to the screens where SadAnalytics shows its own
 * (show_admin_notice()), and turns off the SDK's affiliate-programme notice.
 *
 * init() and account_url() return early when sadanalytics_fs() is not defined, which is
 * the case under the PHPUnit suite (the plugin file skips the SDK there), so
 * nothing else in this class is hooked there. is_optin_screen() is still
 * reached (the onboarding wizard calls it) and answers false unless a filter
 * says otherwise, and so is is_own_notice_callback() (the notice stripper calls
 * it), which answers false while the SDK's notice-manager class is absent.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Freemius
 *
 * @since 1.3.0
 */
class SadAnalytics_Freemius {

	/**
	 * The opt-in screen's stylesheet, relative to the plugin directory.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const OPTIN_CSS_PATH = 'assets/css/admin-freemius.css';

	/**
	 * Style handle for the opt-in stylesheet.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const OPTIN_STYLE_HANDLE = 'sadanalytics-freemius-optin';

	/**
	 * A regex matching the screen id of a page slugged PAGE_SLUG or PAGE_SLUG-<page>
	 * (is_sdk_page()). PAGE_SLUG holds no regex metacharacter.
	 *
	 * @since 1.3.1
	 * @var string
	 */
	const SDK_PAGE_SCREEN_PATTERN = '/_page_' . SadAnalytics_Admin::PAGE_SLUG . '(?:-[a-z0-9-]+)?$/';

	/**
	 * The Freemius module slugs whose notices are always SadAnalytics' own: this
	 * plugin's. Freemius gives each module its own notice manager, whose id is the
	 * module slug, the 'slug' in SadAnalytics_Freemius_Privacy::config(). A companion
	 * plugin with its own Freemius module adds its slug through
	 * own_notice_manager_ids().
	 *
	 * Not SadAnalytics': other plugins' managers, and the SDK's three shared ones,
	 * 'global', 'global_clone_resolution_notices' and 'all_admins'. They carry other
	 * Freemius-powered plugins' messages, so they stay off SadAnalytics' pages and
	 * show on every other admin screen (owner's decision, 2026-11-11).
	 *
	 * @since 1.3.0
	 * @since 1.3.3 Holds this plugin's module only; other modules come from the filter.
	 * @var string[]
	 */
	const OWN_NOTICE_MANAGER_IDS = array( SadAnalytics_Freemius_Privacy::SLUG );

	/**
	 * Register the SDK presentation filters and the opt-in stylesheet hook. Called
	 * from SadAnalytics_Core::init_hooks() outside its is_admin() block, so the filters
	 * are in place on any request where the SDK reads them, not only admin screens.
	 *
	 * @since 1.3.0
	 * @since 1.3.3 No checkout/parameters filter; plugin_icon is registered by
	 *              SadAnalytics_Freemius_Privacy::register().
	 * @return void
	 */
	public static function init(): void {
		if ( ! function_exists( 'sadanalytics_fs' ) ) {
			return;
		}

		$fs = sadanalytics_fs();
		$fs->add_filter( 'connect-header', array( __CLASS__, 'connect_header' ) );
		$fs->add_filter( 'connect_message', array( __CLASS__, 'connect_message' ) );
		$fs->add_filter( 'show_admin_notice', array( __CLASS__, 'show_admin_notice' ) );
		// The SDK's one-time affiliate-programme promotion: the menu's
		// 'affiliation' => false hides only the menu entry, not this notice.
		$fs->add_filter( 'show_affiliate_program_notice', '__return_false' );

		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_optin_styles' ) );
	}

	/**
	 * The opt-in screen's heading.
	 *
	 * @since 1.3.0
	 * @return string Heading HTML.
	 */
	public static function connect_header(): string {
		return '<h2 style="text-align: center">'
			. esc_html__( 'Thanks for installing Sad Subscription Analytics', 'sad-subscription-analytics' )
			. '</h2>';
	}

	/**
	 * The opt-in screen's message, in SadAnalytics' voice. The permissions list the SDK
	 * renders under it itemises what an opt-in shares. The freemius.com link opens
	 * the SDK's opt-in terms page, the one its footer "Terms of Service" link opens,
	 * and takes tabindex 1 like the form's other controls so keyboard order follows
	 * the screen.
	 *
	 * @since 1.3.0
	 * @param string $message The SDK's default message HTML (replaced).
	 * @return string Message HTML.
	 */
	public static function connect_message( $message ): string {
		$terms_link = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer" tabindex="1">freemius.com</a>',
			esc_url( sadanalytics_fs()->get_usage_tracking_terms_url() )
		);

		return sprintf(
			/* translators: %s: link to freemius.com */
			esc_html__( 'Opt in to get emails about security fixes, new features and occasional offers, and to share some basic details about your WordPress setup through %s. It helps us make SadAnalytics work well on sites like yours. The opt-in never sends your payment data or your customers\' details. If you skip, SadAnalytics works exactly the same.', 'sad-subscription-analytics' ),
			$terms_link
		);
	}

	/**
	 * Show this plugin's own Freemius notices only where SadAnalytics shows its own:
	 * the screens in SadAnalytics_Admin::SITE_NOTICE_SCREENS (the Plugins screen),
	 * SadAnalytics' pages, and the SDK's own pages for this plugin (is_sdk_page()).
	 *
	 * Out of the box the SDK shows them on every admin screen, WordPress's Dashboard
	 * included. The one a new install meets is "Complete Activation Now", shown until
	 * the opt-in is answered, with no close button; WordPress.org's Guideline 11 asks
	 * plugins to keep notices to their own pages or to the context they are about.
	 *
	 * The filter is the free plugin's instance's own, so other Freemius-powered
	 * plugins' notices, the SDK's shared notice managers and any other module's
	 * instance are not affected.
	 *
	 * @since 1.3.1
	 * @param mixed $show Whether the SDK would show the notice.
	 * @return mixed false away from those screens or with no current screen;
	 *               otherwise $show unchanged.
	 */
	public static function show_admin_notice( $show ) {
		if ( true !== $show ) {
			return $show;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}

		$screen_id = (string) $screen->id;
		if ( in_array( $screen_id, SadAnalytics_Admin::SITE_NOTICE_SCREENS, true ) || self::is_sdk_page( $screen_id ) ) {
			return true;
		}
		return sadanalytics()->admin instanceof SadAnalytics_Admin && sadanalytics()->admin->is_sadanalytics_page( $screen_id );
	}

	/**
	 * Whether a screen is one of the SDK's own pages for this plugin (Account and the
	 * like), which SadAnalytics_Admin::is_sadanalytics_page() does not count: the SDK
	 * slugs them <menu slug>-<page> (FS_Admin_Menu_Manager::get_slug()), and WordPress
	 * ids a page <parent>_page_<slug>, listed in a menu or not. The menu slug given to
	 * fs_dynamic_init() is SadAnalytics_Freemius_Privacy::SLUG, which PAGE_SLUG is
	 * defined from. The pattern also matches SadAnalytics' dashboard and
	 * Settings, whose slugs are PAGE_SLUG and PAGE_SLUG-settings. Anchored on "_page_"
	 * and the end, so a page whose slug only contains PAGE_SLUG is not one.
	 *
	 * @since 1.3.1
	 * @param string $screen_id Screen id.
	 * @return bool
	 */
	private static function is_sdk_page( string $screen_id ): bool {
		return 1 === preg_match( self::SDK_PAGE_SCREEN_PATTERN, $screen_id );
	}

	/**
	 * Whether SadAnalytics treats this request as showing the Freemius opt-in. Only ever
	 * true on the SadAnalytics dashboard. There, it is true while the SDK is loaded and
	 * the owner has neither opted in nor skipped (the SDK shows the opt-in in
	 * place of the dashboard until then), and the sadanalytics_freemius_optin_showing
	 * filter can change that answer.
	 *
	 * @since 1.3.0
	 * @param string $screen_id The current admin screen id (for SadAnalytics' top-level
	 *                          page this is also its hook suffix).
	 * @return bool
	 */
	public static function is_optin_screen( string $screen_id ): bool {
		if ( 'toplevel_page_' . SadAnalytics_Admin::PAGE_SLUG !== $screen_id ) {
			return false;
		}

		/**
		 * Filters whether SadAnalytics treats its dashboard as showing the Freemius opt-in
		 * on this request. While it does, SadAnalytics keeps its onboarding wizard closed
		 * so it cannot cover the opt-in, and, with the SDK loaded, loads the
		 * opt-in stylesheet. The SDK alone decides whether the opt-in itself
		 * shows. Runs only on the SadAnalytics dashboard's screen.
		 *
		 * @since 1.3.0
		 * @param bool $showing Whether the SDK is loaded and in activation mode.
		 */
		return (bool) apply_filters( 'sadanalytics_freemius_optin_showing', function_exists( 'sadanalytics_fs' ) && sadanalytics_fs()->is_activation_mode() );
	}

	/**
	 * Load the opt-in stylesheet on the SadAnalytics dashboard while Freemius shows its
	 * opt-in there, and nowhere else.
	 *
	 * @since 1.3.0
	 * @param string $hook_suffix The current admin page's hook suffix.
	 * @return void
	 */
	public static function enqueue_optin_styles( $hook_suffix ): void {
		if ( ! self::is_optin_screen( (string) $hook_suffix ) ) {
			return;
		}

		// Depends on the token sheet every SadAnalytics page loads: the rules use its tokens.
		wp_enqueue_style(
			self::OPTIN_STYLE_HANDLE,
			SADANALYTICS_PLUGIN_URL . self::OPTIN_CSS_PATH,
			array( 'sadanalytics-admin-tokens' ),
			sadanalytics_asset_version( self::OPTIN_CSS_PATH )
		);
	}

	/**
	 * The Freemius account page's URL for a site connected to Freemius, else ''.
	 *
	 * A site is connected by the opt-in, and also when a plugin that extends this
	 * one activates its own Freemius account (the SDK then registers this plugin
	 * too). Freemius keeps the account (so this keeps returning the URL) after the
	 * site pauses sharing with the Opt Out link on the Plugins page; a Disconnect
	 * on the account page deletes it, and this then returns ''. A site that
	 * skipped and was not connected that way has no account page to link to.
	 *
	 * @since 1.3.0
	 * @return string
	 */
	public static function account_url(): string {
		if ( ! function_exists( 'sadanalytics_fs' ) || ! sadanalytics_fs()->is_registered() ) {
			return '';
		}
		return (string) sadanalytics_fs()->get_account_url();
	}

	/**
	 * The Freemius module slugs whose notices are SadAnalytics' own: this plugin's
	 * (OWN_NOTICE_MANAGER_IDS), always, plus any slug a companion plugin names on the
	 * sadanalytics_own_notice_manager_ids filter. Anything but a non-empty string, and
	 * repeats, are dropped: notice_manager_id() answers '' for a manager it cannot
	 * read, which must stay foreign.
	 *
	 * @since 1.3.3
	 * @return string[]
	 */
	public static function own_notice_manager_ids(): array {
		/**
		 * Filters the Freemius module slugs whose notices SadAnalytics keeps on its own
		 * pages when it strips other notices there. A companion plugin with its own
		 * Freemius module adds its slug. This plugin's own slug is kept whatever a
		 * listener returns.
		 *
		 * @since 1.3.3
		 * @param string[] $ids The module slugs, this plugin's first.
		 */
		$ids = apply_filters( 'sadanalytics_own_notice_manager_ids', self::OWN_NOTICE_MANAGER_IDS );
		$ids = is_array( $ids ) ? array_filter(
			$ids,
			static function ( $id ) {
				return is_string( $id ) && '' !== $id;
			}
		) : array();
		return array_values( array_unique( array_merge( self::OWN_NOTICE_MANAGER_IDS, $ids ) ) );
	}

	/**
	 * Whether an admin-notice callback is Freemius printing SadAnalytics' notices:
	 * a method of a notice manager whose module is SadAnalytics' own
	 * (own_notice_manager_ids()). Freemius hooks each module's manager as
	 * array( $manager, '_admin_notices_hook' ). SadAnalytics_Admin keeps these
	 * callbacks when it strips other notices from SadAnalytics' pages.
	 *
	 * Reachable without the SDK: where FS_Admin_Notice_Manager is not declared (the
	 * pure suite; the integration suite declares a stand-in,
	 * tests/integration/fixtures/class-fs-admin-notice-manager-stand-in.php),
	 * instanceof answers false without autoloading, and so does this.
	 *
	 * @since 1.3.0
	 * @param mixed $callback A callback registered on an admin-notice hook.
	 * @return bool
	 */
	public static function is_own_notice_callback( $callback ): bool {
		if ( ! is_array( $callback ) || ! isset( $callback[0] ) || ! ( $callback[0] instanceof FS_Admin_Notice_Manager ) ) {
			return false;
		}
		return in_array( self::notice_manager_id( $callback[0] ), self::own_notice_manager_ids(), true );
	}

	/**
	 * The module slug a Freemius notice manager belongs to, read from the manager
	 * itself, or '' when it cannot be read (which makes the caller treat the
	 * manager as foreign).
	 *
	 * The SDK keeps the slug in the protected $_id and gives it no getter. Never
	 * look a manager up with FS_Admin_Notice_Manager::instance() or
	 * FS_Admin_Notices::instance() instead: each creates a manager with a blank
	 * title and affix when none exists yet, and Freemius then reuses that one.
	 *
	 * The newest Freemius SDK among the active plugins is the one loaded, so the
	 * class may come from another plugin's copy; any failure to read the slug
	 * (a missing or typed-but-unset property) answers '' rather than a fatal on
	 * a SadAnalytics page. setAccessible() is needed before PHP 8.1 only, and PHP
	 * 8.5 deprecates it.
	 *
	 * @since 1.3.0
	 * @param FS_Admin_Notice_Manager $manager A Freemius notice manager.
	 * @return string
	 */
	private static function notice_manager_id( $manager ): string {
		try {
			$property = new ReflectionProperty( $manager, '_id' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$id = $property->getValue( $manager );
		} catch ( Throwable $e ) {
			return '';
		}
		return is_string( $id ) ? $id : '';
	}
}
