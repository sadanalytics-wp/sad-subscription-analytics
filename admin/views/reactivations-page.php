<?php
/**
 * Reactivations report page. Thin wrapper around the shared report template.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_active_tab      = 'reactivations';
$sadanalytics_report_slug = SadAnalytics_Admin_Pages::SLUG_REACTIVATIONS;
include SADANALYTICS_PLUGIN_DIR . 'admin/views/report-page.php';
