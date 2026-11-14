/**
 * SadAnalytics Dashboard (Stage 1.5.1 three-tier redesign).
 *
 * Wires the shared period control (drives the flow + churn bands) and the
 * Upcoming forward control (drives the upcoming band), swapping each band's
 * server-rendered fragment via the sadanalytics_get_flow / sadanalytics_get_churn / sadanalytics_get_upcoming
 * endpoints. Renders the MRR trend line from the localized aggregate history.
 *
 * The stock band (hero + retention strip) never refetches its LIVE figures.
 * A separate "Compare to" control (1.2.24+) drives only the per-metric delta
 * captions + sparklines via sadanalytics_get_hero_compare, swapping each
 * [data-sadanalytics-delta] fragment + redrawing each [data-sadanalytics-spark] sparkline. No
 * hardcoded user-facing strings — all band copy is server-rendered.
 *
 * $deps: sadanalytics-admin-shell (sadanalyticsSettings), sadanalytics-range-picker (SadAnalytics.RangePicker), sadanalytics-chartjs.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */
( function ( window, document ) {
	'use strict';

	var settings = window.sadanalyticsSettings || {};
	var dash     = window.sadanalyticsDashboard || {};

	// Live sparkline Chart.js instances, keyed by SadAnalytics_Comparable_History::KEY_*,
	// so a redraw destroys the prior instance first (Chart.js throws "Canvas is
	// already in use" if a new Chart is created on a canvas that already has one).
	var sparkCharts = {};

	// Accessible categorical palette shared by every "breakdown pie" (MRR by
	// billing period, Where customers come from, ...). Ordered so the
	// largest slices (legend is MRR-desc) get the most distinct hues. Light/dark
	// safe (mid-saturation, adequate contrast on both surfaces).
	var PERIOD_COLORS = [
		'#4C6EF5', '#E8590C', '#0CA678', '#AE3EC9',
		'#F59F00', '#1098AD', '#E64980', '#7048E8',
		'#66A80F', '#495057'
	];

	// Reserved muted colour for a slice whose color_index is the sentinel -1
	// ("Other" -- not a palette lookup; see SadAnalytics_Metrics_Calculator::
	// rank_and_merge_sources()). PERIOD_COLORS[ -1 % 10 ] does NOT resolve to
	// a palette entry, so -1 must be handled before any periodColor() call.
	var MUTED_SLICE_COLOR = '#ADB5BD';

	/**
	 * Longest tooltip title line, in characters, for the 150px breakdown-pie
	 * canvas: 150px minus 12px of tooltip padding at the bold 12px title font
	 * (about 6.5px per Latin glyph) is roughly 21. It is a proxy for width,
	 * not a measurement -- 20 wide glyphs or CJK text can still exceed the
	 * canvas -- and it presumes the tooltip is anchored at the canvas CENTRE
	 * (see the sadanalyticsCenter positioner below); anchored at a side slice, only
	 * half the canvas is usable.
	 */
	var TOOLTIP_LINE_CHARS = 20;

	// Chart.js positions a tooltip on the hovered slice and, when the box does
	// not fit, centres it on that slice rather than shifting it inward -- so a
	// slice at 3 or 9 o'clock gets half the canvas and a wrapped title is still
	// cut. Anchoring every breakdown-pie tooltip at the canvas centre gives the
	// wrap the full 150px. Registered once, at load; the pies opt in by name.
	if ( window.Chart && window.Chart.Tooltip && window.Chart.Tooltip.positioners && ! window.Chart.Tooltip.positioners.sadanalyticsCenter ) {
		window.Chart.Tooltip.positioners.sadanalyticsCenter = function () {
			var area = this.chart.chartArea;
			return { x: ( area.left + area.right ) / 2, y: ( area.top + area.bottom ) / 2 };
		};
	}

	// The whole circle when a pie has nothing to chart. Deliberately LIGHTER
	// than MUTED_SLICE_COLOR: that one is a real slice ("Other") carrying a
	// real value, and the two must not look alike -- a reader who cannot tell
	// "everything else" from "nothing yet" has been told the wrong thing.
	var NO_DATA_SLICE_COLOR = '#E9ECEF';

	// Per-instance breakdown-pie Chart.js handles, keyed by breakdownPieKey()
	// (the wrapper's data-sadanalytics-breakdown-pie identity plus a unique suffix,
	// e.g. "billing#1", "sources#2"). Replaces the old module-level
	// `periodPie`, which only ever supported one pie: two or more now render
	// at once (billing period + referral source) and must not share state or
	// redraw one another.
	var breakdownPieCharts = {};

	// Monotonic suffix that makes every breakdownPieCharts key unique even when
	// two wrappers carry the same (or no) data-sadanalytics-breakdown-pie value. Keying
	// on the raw attribute alone let two such wrappers share one slot, so the
	// second instance's draw() destroyed the first instance's Chart.
	var breakdownPieSeq = 0;

	// Latest request number per band action, and for the hero compare, so a
	// reply that lands after a newer request was sent is dropped (1.3.0).
	var bandSeq    = {};
	var compareSeq = 0;

	/**
	 * Stable, collision-proof breakdownPieCharts key for one wrapper.
	 *
	 * The key is cached on the element itself, so re-initialising the SAME
	 * wrapper reuses its slot, while any two DISTINCT wrappers always get
	 * distinct slots.
	 *
	 * ⚠ SINCE TASK 60 A RE-INIT REUSES AND MUTATES THE EXISTING CHART RATHER
	 * THAN DESTROYING IT -- and that is only safe while the canvas element is the
	 * SAME one. Re-initialising a wrapper whose inner HTML has been replaced would
	 * mutate the chart bound to the DETACHED canvas and leave the new one blank.
	 * Not reachable today (initBreakdownPies() runs once, and swapBand() replaces
	 * only the flow, churn and upcoming wrappers -- the pies live in
	 * splits-band.php, outside all three), but the previous destroy+recreate cycle
	 * rebuilt correctly in that case and this does not.
	 *
	 * @param {HTMLElement} wrap One `[data-sadanalytics-breakdown-pie-wrap]` element.
	 * @return {string} Unique key.
	 *
	 * @since 1.2.32
	 */
	function breakdownPieKey( wrap ) {
		if ( ! wrap.sadanalyticsBreakdownPieKey ) {
			breakdownPieSeq++;
			wrap.sadanalyticsBreakdownPieKey = ( wrap.getAttribute( 'data-sadanalytics-breakdown-pie' ) || 'pie' ) + '#' + breakdownPieSeq;
		}
		return wrap.sadanalyticsBreakdownPieKey;
	}

	/**
	 * POST a band's range to its endpoint and swap the target wrapper's HTML.
	 *
	 * @param {string}      action    AJAX action name.
	 * @param {Object}      range     { preset, start, end }.
	 * @param {HTMLElement} target    Wrapper whose innerHTML is replaced.
	 * @param {Object}      [compare] Optional flow-band "Compare to" window
	 *                                { basis, start, end } -- sadanalytics_get_flow /
	 *                                sadanalytics_get_churn only (1.2.24+); omitted for
	 *                                sadanalytics_get_upcoming, which has no comparison.
	 * @param {Function}    [onData]  Optional; called with the response data
	 *                                after a successful swap.
	 *
	 * Only the latest request per band is applied: changing Period or Compare to
	 * twice quickly can make the first reply land last, and it would put an old
	 * band, and old dates beside the dropdowns, on screen (1.3.0).
	 */
	function swapBand( action, range, target, compare, onData ) {
		if ( ! action || ! target ) {
			return;
		}
		var seq = bandSeq[ action ] = ( bandSeq[ action ] || 0 ) + 1;
		var body = new URLSearchParams();
		body.set( 'action', action );
		body.set( 'nonce', settings.nonce || '' );
		body.set( 'range', range.preset || '' );
		body.set( 'start', range.start || '' );
		body.set( 'end', range.end || '' );
		if ( compare ) {
			body.set( 'compare', compare.basis || '' );
			body.set( 'compare_start', compare.start || '' );
			body.set( 'compare_end', compare.end || '' );
		}

		target.classList.add( 'sadanalytics-is-loading' );
		fetch( settings.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( j ) {
			if ( seq !== bandSeq[ action ] ) {
				return;
			}
			if ( j && j.success && j.data && 'string' === typeof j.data.html ) {
				target.innerHTML = j.data.html;
				if ( onData ) {
					onData( j.data );
				}
			}
		} ).catch( function () {
			/* leave current view in place on error */
		} ).then( function () {
			if ( seq === bandSeq[ action ] ) {
				target.classList.remove( 'sadanalytics-is-loading' );
			}
		} );
	}

	/**
	 * Re-fetch the flow + churn bands for a period + "Compare to" window,
	 * swapping each wrapper's server-rendered fragment. Single funnel for both
	 * the shared-period control's change handler and the flow-compare control's
	 * change handler, so a change to either control always carries the OTHER
	 * control's current state along with it.
	 *
	 * @param {Object} range   { preset, start, end } (shared period control).
	 * @param {Object} compare { basis, start, end } (flow-compare control).
	 */
	function refetchFlowBands( range, compare ) {
		if ( ! dash.actions ) {
			return;
		}
		var flowWrap  = document.querySelector( '[data-sadanalytics-flow-wrap]' );
		var churnWrap = document.querySelector( '[data-sadanalytics-churn-wrap]' );
		swapBand( dash.actions.flow, range, flowWrap, compare, showPeriodDates );
		swapBand( dash.actions.churn, range, churnWrap, compare );
	}

	/**
	 * Write a server-rendered label into an element, when both exist.
	 *
	 * @param {string} selector Target element.
	 * @param {*}      text     Label from an AJAX response.
	 */
	function setLabel( selector, text ) {
		var el = document.querySelector( selector );
		if ( el && 'string' === typeof text ) {
			el.textContent = text;
		}
	}

	/**
	 * The shared toolbar shows each dropdown's dates once (1.3.0); the flow
	 * band's response carries both labels, already translated and formatted.
	 *
	 * @param {Object} data sadanalytics_get_flow response data.
	 */
	function showPeriodDates( data ) {
		setLabel( '[data-sadanalytics-period-dates]', data.period_label );
		setLabel( '[data-sadanalytics-compare-dates]', data.compare_label );
	}

	/**
	 * The shared period control's current { preset, start, end }, read fresh
	 * from the DOM (not trusted from a stale closure variable).
	 *
	 * @return {Object} { preset, start, end }.
	 */
	function currentSharedPeriod() {
		var root = document.querySelector( '[data-sadanalytics-shared-period] [data-sadanalytics-range]' );
		return ( root && window.SadAnalytics && window.SadAnalytics.RangePicker )
			? window.SadAnalytics.RangePicker.read( root )
			: { preset: '', start: '', end: '' };
	}

	/**
	 * The flow band's "Compare to" picker root [data-sadanalytics-range] element, if present.
	 *
	 * @return {?Element}
	 */
	function flowCompareRoot() {
		return document.querySelector( '[data-sadanalytics-flow-compare] [data-sadanalytics-range]' );
	}

	/**
	 * Convert a <input type="month"> value ('YYYY-MM') to a full calendar-month
	 * { start, end } Y-m-d pair. The flow band's sadanalytics_get_flow/sadanalytics_get_churn
	 * compare_start/compare_end contract expects explicit dates -- unlike the
	 * hero's sadanalytics_get_hero_compare endpoint, which resolves a raw 'month' param
	 * server-side via SadAnalytics_Report_Range::baseline_month().
	 *
	 * @param {string} value 'YYYY-MM', or '' when unset.
	 * @return {?Object} { start: 'YYYY-MM-01', end: 'YYYY-MM-DD' }, or null when invalid.
	 */
	function monthToDateRange( value ) {
		if ( ! value || ! /^\d{4}-\d{2}$/.test( value ) ) {
			return null;
		}
		var parts   = value.split( '-' );
		var year    = parseInt( parts[ 0 ], 10 );
		var month   = parseInt( parts[ 1 ], 10 );
		// Day 0 of the (0-based) target month rolls back to the last day of the
		// previous (0-based) month -- i.e. the last day of the 1-based `month`
		// parsed from `value`. Standard JS idiom for "days in month".
		var lastDay = new Date( Date.UTC( year, month, 0 ) ).getUTCDate();
		var pad     = function ( n ) { return ( n < 10 ? '0' : '' ) + n; };
		return { start: value + '-01', end: value + '-' + pad( lastDay ) };
	}

	// English month abbreviations for formatCompareMonthLabel() below -- a fixed
	// array rather than Date-based/toLocaleDateString formatting, matching
	// monthToDateRange()'s manual year/month parsing above (both avoid handing a
	// bare 'YYYY-MM' string to the Date constructor, whose parsing is locale/
	// timezone-sensitive).
	var MONTH_ABBR = [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ];

	/**
	 * Format a <input type="month"> value ('YYYY-MM') into a friendly "Mon YYYY"
	 * toggle-button label (e.g. '2025-01' -> 'Jan 2025').
	 *
	 * @since 1.2.24
	 * @param {string} value 'YYYY-MM', or '' when unset.
	 * @return {?string} 'Mon YYYY', or null when value is empty/invalid.
	 */
	function formatCompareMonthLabel( value ) {
		if ( ! value || ! /^\d{4}-\d{2}$/.test( value ) ) {
			return null;
		}
		var parts = value.split( '-' );
		var month = parseInt( parts[ 1 ], 10 );
		if ( month < 1 || month > 12 ) {
			return null;
		}
		return MONTH_ABBR[ month - 1 ] + ' ' + parseInt( parts[ 0 ], 10 );
	}

	/**
	 * Set a range-picker root's toggle-button label text directly. Needed only by
	 * the compare pickers' custom-month change handlers (onCompareMonthChange /
	 * onFlowCompareMonthChange below): SadAnalytics.RangePicker's own preset-row and
	 * Apply-button handlers already relabel the button on their own change paths
	 * (sadanalytics-range-picker.js), but the compare month input's 'change' event is
	 * wired independently of those (see initComparePicker() below), so it never
	 * did -- leaving the button stuck on "Pick a month" / "Custom dates" after a
	 * month was chosen.
	 *
	 * @since 1.2.24
	 * @param {?Element} root [data-sadanalytics-range] root element, if present.
	 * @param {?string}  text New label text; a falsy value leaves the label unchanged.
	 */
	function setRangeLabel( root, text ) {
		var label = ( root && text ) ? root.querySelector( '.sadanalytics-dr-btn-label' ) : null;
		if ( label ) {
			label.textContent = text;
		}
	}

	/**
	 * The flow band's current "Compare to" basis + resolved bounds, read fresh
	 * from the picker's DOM state. Shared by the shared-period change handler
	 * (so a Period change keeps whatever basis is currently selected) and the
	 * compare control's own change handlers.
	 *
	 * @return {Object} { basis, start, end }. basis defaults to 'previous';
	 *                  start/end are '' unless basis is 'compare-custom' with a
	 *                  chosen month.
	 */
	function currentFlowCompare() {
		var root = flowCompareRoot();
		if ( ! root || ! window.SadAnalytics || ! window.SadAnalytics.RangePicker ) {
			return { basis: 'previous', start: '', end: '' };
		}
		var read  = window.SadAnalytics.RangePicker.read( root );
		var basis = read.preset || 'previous';
		if ( 'compare-custom' === basis ) {
			var monthEl = root.querySelector( '.sadanalytics-compare-month' );
			var range   = monthEl ? monthToDateRange( monthEl.value ) : null;
			if ( range ) {
				return { basis: basis, start: range.start, end: range.end };
			}
		}
		return { basis: basis, start: '', end: '' };
	}

	/**
	 * Fires when the shared period control (Tier 2: flow/churn bands) changes.
	 *
	 * @param {Object} res { preset, start, end } from SadAnalytics.RangePicker.
	 */
	function onSharedPeriodChanged( res ) {
		refetchFlowBands( res, currentFlowCompare() );
	}

	/**
	 * Fires when the flow band's "Compare to" picker's preset row is clicked
	 * (SadAnalytics.RangePicker onChange). Re-reads the picker's DOM state via
	 * currentFlowCompare() rather than trusting `res` directly -- by the time
	 * this fires, RangePicker has already run markActive(), so the clicked row
	 * is the one currentFlowCompare() will see as active. This correctly
	 * resumes a previously-chosen custom month if the user clicks back onto
	 * "Custom dates" without touching the month input again.
	 */
	function onFlowCompareChange() {
		refetchFlowBands( currentSharedPeriod(), currentFlowCompare() );
	}

	/**
	 * Fires when the flow band's "Compare to" picker's custom month
	 * <input type="month"> value changes -- the escape hatch for the
	 * CMP_CUSTOM ("Custom dates" in this picker's period label set -- the
	 * hero's month label set calls the same basis "Pick a month") basis,
	 * mirroring the hero compare control's onCompareMonthChange(). The
	 * custom-month section is always visible
	 * regardless of which preset row is marked active (SadAnalytics.RangePicker's
	 * Apply-button flow only reads .sadanalytics-range-start/.sadanalytics-range-end, absent in
	 * compare mode), so a user can pick a month without ever clicking the
	 * "Custom dates" row first. This handler forces basis 'compare-custom'
	 * directly rather than going through currentFlowCompare()'s active-row
	 * read, which would otherwise silently resolve to whatever preset was
	 * PREVIOUSLY active (a real bug caught in manual verification: setting
	 * the month while "Same month last year" was still the active row kept
	 * refetching year-ago instead of the chosen month).
	 */
	function onFlowCompareMonthChange() {
		var root  = flowCompareRoot();
		var value = root ? ( root.querySelector( '.sadanalytics-compare-month' ) || {} ).value : '';
		var range = monthToDateRange( value );
		if ( ! range ) {
			return;
		}
		setRangeLabel( root, formatCompareMonthLabel( value ) );
		refetchFlowBands( currentSharedPeriod(), { basis: 'compare-custom', start: range.start, end: range.end } );
	}

	function initSharedPeriod() {
		var root = document.querySelector( '[data-sadanalytics-shared-period] [data-sadanalytics-range]' );
		if ( ! root || ! window.SadAnalytics || ! window.SadAnalytics.RangePicker ) {
			return;
		}
		window.SadAnalytics.RangePicker.init( root, onSharedPeriodChanged );
	}

	/**
	 * Wire a SadAnalytics.RangePicker "Compare to" control: init the picker with its
	 * preset-row change handler, then attach the custom-month <input> change
	 * handler if the picker has one. Shared by the hero and flow-band compare
	 * controls -- both wire the identical root/RangePicker/month-input pattern,
	 * differing only in which root element and handlers they use.
	 *
	 * @param {?Element} root          The picker's [data-sadanalytics-range] root, if present.
	 * @param {Function} onChange      SadAnalytics.RangePicker onChange callback (preset row click).
	 * @param {Function} onMonthChange Change handler for the '.sadanalytics-compare-month' input.
	 */
	function initComparePicker( root, onChange, onMonthChange ) {
		if ( ! root || ! window.SadAnalytics || ! window.SadAnalytics.RangePicker ) {
			return;
		}
		window.SadAnalytics.RangePicker.init( root, onChange );
		var monthEl = root.querySelector( '.sadanalytics-compare-month' );
		if ( monthEl ) {
			monthEl.addEventListener( 'change', onMonthChange );
		}
	}

	function initFlowCompareControl() {
		initComparePicker( flowCompareRoot(), onFlowCompareChange, onFlowCompareMonthChange );
	}

	function initUpcomingPeriod() {
		var root = document.querySelector( '[data-sadanalytics-upcoming-period] [data-sadanalytics-range]' );
		if ( ! root || ! window.SadAnalytics || ! window.SadAnalytics.RangePicker ) {
			return;
		}
		var upWrap = document.querySelector( '[data-sadanalytics-upcoming-wrap]' );
		window.SadAnalytics.RangePicker.init( root, function ( res ) {
			if ( dash.actions ) {
				swapBand( dash.actions.upcoming, res, upWrap );
			}
		} );
	}

	function initMrrTrend() {
		var canvas = document.querySelector( '[data-sadanalytics-mrr-trend]' );
		if ( ! canvas ) {
			return;
		}
		var history = ( dash.mrrHistory && dash.mrrHistory.length ) ? dash.mrrHistory : [];
		var empty   = document.querySelector( '[data-sadanalytics-mrr-trend-empty]' );
		var box     = canvas.closest( '.sadanalytics-mrr-trend-chart' );

		// A single point is not a trend — show the empty hint instead of a flat dot.
		if ( history.length < 2 || 'undefined' === typeof window.Chart ) {
			if ( box ) { box.style.display = 'none'; } else { canvas.style.display = 'none'; }
			if ( empty ) {
				empty.hidden = false;
			}
			return;
		}

		new window.Chart( canvas.getContext( '2d' ), {
			type: 'line',
			data: {
				labels: history.map( function ( p ) { return p.label; } ),
				datasets: [ {
					label: ( dash.i18n && dash.i18n.mrrLabel ) ? dash.i18n.mrrLabel : 'MRR',
					// Already in MAJOR units -- SadAnalytics_Page_Data::mrr_chart_series()
					// scaled them with the site's currency. This file does no
					// arithmetic on money, because whether a currency has cents
					// at all is a property of the currency.
					data: history.map( function ( p ) { return p.value; } ),
					// ⚠ HAND-COPIED TWINS OF --sadanalytics-primary (admin-tokens.css).
					// Chart.js takes colour strings, not custom properties, so
					// these three cannot be written as var() and NO var() census
					// can see them -- a token move has to find them by this
					// comment. The rgba is the same colour in decimal
					// (E9/1E/63 = 233/30/99). SPARK_FALLBACK below is a fourth
					// copy and carries the same note.
					borderColor: '#E91E63',
					backgroundColor: 'rgba(233,30,99,0.08)',
					fill: true,
					tension: 0.25,
					pointRadius: 3,
					pointBackgroundColor: '#E91E63'
				} ]
			},
			options: {
				responsive: true,
				maintainAspectRatio: false,
				plugins: { legend: { display: false } },
				scales: { y: { beginAtZero: true } }
			}
		} );
	}

	// Sparkline color = the computed color of the delta caption sharing its key,
	// so the line always agrees with the caption's good/bad semantics (which
	// sadanalytics_render_delta() already inverts for down-is-good metrics like At-Risk).
	// Flat and no-comparison states inherit the muted caption grey.
	// Matches the --sadanalytics-primary token (admin-tokens.css); only used when the
	// paired delta caption element is missing entirely.
	var SPARK_FALLBACK = '#E91E63';
	function sparkColor( key ) {
		var el = document.querySelector( '[data-sadanalytics-delta="' + key + '"]' );
		if ( ! el ) {
			return SPARK_FALLBACK;
		}
		if ( el.classList.contains( 'sadanalytics-delta-none' ) ) {
			// Hidden placeholder: computed color is meaningless; use the flat grey.
			var probe = document.querySelector( '.sadanalytics-metric-sub' ) || el;
			return window.getComputedStyle( probe ).color || SPARK_FALLBACK;
		}
		return window.getComputedStyle( el ).color || SPARK_FALLBACK;
	}

	/**
	 * Draw (or redraw) the hero's per-metric sparklines from a comparable-periods
	 * series map: { <key>: { "Y-m-01": <int>, ... }, ... }. Minimal Chart.js line
	 * -- no axes, no legend, no points, no tooltip -- colored via sparkColor() to
	 * match the sibling delta caption's up/down/flat state. A canvas whose key
	 * has no series (or fewer than 2 points) is skipped and any previously-drawn
	 * chart on it is torn down, so switching to a basis with thinner history
	 * clears the stale line instead of leaving it stuck.
	 *
	 * @param {Object} series Keyed by SadAnalytics_Comparable_History::KEY_*.
	 */
	function drawSparklines( series ) {
		series = series || {};
		var canvases = document.querySelectorAll( '[data-sadanalytics-spark]' );
		for ( var i = 0; i < canvases.length; i++ ) {
			var canvas = canvases[ i ];
			var key    = canvas.getAttribute( 'data-sadanalytics-spark' );

			if ( sparkCharts[ key ] ) {
				sparkCharts[ key ].destroy();
				delete sparkCharts[ key ];
			}

			var points = series[ key ];
			if ( ! points || 'object' !== typeof points || 'undefined' === typeof window.Chart ) {
				continue;
			}
			var months = Object.keys( points ).sort();
			if ( months.length < 2 ) {
				continue;
			}
			var values = [];
			for ( var m = 0; m < months.length; m++ ) {
				values.push( points[ months[ m ] ] );
			}

			var lineColor = sparkColor( key );

			sparkCharts[ key ] = new window.Chart( canvas.getContext( '2d' ), {
				type: 'line',
				data: {
					labels: months,
					datasets: [ {
						data: values,
						borderColor: lineColor,
						backgroundColor: 'rgba(0,0,0,0)',
						borderWidth: 1.5,
						fill: false,
						tension: 0.3,
						pointRadius: 0,
						pointHoverRadius: 0
					} ]
				},
				options: {
					responsive: true,
					maintainAspectRatio: false,
					animation: false,
					plugins: { legend: { display: false }, tooltip: { enabled: false } },
					scales: {
						x: { display: false },
						y: { display: false }
					}
				}
			} );
		}
	}

	/**
	 * Apply a { <key>: html } deltas map: replace each [data-sadanalytics-delta="<key>"]
	 * element's outer markup with the server-rendered fragment.
	 *
	 * @param {Object} deltas Keyed by SadAnalytics_Comparable_History::KEY_*, HTML string values.
	 */
	function applyCompareDeltas( deltas ) {
		if ( ! deltas ) {
			return;
		}
		var keys = Object.keys( deltas );
		for ( var i = 0; i < keys.length; i++ ) {
			var key = keys[ i ];
			var el  = document.querySelector( '[data-sadanalytics-delta="' + key + '"]' );
			if ( el ) {
				el.outerHTML = deltas[ key ];
			}
		}
	}

	/**
	 * POST the chosen comparable-periods basis to sadanalytics_get_hero_compare and, on
	 * success, swap the deltas, redraw the sparklines and show the comparison
	 * month beside the dropdown. The live hero figures are never touched --
	 * only the comparison fragment is refetched.
	 *
	 * @param {string} basis SadAnalytics_Report_Range::CMP_* basis slug.
	 * @param {string} month Chosen custom month ('YYYY-MM'), '' otherwise.
	 */
	function fetchCompare( basis, month ) {
		if ( ! dash.compareAction || ! settings.ajaxUrl ) {
			return;
		}
		var body = new URLSearchParams();
		body.set( 'action', dash.compareAction );
		body.set( 'nonce', settings.nonce || '' );
		body.set( 'basis', basis || '' );
		body.set( 'month', month || '' );
		var seq = ++compareSeq;

		fetch( settings.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( j ) {
			// Only the latest request is applied, as in swapBand().
			if ( seq !== compareSeq || ! j || ! j.success || ! j.data ) {
				return;
			}
			// Order is load-bearing: swap the delta fragments FIRST so drawSparklines()'s
			// sparkColor() lookups read the fresh up/down/flat state, not the stale one.
			applyCompareDeltas( j.data.deltas );
			drawSparklines( j.data.series );
			setLabel( '[data-sadanalytics-hero-compare-dates]', j.data.month_label );
		} ).catch( function () {
			/* leave the current deltas/sparklines in place on error */
		} );
	}

	/**
	 * The compare picker's root [data-sadanalytics-range] element, if the hero's "Compare
	 * to" control is present on the page. Single source for the one selector
	 * both compareMonthValue() and initCompareControl() need to locate it.
	 *
	 * @return {?Element}
	 */
	function compareRoot() {
		return document.querySelector( '[data-sadanalytics-compare-period] [data-sadanalytics-range]' );
	}

	/**
	 * Current value of the compare picker's custom-month input, if present.
	 *
	 * @return {string} 'YYYY-MM', or '' when absent/empty.
	 */
	function compareMonthValue() {
		var root    = compareRoot();
		var monthEl = root ? root.querySelector( '.sadanalytics-compare-month' ) : null;
		return monthEl ? monthEl.value : '';
	}

	/**
	 * SadAnalytics.RangePicker onChange callback for the compare picker: a preset row
	 * click (previous / year-ago / compare-custom) fires this with the chosen
	 * preset. The custom month itself, if any, is read fresh from the DOM
	 * rather than trusted from the picker's own state (the compare picker has
	 * no .sadanalytics-range-start/.sadanalytics-range-end pair for RangePicker's state() to read).
	 *
	 * @param {Object} res { preset, start, end } from SadAnalytics.RangePicker.
	 */
	function onCompareChange( res ) {
		var basis = ( res && res.preset ) ? res.preset : 'previous';
		fetchCompare( basis, compareMonthValue() );
	}

	/**
	 * Fires when the compare picker's custom month <input type="month"> value
	 * changes -- the escape hatch for the CMP_CUSTOM ("Pick a month") basis,
	 * since SadAnalytics.RangePicker's shared Apply-button flow only reads
	 * .sadanalytics-range-start/.sadanalytics-range-end (absent in compare mode).
	 */
	function onCompareMonthChange() {
		var month = compareMonthValue();
		if ( ! month ) {
			return;
		}
		setRangeLabel( compareRoot(), formatCompareMonthLabel( month ) );
		fetchCompare( 'compare-custom', month );
	}

	function initCompareControl() {
		initComparePicker( compareRoot(), onCompareChange, onCompareMonthChange );
	}

	/**
	 * Palette colour for a breakdown-pie slice / legend swatch, cycling if
	 * there are more categories than palette entries.
	 *
	 * @param {number} i Zero-based palette index.
	 * @return {string} Hex colour.
	 */
	function periodColor( i ) {
		return PERIOD_COLORS[ i % PERIOD_COLORS.length ];
	}

	/**
	 * Resolve a slice's colour from its server-assigned color_index when
	 * present, falling back to its positional index when absent (the billing
	 * pie has no color_index; the referral-source pie always does). The
	 * sentinel -1 ("Other") is handled here, before any periodColor() lookup,
	 * because PERIOD_COLORS[ -1 % 10 ] does not resolve to a palette entry.
	 *
	 * @param {number|undefined|null} colorIndex      Server-assigned colour
	 *                                                 index, or undefined/null
	 *                                                 when the row carries none.
	 * @param {number}                positionalIndex Fallback zero-based index.
	 * @return {string} Hex colour.
	 */
	function breakdownSliceColor( colorIndex, positionalIndex ) {
		var idx = ( 'number' === typeof colorIndex && ! isNaN( colorIndex ) ) ? colorIndex : positionalIndex;
		if ( -1 === idx ) {
			return MUTED_SLICE_COLOR;
		}
		return periodColor( idx );
	}

	/**
	 * Break a slice name into title lines of at most TOOLTIP_LINE_CHARS. The
	 * tooltip is drawn on the pie canvas, and the canvas element clips it, so
	 * a long single-line name was cut ("Existing advertiser (from" on PDW).
	 * Breaks at whitespace where it can and hard-splits a single word longer
	 * than a line, by code point so a surrogate pair is never halved.
	 *
	 * @param {string} label The slice name.
	 * @return {Array} Lines; empty for an empty label, which Chart.js then
	 *                 renders as no title, the same as its default.
	 */
	function wrapTooltipLabel( label ) {
		var max   = TOOLTIP_LINE_CHARS;
		var text  = String( label || '' ).trim();
		var lines = [];
		if ( ! text ) {
			return lines;
		}
		var words = text.split( /\s+/ );
		var line  = '';
		for ( var i = 0; i < words.length; i++ ) {
			var chars = Array.from( words[ i ] );
			while ( chars.length > max ) {
				if ( line ) { lines.push( line ); line = ''; }
				lines.push( chars.slice( 0, max ).join( '' ) );
				chars = chars.slice( max );
			}
			var word = chars.join( '' );
			if ( ! line ) {
				line = word;
			} else if ( Array.from( line + ' ' + word ).length <= max ) {
				line += ' ' + word;
			} else {
				lines.push( line );
				line = word;
			}
		}
		if ( line ) { lines.push( line ); }
		return lines;
	}

	/**
	 * Slice border width for a pie: 1px white between slices, but 0 when there
	 * is only ONE.
	 *
	 * ⚠ FOUND IN THE BROWSER, by sampling canvas pixels -- no test in this
	 * project can see it, and a first probe down the exact centre column MISSED
	 * it because the line lands one pixel to the left. On a multi-slice pie the
	 * border separates neighbours and is the point. On a single-slice pie there
	 * is no neighbour, so the same border falls where that slice's start meets
	 * its own end and draws a white hairline from the centre to the rim -- a
	 * crack across an otherwise solid disc.
	 *
	 * Newly reachable for the billing pie, whose minimum dropped from 2 to 1
	 * @since 1.2.34; the sources pie could always render a single slice, so
	 * this had been drawing a hairline there for as long as one customer was
	 * tagged.
	 *
	 * @param {Array} values This draw's slice values.
	 * @return {number} 1 when slices can touch each other, 0 when they cannot.
	 */
	function sliceBorderWidth( values ) {
		return ( values && values.length > 1 ) ? 1 : 0;
	}

	/**
	 * Draw the "nothing to chart" circle: one grey wedge filling the canvas.
	 *
	 * Inert on purpose. `events: []` removes hover and tooltips outright, so
	 * there is nothing to point at and nothing that could report a value --
	 * a tooltip reading "100%" over an empty pie would be a lie with a number
	 * in it. Animation is off for the same reason: nothing is arriving.
	 *
	 * Stored in breakdownPieCharts under the key a real chart would use, so a
	 * future redraw path can find and mutate this instance instead of building
	 * a second one. ⚠ That is ALL the assignment does. An earlier version of
	 * this docblock said it made Chart.js's "canvas is already in use" guard
	 * apply -- it does not: that guard keys on the canvas element and applies
	 * regardless of our registry, and in the bundled Chart.js it THROWS
	 * rather than replacing. Nothing reads this slot on the no-data path today;
	 * what actually prevents a second construction is that initBreakdownPies()
	 * runs once on ready (see breakdownPieKey()).
	 *
	 * @param {HTMLCanvasElement} canvas This pie's canvas.
	 * @param {string}            pieKey This instance's breakdownPieCharts key.
	 */
	function drawNoDataCircle( canvas, pieKey ) {
		breakdownPieCharts[ pieKey ] = new window.Chart( canvas.getContext( '2d' ), {
			type: 'pie',
			data: {
				labels: [ '' ],
				datasets: [ {
					data: [ 1 ],
					backgroundColor: [ NO_DATA_SLICE_COLOR ],
					// 0 for the same reason as sliceBorderWidth(): one slice,
					// no neighbour, so a border would only draw a hairline
					// across the disc.
					borderWidth: 0
				} ]
			},
			options: {
				responsive: true,
				maintainAspectRatio: false,
				animation: false,
				events: [],
				plugins: {
					legend: { display: false },
					tooltip: { enabled: false }
				}
			}
		} );
	}

	/**
	 * Draw one "breakdown pie" (MRR by billing period, Where customers come
	 * from, ...) and wire its own MRR/Count toggle, entirely scoped to `wrap`.
	 *
	 * Every lookup below is `wrap.querySelector( ... )` -- that scoping is
	 * the whole point: two or more of these can be on the page at once
	 * (breakdown-pie.php, tasks 4/5) and must not drive each other's redraw.
	 * Chart state that used to live in the module-level `periodPie` now
	 * lives in `breakdownPieCharts`, keyed by breakdownPieKey( wrap ) so each
	 * instance destroys only its own prior Chart even if two wrappers were to
	 * share (or omit) their `data-sadanalytics-breakdown-pie` value.
	 *
	 * Reads its dataset from `window.sadanalyticsDashboard[ dataKey ]`, where dataKey
	 * is the wrapper's `data-sadanalytics-breakdown-data` attribute (values:
	 * "billingPeriods", "referralSources"), shape
	 * `{ mrr:[{label,value,fmt,color_index?}], count:[...] }` -- the same
	 * pattern the old single-pie `initBillingPie()` used against
	 * `dash.billingPeriods` (set on `window.sadanalyticsDashboard` by
	 * dashboard-page.php through wp_add_inline_script()). Guarded on Chart.js being present
	 * and on the wrapper's `data-sadanalytics-breakdown-no-data` flag: when PHP has
	 * marked the pie empty this draws one grey circle (drawNoDataCircle) and
	 * returns, rather than drawing nothing.
	 *
	 * ⚠ That flag is READ, never re-derived. Until 1.2.34 this function
	 * applied breakdown-pie.php's slice-count threshold a second time, from
	 * `data-sadanalytics-breakdown-min-slices` -- two copies of one predicate, and the
	 * same shape of duplication that had already drifted once in the band's
	 * layout gate. PHP decides, because PHP also renders the disabled toggle
	 * and the empty legends that must agree with the decision.
	 *
	 * The legend is server-rendered (breakdown-pie.php); this only colours
	 * swatches and toggles which of the two pre-rendered legend lists
	 * (`data-sadanalytics-legend="mrr"` / `"count"`) is visible. JS never builds
	 * legend DOM.
	 *
	 * @param {HTMLElement} wrap One `[data-sadanalytics-breakdown-pie-wrap]` element.
	 *
	 * @since 1.2.32
	 */
	function initBreakdownPie( wrap ) {
		if ( ! wrap || ! window.Chart ) {
			return;
		}
		var pieKey  = breakdownPieKey( wrap );
		var dataKey = wrap.getAttribute( 'data-sadanalytics-breakdown-data' ) || '';
		var canvas  = wrap.querySelector( '.sadanalytics-breakdown-canvas' );
		if ( ! canvas ) {
			return;
		}

		// "Has this pie anything to chart?" is decided ONCE, in PHP, and read
		// here as a flag. It used to be decided twice -- breakdown-pie.php
		// applied its own threshold and this function re-applied the same one
		// from data-sadanalytics-breakdown-min-slices -- which is a duplicated predicate
		// of exactly the kind that has already drifted once in this feature
		// (the band's layout gate, fix round 2). PHP owns the decision because
		// PHP is what renders the disabled toggle and the empty legends that
		// have to agree with it.
		//
		// This check sits ABOVE everything the chart path needs, so a no-data
		// pie does no dataset lookup and no toggle resolution. The first draft
		// left that work above the return, where it ran and was then discarded.
		if ( '1' === wrap.getAttribute( 'data-sadanalytics-breakdown-no-data' ) ) {
			drawNoDataCircle( canvas, pieKey );
			return;
		}

		var bp       = dataKey ? ( dash[ dataKey ] || {} ) : {};
		var modeBtns = wrap.querySelectorAll( '[data-sadanalytics-breakdown-mode]' );

		// Start from whichever toggle button the server marked active
		// (aria-pressed="true") rather than assuming "mrr" -- a future pie may
		// default to Count. This no longer feeds a draw gate: the gate it used
		// to feed compared the DEFAULT unit's ranking against a minimum, and
		// that decision now arrives from PHP as data-sadanalytics-breakdown-no-data.
		// `mode` is still needed for the first draw and for the toggle.
		var mode = 'mrr';
		for ( var mb = 0; mb < modeBtns.length; mb++ ) {
			if ( 'true' === modeBtns[ mb ].getAttribute( 'aria-pressed' ) ) {
				mode = modeBtns[ mb ].getAttribute( 'data-sadanalytics-breakdown-mode' ) || mode;
				break;
			}
		}

		var legends = {
			mrr:   wrap.querySelector( '[data-sadanalytics-legend="mrr"]' ),
			count: wrap.querySelector( '[data-sadanalytics-legend="count"]' )
		};

		// Per-unit empty note (task 4, breakdown-pie.php): rendered next to the
		// canvas when that unit's own ranking totals to zero. Scoped to `wrap`
		// like every other lookup in this function -- a document-wide query
		// here would let one pie's toggle flip the OTHER pie's note, which is
		// exactly the cross-instance regression this whole refactor exists to
		// prevent (see the file docblock above).
		var emptyNotes = {
			mrr:   wrap.querySelector( '[data-sadanalytics-breakdown-empty-note="mrr"]' ),
			count: wrap.querySelector( '[data-sadanalytics-breakdown-empty-note="count"]' )
		};

		// Colour every swatch in both legend lists up front (positions and
		// color_index don't change on toggle, only which list is visible).
		function colourLegend( unit ) {
			var legend = legends[ unit ];
			if ( ! legend ) {
				return;
			}
			var swatches = legend.querySelectorAll( '.sadanalytics-breakdown-swatch[data-idx]' );
			for ( var s = 0; s < swatches.length; s++ ) {
				var swatch     = swatches[ s ];
				var positional = parseInt( swatch.getAttribute( 'data-idx' ), 10 );
				var colorAttr  = swatch.getAttribute( 'data-color-index' );
				var colorIndex = ( null === colorAttr || '' === colorAttr ) ? undefined : parseInt( colorAttr, 10 );
				swatch.style.backgroundColor = breakdownSliceColor( colorIndex, positional );
			}
		}
		colourLegend( 'mrr' );
		colourLegend( 'count' );

		function dataFor( m ) {
			var rows = ( 'count' === m ) ? ( bp.count || [] ) : ( bp.mrr || [] );
			return {
				labels: rows.map( function ( r ) { return r.label; } ),
				values: rows.map( function ( r ) { return r.value; } ),
				fmts:   rows.map( function ( r ) { return r.fmt; } ),
				colors: rows.map( function ( r, i ) { return breakdownSliceColor( r.color_index, i ); } )
			};
		}

		// The data the tooltip formatter reads. Declared in THIS scope, not inside
		// draw(), and REASSIGNED on every draw.
		//
		// ⚠⚠ THIS IS THE WHOLE REASON THE OBVIOUS FIX IS WRONG. The tooltip
		// callback below closes over this variable. Until task 60 draw() destroyed
		// the Chart and built a new one, so the callback was rebuilt too and always
		// closed over fresh data. Mutating chart.data and calling update() does NOT
		// rebuild the callback -- so a callback closing over a draw()-LOCAL `d`
		// would keep formatting with the PREVIOUS mode's fmts, and toggling
		// MRR -> Count would label count slices with money strings. Wrong numbers
		// on screen, no error anywhere, and no JS test runner in this project to
		// catch it. Hoisting the variable is what makes update() safe.
		var current = dataFor( mode );

		function draw() {
			current = dataFor( mode );

			var chart = breakdownPieCharts[ pieKey ];
			if ( chart ) {
				// Mutate + update instead of destroy + recreate: the entry
				// animation no longer replays on every toggle.
				chart.data.labels                      = current.labels;
				chart.data.datasets[ 0 ].data          = current.values;
				chart.data.datasets[ 0 ].backgroundColor = current.colors;
				chart.data.datasets[ 0 ].borderWidth   = sliceBorderWidth( current.values );
				chart.update();
				return;
			}

			breakdownPieCharts[ pieKey ] = new window.Chart( canvas.getContext( '2d' ), {
				type: 'pie',
				data: {
					labels: current.labels,
					datasets: [ {
						data: current.values,
						backgroundColor: current.colors,
						borderColor: '#ffffff',
						borderWidth: sliceBorderWidth( current.values )
					} ]
				},
				options: {
					responsive: true,
					maintainAspectRatio: false,
					plugins: {
						legend: { display: false },
						tooltip: {
							position: 'sadanalyticsCenter',
							callbacks: {
								// Chart.js already puts the slice name on the title line
								// by default; the body line used to REPEAT it, so both
								// were cut at the canvas edge (pdw.34). The title is now
								// wrapped into lines the canvas can hold (Chart.js renders
								// a string[] title as one line each) and the body carries
								// only the value and the share.
								title: function ( items ) {
									return items.length ? wrapTooltipLabel( items[ 0 ].label ) : '';
								},
								label: function ( ctx ) {
									var total = ctx.dataset.data.reduce( function ( a, b ) { return a + b; }, 0 );
									var pct   = total > 0 ? Math.round( ctx.parsed * 100 / total ) : 0;
									// Reads `current`, not a captured local -- see the note above.
									return ' ' + current.fmts[ ctx.dataIndex ] + ' (' + pct + '%)';
								}
							}
						}
					}
				}
			} );
		}

		function syncLegendVisibility() {
			if ( legends.mrr ) {
				legends.mrr.hidden = ( 'mrr' !== mode );
			}
			if ( legends.count ) {
				legends.count.hidden = ( 'count' !== mode );
			}
			// Known task-3 gap, closed here (task 5): the empty note was only
			// ever correct on first paint because nothing toggled it on click.
			// Mirrors the legend visibility above exactly, unit for unit.
			if ( emptyNotes.mrr ) {
				emptyNotes.mrr.hidden = ( 'mrr' !== mode );
			}
			if ( emptyNotes.count ) {
				emptyNotes.count.hidden = ( 'count' !== mode );
			}
		}

		for ( var b = 0; b < modeBtns.length; b++ ) {
			modeBtns[ b ].addEventListener( 'click', function () {
				mode = this.getAttribute( 'data-sadanalytics-breakdown-mode' );
				for ( var j = 0; j < modeBtns.length; j++ ) {
					var on = ( modeBtns[ j ] === this );
					modeBtns[ j ].classList.toggle( 'sadanalytics-is-active', on );
					modeBtns[ j ].setAttribute( 'aria-pressed', on ? 'true' : 'false' );
				}
				draw();
				syncLegendVisibility();
			} );
		}

		syncLegendVisibility();
		draw();
	}

	/**
	 * Wire every breakdown pie on the page (billing periods, referral
	 * sources, ...). Each `[data-sadanalytics-breakdown-pie-wrap]` is initialised
	 * independently through initBreakdownPie() so any number of pies can
	 * coexist without one instance's toggle redrawing another's chart.
	 *
	 * @since 1.2.32
	 */
	function initBreakdownPies() {
		var wraps = document.querySelectorAll( '[data-sadanalytics-breakdown-pie-wrap]' );
		for ( var w = 0; w < wraps.length; w++ ) {
			initBreakdownPie( wraps[ w ] );
		}
	}

	/**
	 * Target-MRR modal (Task 19): the hero's "Set a target" link / gap caption
	 * (data-sadanalytics-target-open, hero.php) opens dashboard/target-modal.php, whose
	 * one text input is saved through Task 17's shared sadanalytics_save_target_mrr
	 * endpoint (no onboarding flag -- that path is the wizard step, Task 18)
	 * then the page reloads on success so the hero re-renders server-side --
	 * same convention as the Manual page's postReload() (admin-manual.js),
	 * avoiding a client-side duplicate of sadanalytics_render_target_gap()'s formatting.
	 */
	var targetModalTrigger = null;

	function targetModalEl() {
		return document.getElementById( 'sadanalytics-target-modal' );
	}

	function targetModalOnEscape( e ) {
		if ( 'Escape' === e.key || 27 === e.keyCode ) {
			closeTargetModal();
		}
	}

	function openTargetModal( trigger ) {
		var modal = targetModalEl();
		if ( ! modal ) {
			return;
		}
		targetModalTrigger = trigger || null;
		var errorEl = modal.querySelector( '[data-sadanalytics-target-error]' );
		if ( errorEl ) {
			errorEl.hidden = true;
			errorEl.textContent = '';
		}
		modal.removeAttribute( 'hidden' );
		if ( window.SadAnalytics && window.SadAnalytics.trapFocus ) {
			window.SadAnalytics.trapFocus( modal );
		}
		document.addEventListener( 'keydown', targetModalOnEscape );
		var input = modal.querySelector( '#sadanalytics-target-modal-input' );
		if ( input ) {
			input.focus();
		}
	}

	function closeTargetModal() {
		var modal = targetModalEl();
		if ( ! modal || modal.hasAttribute( 'hidden' ) ) {
			return;
		}
		modal.setAttribute( 'hidden', '' );
		if ( window.SadAnalytics && window.SadAnalytics.untrapFocus ) {
			window.SadAnalytics.untrapFocus( modal );
		}
		document.removeEventListener( 'keydown', targetModalOnEscape );
		if ( targetModalTrigger ) {
			targetModalTrigger.focus();
			targetModalTrigger = null;
		}
	}

	function showTargetModalError( message ) {
		var modal = targetModalEl();
		var errorEl = modal ? modal.querySelector( '[data-sadanalytics-target-error]' ) : null;
		if ( errorEl ) {
			errorEl.textContent = message;
			errorEl.hidden = false;
		}
	}

	function saveTargetMrr() {
		var modal = targetModalEl();
		if ( ! modal || ! dash.targetAction || ! settings.ajaxUrl ) {
			return;
		}
		var input     = modal.querySelector( '#sadanalytics-target-modal-input' );
		var saveBtn   = modal.querySelector( '[data-sadanalytics-target-save]' );
		var errorText = ( dash.i18n && dash.i18n.targetSaveError ) ? dash.i18n.targetSaveError : 'Could not save your target. Please try again.';

		// Shared parser (Task 17) -- returns 0 for blank input (which is exactly
		// how a target is cleared) and null for anything malformed. No local
		// copy of this logic. A missing shell must not masquerade as a valid
		// clear-to-zero, so it is treated as malformed (null), not 0.
		//
		// The value posted is in MAJOR units. The server converts with the site's
		// majority currency; nothing in this file knows what a cent is.
		var target = window.sadanalyticsShell ? window.sadanalyticsShell.parseAmount( input ? input.value : '' ) : null;
		if ( null === target ) {
			showTargetModalError( settings.i18n.invalidAmount );
			return;
		}

		var body = new URLSearchParams();
		body.set( 'action', dash.targetAction );
		body.set( 'nonce', settings.nonce || '' );
		body.set( 'target_mrr', String( target ) );

		if ( saveBtn ) {
			saveBtn.disabled = true;
		}

		fetch( settings.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( j ) {
			if ( j && j.success ) {
				// Reload so the hero re-renders server-side (matches the Manual
				// page's postReload convention) -- no client-side gap-formatting
				// duplicate of sadanalytics_render_target_gap().
				window.location.reload();
				return;
			}
			if ( saveBtn ) {
				saveBtn.disabled = false;
			}
			showTargetModalError( ( j && j.data && j.data.message ) ? j.data.message : errorText );
		} ).catch( function () {
			if ( saveBtn ) {
				saveBtn.disabled = false;
			}
			showTargetModalError( errorText );
		} );
	}

	function initTargetModal() {
		var modal = targetModalEl();
		if ( ! modal ) {
			return;
		}
		var openers = document.querySelectorAll( '[data-sadanalytics-target-open]' );
		for ( var i = 0; i < openers.length; i++ ) {
			openers[ i ].addEventListener( 'click', function ( e ) {
				openTargetModal( e.currentTarget );
			} );
		}
		var closers = modal.querySelectorAll( '[data-sadanalytics-target-close]' );
		for ( var c = 0; c < closers.length; c++ ) {
			closers[ c ].addEventListener( 'click', closeTargetModal );
		}
		var saveBtn = modal.querySelector( '[data-sadanalytics-target-save]' );
		if ( saveBtn ) {
			saveBtn.addEventListener( 'click', saveTargetMrr );
		}
	}

	/**
	 * First-sync results panel (spec section 13 surface 1). When its shell
	 * carries the [data-sadanalytics-first-sync-wrap] body -- only while a gap is open --
	 * load the findings fragment over AJAX: the coarse detector counts run
	 * server-side there, kept off the warm dashboard render. With no gap open the
	 * shell already shows its "nothing else to import" note, so there is nothing
	 * to fetch. Either way, wire the persistent dismiss button; dismissing also
	 * hides the "What SadAnalytics Pro adds" hint ([data-sadanalytics-pro-hint]), see
	 * SadAnalytics_First_Sync_Panel for why. Absent shell (not shown, or already
	 * dismissed) is a no-op.
	 */
	function initFirstSyncPanel() {
		var panel = document.querySelector( '[data-sadanalytics-first-sync-panel]' );
		if ( ! panel || ! dash.actions || ! settings.ajaxUrl ) {
			return;
		}

		var wrap = panel.querySelector( '[data-sadanalytics-first-sync-wrap]' );
		if ( wrap && dash.actions.firstSyncGaps ) {
			var gapsBody = new URLSearchParams();
			gapsBody.set( 'action', dash.actions.firstSyncGaps );
			gapsBody.set( 'nonce', settings.nonce || '' );
			fetch( settings.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: gapsBody.toString()
			} ).then( function ( r ) {
				return r.json();
			} ).then( function ( j ) {
				if ( j && j.success && j.data && 'string' === typeof j.data.html ) {
					wrap.innerHTML = j.data.html;
				}
			} ).catch( function () {
				/* leave the loading placeholder in place on error */
			} );
		}

		var dismiss = panel.querySelector( '[data-sadanalytics-first-sync-dismiss]' );
		if ( dismiss && dash.actions.dismissFirstSyncPanel ) {
			dismiss.addEventListener( 'click', function () {
				var dismissBody = new URLSearchParams();
				dismissBody.set( 'action', dash.actions.dismissFirstSyncPanel );
				dismissBody.set( 'nonce', settings.nonce || '' );
				fetch( settings.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: dismissBody.toString()
				} ).catch( function () {
					/* the panel is hidden regardless; the server write is best-effort */
				} );
				panel.hidden = true;
				var hint = document.querySelector( '[data-sadanalytics-pro-hint]' );
				if ( hint ) {
					hint.hidden = true;
				}
			} );
		}
	}

	function ready( fn ) {
		if ( 'loading' !== document.readyState ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	ready( function () {
		initSharedPeriod();
		initFlowCompareControl();
		initUpcomingPeriod();
		initMrrTrend();
		initCompareControl();
		drawSparklines( dash.compareSeries );
		initBreakdownPies();
		initTargetModal();
		initFirstSyncPanel();
	} );

} )( window, document );
