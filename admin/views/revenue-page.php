<?php
/**
 * Revenue / MRR movement report page (Stage 1.5.1). Thin wrapper around the
 * shared report template — all report-rendering logic lives in report-page.php.
 * Rows are computed monthly (produces_rows() = false).
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_active_tab      = 'revenue';
$sadanalytics_report_slug = SadAnalytics_Admin_Pages::SLUG_REVENUE;
include SADANALYTICS_PLUGIN_DIR . 'admin/views/report-page.php';
