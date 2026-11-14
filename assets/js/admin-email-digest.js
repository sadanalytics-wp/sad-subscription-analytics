/**
 * SadAnalytics admin — email digest settings tab.
 *
 * Wires:
 *  - "Send test email now" button → sadanalytics_send_test_digest AJAX
 *  - "Preview content" button     → sadanalytics_preview_digest AJAX → iframe srcdoc
 *  - Preview modal open/close (Escape, backdrop, × button)
 *  - Recipient warning notice visibility (toggled on input + enabled changes)
 *
 * Depends on sadanalytics-admin-shell (window.SadAnalytics.trapFocus, window.SadAnalytics.untrapFocus,
 * window.sadanalyticsShell.requestMessage).
 * Declared in $deps for the registered script.
 *
 * Phase 18.
 */
( function ( $ ) {
	'use strict';

	if ( typeof window.sadanalyticsSettings === 'undefined' ) {
		return;
	}

	var ajaxUrl = window.sadanalyticsSettings.ajaxUrl;
	var nonce   = window.sadanalyticsSettings.nonce;

	// ── Elements ───────────────────────────────────────────────────────────────
	var $sendBtn        = $( '#sadanalytics-digest-send-test' );
	var $previewBtn     = $( '#sadanalytics-digest-preview' );
	var $modal          = $( '#sadanalytics-digest-preview-modal' );
	var $closeBtn       = $modal.find( '.sadanalytics-digest-preview-close' );
	var $backdrop       = $modal.find( '.sadanalytics-digest-preview-backdrop' );
	var $recipientInput = $( '#sadanalytics-digest-recipient' );
	var $enabledCheck   = $( '#sadanalytics-digest-enabled' );
	var $warning        = $( '[data-notice-id="digest_no_recipient"]' );

	// ── Recipient warning visibility ──────────────────────────────────────────
	function updateWarningVisibility() {
		var enabled      = $enabledCheck.is( ':checked' );
		var hasRecipient = $recipientInput.val().trim().length > 0;
		if ( enabled && ! hasRecipient ) {
			$warning.show();
		} else {
			$warning.hide();
		}
	}

	$recipientInput.on( 'input', updateWarningVisibility );
	$enabledCheck.on( 'change', updateWarningVisibility );
	updateWarningVisibility();

	// ── Feedback container (inserted below the action buttons) ────────────────
	var $feedbackContainer = $( '<div class="sadanalytics-digest-feedback" style="margin:12px 0;"></div>' );
	if ( $sendBtn.length ) {
		$sendBtn.closest( '.sadanalytics-digest-actions' ).after( $feedbackContainer );
	}

	function showFeedback( type, message ) {
		$feedbackContainer.html(
			'<div class="sadanalytics-notice notice sadanalytics-notice-' + type + '" style="display:block;">' +
			'<p>' + $( '<span>' ).text( message ).html() + '</p>' +
			'</div>'
		).show();
		if ( 'success' === type ) {
			setTimeout( function () { $feedbackContainer.fadeOut(); }, 4000 );
		}
	}

	// ── Test Send ──────────────────────────────────────────────────────────────
	$sendBtn.on( 'click', function () {
		var $btn  = $( this );
		var i18n  = ( window.sadanalyticsSettings.i18n && window.sadanalyticsSettings.i18n.digest ) ? window.sadanalyticsSettings.i18n.digest : {};
		$btn.prop( 'disabled', true ).text( i18n.sending || 'Sending…' );

		$.post( ajaxUrl, { action: sadanalyticsSettings.ajaxActions.sendTestDigest, nonce: nonce } )
			.done( function ( response ) {
				if ( response.success ) {
					showFeedback( 'success', i18n.sent || 'Test email sent successfully.' );
				} else {
					showFeedback( 'error', ( response.data && response.data.message )
						? response.data.message
						: ( i18n.sendFailed || 'Could not send test email.' ) );
				}
			} )
			.fail( function ( jqXHR ) {
				showFeedback( 'error', window.sadanalyticsShell.requestMessage( jqXHR, i18n.requestFailed || 'Request failed. Check your connection.' ) );
			} )
			.always( function () {
				$btn.prop( 'disabled', false ).text( i18n.sendBtnDefault || 'Send test email now' );
			} );
	} );

	// ── Preview ────────────────────────────────────────────────────────────────
	$previewBtn.on( 'click', function () {
		var $btn  = $( this );
		var i18n  = ( window.sadanalyticsSettings.i18n && window.sadanalyticsSettings.i18n.digest ) ? window.sadanalyticsSettings.i18n.digest : {};
		var origText = $btn.text();
		$btn.prop( 'disabled', true ).text( i18n.generating || 'Generating…' );

		$.post( ajaxUrl, { action: sadanalyticsSettings.ajaxActions.previewDigest, nonce: nonce } )
			.done( function ( response ) {
				if ( response.success && response.data && response.data.html ) {
					// Assign via DOM property (not innerHTML) so literal quotes in
					// filtered HTML cannot break the srcdoc attribute.
					document.getElementById( 'sadanalytics-digest-preview-iframe' ).srcdoc = response.data.html;
					openModal();
				} else {
					showFeedback( 'error', ( response.data && response.data.message )
						? response.data.message
						: ( i18n.previewFailed || 'Could not load preview.' ) );
				}
			} )
			.fail( function ( jqXHR ) {
				showFeedback( 'error', window.sadanalyticsShell.requestMessage( jqXHR, i18n.requestFailed || 'Request failed. Check your connection.' ) );
			} )
			.always( function () {
				$btn.prop( 'disabled', false ).text( origText );
			} );
	} );

	// ── Modal open / close ─────────────────────────────────────────────────────
	function onEscapeKey( e ) {
		if ( 27 === e.which ) {
			closeModal();
		}
	}

	function openModal() {
		$modal.removeAttr( 'hidden' );
		window.SadAnalytics.trapFocus( $modal[0] );
		$( document ).on( 'keydown.sadanalyticsDigestModal', onEscapeKey );
	}

	function closeModal() {
		$modal.attr( 'hidden', '' );
		window.SadAnalytics.untrapFocus( $modal[0] );
		$( document ).off( 'keydown.sadanalyticsDigestModal' );
		$previewBtn.trigger( 'focus' );
	}

	$closeBtn.on( 'click', closeModal );
	$backdrop.on( 'click', closeModal );

} )( jQuery );
