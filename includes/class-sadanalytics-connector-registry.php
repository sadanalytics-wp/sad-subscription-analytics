<?php
/**
 * Registry of SadAnalytics connectors (local membership-plugin integrations). Drives the
 * Connectors settings tab and gates connector registration. The core ships no
 * built-in connectors; each is supplied by an add-on (or third party) through
 * the sadanalytics_register_connectors filter.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Connector_Registry
 *
 * @since 1.1.0
 */
class SadAnalytics_Connector_Registry {

	const OPTION_IGNORE   = 'sadanalytics_pmpro_test_ignore';   // { ids:int[], patterns:string[] }.
	const OPTION_DISABLED = 'sadanalytics_connectors_disabled'; // array of connector ids explicitly turned OFF; detected connectors are ON by default.

	/**
	 * Is a connector enabled (admin toggle)? Auto-enabled connectors are enabled
	 * unless explicitly turned off.
	 *
	 * @since 1.1.0
	 * @param string $id Connector id.
	 * @return bool
	 */
	public static function is_enabled( $id ) {
		$disabled = (array) get_option( self::OPTION_DISABLED, array() );
		return self::is_enabled_from_disabled( $disabled, $id );
	}

	/**
	 * Pure: a connector is enabled unless its id is in the explicit "off" list.
	 *
	 * Default-on means a detected connector works even if no option was ever
	 * written (no reliance on a one-time auto-enable persisting).
	 *
	 * @since 1.1.0
	 * @param string[] $disabled Connector ids explicitly turned off.
	 * @param string   $id       Connector id.
	 * @return bool
	 */
	public static function is_enabled_from_disabled( array $disabled, $id ) {
		return ! in_array( $id, $disabled, true );
	}

	/**
	 * Pure: apply an on/off toggle to the disabled list and return the new list.
	 *
	 * @since 1.1.0
	 * @param string[] $disabled Current disabled list.
	 * @param string   $id       Connector id.
	 * @param bool     $enabled  Desired state.
	 * @return string[] New disabled list.
	 */
	public static function apply_toggle( array $disabled, $id, $enabled ) {
		$disabled = array_values( array_diff( $disabled, array( $id ) ) );
		if ( ! $enabled ) {
			$disabled[] = $id;
		}
		return $disabled;
	}

	/**
	 * Persist a connector's enabled state.
	 *
	 * @since 1.1.0
	 * @param string $id      Connector id.
	 * @param bool   $enabled On/off.
	 * @return void
	 */
	public static function set_enabled( $id, $enabled ) {
		$disabled = (array) get_option( self::OPTION_DISABLED, array() );
		update_option( self::OPTION_DISABLED, self::apply_toggle( $disabled, $id, (bool) $enabled ) );
	}

	/**
	 * Boot one connector by id, applying the shared gate itself.
	 *
	 * Applying the gate HERE is the point: both call sites — start-up and the
	 * Connectors toggle — previously hand-rolled their own
	 * `if ( should_register ) { register }` pair, and a third caller forgetting
	 * the `if` would register a connector that must not run (one that is
	 * switched off, or whose host plugin is absent).
	 *
	 * The provider's own boot() owns the switch-on sequence (row before
	 * register), so there is no per-connector sequence left here to get wrong —
	 * the mechanism behind the recorded production failure where a provider
	 * registered without its row and silently never synced.
	 *
	 * Returns 0 for an unknown id, a failed gate, or a connector declaring
	 * `eager_row => false` (no row was created — asking for the id there would
	 * cost a lazy SELECT on every boot to report something the caller must not
	 * act on). The toggle treats 0 as "do not kick a sync", which is correct:
	 * with no provider row there is nothing to sync. get_provider_id() is ?int,
	 * hence the explicit cast — null must never leak out as a return value.
	 *
	 * Also skips a MALFORMED entry rather than fataling: a third-party
	 * `sadanalytics_register_connectors` callback can hand back an entry missing a key,
	 * or naming a provider class that has not loaded yet (SadAnalytics boots at
	 * `plugins_loaded` priority 20 — a third-party autoloader is not
	 * guaranteed to be ready). is_valid_connector_entry() is the guard; see
	 * its docblock for why the same guard also runs in descriptors().
	 *
	 * @since 1.2.33
	 * @since 1.2.33 Skip a malformed entry instead of fataling in call_user_func().
	 * @param string               $id      Connector id.
	 * @param SadAnalytics_Provider_Manager $manager Provider registry.
	 * @return int Provider row id, or 0.
	 */
	public static function boot_connector( $id, SadAnalytics_Provider_Manager $manager ) {
		$all = self::connectors();
		if ( ! isset( $all[ $id ] ) ) {
			return 0;
		}
		$c = $all[ $id ];
		if ( ! self::is_valid_connector_entry( $c ) ) {
			sadanalytics_debug_log( sprintf( 'SadAnalytics_Connector_Registry::boot_connector(): skipping malformed connector entry "%s" — missing or invalid id/name/detect_cb/version_cb/provider.', is_scalar( $id ) ? (string) $id : gettype( $id ) ) );
			return 0;
		}
		if ( ! self::compute_will_import( (bool) call_user_func( $c['detect_cb'] ), self::is_enabled( $id ) ) ) {
			return 0;
		}
		$eager    = ! empty( $c['eager_row'] );
		$provider = call_user_func( array( $c['provider'], 'boot' ), $manager, $eager );
		return $eager ? (int) $provider->get_provider_id() : 0;
	}

	/**
	 * Validate a connector entry's shape before it is trusted to
	 * call_user_func() into detect_cb, version_cb or provider::boot().
	 *
	 * A malformed entry — from a third-party `sadanalytics_register_connectors`
	 * callback missing a key, or naming a provider class that is not
	 * `class_exists()` yet — would otherwise fatal inside THIS class on every
	 * request, front-end included, because neither boot_connector() nor
	 * descriptors() previously guarded the shape beyond `is_array( $all )`.
	 * A malformed entry is now SKIPPED, never fatal.
	 *
	 * APPLIED IDENTICALLY in boot_connector() and descriptors() so the two
	 * can never disagree: an entry that cannot boot must not render as
	 * bootable on the Connectors screen, and an entry that renders must be
	 * able to boot.
	 *
	 * `preview_cb`/`preview_title`/`preview_empty` are OPTIONAL and are
	 * NOT checked here — a connector without them simply has no preview.
	 * A `preview_cb` that IS present but not callable does not fail the
	 * whole entry either: descriptors() computes `has_preview` with its own
	 * `is_callable()` check at the point of use, so a broken preview
	 * degrades to "no preview" for that one connector, exactly like having
	 * none at all, rather than dropping the connector from the Connectors
	 * screen entirely.
	 *
	 * @since 1.2.33
	 * @since 1.3.0 Documented preview_cb/preview_title/preview_empty as
	 *              optional and unchecked by this method.
	 * @param mixed $c Candidate connector entry (should be an array keyed
	 *                 id/name/provider/detect_cb/version_cb/eager_row).
	 * @return bool
	 */
	private static function is_valid_connector_entry( $c ) {
		if ( ! is_array( $c ) ) {
			return false;
		}
		if ( empty( $c['id'] ) ) {
			return false;
		}
		if ( empty( $c['name'] ) || ! is_string( $c['name'] ) ) {
			return false;
		}
		if ( empty( $c['detect_cb'] ) || ! is_callable( $c['detect_cb'] ) ) {
			return false;
		}
		if ( empty( $c['version_cb'] ) || ! is_callable( $c['version_cb'] ) ) {
			return false;
		}
		if ( empty( $c['provider'] ) || ! is_string( $c['provider'] ) || ! class_exists( $c['provider'] ) || ! method_exists( $c['provider'], 'boot' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Boot every connector whose gate passes. Called once at start-up.
	 *
	 * @since 1.2.33
	 * @param SadAnalytics_Provider_Manager $manager Provider registry.
	 * @return void
	 */
	public static function boot_enabled_connectors( SadAnalytics_Provider_Manager $manager ) {
		foreach ( array_keys( self::connectors() ) as $id ) {
			self::boot_connector( $id, $manager );
		}
	}

	/**
	 * The test-account ignore config (id + email/domain patterns), defaulting to
	 * the site admin email.
	 *
	 * @since 1.1.0
	 * @return array { ids: int[], patterns: string[] }
	 */
	public static function test_ignore() {
		$stored   = get_option( self::OPTION_IGNORE, array() );
		$ids      = isset( $stored['ids'] ) ? (array) $stored['ids'] : array();
		$patterns = isset( $stored['patterns'] ) ? (array) $stored['patterns'] : array();
		/**
		 * Whether to auto-exclude the site admin email as a test account. Default
		 * true (the owner's own test entries are usually not real revenue), but
		 * filterable so a site whose admin is also a paying member can keep it.
		 *
		 * @since 1.1.0
		 * @param bool $exclude_admin Whether to add admin_email to the ignore patterns.
		 */
		if ( apply_filters( 'sadanalytics_pmpro_exclude_admin_email', true ) ) {
			$admin = get_option( 'admin_email' );
			if ( is_string( $admin ) && '' !== $admin ) {
				$patterns[] = $admin;
			}
		}
		/**
		 * The resolved PMPro test-account ignore config. Lets developers add
		 * test-account user ids or email/domain patterns in code, without the
		 * DB option (which has no admin UI in v1.0). Return the modified
		 * { ids: int[], patterns: string[] } array.
		 *
		 * @since 1.2.20
		 * @param array $config { ids: int[], patterns: string[] } The resolved ignore config.
		 */
		$config = apply_filters( 'sadanalytics_pmpro_test_ignore', array( 'ids' => $ids, 'patterns' => $patterns ) );
		// Normalize once, after the filter, so a misbehaving callback can't inject
		// non-int ids or duplicate/re-keyed patterns.
		return array(
			'ids'      => array_map( 'intval', (array) ( isset( $config['ids'] ) ? $config['ids'] : array() ) ),
			'patterns' => array_values( array_unique( (array) ( isset( $config['patterns'] ) ? $config['patterns'] : array() ) ) ),
		);
	}

	/**
	 * Every connector known to this install: the built-ins, plus anything a
	 * third party adds.
	 *
	 * A connector is a SWITCH that turns a provider on when some other plugin is
	 * present. Stripe and Manual are providers but NOT connectors — nothing to
	 * detect, no toggle — so they are not here; SadAnalytics_Core registers them directly.
	 *
	 * This is a method rather than a const because a const cannot be filtered.
	 * Its callables are ARRAY-callables, never closures: a const cannot hold a
	 * closure, and this project requires removable named callbacks.
	 *
	 * This REGISTRY gates connector registration, but the core ships no
	 * built-in connector and so names no provider class: $built_in is empty
	 * and every entry arrives through the sadanalytics_register_connectors filter below.
	 * Each filtered entry may carry its own `preview_cb` (an add-on's
	 * provider-specific preview IMPLEMENTATION);
	 * SadAnalytics_Ajax_Handler::handle_connector_preview() itself names no provider and
	 * dispatches generically to whichever connector's `preview_cb` the request
	 * asks for (see that method's own docblock).
	 *
	 * @since 1.2.33
	 * @since 1.3.0 Built-in list emptied (the PMPro connector moved to the SadAnalytics
	 *              Pro add-on); connectors -- with optional preview_cb/
	 *              preview_title/preview_empty -- now arrive via the filter.
	 * @return array<string,array> Keyed by connector id.
	 */
	public static function connectors() {
		// The core ships NO built-in connectors. Every connector -- its
		// provider class, detection, and optional preview -- is supplied by an
		// add-on (or a third party) through the sadanalytics_register_connectors filter
		// below; the free core detects no membership host on its own.
		$built_in = array();

		/**
		 * Register additional connectors.
		 *
		 * A connector switches a provider on when another plugin is present. Use
		 * this for a WooCommerce-Subscriptions- or MemberPress-shaped source; use
		 * `sadanalytics_register_providers` for an always-on provider such as a hosted API.
		 *
		 * Each entry is keyed by connector id and carries:
		 *   id (string), name (string, translated once `init` has fired; see below),
		 *   provider (class name extending SadAnalytics_Provider_Base), detect_cb
		 *   (callable returning bool),
		 *   version_cb (callable returning string, '' when unknown),
		 *   eager_row (bool — true creates the provider row at switch-on, and
		 *   REQUIRES a connect() that succeeds with no credentials).
		 *
		 *   Optional, since 1.3.0: preview_cb (callable returning
		 *   array{buckets:array}, for the Connectors-tab review panel),
		 *   preview_title / preview_empty (strings the panel renders when
		 *   preview_cb is set, translated once `init` has fired). Omit all three for a connector
		 *   with no preview. A preview_cb that is set but not callable simply
		 *   has no preview -- see is_valid_connector_entry()'s docblock.
		 *
		 * TRANSLATE ONLY AFTER `init`. This filter first runs while SadAnalytics
		 * boots at plugins_loaded, before `init`, and a translation call there makes
		 * WordPress 6.7+ report that your text domain loaded too early. Boot only
		 * checks that `name` is a non-empty string and shows no label, so return the
		 * English name and no preview strings until did_action( 'init' ), and the
		 * translated ones after it (labels are shown by descriptors(), on admin
		 * pages).
		 *
		 * DEADLINE: add this filter BEFORE `plugins_loaded` priority 20, which is
		 * when SadAnalytics boots. Add it at file scope in your plugin's main file, or on
		 * `plugins_loaded` at a priority below 20. Register later and your
		 * connector appears on the Connectors screen but is never booted — its
		 * provider is not registered, nothing is imported, and manual entry is
		 * suppressed because the double-count guard counts your connector as
		 * active. See docs/OPEN-ITEMS.md.
		 *
		 * THREE UNDOCUMENTED CONSTRAINTS ON `id`, found by review:
		 *
		 * 1. `id` MUST survive `sanitize_key()` unchanged — lowercase ASCII
		 *    letters, digits, underscore and hyphen only. An id with uppercase
		 *    or a dot (e.g. `WC_Subscriptions`, `my.connector`) still renders
		 *    and boots, but every toggle answers 400 "Unknown connector": the
		 *    Connectors screen posts the id back, `SadAnalytics_Ajax_Handler::handle_connector_toggle()`
		 *    runs it through `sanitize_key()` before the `isset( $connectors[ $id ] )`
		 *    lookup, and a changed id can no longer match its own array key.
		 *
		 * 2. `id` MUST NOT be an all-numeric string (e.g. `'123'`). PHP casts an
		 *    all-numeric string array key to `int` at the point the array
		 *    literal is built, so `array_keys( self::connectors() )` yields an
		 *    `int` for that entry while `SadAnalytics_Ajax_Handler::handle_connector_toggle()`
		 *    writes a `sanitize_key()`-sanitized `string` into the
		 *    `sadanalytics_connectors_disabled` option. `is_enabled_from_disabled()`'s
		 *    strict `in_array( $id, $disabled, true )` then never matches — the
		 *    connector cannot be switched off and keeps importing no matter what
		 *    the Connectors screen shows.
		 *
		 * 3. `id` stays FUSED to the registered provider's `TYPE` constant — they
		 *    are the same string. This is a settled design decision (see
		 *    `docs/superpowers/specs/2026-08-15-connector-and-provider-registration-design.md`
		 *    §3), not an oversight: splitting them would let one connector
		 *    register a differently-named provider, which nothing needs, and the
		 *    phase-4 hook-payload work already treats `connector_id` and
		 *    `provider_type` as a deliberate distinction at the HOOK layer only.
		 *
		 * @since 1.2.33
		 * @since 1.2.33 Documented the id constraints above.
		 * @since 1.3.0 Documented that labels are translated only after `init`.
		 * @param array<string,array> $built_in Connector entries keyed by id.
		 */
		$all = apply_filters( 'sadanalytics_register_connectors', $built_in );
		return is_array( $all ) ? $all : $built_in;
	}

	/**
	 * The shared gate. Pure, so it can be truth-tabled directly.
	 *
	 * The free core has no licence concept, so a connector will import as soon
	 * as it is detected (host plugin present) and not switched off.
	 *
	 * @since 1.2.33
	 * @param bool $detected Host plugin present.
	 * @param bool $enabled  Not switched off.
	 * @return bool
	 */
	public static function compute_will_import( $detected, $enabled ) {
		return (bool) $detected && (bool) $enabled;
	}

	/**
	 * Descriptor list for the Connectors settings tab.
	 *
	 * NOTE FOR ANYONE MOVING THIS CALL: this method walks connectors() and, for
	 * every registered connector, runs is_valid_connector_entry() -- whose
	 * class_exists() on the entry's provider can autoload that provider's class
	 * -- before calling its detect_cb. The core ships no built-in connector, so
	 * on the free core this walk is empty; any autoload cost belongs to a
	 * connector an add-on registered. For THIS method (descriptors()) that is
	 * accepted because NO caller sits on a front-end path, so CLAUDE.md's "zero
	 * front-end impact" rule still holds here. Putting descriptors() itself on a
	 * front-end path would break that.
	 *
	 * ⚠ RE-DERIVE THAT, DO NOT READ A LIST. This block used to enumerate the
	 * callers and the list was incomplete in BOTH halves: it dropped a DIRECT
	 * caller -- the Connectors tab, the very screen this class exists to drive
	 * -- and one SadAnalytics_Provider_Manual::is_available() caller. The invariant
	 * survived; the enumeration did not. Two greps rebuild it: `::descriptors(`
	 * for the direct callers, `Provider_Manual::is_available` for those that
	 * reach it through the manual gate.
	 *
	 * connectors() is NOT similarly admin-only, and does not get the same
	 * protection: SadAnalytics_Core::init_hooks() calls boot_enabled_connectors()
	 * (class-sadanalytics-core.php) before its own is_admin() gate, so it runs on
	 * every front-end request too. On the free core that costs nothing (no
	 * built-in connector to walk); once an add-on registers one, the cost is
	 * the single class autoload its gate needs -- no query, no HTTP call. That
	 * is an accepted trade, not an oversight -- see docs/OPEN-ITEMS.md for the
	 * future fix if it ever matters.
	 *
	 * Also skips a MALFORMED entry via the same is_valid_connector_entry()
	 * guard as boot_connector(), so a connector can never render on this
	 * screen and then fail to boot, or vice versa.
	 *
	 * `has_preview` is computed here (`isset()` + `is_callable()` on
	 * `preview_cb`), never the callable itself -- the view must not be
	 * handed something to call_user_func() directly. `preview_title` /
	 * `preview_empty` pass through as plain strings (empty string when
	 * absent) for the view to render regardless of has_preview, so a
	 * connector that later gains a preview_cb needs no view-side change.
	 *
	 * @since 1.1.0
	 * @since 1.2.33 Built from connectors(); rows gain will_import.
	 * @since 1.2.33 Skip a malformed entry instead of fataling in call_user_func().
	 * @since 1.3.0 Rows gain has_preview/preview_title/preview_empty.
	 * @return array<int,array> Each: { id, name, detected, version, enabled,
	 *                          will_import, has_preview, preview_title, preview_empty }.
	 */
	public static function descriptors() {
		$rows = array();
		foreach ( self::connectors() as $id => $c ) {
			if ( ! self::is_valid_connector_entry( $c ) ) {
				sadanalytics_debug_log( sprintf( 'SadAnalytics_Connector_Registry::descriptors(): skipping malformed connector entry "%s" — missing or invalid id/name/detect_cb/version_cb/provider.', is_scalar( $id ) ? (string) $id : gettype( $id ) ) );
				continue;
			}
			$detected = (bool) call_user_func( $c['detect_cb'] );
			$enabled  = self::is_enabled( $id );
			$rows[]   = array(
				'id'            => $id,
				'name'          => $c['name'],
				'detected'      => $detected,
				'version'       => (string) call_user_func( $c['version_cb'] ),
				'enabled'       => $enabled,
				'will_import'   => self::compute_will_import( $detected, $enabled ),
				'has_preview'   => isset( $c['preview_cb'] ) && is_callable( $c['preview_cb'] ),
				'preview_title' => isset( $c['preview_title'] ) ? (string) $c['preview_title'] : '',
				'preview_empty' => isset( $c['preview_empty'] ) ? (string) $c['preview_empty'] : '',
			);
		}
		return $rows;
	}
}
