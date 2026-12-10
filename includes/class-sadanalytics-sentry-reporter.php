<?php
/**
 * Opt-in Sentry error reporter (lightweight store-endpoint transport).
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Sentry_Reporter
 *
 * Sends captured errors to Sentry via a single wp_remote_post to the project's
 * store endpoint (honoring the wp_remote_* HTTP mandate -- no SDK dependency).
 * Only fires when the site owner has opted in AND a DSN is configured. Every
 * payload is PII-scrubbed before send. Fire-and-forget; the response is ignored.
 *
 * @since 1.1.0
 */
class SadAnalytics_Sentry_Reporter {

	/**
	 * Settings key for the opt-in toggle.
	 *
	 * Versions before 1.3.4 stored this setting under another key, which nothing
	 * reads now, so every site, one where reporting was on under an earlier version
	 * included, reports nothing until its owner turns reporting on again.
	 *
	 * @since 1.1.0
	 * @since 1.3.4 'error_reporting_opt_in' (was 'error_reporting_enabled').
	 */
	const SETTING_KEY = 'error_reporting_opt_in';

	/**
	 * Per-request cap on remote sends. An error storm captures the same error
	 * repeatedly; each report() would otherwise open a socket. The local store
	 * still records every occurrence (deduped by signature) -- this only bounds
	 * the reports sent to Sentry.
	 *
	 * @since 1.1.0
	 */
	const MAX_SENDS_PER_REQUEST = 10;

	/**
	 * Key-name substrings that mark a value as PII or a secret. Matched
	 * case-insensitively as substrings by is_sensitive_key(), so variants
	 * (customer_name, user_email, access_token, ip_address) are all redacted.
	 * Deliberately specific name variants (not bare 'name') so non-PII keys
	 * such as plan_name / product_name survive for debugging.
	 *
	 * @since 1.1.0
	 * @var string[]
	 */
	const SENSITIVE_KEY_TOKENS = array(
		'email',
		'password',
		'passwd',
		'secret',
		'token',
		'api_key',
		'apikey',
		'authorization',
		'phone',
		'address',
		'first_name',
		'last_name',
		'full_name',
		'display_name',
		'customer_name',
		'user_name',
		'username',
	);

	/**
	 * Re-entrancy guard so a send failure cannot recurse through the handler.
	 *
	 * @since 1.1.0
	 * @var bool
	 */
	private static $sending = false;

	/**
	 * Configured DSN (constant in the main plugin file, safe to embed).
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public static function dsn() {
		return defined( 'SADANALYTICS_SENTRY_DSN' ) ? (string) SADANALYTICS_SENTRY_DSN : '';
	}

	/**
	 * Pure: parse a Sentry DSN into its parts + a store URL.
	 *
	 * @since 1.1.0
	 * @param string $dsn DSN string.
	 * @return array|null { public_key, host, project_id, scheme, store_url } or null.
	 */
	public static function parse_dsn( $dsn ) {
		$dsn = (string) $dsn;
		if ( '' === $dsn ) {
			return null;
		}
		$parts = wp_parse_url( $dsn );
		if ( ! is_array( $parts ) || empty( $parts['user'] ) || empty( $parts['host'] ) || empty( $parts['path'] ) ) {
			return null;
		}
		$project_id = trim( $parts['path'], '/' );
		if ( '' === $project_id ) {
			return null;
		}
		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] : 'https';
		$host   = $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$host .= ':' . $parts['port'];
		}
		return array(
			'public_key' => $parts['user'],
			'host'       => $host,
			'project_id' => $project_id,
			'scheme'     => $scheme,
			'store_url'  => $scheme . '://' . $host . '/api/' . $project_id . '/store/',
		);
	}

	/**
	 * Pure: redact PII (emails, provider keys) from a payload recursively, and
	 * cut the plugin and WordPress install folders out of every string.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 Cuts the install folders (strip_server_paths()).
	 * @param mixed $value Payload (array or scalar).
	 * @return mixed Scrubbed payload.
	 */
	public static function scrub( $value ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				// Drop any key whose name signals PII or a secret, outright.
				if ( self::is_sensitive_key( (string) $k ) ) {
					$out[ $k ] = '[redacted]';
					continue;
				}
				$out[ $k ] = self::scrub( $v );
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			$value = self::strip_server_paths( $value );
			// Redact emails.
			$value = preg_replace( '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[redacted-email]', $value );
			// Redact Stripe-style secret/restricted keys, including the masked form
			// Stripe's own errors quote ("rk_test_****brBX"), and account ids.
			$value = preg_replace( '/\b[sr]k_(?:test|live)_[A-Za-z0-9*]+/', '[redacted-key]', $value );
			$value = preg_replace( '/\bacct_[A-Za-z0-9]+/', '[redacted-account]', $value );
			return $value;
		}
		return $value;
	}

	/**
	 * Pure: cut the plugin folder and the WordPress install folder out of a
	 * string, in each separator spelling. PHP's own messages and stack traces
	 * carry absolute paths, and those carry the host's account and folder names.
	 * Longest spelling first, so a folder is never broken by first cutting a
	 * shorter folder it starts with (the plugin folder sits inside the install).
	 * A folder that is only separators (WordPress at the filesystem root) is
	 * skipped, since cutting it would strip every slash.
	 *
	 * @since 1.3.0
	 * @param string $value String from a report.
	 * @return string
	 */
	private static function strip_server_paths( $value ) {
		$spellings = array();
		foreach ( array( defined( 'SADANALYTICS_PLUGIN_DIR' ) ? (string) SADANALYTICS_PLUGIN_DIR : '', defined( 'ABSPATH' ) ? (string) ABSPATH : '' ) as $dir ) {
			if ( '' === trim( $dir, '/\\' ) ) {
				continue;
			}
			$spellings[] = $dir;
			$spellings[] = str_replace( '\\', '/', $dir );
			$spellings[] = str_replace( '/', '\\', $dir );
		}
		$spellings = array_unique( $spellings );
		usort(
			$spellings,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		// str_replace() applies the search array in order, so the longest goes first.
		return str_replace( $spellings, '', $value );
	}

	/**
	 * Pure: whether a payload key name signals PII or a secret. Case-insensitive
	 * substring match against SENSITIVE_KEY_TOKENS, so a person's name/phone/etc.
	 * under any reasonably-named key is redacted even when its value is not
	 * email- or key-shaped (which the value regex would otherwise miss).
	 *
	 * @since 1.1.0
	 * @param string $key Array key.
	 * @return bool
	 */
	private static function is_sensitive_key( $key ) {
		$key_lc = strtolower( (string) $key );
		foreach ( self::SENSITIVE_KEY_TOKENS as $token ) {
			if ( false !== strpos( $key_lc, $token ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pure: enablement decision given a setting value + DSN.
	 *
	 * @since 1.1.0
	 * @param bool   $setting_enabled Opt-in toggle value.
	 * @param string $dsn             Configured DSN.
	 * @return bool
	 */
	public static function is_enabled_with( $setting_enabled, $dsn ) {
		return (bool) $setting_enabled && '' !== (string) $dsn;
	}

	/**
	 * Pure: whether the site owner has turned reporting on, given the stored
	 * settings. Only SETTING_KEY, saved on, counts; a setting never saved is off.
	 *
	 * @since 1.3.4
	 * @param mixed $settings The stored SadAnalytics_Core::OPTION_SETTINGS value.
	 * @return bool
	 */
	public static function opted_in( $settings ) {
		return is_array( $settings ) && ! empty( $settings[ self::SETTING_KEY ] );
	}

	/**
	 * Whether reporting is currently enabled (reads the live setting + DSN).
	 *
	 * @since 1.1.0
	 * @since 1.3.4 Reads the opt-in through opted_in(), with no default but off and
	 *              no per-request cache.
	 * @return bool
	 */
	public static function is_enabled() {
		return self::is_enabled_with( self::opted_in( get_option( SadAnalytics_Core::OPTION_SETTINGS, array() ) ), self::dsn() );
	}

	/**
	 * Pure: build a Sentry "store" event from a normalized record.
	 *
	 * @since 1.1.0
	 * @param array  $record    Normalized record (level, message, file, line, context).
	 * @param string $event_id  32-char hex event id.
	 * @param string $release   Release string (plugin version).
	 * @return array Scrubbed event payload.
	 */
	public static function build_event( array $record, $event_id, $release ) {
		$event = array(
			'event_id'  => $event_id,
			'timestamp' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'platform'  => 'php',
			'level'     => isset( $record['level'] ) ? (string) $record['level'] : 'error',
			'logger'    => 'sadanalytics',
			'release'   => (string) $release,
			'message'   => isset( $record['message'] ) ? (string) $record['message'] : '',
			'tags'      => array(
				'php_version' => PHP_VERSION,
			),
			'extra'     => array(
				'file'    => self::report_file_path( isset( $record['file'] ) ? (string) $record['file'] : '' ),
				'line'    => isset( $record['line'] ) ? (int) $record['line'] : 0,
				'context' => isset( $record['context'] ) ? $record['context'] : array(),
			),
		);
		return self::scrub( $event );
	}

	/**
	 * Pure: the file a report names, relative to the plugin directory, so the
	 * file field never carries the absolute server path (which holds the host's
	 * account and folder names). A path outside the plugin keeps only its file
	 * name. Paths inside message text are handled by strip_server_paths().
	 * Separators are normalised first: on Windows the two can differ.
	 *
	 * @since 1.3.0
	 * @param string $file Absolute path from the captured record.
	 * @return string
	 */
	private static function report_file_path( $file ) {
		$file = str_replace( '\\', '/', (string) $file );
		if ( '' === $file ) {
			return '';
		}
		$dir = defined( 'SADANALYTICS_PLUGIN_DIR' ) ? str_replace( '\\', '/', SADANALYTICS_PLUGIN_DIR ) : '';
		if ( '' !== $dir && 0 === strpos( $file, $dir ) ) {
			return substr( $file, strlen( $dir ) );
		}
		return basename( $file );
	}

	/**
	 * Send a captured record to Sentry, when enabled. Fire-and-forget.
	 *
	 * @since 1.1.0
	 * @param array $record Normalized record from SadAnalytics_Error_Handler::build_record().
	 * @return void
	 */
	public static function report( array $record ) {
		if ( self::$sending || ! self::is_enabled() ) {
			return;
		}

		static $sent_this_request = 0;
		if ( $sent_this_request >= self::MAX_SENDS_PER_REQUEST ) {
			return;
		}

		static $parsed = false; // false = not yet resolved.
		if ( false === $parsed ) {
			$parsed = self::parse_dsn( self::dsn() );
		}
		if ( null === $parsed ) {
			return;
		}

		self::$sending = true;

		try {
			$event_id = self::uuid4_hex();
			$release  = defined( 'SADANALYTICS_VERSION' ) ? SADANALYTICS_VERSION : '';
			$event    = self::build_event( $record, $event_id, $release );

			$auth = sprintf(
				'Sentry sentry_version=7, sentry_client=sadanalytics/%s, sentry_key=%s',
				$release,
				$parsed['public_key']
			);

			$sent_this_request++;
			wp_remote_post(
				$parsed['store_url'],
				array(
					// Deliberately short: the opt-in error report is sent without waiting; 5s max worker hold.
					'timeout'  => 5,
					'blocking' => false, // fire-and-forget; do not block the request.
					'headers'  => array(
						'Content-Type'  => 'application/json',
						'X-Sentry-Auth' => $auth,
					),
					'body'     => wp_json_encode( $event ),
				)
			);
		} finally {
			self::$sending = false;
		}
	}

	/**
	 * Pure: a 32-char hex (UUID4 without dashes) for the Sentry event id.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public static function uuid4_hex() {
		$bytes    = function_exists( 'random_bytes' ) ? random_bytes( 16 ) : pack( 'N4', wp_rand(), wp_rand(), wp_rand(), wp_rand() );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		return bin2hex( $bytes );
	}
}
