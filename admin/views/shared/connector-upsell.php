<?php
/**
 * Connectors-tab acquisition upsell: detected host plugins SadAnalytics Pro would import
 * (tracker 1A.2).
 *
 * Reads SadAnalytics_Gap_Detectors::detected( SadAnalytics_Connector_Gap_Interface::class ) and
 * renders one upsell row for each detector that BOTH implements that marker AND
 * currently detect()s (the marker is checked first, so a metric gap's detect() is
 * never asked here) -- the detector's label(), the copy "Detected. Import
 * automatically with SadAnalytics Pro", and a CTA <a> to its cta_url() (the pricing page).
 * It reuses the Connectors tab's own .sadanalytics-conn-* row vocabulary so an upsell
 * reads as a connector row, and the shared .sadanalytics-pro-hint-cta button-link
 * affordance.
 *
 * PROVIDER-AGNOSTIC by construction: it echoes only the generic
 * SadAnalytics_Gap_Detector_Interface surface gathered from the registry, so no host
 * plugin is named here (the host-plugin specifics stay inside each detector). A
 * metric-gap detector such as SadAnalytics_Gap_Detector_Renewals does not carry the marker
 * and so never appears on this tab.
 *
 * When no connector-gap detects, the partial renders NOTHING (no wrapper), so the
 * tab is byte-identical to before -- which is why the characterization
 * settings-page golden, whose fixture has no host plugin, does not move.
 *
 * tab-connectors.php always includes this; each gap closes through its own
 * detector. Once a connector registers under the id that detector watches (the
 * SadAnalytics Pro add-on's connector for that host, which renders its own row above),
 * the detector reads closed, so that connector's row and this "get Pro" upsell
 * never both show -- while a connector under any other id leaves a still-open
 * gap's upsell in place, even one a third party wrote for the same host.
 *
 * Lives in admin/views/shared/, not admin/views/partials/, because
 * SadAnalytics_Partial_Scope::all_renderable() discovers partials from disk and a new file
 * there would move the characterization class golden (same reason as
 * admin/views/shared/pro-adds-hint.php).
 *
 * @package Sad_Subscription_Analytics
 * @since   1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The open connector-type gaps on this install: detectors carrying the
// SadAnalytics_Connector_Gap_Interface marker whose condition is detected.
$sadanalytics_connector_gaps = SadAnalytics_Gap_Detectors::detected( SadAnalytics_Connector_Gap_Interface::class );

// Empty state: no detected connector gap means no upsell at all (zero bytes), so
// the tab is unchanged on an install with no importable host plugin.
if ( empty( $sadanalytics_connector_gaps ) ) {
	return;
}
?>
<div class="sadanalytics-conn-list">
	<?php foreach ( $sadanalytics_connector_gaps as $sadanalytics_connector_gap ) : ?>
		<div class="sadanalytics-conn-item">
			<div class="sadanalytics-conn-item-main">
				<span class="sadanalytics-conn-item-name"><?php echo esc_html( $sadanalytics_connector_gap->label() ); ?></span>
				<span class="sadanalytics-conn-item-status"><?php esc_html_e( 'Detected. Import automatically with SadAnalytics Pro', 'sad-subscription-analytics' ); ?></span>
			</div>
			<a class="sadanalytics-pro-hint-cta" href="<?php echo esc_url( $sadanalytics_connector_gap->cta_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get SadAnalytics Pro', 'sad-subscription-analytics' ); ?></a>
		</div>
	<?php endforeach; ?>
</div>
