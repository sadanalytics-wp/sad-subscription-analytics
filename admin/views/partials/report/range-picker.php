<?php
/**
 * Shared range picker — calendar-button popover (Admin UI Redesign).
 *
 * A single button (calendar icon + current-range label + chevron) opens a
 * popover with preset rows (active = check) and an always-visible Custom Range
 * section (two date inputs + Apply). Drives both backward (report/dashboard
 * period) and forward (Upcoming) windows. The JS contract is unchanged:
 * SadAnalytics.RangePicker.init( root, onChange ) + read( root ), root = [data-sadanalytics-range].
 *
 * A `compare` mode (Dashboard hero "Compare to" control, 1.2.24+) reuses the
 * exact same markup with a month-list variant: three preset rows + a
 * single-month custom section, instead of the backward/forward preset list +
 * two-date custom section. The flow band ("What changed", 1.2.24+) reuses this
 * same compare mode over a PERIOD rather than a month, so the preset row text
 * and the custom-section label are chosen by `$sadanalytics_compare_labels` — the
 * `data-range` basis values (previous / year-ago / compare-custom) are
 * identical either way, only the human-readable label TEXT differs:
 * 'month' (default) = Last month / Same month last year / Pick a month;
 * 'period' = Previous period / Same period last year / Custom dates.
 *
 * Expects in scope: $sadanalytics_range_preset, $sadanalytics_range_start, $sadanalytics_range_end,
 * $sadanalytics_range_forward (bool — forward window vs backward range), $sadanalytics_range_mode
 * ('range' default, or 'compare' — see SadAnalytics_Report_Range::CMP_*; in compare mode
 * $sadanalytics_range_preset holds the active CMP_* basis and $sadanalytics_range_start holds a
 * chosen custom 'YYYY-MM' month), $sadanalytics_compare_labels ('month' default, or
 * 'period' — compare-mode label-set selector only; ignored outside compare
 * mode; see above).
 *
 * @package Sad_Subscription_Analytics
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_range_mode = isset( $sadanalytics_range_mode ) ? (string) $sadanalytics_range_mode : 'range';
$sadanalytics_is_compare = ( 'compare' === $sadanalytics_range_mode );
$sadanalytics_is_forward = false;

if ( $sadanalytics_is_compare ) {
	// Label-set selector (1.2.24+): the hero's comparison is always month-granular
	// (spec 5.1), so it wants literal month wording; the flow band reuses this
	// exact control over a PERIOD that can be a quarter/last-30/this-year/etc.
	// (spec 5.2), so "Last month" there would misdescribe the comparison. Only the
	// label TEXT branches on the set — the data-range basis values below
	// (previous / year-ago / compare-custom) are identical either way.
	$sadanalytics_compare_labels = isset( $sadanalytics_compare_labels ) ? (string) $sadanalytics_compare_labels : 'month';

	if ( 'period' === $sadanalytics_compare_labels ) {
		$sadanalytics_cmp_labels = array(
			SadAnalytics_Report_Range::CMP_PREVIOUS => __( 'Previous period', 'sad-subscription-analytics' ),
			SadAnalytics_Report_Range::CMP_YEAR_AGO => __( 'Same period last year', 'sad-subscription-analytics' ),
			SadAnalytics_Report_Range::CMP_CUSTOM   => __( 'Custom dates', 'sad-subscription-analytics' ),
		);
		$sadanalytics_cmp_custom_label = __( 'Compare to dates', 'sad-subscription-analytics' );
	} else {
		$sadanalytics_cmp_labels = array(
			SadAnalytics_Report_Range::CMP_PREVIOUS => __( 'Last month', 'sad-subscription-analytics' ),
			SadAnalytics_Report_Range::CMP_YEAR_AGO => __( 'Same month last year', 'sad-subscription-analytics' ),
			SadAnalytics_Report_Range::CMP_CUSTOM   => __( 'Pick a month', 'sad-subscription-analytics' ),
		);
		$sadanalytics_cmp_custom_label = __( 'Compare to month', 'sad-subscription-analytics' );
	}

	$sadanalytics_is_custom = ( SadAnalytics_Report_Range::CMP_CUSTOM === $sadanalytics_range_preset );

	// Button label: a chosen custom month (formatted), the active basis's name in
	// the active label set, or that set's CMP_PREVIOUS default — mirrors the
	// range-mode fallback below.
	if ( $sadanalytics_is_custom && '' !== (string) $sadanalytics_range_start ) {
		$sadanalytics_cmp_ts    = strtotime( $sadanalytics_range_start . '-01 12:00:00 UTC' );
		$sadanalytics_btn_label = $sadanalytics_cmp_ts ? date_i18n( 'M Y', $sadanalytics_cmp_ts ) : $sadanalytics_cmp_labels[ SadAnalytics_Report_Range::CMP_CUSTOM ];
	} elseif ( isset( $sadanalytics_cmp_labels[ $sadanalytics_range_preset ] ) ) {
		$sadanalytics_btn_label = $sadanalytics_cmp_labels[ $sadanalytics_range_preset ];
	} else {
		$sadanalytics_btn_label = $sadanalytics_cmp_labels[ SadAnalytics_Report_Range::CMP_PREVIOUS ];
	}
} else {
	$sadanalytics_is_forward = ! empty( $sadanalytics_range_forward );
	$sadanalytics_presets    = $sadanalytics_is_forward ? SadAnalytics_Report_Range::all_forward() : SadAnalytics_Report_Range::all_presets();
	$sadanalytics_labels     = SadAnalytics_Report_Range::preset_labels();

	// 'custom' is rendered as the dedicated Custom Range section, not a preset row.
	$sadanalytics_is_custom = ( SadAnalytics_Report_Range::PRESET_CUSTOM === $sadanalytics_range_preset );

	// Button label: the active preset's name, or the chosen range when custom.
	if ( $sadanalytics_is_custom && '' !== (string) $sadanalytics_range_start && '' !== (string) $sadanalytics_range_end ) {
		$sadanalytics_btn_label = $sadanalytics_range_start . ' – ' . $sadanalytics_range_end;
	} elseif ( isset( $sadanalytics_labels[ $sadanalytics_range_preset ] ) ) {
		$sadanalytics_btn_label = $sadanalytics_labels[ $sadanalytics_range_preset ];
	} else {
		$sadanalytics_btn_label = $sadanalytics_labels[ SadAnalytics_Report_Range::PRESET_THIS_MONTH ];
	}
}
?>
<div class="sadanalytics-dr" data-sadanalytics-range data-forward="<?php echo $sadanalytics_is_forward ? '1' : '0'; ?>" data-compare="<?php echo $sadanalytics_is_compare ? '1' : '0'; ?>">
	<button type="button" class="sadanalytics-dr-btn" data-sadanalytics-range-toggle aria-haspopup="true" aria-expanded="false">
		<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5h18v16H3zM3 9h18M8 2v4M16 2v4"/></svg>
		<span class="sadanalytics-dr-btn-label"><?php echo esc_html( $sadanalytics_btn_label ); ?></span>
		<svg class="sadanalytics-dr-btn-chev" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
	</button>
	<div class="sadanalytics-dr-pop" data-sadanalytics-range-pop hidden>
		<?php if ( $sadanalytics_is_compare ) : ?>
			<?php foreach ( $sadanalytics_cmp_labels as $sadanalytics_cmp_slug => $sadanalytics_cmp_lbl ) : ?>
				<button type="button" class="sadanalytics-dr-preset<?php echo ( $sadanalytics_cmp_slug === $sadanalytics_range_preset ) ? ' sadanalytics-is-active' : ''; ?>" data-range="<?php echo esc_attr( $sadanalytics_cmp_slug ); ?>">
					<span><?php echo esc_html( $sadanalytics_cmp_lbl ); ?></span>
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>
				</button>
			<?php endforeach; ?>
			<div class="sadanalytics-dr-div"></div>
			<div class="sadanalytics-dr-custom" data-sadanalytics-range-custom>
				<div class="sadanalytics-dr-custom-label"><?php echo esc_html( $sadanalytics_cmp_custom_label ); ?></div>
				<div class="sadanalytics-dr-dates">
					<input type="month" class="sadanalytics-compare-month" value="<?php echo esc_attr( $sadanalytics_range_start ); ?>" aria-label="<?php echo esc_attr( $sadanalytics_cmp_custom_label ); ?>">
				</div>
				<?php
				// No Apply button here (1.2.24+, unlike the range-mode custom section
				// below): the month input commits on its own 'change' event
				// (admin-dashboard.js initComparePicker()'s onMonthChange handlers), so
				// a rendered .sadanalytics-dr-apply had no .sadanalytics-range-start/.sadanalytics-range-end pair to
				// read and was permanently inert.
				?>
			</div>
		<?php else : ?>
			<?php
			foreach ( $sadanalytics_presets as $sadanalytics_slug ) :
				if ( SadAnalytics_Report_Range::PRESET_CUSTOM === $sadanalytics_slug ) {
					continue; // custom handled by the section below
				}
				$sadanalytics_lbl = isset( $sadanalytics_labels[ $sadanalytics_slug ] ) ? $sadanalytics_labels[ $sadanalytics_slug ] : $sadanalytics_slug;
				?>
				<button type="button" class="sadanalytics-dr-preset<?php echo ( $sadanalytics_slug === $sadanalytics_range_preset ) ? ' sadanalytics-is-active' : ''; ?>" data-range="<?php echo esc_attr( $sadanalytics_slug ); ?>">
					<span><?php echo esc_html( $sadanalytics_lbl ); ?></span>
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>
				</button>
			<?php endforeach; ?>
			<div class="sadanalytics-dr-div"></div>
			<div class="sadanalytics-dr-custom" data-sadanalytics-range-custom>
				<div class="sadanalytics-dr-custom-label"><?php esc_html_e( 'Custom range', 'sad-subscription-analytics' ); ?></div>
				<div class="sadanalytics-dr-dates">
					<input type="date" class="sadanalytics-range-start" value="<?php echo esc_attr( $sadanalytics_range_start ); ?>" aria-label="<?php esc_attr_e( 'Start date', 'sad-subscription-analytics' ); ?>">
					<span class="sadanalytics-dr-sep">&ndash;</span>
					<input type="date" class="sadanalytics-range-end" value="<?php echo esc_attr( $sadanalytics_range_end ); ?>" aria-label="<?php esc_attr_e( 'End date', 'sad-subscription-analytics' ); ?>">
				</div>
				<button type="button" class="sadanalytics-plain-btn sadanalytics-primary sadanalytics-dr-apply" data-sadanalytics-range-apply><?php esc_html_e( 'Apply', 'sad-subscription-analytics' ); ?></button>
			</div>
		<?php endif; ?>
	</div>
</div>
