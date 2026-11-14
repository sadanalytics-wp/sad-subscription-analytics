<?php
/**
 * Multi-select filter chip: a button that opens a checkbox list. The HIDDEN
 * INPUT carries the `sadanalytics-report-filter` class and data-filter, exactly like
 * the single <select> chips, so sadanalytics-report-page.js reads its native value and
 * hears its `change` event; the wrapper is only a positioning box.
 *
 * Lives in admin/views/shared/ rather than admin/views/partials/, because
 * SadAnalytics_Partial_Scope::all_renderable() discovers partials from disk and a new
 * file there would add an entry to the characterization class golden. The
 * component's markup is still covered: it renders inside filter-chips.php,
 * which is itself a captured partial.
 *
 * Expects (set by the including partial):
 *   @var string   $sadanalytics_fm_name      URL parameter name.
 *   @var array    $sadanalytics_fm_options   slug => label.
 *   @var string[] $sadanalytics_fm_selected  Selected slugs; empty = all.
 *   @var string   $sadanalytics_fm_value     The value to carry on first paint: '' or the
 *                                   'all' sentinel for All (see the chips rule),
 *                                   the raw URL/default value otherwise (may be
 *                                   the 'current' alias or a comma list).
 *   @var string   $sadanalytics_fm_all_value The value the All state writes: '' for a
 *                                   report with no default, the 'all' sentinel
 *                                   for one that has a default to escape from.
 *   @var string   $sadanalytics_fm_all_label Label of the All box.
 *   @var string   $sadanalytics_fm_separator Separator the value list uses, so the JS
 *                                   joins with the same one the server splits
 *                                   on rather than a retyped literal.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.2.38
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_fm_all = empty( $sadanalytics_fm_selected );
$sadanalytics_fm_id  = 'sadanalytics-filter-multi-' . sanitize_html_class( $sadanalytics_fm_name );

/* The most ticked options the button spells out before it switches to a count.
   TWO IS THE SPEC'S NUMBER, and the spec is what settles it. ⚠ An earlier
   version of this comment justified it as "three labels overflow the 220px
   chip; two fit", which was measured afterwards and is false in both
   directions: the default trio measures about 149px inside a 172px content box
   and would fit, while the two-label pair "Past due, Pending cancellation"
   needs about 186px and ellipsizes. (The trio only MEASURES: at a threshold of
   two it renders as the count, never as three labels. And the pair is in
   status_options() order, which is the order the button joins in -- past_due
   sorts before pending.) Label widths are not stable at any threshold;
   the count is. That is the honest argument for a low threshold, and it is not
   the argument for 2 over 3 -- the spec is. */
$sadanalytics_fm_max_join = 2;

/*
 * THE BUTTON-LABEL RULE, WRITTEN DOWN ONCE, HERE.
 *
 *   nothing ticked             -> the All label
 *   up to MAX_JOIN ticked      -> their labels, in option order, joined by ", "
 *   more than MAX_JOIN ticked  -> the count, e.g. "3 statuses"
 *
 * PHP paints the button and the JS repaints it on every tick, so both have to
 * apply the same rule or the label changes meaning the first time a reader
 * touches the control. Two pieces therefore travel to the JS rather than being
 * retyped there: the JOIN THRESHOLD, in data-max-join, and the COUNT WORDING,
 * in data-count-labels, and the JOIN GLUE, in data-join. The wording has to be
 * pre-rendered because JS cannot do a locale's plural forms or its numerals;
 * the threshold and the glue travel because earlier versions hard-coded them on
 * both sides, which is one rule living in two places and would have let a later
 * edit move only one copy. The JS performs only the join ITSELF, which needs
 * the ticked options and so cannot be pre-rendered at all. See the matching
 * section of assets/js/admin-components.js.
 *
 * Counts at or below the threshold never render as counts, so they are never
 * built.
 */
$sadanalytics_fm_labels = array();
foreach ( $sadanalytics_fm_options as $sadanalytics_fm_slug => $sadanalytics_fm_label ) {
	if ( in_array( (string) $sadanalytics_fm_slug, $sadanalytics_fm_selected, true ) ) {
		$sadanalytics_fm_labels[] = $sadanalytics_fm_label;
	}
}

/* Travels to the JS for the same reason the threshold does, and is translatable
   for the same reason the count wording is: a comma and a space is a Latin
   convention, not a universal one. */
$sadanalytics_fm_join = _x( ', ', 'separator between ticked filter labels on the button', 'sad-subscription-analytics' );

$sadanalytics_fm_counts = array();
for ( $sadanalytics_fm_n = $sadanalytics_fm_max_join + 1; $sadanalytics_fm_n <= count( $sadanalytics_fm_options ); $sadanalytics_fm_n++ ) {
	$sadanalytics_fm_counts[ $sadanalytics_fm_n ] = sprintf(
		/* translators: %s: number of ticked filter options. */
		_n( '%s status', '%s statuses', $sadanalytics_fm_n, 'sad-subscription-analytics' ),
		number_format_i18n( $sadanalytics_fm_n )
	);
}

if ( count( $sadanalytics_fm_labels ) < 1 ) {
	$sadanalytics_fm_text = $sadanalytics_fm_all_label;
} elseif ( count( $sadanalytics_fm_labels ) <= $sadanalytics_fm_max_join ) {
	$sadanalytics_fm_text = implode( $sadanalytics_fm_join, $sadanalytics_fm_labels );
} else {
	$sadanalytics_fm_text = $sadanalytics_fm_counts[ count( $sadanalytics_fm_labels ) ];
}
?>
<div class="sadanalytics-filter-multi" data-all-label="<?php echo esc_attr( $sadanalytics_fm_all_label ); ?>" data-all-value="<?php echo esc_attr( $sadanalytics_fm_all_value ); ?>" data-separator="<?php echo esc_attr( $sadanalytics_fm_separator ); ?>" data-max-join="<?php echo esc_attr( (string) $sadanalytics_fm_max_join ); ?>" data-join="<?php echo esc_attr( $sadanalytics_fm_join ); ?>" data-count-labels="<?php echo esc_attr( wp_json_encode( $sadanalytics_fm_counts ) ); ?>">
	<input type="hidden" class="sadanalytics-report-filter sadanalytics-filter-multi-value" data-filter="<?php echo esc_attr( $sadanalytics_fm_name ); ?>" value="<?php echo esc_attr( $sadanalytics_fm_value ); ?>">
	<button type="button" class="sadanalytics-select sadanalytics-filter-multi-btn" aria-haspopup="true" aria-expanded="false" aria-controls="<?php echo esc_attr( $sadanalytics_fm_id ); ?>">
		<span class="sadanalytics-filter-multi-text"><?php echo esc_html( $sadanalytics_fm_text ); ?></span>
	</button>
	<div id="<?php echo esc_attr( $sadanalytics_fm_id ); ?>" class="sadanalytics-filter-multi-menu" hidden>
		<label class="sadanalytics-filter-multi-opt sadanalytics-filter-multi-opt--all"><input type="checkbox" class="sadanalytics-filter-multi-all"<?php checked( $sadanalytics_fm_all ); ?>> <?php echo esc_html( $sadanalytics_fm_all_label ); ?></label>
		<?php foreach ( $sadanalytics_fm_options as $sadanalytics_fm_slug => $sadanalytics_fm_label ) : ?>
			<label class="sadanalytics-filter-multi-opt"><input type="checkbox" class="sadanalytics-filter-multi-box" value="<?php echo esc_attr( $sadanalytics_fm_slug ); ?>"<?php checked( in_array( (string) $sadanalytics_fm_slug, $sadanalytics_fm_selected, true ) ); ?>> <?php echo esc_html( $sadanalytics_fm_label ); ?></label>
		<?php endforeach; ?>
	</div>
</div>
