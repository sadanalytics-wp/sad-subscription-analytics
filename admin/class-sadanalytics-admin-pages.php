<?php
/**
 * Phase 13 admin pages registration + asset enqueueing.
 *
 * @package Sad_Subscription_Analytics
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL here interpolates only table names (SadAnalytics_DB_Helper::table() and core tables, from $wpdb->prefix) and fixed fragments built from class constants; every value is a $wpdb->prepare() placeholder.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Admin_Pages
 *
 * Registers the top-level SadAnalytics menu + its submenus, in registration
 * order: Dashboard, Revenue, Upcoming Payments, Reactivations, Payment
 * Recovery, Customers, Subscriptions, Transactions, Trial Conversions,
 * Cohorts, Settings -- all unconditional -- then a locked-placeholder submenu
 * for every Pro feature no active add-on claims (register_pro_placeholders()).
 * Manual Payments is such a feature (Milestone 3.4b): its real page lives in
 * the SadAnalytics Pro add-on, so this class shows a locked placeholder at the Manual
 * Payments slug when the add-on is absent and the manual provider is available.
 * Enqueues assets scoped by screen ID per the Phase 13 enqueue table. Does NOT
 * handle AJAX — that lives in SadAnalytics_Ajax_Handler.
 *
 * @since 1.0.0
 * @since 1.3.0 Also registers a locked-placeholder submenu for every Pro
 *              feature no active add-on claims (register_pro_placeholders()).
 * @since 1.3.0 Manual Payments moved to the SadAnalytics Pro add-on (Milestone 3.4b);
 *              the free core shows a placeholder at its slug instead.
 */
class SadAnalytics_Admin_Pages {

	/**
	 * Submenu slugs. Dashboard's slug equals the parent slug (SadAnalytics_Admin::PAGE_SLUG)
	 * so it acts as the default landing page; Settings uses SadAnalytics_Admin::SETTINGS_SLUG.
	 * The middle three are owned by this class.
	 *
	 * @since 1.0.0
	 */
	const SLUG_COHORTS       = 'sadanalytics-cohorts';
	const SLUG_CUSTOMERS     = 'sadanalytics-customers';
	const SLUG_TRANSACTIONS  = 'sadanalytics-transactions';
	// Stage 1.5.1 report pages.
	const SLUG_SUBSCRIPTIONS = 'sadanalytics-subscriptions';
	const SLUG_UPCOMING      = 'sadanalytics-upcoming-payments';
	const SLUG_REVENUE       = 'sadanalytics-revenue';
	// Stage 1.5.2 manual payments management page.
	const SLUG_MANUAL        = 'sadanalytics-manual';
	// Stage 1.1 conversions report page.
	const SLUG_CONVERSIONS   = 'sadanalytics-conversions';
	// Stage 1.1 reactivation report page.
	const SLUG_REACTIVATIONS = 'sadanalytics-reactivations';
	// Stage 1.1 failed-payment recovery report page.
	const SLUG_RECOVERY      = 'sadanalytics-recovery';

	/**
	 * Pro feature key for manual payments: a pro_features() key, and the value an
	 * active add-on names on sadanalytics_claimed_features when it supplies the feature.
	 *
	 * @since 1.3.0
	 */
	const FEATURE_MANUAL = 'manual';

	/**
	 * Pro feature key for Upcoming Payments: a pro_features() key, and the value
	 * an active add-on names on sadanalytics_claimed_features when it supplies the report.
	 *
	 * @since 1.3.0
	 */
	const FEATURE_UPCOMING = 'upcoming';

	/**
	 * Pro feature key for CSV export: the value an active add-on names on
	 * sadanalytics_claimed_features when it supplies export. Not a pro_features() key,
	 * because export has no page of its own: while it is unclaimed, the report
	 * toolbar (admin/views/partials/report/toolbar.php) shows a locked Export
	 * button linking to the pricing page (decision D5).
	 *
	 * @since 1.3.0
	 */
	const FEATURE_EXPORT = 'export';

	/**
	 * Pro feature key for choosing who can see SadAnalytics: the value an active add-on
	 * names on sadanalytics_claimed_features when it supplies the Access list. Not a
	 * pro_features() key, because it lives on a Settings tab rather than a page
	 * of its own. While it is unclaimed the Settings Access tab shows a locked
	 * card. The claim decides only that tab: the add-on applies its list with
	 * its own user_has_cap filter, and the core grants SadAnalytics' capabilities to
	 * every administrator (SadAnalytics_Access).
	 *
	 * @since 1.3.0
	 */
	const FEATURE_ACCESS = 'access';

	/**
	 * Script handle of the bundled Chart.js, which the Dashboard and Cohorts
	 * scripts name as a dependency.
	 *
	 * @since 1.3.0
	 */
	const CHARTJS_HANDLE = 'sadanalytics-chartjs';

	/**
	 * Script and style handle of the Dashboard's own assets. dashboard-page.php
	 * attaches the page data to the script through this handle, so the two
	 * cannot drift apart.
	 *
	 * @since 1.3.0
	 */
	const DASHBOARD_HANDLE = 'sadanalytics-admin-dashboard';

	/**
	 * URL query parameters shared across the Customers + Transactions list
	 * pages. Constants exist to pin the strings in one place — every page
	 * template, partial, CSV builder, and AJAX handler reads them from here
	 * rather than hand-typing 'plan'/'q'/'paged' etc.
	 *
	 * Filter-specific URL params live on their resolver classes:
	 *   SadAnalytics_Customer_Tab::URL_PARAM       => 'tab'
	 *   SadAnalytics_Subscription_Status::URL_PARAM => 'status'
	 *   SadAnalytics_Transaction_Type::URL_PARAM    => 'type'
	 *
	 * @since 1.0.0
	 */
	const URL_PARAM_PLAN     = 'plan';
	const URL_PARAM_PROVIDER = 'provider';
	const URL_PARAM_QUERY    = 'q';
	const URL_PARAM_PAGED    = 'paged';
	const URL_PARAM_RANGE    = 'range';
	const URL_PARAM_CURRENCY = 'currency';
	// Stage 1.5.1 shared report toolbar params.
	const URL_PARAM_REPORT   = 'report';
	const URL_PARAM_GROUP    = 'group_by';
	const URL_PARAM_START    = 'start';
	const URL_PARAM_END      = 'end';
	const URL_PARAM_METHOD        = 'method';
	// Stage 1.2.30 report list sorting params (session-only — never persisted).
	const URL_PARAM_ORDERBY  = 'orderby';
	const URL_PARAM_ORDER    = 'order';

	/**
	 * Framework-level report filter param keys, shared by first render
	 * (report-page.php) and the AJAX endpoint (handle_report_data()) so a param
	 * added to one path can never be silently missing from the other. Callers
	 * array_merge() this onto $report->filter_keys().
	 *
	 * @since 1.2.30
	 * @return string[]
	 */
	public static function report_framework_params() {
		return array(
			self::URL_PARAM_RANGE,
			self::URL_PARAM_START,
			self::URL_PARAM_END,
			self::URL_PARAM_GROUP,
			self::URL_PARAM_QUERY,
			self::URL_PARAM_PAGED,
			self::URL_PARAM_ORDERBY,
			self::URL_PARAM_ORDER,
		);
	}

	/**
	 * Hooknames returned by add_menu_page() / add_submenu_page(). Captured
	 * during register_menu() so enqueue_assets() can compare $hook_suffix
	 * against the values WordPress actually registered.
	 *
	 * We can't hard-code these because WP builds SUBMENU hooknames from
	 * sanitize_title( $parent_menu_title ) — NOT the parent slug. With a
	 * parent title of "SadAnalytics" the submenu prefix is `sadanalytics_`,
	 * not `sad-subscription-analytics_`. Capturing the return value
	 * sidesteps that convention entirely.
	 *
	 * Null until register_menu() fires on 'admin_menu'.
	 *
	 * @since 1.0.0
	 * @var string|null
	 */
	private $hook_dashboard;

	/** @var string|null Hookname for the Cohorts submenu. See $hook_dashboard. */
	private $hook_cohorts;

	/** @var string|null Hookname for the Customers submenu. See $hook_dashboard. */
	private $hook_customers;

	/** @var string|null Hookname for the Transactions submenu. See $hook_dashboard. */
	private $hook_transactions;

	/** @var string|null Hookname for the Subscriptions report submenu. See $hook_dashboard. */
	private $hook_subscriptions;

	/** @var string|null Hookname for the Revenue / MRR report submenu. See $hook_dashboard. */
	private $hook_revenue;

	/** @var string|null Hookname for the Conversions report submenu (Stage 1.1). See $hook_dashboard. */
	private $hook_conversions;

	/** @var string|null Hookname for the Reactivations report submenu (Stage 1.1). See $hook_dashboard. */
	private $hook_reactivations;

	/** @var string|null Hookname for the Recovery report submenu (Stage 1.1). See $hook_dashboard. */
	private $hook_recovery;

	/**
	 * Hooknames for Pro-feature placeholder submenus, keyed by feature key --
	 * one entry per unclaimed_features() descriptor, captured by
	 * register_pro_placeholders() the same way every other $hook_* property is
	 * captured (see $hook_dashboard). Feeds get_page_hooknames() so a
	 * placeholder page counts as a SadAnalytics page like any other.
	 *
	 * With SadAnalytics Pro absent this holds the `upcoming` placeholder (Milestone 4a,
	 * always -- it has no available_cb) and the `manual` placeholder (Milestone
	 * 3.4b, only when the manual provider is available): pro_features() ships
	 * both base entries, unclaimed_features() keeps each while no add-on claims
	 * it, and register_pro_placeholders() captures the hooknames here. A feature
	 * is dropped when SadAnalytics Pro claims it (sadanalytics_claimed_features) or, for `manual`,
	 * when an enabled connector makes manual entry unavailable (available_cb
	 * returns false).
	 *
	 * @since 1.3.0
	 * @var string[]
	 */
	private $hook_pro_placeholders = array();

	/** @var string[]|null Memoized CORE hooknames, before the sadanalytics_admin_page_hooknames filter -- get_page_hooknames() applies that filter to this cached list on every read. Null until the first non-empty core result. @since 1.1.0 */
	private $page_hooknames_cache = null;

	/**
	 * Initialize hooks. Called from SadAnalytics_Core::init_hooks().
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->load_component_partials();
		add_action( 'admin_menu',            array( $this, 'register_menu' ) );
		// Late, so SadAnalytics Pro's pages (admin_menu priority 11) are in place.
		add_action( 'admin_menu',            array( $this, 'order_submenu' ), 999 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Order SadAnalytics' sidebar submenu like the header's tabs (nav_model()).
	 *
	 * Pages register in different places: the core's in register_menu(), the
	 * locked Pro placeholders after Settings, and SadAnalytics Pro's real pages at
	 * admin_menu priority 11. Unsorted, Upcoming Payments and Manual Payments
	 * sat after Settings while the header shows Upcoming Payments under Revenue
	 * and Manual before Settings. Each entry is ranked by its slug's first place
	 * in nav_model(); entries nav_model() does not know keep their own order
	 * after the known ones.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	public function order_submenu() {
		global $submenu;
		if ( empty( $submenu[ SadAnalytics_Admin::PAGE_SLUG ] ) || ! is_array( $submenu[ SadAnalytics_Admin::PAGE_SLUG ] ) ) {
			return;
		}

		$rank = array();
		foreach ( self::nav_model() as $group ) {
			foreach ( (array) ( isset( $group['leaves'] ) ? $group['leaves'] : array() ) as $leaf ) {
				if ( isset( $leaf['slug'] ) && ! isset( $rank[ $leaf['slug'] ] ) ) {
					$rank[ $leaf['slug'] ] = count( $rank );
				}
			}
		}

		// The original position breaks ties, so the sort is stable on PHP 7.4.
		$unknown = count( $rank );
		$ranked  = array();
		foreach ( array_values( $submenu[ SadAnalytics_Admin::PAGE_SLUG ] ) as $position => $entry ) {
			$slug     = isset( $entry[2] ) ? (string) $entry[2] : '';
			$ranked[] = array( isset( $rank[ $slug ] ) ? $rank[ $slug ] : $unknown, $position, $entry );
		}
		usort(
			$ranked,
			static function ( $a, $b ) {
				return array( $a[0], $a[1] ) <=> array( $b[0], $b[1] );
			}
		);
		$submenu[ SadAnalytics_Admin::PAGE_SLUG ] = array_column( $ranked, 2 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reorders SadAnalytics' own submenu entries; WordPress has no API for submenu order.
	}

	/**
	 * Require_once all shared component partials so the sadanalytics_* global
	 * functions (sadanalytics_notice, sadanalytics_provider_mark, etc.) are available
	 * everywhere — including admin_notices() which fires before any page
	 * template renders.
	 *
	 * Phase 13 M3.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function load_component_partials() {
		$dir   = SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/components/';
		$names = array(
			'drawer',
			'metric-tip',
			'notice',
			'pagination',
			'provider-mark',
			'status-pill',
		);
		// require_once will fatal cleanly if a file is missing — no need for
		// a pre-check stat() per partial on every admin page load.
		foreach ( $names as $name ) {
			require_once $dir . $name . '.php';
		}
	}

	/**
	 * Returns shared page bootstrap context and warms the current user's meta object cache.
	 *
	 * Call once at the top of every SadAnalytics page template before rendering partials.
	 *
	 * @since 1.0.0
	 * @since 1.2.8 $provider_id is always 0; the provider-ranking query was
	 *              dropped because no consumer read it (Batch B, task B1.2).
	 * @return array {
	 *     @type int  $provider_id   Always 0; kept for shape compatibility only.
	 *     @type bool $is_configured Whether the plugin has a configured provider.
	 * }
	 */
	public static function page_context() {
		get_user_meta( get_current_user_id() ); // warm WP user-meta object cache.
		return array(
			// Ranking is deferred; no page_context() consumer reads this
			// (dashboard-page.php, report-page.php, cohorts-page.php all
			// read only is_configured).
			'provider_id'   => 0,
			'is_configured' => sadanalytics()->is_configured(),
		);
	}

	/**
	 * The grouped admin nav model rendered by sadanalytics-header.php's tab row and
	 * sub-nav, and mirrored 1:1 in the WP sidebar (admin-shell.js supplies the
	 * submenu group labels).
	 *
	 * Extracted verbatim from sadanalytics-header.php's inline $sadanalytics_nav construction
	 * (Admin UI Redesign), including the Manual-availability gate -- see the
	 * sadanalytics_report_nav_items filter docblock below for the group => { label,
	 * icon, leaves } shape this returns. With no listener attached, returns
	 * byte-identical to the pre-extraction inline array.
	 *
	 * @since 1.3.0
	 * @return array
	 */
	public static function nav_model() {
		// Grouped navigation model. Each group's first leaf is the tab target. Settings
		// leaves carry a 'panel' id so the header sub-nav drives the in-page panel
		// toggle (admin-settings.js) while remaining real ?tab= links for no-JS / deep
		// links.
		$nav = array(
			'dashboard' => array(
				'label'  => __( 'Dashboard', 'sad-subscription-analytics' ),
				'icon'   => 'gauge',
				'leaves' => array(
					'dashboard' => array( 'label' => __( 'Dashboard', 'sad-subscription-analytics' ), 'slug' => SadAnalytics_Admin::PAGE_SLUG ),
				),
			),
			'revenue'   => array(
				'label'  => __( 'Revenue', 'sad-subscription-analytics' ),
				'icon'   => 'dollar',
				'leaves' => array(
					'revenue'  => array( 'label' => __( 'Revenue & MRR', 'sad-subscription-analytics' ),    'slug' => SadAnalytics_Admin_Pages::SLUG_REVENUE ),
					'upcoming' => array( 'label' => __( 'Upcoming Payments', 'sad-subscription-analytics' ), 'slug' => SadAnalytics_Admin_Pages::SLUG_UPCOMING ),
					'reactivations' => array( 'label' => __( 'Reactivations', 'sad-subscription-analytics' ), 'slug' => SadAnalytics_Admin_Pages::SLUG_REACTIVATIONS ),
					'recovery' => array( 'label' => __( 'Payment Recovery', 'sad-subscription-analytics' ), 'slug' => SadAnalytics_Admin_Pages::SLUG_RECOVERY ),
				),
			),
			'customers' => array(
				'label'  => __( 'Customers', 'sad-subscription-analytics' ),
				'icon'   => 'users',
				'leaves' => array(
					'customers'     => array( 'label' => __( 'Customers', 'sad-subscription-analytics' ),     'slug' => SadAnalytics_Admin_Pages::SLUG_CUSTOMERS ),
					'subscriptions' => array( 'label' => __( 'Subscriptions', 'sad-subscription-analytics' ), 'slug' => SadAnalytics_Admin_Pages::SLUG_SUBSCRIPTIONS ),
					'transactions'  => array( 'label' => __( 'Transactions', 'sad-subscription-analytics' ),  'slug' => SadAnalytics_Admin_Pages::SLUG_TRANSACTIONS ),
					'conversions'   => array( 'label' => __( 'Trial Conversions', 'sad-subscription-analytics' ),   'slug' => SadAnalytics_Admin_Pages::SLUG_CONVERSIONS ),
				),
			),
			'retention' => array(
				'label'  => __( 'Retention', 'sad-subscription-analytics' ),
				'icon'   => 'repeat',
				'leaves' => array(
					'cohorts' => array( 'label' => __( 'Cohorts', 'sad-subscription-analytics' ), 'slug' => SadAnalytics_Admin_Pages::SLUG_COHORTS ),
				),
			),
			'data'      => array(
				'label'  => __( 'Manual', 'sad-subscription-analytics' ),
				'icon'   => 'database',
				'leaves' => array(
					'manual' => array( 'label' => __( 'Manual Payments', 'sad-subscription-analytics' ), 'slug' => SadAnalytics_Admin_Pages::SLUG_MANUAL ),
				),
			),
			'settings'  => array(
				'label'  => __( 'Settings', 'sad-subscription-analytics' ),
				'icon'   => 'gear',
				'leaves' => array(
					'settings'           => array( 'label' => __( 'General', 'sad-subscription-analytics' ),          'slug' => SadAnalytics_Admin::SETTINGS_SLUG, 'panel' => 'sadanalytics-panel-general' ),
					'settings-providers' => array( 'label' => __( 'Payment Providers', 'sad-subscription-analytics' ), 'slug' => SadAnalytics_Admin::SETTINGS_SLUG, 'tab' => 'providers', 'panel' => 'sadanalytics-panel-providers' ),
					'settings-sync'      => array( 'label' => __( 'Data Sync', 'sad-subscription-analytics' ),         'slug' => SadAnalytics_Admin::SETTINGS_SLUG, 'tab' => 'sync', 'panel' => 'sadanalytics-panel-sync' ),
					'settings-digest'        => array( 'label' => __( 'Email Digest', 'sad-subscription-analytics' ),  'slug' => SadAnalytics_Admin::SETTINGS_SLUG, 'tab' => 'digest',       'panel' => 'sadanalytics-panel-digest' ),
					'settings-diagnostics'   => array( 'label' => __( 'Diagnostics', 'sad-subscription-analytics' ),   'slug' => SadAnalytics_Admin::SETTINGS_SLUG, 'tab' => 'diagnostics',  'panel' => 'sadanalytics-panel-diagnostics' ),
					'settings-connectors'    => array( 'label' => __( 'Connectors', 'sad-subscription-analytics' ),    'slug' => SadAnalytics_Admin::SETTINGS_SLUG, 'tab' => 'connectors',   'panel' => 'sadanalytics-panel-connectors' ),
					'settings-access'        => array( 'label' => __( 'Access', 'sad-subscription-analytics' ),         'slug' => SadAnalytics_Admin::SETTINGS_SLUG, 'tab' => 'access',       'panel' => 'sadanalytics-panel-access' ),
				),
			),
		);

		// Hide the Manual tab entirely when an enabled connector already imports
		// off-processor payments for this install (@since 1.2.30) — offering manual
		// entry there would double-count MRR/subscribers. While gated neither the
		// real Manual page (in the SadAnalytics Pro add-on) nor its free-core placeholder is
		// registered — register_pro_placeholders() honours the same is_available()
		// gate via the descriptor's available_cb — so a direct URL hit gets
		// WordPress's native 403 and this header never renders for it; no
		// gated-Manual sub-nav state exists.
		if ( ! SadAnalytics_Provider_Manual::is_available() ) {
			unset( $nav['data'] );
		}

		/**
		 * Filters the grouped admin nav model before it is rendered.
		 *
		 * Lets an add-on inject or remove groups/leaves -- for example, a SadAnalytics
		 * Pro seam for report pages the free core does not ship. Inert in the
		 * free core: no listener is attached here, so this filter alone never
		 * changes the rendered nav.
		 *
		 * @since 1.3.0
		 * @param array $nav {
		 *     @type string $label  Translated group tab label.
		 *     @type string $icon   Icon key into sadanalytics-header.php's $sadanalytics_nav_icons map.
		 *     @type array  $leaves Leaf id => { label, slug, tab?, panel? }, in sub-nav
		 *                          render order. 'tab' (Settings only) becomes a ?tab= query
		 *                          arg; 'panel' (Settings only) names the in-page panel it
		 *                          toggles (admin-settings.js).
		 * }
		 * @return array
		 */
		return (array) apply_filters( 'sadanalytics_report_nav_items', $nav );
	}

	/**
	 * Exact admin page hooknames captured by register_menu() via
	 * add_menu_page() / add_submenu_page(). Use this for an exact-match
	 * screen guard — never rely on substring matching against slugs, which
	 * bleeds onto foreign plugin screens that happen to contain a SadAnalytics slug.
	 *
	 * Before the 'admin_menu' hook fires (register_menu() has not yet run) the
	 * CORE aggregation is empty, but the sadanalytics_admin_page_hooknames filter still
	 * runs against it on that early call, so the return value is not
	 * unconditionally empty -- a listener can inject entries before
	 * register_menu() ever runs. is_sadanalytics_page() callers must be aware of this
	 * timing: all known call sites run on or after admin_enqueue_scripts /
	 * admin_notices / admin_footer, which are all after admin_menu.
	 *
	 * Note: the Settings page hookname is NOT in this list because
	 * add_submenu_page() for Settings returns its value but it is not stored
	 * in a property — Settings is handled via a strpos fallback on
	 * SadAnalytics_Admin::SETTINGS_SLUG in is_sadanalytics_page(). The top-level Dashboard
	 * hookname (hook_dashboard) IS included.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 Applies the sadanalytics_admin_page_hooknames filter to the core list on every read.
	 * @since 1.3.0 The core aggregation also merges $hook_pro_placeholders --
	 *              see that property's docblock. Holds the Manual Payments
	 *              placeholder when SadAnalytics Pro is absent (Milestone 3.4b), which
	 *              took over from the removed hook_manual property.
	 * @return string[]
	 */
	public function get_page_hooknames(): array {
		if ( null === $this->page_hooknames_cache ) {
			$core = array_values( array_filter( array_merge( array(
				$this->hook_dashboard,
				$this->hook_cohorts,
				$this->hook_customers,
				$this->hook_transactions,
				$this->hook_subscriptions,
				$this->hook_revenue,
				$this->hook_conversions,
				$this->hook_reactivations,
				$this->hook_recovery,
			), $this->hook_pro_placeholders ) ) );
			if ( ! empty( $core ) ) {
				$this->page_hooknames_cache = $core;   // memoize only after register_menu() ran
			} else {
				return array_values( (array) apply_filters( 'sadanalytics_admin_page_hooknames', $core ) ); // early call: don't poison the cache
			}
		}
		/**
		 * Filters the admin page hooknames counted as SadAnalytics pages. Applied on every
		 * read so an add-on registering on admin_menu is honoured after the core
		 * list is memoized. Register hooknames before the first is_sadanalytics_page() call.
		 *
		 * @since 1.3.0
		 * @param string[] $hooknames Core SadAnalytics admin page hooknames.
		 * @return string[]
		 */
		return array_values( (array) apply_filters( 'sadanalytics_admin_page_hooknames', $this->page_hooknames_cache ) );
	}

	/**
	 * Register the top-level menu, its unconditional submenus, and a
	 * locked-placeholder submenu for every unclaimed Pro feature. See the class
	 * docblock for the registration order.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 Decomposed into four private registrars; this method is now the
	 *               dispatcher. The registration ORDER is the call order here.
	 * @since 1.3.0 Added register_pro_placeholders(), called LAST so a
	 *              placeholder never shadows a real page an add-on registers on
	 *              this same admin_menu hook.
	 * @since 1.3.0 register_manual_page() removed (Milestone 3.4b): the real
	 *              Manual page moved to the SadAnalytics Pro add-on; its placeholder is
	 *              now one of register_pro_placeholders()' entries.
	 * @return void
	 */
	public function register_menu() {
		$this->register_dashboard_menu();

		$this->register_report_pages();

		$this->register_settings_page();

		$this->register_pro_placeholders();
	}

	/**
	 * Register the top-level SadAnalytics menu and its Dashboard alias submenu.
	 *
	 * Captures the top-level hookname into $hook_dashboard. The alias does
	 * NOT capture one: its slug equals the parent slug, so WordPress routes
	 * its callback through the parent's `toplevel_page_*` hook.
	 *
	 * @since 1.2.34
	 * @since 1.3.0 Passes no menu position (it passed 25, beside Comments), as the
	 *              2026-11-09 wordpress.org pre-review asked.
	 * @return void
	 */
	private function register_dashboard_menu(): void {
		// Inline SVG menu icon: a dedicated single-color variant of the SadAnalytics smiley
		// (chart-bar eyes + smile) tuned for the WP admin sidebar. The full-color
		// magenta smiley lives in admin/views/partials/brand-mark.php (page
		// header) — this is the same glyph as a flat icon.
		//
		// IMPORTANT: WordPress core (wp-admin/js/svg-painter.js) repaints every
		// `fill` attribute of an SVG menu icon to the admin color scheme's icon
		// color, so masks/knockouts and multi-tone fills are flattened. We
		// therefore draw ONE path with fill-rule="evenodd" (the way dashicons do
		// it): the eyes and smile are holes in a single filled disc, so they stay
		// transparent whatever colour the painter applies — and the icon adapts
		// to the active color scheme (grey when idle, white when current). The
		// eyes are chunky stepped blocks (short + tall bar touching) so the bar-
		// chart silhouette stays legible at the ~20px menu size.
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><path fill="#fff" fill-rule="evenodd" d="M7 50a43 43 0 1 0 86 0a43 43 0 1 0 -86 0 Z M26 34h8v10h-8 Z M34 28h8v16h-8 Z M58 28h8v16h-8 Z M66 34h8v10h-8 Z M28 55Q50 72 72 55L72 63Q50 81 28 63 Z"/></svg>';

		// No position argument: WordPress appends the item after its own menu items.
		$this->hook_dashboard = add_menu_page(
			__( 'SadAnalytics', 'sad-subscription-analytics' ),
			__( 'SadAnalytics', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_VIEW,
			SadAnalytics_Admin::PAGE_SLUG,
			array( $this, 'render_dashboard_page' ),
			'data:image/svg+xml;base64,' . base64_encode( $svg )
		);

		// Dashboard submenu alias — same slug as parent so it acts as the
		// default landing page. WP routes its callback through the parent's
		// hook (`toplevel_page_*`), so we don't capture its return.
		add_submenu_page(
			SadAnalytics_Admin::PAGE_SLUG,
			__( 'Dashboard', 'sad-subscription-analytics' ),
			__( 'Dashboard', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_VIEW,
			SadAnalytics_Admin::PAGE_SLUG,
			array( $this, 'render_dashboard_page' )
		);
	}

	/**
	 * Register the eight report submenus, in header-tab group order.
	 *
	 * Every one captures its hookname into a $hook_* property. Why capture rather
	 * than compute: see the $hook_dashboard property docblock, which owns that
	 * adjudication.
	 *
	 * @since 1.2.34
	 * @since 1.3.0 Upcoming Payments moved to the SadAnalytics Pro add-on (Milestone 4a);
	 *              its real page is registered by the add-on and its free-core
	 *              locked placeholder by register_pro_placeholders().
	 * @return void
	 */
	private function register_report_pages(): void {
		// Reordered into group order (Admin UI Redesign) so the flat WP submenu
		// reads top-to-bottom in the same order as the grouped header tabs:
		// Overview / Revenue / Customers / Retention / Data / Setup. The
		// admin-shell.js submenu-label script injects the group dividers.

		$this->hook_revenue = add_submenu_page(
			SadAnalytics_Admin::PAGE_SLUG,
			__( 'Revenue', 'sad-subscription-analytics' ),
			__( 'Revenue', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_VIEW,
			self::SLUG_REVENUE,
			array( $this, 'render_revenue_page' )
		);

		$this->hook_reactivations = add_submenu_page(
			SadAnalytics_Admin::PAGE_SLUG,
			__( 'Reactivations', 'sad-subscription-analytics' ),
			__( 'Reactivations', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_VIEW,
			self::SLUG_REACTIVATIONS,
			array( $this, 'render_reactivations_page' )
		);

		$this->hook_recovery = add_submenu_page(
			SadAnalytics_Admin::PAGE_SLUG,
			__( 'Payment Recovery', 'sad-subscription-analytics' ),
			__( 'Payment Recovery', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_VIEW,
			self::SLUG_RECOVERY,
			array( $this, 'render_recovery_page' )
		);

		$this->hook_customers = add_submenu_page(
			SadAnalytics_Admin::PAGE_SLUG,
			__( 'Customers', 'sad-subscription-analytics' ),
			__( 'Customers', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_VIEW,
			self::SLUG_CUSTOMERS,
			array( $this, 'render_customers_page' )
		);

		$this->hook_subscriptions = add_submenu_page(
			SadAnalytics_Admin::PAGE_SLUG,
			__( 'Subscriptions', 'sad-subscription-analytics' ),
			__( 'Subscriptions', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_VIEW,
			self::SLUG_SUBSCRIPTIONS,
			array( $this, 'render_subscriptions_page' )
		);

		$this->hook_transactions = add_submenu_page(
			SadAnalytics_Admin::PAGE_SLUG,
			__( 'Transactions', 'sad-subscription-analytics' ),
			__( 'Transactions', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_VIEW,
			self::SLUG_TRANSACTIONS,
			array( $this, 'render_transactions_page' )
		);

		$this->hook_conversions = add_submenu_page(
			SadAnalytics_Admin::PAGE_SLUG,
			__( 'Trial Conversions', 'sad-subscription-analytics' ),
			__( 'Trial Conversions', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_VIEW,
			self::SLUG_CONVERSIONS,
			array( $this, 'render_conversions_page' )
		);

		$this->hook_cohorts = add_submenu_page(
			SadAnalytics_Admin::PAGE_SLUG,
			__( 'Cohorts', 'sad-subscription-analytics' ),
			__( 'Cohorts', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_VIEW,
			self::SLUG_COHORTS,
			array( $this, 'render_cohorts_page' )
		);
	}

	/**
	 * Register the Settings submenu.
	 *
	 * Its hookname is deliberately not captured -- see get_page_hooknames(), which
	 * owns that adjudication. Settings is still enqueued for by this class:
	 * enqueue_assets() accepts its hook suffix so the shared shell assets load,
	 * and enqueue_email_digest_assets() runs on that screen only.
	 *
	 * ⚠ INSTANCE, NOT STATIC, DELIBERATELY. Its body touches no $this -- the
	 * Settings callback is sadanalytics()->admin, not $this -- so the "no $this means
	 * static" rule this task applied elsewhere would make it static. It is kept
	 * as an instance method so all four register_* seams are
	 * dispatched the same way from register_menu(). Stated rather than left as an
	 * unexplained exception.
	 *
	 * @since 1.2.34
	 * @return void
	 */
	private function register_settings_page(): void {
		add_submenu_page(
			SadAnalytics_Admin::PAGE_SLUG,
			__( 'Settings', 'sad-subscription-analytics' ),
			__( 'Settings', 'sad-subscription-analytics' ),
			SadAnalytics_Access::CAP_MANAGE,
			SadAnalytics_Admin::SETTINGS_SLUG,
			array( sadanalytics()->admin, 'render_settings_page' )
		);
	}

	/**
	 * The core-defined registry of Pro features, key => descriptor. A
	 * descriptor is `array( 'slug', 'label', 'placeholder_title',
	 * 'placeholder_body', 'cta_url' )`, plus an optional `available_cb`
	 * callable -- when present and it returns false, register_pro_placeholders()
	 * skips the descriptor so no placeholder shows. Ships two base entries today:
	 * `manual` (Milestone 3.4b) and `upcoming` (Milestone 4a) -- both features
	 * whose real surface moved to the SadAnalytics Pro add-on, so the free core shows a
	 * locked placeholder for each. `manual` carries an available_cb (it has a
	 * free-core "type" fallback); `upcoming` does not (pure Pro, always shown
	 * when unclaimed). Filterable so an add-on, or a test, can add more. See
	 * unclaimed_features(), which subtracts the sadanalytics_claimed_features keys from
	 * this list to decide which descriptors show a placeholder.
	 *
	 * @since 1.3.0
	 * @since 1.3.0 `manual` added as the first base entry (Milestone 3.4b).
	 * @since 1.3.0 `upcoming` added as a base entry (Milestone 4a); no available_cb.
	 * @return array<string,array{slug:string,label:string,placeholder_title:string,placeholder_body:string,cta_url:string,available_cb?:callable}>
	 */
	public static function pro_features() {
		/**
		 * Filters the core-defined registry of Pro features.
		 *
		 * The free core ships the `manual` and `upcoming` descriptors as the base
		 * list; an add-on (or a test) adds more here. Whether a listed feature
		 * then shows a locked placeholder also depends on sadanalytics_claimed_features --
		 * a feature an active add-on claims is never unclaimed regardless of what
		 * this filter lists. Value-first, 1 arg.
		 *
		 * @since 1.3.0
		 * @param array $features Feature key => descriptor. See pro_features()
		 *                        for the descriptor shape. Default: the core
		 *                        `manual` and `upcoming` descriptors.
		 * @return array
		 */
		return (array) apply_filters(
			'sadanalytics_pro_features',
			array(
				self::FEATURE_MANUAL   => array(
					'slug'              => self::SLUG_MANUAL,
					'label'             => __( 'Manual Payments', 'sad-subscription-analytics' ),
					'placeholder_title' => __( 'Manual Payments is a Pro feature', 'sad-subscription-analytics' ),
					'placeholder_body'  => __( 'Record revenue collected outside your payment provider, such as bank transfers or invoiced payments, directly in SadAnalytics. Upgrade to SadAnalytics Pro to unlock manual payments.', 'sad-subscription-analytics' ),
					'cta_url'           => sadanalytics_pro_url(),
					// Hide the placeholder exactly when the old real page was
					// hidden: when an enabled connector already imports
					// off-processor payments, so manual entry would double-count.
					// register_pro_placeholders() calls this and skips the
					// descriptor when it returns false.
					'available_cb'      => array( 'SadAnalytics_Provider_Manual', 'is_available' ),
				),
				self::FEATURE_UPCOMING => array(
					'slug'              => self::SLUG_UPCOMING,
					'label'             => __( 'Upcoming Payments', 'sad-subscription-analytics' ),
					'placeholder_title' => __( 'Upcoming Payments is a Pro feature', 'sad-subscription-analytics' ),
					'placeholder_body'  => __( 'See every renewal due in a forward window as a sortable, filterable chase list, with expected cash and auto vs manual collection. Upgrade to SadAnalytics Pro to unlock the Upcoming Payments report.', 'sad-subscription-analytics' ),
					'cta_url'           => sadanalytics_pro_url(),
					// No available_cb: Upcoming Payments is a pure-Pro report with
					// no free-core "type" fallback (unlike `manual`), so its
					// placeholder shows whenever the feature is unclaimed -- i.e.
					// whenever the SadAnalytics Pro add-on is absent.
				),
			)
		);
	}

	/**
	 * pro_features() minus the feature keys an active add-on already
	 * provides -- the descriptors that should show a locked placeholder
	 * because no add-on claims them. Absolute set subtraction on the KEY: a
	 * feature present in both lists is claimed, never unclaimed, regardless
	 * of order or duplicates in either list.
	 *
	 * @since 1.3.0
	 * @return array<string,array> Same descriptor shape as pro_features().
	 */
	public static function unclaimed_features() {
		return array_diff_key( self::pro_features(), array_flip( self::claimed_features() ) );
	}

	/**
	 * Whether an active add-on claims a Pro feature -- names its key on
	 * sadanalytics_claimed_features -- so the free core treats the feature as supplied.
	 * Only a claim counts: a key a sadanalytics_pro_features listener has dropped from
	 * pro_features() shows no placeholder, but nothing supplies it either, so it
	 * does not read as claimed.
	 *
	 * @since 1.3.0
	 * @since 1.3.0 True only for a claimed key; a key dropped from
	 *              pro_features() no longer reads as claimed.
	 * @param string $feature A feature key (the FEATURE_* constants; export and
	 *                        access are claim-only, not pro_features() keys).
	 * @return bool
	 */
	public static function is_feature_claimed( $feature ) {
		return in_array( $feature, self::claimed_features(), true );
	}

	/**
	 * The Pro feature keys active add-ons claim, from the sadanalytics_claimed_features
	 * filter. The one place that filter is applied.
	 *
	 * @since 1.3.0
	 * @return string[]
	 */
	private static function claimed_features() {
		/**
		 * Filters the Pro feature keys an active add-on already provides.
		 *
		 * Value-first, 1 arg. Empty with no add-on active. SadAnalytics Pro attaches a
		 * named-callback listener naming the feature keys it actively
		 * provides (e.g. 'manual'), so an installed-but-inactive, or a
		 * not-yet-updated, Pro copy claims nothing and the free core still
		 * shows a locked placeholder rather than silently rendering no page
		 * at all.
		 *
		 * @since 1.3.0
		 * @param string[] $claimed Feature keys an active add-on claims. Default `array()`.
		 * @return string[]
		 */
		return (array) apply_filters( 'sadanalytics_claimed_features', array() );
	}

	/**
	 * Register a placeholder submenu page for every Pro feature that is
	 * DEFINED (pro_features()) but not CLAIMED by an active add-on
	 * (unclaimed_features()). Called LAST from register_menu() so a
	 * placeholder can never be registered ahead of, or shadow, a real page an
	 * add-on itself registers on the same admin_menu hook.
	 *
	 * Captures each hookname into $hook_pro_placeholders, keyed by feature, so
	 * get_page_hooknames() counts it -- see that property's docblock.
	 *
	 * The `manual` feature is the first base entry (Milestone 3.4b): with the
	 * SadAnalytics Pro add-on absent it is unclaimed, so this registers a locked
	 * placeholder at the Manual Payments slug; with the add-on active the
	 * add-on claims `manual` (sadanalytics_claimed_features) and registers the real page
	 * itself, so no placeholder registers here.
	 *
	 * A descriptor may carry an optional `available_cb`; when it returns false
	 * the placeholder is skipped (see the loop body), so `manual`'s placeholder
	 * is hidden exactly when the old real Manual page was -- when an enabled
	 * connector already imports off-processor payments.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	private function register_pro_placeholders(): void {
		foreach ( self::unclaimed_features() as $feature => $descriptor ) {
			// A descriptor may carry an optional `available_cb`: when present
			// and it returns false the feature is unavailable on this install
			// (e.g. `manual` when an enabled connector already imports
			// off-processor payments), so no placeholder registers -- matching
			// exactly when the old real page was hidden. A descriptor with no
			// available_cb is always available.
			if ( isset( $descriptor['available_cb'] )
				&& is_callable( $descriptor['available_cb'] )
				&& ! call_user_func( $descriptor['available_cb'] )
			) {
				continue;
			}
			$this->hook_pro_placeholders[ $feature ] = add_submenu_page(
				SadAnalytics_Admin::PAGE_SLUG,
				$descriptor['label'],
				$descriptor['label'],
				SadAnalytics_Access::CAP_MANAGE,
				$descriptor['slug'],
				array( $this, 'render_pro_placeholder' )
			);
		}
	}

	/**
	 * Enqueue shell assets on SadAnalytics admin pages only.
	 *
	 * Hook-suffix-scoped per phase13.html §"Chart.js enqueue scope":
	 *  - Tokens + shell + components CSS/JS: ALL SadAnalytics pages
	 *  - Chart.js: ONLY Dashboard + Cohorts (M4/M5 consume)
	 *  - Page-specific CSS/JS: scoped to the page that owns it.
	 *
	 * We compare $hook_suffix to the hooknames captured during register_menu()
	 * rather than to a hard-coded `{slug}_page_*` pattern, because WordPress
	 * builds submenu hooknames from sanitize_title( $parent_menu_title ),
	 * not the parent slug. See the $hook_dashboard property docblock.
	 *
	 * @since 1.0.0
	 * @since 1.2.34 Body extracted to one private method per screen (phase-5
	 *               Task 53). Each block moved WHOLE -- comment, condition and
	 *               body -- so every gate stays beside the argument for it.
	 *               Proved by inlining all ten bodies back at their call sites:
	 *               identical CODE-ONLY TOKEN STREAMS (comments and whitespace
	 *               dropped; 1269 tokens each side) and identical CODE LINES
	 *               (289 each side, zero differences). Including comments the
	 *               line comparison differs by 16 lines -- 6 removed, 10 added,
	 *               net +4 -- across the four moved comments this task corrected
	 *               because the move made them false.
	 *               Indentation is proved separately, against the pre-extraction
	 *               file as oracle: 1277 aligned lines, zero leading-whitespace
	 *               differences. It needs a proof of its own because the
	 *               body-identity instrument LTRIMS before comparing, so it is
	 *               blind to depth BY CONSTRUCTION and passes over a de-indented
	 *               body. Two earlier drafts of the depth check failed the same
	 *               way: a sampler and a floor each looked at a subset and each
	 *               missed the same lines. When the correct transformation is the
	 *               IDENTITY, only the unmodified original is a sound oracle and
	 *               only a whole-file, line-for-line comparison is a sound check.
	 *               (The task-53 enumeration recording this is archived; cited by
	 *               name, not by path, because archiving moves and renames it.)
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		// Report screens (Stage 1.5.1). Passed to enqueue_customer_drawer_assets()
		// and enqueue_report_assets() so a new report page can never load its
		// assets without also passing the shell-asset gate below --
		// get_page_hooknames() aggregates these same $hook_* properties, so any
		// hook in $report_hooks is in the gate set by construction.
		$report_hooks = array_filter( array(
			$this->hook_subscriptions,
			$this->hook_revenue,
			$this->hook_customers,
			$this->hook_transactions,
			$this->hook_conversions,
			$this->hook_reactivations,
			$this->hook_recovery,
		) );
		/**
		 * Filters the admin page hooknames that count as REPORT screens for the
		 * shared report-framework asset enqueue (report styles, range picker,
		 * report runtime, and the customer drawer). Parallel to
		 * sadanalytics_admin_page_hooknames -- which gates the shared SHELL assets -- but
		 * narrower: only report pages, so Chart.js and non-report assets never
		 * leak onto them. An add-on that registers a real report page (e.g. SadAnalytics
		 * Pro's Upcoming Payments, whose report + page moved out of the free core
		 * at Milestone 4a) adds its captured hookname here so the report runtime
		 * loads on it exactly as it did when the page lived in core. Value-first.
		 *
		 * @since 1.3.0
		 * @param string[] $report_hooks Core report-screen hooknames.
		 * @return string[]
		 */
		$report_hooks = array_values( (array) apply_filters( 'sadanalytics_report_page_hooknames', $report_hooks ) );
		// The shared-asset gate MUST stay in lockstep with SadAnalytics_Admin::is_sadanalytics_page():
		// SadAnalytics_Admin::enqueue_assets() loads admin-common.css on every is_sadanalytics_page()
		// screen, and admin-common declares 'sadanalytics-admin-tokens' (registered only by
		// enqueue_shell_assets() below) as a HARD dep -- so a screen this method
		// skipped while is_sadanalytics_page() accepted it would lose admin-common to a
		// missing dep. get_page_hooknames() IS is_sadanalytics_page()'s hookname set: core
		// pages, Pro-feature placeholders ($hook_pro_placeholders, e.g. the Manual
		// Payments placeholder when SadAnalytics Pro is absent), and any add-on page injected
		// via the sadanalytics_admin_page_hooknames filter (e.g. SadAnalytics Pro's real Manual page).
		// Settings is not captured there, so it keeps its own SETTINGS_SLUG fallback.
		if ( ! in_array( $hook_suffix, $this->get_page_hooknames(), true )
			&& false === strpos( (string) $hook_suffix, SadAnalytics_Admin::SETTINGS_SLUG )
		) {
			return;
		}

		$this->enqueue_shell_assets();
		$this->register_onboarding_assets();
		$this->enqueue_email_digest_assets( $hook_suffix );
		$this->localize_shell_payload();
		$this->enqueue_chart_library( $hook_suffix );
		$this->enqueue_dashboard_assets( $hook_suffix );
		$this->enqueue_cohorts_assets( $hook_suffix );
		$this->enqueue_customer_drawer_assets( $hook_suffix, $report_hooks );
		$this->enqueue_report_assets( $hook_suffix, $report_hooks );
	}

	/**
	 * Tokens, shell and components CSS/JS: the assets every SadAnalytics screen shares.
	 *
	 * Extracted verbatim from enqueue_assets() at phase-5 Task 53. See that
	 * method's docblock for how the extraction was proved; this block is not
	 * repeated on all ten.
	 *
	 * @since 1.2.34
	 * @return void
	 */
	private function enqueue_shell_assets() {
		wp_enqueue_style(
			'sadanalytics-admin-tokens',
			SADANALYTICS_PLUGIN_URL . 'assets/css/admin-tokens.css',
			array(),
			sadanalytics_asset_version( 'assets/css/admin-tokens.css' )
		);

		wp_enqueue_style(
			'sadanalytics-admin-shell',
			SADANALYTICS_PLUGIN_URL . 'assets/css/admin-shell.css',
			array( 'sadanalytics-admin-tokens' ),
			sadanalytics_asset_version( 'assets/css/admin-shell.css' )
		);

		wp_enqueue_script(
			'sadanalytics-admin-shell',
			SADANALYTICS_PLUGIN_URL . 'assets/js/admin-shell.js',
			array( 'jquery' ),
			sadanalytics_asset_version( 'assets/js/admin-shell.js' ),
			true
		);

		// Phase 13 M3 — interactive components (HelpIcon popover, date picker,
		// drawer, section fold). Notice dismiss handled by shell.js.
		wp_enqueue_style(
			'sadanalytics-admin-components',
			SADANALYTICS_PLUGIN_URL . 'assets/css/admin-components.css',
			array( 'sadanalytics-admin-shell' ),
			sadanalytics_asset_version( 'assets/css/admin-components.css' )
		);

		wp_enqueue_script(
			'sadanalytics-admin-components',
			SADANALYTICS_PLUGIN_URL . 'assets/js/admin-components.js',
			array( 'sadanalytics-admin-shell' ),
			sadanalytics_asset_version( 'assets/js/admin-components.js' ),
			true
		);
	}

	/**
	 * Register (never enqueue) the onboarding wizard assets, so SadAnalytics_Onboarding_Wizard::maybe_enqueue() can pull them in by handle when the modal is actually needed.
	 *
	 * Extracted verbatim from enqueue_assets() at phase-5 Task 53. See that
	 * method's docblock for how the extraction was proved; this block is not
	 * repeated on all ten.
	 *
	 * @since 1.2.34
	 * @return void
	 */
	private function register_onboarding_assets() {
		// Phase 17 — Onboarding wizard assets.
		// Registered here (not enqueued) so SadAnalytics_Onboarding_Wizard::maybe_enqueue()
		// can enqueue by handle name only when the modal is actually needed.
		wp_register_style(
			'sadanalytics-admin-onboarding',
			SADANALYTICS_PLUGIN_URL . 'assets/css/admin-onboarding.css',
			array( 'sadanalytics-admin-components' ),
			sadanalytics_asset_version( 'assets/css/admin-onboarding.css' )
		);
		wp_register_script(
			'sadanalytics-admin-onboarding',
			SADANALYTICS_PLUGIN_URL . 'assets/js/admin-onboarding.js',
			array( 'sadanalytics-admin-shell' ),
			sadanalytics_asset_version( 'assets/js/admin-onboarding.js' ),
			true
		);
	}

	/**
	 * The Email Digest tab assets, on the Settings screen only.
	 *
	 * Extracted verbatim from enqueue_assets() at phase-5 Task 53. See that
	 * method's docblock for how the extraction was proved; this block is not
	 * repeated on all ten.
	 *
	 * @since 1.2.34
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	private function enqueue_email_digest_assets( $hook_suffix ) {
		// Phase 18 — Email Digest tab: enqueue on the Settings page only.
		if ( false !== strpos( (string) $hook_suffix, SadAnalytics_Admin::SETTINGS_SLUG ) ) {
			wp_enqueue_style(
				'sadanalytics-admin-email-digest',
				SADANALYTICS_PLUGIN_URL . 'assets/css/admin-email-digest.css',
				array( 'sadanalytics-admin-components' ),
				sadanalytics_asset_version( 'assets/css/admin-email-digest.css' )
			);
			wp_enqueue_script(
				'sadanalytics-admin-email-digest',
				SADANALYTICS_PLUGIN_URL . 'assets/js/admin-email-digest.js',
				array( 'sadanalytics-admin-shell' ),
				sadanalytics_asset_version( 'assets/js/admin-email-digest.js' ),
				true
			);
		}
	}

	/**
	 * The sadanalyticsSettings payload, hosted on the shell handle for every SadAnalytics screen, plus its i18n / page-slug / AJAX-action extension.
	 *
	 * Extracted verbatim from enqueue_assets() at phase-5 Task 53. See that
	 * method's docblock for how the extraction was proved; this block is not
	 * repeated on all ten.
	 *
	 * @since 1.2.34
	 * @return void
	 */
	private function localize_shell_payload() {
		// The sadanalyticsSettings payload (ajaxUrl, nonce, providers, activeJobId,
		// lastSyncData, i18n) is built by SadAnalytics_Admin and relocated here so
		// the shell handle hosts it for ALL SadAnalytics admin pages (not just
		// Settings).
		if ( method_exists( sadanalytics()->admin, 'build_sadanalytics_settings_payload' ) ) {
			wp_localize_script(
				'sadanalytics-admin-shell',
				'sadanalyticsSettings',
				sadanalytics()->admin->build_sadanalytics_settings_payload()
			);
		}

		// Extend sadanalyticsSettings with i18n strings, page-slug map, and AJAX action names.
		wp_add_inline_script(
			'sadanalytics-admin-shell',
			'window.sadanalyticsSettings = window.sadanalyticsSettings || {};' .
			'window.sadanalyticsSettings.i18n = window.sadanalyticsSettings.i18n || {};' .
			'window.sadanalyticsSettings.i18n.digest = ' . wp_json_encode( array(
				'sending'        => __( 'Sending…', 'sad-subscription-analytics' ),
				'sent'           => __( 'Test email sent successfully.', 'sad-subscription-analytics' ),
				'sendFailed'     => __( 'Could not send test email.', 'sad-subscription-analytics' ),
				'requestFailed'  => __( 'Request failed. Check your connection.', 'sad-subscription-analytics' ),
				'generating'     => __( 'Generating…', 'sad-subscription-analytics' ),
				'sendBtnDefault' => __( 'Send test email now', 'sad-subscription-analytics' ),
				'previewFailed'  => __( 'Could not load preview.', 'sad-subscription-analytics' ),
			) ) . ';' .
			'window.sadanalyticsSettings.pageSlugMap = ' . wp_json_encode( array(
				SadAnalytics_Admin::PAGE_SLUG              => 'dashboard',
				self::SLUG_COHORTS                => 'cohorts',
				self::SLUG_CUSTOMERS              => 'customers',
				self::SLUG_SUBSCRIPTIONS          => 'subscriptions',
				self::SLUG_UPCOMING               => 'upcoming',
				self::SLUG_TRANSACTIONS           => 'transactions',
				self::SLUG_CONVERSIONS            => 'conversions',
				self::SLUG_REACTIVATIONS          => 'reactivations',
				self::SLUG_RECOVERY               => 'recovery',
				self::SLUG_REVENUE                => 'revenue',
				self::SLUG_MANUAL                 => 'manual',
				SadAnalytics_Admin::SETTINGS_SLUG          => 'settings',
			) ) . ';' .
			'window.sadanalyticsSettings.ajaxActions = ' . wp_json_encode( array(
				'sendTestDigest' => SadAnalytics_Ajax_Handler::ACTION_SEND_TEST_DIGEST,
				'previewDigest'  => SadAnalytics_Ajax_Handler::ACTION_PREVIEW_DIGEST,
			) ) . ';',
			'after'
		);
	}

	/**
	 * Chart.js, scoped to the two screens that consume it.
	 *
	 * Extracted verbatim from enqueue_assets() at phase-5 Task 53. See that
	 * method's docblock for how the extraction was proved; this block is not
	 * repeated on all ten.
	 *
	 * @since 1.2.34
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	private function enqueue_chart_library( $hook_suffix ) {
		// Chart.js scoped to Dashboard + Cohorts only (consumers ship in M4/M5).
		if ( in_array( $hook_suffix, array( $this->hook_dashboard, $this->hook_cohorts ), true ) ) {
			// Prefixed handle: an unprefixed 'chartjs' registered first by another
			// plugin would make WordPress load that plugin's copy instead of ours.
			wp_enqueue_script(
				self::CHARTJS_HANDLE,
				SADANALYTICS_PLUGIN_URL . 'vendor/chartjs/chart.umd.min.js',
				array(),
				// mtime, not the library version: the hardcoded '4.4.4' had to be
				// hand-edited in lockstep with the bundled file, so upgrading the
				// vendored copy alone served a stale cached Chart.js.
				sadanalytics_asset_version( 'vendor/chartjs/chart.umd.min.js' ),
				true
			);
		}
	}

	/**
	 * Dashboard-specific CSS and JS.
	 *
	 * Extracted verbatim from enqueue_assets() at phase-5 Task 53. See that
	 * method's docblock for how the extraction was proved; this block is not
	 * repeated on all ten.
	 *
	 * @since 1.2.34
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	private function enqueue_dashboard_assets( $hook_suffix ) {
		// Phase 13 M4 — Dashboard-specific CSS + JS. Scoped to the Dashboard
		// screen only (Cohorts has its own method).
		if ( $hook_suffix === $this->hook_dashboard ) {
			wp_enqueue_style(
				self::DASHBOARD_HANDLE,
				SADANALYTICS_PLUGIN_URL . 'assets/css/admin-dashboard.css',
				array( 'sadanalytics-admin-components' ),
				sadanalytics_asset_version( 'assets/css/admin-dashboard.css' )
			);
			// Stage 1.5.1 — the three-tier dashboard's shared + forward period
			// controls reuse the shared range-picker module.
			wp_enqueue_script(
				'sadanalytics-range-picker',
				SADANALYTICS_PLUGIN_URL . 'assets/js/sadanalytics-range-picker.js',
				array( 'sadanalytics-admin-shell' ),
				sadanalytics_asset_version( 'assets/js/sadanalytics-range-picker.js' ),
				true
			);
			wp_enqueue_script(
				self::DASHBOARD_HANDLE,
				SADANALYTICS_PLUGIN_URL . 'assets/js/admin-dashboard.js',
				array( 'sadanalytics-admin-shell', 'sadanalytics-admin-components', 'sadanalytics-range-picker', self::CHARTJS_HANDLE ),
				sadanalytics_asset_version( 'assets/js/admin-dashboard.js' ),
				true
			);
		}
	}

	/**
	 * Cohorts-specific CSS and JS, plus its locale-derived month labels.
	 *
	 * Extracted verbatim from enqueue_assets() at phase-5 Task 53. See that
	 * method's docblock for how the extraction was proved; this block is not
	 * repeated on all ten.
	 *
	 * @since 1.2.34
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	private function enqueue_cohorts_assets( $hook_suffix ) {
		// Phase 13 M5 — Cohorts-specific CSS + JS. Scoped to the Cohorts screen.
		if ( $hook_suffix === $this->hook_cohorts ) {
			wp_enqueue_style(
				'sadanalytics-admin-cohorts',
				SADANALYTICS_PLUGIN_URL . 'assets/css/admin-cohorts.css',
				array( 'sadanalytics-admin-components' ),
				sadanalytics_asset_version( 'assets/css/admin-cohorts.css' )
			);
			wp_enqueue_script(
				'sadanalytics-admin-cohorts',
				SADANALYTICS_PLUGIN_URL . 'assets/js/admin-cohorts.js',
				array( 'sadanalytics-admin-shell', 'sadanalytics-admin-components', self::CHARTJS_HANDLE ),
				sadanalytics_asset_version( 'assets/js/admin-cohorts.js' ),
				true
			);
			// Phase 3b (Task 19) — month abbreviations localized the same way
			// WordPress core does (WP_Locale), not a hardcoded English array,
			// so the heatmap + mini-chart labels follow the site locale.
			global $wp_locale;
			$cohort_month_names = array();
			for ( $sadanalytics_month_num = 1; $sadanalytics_month_num <= 12; $sadanalytics_month_num++ ) {
				$sadanalytics_month_key  = str_pad( (string) $sadanalytics_month_num, 2, '0', STR_PAD_LEFT );
				$sadanalytics_month_full = isset( $wp_locale->month[ $sadanalytics_month_key ] ) ? $wp_locale->month[ $sadanalytics_month_key ] : '';
				$cohort_month_names[] = isset( $wp_locale->month_abbrev[ $sadanalytics_month_full ] )
					? $wp_locale->month_abbrev[ $sadanalytics_month_full ]
					: $sadanalytics_month_full;
			}

			wp_localize_script(
				'sadanalytics-admin-cohorts',
				'sadanalyticsCohorts',
				array(
					'i18n' => array(
						'noCohortData'                     => __( 'No cohort data yet. Run a sync first.', 'sad-subscription-analytics' ),
						'noCohortDataShort'                => __( 'No cohort data yet.', 'sad-subscription-analytics' ),
						'cohortAfterMonth'                 => __( 'Cohort data appears after at least one full month of sync history.', 'sad-subscription-analytics' ),
						'mostRetainedLabel'                => __( 'Most-retained cohort', 'sad-subscription-analytics' ),
						'leastRetainedLabel'               => __( 'Least-retained cohort', 'sad-subscription-analytics' ),
						// Not passed through PHP sprintf() -- JS substitutes these
						// placeholders with a plain String.replace(), so this
						// string uses a literal "%" rather than sprintf's "%%".
						/* translators: %1$s: month-3 retention percent, %2$s: finished "N new member(s) started." sentence. */
						'cohortCalloutSummary'             => __( '%1$s% still active at month 3 · %2$s', 'sad-subscription-analytics' ),
						'providerFallback'                 => __( 'Provider', 'sad-subscription-analytics' ),
						/* translators: %s: the active payment provider's display name. */
						'providerCancellationReasonLabel'  => __( '%s cancellation reason', 'sad-subscription-analytics' ),
						'monthNames'                       => $cohort_month_names,
					),
				)
			);
		}
	}

	/**
	 * The customer drawer, on the report screens.
	 *
	 * Extracted verbatim from enqueue_assets() at phase-5 Task 53. See that
	 * method's docblock for how the extraction was proved; this block is not
	 * repeated on all ten.
	 *
	 * @since 1.2.34
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @param array  $report_hooks Report-screen hooknames, from enqueue_assets().
	 * @return void
	 */
	private function enqueue_customer_drawer_assets( $hook_suffix, array $report_hooks ) {
		// Customer drawer (Stage 1.5.1; broadened 1.2.30). A customer cell opens the
		// drawer scoped to that row's customer; the delegated click handler lives in
		// sadanalytics-customer-drawer.js so it survives the report runtime's AJAX row swaps.
		// Gated on the SAME $report_hooks list enqueue_report_assets() uses
		// (single source — a report page can never get the drawer JS without also
		// getting the report runtime, and vice versa), rather than a second
		// hand-maintained hook list: most report classes now default
		// uses_customer_drawer() to true (only Revenue opts out), so a second,
		// narrower list here would just be the next place for that gate to drift
		// out of sync with SadAnalytics_Report::uses_customer_drawer(), as it already had
		// (Conversions + Reactivations rendered the drawer shell + trigger buttons
		// with no JS enqueued to handle the click). Enqueueing the drawer script on
		// Revenue too is harmless: Revenue's rows carry no customer cell, so no
		// trigger button ever renders there for the delegated handler to bind to.
		if ( in_array( $hook_suffix, $report_hooks, true ) ) {
			wp_enqueue_script(
				'sadanalytics-customer-drawer',
				SADANALYTICS_PLUGIN_URL . 'assets/js/sadanalytics-customer-drawer.js',
				array( 'sadanalytics-admin-shell', 'sadanalytics-admin-components', 'wp-util' ),
				sadanalytics_asset_version( 'assets/js/sadanalytics-customer-drawer.js' ),
				true
			);
			// Phase 15: pass source constants to the drawer template so the
			// Confirm / Mark-as-one-time conditional works without raw string literals.
			wp_localize_script(
				'sadanalytics-customer-drawer',
				'sadanalyticsSubscriptionSource',
				array(
					'DETECTED' => SadAnalytics_Subscription_Source::DETECTED,
					'NATIVE'   => SadAnalytics_Subscription_Source::NATIVE,
				)
			);
			// Translatable UI strings for the drawer JS. A distinct object name
			// (NOT sadanalyticsDrawer, which admin-components.js owns as the open/close
			// controller) so the localize cannot clobber that controller.
			wp_localize_script(
				'sadanalytics-customer-drawer',
				'sadanalyticsCustomerDrawer',
				array(
					// Admin-managed referral-source list (SadAnalytics_Referral_Source::get_list() —
					// never a raw get_option() read; see that class's docblock) + whether
					// the current user may assign one (manage-tier only; the drawer
					// template renders the <select> only when this is true, a read-only
					// value row otherwise).
					'referralSources' => SadAnalytics_Referral_Source::get_list(),
					'canManage'       => SadAnalytics_Access::current_user_can_manage(),
					'i18n' => array(
						'retry'               => __( 'Retry', 'sad-subscription-analytics' ),
						'loading'             => __( 'Loading…', 'sad-subscription-analytics' ),
						'loadFailed'          => __( 'Could not load customer details.', 'sad-subscription-analytics' ),
						'templateUnavailable' => __( 'Drawer template unavailable.', 'sad-subscription-analytics' ),
						'networkErrorLoad'    => __( 'Network error loading customer details.', 'sad-subscription-analytics' ),
						'genericError'        => __( 'An error occurred.', 'sad-subscription-analytics' ),
						'networkRetry'        => __( 'Network error. Please try again.', 'sad-subscription-analytics' ),
						'confirmed'           => __( 'Subscription confirmed.', 'sad-subscription-analytics' ),
						'markedOneTime'       => __( 'Marked as one-time. Re-sync will not recreate this pattern.', 'sad-subscription-analytics' ),
						// Referral write-back feedback only. The drawer template's own
						// static labels and insight copy (referral label, "(none)",
						// tenure / reactivation / signal strings) are PHP-rendered
						// directly in drawer-body.php — no JS i18n round-trip.
						'referralSaved'       => __( 'Referral source saved.', 'sad-subscription-analytics' ),
						'referralFailed'      => __( 'Could not save.', 'sad-subscription-analytics' ),
					),
				)
			);
		}
	}

	/**
	 * The shared reporting surface: range picker, report runtime and report styles.
	 *
	 * Extracted verbatim from enqueue_assets() at phase-5 Task 53. See that
	 * method's docblock for how the extraction was proved; this block is not
	 * repeated on all ten.
	 *
	 * @since 1.2.34
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @param array  $report_hooks Report-screen hooknames, from enqueue_assets().
	 * @return void
	 */
	private function enqueue_report_assets( $hook_suffix, array $report_hooks ) {
		// Stage 1.5.1 — shared reporting surface (range picker + report runtime +
		// report styles). Scoped to the report screens via the $report_hooks list
		// enqueue_assets() builds and passes in (single source with the asset gate
		// and with the customer drawer).
		if ( in_array( $hook_suffix, $report_hooks, true ) ) {
			wp_enqueue_style(
				'sadanalytics-admin-reports',
				SADANALYTICS_PLUGIN_URL . 'assets/css/admin-reports.css',
				array( 'sadanalytics-admin-components' ),
				sadanalytics_asset_version( 'assets/css/admin-reports.css' )
			);
			wp_enqueue_script(
				'sadanalytics-range-picker',
				SADANALYTICS_PLUGIN_URL . 'assets/js/sadanalytics-range-picker.js',
				array( 'sadanalytics-admin-shell' ),
				sadanalytics_asset_version( 'assets/js/sadanalytics-range-picker.js' ),
				true
			);
			wp_enqueue_script(
				'sadanalytics-report-page',
				SADANALYTICS_PLUGIN_URL . 'assets/js/sadanalytics-report-page.js',
				array( 'sadanalytics-admin-shell', 'sadanalytics-range-picker' ),
				sadanalytics_asset_version( 'assets/js/sadanalytics-report-page.js' ),
				true
			);
			wp_localize_script(
				'sadanalytics-report-page',
				'sadanalyticsReport',
				array(
					'pageSize' => SadAnalytics_Report::PAGE_SIZE,
					'i18n'     => array(
						/* translators: %s: number of rows */
						'viewAll'     => __( 'View all %s in this period', 'sad-subscription-analytics' ),
						'collapseAll' => __( 'Collapse all', 'sad-subscription-analytics' ),
						'expandAll'   => __( 'Expand all', 'sad-subscription-analytics' ),
						'loadFailed'  => __( 'Could not load these rows. Collapse and re-open to retry.', 'sad-subscription-analytics' ),
					),
				)
			);
		}
	}

	/**
	 * Include a page template inside an error guard (Stage 2.3). A Throwable in
	 * any page render is captured and a safe fallback notice is shown instead of
	 * a white screen / half-rendered page.
	 *
	 * @since 1.1.0
	 * @param string $relative Template path relative to the plugin dir.
	 * @return void
	 */
	private function render_template( string $relative ): void {
		try {
			include SADANALYTICS_PLUGIN_DIR . $relative;
		} catch ( \Throwable $e ) {
			self::render_page_fallback( $e, $relative, __( 'This page could not be displayed because of an error. The error has been logged. Please check Settings, then Diagnostics.', 'sad-subscription-analytics' ) );
		}
	}

	/**
	 * Shared error-guard fallback for admin page renders (Stage 2.3). Captures the
	 * Throwable via SadAnalytics_Error_Handler and echoes a safe admin notice in place of a
	 * white screen / half-rendered page.
	 *
	 * @since 1.1.0
	 * @param \Throwable $e        The caught throwable.
	 * @param string     $template Template path relative to the plugin dir.
	 * @param string     $message  User-facing notice message (already translated).
	 * @return void
	 */
	public static function render_page_fallback( \Throwable $e, string $template, string $message ): void {
		if ( class_exists( 'SadAnalytics_Error_Handler' ) ) {
			SadAnalytics_Error_Handler::capture( $e, array( 'context' => 'admin_page', 'template' => $template ) );
		}
		echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Render the Dashboard page. Phase 13 M2: placeholder. M4: full template.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_dashboard_page() {
		$this->render_template( 'admin/views/dashboard-page.php' );
	}

	/**
	 * Render the Cohorts page. Phase 13 M2: placeholder. M5: full template.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_cohorts_page() {
		$this->render_template( 'admin/views/cohorts-page.php' );
	}

	/**
	 * Render the Customers page (Phase 14).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_customers_page() {
		$this->render_template( 'admin/views/customers-page.php' );
	}

	/**
	 * Render the Transactions page (Phase 14).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_transactions_page() {
		$this->render_template( 'admin/views/transactions-page.php' );
	}

	/**
	 * Render the Conversions report page.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function render_conversions_page() {
		$this->render_template( 'admin/views/conversions-page.php' );
	}

	/**
	 * Render the Reactivations report page.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function render_reactivations_page() {
		$this->render_template( 'admin/views/reactivations-page.php' );
	}

	/**
	 * Render the Payment Recovery report page.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function render_recovery_page() {
		$this->render_template( 'admin/views/recovery-page.php' );
	}

	/**
	 * Render the Subscriptions report page (Stage 1.5.1).
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function render_subscriptions_page() {
		$this->render_template( 'admin/views/subscriptions-page.php' );
	}

	/**
	 * Render the Revenue / MRR movement report page (Stage 1.5.1).
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function render_revenue_page() {
		$this->render_template( 'admin/views/revenue-page.php' );
	}

	/**
	 * Render the locked-feature placeholder for the current Pro-placeholder
	 * page. One callback serves every placeholder page
	 * register_pro_placeholders() registers, so it dispatches on the
	 * requested page slug ($_GET['page'], the same query var WordPress
	 * itself resolved this request against) to the matching
	 * unclaimed_features() descriptor, then includes
	 * admin/views/shared/pro-placeholder.php with it in scope.
	 *
	 * Only ever invoked for a slug register_pro_placeholders() registered
	 * THIS request -- one still present in unclaimed_features(). A request
	 * for any other slug renders nothing rather than guessing which
	 * descriptor was meant.
	 *
	 * Every descriptor field but `slug` is read with an `isset()` guard,
	 * defaulting to '' -- a malformed `sadanalytics_pro_features` entry missing
	 * `placeholder_title` / `placeholder_body` / `cta_url` renders blank
	 * fields instead of a PHP warning. FAILS CLOSED, never open: a missing
	 * field cannot forge a match or skip the slug check above.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	public function render_pro_placeholder() {
		$requested_slug = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page-identity dispatch, not a state change.

		$descriptor = null;
		$feature    = '';
		foreach ( self::unclaimed_features() as $key => $candidate ) {
			if ( isset( $candidate['slug'] ) && $candidate['slug'] === $requested_slug ) {
				$descriptor = $candidate;
				$feature    = (string) $key;
				break;
			}
		}
		if ( null === $descriptor ) {
			return;
		}

		// The feature key doubles as its nav leaf id ('manual', 'upcoming'), so
		// the SadAnalytics header marks the feature's own tab and sub-tab active (1.3.0).
		$sadanalytics_active_tab     = $feature;
		$sadanalytics_pp_title   = isset( $descriptor['placeholder_title'] ) ? $descriptor['placeholder_title'] : '';
		$sadanalytics_pp_body    = isset( $descriptor['placeholder_body'] ) ? $descriptor['placeholder_body'] : '';
		$sadanalytics_pp_cta_url = isset( $descriptor['cta_url'] ) ? $descriptor['cta_url'] : '';
		include SADANALYTICS_PLUGIN_DIR . 'admin/views/shared/pro-placeholder.php';
	}

	/**
	 * Memoized plan-name dropdown options for the Customers filter bar.
	 *
	 * Counts toward the Customers PHP render budget as q5 (cached static).
	 * Subsequent calls within the same request reuse the cached array.
	 *
	 * @since 1.0.0
	 * @return array<string,string> plan_name => plan_name (display = value).
	 */
	public static function plan_options() {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}
		global $wpdb;
		$subs_tbl = SadAnalytics_DB_Helper::table( 'subscriptions' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			"SELECT DISTINCT plan_name FROM {$subs_tbl} WHERE plan_name <> '' ORDER BY plan_name ASC LIMIT 200"
		);
		$cached = array();
		foreach ( (array) $rows as $name ) {
			$cached[ (string) $name ] = (string) $name;
		}
		return $cached;
	}

	/**
	 * Memoized currency dropdown options for the Transactions report filter chip.
	 * Distinct ISO codes present in the payments table. The chip only renders when
	 * more than one currency is present (single-currency installs hide it).
	 *
	 * @since 1.1.0
	 * @return array<string,string> ISO 4217 code => code (display = value).
	 */
	public static function currency_options() {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}
		global $wpdb;
		$payments_tbl = SadAnalytics_DB_Helper::table( 'payments' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			"SELECT DISTINCT currency FROM {$payments_tbl} WHERE currency <> '' ORDER BY currency ASC LIMIT 50"
		);
		$cached = array();
		foreach ( (array) $rows as $code ) {
			$up            = strtoupper( (string) $code );
			$cached[ $up ] = $up;
		}
		return $cached;
	}

	/**
	 * Memoized payment-method dropdown options for the Transactions report filter
	 * chip + group-by visibility. Distinct non-empty payment_method values present
	 * in the payments table. Its existence (method_exists) also acts as the marker
	 * that the additive payment_method column has shipped (M9), gating the chip +
	 * the payment-method group dimension so neither references a missing column.
	 *
	 * @since 1.1.0
	 * @return array<string,string> method slug => method slug (display = value).
	 */
	public static function payment_method_options() {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}
		global $wpdb;
		$payments_tbl = SadAnalytics_DB_Helper::table( 'payments' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			"SELECT DISTINCT payment_method FROM {$payments_tbl} WHERE payment_method IS NOT NULL AND payment_method <> '' ORDER BY payment_method ASC LIMIT 50"
		);
		$cached = array();
		foreach ( (array) $rows as $method ) {
			$cached[ (string) $method ] = (string) $method;
		}
		return $cached;
	}

	/**
	 * Memo backing provider_options(). A class-scope static (rather than a
	 * function-local `static $cached`) so reset_provider_options_cache() can
	 * clear it between test methods; production never clears it, since the
	 * memo is request-scoped and a request never outlives a provider being
	 * added or removed.
	 *
	 * @since 1.3.0
	 * @var array<string,string>|null
	 */
	private static $provider_options_cache = null;

	/**
	 * Memoized provider-type dropdown options for the Customers / Transactions
	 * filter bars. Reads from active providers (display label per provider),
	 * then merges in stored wp_sadanalytics_providers.label values for any
	 * provider_type that has TRANSACTION DATA (a subscription or a payment)
	 * but no live/registered provider — e.g. a connector whose add-on was
	 * removed (D8). Scoped to actual data on purpose, not merely "any stored
	 * label": a provider that is merely disconnected but still holds
	 * subscriptions/payments is still labelled here (intentional — that is
	 * the only case any consumer of this map needs a label for), while a
	 * dataless row — such as the random, unregistered provider row tests
	 * routinely seed via sadanalytics_test_seed_provider() — can never surface a
	 * phantom label into this process-lifetime memo. A live provider's label
	 * always wins over a stored one for the same type.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Merge in stored labels for provider types with transaction
	 *              data but no live provider registered (D8).
	 * @return array<string,string> provider_type slug => display label.
	 */
	public static function provider_options() {
		if ( null !== self::$provider_options_cache ) {
			return self::$provider_options_cache;
		}
		$cached = array();
		$active = sadanalytics()->provider_manager->get_active_providers();
		if ( ! is_wp_error( $active ) && is_array( $active ) ) {
			foreach ( $active as $type => $provider ) {
				$cached[ (string) $type ] = (string) $provider->get_name();
			}
		}

		global $wpdb;
		$providers     = SadAnalytics_DB_Helper::table( 'providers' );
		$subscriptions = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$payments      = SadAnalytics_DB_Helper::table( 'payments' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT provider_type, label FROM {$providers}
			WHERE label <> '' AND id IN (
				SELECT provider_id FROM {$subscriptions}
				UNION
				SELECT provider_id FROM {$payments}
			)",
			ARRAY_A
		);
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$type = (string) $row['provider_type'];
				if ( '' !== $type && ! isset( $cached[ $type ] ) ) {
					$cached[ $type ] = (string) $row['label'];
				}
			}
		}

		self::$provider_options_cache = $cached;
		return self::$provider_options_cache;
	}

	/**
	 * Reset provider_options()'s memo. Test-only — production never needs it;
	 * see the property docblock. Nulls the static cache so a test can force the
	 * next call to recompute.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	public static function reset_provider_options_cache() {
		self::$provider_options_cache = null;
	}
}
