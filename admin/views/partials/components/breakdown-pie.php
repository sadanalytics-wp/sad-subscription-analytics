<?php
/**
 * Breakdown pie component — one MRR/Count toggleable pie with two
 * server-rendered legends, reusable across N instances on the same page
 * (e.g. "MRR by billing period" and "Where customers come from").
 *
 * This is an `include`d partial, not a function — the caller sets the
 * `$sadanalytics_bp_*` variables below in its own scope, then does
 * `include SADANALYTICS_PLUGIN_DIR . 'admin/views/partials/components/breakdown-pie.php';`
 * once per instance (task 5). Because it can be included more than once per
 * request, this file declares no functions/classes/constants at top level —
 * only local variables, which is safe to re-run.
 *
 * JS: assets/js/admin-dashboard.js `initBreakdownPies()` finds every
 * `[data-sadanalytics-breakdown-pie-wrap]` on the page and wires each one
 * independently via `initBreakdownPie()`, scoped entirely to that wrapper,
 * so two instances never redraw or hide each other. The legend is fully
 * server-rendered here; JS only colours swatches (from `data-color-index`)
 * and toggles which of the two `[data-sadanalytics-legend]` lists is visible — it
 * never builds legend DOM. JS reads its chart dataset from
 * `window.sadanalyticsDashboard[ $sadanalytics_bp_data_key ]`, which is why
 * `data-sadanalytics-breakdown-data` on the wrapper is load-bearing: omit it and the
 * pie silently receives no data (see task-3-report.md). The other load-bearing
 * attribute is `data-sadanalytics-breakdown-no-data`, emitted only in the no-data state
 * (below): initBreakdownPie() reads it and draws one grey circle instead of a
 * chart. ⚠ It is the ONLY place that decision is made. This file used to also
 * emit `data-sadanalytics-breakdown-min-slices` so the JS could re-apply the same
 * threshold itself; both the attribute and the JS copy of the predicate were
 * removed @since 1.2.34, because the toggle and legends rendered here have to
 * agree with the decision and cannot if it is taken twice.
 *
 * Two distinct empty conditions, do not collapse them:
 *   1. No-data state — the DEFAULT ranking has fewer than $sadanalytics_bp_min_slices
 *      entries. The panel STILL RENDERS IN FULL: same heading, same MRR/Count
 *      toggle (both buttons `disabled`), both legend lists present and empty,
 *      and the wrapper marked data-sadanalytics-breakdown-no-data="1" so
 *      admin-dashboard.js draws one grey circle rather than skipping the
 *      chart. $sadanalytics_bp_empty (caller markup, printed through wp_kses()) takes the
 *      caption slot; passing '' omits that line but still renders the panel.
 *      ⚠ This component used to `return` here, emitting $sadanalytics_bp_empty alone.
 *      That is what let a configured, synced site with one billing cadence and
 *      no referral tags show no pie -- and, once splits-band.php saw both pies
 *      silent, no band at all. (Not a "fresh install": that state never reaches
 *      this component, because dashboard-page.php gates the whole tier on
 *      is_configured(). See splits-band.php's docblock.) Restoring the early
 *      return reintroduces the bug; tests/integration/
 *      test-pie-always-visible-db.php pins the panel's parts by absolute count.
 *   2. Per-unit zero — buckets exist (condition 1 did not trigger) but one
 *      unit's own ranking totals to zero (e.g. every slice has $0 MRR while
 *      still having subscriber counts). That unit's chart area shows a short
 *      translated note instead of an empty circle; the MRR/Count toggle
 *      stays rendered either way.
 *
 * Expected variables (all read from caller scope; every one is defensively
 * coerced below so a missing/malformed variable degrades to the empty
 * state rather than a notice or a fatal):
 *
 * @since 1.2.32
 *
 * @var string $sadanalytics_bp_key          Instance identity, e.g. "billing" | "sources".
 *                                   Emitted as data-sadanalytics-breakdown-pie="<key>" —
 *                                   the per-instance Chart.js handle key in
 *                                   admin-dashboard.js (breakdownPieCharts).
 * @var string $sadanalytics_bp_data_key     Localized-data lookup key, e.g.
 *                                   "billingPeriods" | "referralSources".
 *                                   Emitted as data-sadanalytics-breakdown-data="<dataKey>",
 *                                   read by initBreakdownPie() as
 *                                   window.sadanalyticsDashboard[ dataKey ]. CRITICAL:
 *                                   without this attribute no pie ever
 *                                   receives data (task-3-report.md).
 * @var string $sadanalytics_bp_title        Heading text shown above the toggle.
 * @var array  $sadanalytics_bp_rankings     array( 'mrr' => slices[], 'count' => slices[] ).
 *                                   Each slice: array( 'label' => string,
 *                                   'mrr' => int (cents), 'count' => int,
 *                                   'color_index' => int (optional) ).
 *                                   color_index contract (task 1): a real
 *                                   slice carries 0..9 (a palette index),
 *                                   the merged "Other" slice carries the
 *                                   sentinel -1 ("not a palette lookup, use
 *                                   the reserved muted colour"), and a slice
 *                                   may omit the key entirely (the billing
 *                                   pie has no color_index at all — JS falls
 *                                   back to positional index). Colour is
 *                                   never computed here; only the index is
 *                                   emitted. Pies with a single ranking
 *                                   (billing) pass the same list under both
 *                                   'mrr' and 'count' keys.
 * @var string $sadanalytics_bp_unit_default 'mrr' or 'count' — which legend/toggle
 *                                   starts active. Anything else is treated
 *                                   as 'mrr'.
 * @var string $sadanalytics_bp_caption      Plain caption text rendered below the
 *                                   legends when non-empty AND the pie has
 *                                   data. Escaped with esc_html() — pass an
 *                                   already-translated string, not markup.
 *                                   ⚠ Suppressed entirely in the no-data state,
 *                                   where $sadanalytics_bp_empty takes the same slot: a
 *                                   caption describing slices cannot be shown
 *                                   beside a chart that has none.
 * @var string $sadanalytics_bp_empty        Caller markup printed in the caption slot
 *                                   when the default ranking has fewer than
 *                                   $sadanalytics_bp_min_slices entries, through
 *                                   wp_kses() allowing only a <p> with a
 *                                   class and an <a> with an href
 *                                   ($sadanalytics_bp_empty_allowed below). Pass '' to
 *                                   omit that LINE; the panel itself renders
 *                                   either way. Because it is the
 *                                   only text a no-data pie carries, it is
 *                                   where the caller says WHICH kind of empty
 *                                   this is -- "the figures are not calculated
 *                                   yet" and "nobody is tagged yet" are
 *                                   different facts and the component cannot
 *                                   tell them apart.
 * @var int    $sadanalytics_bp_min_slices   No-data threshold, checked against the
 *                                   DEFAULT ranking's slice count. Floored to
 *                                   1, so a pie with zero slices is always the
 *                                   no-data state. Both production callers pass
 *                                   1, which makes the parameter inert today —
 *                                   it stays because it is the component's
 *                                   contract, not because anything varies it.
 *                                   Read HERE and nowhere else: the outcome
 *                                   travels to the JS as
 *                                   data-sadanalytics-breakdown-no-data, never the
 *                                   threshold itself.
 * @var string $sadanalytics_bp_currency     Currency code passed to
 *                                   sadanalytics_format_currency().
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Defensive coercion — a missing or malformed variable degrades to the
// empty state below rather than a PHP notice.
$sadanalytics_bp_key          = isset( $sadanalytics_bp_key ) ? (string) $sadanalytics_bp_key : '';
$sadanalytics_bp_data_key     = isset( $sadanalytics_bp_data_key ) ? (string) $sadanalytics_bp_data_key : '';
$sadanalytics_bp_title        = isset( $sadanalytics_bp_title ) ? (string) $sadanalytics_bp_title : '';
$sadanalytics_bp_rankings     = ( isset( $sadanalytics_bp_rankings ) && is_array( $sadanalytics_bp_rankings ) ) ? $sadanalytics_bp_rankings : array();
$sadanalytics_bp_unit_default = ( isset( $sadanalytics_bp_unit_default ) && 'count' === $sadanalytics_bp_unit_default ) ? 'count' : 'mrr';
$sadanalytics_bp_caption      = isset( $sadanalytics_bp_caption ) ? (string) $sadanalytics_bp_caption : '';
$sadanalytics_bp_empty        = isset( $sadanalytics_bp_empty ) ? (string) $sadanalytics_bp_empty : '';
// What $sadanalytics_bp_empty may contain: the empty-state paragraph and its one link.
$sadanalytics_bp_empty_allowed = array(
	'p' => array( 'class' => true ),
	'a' => array( 'href' => true ),
);
// Default 1, not 2. 2 was the billing pie's old threshold and made an
// omitted variable grey out a one-slice pie -- contradicting this file's own
// @var prose and the band's "one cadence is real data" rule. @since 1.2.34.
$sadanalytics_bp_min_slices   = isset( $sadanalytics_bp_min_slices ) ? max( 1, (int) $sadanalytics_bp_min_slices ) : 1;
$sadanalytics_bp_currency     = isset( $sadanalytics_bp_currency ) ? (string) $sadanalytics_bp_currency : '';

$sadanalytics_bp_mrr_slices   = ( isset( $sadanalytics_bp_rankings['mrr'] ) && is_array( $sadanalytics_bp_rankings['mrr'] ) ) ? array_values( $sadanalytics_bp_rankings['mrr'] ) : array();
$sadanalytics_bp_count_slices = ( isset( $sadanalytics_bp_rankings['count'] ) && is_array( $sadanalytics_bp_rankings['count'] ) ) ? array_values( $sadanalytics_bp_rankings['count'] ) : array();

// Condition 1: the NO-DATA state. Checked against the DEFAULT
// ranking only — a caller showing the "sources" pie defaulted to Count with
// 1 count-slice but 5 mrr-slices is still "not enough data" for the view
// the user will actually see first.
$sadanalytics_bp_default_slices = ( 'count' === $sadanalytics_bp_unit_default ) ? $sadanalytics_bp_count_slices : $sadanalytics_bp_mrr_slices;

$sadanalytics_bp_no_data = ( count( $sadanalytics_bp_default_slices ) < $sadanalytics_bp_min_slices );

if ( $sadanalytics_bp_no_data ) {
	// Drop the sub-threshold rows rather than rendering them. A lone greyed
	// legend row reads as real data, and the circle beside it is featureless
	// and cannot correspond to it. Emptying both lists also drives the per-unit
	// zero notes below to false by construction (both guards start
	// `count( ... ) > 0`), so a "no MRR to show" note can never appear beside a
	// chart showing nothing at all.
	//
	// ⚠ INERT FOR BOTH PRODUCTION CALLERS TODAY, AND NO TEST CAN FAIL IF IT IS
	// DELETED. Both pass min_slices 1, so no-data means the default ranking is
	// already empty; billing hands the same array to both units, and
	// rank_and_merge_sources() gives its two rankings equal length. A row can
	// only survive to be dropped here if a third party returns asymmetric
	// rankings from sadanalytics_mrr_referral_source_breakdown, or a future caller asks
	// for 2. Kept as defence for exactly those, NOT because anything
	// demonstrates it — do not cite it as a guarded behaviour.
	$sadanalytics_bp_mrr_slices   = array();
	$sadanalytics_bp_count_slices = array();
}

/**
 * Sum one field across a slice list, for server-side percentage maths.
 *
 * @param array  $slices Slice rows.
 * @param string $field  'mrr' or 'count'.
 * @return int
 */
$sadanalytics_bp_sum = static function ( array $slices, $field ) {
	$total = 0;
	foreach ( $slices as $sadanalytics_bp_row ) {
		$total += isset( $sadanalytics_bp_row[ $field ] ) ? (int) $sadanalytics_bp_row[ $field ] : 0;
	}
	return $total;
};

$sadanalytics_bp_mrr_total_mrr     = $sadanalytics_bp_sum( $sadanalytics_bp_mrr_slices, 'mrr' );
$sadanalytics_bp_count_total_count = $sadanalytics_bp_sum( $sadanalytics_bp_count_slices, 'count' );

// Condition 2: per-unit zero. Buckets exist (condition 1 already passed)
// but the unit's own ranking totals to zero, e.g. every referral source has
// $0 attributed MRR this period even though customers are tagged. Distinct
// from condition 1: the toggle still renders either way.
$sadanalytics_bp_mrr_is_zero   = ( count( $sadanalytics_bp_mrr_slices ) > 0 ) && ( 0 === $sadanalytics_bp_mrr_total_mrr );
$sadanalytics_bp_count_is_zero = ( count( $sadanalytics_bp_count_slices ) > 0 ) && ( 0 === $sadanalytics_bp_count_total_count );

// The visible legend label is the WHOLE label (1.2.37). Until pdw.34 it was
// cut at 24 characters with an ellipsis, so "Existing advertiser (from PDW)"
// read "Existing advertiser (fr…" on PDW; the stylesheet now lets a long
// label wrap instead. The title attribute keeps carrying the full label.

/**
 * Render one legend list ('mrr' or 'count').
 *
 * @param array  $sadanalytics_bp_slices Slice rows for this ranking.
 * @param string $sadanalytics_bp_unit   'mrr' or 'count'.
 */
$sadanalytics_bp_render_legend = function ( array $sadanalytics_bp_slices, $sadanalytics_bp_unit ) use ( $sadanalytics_bp_currency, $sadanalytics_bp_mrr_total_mrr, $sadanalytics_bp_count_total_count ) {
	// Denominator for this list's percentages, already computed once above by
	// $sadanalytics_bp_sum over exactly this ranking ('mrr' over the MRR slices,
	// 'count' over the Count slices) -- do not re-sum it per call.
	$sadanalytics_bp_total = ( 'count' === $sadanalytics_bp_unit ) ? $sadanalytics_bp_count_total_count : $sadanalytics_bp_mrr_total_mrr;
	foreach ( $sadanalytics_bp_slices as $sadanalytics_bp_i => $sadanalytics_bp_row ) {
		$sadanalytics_bp_label       = isset( $sadanalytics_bp_row['label'] ) ? (string) $sadanalytics_bp_row['label'] : '';
		$sadanalytics_bp_row_mrr     = isset( $sadanalytics_bp_row['mrr'] ) ? (int) $sadanalytics_bp_row['mrr'] : 0;
		$sadanalytics_bp_row_count   = isset( $sadanalytics_bp_row['count'] ) ? (int) $sadanalytics_bp_row['count'] : 0;
		$sadanalytics_bp_color_index = isset( $sadanalytics_bp_row['color_index'] ) ? (int) $sadanalytics_bp_row['color_index'] : null;
		$sadanalytics_bp_row_val     = ( 'count' === $sadanalytics_bp_unit ) ? $sadanalytics_bp_row_count : $sadanalytics_bp_row_mrr;
		$sadanalytics_bp_visible_val = ( 'count' === $sadanalytics_bp_unit )
			? number_format_i18n( $sadanalytics_bp_row_count )
			: sadanalytics_format_currency( $sadanalytics_bp_row_mrr, $sadanalytics_bp_currency );
		$sadanalytics_bp_visible_pct = (int) round( $sadanalytics_bp_row_val * 100 / max( 1, $sadanalytics_bp_total ) );
		?>
		<li class="sadanalytics-breakdown-legend-row"
			data-idx="<?php echo esc_attr( $sadanalytics_bp_i ); ?>"
			data-color-index="<?php echo esc_attr( null === $sadanalytics_bp_color_index ? '' : $sadanalytics_bp_color_index ); ?>">
			<span class="sadanalytics-breakdown-swatch" data-idx="<?php echo esc_attr( $sadanalytics_bp_i ); ?>" data-color-index="<?php echo esc_attr( null === $sadanalytics_bp_color_index ? '' : $sadanalytics_bp_color_index ); ?>" aria-hidden="true"></span>
			<span class="sadanalytics-breakdown-legend-label" title="<?php echo esc_attr( $sadanalytics_bp_label ); ?>"><?php echo esc_html( $sadanalytics_bp_label ); ?></span>
			<span class="sadanalytics-breakdown-legend-val"><?php echo esc_html( $sadanalytics_bp_visible_val ); ?></span>
			<span class="sadanalytics-breakdown-legend-pct"><?php echo esc_html( $sadanalytics_bp_visible_pct . '%' ); ?></span>
		</li>
		<?php
	}
};
?>
<div class="sadanalytics-breakdown-pie" data-sadanalytics-breakdown-pie-wrap data-sadanalytics-breakdown-pie="<?php echo esc_attr( $sadanalytics_bp_key ); ?>" data-sadanalytics-breakdown-data="<?php echo esc_attr( $sadanalytics_bp_data_key ); ?>"<?php echo $sadanalytics_bp_no_data ? ' data-sadanalytics-breakdown-no-data="1"' : ''; ?>>
	<div class="sadanalytics-breakdown-pie-head">
		<span class="sadanalytics-breakdown-pie-title"><?php echo esc_html( $sadanalytics_bp_title ); ?></span>
		<?php
		// Per-instance, not a shared literal: two of these toggle groups sit on
		// the same page, and an identical aria-label leaves a screen-reader user
		// unable to tell which pie a toggle belongs to.
		$sadanalytics_bp_toggle_label = ( '' !== $sadanalytics_bp_title )
			? sprintf(
				/* translators: %s: title of the chart the toggle belongs to */
				__( '%s: chart value mode', 'sad-subscription-analytics' ),
				$sadanalytics_bp_title
			)
			: __( 'Chart value mode', 'sad-subscription-analytics' );
		?>
		<span class="sadanalytics-breakdown-pie-toggle" role="group" aria-label="<?php echo esc_attr( $sadanalytics_bp_toggle_label ); ?>">
			<?php
			// The real `disabled` attribute, not aria-disabled: it removes the
			// button from the tab order and blocks the click outright, where
			// aria-disabled only announces a state a mouse can still defeat.
			?>
			<button type="button" class="sadanalytics-breakdown-mode<?php echo ( 'mrr' === $sadanalytics_bp_unit_default ) ? ' sadanalytics-is-active' : ''; ?>" data-sadanalytics-breakdown-mode="mrr" aria-pressed="<?php echo ( 'mrr' === $sadanalytics_bp_unit_default ) ? 'true' : 'false'; ?>"<?php echo $sadanalytics_bp_no_data ? ' disabled' : ''; ?>><?php esc_html_e( 'MRR', 'sad-subscription-analytics' ); ?></button>
			<button type="button" class="sadanalytics-breakdown-mode<?php echo ( 'count' === $sadanalytics_bp_unit_default ) ? ' sadanalytics-is-active' : ''; ?>" data-sadanalytics-breakdown-mode="count" aria-pressed="<?php echo ( 'count' === $sadanalytics_bp_unit_default ) ? 'true' : 'false'; ?>"<?php echo $sadanalytics_bp_no_data ? ' disabled' : ''; ?>><?php esc_html_e( 'Count', 'sad-subscription-analytics' ); ?></button>
		</span>
	</div>
	<div class="sadanalytics-breakdown-pie-body">
		<div class="sadanalytics-breakdown-pie-chart">
			<canvas class="sadanalytics-breakdown-canvas" height="150" aria-hidden="true"></canvas>
			<?php if ( $sadanalytics_bp_mrr_is_zero ) : ?>
				<p class="sadanalytics-breakdown-empty-note" data-sadanalytics-breakdown-empty-note="mrr"<?php echo ( 'mrr' !== $sadanalytics_bp_unit_default ) ? ' hidden' : ''; ?>><?php esc_html_e( 'No MRR to show for this view yet.', 'sad-subscription-analytics' ); ?></p>
			<?php endif; ?>
			<?php if ( $sadanalytics_bp_count_is_zero ) : ?>
				<p class="sadanalytics-breakdown-empty-note" data-sadanalytics-breakdown-empty-note="count"<?php echo ( 'count' !== $sadanalytics_bp_unit_default ) ? ' hidden' : ''; ?>><?php esc_html_e( 'No customers to show for this view yet.', 'sad-subscription-analytics' ); ?></p>
			<?php endif; ?>
		</div>
		<ul class="sadanalytics-breakdown-legend" data-sadanalytics-legend="mrr"<?php echo ( 'mrr' !== $sadanalytics_bp_unit_default ) ? ' hidden' : ''; ?>>
			<?php $sadanalytics_bp_render_legend( $sadanalytics_bp_mrr_slices, 'mrr' ); ?>
		</ul>
		<ul class="sadanalytics-breakdown-legend" data-sadanalytics-legend="count"<?php echo ( 'count' !== $sadanalytics_bp_unit_default ) ? ' hidden' : ''; ?>>
			<?php $sadanalytics_bp_render_legend( $sadanalytics_bp_count_slices, 'count' ); ?>
		</ul>
	</div>
	<?php
	// One slot, two occupants, never both. A no-data pie shows the caller's
	// empty-state markup -- which is the only line here with anything useful
	// to say, and which carries a link esc_html() would destroy, hence
	// wp_kses() with the paragraph-and-link allowlist above. A populated pie
	// shows its plain-text caption, escaped exactly as before. Passing '' for
	// $sadanalytics_bp_empty still renders nothing in the no-data case.
	if ( $sadanalytics_bp_no_data ) :
		echo wp_kses( $sadanalytics_bp_empty, $sadanalytics_bp_empty_allowed );
	elseif ( '' !== $sadanalytics_bp_caption ) :
		?>
		<p class="sadanalytics-breakdown-pie-caption"><?php echo esc_html( $sadanalytics_bp_caption ); ?></p>
		<?php
	endif;
	?>
</div>
