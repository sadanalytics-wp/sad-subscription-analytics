<?php
/**
 * Notice ID whitelist + dismissed-state lookup. The render path lives in
 * admin/views/partials/components/notice.php.
 *
 * The class ACCUMULATES IDs across phases; all_ids() is the enumeration and the
 * only place a total should ever be read from. This header used to carry a
 * count plus two forecasts, and all three had gone wrong without anyone editing
 * the file: the count no longer matched all_ids(), one forecast had already
 * shipped, and the other named an ID that exists nowhere in the plugin. A
 * prediction is a claim that ages on its own.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Notice
 *
 * Centralizes notice ID strings (whitelist) and reads dismissed-state from
 * SadAnalytics_User_Pref::META_KEY_DISMISSED_NOTICES. Render path lives in
 * admin/views/partials/components/notice.php (Phase 13 M3).
 *
 * @since 1.0.0
 */
class SadAnalytics_Notice {

	const ID_NOT_CONFIGURED      = 'not_configured';
	const ID_SYNC_FAILED         = 'sync_failed';
	const ID_MULTI_CURRENCY      = 'multi_currency';
	const ID_MRR_EXCLUDED        = 'mrr_excluded';
	const ID_REVIEW_PROMPT       = 'review_prompt';
	const ID_FIRST_SYNC_COMPLETE = 'first_sync_complete';

	/**
	 * Digest tab — no recipient address entered.
	 *
	 * @since 1.0.0
	 */
	const ID_DIGEST_NO_RECIPIENT = 'digest_no_recipient';

	/**
	 * Post-sync pipeline permanently failed at least one derived stage.
	 *
	 * ⚠ WHAT THE NOTICE MAY PROMISE IS ADJUDICATED IN
	 * SadAnalytics_Admin::post_sync_incomplete_message(), not here. This line used to add
	 * "will retry next sync", which was the same over-promise the notice text
	 * itself carried -- one claim in two files, so correcting either alone left
	 * it live.
	 *
	 * @since 1.1.0
	 */
	const ID_POST_SYNC_INCOMPLETE = 'post_sync_incomplete';

	/**
	 * WP-Cron is running well behind schedule, so background syncs and email
	 * reports may be delayed (typically a low-traffic site without a real cron).
	 *
	 * @since 1.1.0
	 */
	const ID_CRON_HEALTH = 'cron_health';

	/**
	 * Every recognised notice ID. Not a Phase 13 list -- several members
	 * post-date that phase, which is what this line said until the gate.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function all_ids() {
		return array(
			self::ID_NOT_CONFIGURED,
			self::ID_SYNC_FAILED,
			self::ID_MULTI_CURRENCY,
			self::ID_MRR_EXCLUDED,
			self::ID_REVIEW_PROMPT,
			self::ID_FIRST_SYNC_COMPLETE,
			self::ID_DIGEST_NO_RECIPIENT,
			self::ID_POST_SYNC_INCOMPLETE,
			self::ID_CRON_HEALTH,
		);
	}

	/**
	 * Pure: is this a recognized notice ID?
	 *
	 * @since 1.0.0
	 * @param string $notice_id
	 * @return bool
	 */
	public static function is_valid_id( $notice_id ) {
		return in_array( $notice_id, self::all_ids(), true );
	}

	/**
	 * Pure: has this notice been dismissed (given stored array)?
	 *
	 * @since 1.0.0
	 * @param mixed  $stored    Stored user-meta value.
	 * @param string $notice_id
	 * @return bool
	 */
	public static function is_dismissed_in( $stored, $notice_id ) {
		if ( ! is_array( $stored ) ) {
			return false;
		}
		return in_array( $notice_id, $stored, true );
	}

	/**
	 * Has this notice been dismissed by this user? (WP-touching wrapper.)
	 *
	 * @since 1.0.0
	 * @param string $notice_id
	 * @param int    $user_id
	 * @return bool
	 */
	public static function is_dismissed( $notice_id, $user_id ) {
		$stored = get_user_meta( (int) $user_id, SadAnalytics_User_Pref::META_KEY_DISMISSED_NOTICES, true );
		return self::is_dismissed_in( $stored, $notice_id );
	}
}
