<?php
/**
 * Status pill partial — subscription and payment status visual.
 *
 * The subscription states (active, trialing, past_due, paused, cancelled,
 * pending) and the payment states (succeeded, failed, refunded; @since
 * 1.2.33). The payment status pending shares its slug with the subscription
 * status, so the pill reads it as the subscription's "Pending cancellation".
 * Called by SadAnalytics_Report_Cell for the report tables' subscription status and
 * collection cells. The customer drawer's template (customers/drawer-body.php)
 * copies this markup for its subscription pills, and draws its own payment
 * badges.
 *
 * Phase 13 M3.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sadanalytics_status_pill' ) ) :
	/**
	 * Render a status pill.
	 *
	 * Resolves the display label from the subscription-status vocabulary
	 * first, then the payment-status vocabulary, so the one pill component
	 * serves both without a third, locally-duplicated map. When neither
	 * vocabulary recognises the slug, renders the standard "no data" glyph
	 * instead of guessing at a label.
	 *
	 * @since 1.0.0
	 * @since 1.2.33 Delegates to SadAnalytics_Subscription_Status::label_for() / SadAnalytics_Payment_Status::label_for()
	 *               instead of a locally-duplicated label map; drops the ucfirst() fallback.
	 * @param string      $status One of: active|trialing|past_due|paused|cancelled|pending|succeeded|failed|refunded.
	 * @param string|null $label  Optional override label (e.g. "Cancels May 24" for pending).
	 * @return void
	 */
	function sadanalytics_status_pill( $status, $label = null ) {
		$status = (string) $status;
		$css    = 'sadanalytics-st-' . str_replace( '_', '-', $status );

		if ( null !== $label ) {
			$text = $label;
		} else {
			$text = SadAnalytics_Subscription_Status::label_for( $status );
			if ( '' === $text ) {
				$text = SadAnalytics_Payment_Status::label_for( $status );
			}
		}

		if ( '' === (string) $text ) {
			echo '<span class="sadanalytics-empty">&mdash;</span>';
			return;
		}

		printf(
			'<span class="sadanalytics-status-pill %s"><span class="sadanalytics-status-pill-dot" aria-hidden="true"></span><span class="sadanalytics-status-pill-text">%s</span></span>',
			esc_attr( $css ),
			esc_html( $text )
		);
	}
endif;
