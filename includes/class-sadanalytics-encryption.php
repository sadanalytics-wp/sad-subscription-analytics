<?php
/**
 * Encryption helper.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Encryption
 *
 * AES-256-GCM (AEAD) encryption backed by a key derived from WordPress auth salts.
 * All provider API credentials are encrypted through this class before being
 * written to the database, so plaintext secrets never appear in stored rows.
 *
 * GCM provides authenticated encryption: the 16-byte tag attached to each
 * ciphertext detects tampering and prevents padding-oracle attacks that
 * unauthenticated CBC mode is vulnerable to.
 *
 * Stored layout: base64( iv [12 bytes] ‖ tag [16 bytes] ‖ ciphertext [N bytes] ).
 *
 * Key derivation: HMAC-SHA-256( message: AUTH_KEY, key: SECURE_AUTH_KEY ) → 32 bytes.
 * This ties encryption to the specific WordPress installation, which means:
 * - Credentials encrypted here cannot be decrypted on a different WordPress install.
 * - Rotating wp-config.php salts renders stored credentials unreadable; re-connect required.
 *
 * Always call is_secure() before encrypting to verify that real auth salts are defined.
 *
 * @since 1.0.0
 */
class SadAnalytics_Encryption {

	/**
	 * Cipher method — AES-256 in Galois/Counter Mode (AEAD).
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const CIPHER = 'aes-256-gcm';

	/**
	 * GCM initialisation vector length. NIST SP 800-38D recommends 96 bits
	 * (12 bytes) for performance and security.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const IV_LENGTH = 12;

	/**
	 * Authentication tag length in bytes. 16 is the maximum and matches the
	 * security level of AES-256.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const TAG_LENGTH = 16;

	/**
	 * Key length in bytes for AES-256. encrypt() and decrypt() refuse any other
	 * length: openssl pads a short key with zero bytes instead of failing.
	 *
	 * @since 1.3.0
	 * @var int
	 */
	const KEY_LENGTH = 32;

	/**
	 * Encrypt a plaintext string.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Refuses when no 32-byte key is available.
	 * @param string $plaintext Value to encrypt.
	 * @return string|WP_Error Base64-encoded ( IV ‖ tag ‖ ciphertext ), or WP_Error on failure.
	 */
	public function encrypt( string $plaintext ) {
		$key = $this->get_key();
		if ( self::KEY_LENGTH !== strlen( $key ) ) {
			return new WP_Error( 'sadanalytics_encryption_failed', __( 'Encryption failed: no encryption key is available.', 'sad-subscription-analytics' ) );
		}

		// random_bytes() throws on entropy failure; openssl_random_pseudo_bytes()
		// can silently return weak bytes without setting the (unchecked) strong flag.
		try {
			$iv = random_bytes( self::IV_LENGTH );
		} catch ( \Exception $e ) {
			return new WP_Error( 'sadanalytics_encryption_failed', __( 'Encryption failed: insufficient entropy.', 'sad-subscription-analytics' ) );
		}

		$tag        = '';
		$ciphertext = openssl_encrypt( $plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH );

		if ( false === $ciphertext ) {
			return new WP_Error( 'sadanalytics_encryption_failed', __( 'Encryption failed.', 'sad-subscription-analytics' ) );
		}

		return base64_encode( $iv . $tag . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a previously encrypted string.
	 *
	 * Verifies the authentication tag — corrupted or tampered ciphertext
	 * returns WP_Error rather than producing a garbled plaintext.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Refuses when no 32-byte key is available.
	 * @param string $ciphertext Base64-encoded ( IV ‖ tag ‖ ciphertext ).
	 * @return string|WP_Error Decrypted plaintext, or WP_Error on failure.
	 */
	public function decrypt( string $ciphertext ) {
		$key = $this->get_key();
		if ( self::KEY_LENGTH !== strlen( $key ) ) {
			return new WP_Error( 'sadanalytics_decryption_failed', __( 'Decryption failed: no encryption key is available.', 'sad-subscription-analytics' ) );
		}
		$raw = base64_decode( $ciphertext, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $raw ) {
			return new WP_Error( 'sadanalytics_decryption_failed', __( 'Decryption failed: invalid ciphertext.', 'sad-subscription-analytics' ) );
		}

		// Use strict less-than so empty-plaintext round-trip (iv + tag + 0-byte
		// ciphertext = exactly $min_length raw bytes) succeeds. GCM permits
		// zero-length ciphertext; the tag still authenticates the IV + empty input.
		$min_length = self::IV_LENGTH + self::TAG_LENGTH;
		if ( strlen( $raw ) < $min_length ) {
			return new WP_Error( 'sadanalytics_decryption_failed', __( 'Decryption failed: ciphertext too short.', 'sad-subscription-analytics' ) );
		}

		$iv        = substr( $raw, 0, self::IV_LENGTH );
		$tag       = substr( $raw, self::IV_LENGTH, self::TAG_LENGTH );
		$encrypted = substr( $raw, $min_length );
		$plaintext = openssl_decrypt( $encrypted, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag );

		return ( false === $plaintext )
			? new WP_Error( 'sadanalytics_decryption_failed', __( 'Decryption failed: authentication tag mismatch.', 'sad-subscription-analytics' ) )
			: $plaintext;
	}

	/**
	 * Check whether real WordPress auth salts are available.
	 *
	 * Returns false when AUTH_KEY or SECURE_AUTH_KEY are missing or still hold
	 * the WordPress installer placeholder. The connect handler calls this before
	 * saving any credentials so that encryption is never silently weak.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function is_secure(): bool {
		// This is the literal string WordPress installs write into wp-config.php
		// as a placeholder when salts are not yet configured.
		$placeholder = 'put your unique phrase here';

		if ( ! defined( 'AUTH_KEY' ) || strncmp( AUTH_KEY, $placeholder, strlen( $placeholder ) ) === 0 ) {
			return false;
		}

		if ( ! defined( 'SECURE_AUTH_KEY' ) || strncmp( SECURE_AUTH_KEY, $placeholder, strlen( $placeholder ) ) === 0 ) {
			return false;
		}

		return true;
	}

	/**
	 * Derive a 32-byte encryption key from WordPress auth salts.
	 *
	 * Returns an empty string when constants are missing. openssl would pad it
	 * with zero bytes rather than fail, so encrypt() and decrypt() check the
	 * length themselves and return WP_Error.
	 *
	 * Result is cached per request; inputs (auth salts + filter return value)
	 * cannot change within one PHP request.
	 *
	 * @since 1.0.0
	 * @return string 32-byte binary key, or empty string when salts are unavailable.
	 */
	private function get_key(): string {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}

		if ( ! defined( 'AUTH_KEY' ) || ! defined( 'SECURE_AUTH_KEY' ) ) {
			$cached = ''; // encrypt()/decrypt() refuse it rather than use a known weak key.
			return $cached;
		}

		$derived = hash_hmac( 'sha256', AUTH_KEY, SECURE_AUTH_KEY, true );

		/**
		 * Filters the encryption key derived from WordPress auth salts.
		 *
		 * Use this filter to supply a key from an external key-management service
		 * rather than the auth-salt derivation. The return value MUST be exactly
		 * 32 bytes (256 bits) of binary data. Runtime guard below silently falls
		 * back to the auth-salt-derived key when the filter returns the wrong
		 * length, so a misconfigured filter does not break encryption entirely.
		 *
		 * @since 1.0.0
		 * @param string $derived 32-byte binary key. Filter return value must also be 32 bytes.
		 */
		$filtered = (string) apply_filters( 'sadanalytics_encryption_key', $derived );

		if ( self::KEY_LENGTH !== strlen( $filtered ) ) {
			sadanalytics_debug_log( sprintf( 'sadanalytics_encryption_key filter returned %d bytes; expected %d. Falling back to auth-salt-derived key.', strlen( $filtered ), self::KEY_LENGTH ) );
			$cached = $derived;
		} else {
			$cached = $filtered;
		}
		return $cached;
	}
}
