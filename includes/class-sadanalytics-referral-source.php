<?php
/**
 * Admin-managed customer referral-source list.
 *
 * @package Sad_Subscription_Analytics
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Referral_Source
 *
 * Owner-entered "where did this customer come from" attribute. The admin
 * maintains a short list of allowed values (Instagram, word of mouth, etc.)
 * in Settings; each customer can be assigned exactly one value from that
 * list via the drawer (a later feature). This class owns the list option
 * (read/write/sanitize) only -- it does not touch the per-customer column,
 * which lives on SadAnalytics_Model_Customer / wp_sadanalytics_customers.referral_source.
 *
 * All-static, mirroring SadAnalytics_Connector_Registry / SadAnalytics_Onboarding_State.
 *
 * IMPORTANT -- the OPTION row is NOT guaranteed to exist. It is seeded via
 * add_option() only in SadAnalytics_Activator::activate() (a fresh install, or a
 * manual reactivate). A site that upgrades in place via ensure_schema()
 * (the normal production path -- SadAnalytics_Activator::ensure_schema() runs only
 * create_tables() + run_migrations(), never activate()) gets the new
 * wp_sadanalytics_customers.referral_source column but NEVER gets this option row
 * created. The list having a natural, harmless default means this is fine
 * by design, PROVIDED every consumer goes through get_list() rather than a
 * raw get_option( self::OPTION ) call. get_list() is therefore the ONLY
 * supported read path -- it treats "option absent" as "use defaults()",
 * which is exactly correct on an in-place-upgraded site with no admin
 * customisation yet. Any future Settings UI (Task 13/14) MUST read through
 * get_list(), never get_option( SadAnalytics_Referral_Source::OPTION ) directly, or
 * it will read false/an empty list on every production site that upgraded
 * in place rather than reactivated.
 *
 * @since 1.2.30
 */
class SadAnalytics_Referral_Source {

	/**
	 * Option storing the admin-managed list of allowed referral-source values.
	 * Registered in SadAnalytics_Data_Keys::OPTIONS for uninstall cleanup. NOT
	 * guaranteed to exist -- see the class docblock. Never read directly;
	 * always go through get_list().
	 *
	 * @since 1.2.30
	 * @var string
	 */
	const OPTION = 'sadanalytics_referral_sources';

	/**
	 * Sentinel value meaning "no referral source recorded" -- used by report
	 * filters (Task 14) to distinguish "unset" from a real list value. Never
	 * itself a valid list entry.
	 *
	 * @since 1.2.30
	 * @var string
	 */
	const NONE_SENTINEL = '__none';

	/**
	 * URL query param for the Customers report's referral-source filter chip
	 * (Task 14). Mirrors the SadAnalytics_Trial_Source::URL_PARAM pattern.
	 *
	 * @since 1.2.30
	 * @var string
	 */
	const URL_PARAM = 'referral';

	/**
	 * Hard cap on the number of entries kept by sanitize_list().
	 *
	 * @since 1.2.30
	 * @var int
	 */
	const MAX_ENTRIES = 50;

	/**
	 * Hard cap on the length (chars) of a single entry kept by sanitize_list().
	 *
	 * @since 1.2.30
	 * @var int
	 */
	const MAX_LENGTH = 100;

	/**
	 * Default referral-source list. Seeded into the option on a fresh
	 * activation (SadAnalytics_Activator::activate()), and also the live fallback
	 * get_list() returns whenever the option row does not exist -- which is
	 * the normal state on any site that upgraded in place rather than
	 * reactivated (see the class docblock). Treat this as the "no admin
	 * customisation yet" list, not merely a one-time seed value.
	 *
	 * @since 1.2.30
	 * @return string[] Translated default source labels.
	 */
	public static function defaults() {
		return array(
			__( 'Instagram', 'sad-subscription-analytics' ),
			__( 'Word of mouth', 'sad-subscription-analytics' ),
			__( 'Vendor referral', 'sad-subscription-analytics' ),
			__( 'Newsletter', 'sad-subscription-analytics' ),
			__( 'Google search', 'sad-subscription-analytics' ),
		);
	}

	/**
	 * Read the admin-managed source list, falling back to defaults() when the
	 * option is absent or was somehow stored as a non-array.
	 *
	 * This is the ONE supported way to read the list. The option row is only
	 * guaranteed to exist after a fresh activate() (see the class docblock);
	 * an in-place upgrade (the normal production path) never creates it, so
	 * "absent" is an expected, permanent steady state on many real sites, not
	 * a transient bootstrap gap. No consumer may call
	 * get_option( self::OPTION ) directly -- always call this instead.
	 *
	 * @since 1.2.30
	 * @return string[] Current list of allowed referral-source values.
	 */
	public static function get_list() {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) ) {
			return self::defaults();
		}
		return $stored;
	}

	/**
	 * Persist a sanitized source list.
	 *
	 * @since 1.2.30
	 * @param array $list Raw candidate list (typically from a Settings POST).
	 * @return void
	 */
	public static function set_list( array $list ) {
		$sanitized = self::sanitize_list( $list );
		update_option( self::OPTION, $sanitized );

		/**
		 * Fires after the admin-managed referral-source list is saved.
		 *
		 * Added @since 1.2.33: this was the only mutation path in the plugin with
		 * no action, against 37 sadanalytics_* actions on comparable paths and the binding
		 * "every meaningful transformation exposes a hook" rule.
		 *
		 * @since 1.2.33
		 * @param array $payload {
		 *     @type array $sources Sanitized source list as stored.
		 *     @type array $raw     The candidate list handed to set_list(), before dedupe,
		 *                          cap and sentinel removal. From the Settings save (1.3.0)
		 *                          each line is already sanitize_text_field()'d where the
		 *                          request is read.
		 * }
		 */
		do_action( 'sadanalytics_referral_sources_updated', array(
			'sources' => $sanitized,
			'raw'     => $list,
		) );
	}

	/**
	 * Pure: sanitize a raw candidate source list -- trim, sanitize_text_field()
	 * each entry, drop empties, dedupe case-insensitively (first occurrence's
	 * casing wins), then cap at MAX_ENTRIES entries of at most MAX_LENGTH chars.
	 *
	 * Also silently drops any entry that equals NONE_SENTINEL ('__none'),
	 * compared case-insensitively after trimming. That literal string is
	 * reserved: the Customers report's referral-source filter checks for it
	 * BEFORE its exact-match branch, treating it as "no referral source
	 * recorded" (a NULL/empty-string match), never as a literal stored value.
	 * If an admin were allowed to add '__none' as a real list entry and
	 * assign it to a customer, that customer would become permanently
	 * unreachable by any referral filter -- the sentinel branch does not
	 * match the literal stored string, and there is no way to request an
	 * exact match on it. Do not remove this guard without also removing the
	 * sentinel's special-cased handling in the report WHERE builder.
	 *
	 * @since 1.2.30
	 * @param array $raw Raw candidate list.
	 * @return string[] Sanitized, deduped, capped list.
	 */
	public static function sanitize_list( array $raw ) {
		$seen_lower = array();
		$clean      = array();

		foreach ( $raw as $value ) {
			$value = sanitize_text_field( trim( (string) $value ) );
			if ( '' === $value ) {
				continue;
			}
			if ( self::NONE_SENTINEL === strtolower( $value ) ) {
				continue;
			}
			// Characters, not bytes, on BOTH sides: the column is
			// referral_source VARCHAR(100) and MySQL's VARCHAR(n) counts
			// characters, so 100 characters is exactly what fits. A byte test
			// with a character cut (or the reverse) is incoherent.
			if ( mb_strlen( $value, 'UTF-8' ) > self::MAX_LENGTH ) {
				$value = mb_substr( $value, 0, self::MAX_LENGTH, 'UTF-8' );
			}
			$key = strtolower( $value );
			if ( isset( $seen_lower[ $key ] ) ) {
				continue;
			}
			$seen_lower[ $key ] = true;
			$clean[]            = $value;
			if ( count( $clean ) >= self::MAX_ENTRIES ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * Pure: whether $value may be assigned to a customer -- an exact
	 * (case-sensitive) match against the current allowed list.
	 *
	 * @since 1.2.30
	 * @param string $value Candidate referral-source value.
	 * @param array  $list  Allowed list (typically SadAnalytics_Referral_Source::get_list()).
	 * @return bool
	 */
	public static function is_assignable( $value, array $list ) {
		return in_array( $value, $list, true );
	}

	/**
	 * Assign (or clear, with '') a customer's referral source.
	 *
	 * The AJAX handler (SadAnalytics_Ajax_Handler::handle_save_customer_referral()) is a
	 * thin verified wrapper around this method -- all validation and the write
	 * itself live here so the logic is directly integration-testable without an
	 * exotic harness around an endpoint that calls exit (matches the
	 * SadAnalytics_Onboarding_Wizard::persist_trial_roles_onboarding() precedent).
	 *
	 * ⚠ THIS IS NO LONGER JUST A ROW WRITE. The action fired at the end reaches
	 * SadAnalytics_Metrics_Calculator::on_referral_changed(), which republishes the
	 * dashboard's referral-source metric synchronously -- 3 further SadAnalytics-table
	 * queries, on every success, including an idempotent re-save. Nothing in
	 * this body names that, so a reader who scopes cost from "the write itself
	 * lives here" gets it wrong. See docs/reference.md 9.5.
	 *
	 * @since 1.2.30
	 * @since 1.2.31 Returns WP_Error when no customer row matched.
	 * @since 1.2.34 Its action now has a core listener; see the note above.
	 * @param int    $customer_id Customer row id.
	 * @param string $value       A value from get_list(), or '' to clear.
	 * @return true|WP_Error
	 */
	public static function assign( int $customer_id, string $value ) {
		global $wpdb;
		if ( '' !== $value && ! self::is_assignable( $value, self::get_list() ) ) {
			return new WP_Error( 'sadanalytics_invalid_referral', __( 'Unknown referral source.', 'sad-subscription-analytics' ) );
		}
		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			SadAnalytics_DB_Helper::table( 'customers' ),
			array(
				'referral_source' => ( '' === $value ) ? null : $value,
				'updated_at'      => sadanalytics_now_utc(),
			),
			array( 'id' => $customer_id )
		);
		if ( false === $updated ) {
			return new WP_Error( 'sadanalytics_referral_write_failed', __( 'Could not save the referral source.', 'sad-subscription-analytics' ) );
		}
		if ( 0 === (int) $updated ) {
			// $wpdb->update() returns 0 both for "no such row" and for "row
			// found, values already identical". Only the first is an error, and
			// the return value cannot tell them apart, so probe once -- and only
			// on this branch, so the happy path keeps its 1-query cost.
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name comes from SadAnalytics_DB_Helper::table(); every value is a $wpdb->prepare() placeholder.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$exists = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM " . SadAnalytics_DB_Helper::table( 'customers' ) . " WHERE id = %d",
				$customer_id
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( null === $exists ) {
				return new WP_Error( 'sadanalytics_referral_no_customer', __( 'That customer could not be found.', 'sad-subscription-analytics' ) );
			}
		}

		/**
		 * Fires after a customer's referral source is assigned or cleared.
		 *
		 * Fires only on the success path — both WP_Error returns above exit before
		 * it, so a listener can trust the write actually landed. It DOES fire when
		 * the value was already identical (an idempotent re-save), because
		 * $wpdb->update() cannot distinguish that from "no change needed" and
		 * suppressing it would make the hook unreliable rather than precise.
		 *
		 * @since 1.2.33
		 * @param array $payload {
		 *     @type int    $customer_id     SadAnalytics customer row id.
		 *     @type string $referral_source The stored value; '' when cleared.
		 * }
		 */
		do_action( 'sadanalytics_customer_referral_changed', array(
			'customer_id'     => $customer_id,
			'referral_source' => $value,
		) );

		return true;
	}
}
