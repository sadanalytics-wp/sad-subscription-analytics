<?php
/**
 * Cohorts 3-cell retention hero — 90-day retention, average tenure, LTV.
 *
 * All values read from the snapshot. Mini chart canvas in cell 1 loads via
 * the cohort-table AJAX response (in admin-cohorts.js).
 *
 * Phase 13 M5.
 *
 * @package Sad_Subscription_Analytics
 * @var callable $sadanalytics_dash_v
 * @var string   $sadanalytics_currency
 * @var array    $sadanalytics_retention_90day
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_ret_struct    = isset( $sadanalytics_retention_90day ) && is_array( $sadanalytics_retention_90day ) ? $sadanalytics_retention_90day : array();
$sadanalytics_retention_bps = isset( $sadanalytics_ret_struct['value_bps'] ) ? $sadanalytics_ret_struct['value_bps'] : null;
$sadanalytics_tenure_months = $sadanalytics_dash_v( 'avg_customer_tenure_months', null );
$sadanalytics_ltv_cents     = $sadanalytics_dash_v( 'ltv', null );

$sadanalytics_retention_pct     = null === $sadanalytics_retention_bps ? null : round( (int) $sadanalytics_retention_bps / 100, 1 );
$sadanalytics_insufficient_data = null === $sadanalytics_retention_bps;
?>
<section class="sadanalytics-cohorts-hero">

	<article class="sadanalytics-cohorts-hero-cell">
		<header class="sadanalytics-cohorts-hero-head">
			<span class="sadanalytics-cohorts-hero-label"><?php esc_html_e( '90-day retention', 'sad-subscription-analytics' ); ?></span>
			<?php sadanalytics_metric_tip( 'retention-90' ); ?>
		</header>
		<div class="sadanalytics-cohorts-hero-num">
			<?php if ( $sadanalytics_insufficient_data ) : ?>
				<span class="sadanalytics-empty">&mdash;</span>
			<?php else : ?>
				<?php echo esc_html( number_format_i18n( $sadanalytics_retention_pct, 1 ) ); ?><span class="sadanalytics-cohorts-hero-unit">%</span>
			<?php endif; ?>
		</div>
		<?php if ( $sadanalytics_insufficient_data ) : ?>
			<div class="sadanalytics-cohorts-hero-footnote">
				<?php
				// Thresholds read from the live constants (@since 1.2.30) so this
				// footnote can never state a stale number after either gate changes --
				// the same class of bug this task exists to fix.
				echo esc_html( sprintf(
					/* translators: 1: minimum cohort count, 2: minimum pooled subscriber count */
					__( 'Need more cohort data. Thresholds: %1$s cohorts and %2$s pooled subscribers.', 'sad-subscription-analytics' ),
					number_format_i18n( SadAnalytics_Cohort_Calculator::RETENTION_90DAY_MIN_COHORTS ),
					number_format_i18n( SadAnalytics_Cohort_Calculator::RETENTION_90DAY_MIN_SUBSCRIBERS )
				) );
				?>
			</div>
		<?php else : ?>
			<div class="sadanalytics-cohorts-hero-chart">
				<canvas id="sadanalytics-chart-retention-mini" role="img" aria-label="<?php esc_attr_e( '12-month month-1 retention trend', 'sad-subscription-analytics' ); ?>"></canvas>
			</div>
			<div class="sadanalytics-cohorts-hero-footer"><?php esc_html_e( 'MONTH-1 RETENTION · LAST 12 COHORTS', 'sad-subscription-analytics' ); ?></div>
		<?php endif; ?>
	</article>

	<article class="sadanalytics-cohorts-hero-cell">
		<header class="sadanalytics-cohorts-hero-head">
			<span class="sadanalytics-cohorts-hero-label"><?php esc_html_e( 'Average tenure', 'sad-subscription-analytics' ); ?></span>
			<?php sadanalytics_metric_tip( 'avg-tenure' ); ?>
		</header>
		<div class="sadanalytics-cohorts-hero-num">
			<?php
			if ( null === $sadanalytics_tenure_months || $sadanalytics_tenure_months <= 0 ) {
				echo '<span class="sadanalytics-empty">&mdash;</span>';
			} else {
				echo esc_html( number_format_i18n( (float) $sadanalytics_tenure_months, 1 ) );
				?><span class="sadanalytics-cohorts-hero-unit">mo</span><?php
			}
			?>
		</div>
		<div class="sadanalytics-cohorts-hero-info">
			<?php esc_html_e( 'How long a typical member stays before cancelling. Derived from your combined monthly churn rate.', 'sad-subscription-analytics' ); ?>
		</div>
	</article>

	<article class="sadanalytics-cohorts-hero-cell">
		<header class="sadanalytics-cohorts-hero-head">
			<span class="sadanalytics-cohorts-hero-label"><?php esc_html_e( 'Lifetime value', 'sad-subscription-analytics' ); ?></span>
			<?php sadanalytics_metric_tip( 'avg-ltv' ); ?>
		</header>
		<div class="sadanalytics-cohorts-hero-num">
			<?php
			if ( null === $sadanalytics_ltv_cents || $sadanalytics_ltv_cents <= 0 ) {
				echo '<span class="sadanalytics-empty">&mdash;</span>';
			} else {
				echo esc_html( sadanalytics_format_currency( (int) $sadanalytics_ltv_cents, $sadanalytics_currency ) );
			}
			?>
		</div>
		<div class="sadanalytics-cohorts-hero-info">
			<?php esc_html_e( 'What an average member will pay over their entire time as a customer. ARPU divided by combined churn.', 'sad-subscription-analytics' ); ?>
		</div>
	</article>

</section>
