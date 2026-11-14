<?php
/**
 * Weekly email digest — cron handler, retry chain, reschedule.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Email_Digest
 *
 * All-static. Hooks the two cron callbacks (weekly recurring + one-shot retry)
 * and the update_option_sadanalytics_settings reschedule listener. send_digest() is the
 * shared entry point for both cron hooks.
 *
 * @since 1.0.0
 */
class SadAnalytics_Email_Digest {

	/**
	 * WP-Cron hook for the recurring weekly send.
	 *
	 * @since 1.0.0
	 */
	const CRON_HOOK = 'sadanalytics_weekly_digest';

	/**
	 * WP-Cron hook for one-shot retry invocations.
	 *
	 * @since 1.0.0
	 */
	const RETRY_CRON_HOOK = 'sadanalytics_weekly_digest_retry';

	/**
	 * Maximum wp_mail RETRY attempts before firing sadanalytics_digest_send_failed.
	 *
	 * ⚠ THE NAME IS ACCURATE AND THE SEND TOTAL STILL SURPRISES: THE DIGEST IS
	 * SENT 4 TIMES, not 3. handle_send_failure() pre-increments a counter that
	 * current_attempts() reports as 0 before the first send, then guards
	 * `$attempts > self::MAX_RETRIES`, so failures 1-3 each schedule a retry and
	 * the 4th gives up -- 1 send + 3 retries, matching RETRY_DELAYS' three keys
	 * (+1h / +4h / +24h). This bound really is a RETRY count; it is the SEND
	 * count that no name here states.
	 *
	 * ⚠ AND THE FAILURE PAYLOAD REPORTS THE RETRY COUNT UNDER A FIELD NAMED
	 * `attempts`: handle_send_failure() passes `$attempts - 1` to
	 * sadanalytics_digest_send_failed and to the debug log, so after 4 sends a reader of
	 * either sees 3. That is a MISLABEL, not two quantities each correctly
	 * measured -- an earlier wording here said "both are correct for what they
	 * measure", which reads as a design note and excuses it. The send count
	 * appears nowhere, and the same retry count appears a third time:
	 * sadanalytics_digest_sent carries `attempts => 0` on a first-try success. Nothing in
	 * the suite pins the total, so flipping this guard to `>=` stays green.
	 *
	 * ⚠ THIS IS ONE OF THREE CLASSES THAT BOUND A FAILING OPERATION WITH THE
	 * VALUE 3, AND NO TWO OF THEM MEAN THE SAME THING. What the other two mean
	 * is deliberately NOT restated here: the side-by-side adjudication of all
	 * three is the docblock on SadAnalytics_Post_Sync::MAX_ATTEMPTS_PER_STAGE, which is
	 * production code, so a reader of an installed plugin can follow the
	 * pointer. A summary here would be a fourth copy of a fact that already
	 * exists in two places, and copies drift one at a time. Read the guard,
	 * never the name.
	 *
	 * @since 1.0.0
	 */
	const MAX_RETRIES = 3;

	/**
	 * Concurrency lock transient TTL in seconds (15 minutes).
	 * Raised from 5 min to cover slow SMTP timeouts / TLS stalls.
	 *
	 * @since 1.0.0
	 */
	const LOCK_TTL_SECONDS = 900;

	/**
	 * Retry-state transient TTL in seconds (48 hours).
	 * Covers the full +1h / +4h / +24h retry chain (29 hours total) with margin.
	 *
	 * @since 1.0.0
	 */
	const RETRY_STATE_TTL = 172800;

	/**
	 * Transient key for retry state: { attempts: int, last_failure_at: string }.
	 *
	 * @since 1.0.0
	 */
	const RETRY_STATE_TRANSIENT = 'sadanalytics_digest_retry_state';

	/**
	 * Transient key for the per-send concurrency lock.
	 *
	 * @since 1.0.0
	 */
	const LOCK_TRANSIENT = 'sadanalytics_digest_lock';

	/**
	 * Associative retry delay map keyed by attempt number (1-indexed).
	 * Literal seconds — WP runtime constants (HOUR_IN_SECONDS) cannot appear in
	 * PHP 7.4 class constant expressions.
	 *
	 * @since 1.0.0
	 */
	const RETRY_DELAYS = array(
		1 => 3600,   // 1 hour
		2 => 14400,  // 4 hours
		3 => 86400,  // 24 hours
	);

	/**
	 * Register cron callbacks and the option-write reschedule listener.
	 *
	 * Called from SadAnalytics_Core::init_hooks() OUTSIDE is_admin() — cron callbacks
	 * fire on the server without an admin context.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function init(): void {
		add_action( self::CRON_HOOK,       array( __CLASS__, 'send_digest' ) );
		add_action( self::RETRY_CRON_HOOK, array( __CLASS__, 'send_digest' ) );

		/**
		 * Catches WP-CLI `wp option update sadanalytics_settings ...`, programmatic
		 * update_option() calls from other plugins, and any non-AJAX write path.
		 * The AJAX handle_save_settings path calls reschedule_if_changed() directly
		 * after update_option() to avoid double-reschedule in the same request.
		 */
		add_action( 'update_option_sadanalytics_settings', array( __CLASS__, 'on_settings_updated' ), 10, 2 );
	}

	/**
	 * Reschedule listener for non-AJAX settings writes.
	 *
	 * @since 1.0.0
	 * @param mixed $old Previous option value.
	 * @param mixed $new New option value.
	 * @return void
	 */
	public static function on_settings_updated( $old, $new ): void {
		if ( is_array( $old ) && is_array( $new ) ) {
			self::reschedule_if_changed( $old, $new );
		}
	}

	/**
	 * Compare digest schedule fields; clear and reschedule when any changed.
	 *
	 * Called from handle_save_settings (after update_option) AND from
	 * on_settings_updated (for WP-CLI / programmatic writes). Both paths
	 * converge here so the reschedule logic lives in exactly one place.
	 *
	 * @since 1.0.0
	 * @param array $old Previous settings array.
	 * @param array $new New settings array.
	 * @return void
	 */
	public static function reschedule_if_changed( array $old, array $new ): void {
		$day_changed     = ( ( $old['digest_day']  ?? '' ) !== ( $new['digest_day']  ?? '' ) );
		$hour_changed    = ( (int) ( $old['digest_hour'] ?? -1 ) !== (int) ( $new['digest_hour'] ?? -1 ) );
		$enabled_changed = ( (bool) ( $old['digest_enabled'] ?? false ) !== (bool) ( $new['digest_enabled'] ?? false ) );

		if ( ! $day_changed && ! $hour_changed && ! $enabled_changed ) {
			return;
		}

		wp_clear_scheduled_hook( self::CRON_HOOK );

		if ( ! empty( $new['digest_enabled'] ) && ! empty( $new['digest_day'] ) && isset( $new['digest_hour'] ) ) {
			$ts = self::next_event_timestamp( (int) $new['digest_day'], (int) $new['digest_hour'] );
			if ( $ts > time() ) {
				wp_schedule_event( $ts, 'weekly', self::CRON_HOOK );
			}
		}
	}

	/**
	 * Compute the Unix timestamp of the next occurrence of $day at $hour
	 * in the site's configured timezone.
	 *
	 * @since 1.0.0
	 * @param int $day  Day of week: 1 = Monday … 7 = Sunday.
	 * @param int $hour Hour of day: 0–23.
	 * @return int Unix timestamp.
	 */
	public static function next_event_timestamp( int $day, int $hour ): int {
		$day_name = self::day_int_to_name( $day );
		$tz       = wp_timezone();
		$next     = new DateTimeImmutable( "next $day_name", $tz );
		$next     = $next->setTime( max( 0, min( 23, $hour ) ), 0, 0 );
		return $next->getTimestamp();
	}

	/**
	 * Parse a raw comma-separated recipient string into a validated email list.
	 *
	 * Used on BOTH the save path (AJAX handler) AND the cron send path so
	 * what is persisted exactly equals what will be sent.
	 *
	 * De-duplication is case-insensitive but preserves the first spelling the
	 * user typed. It matters to dispatch(): the first address becomes the To:
	 * recipient and the rest become Bcc, so a repeat would put one person in
	 * both and send them two copies.
	 *
	 * ⚠ CASE-FOLDING THE LOCAL PART IS A DELIBERATE SIMPLIFICATION, NOT A
	 * STANDARD. RFC 5321 makes the local part case-sensitive and only the
	 * domain case-insensitive, so "A@x.com" and "a@x.com" are formally two
	 * mailboxes. No mail provider in practice treats them as two, and the
	 * failure mode of being wrong is dropping one digest recipient, which the
	 * settings field shows plainly. Folding the domain alone would let the
	 * obvious typo through.
	 *
	 * @since 1.0.0
	 * @since 1.2.36 Duplicate addresses removed, case-insensitively.
	 * @param string $raw Comma- or space-separated email addresses.
	 * @return string[] Validated, de-duplicated addresses (re-indexed).
	 */
	public static function compute_recipients( string $raw ): array {
		$list = array_filter( wp_parse_list( $raw ), 'is_email' );
		// array_unique() keeps the key of each first occurrence, so intersecting
		// on keys pulls those same entries back out of $list at their original
		// casing rather than the lowercased copy used to compare them.
		$first_seen = array_unique( array_map( 'strtolower', $list ) );
		return array_values( array_intersect_key( $list, $first_seen ) );
	}

	/**
	 * The configured digest recipients, validated and de-duplicated.
	 *
	 * Both send paths read the setting through here, so they cannot come to
	 * different conclusions about who is on the list.
	 *
	 * @since 1.2.36
	 * @return string[] Validated addresses; empty when none are configured.
	 */
	public static function configured_recipients(): array {
		return self::compute_recipients( (string) sadanalytics()->get_setting( 'digest_recipient', '' ) );
	}

	/**
	 * Send one composed digest email to the configured recipients.
	 *
	 * The FIRST address goes in To: and the remainder become Bcc, so every
	 * listed address receives the digest and no unlisted address does.
	 *
	 * ⚠ THAT FIRST ADDRESS IS VISIBLE TO EVERY OTHER RECIPIENT, AND WHAT
	 * CHANGED IS WHICH ADDRESS IS EXPOSED, NOT WHETHER ONE IS. A Bcc recipient
	 * always sees the To: header, and before 1.2.36 that header carried the
	 * site admin -- who, on a default install, was a configured recipient too,
	 * because the activator seeds digest_recipient from admin_email. So the
	 * disclosure is not new; it moved from the admin to the first configured
	 * recipient. The person in To: still sees nobody else.
	 * ⚠ An earlier draft of this paragraph said no recipient could previously
	 * see another. That was false in every configuration, for the reason above.
	 *
	 * ⚠ BEFORE 1.2.36 THE To: WAS get_option( 'admin_email' ). The site admin
	 * received every digest whatever the recipient setting said, and could not
	 * be removed from it. That is the defect this method exists to close, and
	 * it is why both send paths must route through here rather than build
	 * their own headers: they were a hand-copied pair and both carried it.
	 *
	 * Content-Type travels in $headers rather than through the
	 * wp_mail_content_type filter, which can leak an HTML content type into
	 * other plugins' wp_mail() calls in the same request if an exception is
	 * thrown mid-send.
	 *
	 * @since 1.2.36
	 * @param string   $subject    Composed subject line.
	 * @param string   $html       Composed HTML body.
	 * @param string[] $recipients Validated addresses from compute_recipients().
	 * @return bool True when wp_mail() accepted the message; false when it did
	 *              not, or when there was nobody to send to.
	 */
	public static function dispatch( string $subject, string $html, array $recipients ): bool {
		// Both callers reject an empty list before reaching here. The guard is
		// still load-bearing for a public static method: without it array_shift()
		// returns null and wp_mail() is handed a null To:.
		if ( empty( $recipients ) ) {
			return false;
		}

		$to      = array_shift( $recipients );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		foreach ( $recipients as $bcc ) {
			$headers[] = 'Bcc: ' . $bcc;
		}

		return (bool) wp_mail( $to, $subject, $html, $headers );
	}

	/**
	 * Main send handler — entry point for both CRON_HOOK and RETRY_CRON_HOOK.
	 *
	 * Flow: config validation → concurrency lock → build → filters → send
	 *       → success (fire sadanalytics_digest_sent) or failure (schedule retry).
	 * Lock is ALWAYS released in the finally block.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function send_digest(): void {
		// The digest is combined across all active providers (no single
		// provider owns it), so every provider_id-typed hook argument below
		// is the literal 0 the sibling apply_filters calls already document.
		$provider_id = 0;

		// 1. Config validation — bail before touching any transient.
		$enabled = (bool) sadanalytics()->get_setting( 'digest_enabled', false );
		if ( ! $enabled ) {
			sadanalytics_debug_log( 'digest: skipped — disabled' );
			return;
		}

		$recipients = self::configured_recipients();
		if ( empty( $recipients ) ) {
			sadanalytics_debug_log( 'digest: skipped — no recipients' );
			return;
		}

		$active = sadanalytics()->provider_manager->get_active_providers();
		if ( is_wp_error( $active ) || empty( $active ) ) {
			sadanalytics_debug_log( 'digest: skipped — no active provider' );
			return;
		}

		// 2. Concurrency lock (acquired AFTER validation to avoid wasted transient
		//    write when the digest is simply disabled or has no recipients).
		if ( get_transient( self::LOCK_TRANSIENT ) ) {
			sadanalytics_debug_log( 'digest: skipped — lock present' );
			return;
		}
		set_transient( self::LOCK_TRANSIENT, 1, self::LOCK_TTL_SECONDS );

		// Read attempt count once before the build — reused on success path so
		// the success branch does not need a second transient lookup.
		$attempt_count = self::current_attempts();

		try {
			// 3. Build — combined across all active providers.
			$built = SadAnalytics_Email_Digest_Builder::build();

			// 4. Filters — value-first per WordPress filter convention. The digest is
			//    now combined across providers, so the provider_id argument is 0.
			/**
			 * Filters the digest HTML before sending.
			 *
			 * @since 1.0.0
			 * @param string $html        Rendered HTML email body.
			 * @param array  $payload     Builder payload array.
			 * @param int    $provider_id 0 — the digest is combined across all providers.
			 */
			$html = apply_filters( 'sadanalytics_digest_html', $built['html'], $built['payload'], 0 );

			/**
			 * Filters the digest subject line before sending.
			 *
			 * @since 1.0.0
			 * @param string $subject     Composed subject string.
			 * @param array  $payload     Builder payload array.
			 * @param int    $provider_id 0 — the digest is combined across all providers.
			 */
			$subject = apply_filters( 'sadanalytics_digest_subject', $built['subject'], $built['payload'], 0 );

			// 5. Send.
			$sent = self::dispatch( $subject, $html, $recipients );

			// 6. Outcome.
			if ( $sent ) {
				delete_transient( self::RETRY_STATE_TRANSIENT );

				/**
				 * Fires after a digest email is successfully sent.
				 *
				 * @since 1.0.0
				 * @since 1.2.33 $provider_id documented as always 0 — the digest is
				 *               combined across all active providers, there is no
				 *               single provider to report.
				 * @param array $payload     { recipients: string[], sent_at: string, attempts: int }
				 * @param int   $provider_id 0 — the digest is combined across all providers.
				 */
				do_action( 'sadanalytics_digest_sent', array(
					'recipients' => $recipients,
					'sent_at'    => sadanalytics_now_utc(),
					'attempts'   => $attempt_count,
				), $provider_id );
			} else {
				self::handle_send_failure( $provider_id );
			}
		} finally {
			delete_transient( self::LOCK_TRANSIENT );
		}
	}

	/**
	 * Handle a wp_mail() failure: increment attempts, schedule retry, or give up.
	 *
	 * @since 1.0.0
	 * @param int $provider_id 0 — the digest is combined across all providers.
	 * @return void
	 */
	private static function handle_send_failure( int $provider_id ): void {
		$state    = get_transient( self::RETRY_STATE_TRANSIENT );
		$state    = is_array( $state ) ? $state : array( 'attempts' => 0 );
		$attempts = (int) ( $state['attempts'] ?? 0 ) + 1;

		if ( $attempts > self::MAX_RETRIES ) {
			delete_transient( self::RETRY_STATE_TRANSIENT );

			/**
			 * Fires when all retry attempts are exhausted without a successful send.
			 *
			 * @since 1.0.0
			 * @since 1.2.33 $provider_id documented as always 0 — the digest is
			 *               combined across all active providers, there is no
			 *               single provider to report.
			 * @param array $payload     { last_error: string, attempts: int }
			 * @param int   $provider_id 0 — the digest is combined across all providers.
			 */
			do_action( 'sadanalytics_digest_send_failed', array(
				'last_error' => 'wp_mail returned false',
				'attempts'   => $attempts - 1,
			), $provider_id );
			sadanalytics_debug_log( 'digest: retries exhausted after ' . ( $attempts - 1 ) . ' attempts' );
			return;
		}

		set_transient(
			self::RETRY_STATE_TRANSIENT,
			array(
				'attempts'        => $attempts,
				'last_failure_at' => sadanalytics_now_utc(),
			),
			self::RETRY_STATE_TTL
		);

		$delay = self::RETRY_DELAYS[ $attempts ];
		wp_schedule_single_event( time() + $delay, self::RETRY_CRON_HOOK );
		sadanalytics_debug_log( 'digest: retry ' . $attempts . ' scheduled in ' . $delay . 's' );
	}

	/**
	 * Current retry attempt count from transient state. Returns 0 on first send.
	 *
	 * @since 1.0.0
	 * @return int
	 */
	private static function current_attempts(): int {
		$state = get_transient( self::RETRY_STATE_TRANSIENT );
		if ( ! is_array( $state ) ) {
			return 0;
		}
		return (int) ( $state['attempts'] ?? 0 );
	}

	/**
	 * Convert a 1–7 integer day-of-week to the English name used by
	 * DateTimeImmutable relative date strings ("next Monday", etc.).
	 *
	 * @since 1.0.0
	 * @param int $day 1 = Monday … 7 = Sunday.
	 * @return string Day name, e.g. 'Monday'.
	 */
	private static function day_int_to_name( int $day ): string {
		$map = array(
			1 => 'Monday',
			2 => 'Tuesday',
			3 => 'Wednesday',
			4 => 'Thursday',
			5 => 'Friday',
			6 => 'Saturday',
			7 => 'Sunday',
		);
		return isset( $map[ $day ] ) ? $map[ $day ] : 'Monday';
	}
}
