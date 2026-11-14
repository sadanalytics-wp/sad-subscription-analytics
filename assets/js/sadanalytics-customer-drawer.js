/**
 * SadAnalytics Customer Drawer — shared module used by both the Customers and
 * Transactions screens (a Transactions member-cell click opens the same
 * drawer scoped to that transaction's customer).
 *
 * Exposes window.SadAnalytics.CustomerDrawer.open. Fetches detail via
 * sadanalytics_get_customer_detail, renders the tmpl-sadanalytics-customer-drawer template
 * (compiled with underscore's _.template) with the response (auto-escaping
 * via <%- %>), slides the Phase 13 drawer in, manages focus trap + Escape
 * close + return-focus.
 *
 * $deps: sadanalytics-admin-shell (sadanalyticsSettings, window.sadanalyticsShell.requestMessage),
 *        sadanalytics-admin-components (sadanalyticsDrawer), wp-util (underscore's _.template).
 *
 * Phase 14.
 */
(function ( $ ) {
	'use strict';

	if ( typeof window.SadAnalytics !== 'object' || null === window.SadAnalytics ) {
		window.SadAnalytics = {};
	}

	// Translatable strings localized on the sadanalytics-customer-drawer handle. Falls
	// back to English so the drawer still works if the localize is absent.
	var i18n = ( window.sadanalyticsCustomerDrawer && window.sadanalyticsCustomerDrawer.i18n ) || {};
	function t( key, fallback ) {
		return ( i18n && i18n[ key ] ) ? i18n[ key ] : fallback;
	}

	var template       = null;
	var returnFocusTo  = null;
	var currentRequest = null;
	var lastCustomerId = null;
	var $drawerBody    = $( '[data-sadanalytics-drawer-body]' );

	function getTemplate() {
		if ( null !== template ) {
			return template;
		}
		// drawer-body.php uses a custom delimiter set: <# #> for control flow and
		// <%- %> for escaped output. WordPress's wp.template() honours Mustache
		// delimiters ({{ }} / {{{ }}}) only, so it would leave every <%- %> literal
		// (the drawer rendered raw placeholders). Compile with underscore directly
		// using the template's actual delimiters — escaped <%- %>, interpolate
		// <%= %>, evaluate <# #>, variable `data` (the same 3-arg _.template form
		// wp.template uses internally). The escape regex tolerates `}` inside an
		// expression (e.g. the toLocaleDateString options object), which a Mustache
		// {{ }} delimiter could not.
		if ( typeof window._ !== 'undefined' && window._.template && typeof window.jQuery !== 'undefined' ) {
			var src = jQuery( '#tmpl-sadanalytics-customer-drawer' ).html();
			if ( src ) {
				template = window._.template( src, null, {
					evaluate:    /<#([\s\S]+?)#>/g,
					interpolate: /<%=([\s\S]+?)%>/g,
					escape:      /<%-([\s\S]+?)%>/g,
					variable:    'data'
				} );
			}
		}
		return template;
	}

	function renderError( $body, message ) {
		$body.html(
			'<div class="sadanalytics-drawer-error">' +
				'<p>' + $( '<div>' ).text( message ).html() + '</p>' +
				'<button type="button" class="button" data-sadanalytics-drawer-retry>' +
					$( '<div>' ).text( t( 'retry', 'Retry' ) ).html() +
				'</button>' +
			'</div>'
		);
	}

	function setBodyHtml( html ) {
		$drawerBody.html( html );
		return $drawerBody;
	}

	function trapFocus( $drawer ) {
		// Move focus to the close button so keyboard users can dismiss without
		// hunting for it. The Phase 13 drawer's Escape handler still works.
		var $close = $drawer.find( '[data-sadanalytics-drawer-close]' ).first();
		if ( $close.length ) {
			$close.focus();
		}
	}

	function openDrawer( customerId, trigger ) {
		if ( ! customerId || ! window.sadanalyticsSettings ) {
			return;
		}
		lastCustomerId = customerId;
		returnFocusTo  = trigger || document.activeElement;

		// Show drawer shell with a loading body immediately.
		var $body   = setBodyHtml( '<div class="sadanalytics-drawer-loading"><p>' + $( '<div>' ).text( t( 'loading', 'Loading…' ) ).html() + '</p></div>' );
		var $drawer = $( '.sadanalytics-drawer' );
		if ( window.sadanalyticsDrawer && typeof window.sadanalyticsDrawer.open === 'function' ) {
			window.sadanalyticsDrawer.open();
		}

		// Cancel any in-flight request before firing a new one.
		if ( currentRequest && currentRequest.abort ) {
			try { currentRequest.abort(); } catch ( e ) {}
		}

		currentRequest = $.post( window.sadanalyticsSettings.ajaxUrl, {
			action:      'sadanalytics_get_customer_detail',
			nonce:       window.sadanalyticsSettings.nonce,
			customer_id: parseInt( customerId, 10 )
		} );

		currentRequest.done( function ( resp ) {
			if ( ! resp || ! resp.success || ! resp.data ) {
				renderError( $body, t( 'loadFailed', 'Could not load customer details.' ) );
				return;
			}

			var tmpl = getTemplate();
			if ( ! tmpl ) {
				renderError( $body, t( 'templateUnavailable', 'Drawer template unavailable.' ) );
				return;
			}

			var html = tmpl( resp.data );
			$body.html( html );
			trapFocus( $drawer );
		} );

		currentRequest.fail( function ( jqXHR, textStatus ) {
			if ( 'abort' === textStatus ) {
				return; // intentional cancellation — leave whatever's already in the body
			}
			renderError( $body, window.sadanalyticsShell.requestMessage( jqXHR, t( 'networkErrorLoad', 'Network error loading customer details.' ) ) );
		} );

		currentRequest.always( function () {
			currentRequest = null;
		} );
	}

	// Hook the existing Phase 13 drawer-close events so we can restore focus
	// to the element that triggered the drawer open.
	$( document ).on( 'click', '[data-sadanalytics-drawer-close], [data-sadanalytics-drawer-backdrop]', function () {
		if ( returnFocusTo && typeof returnFocusTo.focus === 'function' ) {
			setTimeout( function () {
				if ( returnFocusTo && typeof returnFocusTo.focus === 'function' ) {
					returnFocusTo.focus();
					returnFocusTo = null;
				}
			}, 50 );
		}
	} );

	// Retry handler — re-fire the open with the same customer ID.
	$( document ).on( 'click', '[data-sadanalytics-drawer-retry]', function () {
		if ( lastCustomerId ) {
			openDrawer( lastCustomerId, null );
		}
	} );

	// Report framework (Stage 1.5.1) — a customer cell (the .sadanalytics-report-customer-link
	// button rendered by SadAnalytics_Report_Cell's 'customer' type) opens the same drawer.
	// Delegated on document so it survives SadAnalytics.ReportPage's AJAX innerHTML row swaps.
	$( document ).on( 'click', '.sadanalytics-report-customer-link[data-sadanalytics-customer-id]', function ( e ) {
		e.preventDefault();
		var id = $( this ).data( 'sadanalytics-customer-id' );
		if ( id ) {
			openDrawer( id, this );
		}
	} );

	// -------------------------------------------------------------------------
	// Phase 15 — Confirm as subscription / Mark as one-time handlers.
	// -------------------------------------------------------------------------

	function showDrawerNotice( message, isError ) {
		var $body   = $drawerBody;
		var cls     = isError ? 'sadanalytics-drawer-notice--error' : 'sadanalytics-drawer-notice--success';
		var $notice = $( '<div class="sadanalytics-drawer-notice ' + cls + '"><p></p></div>' );
		$notice.find( 'p' ).text( message );
		$body.prepend( $notice );
		var tid = setTimeout( function () { $notice.remove(); }, 4000 );
		$notice.data( 'notice-timer', tid );
	}

	/**
	 * Shared AJAX write-back for every drawer mutation (confirm-detected,
	 * mark-one-time, referral source). $payload carries the full POST body
	 * except `nonce` (added here); $btn is optional (only the two
	 * subscription actions disable a button while the request is in flight —
	 * the referral <select> has no button to disable, so it passes null).
	 * A refused request shows the server's own message; $failMessage
	 * optionally overrides the text shown when the reply carries none (the
	 * referral handler's "Could not save.").
	 */
	function postWriteBack( payload, $btn, onSuccess, failMessage ) {
		if ( ! window.sadanalyticsSettings ) {
			return;
		}
		var data = $.extend( { nonce: window.sadanalyticsSettings.nonce }, payload );
		$.post( window.sadanalyticsSettings.ajaxUrl, data ).done( function ( resp ) {
			if ( resp && resp.success ) {
				onSuccess( resp.data );
			} else {
				var msg = ( resp && resp.data && resp.data.message ) ? resp.data.message : ( failMessage || t( 'genericError', 'An error occurred.' ) );
				showDrawerNotice( msg, true );
				if ( $btn ) {
					$btn.prop( 'disabled', false );
				}
			}
		} ).fail( function ( jqXHR ) {
			showDrawerNotice( window.sadanalyticsShell.requestMessage( jqXHR, failMessage || t( 'networkRetry', 'Network error. Please try again.' ) ), true );
			if ( $btn ) {
				$btn.prop( 'disabled', false );
			}
		} );
	}

	// Confirm as subscription — flip source to native, hide detection context block.
	$( document ).on( 'click', '.js-sadanalytics-confirm-detected', function () {
		var $btn    = $( this );
		var subId   = parseInt( $btn.data( 'sub-id' ), 10 );
		var $ctx    = $btn.closest( '.sadanalytics-detection-context' );
		var $section = $btn.closest( '.sadanalytics-drawer-section' );

		$btn.prop( 'disabled', true );

		postWriteBack( { action: 'sadanalytics_confirm_detected_subscription', subscription_id: subId }, $btn, function () {
			$ctx.remove();
			$section.find( '.sadanalytics-detected-badge' ).remove();
			showDrawerNotice( t( 'confirmed', 'Subscription confirmed.' ), false );
		} );
	} );

	// Mark as one-time — remove entire subscription section from drawer.
	$( document ).on( 'click', '.js-sadanalytics-mark-one-time', function () {
		var $btn  = $( this );
		var subId = parseInt( $btn.data( 'sub-id' ), 10 );
		var $item = $btn.closest( '.sadanalytics-drawer-sub-item' );

		$btn.prop( 'disabled', true );

		postWriteBack( { action: 'sadanalytics_mark_as_one_time', subscription_id: subId }, $btn, function () {
			$item.remove();
			showDrawerNotice( t( 'markedOneTime', 'Marked as one-time. Re-sync will not recreate this pattern.' ), false );
		} );
	} );

	// -------------------------------------------------------------------------
	// Referral source — assign/clear from the drawer header (manage-tier only;
	// the <select> is only ever rendered by the template when
	// window.sadanalyticsCustomerDrawer.canManage is true).
	// -------------------------------------------------------------------------

	$( document ).on( 'change', '[data-sadanalytics-referral-select]', function () {
		var $sel = $( this );
		postWriteBack(
			{
				action:          'sadanalytics_save_customer_referral',
				customer_id:     parseInt( $sel.attr( 'data-sadanalytics-referral-customer' ), 10 ),
				referral_source: $sel.val() || ''
			},
			null, // no button to re-enable — the <select> stays interactive throughout.
			function () {
				showDrawerNotice( t( 'referralSaved', 'Referral source saved.' ), false );
			},
			t( 'referralFailed', 'Could not save.' )
		);
	} );

	window.SadAnalytics.CustomerDrawer = {
		open: openDrawer
	};

} )( jQuery );
