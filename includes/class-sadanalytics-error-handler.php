<?php
/**
 * Plugin-wide error-isolation layer.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Error_Handler
 *
 * Installs a set_error_handler + register_shutdown_function net scoped to SadAnalytics
 * files (other plugins' and core errors are not recorded; every error goes on
 * to the handler it replaced when there was one, else to PHP's own handling),
 * and exposes
 * capture() / capture_message() for the try/catch wrappers at every SadAnalytics entry
 * point. Every captured record fans out to SadAnalytics_Error_Store (DB grouping) and
 * SadAnalytics_Sentry_Reporter (remote) when those classes exist. Never echoes -- it
 * cooperates with WordPress's own fatal protection (WSOD).
 *
 * @since 1.1.0
 */
class SadAnalytics_Error_Handler {

	/**
	 * Fatal error bitmask used by the shutdown net.
	 *
	 * @since 1.1.0
	 */
	const FATAL_MASK = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;

	/**
	 * A copy of the level wp_debug_mode() sets in wp-includes/load.php when
	 * WP_DEBUG is off. records_level() holds the rule that uses it. The
	 * strict-standards level is left out on purpose: PHP 8.4 deprecates its
	 * constant, and WordPress's own mask does not name it.
	 *
	 * @since 1.3.2
	 */
	const PRODUCTION_LEVELS = E_CORE_ERROR | E_CORE_WARNING | E_COMPILE_ERROR | E_ERROR | E_WARNING | E_PARSE | E_USER_ERROR | E_USER_WARNING | E_RECOVERABLE_ERROR;

	/**
	 * Guard against capturing errors raised by our own capture path.
	 *
	 * @since 1.1.0
	 * @var bool
	 */
	private static $in_capture = false;

	/**
	 * Whether init() has run (idempotent).
	 *
	 * @since 1.1.0
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * The error handler init() replaced, or null when there was none.
	 * handle_error() hands every error on to it, so a debugging tool that
	 * registered before SadAnalytics keeps seeing the site's errors. Every level goes on:
	 * PHP does not report the level mask the handler was registered with, so one
	 * registered for fewer levels now also receives the others.
	 *
	 * @since 1.3.0
	 * @var callable|null
	 */
	private static $previous_handler = null;

	/**
	 * Install the error net. Called FIRST in SadAnalytics_Core::init_hooks() so it is in
	 * place before any other SadAnalytics code can throw.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 Keeps the handler it replaces, for handle_error() to call.
	 * @return void
	 */
	public static function init() {
		if ( self::$booted ) {
			return;
		}
		self::$booted           = true;
		self::$previous_handler = set_error_handler( array( __CLASS__, 'handle_error' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- records SadAnalytics-origin errors only and hands every error on to the handler it replaced.
		register_shutdown_function( array( __CLASS__, 'handle_shutdown' ) );
	}

	/**
	 * Plugin scope directory (cached). Pure boundary for is_sadanalytics_file().
	 *
	 * @since 1.1.0
	 * @return string
	 */
	private static function scope_dir() {
		return defined( 'SADANALYTICS_PLUGIN_DIR' ) ? SADANALYTICS_PLUGIN_DIR : '';
	}

	/**
	 * Pure: does this file path belong to the SadAnalytics plugin?
	 *
	 * @since 1.1.0
	 * @param string      $file File path from the error/exception.
	 * @param string|null $dir  Scope dir (defaults to SADANALYTICS_PLUGIN_DIR; injectable for tests).
	 * @return bool
	 */
	public static function is_sadanalytics_file( $file, $dir = null ) {
		$dir = ( null === $dir ) ? self::scope_dir() : $dir;
		if ( '' === $dir || ! is_string( $file ) || '' === $file ) {
			return false;
		}
		return 0 === strpos( $file, $dir );
	}

	/**
	 * Pure: is this error number a fatal type?
	 *
	 * @since 1.1.0
	 * @param int $errno PHP error level.
	 * @return bool
	 */
	public static function is_fatal_type( $errno ) {
		return (bool) ( $errno & self::FATAL_MASK );
	}

	/**
	 * Pure: assemble a normalized record array.
	 *
	 * @since 1.1.0
	 * @param string $level   Severity: 'error' | 'warning' | 'notice'.
	 * @param string $message Error message.
	 * @param string $file    File path.
	 * @param int    $line    Line number.
	 * @param array  $context Extra context (scrubbed before remote send).
	 * @return array
	 */
	public static function build_record( $level, $message, $file, $line, array $context = array() ) {
		return array(
			'level'   => (string) $level,
			'message' => (string) $message,
			'file'    => (string) $file,
			'line'    => (int) $line,
			'context' => $context,
		);
	}

	/**
	 * Map a PHP error level constant to a SadAnalytics severity label.
	 *
	 * @since 1.1.0
	 * @param int $errno PHP error level.
	 * @return string
	 */
	private static function level_label( $errno ) {
		if ( self::is_fatal_type( $errno ) ) {
			return 'error';
		}
		if ( $errno & ( E_WARNING | E_CORE_WARNING | E_COMPILE_WARNING | E_USER_WARNING | E_DEPRECATED | E_USER_DEPRECATED ) ) {
			return 'warning';
		}
		return 'notice';
	}

	/**
	 * Pure: is an error of this level recorded?
	 *
	 * Every level when WP_DEBUG is on; otherwise only the levels in
	 * PRODUCTION_LEVELS, so notices and deprecations stay out, as they do from
	 * WordPress's own reporting. It reads no PHP error level. No hook: this runs
	 * on every PHP error of every request, and an error raised inside a callback
	 * here would bypass this handler and reach PHP's own handling: the log, or
	 * the screen only with display_errors.
	 *
	 * @since 1.3.2
	 * @param int  $errno PHP error level.
	 * @param bool $debug Whether WP_DEBUG is on.
	 * @return bool
	 */
	public static function records_level( int $errno, bool $debug ): bool {
		return $debug || 0 !== ( self::PRODUCTION_LEVELS & $errno );
	}

	/**
	 * Non-fatal error handler. Records SadAnalytics-origin errors by the rule in
	 * records_level(), which reads no PHP error level, so a warning the @
	 * operator hides is recorded too, including one from the bundled libraries
	 * under the plugin folder, which use @ on purpose (is_sadanalytics_file() is
	 * a prefix test and covers vendor/). Then hands every error,
	 * SadAnalytics' or not, to the handler init() replaced and
	 * returns its answer unchanged: PHP runs its own handling only when a handler
	 * returns exactly false, so a null ("handled") must not become false. With no
	 * previous handler it returns false, so PHP's normal logging still runs.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 Calls the handler it replaced and returns its answer unchanged.
	 * @since 1.3.2 Records by WP_DEBUG and WordPress's production level, without reading the PHP error level.
	 * @param int    $errno   Error level.
	 * @param string $errstr  Message.
	 * @param string $errfile File.
	 * @param int    $errline Line.
	 * @return mixed The previous handler's return value as it gave it, or false
	 *               when there was none (do not suppress default handling).
	 */
	public static function handle_error( $errno, $errstr, $errfile = '', $errline = 0 ) {
		// The rule is in records_level(); the docblock above says what it means for @.
		if ( self::records_level( $errno, defined( 'WP_DEBUG' ) && WP_DEBUG ) && self::is_sadanalytics_file( $errfile ) ) {
			self::record( self::build_record( self::level_label( $errno ), $errstr, $errfile, $errline, array( 'context' => 'php_error' ) ) );
		}
		if ( null !== self::$previous_handler ) {
			return call_user_func( self::$previous_handler, $errno, $errstr, $errfile, $errline );
		}
		return false;
	}

	/**
	 * Shutdown net: capture a SadAnalytics-origin fatal so it lands in the store/Sentry.
	 * Does NOT echo -- WordPress fatal protection owns the user-facing surface.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public static function handle_shutdown() {
		$e = error_get_last();
		if ( ! is_array( $e ) || ! self::is_fatal_type( $e['type'] ) ) {
			return;
		}
		$file = isset( $e['file'] ) ? $e['file'] : '';
		if ( ! self::is_sadanalytics_file( $file ) ) {
			return;
		}
		self::record( self::build_record( 'error', isset( $e['message'] ) ? $e['message'] : '', $file, isset( $e['line'] ) ? $e['line'] : 0, array( 'context' => 'shutdown' ) ) );
	}

	/**
	 * Capture a caught Throwable from an entry-point try/catch wrapper.
	 *
	 * @since 1.1.0
	 * @param \Throwable $e       The caught throwable.
	 * @param array      $context Extra context (e.g. ['context'=>'ajax','action'=>'sadanalytics_x']).
	 * @return void
	 */
	public static function capture( $e, array $context = array() ) {
		self::record( self::build_record( 'error', $e->getMessage(), $e->getFile(), $e->getLine(), $context ) );
	}

	/**
	 * Capture a message unconditionally (independent of debug_mode). Used to
	 * surface provider/manual fetch failures that would otherwise be silent.
	 *
	 * @since 1.1.0
	 * @param string $message Message.
	 * @param array  $context Extra context.
	 * @param string $level   Severity label.
	 * @return void
	 */
	public static function capture_message( $message, array $context = array(), $level = 'warning' ) {
		self::record( self::build_record( $level, $message, '', 0, $context ) );
	}

	/**
	 * Fan a record out to the store + remote reporter. Re-entrancy guarded so a
	 * failure inside the store/reporter cannot recurse.
	 *
	 * @since 1.1.0
	 * @param array $record Normalized record from build_record().
	 * @return void
	 */
	private static function record( array $record ) {
		if ( self::$in_capture ) {
			return;
		}
		self::$in_capture = true;
		try {
			if ( class_exists( 'SadAnalytics_Error_Store' ) ) {
				SadAnalytics_Error_Store::record( $record );
			}
			if ( class_exists( 'SadAnalytics_Sentry_Reporter' ) ) {
				SadAnalytics_Sentry_Reporter::report( $record );
			}
		} catch ( \Throwable $inner ) {
			// Last-resort: never let the error pipeline throw. Swallow.
			// The $ignored assignment silences static-analysis "unused variable"
			// warnings on PHP 7.4, where catch-without-a-variable needs PHP 8.0+.
			$ignored = $inner;
		}
		self::$in_capture = false;
	}
}
