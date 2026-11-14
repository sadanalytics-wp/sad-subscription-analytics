<?php
/**
 * Settings tab -- Connectors. Lists detected connectors with an on/off toggle and
 * a preview of what SadAnalytics found in the membership plugin's orders, grouped by how
 * each payment gateway is handled (imported / skipped / needs review).
 *
 * Reads SadAnalytics_Connector_Registry::descriptors() (if available). When the registry
 * class is not present (e.g. during unit tests or before the connector module
 * loads) an empty array is used so no PHP notice fires.
 *
 * @package Sad_Subscription_Analytics
 * @since   1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sadanalytics_connectors = class_exists( 'SadAnalytics_Connector_Registry' ) ? SadAnalytics_Connector_Registry::descriptors() : array();

/**
 * The one connector whose review panel renders below, if any: the first
 * descriptor declaring `has_preview` (SadAnalytics_Connector_Registry::descriptors()).
 * There is exactly one panel in this markup regardless of how many
 * connectors are registered -- generalising handle_connector_preview() (see
 * class-sadanalytics-ajax-handler.php) made the DISPATCH generic, not the number of
 * panels this view renders; today only one connector declares a preview_cb
 * (the SadAnalytics Pro add-on's), so this is still its panel, just no longer
 * hardcoded to it by name.
 *
 * @since 1.3.0
 * @var array|null
 */
$sadanalytics_preview_connector = null;
foreach ( $sadanalytics_connectors as $sadanalytics_connector_candidate ) {
	if ( ! empty( $sadanalytics_connector_candidate['has_preview'] ) ) {
		$sadanalytics_preview_connector = $sadanalytics_connector_candidate;
		break;
	}
}

/**
 * Render an inline "?" help tip (CSS-only, reuses the shared .sadanalytics-tip component).
 *
 * @param string $text Tooltip body (already translated).
 * @return void
 */
$sadanalytics_conn_tip = function ( $text ) {
	printf(
		'<span class="sadanalytics-tip"><span class="sadanalytics-tip-mark" tabindex="0" role="button" aria-label="%1$s">?</span><span class="sadanalytics-tip-bubble" role="tooltip">%2$s</span></span>',
		esc_attr( $text ),
		esc_html( $text )
	);
};
?>
<div class="sadanalytics-set-wrap">
	<div class="sadanalytics-set-section sadanalytics-set-card">
		<div class="sadanalytics-set-card-pad">
			<div class="sadanalytics-set-h"><?php esc_html_e( 'Connectors', 'sad-subscription-analytics' ); ?></div>
			<p class="sadanalytics-set-desc"><?php esc_html_e( 'Connectors pull data from membership plugins on this site. They turn on automatically when a supported plugin is detected.', 'sad-subscription-analytics' ); ?></p>

			<?php if ( empty( $sadanalytics_connectors ) ) : ?>
				<p id="sadanalytics-connectors-empty" class="sadanalytics-u-muted"><?php esc_html_e( 'No connectors are available yet.', 'sad-subscription-analytics' ); ?></p>
			<?php else : ?>
				<div class="sadanalytics-conn-list">
					<?php foreach ( $sadanalytics_connectors as $sadanalytics_connector ) : ?>
						<div class="sadanalytics-conn-item" data-connector="<?php echo esc_attr( $sadanalytics_connector['id'] ); ?>">
							<div class="sadanalytics-conn-item-main">
								<span class="sadanalytics-conn-item-name"><?php echo esc_html( $sadanalytics_connector['name'] ); ?></span>
								<?php if ( $sadanalytics_connector['detected'] ) : ?>
									<span class="sadanalytics-conn-item-status sadanalytics-is-detected">
										<span class="sadanalytics-conn-dot" aria-hidden="true"></span>
										<?php
										echo esc_html(
											sprintf(
												/* translators: %s: detected plugin version number */
												__( 'Detected, version %s', 'sad-subscription-analytics' ),
												$sadanalytics_connector['version']
											)
										);
										?>
									</span>
								<?php else : ?>
									<span class="sadanalytics-conn-item-status"><?php esc_html_e( 'Not installed', 'sad-subscription-analytics' ); ?></span>
								<?php endif; ?>
							</div>

							<?php if ( $sadanalytics_connector['detected'] ) : ?>
								<div class="sadanalytics-conn-item-control">
									<span class="sadanalytics-conn-state" data-on="<?php esc_attr_e( 'On', 'sad-subscription-analytics' ); ?>" data-off="<?php esc_attr_e( 'Off', 'sad-subscription-analytics' ); ?>">
										<?php echo $sadanalytics_connector['enabled'] ? esc_html__( 'On', 'sad-subscription-analytics' ) : esc_html__( 'Off', 'sad-subscription-analytics' ); ?>
									</span>
									<label class="sadanalytics-toggle">
										<input
											type="checkbox"
											class="sadanalytics-connector-enable"
											data-connector-id="<?php echo esc_attr( $sadanalytics_connector['id'] ); ?>"
											<?php checked( $sadanalytics_connector['enabled'] ); ?>
										>
										<span class="sadanalytics-toggle-track"></span>
									</label>
								</div>
							<?php else : ?>
								<span class="sadanalytics-u-muted">&mdash;</span>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>

				<?php if ( null !== $sadanalytics_preview_connector ) : ?>
				<div id="sadanalytics-connector-preview" class="sadanalytics-conn-preview" data-connector-id="<?php echo esc_attr( $sadanalytics_preview_connector['id'] ); ?>" hidden>
					<div class="sadanalytics-conn-preview-head">
						<h3 class="sadanalytics-conn-preview-title"><?php echo esc_html( $sadanalytics_preview_connector['preview_title'] ); ?></h3>
						<p class="sadanalytics-set-desc"><?php esc_html_e( 'Your payment gateways, grouped by how SadAnalytics handles each one. Orders is the number of matching orders. Amount is their combined total.', 'sad-subscription-analytics' ); ?></p>
					</div>

					<?php
					$sadanalytics_conn_groups = array(
						'offline'      => array(
							'label' => __( 'Imported', 'sad-subscription-analytics' ),
							'tip'   => __( 'Manual or off-processor payments such as cheque, bank transfer, or admin-added orders. SadAnalytics imports these because no other connected source covers them.', 'sad-subscription-analytics' ),
						),
						'external'     => array(
							'label' => __( 'Skipped', 'sad-subscription-analytics' ),
							'tip'   => __( 'Payments taken by an online payment processor. Those from your connected payment provider already reach SadAnalytics directly, so importing them here would count them twice. SadAnalytics does not read other payment processors yet, so their payments are not counted.', 'sad-subscription-analytics' ),
						),
						'unclassified' => array(
							'label' => __( 'Needs review', 'sad-subscription-analytics' ),
							'tip'   => __( 'Orders from a gateway SadAnalytics does not recognize. Not imported. If it is a manual or offline method, add it to the offline list. If it is a card processor, you can leave it.', 'sad-subscription-analytics' ),
						),
					);
					foreach ( $sadanalytics_conn_groups as $sadanalytics_bucket => $sadanalytics_group ) :
						?>
						<div class="sadanalytics-conn-group" data-bucket="<?php echo esc_attr( $sadanalytics_bucket ); ?>" hidden>
							<div class="sadanalytics-conn-group-h">
								<?php echo esc_html( $sadanalytics_group['label'] ); ?>
								<?php $sadanalytics_conn_tip( $sadanalytics_group['tip'] ); ?>
							</div>
							<table class="sadanalytics-conn-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Gateway', 'sad-subscription-analytics' ); ?></th>
										<th><?php esc_html_e( 'Environment', 'sad-subscription-analytics' ); ?></th>
										<th><?php esc_html_e( 'Status', 'sad-subscription-analytics' ); ?></th>
										<th class="sadanalytics-conn-num"><?php esc_html_e( 'Orders', 'sad-subscription-analytics' ); ?></th>
										<th class="sadanalytics-conn-num"><?php esc_html_e( 'Amount', 'sad-subscription-analytics' ); ?></th>
									</tr>
								</thead>
								<tbody></tbody>
							</table>
						</div>
					<?php endforeach; ?>

					<p class="sadanalytics-conn-empty sadanalytics-u-muted" hidden><?php echo esc_html( $sadanalytics_preview_connector['preview_empty'] ); ?></p>
				</div>
				<?php endif; ?>
			<?php endif; ?>

			<?php
			// 1A.2 -- surface a detected host plugin the free core cannot import as a
			// "get SadAnalytics Pro" upsell, sourced provider-agnostically from the gap-detector
			// framework. Each gap closes through its own detector: once a connector
			// registers under the id that detector watches (the SadAnalytics Pro add-on's row
			// above), it reads closed, so that row and its upsell never both show,
			// while a connector under any other id leaves a still-open gap's upsell
			// in place. Emits nothing when no connector-type gap is open.
			include SADANALYTICS_PLUGIN_DIR . 'admin/views/shared/connector-upsell.php';
			?>
		</div>
	</div>
</div>
