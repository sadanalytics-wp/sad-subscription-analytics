/**
 * SadAnalytics admin shell — front-end runtime for the persistent header.
 *
 * Owns:
 *  - The localized sadanalyticsSettings object, attached to the 'sadanalytics-admin-shell' handle
 *    by SadAnalytics_Admin_Pages::enqueue_assets(), so it prints ahead of this file on
 *    every SadAnalytics screen. Every other SadAnalytics script declares this handle as a
 *    dependency, so none can execute before it.
 *  - Sync pill render + relative date formatting (relocated from
 *    admin-settings.js, Phase 8, with v3 selector adaptation)
 *  - Tab-row active state sync between WP submenu and SadAnalytics header tabs
 *  - Dismissable notice dispatcher → sadanalytics_save_user_pref AJAX
 *
 * Depends on jQuery. admin-shell.js is the dependency root for
 * admin-components.js (M3), admin-dashboard.js (M4), admin-cohorts.js (M5),
 * and admin-settings.js — they all declare 'sadanalytics-admin-shell' in their $deps.
 *
 * Phase 13 M2.
 */
(function ( $ ) {
	'use strict';

	if ( typeof window.sadanalyticsShell !== 'undefined' ) {
		return; // Already loaded — avoid double-init.
	}

	// ── The two vocabularies, which are NOT the same set ─────────────────────────

	// JOB STATUS: the wp_sadanalytics_sync_jobs.status values, localized once from
	// SadAnalytics_Sync_Job's own constants (SadAnalytics_Admin::sync_status_vocabulary). All
	// three of this file, admin-settings.js and admin-onboarding.js used to type
	// the individual spellings out, and two of them additionally grouped a
	// triple by hand; with no JS test runner here, nothing could see any of it
	// drift. Never re-type a member of it.
	//
	// Re-exported on window.sadanalyticsShell below so the other two files read THIS
	// object rather than each bootstrapping their own from sadanalyticsSettings. One
	// bootstrap means one fallback shape, and the empty arrays are part of it:
	// a caller doing .indexOf on a missing list would throw, and the whole file
	// after it would stop running.
	var SYNC = ( window.sadanalyticsSettings && window.sadanalyticsSettings.syncStatus )
		? window.sadanalyticsSettings.syncStatus
		: { IN_PROGRESS: [], TERMINAL: [] };

	// PILL STATE: the presentation vocabulary this file owns. Different set, and
	// deliberately so -- it has a NEVER and a SYNCING (which RUNNING and PENDING
	// both collapse into) and no COMPLETED. Only the class suffix and the
	// data-state attribute are built from it, never a status comparison.
	var PILL = {
		NEVER:      'never',
		SYNCING:    'syncing',
		SUCCESS:    'success',
		FAILED:     'failed',
		CANCELLED:  'cancelled',
		PROCESSING: 'processing'
	};

	// Derived, not re-typed. renderSyncStatus() clears every state class before
	// setting one, and a hand-written list of the six would silently leave a
	// stale class on the pill the day a seventh state is added.
	var PILL_STATES = [ PILL.NEVER, PILL.SYNCING, PILL.SUCCESS, PILL.FAILED, PILL.CANCELLED, PILL.PROCESSING ];
	var STATE_CLASSES = 'sadanalytics-is-' + PILL_STATES.join( ' sadanalytics-is-' );

	/**
	 * Format a UTC MySQL datetime string to compact local-time display.
	 * Returns e.g. "May 7 · 3:42 PM".
	 *
	 * Relocated verbatim from admin-settings.js, Phase 8.
	 *
	 * @param  {string} utcStr  "YYYY-MM-DD HH:MM:SS" in UTC.
	 * @return {string}
	 */
	function formatSyncDate( utcStr ) {
		if ( ! utcStr ) { return ''; }
		var d = new Date( utcStr.replace( ' ', 'T' ) + 'Z' );
		if ( isNaN( d.getTime() ) ) { return ''; }
		// Render in the SITE timezone so the header pill matches the server
		// (date_i18n) footer. wp_timezone_string() can be an IANA name ("UTC",
		// "America/New_York") — usable as Intl timeZone — or an offset like
		// "+05:30", which Intl rejects; fall back to the browser zone then.
		var tz       = ( window.sadanalyticsSettings && window.sadanalyticsSettings.siteTimezone ) ? window.sadanalyticsSettings.siteTimezone : '';
		var dateOpts = { month: 'short', day: 'numeric' };
		var timeOpts = { hour: 'numeric', minute: '2-digit' };
		if ( tz ) {
			try {
				var date = d.toLocaleDateString( undefined, { timeZone: tz, month: 'short', day: 'numeric' } );
				var time = d.toLocaleTimeString( undefined, { timeZone: tz, hour: 'numeric', minute: '2-digit' } );
				return date + ' · ' + time;
			} catch ( e ) {
				/* offset-only zone — fall through to browser-local formatting */
			}
		}
		return d.toLocaleDateString( undefined, dateOpts ) + ' · ' + d.toLocaleTimeString( undefined, timeOpts );
	}

	/**
	 * Re-render the sync pill from a wp_sadanalytics_sync_jobs row.
	 *
	 * Relocated from admin-settings.js Phase 8 with two adaptations for
	 * Phase 13 M2:
	 *   1. Selector changed from $headerSyncStatus to .sadanalytics-sync-pill (v3)
	 *   2. Text selector changed from $headerSyncText to .sadanalytics-sync-pill-text
	 *
	 * Class names are built as 'sadanalytics-is-' + a PILL member and already match v3 per
	 * phase13.html's "Sync pill" decision.
	 *
	 * @param {Object|null} data    wp_sadanalytics_sync_jobs row, or null for never-synced.
	 * @param {string}      [force] Override: a PILL member, bypassing the status map.
	 */
	function renderSyncStatus( data, force ) {
		var $pill = $( '.sadanalytics-sync-pill' );
		var $text = $pill.find( '.sadanalytics-sync-pill-text' );
		if ( ! $pill.length ) { return; }

		var state, text;

		if ( force ) {
			state = force;
		} else if ( ! data ) {
			state = PILL.NEVER;
		} else {
			// Compare a STRING, never a possibly-undefined value. Every SYNC.*
			// member is undefined on a page where the vocabulary failed to
			// localize, and `case undefined:` would then match an undefined
			// data.status and pick a state at random. Normalising to '' first
			// makes that case fall through to the default, so a missing
			// vocabulary degrades to "never synced" instead of lying.
			switch ( 'string' === typeof data.status ? data.status : '' ) {
				case SYNC.COMPLETED:  state = PILL.SUCCESS;    break;
				case SYNC.FAILED:     state = PILL.FAILED;     break;
				case SYNC.CANCELLED:  state = PILL.CANCELLED;  break;
				case SYNC.RUNNING:
				case SYNC.PENDING:    state = PILL.SYNCING;    break;
				case SYNC.PROCESSING: state = PILL.PROCESSING; break;
				default:              state = PILL.NEVER;
			}
		}

		var i18n = ( window.sadanalyticsSettings && window.sadanalyticsSettings.i18n ) ? window.sadanalyticsSettings.i18n : {};

		switch ( state ) {
			case PILL.NEVER:
				text = i18n.neverSynced || 'Never synced';
				break;
			case PILL.SYNCING:
				text = i18n.syncStatusRunning || 'Syncing…';
				break;
			case PILL.SUCCESS:
				var ts = ( data && data.completedAt ) ? formatSyncDate( data.completedAt ) : '';
				text = ( i18n.syncStatusComplete || 'Synced' ) + ( ts ? ' ' + ts : '' );
				break;
			case PILL.FAILED:
				text = i18n.syncStatusFailed || 'Last sync failed';
				break;
			case PILL.CANCELLED:
				text = i18n.syncStatusCancelled || 'Sync cancelled';
				break;
			case PILL.PROCESSING:
				text = i18n.syncStatusProcessing || 'Processing…';
				break;
			default:
				text = i18n.neverSynced || 'Never synced';
		}

		$pill.removeClass( STATE_CLASSES ).addClass( 'sadanalytics-is-' + state );
		$pill.attr( 'data-state', state );
		$text.text( text );
	}

	// ── Background sync polling ────────────────────────────────────────────────
	// Keeps the header pill live on every SadAnalytics page EXCEPT Settings, which runs
	// its own richer poller (progress bar + Sync Now + Cancel) in
	// admin-settings.js. The shell poller stands down there so two pollers never
	// drive the same pill.

	var SETTINGS_PAGE_SLUG = 'sad-subscription-analytics-settings';
	var syncPolling        = false;
	var syncPollTimer      = null;
	var syncSawInProgress  = false;

	/**
	 * Whether the current admin screen is the SadAnalytics Settings page.
	 *
	 * @return {boolean}
	 */
	function isSettingsPage() {
		return window.location.search.indexOf( 'page=' + SETTINGS_PAGE_SLUG ) !== -1;
	}

	/**
	 * Current UTC time as a "YYYY-MM-DD HH:MM:SS" string — the format
	 * renderSyncStatus expects for completedAt.
	 *
	 * @return {string}
	 */
	function nowUtcMysql() {
		return new Date().toISOString().slice( 0, 19 ).replace( 'T', ' ' );
	}

	/**
	 * Poll the latest sync job once and update the header pill. On a terminal
	 * status, stop polling and (on success) surface the refresh notice.
	 */
	function pollSyncOnce() {
		if ( ! window.sadanalyticsSettings ) { return; }
		$.post( window.sadanalyticsSettings.ajaxUrl, {
			action: 'sadanalytics_sync_status',
			nonce:  window.sadanalyticsSettings.nonce
		} ).done( function ( res ) {
			if ( ! res || ! res.success || ! res.data ) { return; }
			// String-normalised for the same reason renderSyncStatus() is.
			switch ( 'string' === typeof res.data.status ? res.data.status : '' ) {
				case SYNC.COMPLETED:
					stopSyncPolling();
					renderSyncStatus( { status: SYNC.COMPLETED, completedAt: nowUtcMysql() } );
					if ( syncSawInProgress ) { showSyncDoneNotice(); }
					break;
				case SYNC.FAILED:
					stopSyncPolling();
					renderSyncStatus( { status: SYNC.FAILED } );
					break;
				case SYNC.CANCELLED:
					stopSyncPolling();
					renderSyncStatus( { status: SYNC.CANCELLED } );
					break;
				case SYNC.RUNNING:
				case SYNC.PENDING:
					syncSawInProgress = true;
					renderSyncStatus( null, PILL.SYNCING );
					break;
				case SYNC.PROCESSING:
					syncSawInProgress = true;
					renderSyncStatus( { status: SYNC.PROCESSING } );
					break;
				default:
					// No active/known job — stop and settle on the last state
					// so the pill never gets stuck on "Syncing…".
					stopSyncPolling();
					renderSyncStatus( window.sadanalyticsSettings.lastSyncData || null );
			}
		} );
	}

	/**
	 * Start polling the latest sync job and keep the header pill live until the
	 * sync reaches a terminal state. Idempotent; a no-op on the Settings page.
	 * Exposed as window.sadanalyticsShell.startSyncPolling so the onboarding modal can
	 * hand off when it closes mid-sync.
	 */
	function startSyncPolling() {
		if ( syncPolling || isSettingsPage() || ! window.sadanalyticsSettings ) { return; }
		syncPolling = true;
		syncSawInProgress = false;
		renderSyncStatus( null, PILL.SYNCING );
		pollSyncOnce(); // immediate, so the pill flips without a 5s wait
		var count = 0;
		var MAX   = 240; // 240 × 5 s = 20 min ceiling
		syncPollTimer = setInterval( function () {
			if ( ++count > MAX ) { stopSyncPolling(); return; }
			pollSyncOnce();
		}, 5000 );
	}

	/**
	 * Stop the shell sync poller.
	 */
	function stopSyncPolling() {
		syncPolling = false;
		if ( syncPollTimer ) {
			clearInterval( syncPollTimer );
			syncPollTimer = null;
		}
	}

	/**
	 * Inject the one-time "sync complete, refresh to see your data" notice at
	 * the top of the page content. Fires once per page life when a background
	 * sync the user was waiting on finishes; never on a normal page load.
	 */
	function showSyncDoneNotice() {
		if ( document.querySelector( '.sadanalytics-sync-done-notice' ) ) { return; }
		var i18n    = ( window.sadanalyticsSettings && window.sadanalyticsSettings.i18n ) ? window.sadanalyticsSettings.i18n : {};
		var $header = $( '.sadanalytics-header' );
		if ( ! $header.length ) { return; }

		var $notice = $( '<div class="sadanalytics-notice sadanalytics-notice-success sadanalytics-sync-done-notice" role="status"></div>' );
		$( '<p></p>' ).text( i18n.syncDoneRefresh || 'Sync complete. Refresh to see your data.' ).appendTo( $notice );
		$( '<button type="button" class="sadanalytics-btn sadanalytics-btn-primary sadanalytics-btn-sm sadanalytics-notice-action sadanalytics-sync-refresh"></button>' )
			.text( i18n.refresh || 'Refresh' ).appendTo( $notice );
		$( '<button type="button" class="sadanalytics-notice-dismiss sadanalytics-sync-done-dismiss"></button>' )
			.attr( 'aria-label', i18n.dismiss || 'Dismiss' ).html( '&times;' ).appendTo( $notice );

		// Prepend into the page content wrapper (the element right after the
		// header) so the notice aligns with content; fall back to after().
		var $wrap = $header.next();
		if ( $wrap.length ) { $wrap.prepend( $notice ); } else { $header.after( $notice ); }
	}

	/**
	 * On load (non-Settings pages), make the header pill reflect reality:
	 * resume polling if a sync is already running, otherwise render the last
	 * terminal sync so the pill shows "Synced …" instead of the placeholder.
	 */
	function initSyncPill() {
		if ( ! window.sadanalyticsSettings || isSettingsPage() ) { return; }
		if ( parseInt( window.sadanalyticsSettings.activeJobId, 10 ) > 0 ) {
			startSyncPolling();
		} else {
			renderSyncStatus( window.sadanalyticsSettings.lastSyncData || null );
		}
	}

	/**
	 * Dismissable notice dispatcher.
	 *
	 * Listens for click on .sadanalytics-notice-dismiss; POSTs to sadanalytics_save_user_pref
	 * with pref_key=dismissed_notices and the notice ID, then fades out.
	 *
	 * Notice partial + the M5-side AJAX handler implementation arrive in
	 * Phase 13 M3 + M5 respectively. This listener is wired now so it picks
	 * up notices the moment they ship.
	 */
	function initNoticeDismiss() {
		$( document ).on( 'click', '.sadanalytics-notice-dismiss', function ( e ) {
			e.preventDefault();
			var $notice  = $( this ).closest( '.sadanalytics-notice' );
			var noticeId = $notice.data( 'notice-id' );
			if ( ! noticeId || ! window.sadanalyticsSettings ) { return; }

			$.post( window.sadanalyticsSettings.ajaxUrl, {
				action:   'sadanalytics_save_user_pref',
				nonce:    window.sadanalyticsSettings.nonce,
				pref_key: 'dismissed_notices',
				value:    noticeId
			} );

			$notice.fadeOut( 200 );
		} );
	}

	/**
	 * The review request: its Dismiss link and the X WordPress adds both store the
	 * dismissal. It is kept once for the whole site, so it does not go through
	 * initNoticeDismiss(), which stores one per user.
	 *
	 * @since 1.3.5
	 */
	function initReviewDismiss() {
		$( document ).on( 'click', '#sadanalytics-dismiss-review, #sadanalytics-review-notice .notice-dismiss', function ( e ) {
			if ( ! window.sadanalyticsSettings ) { return; } // The link then opens its own address.
			e.preventDefault();
			$.post( window.sadanalyticsSettings.ajaxUrl, {
				action: 'sadanalytics_dismiss_review',
				nonce:  window.sadanalyticsSettings.nonce
			} );
			$( '#sadanalytics-review-notice' ).fadeOut( 200 );
		} );
	}

	/**
	 * Trap keyboard focus inside a container element.
	 *
	 * Saves the previously focused element and intercepts Tab / Shift+Tab so
	 * focus cycles only within focusable children of `container`. Call
	 * SadAnalytics.untrapFocus() to release the trap and restore prior focus.
	 *
	 * Used by the onboarding modal (Phase 17) and the customer drawer (Phase 13).
	 *
	 * @param {HTMLElement} container
	 */
	function trapFocus( container ) {
		// Re-entrant: a container that is already trapped must release its existing
		// handler + restore target first. Adding a second keydown listener without
		// releasing the first would leak it (nothing else holds a reference to remove
		// it) and overwrite _sadanalyticsTrapPrev, so untrapFocus() could only ever remove the
		// newest handler and would restore focus to the wrong element.
		untrapFocus( container );

		var FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
		var _prev     = document.activeElement;

		// Collected on every Tab press, never cached: the customer drawer replaces its
		// content after the trap is set.
		function getFocusable() {
			return Array.prototype.slice.call( container.querySelectorAll( FOCUSABLE ) ).filter( function ( el ) {
				return ! el.closest( '[hidden]' );
			} );
		}

		function handler( e ) {
			if ( 9 !== e.which ) { return; }
			var els   = getFocusable();
			if ( ! els.length ) { e.preventDefault(); return; }
			var first = els[0];
			var last  = els[ els.length - 1 ];
			if ( e.shiftKey ) {
				if ( document.activeElement === first ) { e.preventDefault(); last.focus(); }
			} else {
				if ( document.activeElement === last ) { e.preventDefault(); first.focus(); }
			}
		}

		container.addEventListener( 'keydown', handler );
		container._sadanalyticsTrapHandler = handler;
		container._sadanalyticsTrapPrev    = _prev;

		// Focus first focusable element.
		var initial = getFocusable()[0];
		if ( initial ) { initial.focus(); }
	}

	/**
	 * Release a focus trap set by trapFocus() and restore prior focus.
	 *
	 * @param {HTMLElement} container
	 */
	function untrapFocus( container ) {
		if ( container._sadanalyticsTrapHandler ) {
			container.removeEventListener( 'keydown', container._sadanalyticsTrapHandler );
			delete container._sadanalyticsTrapHandler;
		}
		if ( container._sadanalyticsTrapPrev && container._sadanalyticsTrapPrev.focus ) {
			container._sadanalyticsTrapPrev.focus();
			delete container._sadanalyticsTrapPrev;
		}
	}

	// Smoothly animate a records counter UP to a target. MONOTONIC: never lowers the
	// value (a lower or absent target is ignored), so a terminal/idle tick can never
	// snap it back to 0. A newer (higher) target supersedes any in-flight tween on the
	// same element via a per-element generation token, so overlapping calls (the normal
	// case, since the poll gap is shorter than the 800ms tween) never run as two
	// competing rAF loops writing the same node.
	function tweenCount( el, target ) {
		if ( ! el || 'number' !== typeof target || isNaN( target ) ) { return; }
		var from = parseInt( el.getAttribute( 'data-sadanalytics-count' ) || el.textContent.replace( /[^0-9]/g, '' ) || '0', 10 );
		if ( target <= from ) { return; } // never go backwards
		var gen = parseInt( el.getAttribute( 'data-sadanalytics-gen' ) || '0', 10 ) + 1;
		el.setAttribute( 'data-sadanalytics-gen', String( gen ) );
		var start = null, dur = 800;
		function frame( ts ) {
			if ( parseInt( el.getAttribute( 'data-sadanalytics-gen' ) || '0', 10 ) !== gen ) { return; } // superseded by a newer tween
			if ( null === start ) { start = ts; }
			var t = Math.min( 1, ( ts - start ) / dur );
			var val = Math.round( from + ( target - from ) * ( 1 - Math.pow( 1 - t, 3 ) ) ); // easeOutCubic
			el.textContent = String( val );
			el.setAttribute( 'data-sadanalytics-count', String( val ) );
			if ( t < 1 ) { window.requestAnimationFrame( frame ); }
		}
		window.requestAnimationFrame( frame );
	}

	/**
	 * Validate a human-entered amount and return it in MAJOR units.
	 *
	 * ONE shared money parser for every SadAnalytics page (this file loads everywhere).
	 *
	 * ⚠ IT DOES NOT CONVERT TO CENTS, AND MUST NOT BE MADE TO. Whether a
	 * currency has cents at all is a property of the currency -- JPY, KRW and
	 * fourteen others are already in their smallest unit -- and the amount
	 * fields carry a free-text currency. Every caller posts what this returns
	 * and the SERVER converts, with the currency present in the same request
	 * (sadanalytics_amount_to_cents). That is what makes the read and write directions
	 * impossible to change independently: neither of them does arithmetic.
	 *
	 * The FORMAT rule below is still an exact mirror of the server's
	 * sadanalytics_is_valid_amount_format() -- keep the two regexes byte-identical. The
	 * PHP one has unit tests; this one cannot (no JS test runner in this
	 * project), so the cross-reference IS the guarantee. That mirror is
	 * deliberate: the user needs an immediate, client-side format error.
	 *
	 * Returns:
	 *   0     for empty / whitespace-only input (that is how a target is cleared)
	 *   number the major-unit amount for a valid US-format value
	 *   null  for ANYTHING else, including "1,5", "6.000,50", "$10" and "-5"
	 *
	 * ⚠ It returns a NUMBER, and every caller posts the JS stringification of
	 * it, not the user's literal text. Thousands separators are dropped and
	 * trailing zeros collapse ("1,000.00" is posted as "1000"), which is
	 * harmless -- the same cents either way. What is NOT harmless is exponential
	 * notation: String( 1e-7 ) is "1e-7", which the server's mirror of the rule
	 * below rejects. Only reachable below 0.000001 or at/above 1e21, and the
	 * result is a visible error rather than a wrong value.
	 *
	 * A leading currency symbol is REJECTED rather than stripped, deliberately:
	 * stripping would make this rule diverge from the tested PHP rule, and the
	 * error message names the expected format anyway.
	 *
	 * @param {string|number} raw Amount as typed by the user, e.g. "6,000.50".
	 * @return {number|null} Major-unit amount, 0 when empty, null when malformed.
	 */
	function parseAmount( raw ) {
		var s = String( raw === null || raw === undefined ? '' : raw ).trim();
		if ( '' === s ) {
			return 0;
		}
		// MIRROR of sadanalytics_is_valid_amount_format():
		// /^(\d+|\d{1,3}(,\d{3})+)(\.\d+)?$/
		if ( ! /^(\d+|\d{1,3}(,\d{3})+)(\.\d+)?$/.test( s ) ) {
			return null;
		}
		var n = parseFloat( s.replace( /,/g, '' ) );
		if ( isNaN( n ) ) {
			return null;
		}
		return n;
	}

	/**
	 * The server's own message for a refused AJAX request, or the fallback.
	 *
	 * SadAnalytics' AJAX handlers refuse through wp_send_json_error() with an HTTP 4xx
	 * or 5xx status, which routes jQuery to .fail(), and the handler's reason
	 * is in the JSON body. A reply with no message, such as an expired nonce's
	 * bare -1, gets the fallback. No other admin script reads `responseJSON`
	 * itself; tests/test-js-request-message.php pins that.
	 *
	 * @param {Object} jqXHR    The failed request, as .fail() receives it.
	 * @param {string} fallback The text to show when the body has no message.
	 * @return {string}
	 */
	function requestMessage( jqXHR, fallback ) {
		var body = jqXHR && jqXHR.responseJSON;
		return ( body && body.data && body.data.message ) ? body.data.message : fallback;
	}

	/**
	 * Single render path for BOTH progress bars (Settings #sadanalytics-progress-fill and the
	 * onboarding .sadanalytics-onboarding-progress-fill). Each field is applied ONLY when
	 * present, so an idle tick ({active:false} with no totals) leaves the DOM as-is.
	 *
	 * Consumes the { active, overall_progress?, items_processed? } shape returned by
	 * the sadanalytics_sync_advance / sadanalytics_sync_status AJAX endpoints.
	 *
	 * @param {Object} data
	 */
	function onSyncProgress( data ) {
		if ( ! data ) { return; }
		var fills = document.querySelectorAll( '#sadanalytics-progress-fill, .sadanalytics-onboarding-progress-fill' );
		var i;
		for ( i = 0; i < fills.length; i++ ) {
			if ( 'undefined' !== typeof data.overall_progress ) {
				fills[ i ].style.width = ( parseInt( data.overall_progress, 10 ) || 0 ) + '%';
			}
			if ( data.active ) { fills[ i ].classList.add( 'sadanalytics-is-syncing' ); }
			else { fills[ i ].classList.remove( 'sadanalytics-is-syncing' ); }
		}
		if ( 'undefined' !== typeof data.items_processed ) {
			var counts = document.querySelectorAll( '[data-sadanalytics-sync-count]' );
			for ( i = 0; i < counts.length; i++ ) {
				tweenCount( counts[ i ], parseInt( data.items_processed, 10 ) || 0 );
			}
		}
	}

	window.SadAnalytics               = window.SadAnalytics || {};
	window.SadAnalytics.trapFocus     = trapFocus;
	window.SadAnalytics.untrapFocus   = untrapFocus;

	window.sadanalyticsShell = {
		renderSyncStatus: renderSyncStatus,
		startSyncPolling: startSyncPolling,
		nowUtcMysql:      nowUtcMysql,
		onSyncProgress:   onSyncProgress,
		parseAmount:      parseAmount,
		requestMessage:   requestMessage,
		// The ONE bootstrap of the job-status vocabulary. admin-settings.js and
		// admin-onboarding.js read it from here rather than each re-deriving it
		// from sadanalyticsSettings with their own fallback -- three bootstraps was three
		// places for the fallback shape to be wrong in.
		syncStatus:       SYNC
	};

	/**
	 * Publish the sticky shell-header height as the --sadanalytics-report-thead-top CSS
	 * variable so the report tables' sticky thead (admin-reports.css) freezes
	 * its column headers just below the header. The shell
	 * loads on every SadAnalytics page, so this runs everywhere; the header height varies
	 * with the viewport, hence the resize listener.
	 */
	function syncStickyHeaderOffset() {
		var header = document.querySelector( '.sadanalytics-header' );
		if ( ! header ) {
			return;
		}
		var stickyTop = parseInt( window.getComputedStyle( header ).top, 10 );
		if ( isNaN( stickyTop ) ) {
			stickyTop = 0;
		}
		document.documentElement.style.setProperty( '--sadanalytics-report-thead-top', ( stickyTop + header.offsetHeight ) + 'px' );
	}

	/**
	 * Centre a header tab or sub-nav link in its row. On narrow screens the rows
	 * scroll sideways (admin-shell.css); elsewhere this does nothing. It moves the
	 * row only, never the page.
	 *
	 * @since 1.3.5
	 * @param {HTMLElement} link
	 */
	function centerNavLink( link ) {
		var row = link.parentNode;
		row.scrollLeft += link.getBoundingClientRect().left - row.getBoundingClientRect().left - ( row.clientWidth - link.offsetWidth ) / 2;
	}

	$( function () {
		initNoticeDismiss();
		initReviewDismiss();
		initSyncPill();

		// Show the active link of each row, and any link the keyboard reaches. Not a
		// clicked one: it would move away from under the pointer.
		var $navLinks = $( '.sadanalytics-tab, .sadanalytics-subnav-item' );
		$navLinks.filter( '.sadanalytics-is-active' ).each( function () { centerNavLink( this ); } );
		$navLinks.on( 'focus', function () {
			if ( this.matches( ':focus-visible' ) ) { centerNavLink( this ); }
		} );

		syncStickyHeaderOffset();
		var sadanalyticsStickyResizeT;
		$( window ).on( 'resize', function () {
			clearTimeout( sadanalyticsStickyResizeT );
			sadanalyticsStickyResizeT = setTimeout( syncStickyHeaderOffset, 150 );
		} );

		// Refresh / dismiss handlers for the dynamic "sync complete" notice.
		$( document ).on( 'click', '.sadanalytics-sync-refresh', function () {
			window.location.reload();
		} );
		$( document ).on( 'click', '.sadanalytics-sync-done-dismiss', function () {
			$( this ).closest( '.sadanalytics-sync-done-notice' ).remove();
		} );
	} );

} )( jQuery );
