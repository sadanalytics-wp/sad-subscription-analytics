<?php
/**
 * Exempted-accounts list: an option-backed set of exact, lowercase email
 * addresses. This file owns reading it (get_list()), validating,
 * deduplicating, capping and storing it (sanitize_list(), set_list()), and
 * deleting every customer it names, and everything attached to them
 * (purge()).
 *
 * purge() has exactly two callers: SadAnalytics_Ajax_Handler::handle_save_settings(),
 * which calls purge( 0 ) right after storing the list, and
 * SadAnalytics_Sync_Manager::run_post_sync_prelude(), which calls purge( $provider_id )
 * after the fetch and before the detect stage is scheduled. There is no
 * is_exempt() single-email check. The design was archived when the work merged:
 * docs/archived/specs/2026-09-04-exempt-accounts-and-multi-status-filter-design.md
 * -- archived is outdated by definition, so read docs/reference.md §1.1 for what
 * this class actually does and the spec only for why.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.2.38
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Exempt_Accounts
 *
 * @since 1.2.38
 */
class SadAnalytics_Exempt_Accounts {

	/**
	 * Option holding the lowercase email list.
	 *
	 * @since 1.2.38
	 * @var string
	 */
	const OPTION = 'sadanalytics_exempt_accounts';

	/**
	 * Most entries the option keeps.
	 *
	 * @since 1.2.38
	 * @var int
	 */
	const MAX_ENTRIES = 200;

	/**
	 * Longest email accepted (RFC 5321 path length).
	 *
	 * @since 1.2.38
	 * @var int
	 */
	const MAX_LENGTH = 254;

	/**
	 * The stored list.
	 *
	 * @since 1.2.38
	 * @return string[] Lowercase emails.
	 */
	public static function get_list() {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? array_values( array_map( 'strval', $stored ) ) : array();
	}

	/**
	 * Sanitise and store the list.
	 *
	 * @since 1.2.38
	 * @param array $raw One entry per textarea line.
	 * @return array|WP_Error The stored list, or the sanitiser's error (nothing stored).
	 */
	public static function set_list( array $raw ) {
		$clean = self::sanitize_list( $raw );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		update_option( self::OPTION, $clean );
		/**
		 * Fires after the exempted-accounts list is stored.
		 *
		 * @since 1.2.38
		 * @param array $payload { emails: string[] }.
		 */
		do_action( 'sadanalytics_exempt_accounts_updated', array( 'emails' => $clean ) );
		return $clean;
	}

	/**
	 * Trim, lowercase, drop blanks, dedupe, validate, cap. Pure except for the
	 * calls to core sanitize_text_field() and is_email(), both stubbed for the
	 * pure suite in tests/bootstrap.php.
	 *
	 * A line that is not an email, or is too long, rejects the WHOLE list:
	 * dropping it quietly is how a typo would keep a test account in.
	 *
	 * @since 1.2.38
	 * @param array $raw One entry per line, in textarea order.
	 * @return array|WP_Error Clean lowercase emails, or a WP_Error with data
	 *                        { line: int, value: string }: sadanalytics_exempt_line_too_long
	 *                        when the line exceeds MAX_LENGTH, sadanalytics_exempt_invalid_line
	 *                        when it is not an email.
	 */
	public static function sanitize_list( array $raw ) {
		$clean = array();
		$seen  = array();
		$line  = 0;
		foreach ( $raw as $value ) {
			$line++;
			$value = sanitize_text_field( trim( (string) $value ) );
			if ( '' === $value ) {
				continue;
			}
			$value = strtolower( $value );
			if ( mb_strlen( $value, 'UTF-8' ) > self::MAX_LENGTH ) {
				return new WP_Error(
					'sadanalytics_exempt_line_too_long',
					sprintf(
						/* translators: 1: line number, 2: the maximum length allowed */
						__( 'Line %1$d is too long (the limit is %2$d characters).', 'sad-subscription-analytics' ),
						$line,
						self::MAX_LENGTH
					),
					array(
						'line'  => $line,
						'value' => $value,
					)
				);
			}
			if ( ! is_email( $value ) ) {
				return new WP_Error(
					'sadanalytics_exempt_invalid_line',
					sprintf(
						/* translators: 1: line number, 2: the text on that line */
						__( 'Line %1$d is not an email address: %2$s', 'sad-subscription-analytics' ),
						$line,
						$value
					),
					array(
						'line'  => $line,
						'value' => $value,
					)
				);
			}
			if ( isset( $seen[ $value ] ) ) {
				continue;
			}
			$seen[ $value ] = true;
			$clean[]        = $value;
			if ( count( $clean ) >= self::MAX_ENTRIES ) {
				break;
			}
		}
		return $clean;
	}

	/**
	 * Remove every customer on the list, and everything attached to them.
	 *
	 * The first per-customer delete in the tree: SadAnalytics_Privacy::erase()
	 * anonymises a customer's email, name and metadata in place and deletes
	 * nothing; SadAnalytics_Model_Customer::prune_no_activity() deletes a customer only
	 * when no attached row exists. This method deletes the customer and every
	 * attached row unconditionally.
	 *
	 * Deletes, inside one transaction and in this order: subscription events
	 * (by subscription), payments, invoices, pattern ignores, subscriptions,
	 * customers. Guest rows (customer_id = 0) are never touched. An empty list
	 * returns 0 without a query.
	 *
	 * Does not clear SadAnalytics_Model_Pattern_Ignore's per-request cache:
	 * SadAnalytics_Model_Pattern_Ignore exposes no public invalidation method, only a
	 * private one that insert() calls for its own provider. A caller that reads
	 * find_signatures() again in the same request after purge() may still see
	 * an ignore row this method just deleted.
	 *
	 * @since 1.2.38
	 * @param int $provider_id One provider, or 0 for all.
	 * @return int|WP_Error Customers removed.
	 */
	public static function purge( $provider_id = 0 ) {
		$emails = self::get_list();
		if ( empty( $emails ) ) {
			return 0;
		}
		$provider_id = (int) $provider_id;
		$matched     = self::customer_ids_for_list( $emails, $provider_id );
		if ( is_wp_error( $matched ) ) {
			return $matched;
		}
		if ( empty( $matched ) ) {
			return 0;
		}
		$ids    = array_keys( $matched );
		$result = SadAnalytics_DB_Helper::transaction(
			function () use ( $ids ) {
				return self::delete_customers( $ids );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		/**
		 * Fires after exempted accounts were removed.
		 *
		 * customer_ids and emails are a correlated pair -- the customers that
		 * actually matched and were deleted, not the whole configured list.
		 *
		 * @since 1.2.38
		 * @param array $payload     { customer_ids: int[], emails: string[] }.
		 * @param int   $provider_id The provider purged, or 0 for all.
		 */
		do_action( 'sadanalytics_exempt_accounts_purged', array( 'customer_ids' => $ids, 'emails' => array_values( $matched ) ), $provider_id );
		return count( $ids );
	}

	/**
	 * Customer id => stored email for every row matching the list.
	 *
	 * The comparison forces `COLLATE utf8mb4_unicode_ci` into the IN clause,
	 * so case-insensitive matching is guaranteed regardless of the column's own
	 * collation on the target site. No index is lost to it, because the column has
	 * none; SadAnalytics_User_Matcher::match_all() has one to keep. LOWER() remains
	 * avoided, per house rule.
	 *
	 * ⚠⚠ THAT COLLATION IS A PRE-FILTER, NOT THE MATCH, and the PHP pass below
	 * is what makes the match exact. `utf8mb4_unicode_ci` is a full Unicode
	 * collation: as well as case, it ignores accents and width, and it expands
	 * German sharp s to `ss`. Measured on this MySQL before the PHP pass
	 * existed: with `jose@x.example` on the list, a customer stored as
	 * `josé@x.example` was deleted too and purge() returned 2 where 1 was
	 * intended; `straße`/`strasse` behaved the same way. The feature's decision
	 * is exact emails only, no fuzzy matching, and the consequence of getting
	 * it wrong is an irreversible cascade delete that also runs unattended in
	 * the sync prelude. The SQL is kept because it is the only thing that makes
	 * case-insensitivity independent of the target column's collation; the
	 * filter narrows what it returns back to exact.
	 *
	 * ⚠ BOTH SIDES ARE NORMALISED WITH strtolower(), THE SAME FUNCTION
	 * sanitize_list() STORED THE LIST WITH, so the two can never drift.
	 * strtolower() is byte-oriented, which does not matter here and the reason
	 * is worth recording: core is_email() -- which sanitize_list() gates every
	 * entry on -- restricts the local part to
	 * `[a-zA-Z0-9!#$%&'*+/=?^_`{|}~.-]` and each domain label to `[a-z0-9-]`,
	 * so a non-ASCII address can never enter the option at all. On ASCII,
	 * strtolower() and mb_strtolower() are identical. Using mb_strtolower() on
	 * the row side only would put a DIFFERENT function on the two sides, which
	 * is the drift this note exists to prevent, and would buy nothing: a
	 * row-side `JOSÉ@` lowercases to `josé@`, which is still not an address the
	 * ASCII-only list can hold.
	 *
	 * ⚠ AND THE FILTER IS STRICTER THAN THE SQL IN ONE MORE WAY, WHICH IS
	 * DELIBERATE. utf8mb4_unicode_ci is a PAD SPACE collation, so a row stored
	 * as "jose@x.example " (trailing space) satisfies the IN clause; the filter
	 * does not trim, so it is then rejected and that customer is NOT purged.
	 * A stored address is whatever the provider's API returned -- the model
	 * writes customers' email through unchanged -- so a padded row is data
	 * noise rather than a different person, and an admin would probably expect
	 * it gone. It is left failing CLOSED on purpose: this method's output feeds
	 * an irreversible cascade delete, and of the two ways to be wrong about a
	 * space, not deleting is the one that can be corrected afterwards.
	 *
	 * wp_sadanalytics_customers carries no index on email -- only PRIMARY(id),
	 * uk_customer(provider_id, provider_customer_id), provider_id,
	 * wp_user_id and idx_referral_source exist -- so this is a full table
	 * scan. Accepted rather than indexed: the list is capped at MAX_ENTRIES
	 * (200), and purge() runs once per settings save and once per provider
	 * per sync, not per row. Adding an index is a schema change (a
	 * SADANALYTICS_DB_VERSION bump and a run_migrations() guard) and is out of scope
	 * here.
	 *
	 * @since 1.2.38
	 * @param string[] $emails      Lowercase emails.
	 * @param int      $provider_id One provider, or 0 for all.
	 * @return array<int,string>|WP_Error Matched customer id => stored email,
	 *                                    or a WP_Error on a database failure.
	 *                                    An empty array means the list was
	 *                                    non-empty but nothing matched.
	 */
	private static function customer_ids_for_list( array $emails, $provider_id ) {
		global $wpdb;
		$table = SadAnalytics_DB_Helper::table( 'customers' );
		if ( $provider_id > 0 ) {
			$args = array_values( array_merge( array( $table ), $emails, array( $provider_id ) ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, email FROM %i WHERE id > 0 AND email COLLATE utf8mb4_unicode_ci IN (' . implode( ', ', array_fill( 0, count( $emails ), '%s' ) ) . ') AND provider_id = %d', $args ), ARRAY_A );
		} else {
			$args = array_values( array_merge( array( $table ), $emails ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, email FROM %i WHERE id > 0 AND email COLLATE utf8mb4_unicode_ci IN (' . implode( ', ', array_fill( 0, count( $emails ), '%s' ) ) . ')', $args ), ARRAY_A );
		}
		// Captured into a local immediately, never re-read after: __() below runs
		// the gettext filters, and a callback there (a translation plugin's, say)
		// can run a query, which resets $wpdb->last_error to '' before the
		// sprintf() below would otherwise read it. This comment used to blame
		// SadAnalytics_Error_Handler writing an early-translation notice to the error
		// store; the handler records only errors raised in SadAnalytics' own files, and
		// WordPress raises that notice from its own.
		$last_error = (string) $wpdb->last_error;
		if ( '' !== $last_error ) {
			return new WP_Error(
				'sadanalytics_exempt_lookup_failed',
				sprintf(
					/* translators: %s: MySQL error message. */
					__( 'Failed to look up exempted-account customers: %s', 'sad-subscription-analytics' ),
					$last_error
				)
			);
		}
		// The exact match. See the ⚠⚠ note on this method: the SQL above is a
		// pre-filter whose collation also ignores accents, width and sharp-s
		// expansion, so every row it returns is re-checked here against the
		// stored list. strtolower() is applied to BOTH sides -- sanitize_list()
		// stored the list with it, and re-applying it to the list rather than
		// trusting the option keeps one function responsible for the whole
		// comparison.
		$allowed = array();
		foreach ( $emails as $email ) {
			$allowed[ strtolower( (string) $email ) ] = true;
		}
		$matched = array();
		foreach ( (array) $rows as $row ) {
			$email = (string) $row['email'];
			if ( ! isset( $allowed[ strtolower( $email ) ] ) ) {
				continue;
			}
			$matched[ (int) $row['id'] ] = $email;
		}
		return $matched;
	}

	/**
	 * The six deletes, in dependency order. Runs inside transaction().
	 *
	 * @since 1.2.38
	 * @param int[] $ids Customer ids.
	 * @return true|WP_Error
	 */
	private static function delete_customers( array $ids ) {
		global $wpdb;
		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );

		// The events first, through their subscription: they carry no customer_id.
		$args = array_values( array_merge( array( SadAnalytics_DB_Helper::table( 'subscription_events' ), $subs ), $ids ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( false === $wpdb->query( $wpdb->prepare( 'DELETE e FROM %i e INNER JOIN %i s ON s.id = e.subscription_id WHERE s.customer_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $args ) ) ) {
			return self::purge_failure( 'subscription events' );
		}

		// Then the other five, in this order: label => array( table, the column holding the customer id ).
		$deletes = array(
			'payments'        => array( SadAnalytics_DB_Helper::table( 'payments' ), 'customer_id' ),
			'invoices'        => array( SadAnalytics_DB_Helper::table( 'invoices' ), 'customer_id' ),
			'pattern ignores' => array( SadAnalytics_DB_Helper::table( 'pattern_ignores' ), 'customer_id' ),
			'subscriptions'   => array( $subs, 'customer_id' ),
			'customers'       => array( SadAnalytics_DB_Helper::table( 'customers' ), 'id' ),
		);
		foreach ( $deletes as $label => $target ) {
			$args = array_values( array_merge( $target, $ids ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE %i IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $args ) ) ) {
				return self::purge_failure( $label );
			}
		}
		return true;
	}

	/**
	 * The purge's error for the delete that just failed, carrying MySQL's message.
	 *
	 * Call it straight after the failed query: it reads $wpdb->last_error into a
	 * local before anything else, for the reason given in customer_ids_for_list()
	 * (__() can run a query that resets it).
	 *
	 * @since 1.3.2
	 * @param string $label Which table's rows failed to delete.
	 * @return WP_Error
	 */
	private static function purge_failure( $label ) {
		global $wpdb;
		$last_error = (string) $wpdb->last_error;
		return new WP_Error(
			'sadanalytics_exempt_purge_failed',
			sprintf(
				/* translators: 1: which table's rows failed to delete, 2: MySQL error message. */
				__( 'Failed to remove exempted-account %1$s: %2$s', 'sad-subscription-analytics' ),
				$label,
				$last_error
			)
		);
	}
}
