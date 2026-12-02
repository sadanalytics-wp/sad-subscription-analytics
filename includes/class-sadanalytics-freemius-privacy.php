<?php
/**
 * The Freemius SDK settings that decide what the SDK may contact.
 *
 * The plugin file loads this class before it starts the SDK, passes config() to
 * fs_dynamic_init() and hands the new instance to register(), so these settings hold
 * on every request where the SDK runs, including one where the rest of SadAnalytics
 * does not boot (a host missing a PHP extension, say). That is also why the class
 * uses nothing but WordPress itself: no SadAnalytics class, constant or function is
 * loaded yet when the plugin file reaches it, sadanalytics_fs() included (the plugin
 * file declares it next). site_opted_in() calls that accessor later, guarded, at
 * admin_init.
 *
 * What the settings keep the SDK from doing before the site is connected to Freemius:
 * - has_addons false: the SDK never fetches its list of extensions from Freemius,
 *   so it adds no page for them and makes that request on no admin page.
 * - pricing_url: the SDK's own Pricing page is turned into a link to the product
 *   site.
 * - The SDK's link pages (keep_sdk_pages_on_site()): until the site is connected to
 *   Freemius (see site_opted_in()), a visit to one is sent to the SadAnalytics
 *   dashboard, not to the address the SDK links it to (its contact form's address
 *   carries the site's details to Freemius).
 * - show_deactivation_feedback_form false: no feedback form when the plugin is
 *   deactivated.
 * - plugin_icon: the opt-in screen shows the icon the plugin ships, so the SDK
 *   never fetches one.
 *
 * SadAnalytics_Freemius changes how the SDK's opt-in screen and notices look and
 * where its notices show.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.3.3
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Freemius_Privacy
 *
 * @since 1.3.3
 */
class SadAnalytics_Freemius_Privacy {

	/**
	 * The plugin's Freemius slug, which is also its menu slug, so the SDK slugs its
	 * own pages from it (the Pricing page is SLUG-pricing).
	 * SadAnalytics_Admin::PAGE_SLUG is defined from it.
	 *
	 * @since 1.3.3
	 * @var string
	 */
	const SLUG = 'sad-subscription-analytics';

	/**
	 * Where the SDK's pricing link points: the product site's home page.
	 *
	 * @since 1.3.3
	 * @var string
	 */
	const PRICING_URL = 'https://sadanalytics.com/';

	/**
	 * The icon shown on the opt-in screen, relative to the plugin directory. Same
	 * glyph as admin/views/partials/brand-mark.php; change both. A file of its own
	 * because the SDK's icon filter takes a file path.
	 *
	 * @since 1.3.3
	 * @var string
	 */
	const ICON_PATH = 'assets/img/sadanalytics-icon.svg';

	/**
	 * The SDK's link pages for this plugin, as the page part of their slug
	 * (SLUG-<page>). The SDK makes each a link item once the opt-in is answered (pricing
	 * because of the pricing_url filter, contact because config() sets 'is_premium' to
	 * false, and the support forum): it
	 * registers a hidden page and, on admin_init, sends a visit to that page to the
	 * item's address (Freemius::_redirect_on_clicked_menu_link()). The addresses: the
	 * product site (pricing), the Freemius contact form, whose address carries the
	 * site's details (contact), and the WordPress.org support forum (wp-support-forum).
	 * The SDK's own contact links (Freemius::contact_url()) point at SLUG-contact too.
	 * tests/test-freemius-privacy.php pins how many add_submenu_link_item() call sites
	 * the bundled SDK's class-freemius.php has, so an update of the bundled SDK that
	 * adds one fails there (a site runs the
	 * newest SDK among its Freemius plugins, which no test here can see).
	 *
	 * @since 1.3.3
	 * @var string[]
	 */
	const SDK_LINK_PAGES = array( 'pricing', 'contact', 'wp-support-forum' );

	/**
	 * The settings passed to fs_dynamic_init().
	 *
	 * The SDK's menu entries are all off, so the SadAnalytics menu holds only
	 * SadAnalytics' pages. The Account page stays reachable, unlisted, from Settings,
	 * Diagnostics (SadAnalytics_Freemius::account_url()) once the site is connected to Freemius.
	 * Contact is off because users are supported on the WordPress.org forum. After
	 * the opt-in or a skip, the SDK lands on this top-level menu's page, the
	 * SadAnalytics dashboard.
	 *
	 * @since 1.3.3
	 * @return array
	 */
	public static function config() {
		return array(
			'id'               => '39878',
			'slug'             => self::SLUG,
			'premium_slug'     => 'sad-subscription-analytics-premium',
			'type'             => 'plugin',
			'public_key'       => 'pk_459e369bdadd9eb1d5a1cb321bc5b',
			'is_premium'       => false,
			'has_addons'       => false,
			'has_paid_plans'   => false,
			'is_org_compliant' => true,
			'menu'             => array(
				'slug'        => self::SLUG,
				'account'     => false,
				'contact'     => false,
				'support'     => false,
				'addons'      => false,
				'pricing'     => false,
				'affiliation' => false,
			),
		);
	}

	/**
	 * Register the filters above on the plugin's SDK instance, and keep a visit to the
	 * SDK's link pages on the site until the site is connected to Freemius (see
	 * site_opted_in()). keep_sdk_pages_on_site() does that, on admin_init at the
	 * default priority, so before the SDK's own redirect, which it hooks at
	 * WP_FS__LOWEST_PRIORITY. Called by the plugin file right after
	 * fs_dynamic_init().
	 *
	 * @since 1.3.3
	 * @param object $fs The plugin's Freemius instance (anything with the SDK's add_filter()).
	 * @return void
	 */
	public static function register( $fs ) {
		$fs->add_filter( 'pricing_url', array( __CLASS__, 'pricing_url' ) );
		$fs->add_filter( 'show_deactivation_feedback_form', '__return_false' );
		$fs->add_filter( 'plugin_icon', array( __CLASS__, 'plugin_icon' ) );

		add_action( 'admin_init', array( __CLASS__, 'keep_sdk_pages_on_site' ) );
	}

	/**
	 * The SDK's pricing link: the product site, whatever the SDK built. The SDK also
	 * calls this with null when it decides whether to register its own Pricing page;
	 * any answer other than null makes it a link instead.
	 *
	 * @since 1.3.3
	 * @param string|null $url The link the SDK built, or null.
	 * @return string
	 */
	public static function pricing_url( $url = null ) {
		return self::PRICING_URL;
	}

	/**
	 * The opt-in screen's icon, as an absolute path.
	 *
	 * @since 1.3.3
	 * @return string
	 */
	public static function plugin_icon() {
		return dirname( __DIR__ ) . '/' . self::ICON_PATH;
	}

	/**
	 * Until the site is connected to Freemius, send a visit to one of the SDK's link pages
	 * for this plugin (SDK_LINK_PAGES) to the SadAnalytics dashboard instead of the address
	 * the SDK links it to. Once it is (site_opted_in() says when), the SDK's links
	 * work as the SDK means them to (the SDK's own contact links, for one, point at
	 * SLUG-contact). The page is read and cleaned as the SDK reads it (fs_request_get()
	 * then strtolower() in Freemius::_redirect_on_clicked_menu_link()), so the two
	 * see the same page (for the bundled SDK's reader). Every other request passes
	 * through untouched.
	 *
	 * @since 1.3.3
	 * @return void
	 */
	public static function keep_sdk_pages_on_site() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads which page is open, changes nothing.
		$page = isset( $_REQUEST['page'] ) && is_string( $_REQUEST['page'] ) ? strtolower( sanitize_text_field( wp_unslash( $_REQUEST['page'] ) ) ) : '';
		if ( '' === $page || static::site_opted_in() ) {
			return;
		}
		foreach ( self::SDK_LINK_PAGES as $link_page ) {
			if ( self::SLUG . '-' . $link_page === $page ) {
				wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
				exit;
			}
		}
	}

	/**
	 * Whether the SDK has this site registered with Freemius (is_registered()): true
	 * after an opt-in or any other way the SDK registers the site, and still true after
	 * the owner pauses sharing from the Plugins screen. False when the SDK is not
	 * loaded. Read with static:: so a test can stand in.
	 *
	 * @since 1.3.3
	 * @return bool
	 */
	protected static function site_opted_in() {
		return function_exists( 'sadanalytics_fs' ) && (bool) sadanalytics_fs()->is_registered();
	}
}
