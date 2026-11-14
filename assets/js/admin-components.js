/**
 * SadAnalytics admin components — the customer drawer open/close controller, and the
 * multi-select filter chip.
 *
 * $deps: sadanalytics-admin-shell (provides window.SadAnalytics.trapFocus / untrapFocus).
 */
(function ( $ ) {
	'use strict';

	// ------- Drawer -------

	function openDrawer() {
		var drawer = document.querySelector( '.sadanalytics-drawer' );
		$( drawer ).addClass( 'sadanalytics-is-open' ).attr( 'aria-hidden', 'false' );
		$( '.sadanalytics-drawer-backdrop' ).prop( 'hidden', false );
		if ( window.SadAnalytics && window.SadAnalytics.trapFocus ) {
			window.SadAnalytics.trapFocus( drawer );
		}
	}

	function closeDrawer() {
		var drawer = document.querySelector( '.sadanalytics-drawer' );
		$( drawer ).removeClass( 'sadanalytics-is-open' ).attr( 'aria-hidden', 'true' );
		$( '.sadanalytics-drawer-backdrop' ).prop( 'hidden', true );
		if ( window.SadAnalytics && window.SadAnalytics.untrapFocus ) {
			window.SadAnalytics.untrapFocus( drawer );
		}
	}

	$( document ).on( 'click', '[data-sadanalytics-drawer-close], [data-sadanalytics-drawer-backdrop]', closeDrawer );
	$( document ).on( 'keydown', function ( e ) {
		if ( 27 === e.which && $( '.sadanalytics-drawer.sadanalytics-is-open' ).length ) { closeDrawer(); }
	} );

	// ------- Multi-select filter chip -------
	//
	// Companion to admin/views/shared/filter-multi.php, which paints the FIRST
	// state of this control server-side and carries THE BUTTON-LABEL RULE in
	// one comment. Read it there. The count wording that rule produces
	// ("3 statuses") is pre-rendered per count and handed over in
	// data-count-labels, so nothing here has to know a locale's plural forms;
	// this file re-applies the rule, it does not restate it.
	//
	// The `sadanalytics-report-filter` class and data-filter sit on the HIDDEN INPUT,
	// not on the wrapper, so sadanalytics-report-page.js reads a native .value and hears
	// a real bubbling `change`. That is why sync() dispatches on the input.

	function sadanalyticsFilterMultiOptionText( box ) {
		var label = box.parentNode;
		return label ? ( label.textContent || '' ).trim() : ( box.value || '' );
	}

	// The join threshold and the count wording both come from the markup, so
	// the button-label rule lives in filter-multi.php alone. Only the JOIN is
	// implemented here, because it needs the ticked options themselves.
	function sadanalyticsFilterMultiMaxJoin( root ) {
		var n = parseInt( root.getAttribute( 'data-max-join' ), 10 );
		return isNaN( n ) ? 2 : n;
	}

	function sadanalyticsFilterMultiLabel( root, ticked ) {
		var allLabel = root.getAttribute( 'data-all-label' ) || '';
		var counts   = [];
		var parts    = [];
		var i;

		if ( ! ticked.length ) { return allLabel; }
		if ( ticked.length <= sadanalyticsFilterMultiMaxJoin( root ) ) {
			for ( i = 0; i < ticked.length; i++ ) { parts.push( sadanalyticsFilterMultiOptionText( ticked[ i ] ) ); }
			// Glue from the markup, translated there. A comma and a space is a
			// Latin convention; hard-coding it here would be the one piece of
			// this control's copy no locale could change.
			return parts.join( root.getAttribute( 'data-join' ) || ', ' );
		}
		try {
			counts = JSON.parse( root.getAttribute( 'data-count-labels' ) || '{}' );
		} catch ( e ) {
			counts = {};
		}
		// Falls back to the bare number rather than to the All label: saying
		// "All statuses" over a partial selection is the exact defect this
		// control was built to remove.
		return counts[ ticked.length ] || String( ticked.length );
	}

	function sadanalyticsFilterMultiOpen( root, open ) {
		var menu = root.querySelector( '.sadanalytics-filter-multi-menu' );
		var btn  = root.querySelector( '.sadanalytics-filter-multi-btn' );
		if ( ! menu || ! btn ) { return; }
		// Already in the asked-for state. Returning here is what keeps the
		// document-wide click listener below from writing two attributes on
		// every click anywhere on the page for the life of the page.
		if ( menu.hidden === ! open ) { return; }
		menu.hidden = ! open;
		btn.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
	}

	// Re-derive every dependent piece of state from the boxes. Called after any
	// tick; `fromAll` says the All box itself was the one clicked.
	function sadanalyticsFilterMultiSync( root, fromAll ) {
		var allBox = root.querySelector( '.sadanalytics-filter-multi-all' );
		var boxes  = root.querySelectorAll( '.sadanalytics-filter-multi-box' );
		var input  = root.querySelector( '.sadanalytics-filter-multi-value' );
		var text   = root.querySelector( '.sadanalytics-filter-multi-text' );
		var ticked = [];
		var values = [];
		var next;
		var sep;
		var i;

		if ( ! allBox || ! input || ! text ) { return; }

		// Ticking All clears the rest; ticking a status clears All; ticking
		// nothing at all IS All. The last of those three is why allBox is
		// assigned rather than toggled -- unticking All by hand leaves an empty
		// selection, which means the same thing and must look the same.
		if ( fromAll && allBox.checked ) {
			for ( i = 0; i < boxes.length; i++ ) { boxes[ i ].checked = false; }
		}
		for ( i = 0; i < boxes.length; i++ ) {
			if ( boxes[ i ].checked ) {
				ticked.push( boxes[ i ] );
				values.push( boxes[ i ].value );
			}
		}
		allBox.checked = ! values.length;

		text.textContent = sadanalyticsFilterMultiLabel( root, ticked );

		// The separator is the server's SadAnalytics_Report::STATUS_LIST_SEPARATOR, handed
		// over in the markup rather than retyped, so the string this joins is
		// the string the WHERE builder splits.
		sep  = root.getAttribute( 'data-separator' ) || ',';
		next = values.length ? values.join( sep ) : ( root.getAttribute( 'data-all-value' ) || '' );
		if ( input.value !== next ) {
			input.value = next;
			// On the HIDDEN INPUT, bubbling, so the report toolbar's own
			// delegated `change` listener sees an e.target carrying
			// `sadanalytics-report-filter` and reloads. Guarded on a real change so
			// ticking and unticking the same box does not refetch the table.
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	function sadanalyticsFilterMultiCloseOnOutsideClick( e ) {
		var roots = document.querySelectorAll( '.sadanalytics-filter-multi' );
		for ( var i = 0; i < roots.length; i++ ) {
			if ( ! roots[ i ].contains( e.target ) ) { sadanalyticsFilterMultiOpen( roots[ i ], false ); }
		}
	}

	function sadanalyticsFilterMultiBind( root ) {
		var btn  = root.querySelector( '.sadanalytics-filter-multi-btn' );
		var menu = root.querySelector( '.sadanalytics-filter-multi-menu' );
		if ( ! btn || ! menu || ! root.querySelector( '.sadanalytics-filter-multi-value' ) ) { return; }

		btn.addEventListener( 'click', function () {
			sadanalyticsFilterMultiOpen( root, menu.hidden );
		} );

		root.addEventListener( 'change', function ( e ) {
			var isAll;
			if ( ! e.target || ! e.target.classList ) { return; }
			isAll = e.target.classList.contains( 'sadanalytics-filter-multi-all' );
			// The hidden input's own dispatched change bubbles through here
			// too; it matches neither class, so there is no feedback loop.
			if ( ! isAll && ! e.target.classList.contains( 'sadanalytics-filter-multi-box' ) ) { return; }
			sadanalyticsFilterMultiSync( root, isAll );
		} );

		root.addEventListener( 'keydown', function ( e ) {
			if ( 27 === e.which || 'Escape' === e.key ) {
				sadanalyticsFilterMultiOpen( root, false );
				btn.focus();
			}
		} );

		// Tabbing out of the menu closes it. Without this a keyboard reader
		// leaves an open menu and an aria-expanded="true" button behind them,
		// with focus somewhere else on the page. relatedTarget is where focus
		// is GOING; null (window blur) is not leaving the control.
		root.addEventListener( 'focusout', function ( e ) {
			if ( e.relatedTarget && ! root.contains( e.relatedTarget ) ) {
				sadanalyticsFilterMultiOpen( root, false );
			}
		} );
	}

	function sadanalyticsFilterMultiInit() {
		var roots = document.querySelectorAll( '.sadanalytics-filter-multi' );
		if ( ! roots.length ) { return; }
		for ( var i = 0; i < roots.length; i++ ) { sadanalyticsFilterMultiBind( roots[ i ] ); }
		document.addEventListener( 'click', sadanalyticsFilterMultiCloseOnOutsideClick );
	}

	$( sadanalyticsFilterMultiInit );

	window.sadanalyticsDrawer = { open: openDrawer, close: closeDrawer };

} )( jQuery );
