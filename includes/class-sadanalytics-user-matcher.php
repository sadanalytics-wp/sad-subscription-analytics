<?php
/**
 * WordPress user matcher.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_User_Matcher
 *
 * Bulk-matches provider customer emails to WordPress user accounts.
 * Uses a single multi-table UPDATE — no PHP loops, no per-row queries.
 *
 * Matching is always by email, ignoring case whatever the collation of wp_users.
 * Rows where user_match_source = 'manual' are never overwritten, preserving
 * admin-confirmed links set by the v1.1 manual-linking UI.
 *
 * @since 1.0.0
 */
class SadAnalytics_User_Matcher {

	/**
	 * Match source: automated email-equality match against wp_users.user_email.
	 *
	 * @since 1.0.0
	 */
	const SOURCE_EMAIL = 'email';

	/**
	 * Match source: admin-confirmed manual link (planned for v1.1).
	 * The automated matcher must never overwrite a row with this source.
	 *
	 * @since 1.0.0
	 */
	const SOURCE_MANUAL = 'manual';

	/**
	 * The collation the emails are compared in when wp_users.user_email's own cannot be
	 * used: it ignores case, and every server that has utf8mb4 has it.
	 *
	 * @since 1.3.5
	 */
	const FALLBACK_COLLATION = 'utf8mb4_unicode_ci';

	/**
	 * The collation the emails are compared in on SQLite (WordPress Playground), which has
	 * none of MySQL's, whatever name it reports. WordPress's own columns have this one there.
	 *
	 * @since 1.3.5
	 */
	const SQLITE_COLLATION = 'NOCASE';

	/**
	 * Match all unmatched customers to WordPress users by email address.
	 *
	 * Performs a single UPDATE … INNER JOIN against wp_users. Only rows where
	 * wp_user_id IS NULL are touched — already-matched rows are skipped,
	 * making the method fully idempotent. Rows where user_match_source = 'manual'
	 * are also excluded to protect admin-confirmed links.
	 *
	 * The JOIN names a collation, so that case is ignored whatever the columns'
	 * collations are, and names it on OUR side. On wp_users.user_email a COLLATE
	 * clause, like LOWER(), keeps the server from looking each email up in that
	 * column's index (MySQL 8.4 still can when the clause names the column's own
	 * collation, MariaDB 10.11 cannot), and every customer is then compared with
	 * every user. The collation is the column's own when that ignores case: see
	 * email_collation(). CONVERT() makes the clause valid whatever character set
	 * our table has; COLLATE accepts only a collation of its operand's.
	 *
	 * Not cursor-resumable, by decision rather than omission (Phase 3, spec
	 * L4/task 24). A sliced candidate SELECT was measured and rejected: it
	 * costs 2 queries per slice against 1 for the whole-table statement (e.g.
	 * ~500 replacing 1 at 50k customers), and worse, it never converges — the
	 * candidate predicate (has an email, no wp_user_id) selects most provider
	 * customers on a typical install, and an unmatched row is never mutated by
	 * a slice that finds no WordPress user for it. Every future sync would
	 * re-walk the whole table in slices, most of which match zero rows. The
	 * single INNER JOIN UPDATE stays; it self-heals on retry like any one-shot
	 * stage. See docs/reference.md for the recorded decision.
	 *
	 * @since 1.0.0
	 * @since 1.2.31 Docblock records why this stage stayed one-shot.
	 * @since 1.3.5  The collation is on our side of the JOIN, so the index on
	 *               wp_users.user_email is used.
	 * @param int|null $provider_id Optional. Scope match to a single provider row ID.
	 *                              Null (default) matches across all providers.
	 * @return int Number of customer rows newly matched.
	 */
	public function match_all( ?int $provider_id = null ): int {
		global $wpdb;

		$now       = sadanalytics_now_utc();
		$collation = self::email_collation();

		if ( null !== $provider_id ) {
			$rows = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"UPDATE %i c
					 INNER JOIN {$wpdb->users} u
					     ON CONVERT( c.email USING utf8mb4 ) COLLATE %i = u.user_email
					 SET c.wp_user_id          = u.ID,
					     c.user_match_source   = %s,
					     c.updated_at          = %s
					 WHERE c.wp_user_id IS NULL
					   AND ( c.user_match_source IS NULL OR c.user_match_source != %s )
					   AND c.email IS NOT NULL
					   AND c.email != ''
					   AND c.provider_id = %d",
					SadAnalytics_DB_Helper::table( 'customers' ),
					$collation,
					self::SOURCE_EMAIL,
					$now,
					self::SOURCE_MANUAL,
					$provider_id
				)
			);
		} else {
			$rows = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"UPDATE %i c
					 INNER JOIN {$wpdb->users} u
					     ON CONVERT( c.email USING utf8mb4 ) COLLATE %i = u.user_email
					 SET c.wp_user_id          = u.ID,
					     c.user_match_source   = %s,
					     c.updated_at          = %s
					 WHERE c.wp_user_id IS NULL
					   AND ( c.user_match_source IS NULL OR c.user_match_source != %s )
					   AND c.email IS NOT NULL
					   AND c.email != ''",
					SadAnalytics_DB_Helper::table( 'customers' ),
					$collation,
					self::SOURCE_EMAIL,
					$now,
					self::SOURCE_MANUAL
				)
			);
		}

		$matched_count = ( false === $rows ) ? 0 : (int) $rows;

		/**
		 * Fires after the user-matching UPDATE completes.
		 *
		 * Allows third-party code to react to newly matched customers — for example,
		 * triggering additional enrichment, sending a notification, or logging.
		 *
		 * @since 1.0.0
		 * @since 1.2.33 Payload reshaped from ( int, int|null ) to an assoc array.
		 * @param array    $payload {
		 *     @type int $matched_count Number of rows newly matched (0 = none found).
		 * }
		 * @param int|null $provider_id Provider scoped to, or null for all providers.
		 */
		do_action(
			'sadanalytics_user_matching_complete',
			array( 'matched_count' => $matched_count ),
			$provider_id
		);

		return $matched_count;
	}

	/**
	 * The collation to compare the emails in: the one of wp_users.user_email when it is
	 * a utf8mb4 collation that ignores case, so the column's index can be used, else
	 * FALLBACK_COLLATION, which ignores case on any column but reads every user for
	 * every customer. On SQLite it is SQLITE_COLLATION.
	 *
	 * The collations of one language are left to the fallback: some change which letters
	 * are equal. In utf8mb4_turkish_ci "I" is not "i", and in utf8mb4_lithuanian_ci
	 * "ryan" is "rian".
	 *
	 * SHOW COLUMNS, not information_schema: $wpdb->users may name its database too
	 * (CUSTOM_USER_TABLE).
	 *
	 * @since 1.3.5
	 * @return string
	 */
	private static function email_collation(): string {
		global $wpdb;

		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			return self::SQLITE_COLLATION;
		}

		$suppressed = $wpdb->suppress_errors();
		$column     = $wpdb->get_row( $wpdb->prepare( "SHOW FULL COLUMNS FROM {$wpdb->users} WHERE Field = %s", 'user_email' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->suppress_errors( $suppressed );

		$collation = (string) ( $column['Collation'] ?? '' );
		return preg_match( '/^utf8mb4_(general|unicode|unicode_520|0900|uca1400)(_nopad)?(_a[is])?_ci$/', $collation ) ? $collation : self::FALLBACK_COLLATION;
	}
}
