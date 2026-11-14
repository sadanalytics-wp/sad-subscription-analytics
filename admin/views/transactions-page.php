<?php
/**
 * Transactions report page (Stage 1.5.1). Thin wrapper around the shared report
 * template — all report-rendering logic lives in report-page.php. The customer
 * drawer is preserved via SadAnalytics_Report_Transactions::uses_customer_drawer().
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_active_tab      = 'transactions';
$sadanalytics_report_slug = SadAnalytics_Admin_Pages::SLUG_TRANSACTIONS;
include SADANALYTICS_PLUGIN_DIR . 'admin/views/report-page.php';
