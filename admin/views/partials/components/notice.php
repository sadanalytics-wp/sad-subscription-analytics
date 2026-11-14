<?php
/**
 * Notice partial — unified render path for all SadAnalytics admin notices.
 *
 * notice_id MUST be one of SadAnalytics_Notice::ID_*. Dismissable notices persist
 * via the sadanalytics_save_user_pref AJAX endpoint with pref_key=dismissed_notices.
 *
 * Phase 13 M3.
 *
 * @package Sad_Subscription_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sadanalytics_notice' ) ) :
	/**
	 * Render a SadAnalytics admin notice.
	 *
	 * @since 1.0.0
	 * @param array $args {
	 *     @type string $notice_id    Required. SadAnalytics_Notice::ID_*.
	 *     @type string $type         'info'|'success'|'warning'|'error'. Default 'info'.
	 *     @type string $message      Required. Message text (HTML-allowed when allow_html=true).
	 *     @type string $action_label Optional. CTA text.
	 *     @type string $action_url   Optional. CTA URL.
	 *     @type bool   $dismissible  Default false.
	 *     @type bool   $allow_html   Default false. When true, $message is wp_kses_post()'d.
	 * }
	 * @return void
	 */
	function sadanalytics_notice( array $args ) {
		$args = wp_parse_args( $args, array(
			'notice_id'    => '',
			'type'         => 'info',
			'message'      => '',
			'action_label' => '',
			'action_url'   => '',
			'dismissible'  => false,
			'allow_html'   => false,
		) );

		if ( '' === $args['notice_id'] || ! SadAnalytics_Notice::is_valid_id( $args['notice_id'] ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				printf( '<!-- sadanalytics_notice: invalid notice_id "%s" -->', esc_html( (string) $args['notice_id'] ) );
			}
			return;
		}

		// Honor user dismissal.
		if ( $args['dismissible'] && SadAnalytics_Notice::is_dismissed( $args['notice_id'], get_current_user_id() ) ) {
			return;
		}

		$type_class   = 'sadanalytics-notice-' . sanitize_html_class( $args['type'], 'info' );
		$dismiss_attr = $args['dismissible'] ? ' is-dismissible' : '';
		?>
		<div class="sadanalytics-notice notice <?php echo esc_attr( $type_class . $dismiss_attr ); ?>" data-notice-id="<?php echo esc_attr( $args['notice_id'] ); ?>">
			<p>
				<?php echo $args['allow_html'] ? wp_kses_post( $args['message'] ) : esc_html( $args['message'] ); ?>
				<?php if ( '' !== $args['action_label'] && '' !== $args['action_url'] ) : ?>
					<a href="<?php echo esc_url( $args['action_url'] ); ?>" class="button button-primary sadanalytics-notice-action"><?php echo esc_html( $args['action_label'] ); ?></a>
				<?php endif; ?>
			</p>
			<?php if ( $args['dismissible'] ) : ?>
				<button type="button" class="notice-dismiss sadanalytics-notice-dismiss">
					<span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'sad-subscription-analytics' ); ?></span>
				</button>
			<?php endif; ?>
		</div>
		<?php
	}
endif;
