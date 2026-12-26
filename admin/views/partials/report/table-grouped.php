<?php
/**
 * Shared grouped report table. Renders generically from $sadanalytics_report->columns().
 * When $sadanalytics_group is set, emits a group header + subtotal per group and a
 * grand-total footer for `sum` columns.
 *
 * $sadanalytics_rows is one page of the list, so this file adds nothing up: the Grand
 * total, each Subtotal and the currency note are printed from $sadanalytics_totals,
 * which covers every row the filters match. A group split over two pages shows its
 * whole subtotal on both.
 *
 * Expects in scope: $sadanalytics_report (SadAnalytics_Report), $sadanalytics_rows (array), $sadanalytics_group
 * (dimension slug or ''), $sadanalytics_currency (string), $sadanalytics_totals (query_report()'s
 * `totals`; without it no total row is printed), $sadanalytics_sort_key/$sadanalytics_sort_dir
 * (Task 23 — the active user-sort state resolved by SadAnalytics_Report::active_sort();
 * both '' when none is active or a group dimension is in effect).
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_sort_key  = isset( $sadanalytics_sort_key ) ? (string) $sadanalytics_sort_key : '';
$sadanalytics_sort_dir  = isset( $sadanalytics_sort_dir ) ? (string) $sadanalytics_sort_dir : '';
// Sort controls only ever render when NO group-by dimension is active (a group
// has its own meaningful order; within-group order must stay deterministic) --
// $sadanalytics_report->sortable_columns() is the same server-side whitelist
// resolve_order() validates against, so a header button can never appear for a
// column the server would refuse to sort by.
$sadanalytics_sort_cols = ( '' === $sadanalytics_group ) ? $sadanalytics_report->sortable_columns() : array();

$sadanalytics_cols     = $sadanalytics_report->columns();
$sadanalytics_totals   = isset( $sadanalytics_totals ) ? (array) $sadanalytics_totals : array();
$sadanalytics_prev_grp = null;
$sadanalytics_has_rows = ! empty( $sadanalytics_rows );

/**
 * Emit a total row's cells after its label: one per remaining column, empty where the
 * column has no sum. Closure kept local to the partial.
 */
$sadanalytics_emit_sums = static function ( $sums ) use ( $sadanalytics_cols, $sadanalytics_currency ) {
	foreach ( array_slice( $sadanalytics_cols, 1, null, true ) as $k => $def ) {
		$val = isset( $sums[ $k ] ) ? SadAnalytics_Report_Cell::render( $def['type'], $sums[ $k ], array(), $sadanalytics_currency ) : '';
		echo '<td class="sadanalytics-num">' . wp_kses_post( $val ) . '</td>';
	}
};

/**
 * Emit the subtotal row of one group. Closure kept local to the partial.
 */
$sadanalytics_emit_subtotal = static function ( $key ) use ( $sadanalytics_totals, $sadanalytics_group, $sadanalytics_report, $sadanalytics_emit_sums ) {
	if ( empty( $sadanalytics_totals['groups'][ $key ]['sums'] ) ) {
		return;
	}
	echo '<tr class="sadanalytics-subtotal-row"><td class="sadanalytics-subtotal-label">' . esc_html( sprintf( /* translators: %s: group name */ __( 'Subtotal: %s', 'sad-subscription-analytics' ), SadAnalytics_Report_Group::display_label( $sadanalytics_group, $key, $sadanalytics_report ) ) ) . '</td>';
	$sadanalytics_emit_sums( $sadanalytics_totals['groups'][ $key ]['sums'] );
	echo '</tr>';
};
?>
<table class="sadanalytics-report-table widefat">
	<thead>
		<tr>
			<?php foreach ( $sadanalytics_cols as $sadanalytics_col_key => $sadanalytics_def ) : ?>
				<?php
				$sadanalytics_sortable   = isset( $sadanalytics_sort_cols[ $sadanalytics_col_key ] );
				$sadanalytics_col_active = $sadanalytics_sortable && ( $sadanalytics_sort_key === $sadanalytics_col_key );
				// aria-sort belongs on the <th> that carries the (implicit) `columnheader`
				// role, per the WAI-ARIA sortable-table pattern -- NOT on the interactive
				// <button> inside it, which stays a plain control.
				$sadanalytics_th_aria = $sadanalytics_col_active ? ( ( 'desc' === $sadanalytics_sort_dir ) ? 'descending' : 'ascending' ) : '';
				?>
				<th class="<?php echo ( isset( $sadanalytics_def['align'] ) && 'right' === $sadanalytics_def['align'] ) ? 'sadanalytics-num' : ''; ?>"<?php echo $sadanalytics_th_aria ? ' aria-sort="' . esc_attr( $sadanalytics_th_aria ) . '"' : ''; ?>>
				<?php if ( $sadanalytics_sortable ) : ?>
					<?php
					// First-click direction, decided server-side from the column's
					// declared cell type (SadAnalytics_Report_Cell::first_sort_direction())
					// -- never a per-column map in JS.
					$sadanalytics_col_type    = isset( $sadanalytics_def['type'] ) ? (string) $sadanalytics_def['type'] : 'text';
					$sadanalytics_initial_dir = SadAnalytics_Report_Cell::first_sort_direction( $sadanalytics_col_type, $sadanalytics_report );
					?>
					<button type="button" class="sadanalytics-sort"
						data-sadanalytics-sort="<?php echo esc_attr( $sadanalytics_col_key ); ?>"
						data-sadanalytics-sort-dir="<?php echo esc_attr( $sadanalytics_col_active ? $sadanalytics_sort_dir : '' ); ?>"
						data-sadanalytics-sort-initial="<?php echo esc_attr( $sadanalytics_initial_dir ); ?>">
						<?php echo esc_html( $sadanalytics_def['label'] ); ?><span class="sadanalytics-sort-arrow" aria-hidden="true"></span>
					</button>
					<?php if ( ! empty( $sadanalytics_def['tip'] ) ) { sadanalytics_metric_tip( $sadanalytics_def['tip'] ); } ?>
				<?php else : ?>
					<?php echo esc_html( $sadanalytics_def['label'] ); ?>
					<?php if ( ! empty( $sadanalytics_def['tip'] ) ) { sadanalytics_metric_tip( $sadanalytics_def['tip'] ); } ?>
				<?php endif; ?>
				</th>
			<?php endforeach; ?>
		</tr>
	</thead>
	<tbody>
	<?php if ( ! $sadanalytics_has_rows ) : ?>
		<tr class="sadanalytics-empty-row"><td colspan="<?php echo (int) count( $sadanalytics_cols ); ?>"><?php esc_html_e( 'No records match these filters.', 'sad-subscription-analytics' ); ?></td></tr>
	<?php else : ?>
		<?php
		foreach ( $sadanalytics_rows as $sadanalytics_row ) :
			$sadanalytics_grp_key = isset( $sadanalytics_row['grp_key'] ) ? (string) $sadanalytics_row['grp_key'] : '';
			if ( '' !== $sadanalytics_group && null !== $sadanalytics_prev_grp && $sadanalytics_grp_key !== $sadanalytics_prev_grp ) {
				$sadanalytics_emit_subtotal( $sadanalytics_prev_grp );
			}
			if ( '' !== $sadanalytics_group && $sadanalytics_grp_key !== $sadanalytics_prev_grp ) :
				?>
				<tr class="sadanalytics-group-header"><td colspan="<?php echo (int) count( $sadanalytics_cols ); ?>"><?php echo esc_html( SadAnalytics_Report_Group::display_label( $sadanalytics_group, $sadanalytics_grp_key, $sadanalytics_report ) ); ?></td></tr>
				<?php
			endif;
			if ( '' !== $sadanalytics_group ) {
				$sadanalytics_prev_grp = $sadanalytics_grp_key;
			}
			?>
			<tr>
				<?php foreach ( $sadanalytics_cols as $sadanalytics_k => $sadanalytics_def ) : ?>
					<td class="<?php echo ( isset( $sadanalytics_def['align'] ) && 'right' === $sadanalytics_def['align'] ) ? 'sadanalytics-num' : ''; ?>"><?php
						echo wp_kses_post( SadAnalytics_Report_Cell::render( $sadanalytics_def['type'], isset( $sadanalytics_row[ $sadanalytics_k ] ) ? $sadanalytics_row[ $sadanalytics_k ] : '', $sadanalytics_row, $sadanalytics_currency ) );
					?></td>
				<?php endforeach; ?>
			</tr>
		<?php endforeach; ?>
		<?php
		if ( '' !== $sadanalytics_group && null !== $sadanalytics_prev_grp ) {
			$sadanalytics_emit_subtotal( $sadanalytics_prev_grp );
		}
		?>
	<?php endif; ?>
	</tbody>
	<?php if ( $sadanalytics_has_rows && ! empty( $sadanalytics_totals['sums'] ) ) : ?>
	<tfoot>
		<tr class="sadanalytics-grand-total">
			<td><?php esc_html_e( 'Grand total', 'sad-subscription-analytics' ); ?></td>
			<?php $sadanalytics_emit_sums( $sadanalytics_totals['sums'] ); ?>
		</tr>
	</tfoot>
	<?php
	$sadanalytics_ex_note = SadAnalytics_Currency_Converter::excluded_note( $sadanalytics_totals['excluded'] );
	if ( '' !== $sadanalytics_ex_note ) :
		?>
		<tfoot><tr class="sadanalytics-total-note"><td colspan="<?php echo (int) count( $sadanalytics_cols ); ?>"><?php echo esc_html( $sadanalytics_ex_note ); ?></td></tr></tfoot>
	<?php endif; ?>
	<?php endif; ?>
</table>
