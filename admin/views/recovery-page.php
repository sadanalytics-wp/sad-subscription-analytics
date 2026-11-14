<?php
/**
 * Payment Recovery report page. Thin wrapper around the shared report template.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_active_tab      = 'recovery';
$sadanalytics_report_slug = SadAnalytics_Admin_Pages::SLUG_RECOVERY;
include SADANALYTICS_PLUGIN_DIR . 'admin/views/report-page.php';
