<?php
/**
 * WordPress user matcher.
 *
 * @package Sad_Subscription_Analytics
 */
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL here interpolates only table names (SadAnalytics_DB_Helper::table() and core tables, from $wpdb->prefix) and fixed fragments built from class constants; every value is a $wpdb->prepare() placeholder.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_User_Matcher
 *
 * Bulk-matches provider customer emails to WordPress user accounts.
 * Uses a single multi-table UPDATE — no PHP loops, no per-row queries.
 *
 * Matching is always by email (case-insensitive via COLLATE utf8mb4_unicode_ci).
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
	 * Match all unmatched customers to WordPress users by email address.
	 *
	 * Performs a single UPDATE … INNER JOIN against wp_users. Only rows where
	 * wp_user_id IS NULL are touched — already-matched rows are skipped,
	 * making the method fully idempotent. Rows where user_match_source = 'manual'
	 * are also excluded to protect admin-confirmed links.
	 *
	 * The JOIN uses an explicit COLLATE utf8mb4_unicode_ci clause so that
	 * case-insensitive matching is guaranteed regardless of the column collation
	 * on the target site, while still allowing MySQL to use the index on
	 * wp_users.user_email. LOWER() is intentionally avoided — it prevents index
	 * usage and causes full table scans on large user tables.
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
	 * @param int|null $provider_id Optional. Scope match to a single provider row ID.
	 *                              Null (default) matches across all providers.
	 * @return int Number of customer rows newly matched.
	 */
	public function match_all( ?int $provider_id = null ): int {
		global $wpdb;

		$now = sadanalytics_now_utc();

		if ( null !== $provider_id ) {
			$rows = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"UPDATE " . SadAnalytics_DB_Helper::table( 'customers' ) . " c
					 INNER JOIN {$wpdb->users} u
					     ON c.email = u.user_email COLLATE utf8mb4_unicode_ci
					 SET c.wp_user_id          = u.ID,
					     c.user_match_source   = %s,
					     c.updated_at          = %s
					 WHERE c.wp_user_id IS NULL
					   AND ( c.user_match_source IS NULL OR c.user_match_source != %s )
					   AND c.email IS NOT NULL
					   AND c.email != ''
					   AND c.provider_id = %d",
					self::SOURCE_EMAIL,
					$now,
					self::SOURCE_MANUAL,
					$provider_id
				)
			);
		} else {
			$rows = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"UPDATE " . SadAnalytics_DB_Helper::table( 'customers' ) . " c
					 INNER JOIN {$wpdb->users} u
					     ON c.email = u.user_email COLLATE utf8mb4_unicode_ci
					 SET c.wp_user_id          = u.ID,
					     c.user_match_source   = %s,
					     c.updated_at          = %s
					 WHERE c.wp_user_id IS NULL
					   AND ( c.user_match_source IS NULL OR c.user_match_source != %s )
					   AND c.email IS NOT NULL
					   AND c.email != ''",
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
}
