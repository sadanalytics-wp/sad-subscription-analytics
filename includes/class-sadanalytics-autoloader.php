<?php
/**
 * Autoloader for SadAnalytics classes.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Autoloader
 *
 * Handles autoloading of plugin classes following a WordPress-compatible naming convention.
 *
 * Class-to-file rules:
 *   SadAnalytics_Foo_Bar            → class-sadanalytics-foo-bar.php
 *   SadAnalytics_Foo_Bar_Interface  → interface-sadanalytics-foo-bar.php  (_Interface suffix stripped)
 *
 * Directory is resolved by matching the longest known class prefix:
 *   SadAnalytics_Admin_*    → admin/
 *   SadAnalytics_Provider_* → includes/providers/
 *   SadAnalytics_Sync_*     → includes/sync/
 *   SadAnalytics_Model_*    → includes/models/
 *   SadAnalytics_*          → includes/  (fallback)
 */
class SadAnalytics_Autoloader {

	/**
	 * Directory mappings for class prefixes (most-specific first).
	 * Classes that match none of these prefixes fall back to 'includes/' via the
	 * pre-assigned default in autoload(). The bare 'SadAnalytics' entry is intentionally
	 * omitted here — the default assignment handles it.
	 *
	 * @var array
	 */
	private static $directories = array(
		// SadAnalytics_Admin_* classes live in admin/ directory.
		'SadAnalytics_Admin'    => 'admin',
		'SadAnalytics_Provider' => 'includes/providers',
		'SadAnalytics_Sync'     => 'includes/sync',
		'SadAnalytics_Model'    => 'includes/models',
	);

	/**
	 * Initialize the autoloader.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function init() {
		spl_autoload_register( array( __CLASS__, 'autoload' ) );
	}

	/**
	 * Autoload a class.
	 *
	 * @since 1.0.0
	 * @param string $class_name The name of the class to load.
	 * @return void
	 */
	public static function autoload( $class_name ) {
		// Only handle SadAnalytics_ prefixed classes.
		if ( strpos( $class_name, 'SadAnalytics_' ) !== 0 ) {
			return;
		}

		// Determine the directory based on class prefix.
		// Default 'includes' serves as the fallback for all bare SadAnalytics_* classes.
		$directory = 'includes';
		foreach ( self::$directories as $prefix => $dir ) {
			if ( strpos( $class_name, $prefix ) === 0 ) {
				$directory = $dir;
				break;
			}
		}

		// Convert class name to file name.
		$file_name = self::class_to_filename( $class_name );
		$file_path = SADANALYTICS_PLUGIN_DIR . $directory . '/' . $file_name;

		if ( file_exists( $file_path ) ) {
			require_once $file_path;
		}
	}

	/**
	 * Convert a class name to a file name.
	 *
	 * Classes ending with _Interface use the interface- file prefix and have
	 * the suffix stripped, following WordPress file-naming conventions:
	 *   SadAnalytics_Provider_Interface → interface-sadanalytics-provider.php
	 *
	 * All other classes use the class- prefix:
	 *   SadAnalytics_Provider_Base   → class-sadanalytics-provider-base.php
	 *   SadAnalytics_Provider_Stripe → class-sadanalytics-provider-stripe.php
	 *
	 * @since 1.0.0
	 * @param string $class_name The class name.
	 * @return string The file name.
	 */
	private static function class_to_filename( $class_name ) {
		// PHP-conventional _Interface suffix → interface- file prefix.
		if ( substr( $class_name, -10 ) === '_Interface' ) {
			$base = substr( $class_name, 0, -10 );
			return 'interface-' . strtolower( str_replace( '_', '-', $base ) ) . '.php';
		}

		return 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';
	}

}
