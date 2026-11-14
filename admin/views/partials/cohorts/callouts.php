<?php
/**
 * Best/Worst cohort callouts — empty containers; JS fills from cohort-table response.
 *
 * NO extra AJAX call — JS computes best/worst from the same dataset already
 * fetched by sadanalytics_get_cohort_table for the heatmap (acceptance gate).
 *
 * Phase 13 M5.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="sadanalytics-cohorts-callouts" data-sadanalytics-cohorts-callouts hidden>
	<div class="sadanalytics-cohorts-callout" data-sadanalytics-callout-best>
		<!-- JS injects .attn-card markup (green tone) -->
	</div>
	<div class="sadanalytics-cohorts-callout" data-sadanalytics-callout-worst>
		<!-- JS injects .attn-card markup (amber tone) -->
	</div>
</section>
