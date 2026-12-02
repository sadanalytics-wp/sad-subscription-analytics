<?php
/**
 * Payment status: the statuses SadAnalytics' own writers store in
 * `wp_sadanalytics_payments.status`, and the refunded display token.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_Payment_Status
 *
 * Constants matching the values written to `wp_sadanalytics_payments.status` by the
 * Stripe normaliser (Phase 7+). Plus a SQL/PHP helper
 * pair for the "signed amount" convention used by the Transactions report —
 * refunds appear as negative cents.
 *
 * As of 1.2.33, `REFUNDED` is a DISPLAY token only, never a stored status.
 * A provider writes `succeeded` for a refunded charge and records the
 * refund in `wp_sadanalytics_payments.refunded_amount`; `refunded_amount` is the
 * single source of truth for "was this refunded, and how much". The signed-
 * amount helpers below key off `refunded_amount`, not `status`.
 *
 * @since 1.0.0
 */
class SadAnalytics_Payment_Status {

	const SUCCEEDED = 'succeeded';
	const FAILED    = 'failed';
	const REFUNDED  = 'refunded';

	/**
	 * A charge not settled yet: a provider can store a charge as pending while
	 * a bank debit clears. Stored and labelled, but not in all_statuses(): the
	 * Transactions filter offers no chip for it.
	 *
	 * ⚠ The slug is also SadAnalytics_Subscription_Status::PENDING, labelled "Pending
	 * cancellation". The customer drawer's payment badge reads this class's
	 * label_for(), but sadanalytics_status_pill() looks the subscription vocabulary up
	 * first, so a pending charge rendered as a pill would read "Pending
	 * cancellation". No caller renders one as a pill.
	 *
	 * @since 1.3.0
	 */
	const PENDING = 'pending';

	/**
	 * The Transactions status filter's vocabulary: what is_valid() accepts.
	 * It holds the refunded display token, which is never stored, and it
	 * deliberately leaves out PENDING (see that constant). stored_statuses()
	 * is what SadAnalytics' own writers store.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function all_statuses() {
		return array( self::SUCCEEDED, self::FAILED, self::REFUNDED );
	}

	/**
	 * The statuses SadAnalytics' own writers store in `wp_sadanalytics_payments.status` (the
	 * column itself takes any string). `refunded` is excluded — as of 1.2.33
	 * a refunded charge is stored as `succeeded` with `refunded_amount` set,
	 * never as a distinct status.
	 *
	 * @since 1.2.33
	 * @since 1.3.0 Includes `pending`, stored for a charge not settled yet.
	 * @return string[]
	 */
	public static function stored_statuses() {
		return array( self::SUCCEEDED, self::FAILED, self::PENDING );
	}

	/**
	 * Pure: is this a status the Transactions filter accepts (all_statuses())?
	 *
	 * @since 1.0.0
	 * @param string $status Status slug.
	 * @return bool
	 */
	public static function is_valid( $status ) {
		return in_array( (string) $status, self::all_statuses(), true );
	}

	/**
	 * Display label for a payment status slug.
	 *
	 * Mirrors SadAnalytics_Subscription_Status::label_for() exactly, including the
	 * empty-string default, so the two vocabularies cannot drift.
	 *
	 * @since 1.2.33
	 * @since 1.3.0 Labels `pending`, which the customer drawer showed as an
	 *              empty badge.
	 * @param string $status Status slug.
	 * @return string Translated label, or '' for an unrecognised slug.
	 */
	public static function label_for( $status ) {
		switch ( $status ) {
			case self::SUCCEEDED:
				return __( 'Succeeded', 'sad-subscription-analytics' );
			case self::FAILED:
				return __( 'Failed', 'sad-subscription-analytics' );
			case self::REFUNDED:
				return __( 'Refunded', 'sad-subscription-analytics' );
			case self::PENDING:
				return __( 'Pending', 'sad-subscription-analytics' );
			default:
				return '';
		}
	}

	/**
	 * SQL expression for the "signed amount in cents" convention: amount net
	 * of any refund. A row with amount=7000 and refunded_amount=700 reads as
	 * 6300; a never-refunded row (refunded_amount NULL) reads as its full
	 * amount. Shared by the Transactions report's amount column, the dashboard's
	 * cash figures and the Revenue report, so each shows the same
	 * net-of-refund amount.
	 *
	 * @since 1.0.0
	 * @since 1.2.33 Re-keyed on refunded_amount instead of status.
	 * @param string $amount_col   Fully-qualified amount column reference, e.g. 'p.amount'.
	 * @param string $refunded_col Fully-qualified refunded_amount column reference, e.g. 'p.refunded_amount'.
	 * @return string SQL fragment.
	 */
	public static function signed_amount_sql( $amount_col = 'p.amount', $refunded_col = 'p.refunded_amount' ) {
		return "( {$amount_col} - COALESCE( {$refunded_col}, 0 ) )";
	}

	/**
	 * PHP twin of signed_amount_sql() — applies the same net-of-refund
	 * subtraction to a row already loaded by code paths that didn't run the
	 * expression in SQL.
	 *
	 * @since 1.0.0
	 * @since 1.2.33 Re-keyed on refunded_amount instead of status.
	 * @param int|string      $amount_cents   Raw `amount` column value.
	 * @param int|string|null $refunded_cents Raw `refunded_amount` column value; NULL for a never-refunded row.
	 * @return int Net-of-refund cents.
	 */
	public static function signed_amount( $amount_cents, $refunded_cents ) {
		return (int) $amount_cents - (int) $refunded_cents;
	}

	/**
	 * SQL expression for "net-of-refund LTV": the SUM of signed_amount_sql()
	 * restricted to succeeded-status rows, COALESCEd to 0. A scalar
	 * expression, not wrapped in a subquery — callers embed it in their own
	 * correlated `(SELECT ... FROM payments WHERE customer_id = ...)`.
	 *
	 * Shared by handle_get_customer_detail()'s q1 ltv_cents subquery and
	 * SadAnalytics_Report_Customers::select_expressions()'s ltv column so the drawer
	 * and the Customers report can never disagree on what a customer's
	 * lifetime value is.
	 *
	 * @since 1.2.33
	 * @param string $status_col   Fully-qualified status column, e.g. 'p2.status'.
	 * @param string $amount_col   Fully-qualified amount column, e.g. 'p2.amount'.
	 * @param string $refunded_col Fully-qualified refunded_amount column, e.g. 'p2.refunded_amount'.
	 * @return string SQL fragment.
	 */
	public static function net_ltv_sum_sql( $status_col, $amount_col, $refunded_col ) {
		$signed = self::signed_amount_sql( $amount_col, $refunded_col );
		return "COALESCE( SUM( CASE WHEN {$status_col} = '" . self::SUCCEEDED . "' THEN {$signed} ELSE 0 END ), 0 )";
	}
}
