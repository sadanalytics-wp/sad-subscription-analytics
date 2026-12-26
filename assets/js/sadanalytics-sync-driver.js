/**
 * Self-healing sync driver — visibility-aware chained foreground advance.
 *
 * While the admin tab is VISIBLE and a sync is active, chains
 * `sadanalytics_sync_advance` requests back to back (no throttle) so a foreground sync
 * finishes as fast as the server safely allows. When the tab is HIDDEN (or no
 * sync is known to be active), falls back to the WP heartbeat tick, which
 * drives one advance at a time in the background. The server-side advance
 * lock (`SadAnalytics_Sync_Reconciler::acquire_lock()`) serialises any overlap between
 * the two paths, so both can run without coordinating directly.
 *
 * `window.sadanalyticsSyncDriver.kick()` is the public entry point other modules call
 * right after starting a sync (onboarding, Settings "Sync now"), so the
 * foreground chain starts immediately instead of waiting for the next
 * heartbeat tick or a visibility change.
 *
 * @since 1.2.1
 * @since 1.2.26 Rewritten from a 15s heartbeat-throttled poll into this
 *               chained foreground driver; adds `kick()`.
 */
( function () {
	'use strict';

	var cfg = window.sadanalyticsSyncDriver || {};
	if ( ! window.jQuery ) { return; }
	var $ = window.jQuery;
	var chaining   = false;            // foreground chain running
	var hbInFlight = false;            // heartbeat fallback request in flight
	var lastActive = '1' === String( cfg.active ); // best-known "a sync is running"; localized as "0" or "1", and "0" is truthy
	var gap        = cfg.foregroundGapMs || 500;
	var fails      = 0;                 // consecutive foreground-advance failures
	var MAX_FAILS  = 5;                 // give up the fast chain after this many; heartbeat + cron still advance

	function post() {
		return $.post( cfg.ajaxUrl, { action: cfg.action || 'sadanalytics_sync_advance', nonce: cfg.nonce } );
	}

	// Foreground chained loop: one advance at a time, back-to-back, while visible + active.
	function chainLoop() {
		if ( chaining || document.hidden || ! lastActive ) { return; }
		chaining = true;
		( function step() {
			if ( document.hidden ) { chaining = false; return; }
			post().done( function ( resp ) {
				fails = 0;
				var data = resp && resp.data ? resp.data : null;
				if ( data && window.sadanalyticsShell && window.sadanalyticsShell.onSyncProgress ) {
					window.sadanalyticsShell.onSyncProgress( data );
				}
				lastActive = !! ( data && data.active );
				if ( lastActive ) {
					window.setTimeout( step, gap );
				} else {
					chaining = false; // sync finished
				}
			} ).fail( function () {
				// Transient failure: back off and resume, but give up after a few
				// consecutive hard failures (e.g. an expired nonce -> 403) so the chain
				// does not spin forever; the heartbeat + cron fallback still advances the sync.
				chaining = false;
				if ( ++fails < MAX_FAILS ) {
					window.setTimeout( chainLoop, 2000 );
				}
			} );
		}() );
	}

	// Background fallback: WP heartbeat drives one advance when hidden (or when the
	// foreground chain is not running). One in flight at a time; the server lock
	// serialises any overlap.
	$( document ).on( 'heartbeat-tick.sadanalyticsSync', function ( e, data ) {
		if ( ! data || ! data.sadanalytics_sync || ! data.sadanalytics_sync.active ) { return; }
		lastActive = true;
		if ( ( ! document.hidden && chaining ) || hbInFlight ) { return; } // chain owns it / already posting
		hbInFlight = true;
		post().always( function () { hbInFlight = false; } );
	} );

	document.addEventListener( 'visibilitychange', function () {
		if ( ! document.hidden && lastActive ) { chainLoop(); }
	} );

	window.sadanalyticsSyncDriver = window.sadanalyticsSyncDriver || {};
	window.sadanalyticsSyncDriver.kick = function () { lastActive = true; chainLoop(); };

	$( function () { chainLoop(); } );
}() );
