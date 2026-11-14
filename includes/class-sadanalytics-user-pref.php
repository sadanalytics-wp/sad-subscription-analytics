<?php
/**
 * User preference dispatch — 3 user-meta keys behind a single AJAX endpoint.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_User_Pref
 *
 * Two user-meta keys: sadanalytics_user_date_range, sadanalytics_user_dismissed_notices. Both
 * written through one AJAX endpoint (sadanalytics_save_user_pref) which whitelists
 * incoming pref_key values before writing to user-meta. No raw string
 * dispatch — KEY_* and META_KEY_* are class constants.
 *
 * @since 1.0.0
 */
class SadAnalytics_User_Pref {

	const KEY_DATE_RANGE         = 'date_range';
	const KEY_DISMISSED_NOTICES  = 'dismissed_notices';

	/**
	 * Onboarding "skip auto-open for this session" flag.
	 *
	 * Completion is derived live from site state (see SadAnalytics_Onboarding_State); this
	 * per-user flag only suppresses the wizard from auto-opening for the rest of
	 * the current login session. Cleared on wp_login. The header "Setup Wizard"
	 * link still reopens the wizard while it is set.
	 *
	 * @since 1.0.0
	 */
	const KEY_ONBOARDING_SKIPPED = 'onboarding_skipped';

	const META_KEY_DATE_RANGE         = 'sadanalytics_user_date_range';
	const META_KEY_DISMISSED_NOTICES  = 'sadanalytics_user_dismissed_notices';

	/**
	 * Meta key for the per-session onboarding-skip flag ('1' when skipped).
	 *
	 * @since 1.0.0
	 */
	const META_KEY_ONBOARDING_SKIPPED = 'sadanalytics_onboarding_skipped';

	/**
	 * All whitelisted pref_key values.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function all_keys() {
		return array(
			self::KEY_DATE_RANGE,
			self::KEY_DISMISSED_NOTICES,
			self::KEY_ONBOARDING_SKIPPED,
		);
	}

	/**
	 * Pure: is this a recognized pref_key?
	 *
	 * @since 1.0.0
	 * @param string $pref_key Incoming pref_key string from AJAX request.
	 * @return bool
	 */
	public static function is_valid_key( $pref_key ) {
		return in_array( $pref_key, self::all_keys(), true );
	}

	/**
	 * Pure: pref_key → corresponding user-meta key.
	 *
	 * @since 1.0.0
	 * @param string $pref_key Whitelisted pref_key.
	 * @return string Meta key, or empty string if pref_key is invalid.
	 */
	public static function meta_key_for( $pref_key ) {
		$map = array(
			self::KEY_DATE_RANGE          => self::META_KEY_DATE_RANGE,
			self::KEY_DISMISSED_NOTICES   => self::META_KEY_DISMISSED_NOTICES,
			self::KEY_ONBOARDING_SKIPPED  => self::META_KEY_ONBOARDING_SKIPPED,
		);
		return isset( $map[ $pref_key ] ) ? $map[ $pref_key ] : '';
	}

	/**
	 * Read a user preference (WP-touching).
	 *
	 * @since 1.1.0
	 * @param int    $user_id  WP user ID.
	 * @param string $pref_key One of KEY_*.
	 * @param mixed  $default  Returned when the pref is unset or the key is invalid.
	 * @return mixed Stored value, or $default.
	 */
	public static function get( $user_id, $pref_key, $default = null ) {
		$meta_key = self::meta_key_for( $pref_key );
		if ( '' === $meta_key ) {
			return $default;
		}
		$value = get_user_meta( (int) $user_id, $meta_key, true );
		return ( '' === $value || null === $value ) ? $default : $value;
	}

	/**
	 * Save a user preference (WP-touching wrapper).
	 *
	 * Validates the pref_key against the whitelist before writing. For the array
	 * pref value (KEY_DISMISSED_NOTICES) the array is stored as-is — caller is
	 * responsible for sanitization of array values.
	 *
	 * @since 1.0.0
	 * @param int    $user_id  WP user ID.
	 * @param string $pref_key One of KEY_*.
	 * @param mixed  $value    String for KEY_DATE_RANGE; array for KEY_DISMISSED_NOTICES.
	 * @return bool|WP_Error true on success, WP_Error on invalid key.
	 */
	public static function save( $user_id, $pref_key, $value ) {
		if ( ! self::is_valid_key( $pref_key ) ) {
			return new WP_Error(
				'sadanalytics_user_pref_invalid_key',
				sprintf(
					/* translators: %s: invalid pref key */
					__( 'Invalid user preference key: %s', 'sad-subscription-analytics' ),
					(string) $pref_key
				)
			);
		}

		$meta_key = self::meta_key_for( $pref_key );
		$updated  = update_user_meta( (int) $user_id, $meta_key, $value );

		// update_user_meta returns false when the value is unchanged; treat as success.
		return false !== $updated;
	}
}
