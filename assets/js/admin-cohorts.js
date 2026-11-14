/**
 * SadAnalytics Cohorts — Chart.js wiring + AJAX-driven heatmap fill.
 *
 * $deps: sadanalytics-admin-shell, sadanalytics-admin-components, sadanalytics-chartjs.
 *
 * Phase 13 M5.
 */
(function ( $ ) {
	'use strict';

	if ( ! window.sadanalyticsCohorts || ! window.sadanalyticsSettings ) { return; }

	// Translatable captions (localized on the sadanalytics-admin-cohorts handle), with
	// English fallbacks so the heatmap still renders if the localize is absent.
	var i18n = ( window.sadanalyticsCohorts && window.sadanalyticsCohorts.i18n ) || {};
	function t( key, fallback ) {
		return ( i18n && i18n[ key ] ) ? i18n[ key ] : fallback;
	}

	// 6-step pink ramp matches admin-cohorts.css .sadanalytics-r-1..sadanalytics-r-6 classes.
	function ramp( pct ) {
		if ( pct < 50 ) { return 'sadanalytics-r-1'; }
		if ( pct < 60 ) { return 'sadanalytics-r-2'; }
		if ( pct < 70 ) { return 'sadanalytics-r-3'; }
		if ( pct < 80 ) { return 'sadanalytics-r-4'; }
		if ( pct < 90 ) { return 'sadanalytics-r-5'; }
		return 'sadanalytics-r-6';
	}

	// Localized month abbreviations (site locale via WP_Locale), with the
	// English fallback matching every other i18n lookup in this file.
	var monthNames = ( i18n && i18n.monthNames && i18n.monthNames.length === 12 )
		? i18n.monthNames
		: [ 'Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec' ];

	function cohortLabel( yyyymm ) {
		// 'YYYY-MM' → 'Mon YYYY'.
		var parts = ( yyyymm || '' ).split( '-' );
		if ( parts.length !== 2 ) { return yyyymm; }
		var idx = parseInt( parts[1], 10 ) - 1;
		return ( monthNames[ idx ] || parts[1] ) + ' ' + parts[0];
	}

	function fmtCell( retention_rate ) {
		if ( null === retention_rate || undefined === retention_rate ) {
			return '<span class="sadanalytics-cohorts-heatmap-cell sadanalytics-is-empty">&mdash;</span>';
		}
		// retention_rate is already a percentage (0-100) from wp_sadanalytics_cohorts —
		// do NOT multiply by 100 (that produced the 10000% display bug).
		var pct = Math.round( retention_rate );
		return '<span class="sadanalytics-cohorts-heatmap-cell ' + ramp( pct ) + '">' + pct + '%</span>';
	}

	function escHtml( s ) {
		return $( '<div>' ).text( String( s == null ? '' : s ) ).html();
	}

	function renderHeatmap( cohorts, caption ) {
		var $body = $( '[data-sadanalytics-heatmap-body]' );
		$body.empty();
		if ( ! cohorts || cohorts.length === 0 ) {
			$( '[data-sadanalytics-heatmap-caption]' ).text( t( 'noCohortData', 'No cohort data yet. Run a sync first.' ) );
			$body.append( '<tr><td colspan="6" class="sadanalytics-empty">' +
				escHtml( t( 'noCohortDataShort', 'No cohort data yet.' ) ) +
				'</td></tr>' );
			return;
		}

		// "Average M3 retention across the last N cohorts: X%." is resolved
		// server-side (the real cohort count is only known there, and only
		// PHP's _n() can pick the correct plural) -- see
		// SadAnalytics_Ajax_Handler::handle_get_cohort_table(). Fall back to the
		// "appears after a month" message when there is no M3 data yet.
		$( '[data-sadanalytics-heatmap-caption]' ).text( caption
			|| t( 'cohortAfterMonth', 'Cohort data appears after at least one full month of sync history.' )
		);

		cohorts.forEach( function ( c ) {
			var row = '<tr>' +
				'<td>' + escHtml( cohortLabel( c.cohort_month ) ) + '</td>' +
				'<td class="sadanalytics-num">' + ( c.started || 0 ) + '</td>' +
				'<td class="sadanalytics-num">' + fmtCell( c.m1 )  + '</td>' +
				'<td class="sadanalytics-num">' + fmtCell( c.m3 )  + '</td>' +
				'<td class="sadanalytics-num">' + fmtCell( c.m6 )  + '</td>' +
				'<td class="sadanalytics-num">' + fmtCell( c.m12 ) + '</td>' +
				'</tr>';
			$body.append( row );
		} );
	}

	function renderCallouts( cohorts ) {
		var $section = $( '[data-sadanalytics-cohorts-callouts]' );
		// Filter to cohorts with M3 data — comparison must be meaningful.
		var withM3 = ( cohorts || [] ).filter( function ( c ) { return null !== c.m3 && undefined !== c.m3; } );
		if ( withM3.length < 2 ) {
			$section.prop( 'hidden', true );
			return;
		}
		var best  = withM3.reduce( function ( a, c ) { return c.m3 > a.m3 ? c : a; } );
		var worst = withM3.reduce( function ( a, c ) { return c.m3 < a.m3 ? c : a; } );
		if ( best === worst ) {
			$section.prop( 'hidden', true );
			return;
		}

		// The "N new member(s) started" plural is resolved server-side per
		// cohort (started_text, from SadAnalytics_Ajax_Handler::handle_get_cohort_table())
		// -- unified into the single "% still active · N started" phrasing for
		// both cards (the source review's best/worst copy used two different
		// sentence shapes for the same pattern).
		// Literal "%" (not sprintf's "%%") -- this is substituted with plain
		// String.replace() below, never PHP sprintf(), so the fallback must
		// match the PHP msgid's literal single "%" exactly (see the matching
		// note on the 'cohortCalloutSummary' msgid in class-sadanalytics-admin-pages.php).
		var calloutSummary = t( 'cohortCalloutSummary', '%1$s% still active at month 3 · %2$s' );

		$( '[data-sadanalytics-callout-best]' ).html(
			'<div class="sadanalytics-attn-card sadanalytics-attn-green">' +
				'<div class="sadanalytics-attn-body">' +
					'<div class="sadanalytics-attn-label">' + escHtml( t( 'mostRetainedLabel', 'Most-retained cohort' ) ) + '</div>' +
					'<div class="sadanalytics-attn-value">' + escHtml( cohortLabel( best.cohort_month ) ) + '</div>' +
					'<div class="sadanalytics-attn-sub">' + escHtml( calloutSummary
						.replace( '%1$s', Math.round( best.m3 ) )
						.replace( '%2$s', best.started_text || '' )
					) + '</div>' +
				'</div>' +
			'</div>'
		);
		$( '[data-sadanalytics-callout-worst]' ).html(
			'<div class="sadanalytics-attn-card sadanalytics-attn-amber">' +
				'<div class="sadanalytics-attn-body">' +
					'<div class="sadanalytics-attn-label">' + escHtml( t( 'leastRetainedLabel', 'Least-retained cohort' ) ) + '</div>' +
					'<div class="sadanalytics-attn-value">' + escHtml( cohortLabel( worst.cohort_month ) ) + '</div>' +
					'<div class="sadanalytics-attn-sub">' + escHtml( calloutSummary
						.replace( '%1$s', Math.round( worst.m3 ) )
						.replace( '%2$s', worst.started_text || '' )
					) + '</div>' +
				'</div>' +
			'</div>'
		);
		$section.prop( 'hidden', false );
	}

	function renderRetentionMini( cohorts ) {
		var canvas = document.getElementById( 'sadanalytics-chart-retention-mini' );
		if ( ! canvas || ! window.Chart ) { return; }
		var withM1 = ( cohorts || [] ).filter( function ( c ) { return null !== c.m1 && undefined !== c.m1; } );
		if ( withM1.length < 2 ) { return; }
		var ordered = withM1.slice().reverse(); // chronological for the chart

		var existing = window.Chart.getChart( canvas );
		if ( existing ) { existing.destroy(); }

		// Derive the axis floor from the data instead of a hard 80 clamp -- a
		// sub-80% cohort used to render as a flat line pinned to the bottom,
		// visually lying about the retention drop. 10% of the (max - min) spread
		// pads below the lowest point; max( 1, ... ) floors that padding so an
		// all-equal (or near-flat) series still gets a visible margin rather than
		// a degenerate min===max axis.
		var values  = ordered.map( function ( c ) { return Math.round( c.m1 ); } );
		var dataMin = Math.min.apply( null, values );
		var pad     = Math.max( 1, Math.round( ( 100 - dataMin ) / 10 ) );
		var yMin    = Math.max( 0, dataMin - pad );

		new window.Chart( canvas.getContext( '2d' ), {
			type: 'line',
			data: {
				labels: ordered.map( function ( c ) { return cohortLabel( c.cohort_month ); } ),
				datasets: [ {
					data: values,
					borderColor: '#E91E63',
					backgroundColor: function ( ctx ) {
						var g = ctx.chart.ctx.createLinearGradient( 0, 0, 0, 80 );
						g.addColorStop( 0, 'rgba(233,30,99,0.16)' );
						g.addColorStop( 1, 'rgba(233,30,99,0)' );
						return g;
					},
					fill: true,
					borderWidth: 2,
					tension: 0.32,
					pointRadius: 0
				} ]
			},
			options: {
				responsive: true, maintainAspectRatio: false,
				plugins: { legend: { display: false }, tooltip: { displayColors: false } },
				scales: {
					y: { display: false, min: yMin, max: 100 },
					x: { display: false }
				}
			}
		} );
	}

	function renderCancellationReasons( payload ) {
		var canvas        = document.getElementById( 'sadanalytics-chart-cancellation-reasons' );
		if ( ! canvas || ! window.Chart ) { return; }
		var reasons       = payload.reasons || [];
		var providerName  = payload.provider_name || t( 'providerFallback', 'Provider' );
		var providerTotal = payload.provider_total || 0;

		// Update source-breakdown panel. A %s format string (rather than JS
		// concatenation) lets a translator place the provider name anywhere
		// in the sentence.
		$( '[data-sadanalytics-provider-label]' ).text(
			t( 'providerCancellationReasonLabel', '%s cancellation reason' ).replace( '%s', providerName )
		);
		$( '[data-sadanalytics-provider-total]' ).text( providerTotal );
		$( '[data-sadanalytics-why-total]' ).text( providerTotal );

		if ( reasons.length === 0 ) {
			canvas.style.display = 'none';
			$( '[data-sadanalytics-why-empty]' ).prop( 'hidden', false );
			return;
		}

		var existing = window.Chart.getChart( canvas );
		if ( existing ) { existing.destroy(); }

		new window.Chart( canvas.getContext( '2d' ), {
			type: 'bar',
			data: {
				labels: reasons.map( function ( r ) { return r.label; } ),
				datasets: [ {
					data: reasons.map( function ( r ) { return r.value; } ),
					backgroundColor: '#E91E63',
					borderRadius: 4,
					barThickness: 18
				} ]
			},
			options: {
				indexAxis: 'y',
				responsive: true, maintainAspectRatio: false,
				plugins: {
					legend: { display: false },
					tooltip: { displayColors: false, callbacks: { label: function ( c ) {
						// count_text is the server-resolved "N cancellation(s)"
						// plural (SadAnalytics_Ajax_Handler::handle_get_cancellation_reasons());
						// c.parsed.x is only a numeric fallback if it is ever absent.
						var reason = reasons[ c.dataIndex ];
						return ( reason && reason.count_text ) ? reason.count_text : c.parsed.x;
					} } }
				},
				scales: {
					x: { grid: { color: 'rgba(0,0,0,0.04)' } },
					y: { grid: { display: false } }
				}
			}
		} );
	}

	$( function () {
		var cohortPromise = $.post( window.sadanalyticsSettings.ajaxUrl, {
			action: 'sadanalytics_get_cohort_table',
			nonce:  window.sadanalyticsSettings.nonce
		} );
		var reasonsPromise = $.post( window.sadanalyticsSettings.ajaxUrl, {
			action: 'sadanalytics_get_cancellation_reasons',
			nonce:  window.sadanalyticsSettings.nonce
		} );

		cohortPromise.done( function ( resp ) {
			if ( ! resp || ! resp.success ) { return; }
			var cohorts = resp.data.cohorts || [];
			renderHeatmap( cohorts, resp.data.caption );
			renderCallouts( cohorts );
			renderRetentionMini( cohorts );
		} );
		reasonsPromise.done( function ( resp ) {
			if ( ! resp || ! resp.success ) { return; }
			renderCancellationReasons( resp.data );
		} );
	} );

} )( jQuery );
