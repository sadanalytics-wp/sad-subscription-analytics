<?php
/**
 * Shared grouped report table. Renders generically from $sadanalytics_report->columns().
 * When $sadanalytics_group is set, emits a group header + subtotal per group and a
 * grand-total footer for `sum` columns.
 *
 * Expects in scope: $sadanalytics_report (SadAnalytics_Report), $sadanalytics_rows (array), $sadanalytics_group
 * (dimension slug or ''), $sadanalytics_currency (string), $sadanalytics_sort_key/$sadanalytics_sort_dir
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
$sadanalytics_sum_keys = array();
foreach ( $sadanalytics_cols as $sadanalytics_k => $sadanalytics_def ) {
	if ( ! empty( $sadanalytics_def['sum'] ) ) {
		$sadanalytics_sum_keys[] = $sadanalytics_k;
	}
}
$sadanalytics_grand    = array_fill_keys( $sadanalytics_sum_keys, 0 );
$sadanalytics_sub      = array_fill_keys( $sadanalytics_sum_keys, 0 );
$sadanalytics_conv     = new SadAnalytics_Currency_Converter( $sadanalytics_currency );
$sadanalytics_prev_grp = null;
$sadanalytics_has_rows = ! empty( $sadanalytics_rows );

/**
 * Emit a subtotal row for the current group. Closure kept local to the partial.
 */
$sadanalytics_emit_subtotal = static function ( $grp_label, $subs, $cols, $sum_keys, $currency ) {
	echo '<tr class="sadanalytics-subtotal-row"><td class="sadanalytics-subtotal-label">' . esc_html( sprintf( /* translators: %s: group name */ __( 'Subtotal: %s', 'sad-subscription-analytics' ), $grp_label ) ) . '</td>';
	$first = true;
	foreach ( $cols as $k => $def ) {
		if ( $first ) {
			$first = false;
			continue;
		}
		$val = in_array( $k, $sum_keys, true ) ? SadAnalytics_Report_Cell::render( $def['type'], $subs[ $k ], array(), $currency ) : '';
		echo '<td class="sadanalytics-num">' . wp_kses_post( $val ) . '</td>';
	}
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
				$sadanalytics_emit_subtotal( SadAnalytics_Report_Group::display_label( $sadanalytics_group, $sadanalytics_prev_grp, $sadanalytics_report ), $sadanalytics_sub, $sadanalytics_cols, $sadanalytics_sum_keys, $sadanalytics_currency );
				$sadanalytics_sub = array_fill_keys( $sadanalytics_sum_keys, 0 );
			}
			if ( '' !== $sadanalytics_group && $sadanalytics_grp_key !== $sadanalytics_prev_grp ) :
				?>
				<tr class="sadanalytics-group-header"><td colspan="<?php echo (int) count( $sadanalytics_cols ); ?>"><?php echo esc_html( SadAnalytics_Report_Group::display_label( $sadanalytics_group, $sadanalytics_grp_key, $sadanalytics_report ) ); ?></td></tr>
				<?php
			endif;
			if ( '' !== $sadanalytics_group ) {
				$sadanalytics_prev_grp = $sadanalytics_grp_key;
			}
			$sadanalytics_row_cur = isset( $sadanalytics_row['currency'] ) ? (string) $sadanalytics_row['currency'] : $sadanalytics_currency;
			$sadanalytics_row_ok  = $sadanalytics_conv->has_rate( $sadanalytics_row_cur );
			if ( ! $sadanalytics_row_ok ) {
				$sadanalytics_conv->record_excluded( $sadanalytics_row_cur );
			}
			foreach ( $sadanalytics_sum_keys as $sadanalytics_sk ) {
				if ( ! $sadanalytics_row_ok ) {
					continue;
				}
				// Table-footer totals convert PER ROW (matching the Dashboard's
				// per-subscription rounding: round(cents/rate) for each row, then
				// SUM). The summary card converts per-currency-group once via
				// sum_columns_by_currency() (round(SUM(cents)/rate)), which is more
				// precise. On multi-currency pages with 2+ rows in the same foreign
				// currency the two can differ by a sub-cent-per-group rounding
				// epsilon. This difference is intentional and accepted (I1).
				$sadanalytics_maj = $sadanalytics_conv->to_majority( (int) $sadanalytics_row[ $sadanalytics_sk ], $sadanalytics_row_cur );
				$sadanalytics_add = ( null !== $sadanalytics_maj ) ? $sadanalytics_maj : 0;
				$sadanalytics_sub[ $sadanalytics_sk ]   += $sadanalytics_add;
				$sadanalytics_grand[ $sadanalytics_sk ] += $sadanalytics_add;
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
			$sadanalytics_emit_subtotal( SadAnalytics_Report_Group::display_label( $sadanalytics_group, $sadanalytics_prev_grp, $sadanalytics_report ), $sadanalytics_sub, $sadanalytics_cols, $sadanalytics_sum_keys, $sadanalytics_currency );
		}
		?>
	<?php endif; ?>
	</tbody>
	<?php if ( $sadanalytics_has_rows && ! empty( $sadanalytics_sum_keys ) ) : ?>
	<tfoot>
		<tr class="sadanalytics-grand-total">
			<td><?php esc_html_e( 'Grand total', 'sad-subscription-analytics' ); ?></td>
			<?php
			$sadanalytics_first = true;
			foreach ( $sadanalytics_cols as $sadanalytics_k => $sadanalytics_def ) {
				if ( $sadanalytics_first ) {
					$sadanalytics_first = false;
					continue;
				}
				$sadanalytics_v = in_array( $sadanalytics_k, $sadanalytics_sum_keys, true ) ? SadAnalytics_Report_Cell::render( $sadanalytics_def['type'], $sadanalytics_grand[ $sadanalytics_k ], array(), $sadanalytics_currency ) : '';
				echo '<td class="sadanalytics-num">' . wp_kses_post( $sadanalytics_v ) . '</td>';
			}
			?>
		</tr>
	</tfoot>
	<?php
	$sadanalytics_ex_note = SadAnalytics_Currency_Converter::excluded_note( $sadanalytics_conv->excluded_currencies() );
	if ( '' !== $sadanalytics_ex_note ) :
		?>
		<tfoot><tr class="sadanalytics-total-note"><td colspan="<?php echo (int) count( $sadanalytics_cols ); ?>"><?php echo esc_html( $sadanalytics_ex_note ); ?></td></tr></tfoot>
	<?php endif; ?>
	<?php endif; ?>
</table>
