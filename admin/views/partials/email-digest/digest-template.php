<?php
/**
 * Weekly email digest — inline-styled HTML email template.
 *
 * Rendered by SadAnalytics_Email_Digest_Builder::build() via ob_start / ob_get_clean.
 * Every visual property is inline (no <style> blocks) for email-client compatibility.
 * No flexbox or grid — table-based layout only.
 *
 * Variable available: $sadanalytics_payload (array) — assembled by SadAnalytics_Email_Digest_Builder.
 * $sadanalytics_payload['comparison'] (since 1.2.24) is the last-month current/baseline/
 * series/rates bundle from SadAnalytics_Metrics_Reader::get_comparison_bundle(), used by
 * sadanalytics_digest_delta_text() to render the MRR + Subscriptions "vs last month"
 * captions below.
 *
 * ACCESSIBILITY -- the brand pink is a hard-coded LITERAL here on purpose.
 *
 * This template is emailed, and an email client does not resolve CSS custom
 * properties. The admin stylesheet's --sadanalytics-primary-aa is therefore unavailable
 * in this file and must not be substituted in later to "unify" the colour: a
 * client that cannot resolve the property falls back to its own default and
 * silently undoes the contrast fixes below.
 *
 * The pink appears at three sites and they do NOT share a remedy. They are
 * separated by TWO different things, and an earlier version of this paragraph
 * named only one of them ("they do not share a background"). As an OBSERVATION
 * that is true of all three -- no two of them sit on the same ground. As the
 * SEPARATOR it is wrong for two of them: what decides the hero's remedy and the
 * CTA's is the size bar, not the ground. Whoever sweeps the brand colour next
 * has to treat them separately:
 *
 *  - Header eyebrow: pink TEXT on the DARK header gradient. This is the site the
 *    GROUND separates, and it is the only one. It needs a LIGHTER pink, the
 *    OPPOSITE direction to the admin-wide sweep, which darkened the pink for
 *    text sitting on white. Darkening this site makes it worse, measurably so.
 *  - Hero MRR figure: pink TEXT on white, 40px/700.
 *  - CTA link: WHITE lettering ON a pink FILL, so the fill is what has to move,
 *    and it moves DARKER.
 *
 * ⚠ THE LAST TWO SHARED A COLOUR PAIR, NOT A GROUND -- AND THE PAST TENSE IS
 * DELIBERATE, BECAUSE ONE OF THEM HAS SINCE MOVED. Before the fix the hero was
 * #e91e63 on #ffffff and the CTA was #ffffff on #e91e63: the SAME PAIR, and
 * 4.3473 either way, by exactly the symmetry the amber paragraph below relies
 * on. Their GROUNDS were never the same -- the hero's is the #ffffff card, the
 * CTA's is the pink FILL -- so the ground was not what separated them. The SIZE
 * BAR was: the hero's 40px/700 is large text, where the bar is 3:1 and 4.3473
 * passes with room; the CTA's 14px/600 is normal text, where the bar is 4.5:1
 * and the identical 4.3473 failed. So the hero KEEPS #e91e63 on #ffffff and
 * still measures 4.3473, while the CTA MOVED and now renders #ffffff on
 * #E6175D, measuring 4.5208. Both figures are recorded again at their own
 * sites. Sweeping one onto the other because "they are both pink on white" is
 * the mistake this note exists to stop -- and in the shipped file only the hero
 * is pink on white at all.
 *
 * The pink is not the only colour that has been swept. The "attention" amber,
 * the "favourable" green and the footer meta grey were each measured against
 * their own ground and moved; each records its own ratio at its own site.
 * Two results of that sweep are worth carrying forward:
 *
 *  - The amber is TEXT on the #ffffff card under "Attention Needed", at
 *    11px/700 and 13px/600 -- normal text, so the 4.5:1 bar applies and
 *    #B36205 clears it at 4.5006 where the original #d97706 failed at 3.1858.
 *    (Its WCAG ratio is symmetric, so a fill behind white would take the same
 *    value.) The hero and CTA pinks, by contrast, shared a colour PAIR, and
 *    so a ratio, on two DIFFERENT grounds, and differed on exactly that
 *    second axis -- which is why one value could not serve both of them.
 *  - The green is built by a ternary inside sadanalytics_digest_delta_text(), not
 *    only written into a style attribute. A sweep that greps markup finds
 *    one of its three uses and believes it is done.
 *
 * The header gradient has no background-color fallback. That is recorded and
 * deliberately NOT fixed, and the reasoning is at the header rather than
 * here.
 *
 * The large-text bar is 24px regular or 14pt bold. Each site below records its
 * own measured ratio and the ground it was measured against.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sadanalytics_digest_bps_to_pct' ) ) {
	/**
	 * Format a basis-point value as a percentage string for display in the digest,
	 * at the digest's own 2-decimal precision.
	 *
	 * Unescaped: callers escape at output with esc_html(), which keeps the
	 * no-data '&mdash;' entity as it is (it never double-encodes).
	 *
	 * @since 1.0.0
	 * @since 1.2.33 Numeric branch delegates to sadanalytics_format_bps().
	 * @since 1.3.0 Returns unescaped text; callers escape at output.
	 * @param int|null $bps Basis points, e.g. 250 = 2.50%.
	 * @return string E.g. "2.50%", or the '&mdash;' entity.
	 */
	function sadanalytics_digest_bps_to_pct( $bps ) {
		return sadanalytics_format_bps( $bps, 2 );
	}
}

if ( ! function_exists( 'sadanalytics_digest_delta_text' ) ) {
	/**
	 * Render an inline-styled "vs last month" delta caption for the digest email.
	 *
	 * Email clients cannot load the plugin's admin CSS, so the `.delta` component
	 * (includes/functions.php sadanalytics_render_delta()) cannot be reused directly here.
	 * This hand-rolls the SAME arrow / sign / percent / favorable-color formula
	 * with inline styles instead, so the digest agrees with the Dashboard hero at
	 * a glance. Colors are the two already used elsewhere in this template for
	 * positive/negative movement (#12883E "New subscribers", #dc2626
	 * "Cancellations") plus the existing muted meta color (#6b6b85) for a flat
	 * (zero-change) result.
	 *
	 * @since 1.2.24
	 * @param int|null $current     Current-month value, or null if not yet available.
	 * @param int|null $baseline    Prior-month value, or null if not yet available.
	 * @param bool     $is_currency True to format as currency; false as a plain count.
	 * @param bool     $good_up     True when an increase is the favorable direction.
	 * @param string   $currency    ISO currency code; used only when $is_currency.
	 * @return string Inline-styled <span>…</span>, or '' when either value is missing.
	 */
	function sadanalytics_digest_delta_text( $current, $baseline, $is_currency, $good_up, $currency ) {
		if ( null === $current || null === $baseline ) {
			return '';
		}

		$current    = (int) $current;
		$baseline   = (int) $baseline;
		$diff       = $current - $baseline;
		$abs        = $is_currency ? sadanalytics_format_currency( abs( $diff ), $currency ) : number_format_i18n( abs( $diff ) );
		$pct        = ( 0 === $baseline ) ? '' : number_format_i18n( abs( $diff ) / abs( $baseline ) * 100, 1 ) . '%';
		$pct_suffix = '' !== $pct ? ' (' . esc_html( $pct ) . ')' : '';
		$label      = esc_html__( 'vs last month', 'sad-subscription-analytics' );

		if ( 0 === $diff ) {
			$inner = esc_html( $abs ) . $pct_suffix;
			return '<span style="color:#6b6b85;">&middot; ' . $inner . ' ' . $label . '</span>';
		}

		$up        = $diff > 0;
		$favorable = $good_up ? $up : ! $up;
		// WCAG 1.4.3 -- #12883E is the contrast-corrected green. The measurement
		// and the minimality proof are recorded once, at the "This Week" table
		// below. #dc2626 was measured at the same time (4.8294 on #ffffff) and
		// passes, so the unfavourable colour is deliberately left alone.
		$color     = $favorable ? '#12883E' : '#dc2626';
		$arrow     = $up ? '&#9650;' : '&#9660;';
		$sign      = $up ? '+' : '-';
		$inner     = $sign . esc_html( $abs ) . $pct_suffix;

		return '<span style="color:' . esc_attr( $color ) . ';">' . $arrow . ' ' . $inner . ' ' . $label . '</span>';
	}
}

// Money-vs-count classification + "which direction is favorable", single-sourced
// from the same table hero.php reads (SadAnalytics_Ajax_Handler::hero_delta_specs()) so
// the digest's deltas below can never drift from the Dashboard's classification.
$sadanalytics_digest_delta_specs = SadAnalytics_Ajax_Handler::hero_delta_specs();

// What sadanalytics_digest_delta_text() may print: its one inline-styled span.
$sadanalytics_digest_delta_kses = array( 'span' => array( 'style' => true ) );
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo esc_html( get_bloginfo( 'name' ) ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f4f4f7;font-family:ui-sans-serif,system-ui,-apple-system,sans-serif;">

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f7;padding:32px 0;">
<tr><td align="center">

<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:8px;overflow:hidden;max-width:600px;width:100%;">

<!-- Header -->
<tr>
  <td style="background:linear-gradient(135deg,#1a1a2e 0%,#2d1b4e 100%);padding:28px 24px 24px;">
    <?php
    // WCAG 1.4.3 -- brand-pink site 1 of 3. Ground: the DARK gradient on the
    // <td> above, measured against BOTH of its stops; the worse stop governs.
    //   #e91e63: 3.9237 on #1a1a2e, 3.5046 on #2d1b4e -- both FAIL 4.5:1.
    //   #EE5388: 5.0590 on #1a1a2e, 4.5186 on #2d1b4e -- both pass.
    // 10px/700 is normal text (large text is 24px regular or 14pt bold), so
    // the bar here is 4.5:1, not 3:1.
    //
    // THE DIRECTION IS THE REVERSE OF THE ADMIN-WIDE SWEEP, which raised the
    // pink to the DARKER #E6175D for text sitting on white. On this dark
    // ground darker measures WORSE: #E6175D gives 3.7731 / 3.3701. So this
    // site goes LIGHTER instead. One pink cannot serve both grounds -- 4.5:1
    // against white needs relative luminance <= 0.1833, while 4.5:1 against
    // #2d1b4e needs >= 0.2601 -- which is why the three pink sites in this
    // file deliberately do not match each other.
    //
    // RECORDED, NOT FIXED -- THIS GRADIENT HAS NO background-color FALLBACK.
    // A client that does not understand linear-gradient drops the whole
    // declaration and paints nothing, so the 600px card's #ffffff shows
    // through and the header collapses against it:
    //   the #ffffff <h1>        on #ffffff = 1.0000 -- invisible.
    //   the 60%-white date line on #ffffff = 1.0000 -- invisible.
    //   the #EE5388 eyebrow     on #ffffff = 3.3717 -- fails 4.5:1.
    //
    // NO COLOUR CHOICE CAN CLOSE THIS, so it is not a sweep-able site.
    // Clearing 4.5:1 on #ffffff needs relative luminance <= 0.1833; clearing
    // it on #2d1b4e needs >= 0.2601. Those windows are disjoint, and a
    // brute-force pass over all 16777216 sRGB colours found ZERO that clear
    // both grounds. Only a background-color fallback can fix it.
    //
    // Declaring background:#1a1a2e BEFORE the gradient would make all three
    // sites pass in a dropping client (5.0590 / 17.0575 / 6.8102) and change
    // nothing in a gradient-capable one, where the later declaration wins.
    // ⚠ THAT THIRD FIGURE WAS 6.8427 HERE, WHICH IS THE UN-QUANTISED COMPOSITE.
    // rgba(255,255,255,.6) over #1a1a2e composites to 163.4,163.4,171.4, but a
    // screen renders 8-bit channels: the pixel is #A3A3AB and measures 6.8102.
    // Immaterial to the conclusion, wrong as a digit. Composite THEN round, in
    // that order, for every alpha value in this file.
    // It is left UNAPPLIED on purpose: it changes what an entire client
    // class renders, and that is an owner decision rather than a sweep's.
    ?>
    <p style="margin:0 0 4px;color:#EE5388;font-size:10px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php esc_html_e( 'Sad Subscription Analytics', 'sad-subscription-analytics' ); ?>
    </p>
    <h1 style="margin:0;color:#ffffff;font-size:20px;font-weight:700;font-family:ui-serif,Georgia,serif;">
      <?php esc_html_e( 'Weekly Digest', 'sad-subscription-analytics' ); ?>
    </h1>
    <p style="margin:6px 0 0;color:rgba(255,255,255,.6);font-size:12px;font-family:ui-monospace,Menlo,monospace;">
      <?php // wp_date(), not date_i18n() -- see the subject line in SadAnalytics_Email_Digest_Builder for why. @since 1.2.35 ?>
      <?php echo esc_html( wp_date( 'l, F j, Y', $sadanalytics_payload['week_start_ts'] ) ); ?>
    </p>
  </td>
</tr>

<!-- Hero: MRR -->
<tr>
  <td style="padding:32px 24px 24px;text-align:center;border-bottom:1px solid #e2e2ee;">
    <p style="margin:0 0 6px;color:#6b6b85;font-size:12px;text-transform:uppercase;letter-spacing:.08em;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php esc_html_e( 'Monthly Recurring Revenue', 'sad-subscription-analytics' ); ?>
    </p>
    <?php
    // WCAG 1.4.3 -- brand-pink site 2 of 3, and the one that is CORRECT AS IS.
    // Ground: the #ffffff card. #e91e63 on #ffffff = 4.3473. At 40px/700 this
    // is LARGE text (large text is 24px regular or 14pt bold), where the bar
    // is 3:1, so 4.3473 passes with room to spare.
    // DO NOT sweep this to either of the other two pinks. Against this white
    // ground #EE5388 (the eyebrow's lighter pink) measures 3.3717 -- still
    // over the 3:1 large-text bar, but it throws away most of the margin and
    // would fail outright if this figure ever stopped being large text.
    // #E6175D (the CTA's darker pink) measures 4.5208 here and is harmless,
    // but it buys nothing: this site is not the one that was failing.
    ?>
    <p style="margin:0;color:#e91e63;font-size:40px;font-weight:700;font-family:ui-serif,Georgia,serif;line-height:1.1;">
      <?php
      echo null !== $sadanalytics_payload['mrr']
          ? esc_html( sadanalytics_format_currency( $sadanalytics_payload['mrr'], $sadanalytics_payload['currency'] ) )
          : '&mdash;';
      ?>
    </p>
    <?php
    $sadanalytics_mrr_delta = sadanalytics_digest_delta_text(
        isset( $sadanalytics_payload['comparison']['current'][ SadAnalytics_Comparable_History::KEY_MRR ] ) ? $sadanalytics_payload['comparison']['current'][ SadAnalytics_Comparable_History::KEY_MRR ] : null,
        isset( $sadanalytics_payload['comparison']['baseline'][ SadAnalytics_Comparable_History::KEY_MRR ] ) ? $sadanalytics_payload['comparison']['baseline'][ SadAnalytics_Comparable_History::KEY_MRR ] : null,
        $sadanalytics_digest_delta_specs[ SadAnalytics_Comparable_History::KEY_MRR ]['is_currency'],
        $sadanalytics_digest_delta_specs[ SadAnalytics_Comparable_History::KEY_MRR ]['good_up'],
        $sadanalytics_payload['currency']
    );
    if ( '' !== $sadanalytics_mrr_delta ) :
    ?>
    <p style="margin:6px 0 0;font-size:12px;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php echo wp_kses( $sadanalytics_mrr_delta, $sadanalytics_digest_delta_kses ); ?>
    </p>
    <?php endif; ?>
    <?php if ( null !== $sadanalytics_payload['net_new_subscribers_7d'] ) : ?>
    <p style="margin:8px 0 0;color:#6b6b85;font-size:12px;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php echo esc_html( SadAnalytics_Email_Digest_Builder::net_subscribers_text( $sadanalytics_payload['net_new_subscribers_7d'] ) ); ?>
    </p>
    <?php endif; ?>
  </td>
</tr>

<!-- Movement -->
<tr>
  <td style="padding:0 24px;">
    <?php
    // WCAG 1.4.3 -- the "favourable" green. Ground: the #ffffff card.
    //   #16a34a on #ffffff = 3.2957 -- FAILS 4.5:1.
    //   #12883E on #ffffff = 4.5485 -- passes.
    // The "New subscribers" value is 13px/600 and the two delta captions are
    // 12px/400 and 11px/400. None of them is large text (large text is 24px
    // regular or 14pt bold), so all three sit under the 4.5:1 bar.
    //
    // THIS COLOUR IS ALSO BUILT IN PHP, by the ternary in
    // sadanalytics_digest_delta_text() above, and not only written into a style
    // attribute -- a sweep that greps markup sees one of its three uses.
    //
    // Minimality, STATED NARROWLY: #12883E clears at 4.5485, and the step the
    // comment actually took -- G raised by one, to #12893E -- measures 4.4934
    // and fails. (Stated as a CHANNEL step, not as "hue and saturation held":
    // an integer RGB step cannot hold either exactly, and this one moves hue
    // 142.3729 -> 142.1849 and saturation 0.766234 -> 0.767742.)
    // ⚠ THAT IS NOT A PROOF THAT #12883E IS THE LIGHTEST GREEN CLEARING THE
    // BAR, and an earlier version of this comment asserted the superlative.
    // #12883F holds HSL saturation and lightness EXACTLY (0.766234 and
    // 0.301961, the same max and min channels) and moves only hue,
    // 142.37 -> 142.88; its relative luminance is HIGHER than #12883E's and it
    // still clears, at 4.5463. The superlative was true of one chosen
    // parametrisation of "the ray", not of the colour space. DELIBERATELY NOT
    // RE-PICKED: 0.002 of ratio is inside measurement noise and the shipped
    // value is correct. What is corrected here is the CLAIM, not the colour.
    // Hue moves 142.13 -> 142.37 degrees from the failing #16a34a, so it still
    // reads as "good/up" and stays 142 degrees away from the #dc2626 used for
    // cancellations.
    ?>
    <p style="margin:20px 0 8px;color:#1a1a2e;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php esc_html_e( 'This Week', 'sad-subscription-analytics' ); ?>
    </p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
      <tr>
        <td style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'New subscribers', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#12883E;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo null !== $sadanalytics_payload['new_subscribers_7d'] ? esc_html( '+' . number_format_i18n( (int) $sadanalytics_payload['new_subscribers_7d'] ) ) : '&mdash;'; ?>
        </td>
      </tr>
      <tr>
        <td style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'Cancellations', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#dc2626;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo null !== $sadanalytics_payload['cancellations_7d'] ? esc_html( '-' . number_format_i18n( (int) $sadanalytics_payload['cancellations_7d'] ) ) : '&mdash;'; ?>
        </td>
      </tr>
      <tr>
        <td style="padding:8px 0;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'Net change', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;color:#1a1a2e;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php
          if ( null !== $sadanalytics_payload['net_new_subscribers_7d'] ) {
              $sadanalytics_n = (int) $sadanalytics_payload['net_new_subscribers_7d'];
              echo esc_html( ( $sadanalytics_n >= 0 ? '+' : '' ) . number_format_i18n( $sadanalytics_n ) );
          } else {
              echo '&mdash;';
          }
          ?>
        </td>
      </tr>
    </table>
  </td>
</tr>

<!-- Health -->
<tr>
  <td style="padding:0 24px;">
    <p style="margin:20px 0 8px;color:#1a1a2e;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php esc_html_e( 'Health', 'sad-subscription-analytics' ); ?>
    </p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
      <tr>
        <td style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'Subscriptions', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#1a1a2e;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo null !== $sadanalytics_payload['active_subscriptions'] ? esc_html( number_format_i18n( (int) $sadanalytics_payload['active_subscriptions'] ) ) : '&mdash;'; ?>
          <?php
          $sadanalytics_subs_delta = sadanalytics_digest_delta_text(
              isset( $sadanalytics_payload['comparison']['current'][ SadAnalytics_Comparable_History::KEY_SUBS ] ) ? $sadanalytics_payload['comparison']['current'][ SadAnalytics_Comparable_History::KEY_SUBS ] : null,
              isset( $sadanalytics_payload['comparison']['baseline'][ SadAnalytics_Comparable_History::KEY_SUBS ] ) ? $sadanalytics_payload['comparison']['baseline'][ SadAnalytics_Comparable_History::KEY_SUBS ] : null,
              $sadanalytics_digest_delta_specs[ SadAnalytics_Comparable_History::KEY_SUBS ]['is_currency'],
              $sadanalytics_digest_delta_specs[ SadAnalytics_Comparable_History::KEY_SUBS ]['good_up'],
              $sadanalytics_payload['currency']
          );
          if ( '' !== $sadanalytics_subs_delta ) :
          ?>
          <br><span style="font-weight:400;font-size:11px;"><?php echo wp_kses( $sadanalytics_subs_delta, $sadanalytics_digest_delta_kses ); ?></span>
          <?php endif; ?>
        </td>
      </tr>
      <tr>
        <td style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'Voluntary churn', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#1a1a2e;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo esc_html( sadanalytics_digest_bps_to_pct( $sadanalytics_payload['voluntary_churn_bps'] ) ); ?>
        </td>
      </tr>
      <tr>
        <td style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'Involuntary churn', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#1a1a2e;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo esc_html( sadanalytics_digest_bps_to_pct( $sadanalytics_payload['involuntary_churn_bps'] ) ); ?>
        </td>
      </tr>
      <tr>
        <td style="padding:8px 0;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'ARPU', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;color:#1a1a2e;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php
          echo null !== $sadanalytics_payload['arpu']
              ? esc_html( sadanalytics_format_currency( $sadanalytics_payload['arpu'], $sadanalytics_payload['currency'] ) )
              : '&mdash;';
          ?>
        </td>
      </tr>
    </table>
  </td>
</tr>

<?php
$sadanalytics_has_attention = (
    ( null !== $sadanalytics_payload['failed_payment_revenue_at_risk'] && $sadanalytics_payload['failed_payment_revenue_at_risk'] > 0 ) ||
    ( null !== $sadanalytics_payload['pending_cancellations_count']    && $sadanalytics_payload['pending_cancellations_count']    > 0 ) ||
    ( null !== $sadanalytics_payload['mrr_paused']                     && $sadanalytics_payload['mrr_paused']                     > 0 )
);
if ( $sadanalytics_has_attention ) :
?>
<!-- Attention needed (conditional) -->
<tr>
  <td style="padding:0 24px;">
    <?php
    // WCAG 1.4.3 -- the "attention" amber. Ground: the #ffffff card, where
    // the amber is the TEXT.
    //   #d97706 on #ffffff = 3.1858 -- FAILS 4.5:1.
    //   #B36205 on #ffffff = 4.5006 -- passes.
    // This heading is 11px/700 and the three values below it are 13px/600.
    // Neither SIZE is large text (large text is 24px regular or 14pt bold),
    // so all FOUR of those sites sit under the 4.5:1 bar.
    //
    // The WCAG ratio is symmetric in its two arguments, so amber-on-#ffffff
    // (this site) and #ffffff-on-amber resolve to the same constraint against
    // the same #ffffff and the same colour. Measured both directions to
    // confirm rather than infer it: 4.5006 either way.
    //
    // Minimality, STATED NARROWLY: #B36205 clears at 4.5006, and #B46305 --
    // the value an earlier version of this comment named as the next step --
    // is 4.4420 and fails.
    // ⚠ TWO CORRECTIONS. #B46305 IS NOT THE ADJACENT NEIGHBOUR: it raises R
    // and G together and so SKIPS #B46205, which raises R alone and lands
    // between the two at 4.4777. And neither figure proves a minimum. #B36206
    // is lighter than the shipped value and still clears, at 4.5002. So the
    // honest claim is the narrow one above -- the shipped value clears and the
    // step named does not -- and NOT that #B36205 is the lightest amber
    // clearing the bar. DELIBERATELY NOT RE-PICKED: the margins in play are
    // inside measurement noise and the shipped value is correct. Hue
    // moves 32.13 -> 32.07 degrees from the failing #d97706, so it still reads
    // as "attention" and
    // stays 32 degrees off the #dc2626 red. Neither colour is load-bearing
    // on its own in any case: this block is titled, and every row it holds
    // is labelled in words.
    //
    // ⚠ THIS AMBER HAS NO STATED RELATIONSHIP TO --sadanalytics-warning, AND THE TWO
    // ARE NOWHERE NEAR EACH OTHER. admin-tokens.css declares
    // --sadanalytics-warning: #F59E0B, which measures 2.1477 on #ffffff; this #B36205
    // measures 4.5006 on the same ground. They are two different colours
    // serving the same word. A future "unify the warning colour" sweep that
    // reads the token as the source of truth would take this site from
    // passing to less than half the bar, and NOTHING WOULD CATCH IT: this
    // file cannot use the token at all (an email client does not resolve
    // custom properties -- see the file docblock), so no var() census reaches
    // here and no admin-side contrast check renders this template. If that
    // sweep ever runs, the direction is the reverse: --sadanalytics-warning is the one
    // failing on white, and it should move toward this value, not this
    // toward it.
    ?>
    <p style="margin:20px 0 8px;color:#B36205;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php esc_html_e( 'Attention Needed', 'sad-subscription-analytics' ); ?>
    </p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
      <?php if ( null !== $sadanalytics_payload['failed_payment_revenue_at_risk'] && $sadanalytics_payload['failed_payment_revenue_at_risk'] > 0 ) : ?>
      <tr>
        <td style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'Failed payment MRR at risk', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#B36205;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo esc_html( sadanalytics_format_currency( $sadanalytics_payload['failed_payment_revenue_at_risk'], $sadanalytics_payload['currency'] ) ); ?>
        </td>
      </tr>
      <?php endif; ?>
      <?php if ( null !== $sadanalytics_payload['pending_cancellations_count'] && $sadanalytics_payload['pending_cancellations_count'] > 0 ) : ?>
      <tr>
        <td style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'Pending cancellations', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#B36205;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo esc_html( number_format_i18n( (int) $sadanalytics_payload['pending_cancellations_count'] ) ); ?>
        </td>
      </tr>
      <?php endif; ?>
      <?php if ( null !== $sadanalytics_payload['mrr_paused'] && $sadanalytics_payload['mrr_paused'] > 0 ) : ?>
      <tr>
        <td style="padding:8px 0;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'Paused MRR', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;color:#B36205;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo esc_html( sadanalytics_format_currency( $sadanalytics_payload['mrr_paused'], $sadanalytics_payload['currency'] ) ); ?>
        </td>
      </tr>
      <?php endif; ?>
    </table>
  </td>
</tr>
<?php endif; ?>

<!-- Cohort retention -->
<tr>
  <td style="padding:0 24px;">
    <p style="margin:20px 0 8px;color:#1a1a2e;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php esc_html_e( 'Cohort Retention', 'sad-subscription-analytics' ); ?>
    </p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
      <?php if ( null !== $sadanalytics_payload['nrr_live'] ) : ?>
      <tr>
        <td style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( 'Net revenue retention (live)', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#1a1a2e;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo esc_html( sadanalytics_digest_bps_to_pct( $sadanalytics_payload['nrr_live'] ) ); ?>
        </td>
      </tr>
      <?php endif; ?>
      <tr>
        <td style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( '3-month retention', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#1a1a2e;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo esc_html( sadanalytics_digest_bps_to_pct( $sadanalytics_payload['cohorts']['3month'] ) ); ?>
        </td>
      </tr>
      <tr>
        <td style="padding:8px 0;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;"><?php esc_html_e( '6-month retention', 'sad-subscription-analytics' ); ?></td>
        <td align="right" style="padding:8px 0;color:#1a1a2e;font-weight:600;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php echo esc_html( sadanalytics_digest_bps_to_pct( $sadanalytics_payload['cohorts']['6month'] ) ); ?>
        </td>
      </tr>
    </table>
  </td>
</tr>

<?php if ( ! empty( $sadanalytics_payload['pro_gaps'] ) ) : ?>
<!-- What SadAnalytics Pro adds (conditional -- renders only when a gap detector fired) -->
<tr>
  <td style="padding:0 24px;">
    <?php
    // Acquisition line (spec §13 surface 3, tracker 1A.22). Renders the generic
    // "data gaps" SadAnalytics_Email_Digest_Builder collected into $sadanalytics_payload['pro_gaps']:
    // each gap's label, its coarse count (number_format_i18n(); omitted when the
    // detector's count() is null) and a CTA to the detector's cta_url().
    // PROVIDER-AGNOSTIC -- only the generic SadAnalytics_Gap_Detector_Interface surface
    // reaches this template, so no host plugin is named here. Unlike the
    // dashboard hint the digest SHOWS the counts: it is a scheduled email with
    // no warm-render budget.
    //
    // WCAG 1.4.3 -- the CTA link is brand-pink TEXT on the #ffffff card at
    // 13px/600, which is normal text (the 4.5:1 bar). It uses #E6175D, the
    // darker brand pink the CTA button and the hero comment above already record
    // as clearing 4.5:1 as text on this same #ffffff ground; the lighter #e91e63
    // fails the normal-text bar on white, so it is deliberately not reused here.
    ?>
    <p style="margin:20px 0 8px;color:#1a1a2e;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php esc_html_e( 'What SadAnalytics Pro adds', 'sad-subscription-analytics' ); ?>
    </p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
      <?php foreach ( $sadanalytics_payload['pro_gaps'] as $sadanalytics_pro_gap ) : ?>
      <tr>
        <td style="padding:8px 0;border-bottom:1px solid #f0f0f8;color:#4a4a6a;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <?php
          echo esc_html( $sadanalytics_pro_gap['label'] );
          if ( null !== $sadanalytics_pro_gap['count'] ) {
              echo ' ' . esc_html( '(' . number_format_i18n( (int) $sadanalytics_pro_gap['count'] ) . ')' );
          }
          ?>
        </td>
        <td align="right" style="padding:8px 0;border-bottom:1px solid #f0f0f8;font-size:13px;font-family:ui-sans-serif,system-ui,sans-serif;">
          <a href="<?php echo esc_url( $sadanalytics_pro_gap['cta_url'] ); ?>" style="color:#E6175D;font-weight:600;text-decoration:none;"><?php esc_html_e( 'See what Pro adds', 'sad-subscription-analytics' ); ?></a>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
  </td>
</tr>
<?php endif; ?>

<!-- CTA -->
<tr>
  <td style="padding:32px 24px;text-align:center;border-top:1px solid #e2e2ee;">
    <?php
    // WCAG 1.4.3 -- brand-pink site 3 of 3. Ground: here the pink is the FILL
    // and the WHITE lettering sits on it, so the fill is what has to move.
    //   #ffffff on #e91e63 = 4.3473 -- FAILS 4.5:1.
    //   #ffffff on #E6175D = 4.5208 -- passes.
    // 14px/600 is normal text (large text is 24px regular or 14pt bold), so
    // the bar is 4.5:1, not 3:1.
    // This site moves DARKER, matching the admin-wide sweep. That is the
    // OPPOSITE of the header eyebrow, which moves lighter because its pink is
    // text on a dark ground rather than a fill behind white text.
    //
    // ⚠ RECORDED, NOT FIXED -- THIS SITE HAS THE SAME BACKGROUND-DROP
    // EXPOSURE AS THE HEADER. A client that strips declared backgrounds
    // leaves the #ffffff card showing through, and the #ffffff lettering
    // collapses to 1.0000 -- invisible.
    // ⚠ IT IS CLOSABLE, but not by an attribute: this fill is on the <a>
    // itself, where `bgcolor` is not a valid attribute, so closing it means
    // wrapping the link in its own <td bgcolor="#E6175D"> -- a markup change.
    // Left alone deliberately: same owner decision as the header's.
    ?>
    <a href="<?php echo esc_url( $sadanalytics_payload['dashboard_url'] ); ?>"
       style="display:inline-block;background:#E6175D;color:#ffffff;text-decoration:none;font-size:14px;font-weight:600;padding:12px 28px;border-radius:6px;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php esc_html_e( 'Open full dashboard &rarr;', 'sad-subscription-analytics' ); ?>
    </a>
  </td>
</tr>

<!-- Footer -->
<tr>
  <td style="padding:16px 24px;background:#f8f8fc;border-top:1px solid #e2e2ee;text-align:center;">
    <?php
    // WCAG 1.4.3 -- the footer meta text. Ground: the #f8f8fc fill on THIS
    // <td>, not the #ffffff card above it. Measuring against the card would
    // have flattered every number here.
    //   #9b9bb0 on #f8f8fc = 2.5715 -- FAILS 4.5:1, the worst pair in the
    //                                  file that a colour can fix.
    //   #70708E on #f8f8fc = 4.5083 -- passes.
    // 11px/400 is normal text (large text is 24px regular or 14pt bold).
    //
    // Minimality, STATED NARROWLY: #70708E clears at 4.5083, and the step the
    // comment actually took -- R and G each raised by one, to #71718E --
    // measures 4.4500 and fails. (A CHANNEL step; see the green above for why
    // this is not stated as "hue and saturation held".)
    // ⚠ IT IS NOT THE LIGHTEST VALUE CLEARING THE BAR, and an earlier version
    // of this comment read as though it were. #70708F holds the hue EXACTLY
    // (R = G in both, so both are 240.0000 degrees), is lighter than #70708E,
    // and still clears, at 4.5021. DELIBERATELY NOT RE-PICKED: 0.006 of ratio
    // is inside measurement noise and the shipped value is correct. What is
    // corrected here is the CLAIM, not the colour.
    // #70708E also clears the bar on plain #ffffff (4.7757), so a client
    // that ignores the footer fill does not reopen the failure.
    //
    // Every colour in this paragraph is now governed here. It used to carry an
    // "Unsubscribe" link, exempted because a mail client supplies its own link
    // colour; the link is gone, so nothing in the footer is exempt any more.
    ?>
    <p style="margin:0;color:#70708E;font-size:11px;font-family:ui-sans-serif,system-ui,sans-serif;">
      <?php
      // Plain text, no markup and no substitution, so no wp_kses() or printf()
      // and no translators comment to misplace.
      //
      // ⚠ THIS USED TO READ "you are receiving this because you are a site
      // admin", with an Unsubscribe link to the plugin's settings tab. Both
      // halves were wrong for a real recipient: from 1.2.36 the listed
      // addresses are mailed directly and need not be admins, and the link
      // pointed at a wp-admin screen they cannot open. @since 1.2.36
      esc_html_e(
          'You are receiving this because your address is on the weekly digest recipient list.',
          'sad-subscription-analytics'
      );
      ?>
    </p>
  </td>
</tr>

</table><!-- /inner 600px table -->
</td></tr>
</table><!-- /outer full-width table -->

</body>
</html>
