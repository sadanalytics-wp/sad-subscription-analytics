<?php
/**
 * Dashboard "splits" band: two breakdown pies below the hero -- MRR by
 * billing period (left) and Where customers come from / referral source
 * (right). Each renders through the shared
 * admin/views/partials/components/breakdown-pie.php component (task 4);
 * this file only assembles each instance's variables and lays out the band.
 *
 * The billing pie previously rendered inline inside hero.php's left column
 * (@since 1.2.28); moved here @since 1.2.32 so a second pie (referral
 * source) could join it without further crowding the hero.
 *
 * ⚠ THE BAND ALWAYS RENDERS, AND SO DO BOTH PIES. @since 1.2.34. There is no
 * layout variant, no per-panel condition and no early return: the grid is
 * always two columns, and a pie with nothing to chart shows a grey circle
 * (breakdown-pie.php's no-data state) instead of removing itself.
 *
 * This file used to do the opposite, and the reasoning is worth keeping
 * because it was locally sound and still produced a user-visible bug. Each
 * pie hid itself when it had too little data; this file then mirrored
 * breakdown-pie.php's own gate to pick between a two-column and a stacked
 * layout, and returned entirely when NEITHER pie had a chart -- so the whole
 * band vanished, taking the "tag your customers" prompt with it. The prompt
 * existed precisely for that state and was the thing guaranteed never to be
 * seen in it.
 *
 * ⚠ THE STATE THAT REPRODUCED IT IS NOT "A FRESH INSTALL", THOUGH THAT IS WHAT
 * THIS DOCBLOCK, THE TESTS AND THE COMMIT MESSAGE ALL SAID FIRST. On a
 * genuinely fresh install `dashboard-page.php` takes its `! $sadanalytics_is_configured`
 * branch and this band is never included at all -- `is_configured()` is "at
 * least one active provider", so the band's absence there was never the bug.
 * The real trigger is a CONFIGURED, SYNCED site with fewer than two billing
 * cadences and no referral tags: a single-plan monthly business. That
 * distinction changes who lost what, which is why it is worth the paragraph --
 * such a site HAS customers, so what disappeared was the tagging prompt, not
 * one of the not-calculated-yet lines.
 *
 * Two smaller things went with the early return, and both were pure cost:
 *   - the two "does this pie render a chart" predicates, which duplicated the
 *     component's own threshold logic here so the two could drift apart. They
 *     had already drifted once (fix round 2, when a markup-presence check
 *     pinned the band to a 50/50 grid with zero tagged customers).
 *   - the .sadanalytics-splits-band-one variant, which only ever described a layout
 *     reachable when one pie was missing. None can be now.
 *
 * What this file still decides is which EMPTY MESSAGE each pie carries. See
 * $sadanalytics_sb_empty_markup() below: TWO outcomes. A pie says something SPECIFIC
 * only when it has the standing to -- its own metric published AND the site has
 * customers -- and there is now exactly ONE specific sentence in the feature,
 * the tagging prompt, kept because it is the only one a reader can act on.
 * Everything else gets one generic line that describes the PANEL and claims
 * nothing about the site.
 *
 * ⚠ THAT SHAPE IS THE RESULT OF FIVE FALSE SENTENCES IN A ROW, each found by a
 * separate review round: (1) deciding from the customer count alone, (2)
 * inverting two sentences by short-circuiting on publication, (3) inferring a
 * completed sync from a published row, (4) "No customers found yet." on a site
 * that had disconnected a provider, (5) "No active subscriptions to break down
 * yet." for the same provider-scope reason. Every one of them was a sentence
 * trying to characterise the SITE from a provider-scoped number. The generic
 * line survived all five reviews unbroken. The closure's own comment carries
 * the detail.
 *
 * Expects in scope: $sadanalytics_billing_periods (array; ordered { label, days,
 * mrr, count } buckets from
 * SadAnalytics_Metrics_Reader::get_combined_dashboard_extras()['billing_periods'],
 * @since 1.2.28), $sadanalytics_referral_sources (array { by_mrr, by_count,
 * tagged_in_pie, tagged_without_subscription, total_customers } from the
 * same extras call's 'referral_sources' key, @since 1.2.32),
 * $sadanalytics_dash_currency (string).
 *
 * @since 1.2.32
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_sb_currency  = isset( $sadanalytics_dash_currency ) ? (string) $sadanalytics_dash_currency : sadanalytics_get_majority_currency();
$sadanalytics_sb_billing   = ( isset( $sadanalytics_billing_periods ) && is_array( $sadanalytics_billing_periods ) ) ? $sadanalytics_billing_periods : array();
$sadanalytics_sb_referral  = ( isset( $sadanalytics_referral_sources ) && is_array( $sadanalytics_referral_sources ) ) ? $sadanalytics_referral_sources : array();
$sadanalytics_sb_by_mrr    = ( isset( $sadanalytics_sb_referral['by_mrr'] ) && is_array( $sadanalytics_sb_referral['by_mrr'] ) ) ? $sadanalytics_sb_referral['by_mrr'] : array();
$sadanalytics_sb_by_count  = ( isset( $sadanalytics_sb_referral['by_count'] ) && is_array( $sadanalytics_sb_referral['by_count'] ) ) ? $sadanalytics_sb_referral['by_count'] : array();
$sadanalytics_sb_tagged    = isset( $sadanalytics_sb_referral['tagged_in_pie'] ) ? (int) $sadanalytics_sb_referral['tagged_in_pie'] : 0;
$sadanalytics_sb_orphans   = isset( $sadanalytics_sb_referral['tagged_without_subscription'] ) ? (int) $sadanalytics_sb_referral['tagged_without_subscription'] : 0;
$sadanalytics_sb_customers = isset( $sadanalytics_sb_referral['total_customers'] ) ? (int) $sadanalytics_sb_referral['total_customers'] : 0;
// Default FALSE when absent, deliberately: an unknown publication state must
// read as "not published yet", whose message claims nothing about the site. The
// opposite default would make a missing variable assert a fact.
$sadanalytics_sb_billing_pub  = ! empty( $sadanalytics_billing_published );
$sadanalytics_sb_referral_pub = ! empty( $sadanalytics_referral_published );

// Each pie's default unit and its no-data threshold. Billing's minimum is 1,
// not 2: a site where every customer pays monthly has REAL data, and the pie
// says so ("Monthly -- 100%"). Greying that out would hide a true fact, which
// is the same mistake as hiding the panel.
$sadanalytics_sb_billing_min_slices    = 1;
$sadanalytics_sb_billing_unit_default  = 'mrr';
$sadanalytics_sb_sources_min_slices    = 1;
$sadanalytics_sb_sources_unit_default  = 'mrr';

// ---- Which kind of empty is this? TWO outcomes, and the fact that decides
// between them is one neither pie can work out from its own slices.
//
// ⚠ THE FIRST DRAFT OF THIS USED `0 === $sadanalytics_sb_customers` ALONE AND SHIPPED A
// FALSE STATEMENT. The customer count LIVE-COMPUTES when its metric row is
// missing; these two breakdowns do not. So in the window between a sync's fetch
// stage and STAGE_METRICS -- every first sync, plus any run whose chain aborted
// after fetch -- the count is already positive while the breakdowns are still
// unpublished, and the band cheerfully told a site with hundreds of active
// subscriptions that it had none. On master that state printed nothing at all,
// so the bug was introduced by replacing silence with a claim.
//
// ⚠⚠ AND NEITHER OF THE NEXT TWO ATTEMPTS GOT IT RIGHT EITHER. BOTH FAILED THE
// SAME WAY: THEY SAID SOMETHING ABOUT A SYNC.
//
// Attempt 2 short-circuited on publication, which inverted two sentences.
// Attempt 3 fixed the inversion by reasoning that STAGE_METRICS publishes
// unconditionally, so a published row proves a sync completed. THAT PREMISE IS
// FALSE, and this file's own sibling correction says so: publish_combined_dashboard_metrics()
// is ALSO reached from SadAnalytics_Recalc::recalc(), on every manual-record
// create, update, cancel, delete and mark-paid, and both detected-subscription
// write-backs. A published row proves a METRICS RUN. It says nothing about a
// sync. On a manual-only install -- explicitly supported; the dashboard's own
// unconfigured empty state offers "or add manual payments" -- a reader who has
// never synced and never will could be told their last sync found nothing.
//
// ⚠ THE RULE THAT SURVIVES: THIS PARTIAL MUST NOT MENTION A SYNC, because
// on a manual-only install THERE IS NO SYNC and no signal can make a sentence
// about one true. That ground is the whole argument and does not rest on cost.
//
// (The cost sub-argument has now been wrong in BOTH directions, so here it is
// settled once. sync_has_run_this_install() queries sync_jobs.
// SadAnalytics_Admin::has_completed_sync() short-circuits on an autoloaded option -- but
// only AFTER a sync has completed, so on the manual-only install this rule
// exists for, it runs an uncached COUNT(*) every time. The dashboard warm path
// is pinned at EXACTLY 4 by test-batch-b-dashboard-budget-db.php, not bounded
// at 5, so there is no headroom for it. Cost was a real objection after all --
// it is simply not the one that decides this.)
//
// ⚠⚠ AND THE FOUR-STATE VERSION OF THIS MESSAGE WAS WRONG TOO, in a state its
// own table never enumerated: a site that DISCONNECTS a provider after syncing.
// count_customers_total() filters to ACTIVE providers; the Customers report
// does not. So the count reads 0 while the report still lists every one of that
// provider's customers, and "No customers found yet." was a flat contradiction
// of the page one menu item away. Owner's decision after that fourth failure:
// collapse to TWO outcomes and stop trying to characterise the site at all.
//
//   published AND customers -> a real, specific, sayable fact.
//   anything else           -> "Nothing to break down yet."
//
// The second sentence is true in every state that reaches it, including the
// disconnected-provider one, because it describes THIS PANEL and nothing else.
$sadanalytics_sb_no_customers = ( 0 === $sadanalytics_sb_customers );

/**
 * Build one pie's empty-state markup.
 *
 * TWO outcomes, owner's decision. The pie says something SPECIFIC only when it
 * has the standing to: this metric is published AND the site has customers.
 * Everything else gets one sentence that asserts nothing about the site beyond
 * this panel.
 *
 * @param bool   $published Whether this pie's metric row exists.
 * @param string $empty_msg Escaped specific sentence, this pie's own.
 * @return string
 */
$sadanalytics_sb_empty_markup = function ( $published, $empty_msg ) use ( $sadanalytics_sb_no_customers ) {
	// '' means "this pie has no specific sentence worth showing" -- it falls
	// through to the generic line rather than to silence. Silence is what
	// master did here and it is worse: a grey circle with no caption reads as
	// a broken chart. The generic line is true in this branch too, because the
	// pie only reaches any of this when it has nothing to chart.
	if ( $published && ! $sadanalytics_sb_no_customers && '' !== $empty_msg ) {
		return $empty_msg;
	}
	// "Nothing to break down yet", not "your figures are not ready": the second
	// is false in half of this branch. Published-with-no-customers lands here,
	// and there the figures ARE ready -- there is simply nothing in them. This
	// sentence is true of every state that reaches it, and it is scoped to THIS
	// PANEL rather than to the site, which matters when the hero above is full
	// of numbers and only one pie is empty.
	return sprintf(
		'<p class="sadanalytics-breakdown-pie-empty">%s</p>',
		esc_html__( 'Nothing to break down yet.', 'sad-subscription-analytics' )
	);
};

// ---- Left: MRR by billing period. One ranking reused under both units, no
// caption. Draws from a SINGLE cadence (see $sadanalytics_sb_billing_min_slices above).
// ⚠ TWO different situations reach the grey state, not one: a site with no
// active subscriptions, AND a site whose billing metric is simply not published
// yet -- the reader returns an empty array for both. An earlier draft of this
// comment said "only a site with no active subscriptions at all", which is the
// very confusion the block above exists to correct, restated 25 lines below it.
// $sadanalytics_sb_empty_markup() is what tells them apart.
//
// Both columns always print, each pie included straight into its column, so
// breakdown-pie.php's own escaped output is what reaches the page. The grid is
// always the two-column one: breakdown-pie.php always emits a panel, so the old
// "one" variant, the two "does this pie render a chart" predicates and the
// whole-band early return went -- they existed only to decide between layouts
// that no longer differ.
?>
<div class="sadanalytics-splits-band sadanalytics-splits-band-two">
	<section class="sadanalytics-band">
		<div class="sadanalytics-band-body">
<?php
$sadanalytics_bp_key          = 'billing';
$sadanalytics_bp_data_key     = 'billingPeriods';
$sadanalytics_bp_title        = __( 'MRR by billing period', 'sad-subscription-analytics' );
$sadanalytics_bp_rankings     = array(
	'mrr'   => $sadanalytics_sb_billing,
	'count' => $sadanalytics_sb_billing,
);
$sadanalytics_bp_unit_default = $sadanalytics_sb_billing_unit_default;
$sadanalytics_bp_caption      = '';
// ⚠ NO SPECIFIC SENTENCE FOR THIS PIE. Passing '' means the generic line is
// used in every empty state, which is the owner's decision and the FIFTH
// correction to this message.
//
// It briefly said "No active subscriptions to break down yet." That is
// PROVIDER-SCOPED and the sentence was not: compute_billing_period_breakdown()
// filters to active providers, SadAnalytics_Report_Subscriptions does not. Disconnect
// one of two providers and the band asserted the site had no active
// subscriptions while the Subscriptions report, one menu item away, listed
// them. Same root as the fourth failure, in a new place, because the collapse
// to two outcomes hardened only the generic branch.
//
// It is also not actionable -- there is nothing a reader DOES about having no
// billing cadences -- which is the test the owner set for keeping a specific
// sentence at all. On master this pie said nothing here, so no information is
// lost. The tagging prompt below is now the only specific sentence in the
// feature, and it is the only one that asks the reader to do something.
$sadanalytics_bp_empty        = $sadanalytics_sb_empty_markup( $sadanalytics_sb_billing_pub, '' );
$sadanalytics_bp_min_slices   = $sadanalytics_sb_billing_min_slices;
$sadanalytics_bp_currency     = $sadanalytics_sb_currency;
include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/components/breakdown-pie.php';
?>
		</div>
	</section>
<?php

// ---- Right: where customers come from (referral source). A single tagged
// source is still worth showing (min_slices 1); zero tags is the grey state.
// ⚠ The link appears in exactly ONE outcome: published, customers exist, and
// nothing tagged. FOUR others suppress it -- the three non-specific states
// (nothing to tag yet, or nothing known yet), plus the orphan branch of the
// fourth, where those customers ARE tagged and the link would ask them to redo
// it. (An earlier version of this note said "the other three", counting the
// states and forgetting that the fourth splits in two.)
$sadanalytics_sb_customers_url = add_query_arg(
	array(
		'page'                            => SadAnalytics_Admin_Pages::SLUG_CUSTOMERS,
		SadAnalytics_Admin_Pages::URL_PARAM_RANGE => SadAnalytics_Report_Range::PRESET_ALL_TIME,
	),
	admin_url( 'admin.php' )
);
// THE ONE SPECIFIC SENTENCE LEFT IN THIS FEATURE, and it survives only because
// it is the one a reader can act on.
//
// It requires $sadanalytics_sb_orphans === 0. "Nothing is tagged" and "everything tagged
// has lapsed" are different facts, and sending the second reader to the
// Customers report asks them to redo work they have already done. The two
// queries behind tagged_in_pie and tagged_without_subscription PARTITION the
// tagged population exactly, so both being zero means nobody is tagged anywhere
// -- which is what makes this sentence true rather than merely plausible.
//
// ⚠ THE ORPHAN CASE GETS THE GENERIC LINE, NOT A SENTENCE OF ITS OWN. It had
// one; it said "%s tagged customers have no active subscription", and "active"
// there is PROVIDER-SCOPED while the sentence was not -- a tagged customer
// holding a genuinely active subscription on a DISCONNECTED provider is counted
// as an orphan, and the Customers report shows them as Active on the next page.
// Same root as the billing sentence above and the fourth failure before it.
if ( $sadanalytics_sb_orphans > 0 ) {
	$sadanalytics_sb_sources_specific = '';
} else {
	$sadanalytics_sb_sources_specific = sprintf(
		'<p class="sadanalytics-breakdown-pie-empty">%1$s <a href="%2$s">%3$s</a></p>',
		esc_html__( 'No customers are tagged with a referral source yet.', 'sad-subscription-analytics' ),
		esc_url( $sadanalytics_sb_customers_url ),
		esc_html__( 'Tag customers in the Customers report.', 'sad-subscription-analytics' )
	);
}
$sadanalytics_sb_sources_empty = $sadanalytics_sb_empty_markup( $sadanalytics_sb_referral_pub, $sadanalytics_sb_sources_specific );

// Sentence 1 counts only the customers this chart actually shows (tagged AND
// holding a qualifying subscription), so it must not claim to be the count of
// "customers tagged with a referral source" -- sentence 2 then adds the tagged
// customers held back, and the two would contradict each other.
//
// ⚠⚠ THE RATIO IS ONLY PRINTED WHEN IT IS COHERENT, AND THIS BRANCH IS WHY.
// The numerator comes from the referral metric row and the denominator from the
// customer_count row. Until 1.2.34 only publish_combined_dashboard_metrics()
// wrote either, so they always moved together and tagged <= total held by
// construction. This branch added a listener that republishes the REFERRAL ROW
// ALONE on every tag change -- so the two rows can now be from different
// moments, and the pairing that made the arithmetic safe is gone.
//
// Reachable: a metrics run publishes customer_count = 0 while a provider is
// disconnected; the provider is reconnected (a routine key rotation); the admin
// tags one customer before the next sync reaches STAGE_METRICS. The referral row
// republishes with tagged_in_pie = 1, the customer_count row still reads 0, and
// the caption would print "1 of 0 customers are tagged and included here."
//
// Dropping the denominator is the honest response, not flooring it: a floor
// would invent a total, and a stale-low total is wrong in the same way whether
// or not it is smaller than the numerator. Say only the number we trust.
if ( $sadanalytics_sb_tagged > $sadanalytics_sb_customers ) {
	$sadanalytics_sb_caption = sprintf(
		/* translators: %s: number of customers included in this chart */
		_n(
			'%s customer is tagged and included here.',
			'%s customers are tagged and included here.',
			$sadanalytics_sb_tagged,
			'sad-subscription-analytics'
		),
		number_format_i18n( $sadanalytics_sb_tagged )
	);
} else {
	$sadanalytics_sb_caption = sprintf(
		/* translators: 1: number of customers included in this chart, 2: total customer count */
		_n(
			'%1$s of %2$s customer is tagged and included here.',
			'%1$s of %2$s customers are tagged and included here.',
			$sadanalytics_sb_customers,
			'sad-subscription-analytics'
		),
		number_format_i18n( $sadanalytics_sb_tagged ),
		number_format_i18n( $sadanalytics_sb_customers )
	);
}
if ( $sadanalytics_sb_orphans > 0 ) {
	// _n(), not __() + sprintf: one orphan is the single most likely value
	// (one tagged customer whose subscription cancelled) and a single msgid
	// cannot carry both grammatical forms for any locale.
	//
	// ⚠ "FROM A CONNECTED SOURCE" IS LOAD-BEARING, NOT PADDING. The number
	// comes from compute_referral_source_breakdown()'s second query, whose
	// NOT EXISTS is scoped `s.provider_id IN ( active providers )`. A customer
	// holding a live, paying subscription on a provider you have DISCONNECTED
	// therefore counts here -- disconnecting deletes nothing, it only flips the
	// provider row to inactive. Without the qualifier this sentence told you
	// they had no active subscription while the Customers report, which applies
	// no provider filter, listed them as Active on the next page.
	//
	// This defect PRE-DATES the always-render work and was found by looking for
	// its pattern: a provider-scoped number used to make a statement about the
	// whole business. Five sentences on this band failed that way before it.
	$sadanalytics_sb_caption .= ' ' . sprintf(
		/* translators: %s: number of tagged customers excluded because they have no qualifying subscription */
		_n(
			'%s more tagged customer has no active subscription from a connected source and is not shown here.',
			'%s more tagged customers have no active subscription from a connected source and are not shown here.',
			$sadanalytics_sb_orphans,
			'sad-subscription-analytics'
		),
		number_format_i18n( $sadanalytics_sb_orphans )
	);
}

?>
	<section class="sadanalytics-band">
		<div class="sadanalytics-band-body">
<?php
$sadanalytics_bp_key          = 'sources';
$sadanalytics_bp_data_key     = 'referralSources';
$sadanalytics_bp_title        = __( 'Where customers come from', 'sad-subscription-analytics' );
$sadanalytics_bp_rankings     = array(
	'mrr'   => $sadanalytics_sb_by_mrr,
	'count' => $sadanalytics_sb_by_count,
);
// Defaults to MRR (plan-specified, confirmed in task 5 fix round 1): keeps
// this pie consistent with the billing pie beside it, and MRR is the
// commercial question -- the toggle is right there for anyone who wants
// counts instead.
$sadanalytics_bp_unit_default = $sadanalytics_sb_sources_unit_default;
$sadanalytics_bp_caption      = $sadanalytics_sb_caption;
$sadanalytics_bp_empty        = $sadanalytics_sb_sources_empty;
$sadanalytics_bp_min_slices   = $sadanalytics_sb_sources_min_slices;
$sadanalytics_bp_currency     = $sadanalytics_sb_currency;
include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/components/breakdown-pie.php';
?>
		</div>
	</section>
</div>
