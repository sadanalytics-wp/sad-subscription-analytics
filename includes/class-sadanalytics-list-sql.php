<?php
/**
 * Shared SQL building blocks for the Customers and Transactions lists.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.0.0
 * @since 1.3.3 Renamed from SadAnalytics_CSV_Export (class-sadanalytics-csv-export.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SadAnalytics_List_Sql
 *
 * Shared SQL building blocks for the Customers and Transactions report
 * surfaces. The report framework (SadAnalytics_Report_Customers /
 * _Transactions / _Conversions / _Reactivation) reuses these so every list
 * built on them agrees on SELECT expressions and WHERE clauses.
 *
 * Architecture:
 *   - customers_select_expressions() / transactions_select_expressions() —
 *     `sql_alias => SELECT expression` map. Unit-tested to prevent drift.
 *   - build_customers_where() / build_transactions_where() — filter WHERE
 *     clauses shared by every caller.
 *   - last_payment_date_subquery() — indexed correlated subquery reused by the
 *     Customers report list.
 *   - started_before_history_subquery() — who was a customer before the stored
 *     history began, for the "new customers" figures.
 *
 * Filters supported (passed as the raw `$_GET` array; sanitised internally):
 *   Customers:    tab, status, plan, provider, q
 *   Transactions: range, type, status, currency, provider, q
 *
 * @since 1.0.0
 * @since 1.3.3 Renamed from SadAnalytics_CSV_Export; it holds the list SQL only.
 */
class SadAnalytics_List_Sql {

	/**
	 * The single unmatched-customer predicate, shared by the Customers summary
	 * card count and the tab filter WHERE so the drill-down can never drift.
	 *
	 * @since 1.2.30
	 */
	const UNMATCHED_SQL = 'c.wp_user_id IS NULL';

	/**
	 * Returns the SQL subquery fragment for the most recent payment date for a
	 * customer row, via an indexed correlated scalar subquery
	 * (`idx_customer_payment_date (customer_id, payment_date)`).
	 *
	 * Reused by the Customers report list (SadAnalytics_Report_Customers::select_expressions())
	 * as a per-row indexed seek, so every list built on it reads the same date.
	 *
	 * @since 1.0.0
	 * @param string $customer_alias Table alias for the customers table in the outer query. Default 'c'.
	 * @return string SQL subquery fragment (contains no user input — safe to embed in prepare()).
	 */
	public static function last_payment_date_subquery( $customer_alias = 'c' ) {
		return '(SELECT MAX(p_.payment_date) FROM ' . SadAnalytics_DB_Helper::table( 'payments' ) . ' p_ WHERE p_.customer_id = ' . $customer_alias . '.id)';
	}

	/**
	 * Returns a derived table of the customers who subscribed before the stored history
	 * began: customer_id, first_start (their earliest subscription start).
	 *
	 * A first sync fetches a limited number of months, so the first stored payment of
	 * such a customer is not the first one they made, and a figure that asks who is new
	 * must date them by first_start instead. Each provider has its own history start: its
	 * connection date less the chosen window, or its oldest stored payment when that is
	 * earlier. A trial begun before the history start whose first charge came after it
	 * counts as already a customer.
	 *
	 * Raising the window after connecting makes this start earlier than the payments
	 * really stored, so some long-standing customers then still look new.
	 *
	 * Shared by the Dashboard's New customers card, the Customers report's New in range
	 * card and the monthly cohorts, so all three treat these customers the same way.
	 *
	 * @since 1.3.5
	 * @return string Parenthesised SELECT (no user input, no placeholders: safe to embed in prepare()).
	 */
	public static function started_before_history_subquery(): string {
		$months = (int) SadAnalytics_Sync_Settings::get_historical_months();

		return '( SELECT s_.customer_id, MIN( s_.started_at ) AS first_start
			FROM ' . SadAnalytics_DB_Helper::table( 'subscriptions' ) . ' s_
			INNER JOIN (
				SELECT pr_.id, LEAST(
					DATE_SUB( pr_.created_at, INTERVAL ' . $months . ' MONTH ),
					COALESCE( h_.oldest, pr_.created_at )
				) AS history_start
				FROM ' . SadAnalytics_DB_Helper::table( 'providers' ) . ' pr_
				LEFT JOIN (
					SELECT provider_id, MIN( payment_date ) AS oldest FROM ' . SadAnalytics_DB_Helper::table( 'payments' ) . ' GROUP BY provider_id
				) h_ ON h_.provider_id = pr_.id
			) w_ ON w_.id = s_.provider_id
			WHERE s_.customer_id > 0 AND s_.started_at < w_.history_start
			GROUP BY s_.customer_id )';
	}

	/**
	 * SELECT expression for each Customers SQL alias (sql_alias => expression).
	 *
	 * `last_payment_date` here is the indexed correlated subquery, and
	 * SadAnalytics_Report_Customers (the single-page report list) reuses this same
	 * expression; see its select_expressions().
	 *
	 * @since 1.0.0
	 * @since 1.2.30 Added `referral_source`.
	 * @since 1.2.33 `monthly_amount` now uses mrr_contributing_sql() instead of a
	 *               plain status IN() check, so a paid-trialing customer's PER-ROW
	 *               value is no longer silently $0 (see the inline comment below for
	 *               what this does and does not make consistent with the headline).
	 * @return array<string,string>
	 */
	public static function customers_select_expressions() {
		// The latest-sub LEFT JOIN in the customers report query exposes the sub
		// columns directly via `s.*`, so the SELECT expressions read straight from
		// `s` without any per-row scalar subquery. Earlier versions did 10 scalar
		// subqueries per outer row — the JOIN does it once.
		return array(
			'customer_email'    => 'c.email',
			'wp_display_name'   => "COALESCE(u.display_name, '')",
			'provider_type'     => "COALESCE(pr.provider_type, '')",
			'plan_name'         => "COALESCE(s.plan_name, '')",
			'status'            => "COALESCE(s.status, '')",
			'source'            => "COALESCE(s.source, '')",
			// MRR column: a customer's current monthly recurring contribution from
			// their LATEST subscription. The per-row CONTRIBUTION RULE now matches
			// the Dashboard headline MRR exactly (mrr_contributing_sql(): active +
			// past_due, plus a trialing sub covered by a qualifying paid payment --
			// the same helper and anchor the headline uses), so a paid-trialing
			// customer no longer silently reads $0 here.
			//
			// The COLUMN TOTAL still will not tie to the headline MRR figure, for
			// two reasons that predate this fix and are unrelated to the rule
			// above: (1) this reads only each customer's LATEST subscription (one
			// row per customer, via the LEFT JOIN in the outer query), while the
			// headline sums EVERY contributing subscription across the account
			// (sum_converted_monthly_contributing()) -- a customer with more than
			// one contributing subscription is undercounted here by design; (2)
			// this value is left in the subscription's OWN currency
			// (COALESCE(s.currency, c.currency), see below), never converted, while
			// the headline sums in the majority currency -- a multi-currency
			// account's summed column total is not apples-to-apples with the
			// headline even before rounding.
			'monthly_amount'    => 'CASE WHEN ' . SadAnalytics_Metrics_Calculator::mrr_contributing_sql( 's', SadAnalytics_Metrics_Calculator::mrr_statuses_in_sql() ) . ' THEN COALESCE(s.monthly_amount, 0) ELSE 0 END',
			'currency'          => 'COALESCE(s.currency, c.currency)',
			'started_at'        => 's.started_at',
			'cancelled_at'      => 's.cancelled_at',
			'last_payment_date' => self::last_payment_date_subquery( 'c' ),
			// Owner-entered referral source (SadAnalytics_Referral_Source), never
			// provider-supplied. NULL reads back as ''.
			'referral_source'   => "COALESCE(c.referral_source, '')",
		);
	}

	/**
	 * SELECT expression for each Transactions SQL alias.
	 *
	 * @since 1.0.0
	 * @return array<string,string>
	 */
	public static function transactions_select_expressions() {
		return array(
			'payment_date'        => 'p.payment_date',
			'customer_email'      => "COALESCE(c.email, '')",
			'provider_type'       => "COALESCE(pr.provider_type, '')",
			'transaction_type'    => "IF(p.is_subscription_payment = 1, 'recurring', 'single_payment')",
			'product_or_plan'     => "COALESCE(s.plan_name, p.product_label, '')",
			// Signed amount: net of refund (refunds appear as a reduced/negative amount).
			'amount'              => SadAnalytics_Payment_Status::signed_amount_sql( 'p.amount', 'p.refunded_amount' ),
			'currency'            => 'p.currency',
			// Derived: a partially/fully refunded row displays as 'refunded' even
			// though status is stored as 'succeeded' -- refunded_amount is the
			// single source of truth (@since 1.2.33). Status SORT (via
			// select_expressions()) rides this same expression by construction.
			'status'              => "CASE WHEN p.refunded_amount > 0 THEN '" . SadAnalytics_Payment_Status::REFUNDED . "' ELSE p.status END",
			'provider_payment_id' => 'p.provider_payment_id',
		);
	}

	/**
	 * Correlated subquery selecting one column of customer `c`'s CURRENT (latest)
	 * subscription, ordered by started_at DESC, id DESC. The single source of the
	 * "latest subscription" access path — shared by SadAnalytics_Report_Customers::from_sql()
	 * (the display JOIN) and this class's customer status filter — so a filtered
	 * status can never drift from the displayed one. Requires alias `c` in the outer
	 * query. $column is a trusted, code-defined column name (never user input).
	 *
	 * @since 1.2.29
	 * @param string $column Subscription column name (trusted literal).
	 * @return string
	 */
	public static function latest_subscription_column( $column ) {
		$subs = SadAnalytics_DB_Helper::table( 'subscriptions' );
		return "( SELECT sub_lt.{$column} FROM {$subs} sub_lt WHERE sub_lt.customer_id = c.id ORDER BY sub_lt.started_at DESC, sub_lt.id DESC LIMIT 1 )";
	}

	/**
	 * Build the Customers WHERE clause and args from a sanitised filter array.
	 *
	 * @since 1.0.0
	 * @since 1.2.30 Added the referral-source filter (SadAnalytics_Referral_Source::URL_PARAM).
	 * @since 1.2.38 The status filter accepts a comma list, OR-ing a `pending`
	 *               entry with a plain IN-list of the rest.
	 * @param array $filters Raw $_GET.
	 * @return array [ string $clause, array $args ] — `$clause` starts with 'AND'.
	 */
	public static function build_customers_where( array $filters ) {
		global $wpdb;

		$subs_tbl      = SadAnalytics_DB_Helper::table( 'subscriptions' );
		$providers_tbl = SadAnalytics_DB_Helper::table( 'providers' );

		$clauses = array();
		$args    = array();

		// Tab filter — All / Subscribers / One-time.
		$tab = SadAnalytics_Customer_Tab::resolve(
			isset( $filters[ SadAnalytics_Customer_Tab::URL_PARAM ] ) ? $filters[ SadAnalytics_Customer_Tab::URL_PARAM ] : null,
			SadAnalytics_Customer_Tab::TAB_ALL
		);
		if ( SadAnalytics_Customer_Tab::TAB_SUBSCRIBERS === $tab ) {
			$clauses[] = "AND EXISTS ( SELECT 1 FROM {$subs_tbl} sub_tab WHERE sub_tab.customer_id = c.id )";
		} elseif ( SadAnalytics_Customer_Tab::TAB_ONE_TIME === $tab ) {
			$clauses[] = "AND NOT EXISTS ( SELECT 1 FROM {$subs_tbl} sub_tab WHERE sub_tab.customer_id = c.id )";
		} elseif ( SadAnalytics_Customer_Tab::TAB_UNMATCHED === $tab ) {
			$clauses[] = 'AND ' . self::UNMATCHED_SQL;
		}

		// Status filter — matches the customer's CURRENT (latest) subscription, the
		// same one the Status column displays: both go through the shared
		// latest_subscription_column() (SadAnalytics_Report_Customers::from_sql() uses it for the
		// display JOIN), so the filtered status can never disagree with the displayed
		// one. Filtering by e.g. Cancelled shows customers who are currently cancelled,
		// NOT anyone who merely has an old cancelled sub (a resubscriber whose latest
		// sub is active). A customer with no subs -> the subquery is NULL -> excluded.
		//
		// @since 1.2.38 $filters[ status ] now carries a comma list (
		// SadAnalytics_Report::STATUS_LIST_SEPARATOR). This method has exactly two
		// callers, both in SadAnalytics_Report_Customers: build_where() (the
		// report's row filter) and summary() (the KPI cards). Both now route through
		// SadAnalytics_Report_Customers::with_resolved_status() before delegating here,
		// so the two can never disagree on any input, including the 'current'
		// alias -- which this method's own per-slug resolve() call below
		// CANNOT expand; only with_resolved_status()'s resolve_statuses() does
		// (an earlier version of this method had summary() call it with
		// $filters raw and unresolved, and 'current' is exactly the input
		// that then silently disagreed with build_where()'s pre-resolved
		// path). The loop below still parses an un-resolved comma string of
		// plain slugs the same as a pre-resolved one, proven directly by a
		// test that calls this method without going through either report
		// caller -- but that is this method staying caller-agnostic, not
		// something either current caller relies on any more. The
		// single-slug case ('active', no comma) is BEHAVIOURALLY identical to
		// before 1.2.38 -- the IN-list degrades to one placeholder, and the OR
		// branch never fires without a second slug -- though the emitted SQL
		// text now reads `status IN ( %s )` wrapped in one extra pair of
		// parens, not the old bare `status = %s`.
		$status_raw = isset( $filters[ SadAnalytics_Subscription_Status::URL_PARAM ] ) ? (string) $filters[ SadAnalytics_Subscription_Status::URL_PARAM ] : '';
		$statuses   = array();
		foreach ( explode( SadAnalytics_Report::STATUS_LIST_SEPARATOR, $status_raw ) as $s ) {
			$s = SadAnalytics_Subscription_Status::resolve( $s, '' ); // resolve() already trims.
			if ( '' !== $s ) {
				$statuses[ $s ] = true;
			}
		}
		$statuses = array_keys( $statuses );
		if ( ! empty( $statuses ) ) {
			$parts       = array();
			$has_pending = in_array( SadAnalytics_Subscription_Status::PENDING, $statuses, true );
			$plain       = array_values( array_diff( $statuses, array( SadAnalytics_Subscription_Status::PENDING ) ) );
			if ( $has_pending ) {
				// The latest sub is scheduled to cancel at period end. Also excludes
				// a latest sub that has ALREADY cancelled: an early cancellation
				// (before the scheduled period end) leaves cancel_at_period_end = 1
				// and a stale FUTURE cancel_at unchanged at the provider, so without
				// this exclusion an already-churned customer stayed "Pending
				// cancellation" here forever. SadAnalytics_Customer_Insights::risk_signals()
				// (the drawer's cancel-scheduled signal, 1.2.31) carries the
				// identical status guard, so the drawer and this filter -- which
				// backs the list and the summary cards -- now agree.
				$parts[] = '(' . self::latest_subscription_column( 'cancel_at_period_end' ) . ' = 1'
					. ' AND ' . self::latest_subscription_column( 'cancel_at' ) . ' >= UTC_TIMESTAMP()'
					. ' AND ' . self::latest_subscription_column( 'status' ) . ' != %s)';
				$args[]  = SadAnalytics_Subscription_Status::CANCELLED;
			}
			if ( ! empty( $plain ) ) {
				$parts[] = self::latest_subscription_column( 'status' ) . ' IN ( ' . SadAnalytics_DB_Helper::placeholders( count( $plain ), '%s' ) . ' )';
				foreach ( $plain as $s ) {
					$args[] = $s;
				}
			}
			// Ticking pending alongside plain statuses ORs the two shapes: a
			// customer counts if EITHER their latest sub is the pending-cancellation
			// shape OR its status is one of the plainly-ticked slugs. Ticking
			// pending alone leaves $parts with one element, so this wraps it in
			// an extra (redundant but harmless) pair of parens rather than
			// emitting the pre-1.2.38 clause's exact text.
			$clauses[] = 'AND (' . implode( ' OR ', $parts ) . ')';
		}

		// Referral source filter — exact match against the admin-managed value
		// stored on this customer row (owner-entered, never provider data). The
		// NONE_SENTINEL ('__none', never itself a valid list entry) selects
		// customers with no referral source recorded, so "unset" is filterable
		// distinctly from any real value. This matches the STORED string, not
		// against the CURRENT admin-managed list (SadAnalytics_Referral_Source::get_list()),
		// so a value an admin later removes from Settings stays filterable here —
		// deleting "Instagram" from the list never hides customers already tagged
		// with it.
		$referral = isset( $filters[ SadAnalytics_Referral_Source::URL_PARAM ] )
			? sanitize_text_field( wp_unslash( $filters[ SadAnalytics_Referral_Source::URL_PARAM ] ) )
			: '';
		if ( '' !== $referral ) {
			if ( SadAnalytics_Referral_Source::NONE_SENTINEL === $referral ) {
				$clauses[] = "AND (c.referral_source IS NULL OR c.referral_source = '')";
			} else {
				$clauses[] = 'AND c.referral_source = %s';
				$args[]    = $referral;
			}
		}

		// Plan filter — exact match against the most recent sub.
		$plan = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] )
			? sanitize_text_field( wp_unslash( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PLAN ] ) )
			: '';
		if ( '' !== $plan ) {
			$clauses[] = "AND EXISTS (
				SELECT 1 FROM {$subs_tbl} sub_pl
				WHERE sub_pl.customer_id = c.id
				  AND sub_pl.plan_name = %s
			)";
			$args[]    = $plan;
		}

		// Provider filter — by provider_type slug.
		$provider = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER ] )
			? sanitize_key( wp_unslash( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER ] ) )
			: '';
		if ( '' !== $provider ) {
			$clauses[] = "AND EXISTS (
				SELECT 1 FROM {$providers_tbl} pr_f
				WHERE pr_f.id = c.provider_id
				  AND pr_f.provider_type = %s
			)";
			$args[]    = $provider;
		}

		// Search filter — LIKE against customer email.
		$q = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] )
			? sanitize_text_field( wp_unslash( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] ) )
			: '';
		if ( '' !== $q ) {
			$clauses[] = 'AND c.email LIKE %s';
			$args[]    = '%' . $wpdb->esc_like( $q ) . '%';
		}

		// Only customers with a subscription or a payment count as customers.
		$clauses[] = 'AND ' . SadAnalytics_Model_Customer::activity_exists_sql( 'c' );

		return array( implode( "\n\t", $clauses ), $args );
	}

	/**
	 * Build the Transactions WHERE clause and args from a sanitised filter array.
	 *
	 * @since 1.0.0
	 * @param array $filters Raw $_GET.
	 * @return array [ string $clause, array $args ]
	 */
	public static function build_transactions_where( array $filters ) {
		global $wpdb;

		$providers_tbl = SadAnalytics_DB_Helper::table( 'providers' );

		$clauses = array();
		$args    = array();

		// Date range filter — SadAnalytics_Report_Range presets (custom uses start/end).
		// The report adapters resolve the range and pass it as custom start/end;
		// this also accepts a bare preset slug for any direct caller.
		$range = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_RANGE ] )
			? sanitize_text_field( wp_unslash( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_RANGE ] ) )
			: '';
		if ( '' !== $range && in_array( $range, SadAnalytics_Report_Range::all_presets(), true ) ) {
			$cust_start = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_START ] ) ? sanitize_text_field( wp_unslash( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_START ] ) ) : '';
			$cust_end   = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_END ] ) ? sanitize_text_field( wp_unslash( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_END ] ) ) : '';
			$dates      = SadAnalytics_Report_Range::resolve_dates( $range, $cust_start, $cust_end );
			if ( ! empty( $dates['start'] ) && ! empty( $dates['end'] ) ) {
				$clauses[] = 'AND p.payment_date BETWEEN %s AND %s';
				$args[]    = $dates['start'] . ' 00:00:00';
				$args[]    = $dates['end']   . ' 23:59:59';
			}
		}

		// Type filter — recurring vs single_payment.
		$type = SadAnalytics_Transaction_Type::resolve(
			isset( $filters[ SadAnalytics_Transaction_Type::URL_PARAM ] ) ? $filters[ SadAnalytics_Transaction_Type::URL_PARAM ] : null,
			''
		);
		$is_sub = SadAnalytics_Transaction_Type::to_is_subscription_payment( $type );
		if ( null !== $is_sub ) {
			$clauses[] = 'AND p.is_subscription_payment = %d';
			$args[]    = $is_sub;
		}

		// Status filter — payment-status whitelist. 'refunded' is a display
		// token only (@since 1.2.33): a refunded charge is stored as
		// 'succeeded' with refunded_amount set, so the Refunded chip filters
		// on refunded_amount instead of a status value that can no longer
		// occur in the column.
		//
		// DEFAULT (no chip selected) is `= 'succeeded'` alone, never
		// `IN ('succeeded','refunded')` -- 'refunded' can no
		// longer occur as a stored value. Without a default, a failed
		// payment's full raw amount would be LISTED (and summed into the
		// signed Amount column's grand total) while the summary's Gross
		// excludes it entirely, so the column and the summary would
		// permanently disagree. A user who explicitly wants to see failed or
		// refunded rows still can, via the Failed / Refunded chip below.
		$status = isset( $filters[ SadAnalytics_Subscription_Status::URL_PARAM ] )
			? sanitize_key( wp_unslash( $filters[ SadAnalytics_Subscription_Status::URL_PARAM ] ) )
			: '';
		if ( SadAnalytics_Payment_Status::REFUNDED === $status ) {
			$clauses[] = 'AND p.refunded_amount > 0';
		} elseif ( SadAnalytics_Payment_Status::is_valid( $status ) ) {
			$clauses[] = 'AND p.status = %s';
			$args[]    = $status;
		} else {
			$clauses[] = 'AND p.status = %s';
			$args[]    = SadAnalytics_Payment_Status::SUCCEEDED;
		}

		// Currency filter — ISO 4217.
		$currency = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_CURRENCY ] )
			? strtoupper( sanitize_text_field( wp_unslash( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_CURRENCY ] ) ) )
			: '';
		if ( '' !== $currency && preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			$clauses[] = 'AND p.currency = %s';
			$args[]    = $currency;
		}

		// Provider filter — by provider_type slug.
		$provider = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER ] )
			? sanitize_key( wp_unslash( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_PROVIDER ] ) )
			: '';
		if ( '' !== $provider ) {
			$clauses[] = "AND EXISTS (
				SELECT 1 FROM {$providers_tbl} pr_f
				WHERE pr_f.id = p.provider_id
				  AND pr_f.provider_type = %s
			)";
			$args[]    = $provider;
		}

		// Search filter — LIKE against customer email, plan_name, product_label.
		$q = isset( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] )
			? sanitize_text_field( wp_unslash( $filters[ SadAnalytics_Admin_Pages::URL_PARAM_QUERY ] ) )
			: '';
		if ( '' !== $q ) {
			$like      = '%' . $wpdb->esc_like( $q ) . '%';
			$clauses[] = '
				AND ( c.email LIKE %s
				   OR s.plan_name LIKE %s
				   OR p.product_label LIKE %s )';
			$args[]    = $like;
			$args[]    = $like;
			$args[]    = $like;
		}

		return array( implode( "\n\t", $clauses ), $args );
	}
}
