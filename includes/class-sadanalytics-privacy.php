<?php
/**
 * GDPR / privacy integration: policy content, personal-data exporter + eraser.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL here interpolates only table names (SadAnalytics_DB_Helper::table() and core tables, from $wpdb->prefix) and fixed fragments built from class constants; every value is a $wpdb->prepare() placeholder.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Privacy
 *
 * Registers WordPress's three personal-data hooks so a site owner can satisfy a
 * GDPR access/erasure request for any email present in wp_sadanalytics_customers. PII on
 * SadAnalytics' side is limited to the customer email + name; subscriptions/payments
 * reference customer_id (not email), so anonymizing the customer row's email +
 * name is sufficient and keeps aggregate analytics intact.
 *
 * @since 1.1.0
 */
class SadAnalytics_Privacy {

	/**
	 * Export group id + friendly name slug. One group per SadAnalytics customer record.
	 *
	 * @since 1.1.0
	 */
	const GROUP_ID    = 'sadanalytics-customers';
	const ERASER_ID   = 'sadanalytics-customers';
	const EXPORTER_ID = 'sadanalytics-customers';

	/**
	 * Rows fetched per exporter/eraser page. SadAnalytics customers per email are few
	 * (one per provider), so a single generous page is plenty.
	 *
	 * @since 1.1.0
	 */
	const PAGE_SIZE = 100;

	/**
	 * Register hooks. Called unconditionally from SadAnalytics_Core::init_hooks() — the
	 * export/erase process runs through admin-ajax in batches, and the policy
	 * content registers on admin_init.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'add_privacy_policy_content' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Suggest privacy-policy text describing what SadAnalytics stores.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public static function add_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = wp_kses_post(
			__( 'Sad Subscription Analytics stores billing data synced from your connected payment provider, including customer email addresses, names, subscription and payment history. This data is used to calculate revenue and retention analytics, shown in the WordPress admin only to the users allowed to see them (by default, administrators). These records are not sent to any other service. If you turn on its optional error reporting, an error report can quote a payment provider ID, such as a customer ID, with email addresses removed. You can export or erase a customer record from Tools, then Export or Erase Personal Data, using the customer email address.', 'sad-subscription-analytics' )
		);
		wp_add_privacy_policy_content(
			__( 'Sad Subscription Analytics', 'sad-subscription-analytics' ),
			'<p>' . $content . '</p>'
		);
	}

	/**
	 * Register the SadAnalytics customer exporter.
	 *
	 * @since 1.1.0
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters[ self::EXPORTER_ID ] = array(
			'exporter_friendly_name' => __( 'Subscription Analytics Customer Data', 'sad-subscription-analytics' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the SadAnalytics customer eraser.
	 *
	 * @since 1.1.0
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers[ self::ERASER_ID ] = array(
			'eraser_friendly_name' => __( 'Subscription Analytics Customer Data', 'sad-subscription-analytics' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Pure: map customer rows to WordPress personal-data export items.
	 *
	 * @since 1.1.0
	 * @param array $rows Customer rows (id, email, name, created_at, metadata).
	 * @return array Export items.
	 */
	public static function build_export_items( array $rows ) {
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => self::GROUP_ID,
				'group_label' => __( 'Subscription Analytics', 'sad-subscription-analytics' ),
				'item_id'     => 'sadanalytics-customer-' . (int) $row['id'],
				'data'        => array(
					array( 'name' => __( 'Email', 'sad-subscription-analytics' ), 'value' => isset( $row['email'] ) ? (string) $row['email'] : '' ),
					array( 'name' => __( 'Name', 'sad-subscription-analytics' ), 'value' => isset( $row['name'] ) ? (string) $row['name'] : '' ),
					array( 'name' => __( 'Customer ID', 'sad-subscription-analytics' ), 'value' => (int) $row['id'] ),
					array( 'name' => __( 'First seen', 'sad-subscription-analytics' ), 'value' => isset( $row['created_at'] ) ? (string) $row['created_at'] : '' ),
					array( 'name' => __( 'Provider metadata', 'sad-subscription-analytics' ), 'value' => isset( $row['metadata'] ) && '' !== (string) $row['metadata'] && null !== $row['metadata'] ? (string) $row['metadata'] : '' ),
				),
			);
		}
		return $items;
	}

	/**
	 * Exporter callback: return SadAnalytics customer data for an email.
	 *
	 * @since 1.1.0
	 * @param string $email_address Email to export.
	 * @param int    $page          1-based page.
	 * @return array { data: array, done: bool }
	 */
	public static function export( $email_address, $page = 1 ) {
		global $wpdb;
		$table = SadAnalytics_DB_Helper::table( 'customers' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, email, name, created_at, metadata FROM {$table} WHERE email = %s LIMIT %d",
				$email_address,
				self::PAGE_SIZE
			),
			ARRAY_A
		);
		return array(
			'data' => self::build_export_items( is_array( $rows ) ? $rows : array() ),
			'done' => true,
		);
	}

	/**
	 * Eraser callback: anonymize SadAnalytics customer rows for an email.
	 *
	 * @since 1.1.0
	 * @param string $email_address Email to erase.
	 * @param int    $page          1-based page.
	 * @return array WP eraser response shape.
	 */
	public static function erase( $email_address, $page = 1 ) {
		global $wpdb;
		$table  = SadAnalytics_DB_Helper::table( 'customers' );
		$subs   = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$pays   = SadAnalytics_DB_Helper::table( 'payments' );

		// Manual records store an EMAIL-DERIVED provider_customer_id
		// (manual_<sha1(email)>) plus an email-derived dedupe_key inside their
		// subscription/payment metadata. Anonymizing email/name/metadata alone leaves
		// those email-derived tokens behind (re-derivable from the plaintext email).
		// Rewrite the id to a non-derivable per-row token and drop the manual dedupe
		// metadata. Provider-native ids (e.g. Stripe cus_...) are NOT email-derived and
		// are left intact so provider re-sync linkage is preserved.
		$like = $wpdb->esc_like( 'manual_' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$manual_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE email = %s AND provider_customer_id LIKE %s",
				$email_address,
				$like
			)
		);
		$manual_ids = array_map( 'intval', (array) $manual_ids );
		if ( ! empty( $manual_ids ) ) {
			// ⚠ THESE THREE WERE NEVER A LIVE INJECTION HOLE, and saying so
			// precisely matters: $manual_ids is array_map( 'intval', … ) two lines
			// above, so the interpolated list could only ever be integers. What
			// they violated is the house standard -- "always $wpdb->prepare();
			// never interpolate input into SQL" -- and they were one dropped
			// intval() away from being the real thing. Bound through
			// SadAnalytics_DB_Helper::placeholders(), which task 41 built for exactly this.
			//
			// Behaviour-identical: `IN (1,2,3)` and a prepared `IN (%d,%d,%d)`
			// with integer args render the same bytes. The `! empty()` guard above
			// is load-bearing -- placeholders( 0 ) returns '' and `IN ()` is a
			// syntax error -- and the test pins that.
			$ph = SadAnalytics_DB_Helper::placeholders( count( $manual_ids ), '%d' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the IN list's placeholders come from SadAnalytics_DB_Helper::placeholders(), one per value, so the sniff cannot count them.
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET provider_customer_id = CONCAT('erased_', id) WHERE id IN ({$ph})", $manual_ids ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the IN list's placeholders come from SadAnalytics_DB_Helper::placeholders(), one per value, so the sniff cannot count them.
			$wpdb->query( $wpdb->prepare( "UPDATE {$subs} SET metadata = NULL WHERE customer_id IN ({$ph})", $manual_ids ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the IN list's placeholders come from SadAnalytics_DB_Helper::placeholders(), one per value, so the sniff cannot count them.
			$wpdb->query( $wpdb->prepare( "UPDATE {$pays} SET metadata = NULL WHERE customer_id IN ({$ph})", $manual_ids ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET email = '', name = '', metadata = NULL WHERE email = %s",
				$email_address
			)
		);
		$removed  = is_numeric( $affected ) && (int) $affected > 0;
		$messages = array();
		if ( $removed ) {
			$messages[] = __( 'Subscription Analytics customer records were anonymized. Aggregate revenue and retention totals are retained in anonymized form.', 'sad-subscription-analytics' );
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => true,
		);
	}
}
