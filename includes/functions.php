<?php
/**
 * Global helper functions for the SadAnalytics plugin.
 *
 * Loaded unconditionally via require_once in SadAnalytics_Core::init_hooks() so that
 * Phase 11 pattern detection and all future phases can call these helpers
 * regardless of which admin page or cron context is active.
 *
 * ---------------------------------------------------------------------------
 * LOAD-ORDER CONSTRAINT — DO NOT MOVE LATER IN THE LIFECYCLE
 * ---------------------------------------------------------------------------
 * This file is also loaded EARLY from sad-subscription-analytics.php — directly
 * after the autoloader and BEFORE register_activation_hook() runs. That is
 * required because SadAnalytics_Activator::set_default_options() references constants
 * defined here (SADANALYTICS_DEFAULT_TRIAL_ROLE) at activation time, which fires before
 * the plugins_loaded hook where SadAnalytics_Core::init_hooks() would normally load this
 * file. The two require_once calls are idempotent.
 *
 * When adding new constants or functions to this file, assume they may be
 * referenced at activation time. Do NOT move the early load out of the main
 * plugin file unless every activation-time reference is also moved or replaced.
 * ---------------------------------------------------------------------------
 *
 * @package Sad_Subscription_Analytics
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ISO 4217 currencies that store the whole unit (no fractional cents).
 *
 * Stripe and most providers represent these without dividing by 100.
 * Single source of truth used by sadanalytics_format_currency() and any future
 * cents↔major-unit conversion.
 *
 * @since 1.0.0
 */
const SADANALYTICS_ZERO_DECIMAL_CURRENCIES = array( 'JPY', 'KRW', 'VND', 'BIF', 'CLP', 'DJF', 'GNF', 'KMF', 'MGA', 'PYG', 'RWF', 'UGX', 'VUV', 'XAF', 'XOF', 'XPF' );

/**
 * Smallest-unit decimal places for a currency: 0 for a zero-decimal currency
 * (JPY, KRW, ...), otherwise 2. Single source for the zero-decimal list's meaning,
 * consumed by sadanalytics_format_currency(), sadanalytics_to_cents() and SadAnalytics_Currency_Converter.
 *
 * @since 1.2.12
 * @param string $currency ISO 4217 code (any case).
 * @return int 0 or 2.
 */
function sadanalytics_currency_decimals( $currency ) {
	return in_array( strtoupper( (string) $currency ), SADANALYTICS_ZERO_DECIMAL_CURRENCIES, true ) ? 0 : 2;
}

/**
 * The power of ten separating a currency's major unit from its smallest one:
 * 1 for a zero-decimal currency (JPY, KRW, ...), otherwise 100.
 *
 * Derived from sadanalytics_currency_decimals() rather than from the zero-decimal list,
 * so the two can never disagree about what a currency is. It exists because the
 * `( 0 === $decimals ) ? 1 : 100` line was written out at every site that needed
 * it, and a rule spelled out at three sites is a rule that can be corrected at
 * two.
 *
 * @since 1.2.34
 * @param string $currency ISO 4217 code (any case).
 * @return int 1 or 100.
 */
function sadanalytics_currency_divisor( $currency ) {
	return ( 0 === sadanalytics_currency_decimals( $currency ) ) ? 1 : 100;
}

/**
 * Convert a major-unit amount to the currency's smallest unit (integer cents).
 *
 * The inverse of the divisor sadanalytics_format_currency() applies: a zero-decimal
 * currency (JPY, KRW, ...) is ALREADY expressed in its smallest unit, so it is
 * not scaled; every other currency is multiplied by 100. Single source for the
 * conversion on every PHP ingress path.
 *
 * Takes an amount that is ALREADY numeric: no separators, no validation. Callers
 * handling raw user input want sadanalytics_amount_to_cents() below, which validates the
 * format and strips thousands separators before delegating here.
 *
 * round() is load-bearing, not cosmetic: (int) ( (float) '654.55' * 100 )
 * truncates to 65454.
 *
 * @since 1.2.33
 * @since 1.2.34 Every browser ingress path now reaches this function. JS no
 *               longer converts anything; see sadanalytics_amount_to_cents().
 * @since 1.2.34 Scales through sadanalytics_currency_divisor() instead of branching on
 *               the decimals itself. Exactly equivalent -- multiplying by 1 is
 *               what "already in its smallest unit" means -- and it stops the
 *               canonical converter being the one place that restates the rule
 *               the helper exists to hold.
 * @param string|int|float $amount   Amount in the currency's major unit, e.g. "654.55".
 * @param string           $currency ISO 4217 code (any case; normalised internally).
 * @return int Amount in the smallest currency unit.
 */
function sadanalytics_to_cents( $amount, $currency ) {
	return (int) round( (float) $amount * sadanalytics_currency_divisor( $currency ) );
}

/**
 * Whether a raw amount string is a plain US-format number: digits, an optional
 * dot-decimal, and optional comma thousands separators (19.99, 1,999.00, 1999).
 *
 * Rejects comma-as-decimal ("19,99", ambiguous against US thousands), a leading
 * currency symbol, and a sign, so a mis-entered amount fails loudly instead of
 * being silently coerced -- "19,99" stripped to "1999" would be $1,999.
 *
 * ⚠ THIS RULE IS MIRRORED IN JAVASCRIPT, in window.sadanalyticsShell.parseAmount()
 * (assets/js/admin-shell.js), and that mirror is DELIBERATE and SURVIVING: the
 * user needs an immediate client-side format error, and this project has no JS
 * test runner, so the cross-reference is the guarantee. Change one and you must
 * change the other in the same commit. The mirror this plugin removed at 1.2.34
 * was a different one -- the currency-blind cents ARITHMETIC -- not this.
 *
 * @since 1.2.34
 * @param string $raw Trimmed raw amount as typed.
 * @return bool
 */
function sadanalytics_is_valid_amount_format( $raw ) {
	return 1 === preg_match( '/^(\d+|\d{1,3}(,\d{3})+)(\.\d+)?$/', (string) $raw );
}

/**
 * Convert a raw, user-typed major-unit amount to integer cents.
 *
 * The ingress rule for an amount typed into a FORM; the target-MRR saves use it.
 *
 * Three steps, in this order and for these reasons:
 *
 *   1. Empty means ZERO, and zero is a command ("clear the target"), not a parse
 *      failure. Folding malformed input to the same 0 is how a mistyped target
 *      silently cleared the target instead of reporting an error.
 *   2. Validate the FORMAT before touching the value.
 *   3. Strip thousands separators BEFORE the cast. Load-bearing, not cosmetic:
 *      `(float) '6,000.50'` is 6.0 in PHP, so casting first stores six dollars
 *      for a six-thousand-dollar target.
 *
 * @since 1.2.34
 * @param string|int|float $raw      Amount as typed, e.g. "6,000.50".
 * @param string           $currency ISO 4217 code (any case); '' converts as two-decimal.
 * @return int|null Integer cents, 0 for empty input, or null when the format is invalid.
 */
function sadanalytics_amount_to_cents( $raw, $currency ) {
	$trimmed = trim( (string) $raw );
	if ( '' === $trimmed ) {
		return 0;
	}
	if ( ! sadanalytics_is_valid_amount_format( $trimmed ) ) {
		return null;
	}
	return sadanalytics_to_cents( str_replace( ',', '', $trimmed ), $currency );
}

/**
 * Format an amount in cents as a localised currency string.
 *
 * Handles zero-decimal currencies (JPY, KRW, etc.) by dividing by 1 instead
 * of 100. Uses WordPress's number_format_i18n() for locale-aware formatting.
 * This is a display-only function — the raw cent value is never altered.
 *
 * @since 1.0.0
 * @param int    $amount_cents Amount in the provider's smallest currency unit (cents).
 * @param string $currency     ISO 4217 currency code (any case; normalised internally).
 * @return string Formatted string, e.g. "$19.99" or "¥2000".
 */
function sadanalytics_format_currency( $amount_cents, $currency ) {
	$currency = strtoupper( (string) $currency );

	$symbols = array(
		'USD' => '$',
		'GBP' => '£',
		'EUR' => '€',
		'CAD' => 'CA$',
		'AUD' => 'AU$',
		'JPY' => '¥',
		'INR' => '₹',
		'CHF' => 'CHF ',
	);

	$symbol = isset( $symbols[ $currency ] ) ? $symbols[ $currency ] : ( $currency . ' ' );

	$decimals = sadanalytics_currency_decimals( $currency );
	$divisor  = sadanalytics_currency_divisor( $currency );

	// Division here is intentional: display-only conversion from cents to major unit.
	// The original cent value is never modified or stored.
	$amount = $amount_cents / $divisor;

	return $symbol . number_format_i18n( $amount, $decimals );
}

/**
 * Formats a signed cent value as a currency string, prepending '+' for positive amounts.
 *
 * @since 1.0.0
 * @param int    $signed_cents Positive or negative amount in cents.
 * @param string $currency     ISO 4217 currency code.
 * @return string Formatted string, e.g. '+$10.00' or '-$5.00'.
 */
function sadanalytics_format_signed_currency( $signed_cents, $currency ) {
	$prefix = ( (int) $signed_cents > 0 ) ? '+' : '';
	return $prefix . sadanalytics_format_currency( $signed_cents, $currency );
}

/**
 * Format a basis-point rate as a localised percentage string.
 *
 * Rates are stored as integer basis points throughout SadAnalytics (10000 bps = 100%),
 * for the same reason money is stored as integer cents: no float drift. This
 * is the single display-side conversion, replacing SEVEN hand-rolled copies of
 * `number_format_i18n( (int) $bps / 100, N ) . '%'` that had drifted on two
 * dimensions — decimal places, and one copy (SadAnalytics_Report_Recovery) missing the
 * `(int)` cast that the other six carried.
 *
 * DELIBERATELY NOT ABSORBED: the cohorts hero partial. It does the same
 * bps→percent arithmetic, but renders the '%' as its own styled element
 * (`<span class="sadanalytics-cohorts-hero-unit">%</span>`) rather than as part of the
 * number. A helper that always appends a bare '%' would emit two percent signs
 * there. It is a different function, not a missed site. (Line numbers removed:
 * they were accurate when written, which is exactly how they rot unnoticed.)
 *
 * ---------------------------------------------------------------------------
 * ESCAPING — the null return is the '&mdash;' entity, and escaping keeps it
 * ---------------------------------------------------------------------------
 * The numeric return ("12.3%") holds no HTML. The NULL return is the '&mdash;'
 * HTML entity. Either may go through esc_html() or esc_attr(): neither
 * double-encodes an existing entity, so the dash still renders.
 *
 * Returning a plain '—' instead would be escape-safe everywhere, but U+2014 is
 * banned in user-facing copy by the project standard (the '&mdash;' entity is
 * the single sanctioned exemption) and would move the rendered bytes.
 *
 * Null handling is kept here on purpose: if the helper rejected null, a caller
 * passing null would silently render "0.0%", a WRONG NUMBER.
 *
 * @since 1.2.33
 * @param int|float|string|null $bps      Rate in basis points, or null for no data.
 * @param int                   $decimals Decimal places. Default 1.
 * @return string Formatted percentage, e.g. "12.3%", or the '&mdash;' entity.
 */
function sadanalytics_format_bps( $bps, $decimals = 1 ) {
	if ( null === $bps ) {
		return '&mdash;';
	}

	// The cast is what the other six copies always did. Truncating before the
	// divide keeps a non-integer input formatting identically to an integer one
	// rather than silently gaining precision the bps unit does not carry.
	return number_format_i18n( (int) $bps / 100, $decimals ) . '%';
}

/**
 * Write a debug-log line, gated by the sadanalytics_settings.debug_mode flag.
 *
 * Wraps PHP's error_log() so that diagnostic noise stays out of production
 * server logs unless the site owner has explicitly opted in via Settings.
 *
 * @since 1.0.0
 * @param string $message Message to log (will be prefixed with "[SadAnalytics] ").
 * @return void
 */
function sadanalytics_debug_log( $message ) {
	// Per-request memo: dozens of sync helpers call this; a static avoids
	// re-reading sadanalytics_settings on every log line.
	static $enabled = null;
	if ( null === $enabled ) {
		$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		$enabled  = ! empty( $settings['debug_mode'] );
	}
	if ( ! $enabled ) {
		return;
	}
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	error_log( '[SadAnalytics] ' . (string) $message );
}

/**
 * Return the current UTC time formatted for MySQL DATETIME columns.
 *
 * Thin wrapper around current_time('mysql', true) that exists so the same
 * timestamp can be reused across multiple statements in one function without
 * repeated function calls cluttering call sites.
 *
 * @since 1.0.0
 * @return string UTC datetime, e.g. "2026-05-14 13:45:12".
 */
function sadanalytics_now_utc() {
	return current_time( 'mysql', true );
}

/**
 * Render a UTC MySQL datetime in the SITE's timezone, for display.
 *
 * Every datetime SadAnalytics stores is UTC (sadanalytics_now_utc()), and every one shown to a
 * reader must be converted. This is where that conversion belongs.
 *
 * ⚠ wp_date(), NOT date_i18n(), AND THAT IS THE WHOLE POINT OF THIS FUNCTION.
 * Given a real UTC Unix timestamp, date_i18n() formats the UTC wall clock and
 * applies no offset, so the site timezone is silently ignored. Found on PDW:
 * the dashboard header said "Synced Aug 25 · 1:41 AM" while its own footer, a
 * few hundred pixels below, said "Last synced 24 August 2026 · 2:41 pm" -- the
 * same sync, eleven hours apart, because the header renders in JavaScript with
 * Intl and the footer used date_i18n(). The database says 14:41:47 UTC; the
 * footer was printing UTC and calling it local.
 *
 * ⚠ IT IS NOT ONLY A TIME PROBLEM. For a site at +10 or +11, anything stored
 * after 14:00 UTC belongs to the NEXT day locally, so a date-only rendering is
 * wrong by a whole day for the last ten hours of every UTC day.
 *
 * ⚠ THIS TAKES A STORED INSTANT, NOT A CALENDAR DATE. Do not point it at a
 * value written as 'Y-m-d' . ' 00:00:00' -- a user-typed date with a midnight
 * placeholder. The report range labels are stored that way; converting
 * midnight lands on the PREVIOUS day for any negative-offset site, turning a
 * correct literal date into a wrong one.
 *
 * ⚠ THE SWEEP IS NOT DONE, AND THAT IS DELIBERATE. SadAnalytics_Report_Cell::plain()
 * and SadAnalytics_Ajax_Handler still print through date_i18n(). NO COUNT
 * IS QUOTED HERE ON PURPOSE -- an earlier draft of this paragraph gave one and it
 * was wrong; re-derive the population at the tip instead of trusting a digit that
 * ages with every commit. Note that a date_i18n() call passing NO timestamp is
 * already correct: core delegates that case to wp_date(). Only the calls that
 * PASS one print the UTC wall clock.
 *
 * Closing it needs a per-value decision, not a search-and-replace: some of those
 * values are stored instants (the same defect) and some are calendar dates,
 * where converting would CREATE one. It is its own task.
 *
 * @since 1.2.35
 * @param string $mysql_utc 'Y-m-d H:i:s' in UTC, as stored.
 * @param string $format    A date() format. Defaults to the site's date format.
 * @return string Formatted for the site timezone, or '' when unparseable.
 */
function sadanalytics_format_site_datetime( $mysql_utc, $format = '' ) {
	$mysql_utc = (string) $mysql_utc;
	if ( '' === $mysql_utc ) {
		return '';
	}
	$ts = strtotime( $mysql_utc . ' UTC' );
	if ( false === $ts ) {
		return '';
	}
	if ( '' === $format ) {
		$format = get_option( 'date_format' );
	}
	return (string) wp_date( $format, $ts );
}

/**
 * The site's date-and-time format string, as one value.
 *
 * Both "Last synced" footers built this by concatenating the two options with a
 * separator, in two places, identically. One copy is enough.
 *
 * @since 1.2.35
 * @return string
 */
function sadanalytics_site_datetime_format() {
	return get_option( 'date_format' ) . ' · ' . get_option( 'time_format' );
}

/**
 * Normalise a currency code to uppercase ISO 4217, with a configurable default.
 *
 * Single source of truth for the "store uppercase, default to USD" rule applied
 * at upsert time in every model. Callers may pass null/int/bool defensively;
 * the helper coerces to string before uppercasing.
 *
 * @since 1.0.0
 * @param mixed  $value   Raw currency value (string, null, or anything cast-to-string).
 * @param string $default Default returned when $value is empty (already uppercase).
 * @return string Uppercase currency code, or $default when input is empty.
 */
function sadanalytics_normalize_currency( $value, $default = 'USD' ) {
	$str = strtoupper( (string) $value );
	return '' === $str ? $default : $str;
}

/**
 * Get the majority (most-transacted) currency for this site.
 *
 * The value is auto-detected and cached in sadanalytics_settings by
 * SadAnalytics_Metrics_Calculator::calculate_all() during sync (Phase 11).
 * Falls back to 'USD' if not yet detected.
 *
 * @since 1.0.0
 * @return string Uppercase ISO 4217 currency code (e.g. 'USD', 'GBP').
 */
function sadanalytics_get_majority_currency() {
	// Calculator + cohort write-paths call this once per metric row; cache
	// the option read + filter result within the request.
	static $cached = null;
	if ( null === $cached ) {
		$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
		$currency = isset( $settings['majority_currency'] ) ? $settings['majority_currency'] : '';
		$result   = ! empty( $currency ) ? strtoupper( $currency ) : 'USD';

		/**
		 * Filters the majority currency code for this site.
		 *
		 * @since 1.0.0
		 * @param string $result Uppercase ISO 4217 currency code, e.g. 'USD'.
		 */
		$cached = (string) apply_filters( 'sadanalytics_majority_currency', $result );
	}
	return $cached;
}

/**
 * Default WordPress role slug treated as a "trial member".
 *
 * Single source of truth used by the activator default, the settings template
 * default, the AJAX sanitize fallback, and the calculator's runtime resolution.
 *
 * @since 1.0.0
 */
const SADANALYTICS_DEFAULT_TRIAL_ROLE = 'subscriber';

/**
 * Capabilities that mark a role as administrative — never valid as a trial role.
 *
 * Any role holding at least one of these capabilities is excluded from the
 * Settings → General "Trial Role" dropdown. Genuine member roles (subscriber,
 * customer, mepr-member, bbp_participant) have only `read` and therefore pass.
 *
 * Capability-based filtering catches plugin-defined privileged roles
 * (shop_manager, bbp_keymaster, seo_manager, etc.) without needing a slug
 * blocklist that has to be maintained per integration.
 *
 * @since 1.0.0
 */
const SADANALYTICS_TRIAL_ROLE_BANNED_CAPS = array(
	'manage_options',
	'edit_users',
	'create_users',
	'delete_users',
	'install_plugins',
	'activate_plugins',
	'switch_themes',
	'edit_theme_options',
	'edit_others_posts',
	'edit_pages',
	'unfiltered_html',
	'moderate_comments',
	'manage_categories',
	'import',
	'export',
);

/**
 * Build the allowlist of WordPress role slugs eligible to be the "trial role".
 *
 * Iterates every role of the site and excludes any role whose capabilities include
 * at least one entry from SADANALYTICS_TRIAL_ROLE_BANNED_CAPS. The `sadanalytics_eligible_trial_roles`
 * filter lets integrations override the list (e.g., a future MemberPress adapter
 * that wants to expose its own free-member role specifically).
 *
 * The roles come from wp_roles(), not get_editable_roles(), so that Settings and
 * a sync get the same list whoever asks. get_editable_roles() exists only once
 * wp-admin/includes/user.php is loaded, which WP-Cron does not do; and its
 * `editable_roles` filter answers another question, which roles the CURRENT USER
 * may give to others, so it can differ by user, and a WP-Cron request has none.
 * A trial role gives nobody anything: it only says which accounts to count.
 *
 * Returns the raw allowlist; if the site has no eligible role, this returns
 * empty too — the broken state is visible in the UI rather than hidden
 * behind a synthetic subscriber row.
 *
 * @since 1.0.0
 * @since 1.3.5 Reads wp_roles() instead of get_editable_roles().
 * @return array<string, string> Role slug => display name.
 */
function sadanalytics_get_eligible_trial_roles() {
	// Settings template + AJAX handler call this each; cache per request.
	static $cached = null;
	if ( null !== $cached ) {
		return $cached;
	}

	$allowed = array();

	foreach ( (array) wp_roles()->roles as $slug => $info ) {
		$caps          = ( is_array( $info ) && isset( $info['capabilities'] ) && is_array( $info['capabilities'] ) )
			? $info['capabilities']
			: array();
		$has_admin_cap = false;
		foreach ( SADANALYTICS_TRIAL_ROLE_BANNED_CAPS as $banned_cap ) {
			if ( ! empty( $caps[ $banned_cap ] ) ) {
				$has_admin_cap = true;
				break;
			}
		}
		if ( ! $has_admin_cap ) {
			$allowed[ (string) $slug ] = ( is_array( $info ) && isset( $info['name'] ) )
				? (string) $info['name']
				: (string) $slug;
		}
	}

	/**
	 * Filter the list of WP roles eligible to be the "trial role" for WP signup conversion.
	 *
	 * @since 1.0.0
	 * @param array<string, string> $allowed Role slug => display name (capability-filtered).
	 */
	$cached = (array) apply_filters( 'sadanalytics_eligible_trial_roles', $allowed );
	return $cached;
}

/**
 * The WordPress role slugs currently selected as "trial roles" for the
 * Trial -> paid conversion metric. Multi-select since 1.1.0.
 *
 * Reads `trial_roles` (array) from sadanalytics_settings; falls back to the legacy
 * single `trial_role` string, then to SADANALYTICS_DEFAULT_TRIAL_ROLE, so installs that
 * predate the multi-select keep working without a migration. Only roles that
 * pass the eligibility filter (no admin capabilities) are returned; an
 * explicitly-saved empty selection is honoured (returns an empty array).
 *
 * @since 1.1.0
 * @return string[] Selected, eligible role slugs.
 */
function sadanalytics_get_trial_roles() {
	// Read on the settings render + the metric compute path; cache per request
	// like sadanalytics_get_eligible_trial_roles(). Settings are stable within a request
	// (the only writer is the save AJAX, a separate request).
	static $cached = null;
	if ( null !== $cached ) {
		return $cached;
	}

	$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );

	if ( isset( $settings['trial_roles'] ) && is_array( $settings['trial_roles'] ) ) {
		$roles = $settings['trial_roles'];
	} elseif ( isset( $settings['trial_role'] ) && is_string( $settings['trial_role'] ) && '' !== $settings['trial_role'] ) {
		$roles = array( $settings['trial_role'] );
	} else {
		$roles = array( SADANALYTICS_DEFAULT_TRIAL_ROLE );
	}

	$roles = sadanalytics_sanitize_trial_roles( $roles );

	/**
	 * Filter the selected trial-role slugs used for WP signup conversion.
	 *
	 * @since 1.1.0
	 * @param string[] $roles Selected, eligible role slugs.
	 */
	$cached = (array) apply_filters( 'sadanalytics_trial_roles', $roles );
	return $cached;
}

/**
 * Filter a list of role slugs down to eligible (non-admin) trial roles.
 *
 * Single source for the eligible-role whitelist used by the settings save, the
 * onboarding trial-roles endpoint, and sadanalytics_get_trial_roles(). De-duplicates and
 * re-indexes.
 *
 * @since 1.2.28
 * @param array|mixed $slugs Raw role slugs.
 * @return string[] Eligible, de-duplicated slugs.
 */
function sadanalytics_sanitize_trial_roles( $slugs ) {
	$eligible = array_keys( sadanalytics_get_eligible_trial_roles() );
	return array_values( array_unique( array_filter(
		array_map( 'sanitize_key', (array) $slugs ),
		static function ( $slug ) use ( $eligible ) {
			return in_array( $slug, $eligible, true );
		}
	) ) );
}

/**
 * Write the trial-role selection into a settings array.
 *
 * Sets the multi-select `trial_roles` array and keeps the legacy singular
 * `trial_role` key in sync (first slug, or ''). Single source for both writers
 * (the settings save and the onboarding endpoint) so the legacy-sync rule can
 * never drift. Does not persist; the caller owns the update_option() call.
 *
 * @since 1.2.28
 * @param array $settings Current settings array.
 * @param array $roles    Already-sanitized eligible role slugs.
 * @return array Settings with trial_roles + trial_role applied.
 */
function sadanalytics_apply_trial_roles_to_settings( array $settings, array $roles ) {
	$settings['trial_roles'] = $roles;
	$settings['trial_role']  = isset( $roles[0] ) ? $roles[0] : '';
	return $settings;
}

/**
 * Build the "user is in any configured trial role" SQL fragment for a prepared
 * query against wp_usermeta (aliased `um`, meta_key = `{prefix}capabilities`).
 *
 * Returns the OR-of-LIKEs clause (already parenthesised, no surrounding AND) and
 * the ordered LIKE params, so callers splice it into a $wpdb->prepare() call.
 * The role slugs come from sadanalytics_get_trial_roles() (sanitize_key'd + eligibility
 * filtered), and the LIKE needle is esc_like'd, so no request input reaches SQL.
 * Returns array( '', array() ) when no trial role is configured.
 *
 * @since 1.1.0
 * @return array{0:string,1:string[]} [ clause, like_params ]
 */
function sadanalytics_trial_role_like_clause() {
	global $wpdb;
	$roles = sadanalytics_get_trial_roles();
	if ( empty( $roles ) ) {
		return array( '', array() );
	}
	$clauses = array();
	$params  = array();
	foreach ( $roles as $slug ) {
		$clauses[] = 'um.meta_value LIKE %s';
		$params[]  = '%' . $wpdb->esc_like( '"' . $slug . '"' ) . '%';
	}
	return array( '( ' . implode( ' OR ', $clauses ) . ' )', $params );
}

/**
 * Parse a UTC datetime string into a DateTimeImmutable, or null on failure.
 *
 * Shared by sync-manager / cohort-calculator wherever they need to derive a
 * timestamp from a `'YYYY-MM-DD HH:MM:SS'` column without leaking try/catch
 * boilerplate.
 *
 * @since 1.0.0
 * @param string|null $value Raw datetime string.
 * @return DateTimeImmutable|null Parsed UTC datetime, or null if the input is empty or malformed.
 */
function sadanalytics_parse_utc_datetime( $value ) {
	if ( empty( $value ) || ! is_string( $value ) ) {
		return null;
	}
	try {
		return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	} catch ( Exception $e ) {
		return null;
	}
}

/**
 * Encode an optional metadata array into JSON for storage in a LONGTEXT column.
 *
 * Returns null when the input is empty, the existing string when it's already
 * JSON-encoded, and the encoded form when it's an array. Used by every model
 * with a `metadata` column.
 *
 * @since 1.0.0
 * @param mixed $value Array, JSON string, or null.
 * @return string|null Encoded JSON, or null when the source was empty.
 */
function sadanalytics_encode_metadata( $value ) {
	if ( empty( $value ) ) {
		return null;
	}
	if ( is_array( $value ) ) {
		return wp_json_encode( $value );
	}
	return (string) $value;
}

/**
 * Decode a metadata JSON column into an associative array.
 *
 * @since 1.0.0
 * @param string|null $value Stored JSON value.
 * @return array Decoded array, or empty array on null/invalid input.
 */
function sadanalytics_decode_metadata( $value ) {
	if ( empty( $value ) || ! is_string( $value ) ) {
		return array();
	}
	$decoded = json_decode( $value, true );
	return is_array( $decoded ) ? $decoded : array();
}

/**
 * Extract a deduplicated, non-empty list of one column from a list of records.
 *
 * Replaces the `array_filter( array_unique( array_column( ... ) ) )` triplet
 * repeated across the four models.
 *
 * @since 1.0.0
 * @param array  $records Row arrays.
 * @param string $key     Column to extract.
 * @return array Numeric-indexed list of unique, truthy values.
 */
function sadanalytics_extract_unique( array $records, $key ) {
	return array_values( array_unique( array_filter( array_column( $records, $key ) ) ) );
}

/**
 * Build a URL to a tab/panel inside the SadAnalytics settings page.
 *
 * Centralises the construction of `admin.php?page=…-settings#sadanalytics-panel-…`
 * URLs that the activator, admin, and view layers previously hand-wrote.
 *
 * @since 1.0.0
 * @param string $panel Hash anchor (without the leading `#`).
 * @return string Admin URL ready for esc_url().
 */
function sadanalytics_settings_url( $panel = '' ) {
	// SadAnalytics_Admin defines the canonical slug; depending on it here keeps the
	// slug literal in exactly one place.
	$slug = class_exists( 'SadAnalytics_Admin' ) ? SadAnalytics_Admin::SETTINGS_SLUG : 'sad-subscription-analytics-settings';
	$url  = admin_url( 'admin.php?page=' . $slug );
	if ( '' !== $panel ) {
		$url .= '#sadanalytics-panel-' . sanitize_html_class( $panel );
	}
	return $url;
}

/**
 * Build the URL to the SadAnalytics Dashboard (the top-level admin page).
 *
 * Sibling of {@see sadanalytics_settings_url()}; keeps the dashboard slug literal in one
 * place rather than hand-writing `admin.php?page=…` at each call site.
 *
 * @since 1.0.0
 * @return string Admin URL ready for esc_url().
 */
function sadanalytics_dashboard_url() {
	$slug = class_exists( 'SadAnalytics_Admin' ) ? SadAnalytics_Admin::PAGE_SLUG : 'sad-subscription-analytics';
	return admin_url( 'admin.php?page=' . $slug );
}

/**
 * Canonical monthly-amount normalization (cents). Single source for native and
 * detected subscriptions so identical subs never differ by source (B11).
 *
 * Day cycles use 365/12 (not 30) to match the historical native formula.
 * Integer arithmetic only; multiply before dividing.
 *
 * @since 1.1.0
 * @param int    $amount         Per-cycle amount in cents.
 * @param string $interval_unit  'day' | 'week' | 'month' | 'year'.
 * @param int    $interval_count Units per billing cycle.
 * @return int Monthly amount in cents.
 */
function sadanalytics_monthly_amount( $amount, $interval_unit, $interval_count = 1 ) {
	$interval_count = (int) $interval_count;
	if ( $interval_count <= 0 || '' === (string) $interval_unit ) {
		return 0;
	}
	$amount = (int) $amount;
	switch ( $interval_unit ) {
		case 'day':
			return (int) round( $amount * 365 / ( 12 * $interval_count ) );
		case 'week':
			return (int) round( $amount * 52 / ( 12 * $interval_count ) );
		case 'month':
			return (int) round( $amount / $interval_count );
		case 'year':
			return (int) round( $amount / ( 12 * $interval_count ) );
		default:
			return 0;
	}
}

/**
 * Render a comparison delta caption reusing the dashboard `.sadanalytics-delta` component.
 *
 * Renders the absolute + relative change between a current and baseline value,
 * favorable-direction aware (a metric where "up" is good, like MRR, vs one where
 * "down" is good, like churn). A null current or baseline renders an EMPTY,
 * CSS-hidden placeholder (no visible text, never a fake 0%) so a metric with no
 * baseline yet (e.g. a fresh install with no prior-month history) simply shows
 * nothing; the placeholder keeps its data-sadanalytics-delta hook so a later basis change
 * can still populate it. When `key` is non-empty,
 * the outer span carries a `data-sadanalytics-delta` attribute so AJAX fragment swaps
 * (comparable-periods Tasks 2.3/2.4/3.3/4.x) can locate and replace this exact
 * caption without re-rendering the whole panel. This is the single render path
 * for every delta caption on the dashboard, so first-paint and AJAX-refreshed
 * fragments can never drift from one another.
 *
 * @since 1.2.24
 * @since 1.3.0 An empty basis_label adds nothing after the change (it used to
 *              leave a trailing space). The Dashboard passes none: it shows the
 *              comparison dates once, beside each "Compare to" dropdown.
 * @since 1.3.5 `is_rate` prints the change of a rate in percentage points.
 * @param array $args {
 *     @type int|null $current     Current-period value (cents for currency, basis points for a rate, raw count otherwise).
 *     @type int|null $baseline    Baseline-period value to compare against.
 *     @type bool     $is_currency Whether to format the absolute change via sadanalytics_format_currency().
 *     @type bool     $is_rate     Whether the values are rates in basis points. The change then reads
 *                                 "-3.0 percentage points", with no relative change after it: a second
 *                                 percentage of something else would only confuse.
 *     @type bool     $good_up     Whether an increase is favorable (controls .up/.down class only).
 *     @type string   $currency    ISO 4217 currency code; defaults to sadanalytics_get_majority_currency().
 *     @type string   $basis_label Trailing caption, e.g. "vs last month".
 *     @type string   $key         Optional AJAX fragment-swap hook name.
 * }
 * @return string Fully-escaped HTML `<span class="sadanalytics-delta ...">...</span>`.
 */
function sadanalytics_render_delta( array $args ) {
	$current     = isset( $args['current'] ) ? $args['current'] : null;
	$baseline    = isset( $args['baseline'] ) ? $args['baseline'] : null;
	$is_currency = ! empty( $args['is_currency'] );
	$is_rate     = ! empty( $args['is_rate'] );
	$good_up     = ! empty( $args['good_up'] );
	$currency    = isset( $args['currency'] ) ? (string) $args['currency'] : sadanalytics_get_majority_currency();
	$basis_label = isset( $args['basis_label'] ) ? (string) $args['basis_label'] : '';
	$hook        = isset( $args['key'] ) && '' !== $args['key'] ? ' data-sadanalytics-delta="' . esc_attr( (string) $args['key'] ) . '"' : '';

	if ( null === $current || null === $baseline ) {
		// No baseline yet: render an EMPTY placeholder (hidden via CSS .sadanalytics-delta-none)
		// rather than visible text. It keeps its data-sadanalytics-delta hook so a later
		// "Compare to" basis change can still swap a real delta into this slot.
		return '<span class="sadanalytics-delta sadanalytics-delta-none"' . $hook . '></span>';
	}

	$basis_html = '' === $basis_label ? '' : ' ' . esc_html( $basis_label );

	$current  = (int) $current;
	$baseline = (int) $baseline;
	$diff     = $current - $baseline;
	if ( $is_rate ) {
		// To the tenth of a point that is printed, so a smaller change is shown
		// as no change rather than as an arrow beside "-0.0".
		$diff = (int) round( $diff / 10 ) * 10;
	}
	$up   = $diff > 0;
	$sign = 0 === $diff ? '' : ( $up ? '+' : '-' );

	if ( $is_rate ) {
		$inner = esc_html( sprintf(
			/* translators: %s: the change of a percentage, with its sign and one decimal, e.g. "-3.0" when 85.0% became 82.0%. */
			__( '%s percentage points', 'sad-subscription-analytics' ),
			$sign . number_format_i18n( abs( $diff ) / 100, 1 )
		) );
	} else {
		$abs   = $is_currency ? sadanalytics_format_currency( abs( $diff ), $currency ) : number_format_i18n( abs( $diff ) );
		$pct   = ( 0 === $baseline ) ? '' : number_format_i18n( abs( $diff ) / abs( $baseline ) * 100, 1 ) . '%';
		$inner = $sign . esc_html( $abs ) . ( '' !== $pct ? ' (' . esc_html( $pct ) . ')' : '' );
	}

	if ( 0 === $diff ) {
		return '<span class="sadanalytics-delta sadanalytics-flat"' . $hook . '>&middot; ' . $inner . $basis_html . '</span>';
	}
	$favorable = $good_up ? $up : ! $up;
	$cls       = $favorable ? 'sadanalytics-up' : 'sadanalytics-down';
	$arrow     = $up ? '&#9650;' : '&#9660;';
	return '<span class="sadanalytics-delta ' . esc_attr( $cls ) . '"' . $hook . '><span class="sadanalytics-arw">' . $arrow . '</span> ' . $inner . $basis_html . '</span>';
}

/**
 * Render the "ahead of / behind your MRR target" gap caption for the Dashboard hero.
 *
 * NOT built on sadanalytics_render_delta(): that component's copy shape is "+X (Y%)"
 * with an optional caption, which cannot express "X below your Y target." — and giving this
 * caption a `data-sadanalytics-delta` hook would enrol it in the hero's compare-basis
 * AJAX swap loop, silently clobbering it on every basis change. So this helper
 * reuses ONLY the `.sadanalytics-delta.sadanalytics-up` / `.sadanalytics-delta.sadanalytics-down` CSS state classes (same visual
 * language, correct meaning) and carries its own `data-sadanalytics-target-gap` hook,
 * which the compare-basis JS never touches. Do not "simplify" this back into
 * sadanalytics_render_delta() — the copy and the hook both need to stay independent.
 *
 * A target of 0 (or less) means "no target set" and renders nothing at all —
 * this is also how a user clears a previously-set target.
 *
 * @since 1.2.30
 * @param int    $mrr_cents    Current MRR in cents.
 * @param int    $target_cents Target MRR in cents; 0 (or less) = unset.
 * @param string $currency     ISO 4217 currency code for formatting.
 * @return string Fully-escaped `<span class="sadanalytics-delta sadanalytics-up|sadanalytics-down" data-sadanalytics-target-gap>...</span>`, or '' when no target is set.
 */
function sadanalytics_render_target_gap( $mrr_cents, $target_cents, $currency ) {
	$mrr_cents    = (int) $mrr_cents;
	$target_cents = (int) $target_cents;

	if ( $target_cents <= 0 ) {
		return '';
	}

	$target_fmt = sadanalytics_format_currency( $target_cents, $currency );
	$diff       = $mrr_cents - $target_cents;

	if ( 0 === $diff ) {
		$text = sprintf(
			/* translators: %s: formatted target MRR amount. */
			__( 'You are at your %s target.', 'sad-subscription-analytics' ),
			$target_fmt
		);
		return '<span class="sadanalytics-delta sadanalytics-up" data-sadanalytics-target-gap>' . esc_html( $text ) . '</span>';
	}

	$abs_fmt = sadanalytics_format_currency( abs( $diff ), $currency );
	$cls     = ( $diff > 0 ) ? 'sadanalytics-up' : 'sadanalytics-down';
	$text    = ( $diff > 0 )
		? sprintf(
			/* translators: 1: formatted amount above target. 2: formatted target MRR amount. */
			__( '%1$s above your %2$s target.', 'sad-subscription-analytics' ),
			$abs_fmt,
			$target_fmt
		)
		: sprintf(
			/* translators: 1: formatted amount below target. 2: formatted target MRR amount. */
			__( '%1$s below your %2$s target.', 'sad-subscription-analytics' ),
			$abs_fmt,
			$target_fmt
		);

	return '<span class="sadanalytics-delta ' . esc_attr( $cls ) . '" data-sadanalytics-target-gap>' . esc_html( $text ) . '</span>';
}

/**
 * Write the target-MRR selection into a settings array.
 *
 * Single source for every writer (the Settings form, the hero-modal save
 * endpoint, and Task 18's onboarding persist) so the `target_mrr` key can
 * never drift between them — the same shape as sadanalytics_apply_trial_roles_to_settings().
 * Does not persist; the caller owns the update_option() call.
 *
 * @since 1.2.30
 * @param array $settings Current settings array.
 * @param int   $cents    Target MRR in cents; 0 clears the target. Non-negative
 *                        by contract; the absint() below is a backstop, NOT a
 *                        duplicate of a caller-side cast. No caller absint()s
 *                        any more, which this line claimed until the gate.
 * @return array Settings with target_mrr applied.
 */
function sadanalytics_apply_target_mrr_to_settings( array $settings, $cents ) {
	$settings['target_mrr'] = absint( $cents );
	return $settings;
}

/**
 * Persist the target-MRR selection into the sadanalytics_settings option.
 *
 * Owns the targeted read-merge-write around sadanalytics_apply_target_mrr_to_settings()
 * so the hero-modal endpoint and the onboarding persist share ONE copy of the
 * option boilerplate (the applier alone was shared before; the read-merge-write
 * around it was duplicated). Deliberately does NOT run the settings-save
 * reschedule / sadanalytics_save_settings_data path: this is a targeted single-key write.
 *
 * @since 1.2.30
 * @param int $cents Target MRR in cents; 0 clears the target.
 * @return void
 */
function sadanalytics_persist_target_mrr( $cents ) {
	$settings = get_option( SadAnalytics_Core::OPTION_SETTINGS, array() );
	if ( ! is_array( $settings ) ) {
		$settings = array();
	}
	$settings = sadanalytics_apply_target_mrr_to_settings( $settings, $cents );
	update_option( SadAnalytics_Core::OPTION_SETTINGS, $settings );
}

/**
 * Format a cents amount as a plain machine-parseable input prefill.
 *
 * The exact inverse of sadanalytics_amount_to_cents(), and it derives its scale from the
 * same sadanalytics_currency_decimals() rule, so the two cannot disagree: whatever this
 * renders, that function parses back to the identical cent value.
 *
 * Single source for the money inputs this plugin PREFILLS -- the three target-MRR
 * editors (Settings > General, the hero target modal and, since 1.3.5, the
 * onboarding step) -- so they agree on formatting. sadanalytics_amount_to_cents() is
 * their ingress rule; this is their egress rule.
 * NOT for read-only display: use sadanalytics_format_currency()
 * (locale-aware, symbol-prefixed) for anything the user does not edit.
 *
 * No thousands separator, deliberately. The value is re-parsed by the SAME
 * format rule on the way back in, and a localised separator would not survive it.
 *
 * ⚠ $currency IS REQUIRED. An optional parameter defaulting to a two-decimal
 * assumption is how this function was currency-blind in the first place: a
 * correctly stored ¥2000 rendered as "20", and saving that form back destroyed
 * 99% of the value.
 *
 * @since 1.2.30
 * @since 1.2.34 Currency-aware, and $currency is required.
 * @param int    $cents    Amount in the currency's smallest unit.
 * @param string $currency ISO 4217 code (any case).
 * @return string Dot-decimal value with no thousands separator.
 */
function sadanalytics_cents_to_input_value( $cents, $currency ) {
	return number_format(
		(int) $cents / sadanalytics_currency_divisor( $currency ),
		sadanalytics_currency_decimals( $currency ),
		'.',
		''
	);
}

/**
 * Resolve a cache-busting version string for a plugin asset.
 *
 * Returns the asset's last-modified time so browsers refetch CSS/JS whenever the
 * file actually changes — during development and across releases alike — rather
 * than relying on a hand-bumped SADANALYTICS_VERSION. Falls back to SADANALYTICS_VERSION when the
 * file cannot be found. Results are cached per request.
 *
 * @since 1.0.0
 * @param string $relative_path Asset path relative to the plugin directory,
 *                              e.g. 'assets/css/admin-shell.css'.
 * @return string Version string for the $ver argument of
 *                wp_enqueue_style() / wp_enqueue_script().
 */
function sadanalytics_asset_version( $relative_path ) {
	static $cache = array();
	if ( ! array_key_exists( $relative_path, $cache ) ) {
		$full                    = SADANALYTICS_PLUGIN_DIR . $relative_path;
		$mtime                   = file_exists( $full ) ? filemtime( $full ) : false;
		$cache[ $relative_path ] = false !== $mtime ? (string) $mtime : SADANALYTICS_VERSION;
	}
	return $cache[ $relative_path ];
}

/**
 * The pricing page on sadanalytics.com.
 *
 * Single filterable source for the link, so it lives in one place instead of
 * being duplicated as a class constant wherever it is linked.
 *
 * @since 1.3.0
 * @return string Absolute URL to the pricing page.
 */
function sadanalytics_pro_url() {
	return (string) apply_filters( 'sadanalytics_pro_url', 'https://sadanalytics.com/pricing/' );
}
