/**
 * SadAnalytics.ReportPage — shared report list runtime: range + group-by + filters +
 * search + pagination, refreshing summary + rows + pagination via the generic
 * sadanalytics_report_data endpoint. Auto-inits on any [data-sadanalytics-report-root].
 *
 * No hardcoded user-facing strings — all text is server-rendered. Uses
 * sadanalyticsSettings.ajaxUrl + sadanalyticsSettings.nonce.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */
( function ( window, document ) {
	'use strict';

	window.SadAnalytics = window.SadAnalytics || {};

	function debounce( fn, wait ) {
		var t;
		return function () {
			var ctx = this, args = arguments;
			clearTimeout( t );
			t = setTimeout( function () { fn.apply( ctx, args ); }, wait );
		};
	}

	function setOrDelete( params, key, value ) {
		if ( '' === value || null === value || 'undefined' === typeof value ) {
			params.delete( key );
		} else {
			params.set( key, value );
		}
	}

	var ReportPage = {

		/**
		 * Initialise a report page.
		 *
		 * @param {Object} config { root: HTMLElement }
		 */
		init: function ( config ) {
			var root = ( config && config.root ) ? config.root : document.querySelector( '[data-sadanalytics-report-root]' );
			if ( ! root || root.sadanalyticsReportBound ) {
				return;
			}
			root.sadanalyticsReportBound = true;

			var report        = root.getAttribute( 'data-report' );
			var settings      = window.sadanalyticsSettings || {};
			var toolbar       = root.querySelector( '[data-sadanalytics-report-toolbar]' );
			var summaryTarget = root.querySelector( '[data-sadanalytics-report-summary]' );
			var rowsTarget    = root.querySelector( '[data-sadanalytics-report-rows]' );
			var pagerTarget   = root.querySelector( '[data-sadanalytics-report-pagination]' );
			var rangeRoot     = toolbar ? toolbar.querySelector( '[data-sadanalytics-range]' ) : null;
			var groupSel      = toolbar ? toolbar.querySelector( '[data-sadanalytics-groupby]' ) : null;
			var searchEl      = toolbar ? toolbar.querySelector( '[data-sadanalytics-search]' ) : null;
			var exportLink    = toolbar ? toolbar.querySelector( '.sadanalytics-report-export a' ) : null;

			var state      = { range: '', start: '', end: '', group_by: '', q: '', paged: 1, orderby: '', order: '', filters: {} };
			var controller = null;

			// Seed state from the rendered toolbar.
			if ( rangeRoot && window.SadAnalytics.RangePicker ) {
				var r = window.SadAnalytics.RangePicker.read( rangeRoot );
				state.range = r.preset;
				state.start = r.start;
				state.end   = r.end;
			}
			if ( groupSel ) { state.group_by = groupSel.value; }
			if ( searchEl ) { state.q = searchEl.value; }
			state.filters = collectFilters();

			// Seed the active sort (Task 23) from the server-rendered header button,
			// not from the raw URL directly -- the button only carries a non-empty
			// data-sadanalytics-sort-dir on the column the server actually sorted by (already
			// whitelist-validated), so this can never seed an invalid/unsortable
			// column. Session-only: nothing here is read from a stored user pref, and
			// a fresh load with no ?orderby= in the URL renders no active button, so
			// state stays at its '' default.
			if ( rowsTarget ) {
				var activeSort = rowsTarget.querySelector( '.sadanalytics-sort[data-sadanalytics-sort-dir="asc"], .sadanalytics-sort[data-sadanalytics-sort-dir="desc"]' );
				if ( activeSort ) {
					state.orderby = activeSort.getAttribute( 'data-sadanalytics-sort' ) || '';
					state.order   = activeSort.getAttribute( 'data-sadanalytics-sort-dir' ) || '';
				}
			}

			function collectFilters() {
				var out = {};
				if ( ! toolbar ) { return out; }
				var chips = toolbar.querySelectorAll( '.sadanalytics-report-filter' );
				for ( var i = 0; i < chips.length; i++ ) {
					var name = chips[ i ].getAttribute( 'data-filter' );
					if ( name ) { out[ name ] = chips[ i ].value; }
				}
				return out;
			}

			function pushUrl() {
				if ( ! window.history || ! window.history.replaceState ) { return; }
				var params = new URLSearchParams( window.location.search );
				params.set( 'page', report );
				setOrDelete( params, 'range', state.range );
				setOrDelete( params, 'start', state.start );
				setOrDelete( params, 'end', state.end );
				setOrDelete( params, 'group_by', state.group_by );
				setOrDelete( params, 'q', state.q );
				setOrDelete( params, 'paged', state.paged > 1 ? String( state.paged ) : '' );
				setOrDelete( params, 'orderby', state.orderby );
				setOrDelete( params, 'order', state.order );
				Object.keys( state.filters ).forEach( function ( k ) {
					setOrDelete( params, k, state.filters[ k ] );
				} );
				window.history.replaceState( null, '', window.location.pathname + '?' + params.toString() );
			}

			// Keep the Export CSV link in sync with the current controls (range,
			// group-by, search, filters) so a grouped/filtered export matches the
			// on-screen view. The server-defined action/report/_wpnonce params on
			// the link are preserved; only the data-scoping params are refreshed.
			function syncExportLink() {
				if ( ! exportLink ) { return; }
				// Only a link on this site gets the report's search text and filters.
				// The free core's upsell link goes to sadanalytics.com, and a name or
				// an email typed into the search box must never end up in that address.
				// That link carries the upsell marker; a link that leaves the page's
				// own origin is skipped as well, whoever rendered it.
				if ( exportLink.hasAttribute( 'data-sadanalytics-upsell' ) ) { return; }
				var href = exportLink.getAttribute( 'href' );
				if ( ! href ) { return; }
				var url;
				try {
					url = new URL( href, window.location.origin );
				} catch ( e ) {
					return;
				}
				if ( url.origin !== window.location.origin ) { return; }
				var p = url.searchParams;
				setOrDelete( p, 'range', state.range );
				setOrDelete( p, 'start', state.start );
				setOrDelete( p, 'end', state.end );
				setOrDelete( p, 'group_by', state.group_by );
				setOrDelete( p, 'q', state.q );
				Object.keys( state.filters ).forEach( function ( k ) {
					setOrDelete( p, k, state.filters[ k ] );
				} );
				exportLink.setAttribute( 'href', url.toString() );
			}

			function fetchData() {
				state.filters = collectFilters();
				pushUrl();
				syncExportLink();

				if ( controller ) { controller.abort(); }
				controller = ( 'undefined' !== typeof AbortController ) ? new AbortController() : null;

				// reportBody() (hoisted, defined below) supplies action/nonce/report/q/filters;
					// these overrides add the page-load-specific fields.
					var body = reportBody( {
						range: state.range,
						start: state.start,
						end: state.end,
						group_by: state.group_by,
						paged: String( state.paged ),
						orderby: state.orderby,
						order: state.order
					} );

					root.classList.add( 'sadanalytics-is-loading' );
				fetch( settings.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString(),
					signal: controller ? controller.signal : undefined
				} ).then( function ( res ) {
					return res.json();
				} ).then( function ( json ) {
					if ( ! json || ! json.success || ! json.data ) { return; }
					if ( summaryTarget && 'string' === typeof json.data.summary_html ) { summaryTarget.innerHTML = json.data.summary_html; }
					if ( rowsTarget && 'string' === typeof json.data.rows_html ) { rowsTarget.innerHTML = json.data.rows_html; }
					if ( pagerTarget && 'string' === typeof json.data.pagination_html ) { pagerTarget.innerHTML = json.data.pagination_html; }
				} ).catch( function () {
					/* aborted or network error — leave the current view in place */
				} ).then( function () {
					root.classList.remove( 'sadanalytics-is-loading' );
				} );
			}

			function reload( resetPage ) {
				if ( false !== resetPage ) { state.paged = 1; }
				fetchData();
			}

			if ( rangeRoot && window.SadAnalytics.RangePicker ) {
				window.SadAnalytics.RangePicker.init( rangeRoot, function ( res ) {
					state.range = res.preset;
					state.start = res.start;
					state.end   = res.end;
					reload( true );
				} );
			}
			if ( groupSel ) {
				groupSel.addEventListener( 'change', function () {
					state.group_by = groupSel.value;
					// User sort never applies while a group-by dimension is active (the
					// server ignores it too -- SadAnalytics_Report::active_sort() -- but clearing
					// it here keeps the URL/state tidy instead of carrying a dead param).
					if ( state.group_by ) {
						state.orderby = '';
						state.order   = '';
					}
					reload( true );
				} );
			}
			if ( toolbar ) {
				toolbar.addEventListener( 'change', function ( e ) {
					if ( e.target && e.target.classList && e.target.classList.contains( 'sadanalytics-report-filter' ) ) {
						reload( true );
					}
				} );
			}
			if ( searchEl ) {
				searchEl.addEventListener( 'input', debounce( function () { state.q = searchEl.value; reload( true ); }, 350 ) );
			}
			if ( pagerTarget ) {
				pagerTarget.addEventListener( 'click', function ( e ) {
					var a = e.target && e.target.closest ? e.target.closest( 'a' ) : null;
					if ( ! a ) { return; }
					var m = ( a.getAttribute( 'href' ) || '' ).match( /[?&]paged=(\d+)/ );
					if ( m ) {
						e.preventDefault();
						state.paged = parseInt( m[ 1 ], 10 ) || 1;
						fetchData();
					}
				} );
			}

			// Sortable column headers (Task 23). Delegated on rowsTarget so it
			// survives the innerHTML swap on every re-render; only ever present
			// when the server rendered them (no group-by dimension active -- see
			// table-grouped.php). First click on a column uses its server-decided
			// data-sadanalytics-sort-initial direction (dates default to newest-first,
			// everything else to ascending); clicking the SAME column again
			// toggles the direction. Changing the sort always resets to page 1.
			if ( rowsTarget ) {
				rowsTarget.addEventListener( 'click', function ( e ) {
					var btn = e.target && e.target.closest ? e.target.closest( '.sadanalytics-sort' ) : null;
					if ( ! btn ) { return; }
					var key = btn.getAttribute( 'data-sadanalytics-sort' ) || '';
					if ( ! key ) { return; }
					if ( state.orderby === key ) {
						state.order = ( 'desc' === state.order ) ? 'asc' : 'desc';
					} else {
						state.orderby = key;
						state.order   = btn.getAttribute( 'data-sadanalytics-sort-initial' ) || 'asc';
					}
					reload( true );
				} );
			}

			// Collapsible date-grouped accordion. Delegated so it survives rows
			// re-render. Expanding lazy-fetches the group's flat rows via the same
			// sadanalytics_report_data endpoint (group_by='' + the group's date bounds).
			var reportCfg = window.sadanalyticsReport || {};
			var i18n      = reportCfg.i18n || {};
			var pageSize  = reportCfg.pageSize || 25;

			// Shared body builder (also the base fetchData uses conceptually): the
			// common action/nonce/report/q/filters fields, plus caller overrides.
			function reportBody( overrides ) {
				var b = new URLSearchParams();
				b.set( 'action', 'sadanalytics_report_data' );
				b.set( 'nonce', settings.nonce || '' );
				b.set( 'report', report );
				b.set( 'q', state.q );
				Object.keys( state.filters ).forEach( function ( k ) { b.set( k, state.filters[ k ] ); } );
				Object.keys( overrides ).forEach( function ( k ) { b.set( k, overrides[ k ] ); } );
				return b;
			}

			function failPanel( summaryRow, panelBody, done ) {
					// Clear the load flag so collapsing + re-opening retries the fetch; keep the
					// panel open with a message. done() lets the Expand-all pump keep draining.
					summaryRow.removeAttribute( 'data-loaded' );
					panelBody.innerHTML = '';
					if ( i18n.loadFailed ) {
						var m = document.createElement( 'div' );
						m.className = 'sadanalytics-group-viewall';
						m.textContent = i18n.loadFailed;
						panelBody.appendChild( m );
					}
					done();
				}

				function fetchGroupRows( summaryRow, panelBody, done ) {
				var body = reportBody( {
					range: 'custom',
					start: summaryRow.getAttribute( 'data-grp-start' ) || '',
					end: summaryRow.getAttribute( 'data-grp-end' ) || '',
					group_by: '',
					paged: '1',
					rows_only: '1'
				} );
				fetch( settings.ajaxUrl, {
					method: 'POST', credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString()
				} ).then( function ( res ) { return res.json(); } ).then( function ( json ) {
					if ( ! json || ! json.success || ! json.data ) { failPanel( summaryRow, panelBody, done ); return; }
					panelBody.innerHTML = ( 'string' === typeof json.data.rows_html ) ? json.data.rows_html : '';
					var total = json.data.total || 0;
					if ( total > pageSize && i18n.viewAll ) {
						var vp = new URLSearchParams();
							vp.set( 'page', report );
							vp.set( 'range', 'custom' );
							vp.set( 'start', summaryRow.getAttribute( 'data-grp-start' ) || '' );
							vp.set( 'end', summaryRow.getAttribute( 'data-grp-end' ) || '' );
							if ( state.q ) { vp.set( 'q', state.q ); }
							Object.keys( state.filters ).forEach( function ( k ) { if ( state.filters[ k ] ) { vp.set( k, state.filters[ k ] ); } } );
							var a = document.createElement( 'a' );
							a.className = 'sadanalytics-group-viewall';
							a.href = 'admin.php?' + vp.toString();
						a.textContent = i18n.viewAll.replace( '%s', String( total ) );
						panelBody.appendChild( a );
					}
					done();
				} ).catch( function () { failPanel( summaryRow, panelBody, done ); } );
			}

			function toggleGroup( summaryRow, forceOpen, done ) {
				done = done || function () {};
				var panel = summaryRow.nextElementSibling;
				if ( ! panel || ! panel.classList.contains( 'sadanalytics-group-panel' ) ) { done(); return; }
				var body = panel.querySelector( '[data-sadanalytics-group-body]' );
				var isOpen = 'true' === summaryRow.getAttribute( 'aria-expanded' );
				var open = ( 'undefined' === typeof forceOpen ) ? ! isOpen : forceOpen;
				if ( open === isOpen ) { done(); return; }
				summaryRow.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				if ( ! open ) { panel.hidden = true; done(); return; }
				panel.hidden = false;
				if ( 'true' === summaryRow.getAttribute( 'data-loaded' ) ) { done(); return; }
				summaryRow.setAttribute( 'data-loaded', 'true' );
				body.innerHTML = '';
				summaryRow.classList.add( 'sadanalytics-is-loading' );
				fetchGroupRows( summaryRow, body, function () { summaryRow.classList.remove( 'sadanalytics-is-loading' ); done(); } );
			}

			// Throttled fan-out for "Expand all" (browsers cap ~6 concurrent, but the
			// server still gets a burst on shared hosting — keep it to a few at a time).
			function expandAllThrottled( rows ) {
				var idx = 0, active = 0, MAX = 3;
				function pump() {
					while ( active < MAX && idx < rows.length ) {
						var row = rows[ idx++ ];
						active++;
						toggleGroup( row, true, function () { active--; pump(); } );
					}
				}
				pump();
			}

			if ( rowsTarget ) {
				rowsTarget.addEventListener( 'click', function ( e ) {
					var row = e.target && e.target.closest ? e.target.closest( '.sadanalytics-group-summary' ) : null;
					if ( row && ! row.classList.contains( 'sadanalytics-is-static' ) ) { toggleGroup( row ); return; }
					var allBtn = e.target && e.target.closest ? e.target.closest( '[data-sadanalytics-expand-all]' ) : null;
					if ( allBtn ) {
						var expand = 'true' !== allBtn.getAttribute( 'aria-expanded' );
						allBtn.setAttribute( 'aria-expanded', expand ? 'true' : 'false' );
						if ( i18n.collapseAll && i18n.expandAll ) { allBtn.textContent = expand ? i18n.collapseAll : i18n.expandAll; }
						var rows = [];
						var found = rowsTarget.querySelectorAll( '.sadanalytics-group-summary:not(.sadanalytics-is-static)' );
						for ( var i = 0; i < found.length; i++ ) { rows.push( found[ i ] ); }
						if ( expand ) { expandAllThrottled( rows ); }
						else { for ( var j = 0; j < rows.length; j++ ) { toggleGroup( rows[ j ], false ); } }
					}
				} );
				rowsTarget.addEventListener( 'keydown', function ( e ) {
					if ( 'Enter' !== e.key && ' ' !== e.key ) { return; }
					var row = e.target && e.target.closest ? e.target.closest( '.sadanalytics-group-summary' ) : null;
					if ( row && ! row.classList.contains( 'sadanalytics-is-static' ) ) { e.preventDefault(); toggleGroup( row ); }
				} );
			}
		}
	};

	window.SadAnalytics.ReportPage = ReportPage;

	// The sticky-thead offset (--sadanalytics-report-thead-top) is published globally by
	// admin-shell.js (it loads on every SadAnalytics page), so reports + the Manual
	// Payments list share one source for it.

	function autoInit() {
		var roots = document.querySelectorAll( '[data-sadanalytics-report-root]' );
		for ( var i = 0; i < roots.length; i++ ) {
			ReportPage.init( { root: roots[ i ] } );
		}
	}

	if ( 'loading' !== document.readyState ) {
		autoInit();
	} else {
		document.addEventListener( 'DOMContentLoaded', autoInit );
	}

} )( window, document );
