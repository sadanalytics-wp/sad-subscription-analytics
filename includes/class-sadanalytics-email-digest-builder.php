<?php
/**
 * Weekly email digest — HTML builder.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Email_Digest_Builder
 *
 * All-static. Reads wp_sadanalytics_metrics (2 queries via SadAnalytics_Metrics_Reader::get_snapshot)
 * + wp_sadanalytics_cohorts (1 bounded SELECT) = 3 queries for a normal run.
 *
 * @since 1.0.0
 * @since 1.2.24 Also reads a last-month comparison bundle
 *               (SadAnalytics_Metrics_Reader::get_comparison_bundle()) for the digest's
 *               MRR/subscriptions deltas -- transient-cached via SadAnalytics_Report_Cache
 *               (the same 'dash:compare' key the Dashboard hero uses), so this is
 *               1 extra query on a cold cache and effectively free once the
 *               Dashboard has already warmed it for the current month.
 */
class SadAnalytics_Email_Digest_Builder {

	/**
	 * Build the full digest payload, HTML, plain-text fallback, and subject.
	 *
	 * Combined across ALL active providers (matches the Dashboard + Retention page),
	 * not a single "primary" provider.
	 *
	 * @since 1.0.0
	 * @since 1.2.24 Return array + payload both gain a `comparison` key (last-month
	 *               current/baseline/series/rates bundle) so the MRR/subscriptions
	 *               deltas can render in the digest template.
	 * @since 1.2.27 Payload gains `nrr_live` (raw bps, or null), sourced from the
	 *               already-loaded comparison bundle's `live_nrr_bps` -- no extra
	 *               query.
	 * @return array { html: string, text: string, subject: string, payload: array,
	 *                 comparison: array }
	 */
	public static function build(): array {
		$currency = sadanalytics_get_majority_currency();

		// Combined snapshot across all active providers (flat [ key => int|null ]).
		$reader   = new SadAnalytics_Metrics_Reader();
		$snapshot = $reader->get_combined_snapshot( $currency );

		// Last-month comparison bundle for the MRR/subscriptions deltas (§5.5).
		// Reuses the same reader + the same 'previous month' basis the Dashboard
		// hero defaults to, so the digest's delta agrees with the hero at a glance.
		$cur_month  = gmdate( 'Y-m-01' );
		$base_month = SadAnalytics_Report_Range::baseline_month( SadAnalytics_Report_Range::CMP_PREVIOUS, $cur_month );
		$comparison = $reader->get_comparison_bundle( $currency, $cur_month, $base_month );

		// Live NRR (§ revenue-consistency-overhaul) -- reuses the already-loaded
		// comparison bundle, no additional query. Stored RAW (not pre-formatted):
		// sadanalytics_digest_bps_to_pct() is defined inside the digest template (guarded by
		// function_exists), which is not include()'d until after $sadanalytics_payload is built
		// below -- calling it here would fatal on "call to undefined function" on
		// every digest build. Every sibling bps value in this payload (churn,
		// cohort retention) follows the same raw-in-payload / formatted-in-template
		// split; this mirrors that.
		$nrr_live = isset( $comparison['live_nrr_bps'] ) ? $comparison['live_nrr_bps'] : null;

		// Voluntary / involuntary churn recomputed cross-provider over the last 30
		// days (SadAnalytics_Dashboard_Flow::churn() carries no provider filter).
		$churn = ( new SadAnalytics_Dashboard_Flow() )->churn(
			gmdate( 'Y-m-d', strtotime( '-30 days' ) ),
			gmdate( 'Y-m-d' )
		);

		// Most-recent pooled M3 + M6 retention across providers.
		$cohorts = self::fetch_cohorts_combined();

		// Week-start timestamp for the subject line.
		$tz         = wp_timezone();
		$now        = new DateTimeImmutable( 'now', $tz );
		$week_start = $now->modify( 'monday this week' )->setTime( 0, 0, 0 );

		$sadanalytics_payload = array(
			// Hero.
			'mrr'                            => $snapshot['mrr'],
			// Movement.
			'new_subscribers_7d'             => $snapshot['new_subscribers_7d'],
			'cancellations_7d'               => $snapshot['cancellations_7d'],
			'net_new_subscribers_7d'         => $snapshot['net_new_subscribers_7d'],
			// Health.
			'active_subscriptions'           => $snapshot['active_subscriptions'],
			'voluntary_churn_bps'            => isset( $churn['voluntary_rate_bps'] ) ? $churn['voluntary_rate_bps'] : null,
			'involuntary_churn_bps'          => isset( $churn['involuntary_rate_bps'] ) ? $churn['involuntary_rate_bps'] : null,
			'arpu'                           => $snapshot['arpu'],
			// Attention signals (section renders only when at least one > 0).
			'failed_payment_revenue_at_risk' => $snapshot['failed_payment_revenue_at_risk'],
			'pending_cancellations_count'    => $snapshot['pending_cancellations_count'],
			'mrr_paused'                     => $snapshot['mrr_paused'],
			// Cohorts.
			'cohorts'                        => $cohorts,
			// Comparable periods (§5.5) -- last-month current/baseline/series/rates.
			'comparison'                     => $comparison,
			// Live NRR (revenue-consistency-overhaul) -- raw bps, formatted in the
			// template via sadanalytics_digest_bps_to_pct() alongside the other cohort rows.
			'nrr_live'                       => $nrr_live,
			// What SadAnalytics Pro adds (spec §13 acquisition surface 3, tracker 1A.22):
			// the detected "data gaps" the free core can only glimpse, each with
			// its coarse count. Unlike the warm dashboard hint (M5.2, detect()
			// only), the digest is a scheduled email with no render budget, so it
			// collects and SHOWS count() here. Provider-agnostic: only the generic
			// SadAnalytics_Gap_Detector_Interface surface is read, so no provider is named.
			'pro_gaps'                       => self::collect_pro_gaps(),
			// Meta.
			'currency'                       => $currency,
			'week_start_ts'                  => $week_start->getTimestamp(),
			'dashboard_url'                  => sadanalytics_dashboard_url(),
			// ⚠ RETAINED FOR THE FILTER PAYLOAD, NOT FOR THE TEMPLATE. Its only
			// in-tree reader was the footer's Unsubscribe link, removed at
			// 1.2.36. $sadanalytics_payload ships to the public sadanalytics_digest_html and
			// sadanalytics_digest_subject filters, so dropping the key is a contract
			// change for third parties, not dead-code cleanup.
			'settings_url'                   => sadanalytics_settings_url( 'digest' ),
		);

		// Render HTML from template — ob_start wraps the include so the template
		// can use plain PHP echo without polluting the response buffer.
		ob_start();
		include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/email-digest/digest-template.php';
		$html = (string) ob_get_clean();

		// Plain-text fallback: run-together text from wp_strip_all_tags.
		// v1.0 limitation — most email clients render HTML; this covers text-only clients.
		$text = wp_strip_all_tags( $html );

		$subject = sprintf(
			/* translators: 1: site name, 2: week-of date e.g. "May 26" */
			__( '%1$s: Weekly digest (week of %2$s)', 'sad-subscription-analytics' ),
			get_bloginfo( 'name' ),
			// wp_date(), NOT date_i18n(): week_start_ts is a real instant built as
			// LOCAL Monday midnight, and date_i18n() prints its UTC wall clock --
			// which at any positive offset is the SUNDAY. Every PDW digest was
			// subject-lined with the wrong day. @since 1.2.35
			wp_date( 'M j', $sadanalytics_payload['week_start_ts'] )
		);

		return array(
			'html'       => $html,
			'text'       => $text,
			'subject'    => $subject,
			'payload'    => $sadanalytics_payload,
			'comparison' => $comparison,
		);
	}

	/**
	 * Most-recent pooled M3 + M6 retention across all active providers.
	 *
	 * Reuses the combined cohort matrix (pooled per cohort month, sorted newest
	 * first) and takes the most-recent month with a real value at each offset.
	 *
	 * The combined matrix stores retention as a WHOLE PERCENT (e.g. 100.0, 90.2);
	 * the email template formats via sadanalytics_digest_bps_to_pct() which divides by 100,
	 * so each value is converted to basis points before it is returned.
	 *
	 * @since 1.2.0
	 * @return array { 3month: int|null, 6month: int|null } Values in basis points.
	 */
	private static function fetch_cohorts_combined(): array {
		$matrix = ( new SadAnalytics_Metrics_Reader() )->get_combined_cohort_matrix();
		$result = array( '3month' => null, '6month' => null );

		foreach ( $matrix as $row ) {
			if ( null === $result['3month'] && isset( $row['m3'] ) && null !== $row['m3'] ) {
				$result['3month'] = self::cohort_rate_to_bps( $row['m3'] );
			}
			if ( null === $result['6month'] && isset( $row['m6'] ) && null !== $row['m6'] ) {
				$result['6month'] = self::cohort_rate_to_bps( $row['m6'] );
			}
			if ( null !== $result['3month'] && null !== $result['6month'] ) {
				break;
			}
		}

		return $result;
	}

	/**
	 * The detected "data gaps" for the digest's "What SadAnalytics Pro adds" line.
	 *
	 * One entry per SadAnalytics_Gap_Detectors::detected() detector (detect() is true),
	 * carrying the GENERIC interface surface only -- label(), count() and
	 * cta_url() -- so no provider is named here (the PMPro-ness, where present,
	 * stays inside SadAnalytics_Gap_Detector_Pmpro). Empty array when none detect, in
	 * which case the template renders no section.
	 *
	 * count() IS called here, unlike the warm dashboard hint (detect()-only for
	 * its query budget): the digest is a scheduled email with no warm-render
	 * budget, so the coarse per-gap count is affordable and is exactly what the
	 * digest surfaces beyond the hint.
	 *
	 * @since 1.3.0
	 * @return array List of { label: string, count: int|null, cta_url: string }.
	 */
	private static function collect_pro_gaps(): array {
		$gaps = array();

		foreach ( SadAnalytics_Gap_Detectors::detected() as $detector ) {
			$gaps[] = array(
				'label'   => $detector->label(),
				'count'   => $detector->count(),
				'cta_url' => $detector->cta_url(),
			);
		}

		return $gaps;
	}

	/**
	 * Convert a whole-percent retention rate (e.g. 90.2) to basis points (9020),
	 * the unit the digest template's sadanalytics_digest_bps_to_pct() expects. Null passes
	 * through so the template renders the "&mdash;" no-data glyph.
	 *
	 * @since 1.2.1
	 * @param int|float|null $pct Whole-percent retention rate, or null.
	 * @return int|null Basis points, or null.
	 */
	public static function cohort_rate_to_bps( $pct ) {
		if ( null === $pct ) {
			return null;
		}

		return (int) round( (float) $pct * 100 );
	}

	/**
	 * Format the "net subscribers this week" caption for the digest hero,
	 * sign-aware and plural-correct.
	 *
	 * $net is SIGNED: a positive week reads "+3 net subscribers this week", a
	 * negative week "-1 net subscriber this week". The displayed value keeps
	 * its sign, but the plural form is selected on the ABSOLUTE value -- -1 is
	 * as likely a weekly result as +1 on a small site, and both must select
	 * the singular noun.
	 *
	 * @since 1.2.33
	 * @param int $net Net new subscribers this week; may be negative.
	 * @return string Fully escaped caption text -- safe to echo directly.
	 */
	public static function net_subscribers_text( $net ) {
		$net  = (int) $net;
		$sign = $net >= 0 ? '+' : '';

		return esc_html(
			sprintf(
				/* translators: %s: signed integer e.g. "+3" or "-1" */
				_n(
					'%s net subscriber this week',
					'%s net subscribers this week',
					abs( $net ),
					'sad-subscription-analytics'
				),
				$sign . number_format_i18n( $net )
			)
		);
	}

}
