<?php
/**
 * Pagination component — wraps WordPress core paginate_links().
 *
 * Phase 14 M_.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sadanalytics_pagination' ) ) :
	/**
	 * Render a paginated nav strip with a "Showing X–Y of Z" prefix.
	 *
	 * Delegates page-link rendering to WordPress core paginate_links() so
	 * prev/next disabled state + aria-current="page" on the active page
	 * are handled natively. The prefix line is added by this helper.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Keeps the caller's query_args on every page link instead of
	 *              copying the whole of $_GET.
	 * @param array $args {
	 *     @type int    $total      Total row count across all pages. Required.
	 *     @type int    $per_page   Rows per page. Default 25.
	 *     @type int    $current    Current page number (1-based). Default 1.
	 *     @type string $base_url   Base URL the page links extend. Required.
	 *     @type string $param_name URL query param carrying the page number. Default 'paged'.
	 *     @type array  $query_args Query args every page link keeps, so filter
	 *                              state survives a page change: the caller's
	 *                              whitelisted filters. Default none.
	 * }
	 * @return void
	 */
	function sadanalytics_pagination( array $args ) {
		$defaults = array(
			'total'      => 0,
			'per_page'   => 25,
			'current'    => 1,
			'base_url'   => '',
			'param_name' => 'paged',
			'query_args' => array(),
		);
		$args = wp_parse_args( $args, $defaults );

		$total      = max( 0, (int) $args['total'] );
		$per_page   = max( 1, (int) $args['per_page'] );
		$current    = max( 1, (int) $args['current'] );
		$base_url   = (string) $args['base_url'];
		$param_name = (string) $args['param_name'];

		if ( 0 === $total ) {
			return;
		}

		$total_pages = (int) ceil( $total / $per_page );
		$showing_from = ( ( $current - 1 ) * $per_page ) + 1;
		$showing_to   = min( $current * $per_page, $total );

		// Build the base from base_url plus the caller's query args (the report
		// page passes its whitelisted filters). The AJAX re-render passes none:
		// sadanalytics-report-page.js catches those links, reads only `paged` and keeps
		// the filters itself. SadAnalytics reads no request input here; WordPress's
		// paginate_links() does merge query args of the current request URL that
		// the base lacks (get_pagenum_link()). paginate_links() replaces %#% with
		// the page number, which the base carries directly, so format is empty.
		$preserved = array();
		foreach ( (array) $args['query_args'] as $k => $v ) {
			if ( ! is_string( $k ) || ! is_scalar( $v ) || $param_name === $k ) {
				continue;
			}
			$preserved[ sanitize_key( $k ) ] = sanitize_text_field( (string) $v );
		}
		$base_with_args = add_query_arg( $preserved, $base_url );

		$page_links = paginate_links( array(
			'base'      => add_query_arg( $param_name, '%#%', $base_with_args ),
			'format'    => '',
			'total'     => $total_pages,
			'current'   => $current,
			'mid_size'  => 1,
			'end_size'  => 1,
			'type'      => 'plain',
			'prev_text' => esc_html__( '&laquo; Previous', 'sad-subscription-analytics' ),
			'next_text' => esc_html__( 'Next &raquo;', 'sad-subscription-analytics' ),
		) );

		?>
		<nav class="sadanalytics-pagination" aria-label="<?php esc_attr_e( 'Pagination', 'sad-subscription-analytics' ); ?>">
			<span class="sadanalytics-pagination-summary">
				<?php
				echo esc_html( sprintf(
					/* translators: 1: first row index on the current page; 2: last row index; 3: total rows. */
					__( 'Showing %1$s–%2$s of %3$s', 'sad-subscription-analytics' ),
					number_format_i18n( $showing_from ),
					number_format_i18n( $showing_to ),
					number_format_i18n( $total )
				) );
				?>
			</span>
			<?php if ( $total_pages > 1 ) : ?>
				<span class="sadanalytics-pagination-links">
					<?php echo wp_kses_post( (string) $page_links ); ?>
				</span>
			<?php endif; ?>
		</nav>
		<?php
	}
endif;
