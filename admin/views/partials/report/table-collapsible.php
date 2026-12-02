<?php
/**
 * Collapsed accordion for a collapsible-grouped report (date buckets or tenure
 * bands; see SadAnalytics_Report_Group::is_collapsible_dimension()). Each aggregate row (from
 * SadAnalytics_Report::group_aggregates()) is a summary: label, count, and one true total per
 * money `sum` column (report-labelled). Rows with a resolvable date range are
 * clickable (sadanalytics-report-page.js fills the panel with the group's individual rows on
 * expand); tenure bands (and an unparseable/NULL-date bucket) render non-interactive
 * (expanding a NULL-date bucket would otherwise scope to an empty range = the whole
 * dataset; tenure bands have no date range to expand into at all). The "Expand all"
 * action is only shown when at least one row is expandable. Collapsed by default.
 *
 * Expects in scope: $sadanalytics_report (SadAnalytics_Report), $sadanalytics_rows (aggregate rows),
 * $sadanalytics_group (collapsible dimension slug), $sadanalytics_currency (string).
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Resolved active range (set by the render sites). Expand bounds are clamped to it
// so a boundary bucket's drill-down matches the range-bounded summary count.
$sadanalytics_active_start = isset( $sadanalytics_active_start ) ? (string) $sadanalytics_active_start : '';
$sadanalytics_active_end   = isset( $sadanalytics_active_end ) ? (string) $sadanalytics_active_end : '';

$sadanalytics_cols     = $sadanalytics_report->columns();
$sadanalytics_sum_keys = array();
$sadanalytics_sum_tips = array();
foreach ( $sadanalytics_report->sum_column_keys() as $sadanalytics_k ) {
	$sadanalytics_sum_keys[ $sadanalytics_k ] = $sadanalytics_cols[ $sadanalytics_k ]['label'];
	$sadanalytics_sum_tips[ $sadanalytics_k ] = isset( $sadanalytics_cols[ $sadanalytics_k ]['tip'] ) ? $sadanalytics_cols[ $sadanalytics_k ]['tip'] : '';
}
$sadanalytics_has_rows = ! empty( $sadanalytics_rows );
// Resolve each group's expand range once (pure key_to_range), keyed by grp_key, and
// reuse it in the render loop below instead of recomputing per row. Also decides
// whether the "Expand all" action shows (tenure bands resolve to no range -> hidden).
$sadanalytics_ranges         = array();
$sadanalytics_any_expandable = false;
foreach ( (array) $sadanalytics_rows as $sadanalytics_probe ) {
	$sadanalytics_gk                = (string) $sadanalytics_probe['grp_key'];
	$sadanalytics_ranges[ $sadanalytics_gk ] = SadAnalytics_Report_Group::key_to_range( $sadanalytics_group, $sadanalytics_gk, $sadanalytics_report );
	if ( '' !== $sadanalytics_ranges[ $sadanalytics_gk ]['start'] ) {
		$sadanalytics_any_expandable = true;
	}
}
$sadanalytics_colspan  = 2 + count( $sadanalytics_sum_keys ); // period + count + one per sum column
$sadanalytics_grand    = array_fill_keys( array_keys( $sadanalytics_sum_keys ), 0 );
$sadanalytics_excluded = array();
foreach ( (array) $sadanalytics_rows as $sadanalytics_g ) {
	foreach ( $sadanalytics_sum_keys as $sadanalytics_k => $sadanalytics_lbl ) {
		$sadanalytics_grand[ $sadanalytics_k ] += (int) ( isset( $sadanalytics_g['totals'][ $sadanalytics_k ] ) ? $sadanalytics_g['totals'][ $sadanalytics_k ] : 0 );
	}
	foreach ( (array) $sadanalytics_g['excluded'] as $sadanalytics_c ) {
		$sadanalytics_excluded[ $sadanalytics_c ] = $sadanalytics_c;
	}
}
?>
<div class="sadanalytics-collapsible" data-sadanalytics-collapsible data-report="<?php echo esc_attr( $sadanalytics_report->id() ); ?>" data-group="<?php echo esc_attr( $sadanalytics_group ); ?>">
	<?php if ( $sadanalytics_has_rows && $sadanalytics_any_expandable ) : ?>
	<div class="sadanalytics-collapsible-actions">
		<button type="button" class="sadanalytics-btn sadanalytics-btn-ghost" data-sadanalytics-expand-all aria-expanded="false"><?php esc_html_e( 'Expand all', 'sad-subscription-analytics' ); ?></button>
	</div>
	<?php endif; ?>
	<table class="sadanalytics-report-table sadanalytics-collapsible-table widefat">
		<thead>
			<tr>
				<th><?php echo esc_html( SadAnalytics_Report_Group::summary_col_label( $sadanalytics_group ) ); ?></th>
				<th class="sadanalytics-num"><?php esc_html_e( 'Count', 'sad-subscription-analytics' ); ?></th>
				<?php foreach ( $sadanalytics_sum_keys as $sadanalytics_k => $sadanalytics_lbl ) : ?>
					<th class="sadanalytics-num"><?php echo esc_html( $sadanalytics_lbl ); ?><?php if ( ! empty( $sadanalytics_sum_tips[ $sadanalytics_k ] ) ) { sadanalytics_metric_tip( $sadanalytics_sum_tips[ $sadanalytics_k ] ); } ?></th>
				<?php endforeach; ?>
			</tr>
		</thead>
		<tbody>
		<?php if ( ! $sadanalytics_has_rows ) : ?>
			<tr class="sadanalytics-empty-row"><td colspan="<?php echo (int) $sadanalytics_colspan; ?>"><?php esc_html_e( 'No records match these filters.', 'sad-subscription-analytics' ); ?></td></tr>
		<?php else : ?>
			<?php
			foreach ( $sadanalytics_rows as $sadanalytics_g ) :
				$sadanalytics_range      = $sadanalytics_ranges[ (string) $sadanalytics_g['grp_key'] ]; // Resolved once above (array copy; clamps below stay local).
				$sadanalytics_expandable = ( '' !== $sadanalytics_range['start'] );
				// Clamp to the active range (dates are 'Y-m-d', so string compare == chronological).
				if ( $sadanalytics_expandable ) {
					if ( '' !== $sadanalytics_active_start && $sadanalytics_active_start > $sadanalytics_range['start'] ) {
						$sadanalytics_range['start'] = $sadanalytics_active_start;
					}
					if ( '' !== $sadanalytics_active_end && $sadanalytics_active_end < $sadanalytics_range['end'] ) {
						$sadanalytics_range['end'] = $sadanalytics_active_end;
					}
				}
				?>
				<tr class="sadanalytics-group-summary<?php echo $sadanalytics_expandable ? '' : ' sadanalytics-is-static'; ?>"
					<?php if ( $sadanalytics_expandable ) : ?>
					role="button" tabindex="0" aria-expanded="false"
					data-grp-key="<?php echo esc_attr( $sadanalytics_g['grp_key'] ); ?>"
					data-grp-start="<?php echo esc_attr( $sadanalytics_range['start'] ); ?>"
					data-grp-end="<?php echo esc_attr( $sadanalytics_range['end'] ); ?>"
					<?php endif; ?>>
					<td class="sadanalytics-group-label"><?php if ( $sadanalytics_expandable ) : ?><span class="sadanalytics-group-chevron" aria-hidden="true"></span><?php endif; ?><?php echo esc_html( $sadanalytics_g['label'] ); ?></td>
					<td class="sadanalytics-num"><?php echo esc_html( number_format_i18n( (int) $sadanalytics_g['count'] ) ); ?></td>
					<?php foreach ( $sadanalytics_sum_keys as $sadanalytics_k => $sadanalytics_lbl ) : ?>
						<td class="sadanalytics-num"><?php echo esc_html( sadanalytics_format_currency( (int) ( isset( $sadanalytics_g['totals'][ $sadanalytics_k ] ) ? $sadanalytics_g['totals'][ $sadanalytics_k ] : 0 ), $sadanalytics_currency ) ); ?></td>
					<?php endforeach; ?>
				</tr>
				<?php if ( $sadanalytics_expandable ) : ?>
				<tr class="sadanalytics-group-panel" hidden>
					<td colspan="<?php echo (int) $sadanalytics_colspan; ?>" data-sadanalytics-group-body></td>
				</tr>
				<?php endif; ?>
			<?php endforeach; ?>
		<?php endif; ?>
		</tbody>
		<?php if ( $sadanalytics_has_rows ) : ?>
		<tfoot>
			<tr class="sadanalytics-grand-total">
				<td><?php esc_html_e( 'Grand total', 'sad-subscription-analytics' ); ?></td>
				<td class="sadanalytics-num"></td>
				<?php foreach ( $sadanalytics_sum_keys as $sadanalytics_k => $sadanalytics_lbl ) : ?>
					<td class="sadanalytics-num"><?php echo esc_html( sadanalytics_format_currency( (int) $sadanalytics_grand[ $sadanalytics_k ], $sadanalytics_currency ) ); ?></td>
				<?php endforeach; ?>
			</tr>
			<?php
			$sadanalytics_note = SadAnalytics_Currency_Converter::excluded_note( array_values( $sadanalytics_excluded ) );
			if ( '' !== $sadanalytics_note ) :
				?>
				<tr class="sadanalytics-total-note"><td colspan="<?php echo (int) $sadanalytics_colspan; ?>"><?php echo esc_html( $sadanalytics_note ); ?></td></tr>
			<?php endif; ?>
		</tfoot>
		<?php endif; ?>
	</table>
</div>
