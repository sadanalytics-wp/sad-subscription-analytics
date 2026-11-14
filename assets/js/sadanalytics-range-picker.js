/**
 * SadAnalytics.RangePicker — calendar-button popover (preset rows + Custom Range).
 *
 * Public contract is unchanged so the report runtime + dashboard consumers keep
 * working: init( root, onChange ) fires onChange({ preset, start, end }) when the
 * range changes; read( root ) returns the current { preset, start, end }. Root is
 * the [data-sadanalytics-range] element. No hardcoded user-facing strings — preset labels
 * are server-rendered in the partial.
 *
 * @package Sad_Subscription_Analytics
 * @since 1.1.0
 */
( function ( window, document ) {
	'use strict';

	window.SadAnalytics = window.SadAnalytics || {};

	var RangePicker = {

		/**
		 * Wire a range-picker root. onChange is called with { preset, start, end }.
		 *
		 * @param {HTMLElement} root     The [data-sadanalytics-range] element.
		 * @param {Function}    onChange Callback fired on a resolved range change.
		 */
		init: function ( root, onChange ) {
			if ( ! root || root.sadanalyticsRangeBound ) {
				return;
			}
			root.sadanalyticsRangeBound = true;

			var btn     = root.querySelector( '[data-sadanalytics-range-toggle]' );
			var pop     = root.querySelector( '[data-sadanalytics-range-pop]' );
			var label   = root.querySelector( '.sadanalytics-dr-btn-label' );
			var startEl = root.querySelector( '.sadanalytics-range-start' );
			var endEl   = root.querySelector( '.sadanalytics-range-end' );
			var applyEl = root.querySelector( '[data-sadanalytics-range-apply]' );

			function isOpen() {
				return pop && ! pop.hidden;
			}
			// Outside-click closes the popover. Bound only while open, so no
			// always-on document listener accumulates per picker.
			function onDocClick( e ) {
				if ( ! root.contains( e.target ) ) {
					close();
				}
			}
			function open() {
				if ( pop ) { pop.hidden = false; }
				if ( btn ) { btn.classList.add( 'sadanalytics-is-open' ); btn.setAttribute( 'aria-expanded', 'true' ); }
				document.addEventListener( 'click', onDocClick );
			}
			function close() {
				if ( pop ) { pop.hidden = true; }
				if ( btn ) { btn.classList.remove( 'sadanalytics-is-open' ); btn.setAttribute( 'aria-expanded', 'false' ); }
				document.removeEventListener( 'click', onDocClick );
			}

			function state( preset ) {
				return {
					preset: preset,
					start: startEl ? startEl.value : '',
					end: endEl ? endEl.value : ''
				};
			}

			// Remember the chosen range as the user's sticky default. Backward
			// pickers only (a forward window is not a valid backward default), and
			// not 'custom' (a one-off needs explicit dates, so it is not a default).
			// Fire-and-forget; the server whitelists the value. A "compare" picker
			// (Dashboard hero "Compare to") is neither -- its preset values
			// (SadAnalytics_Report_Range::CMP_*) are not in the date_range preset whitelist
			// sadanalytics_save_user_pref checks against, so persisting one would 400.
			function persist( preset ) {
				if ( 'custom' === preset
					|| '1' === root.getAttribute( 'data-forward' )
					|| '1' === root.getAttribute( 'data-compare' )
				) {
					return;
				}
				var s = window.sadanalyticsSettings;
				if ( ! s || ! s.ajaxUrl || ! window.fetch ) {
					return;
				}
				var body = new FormData();
				body.append( 'action', 'sadanalytics_save_user_pref' );
				body.append( 'nonce', s.nonce );
				body.append( 'pref_key', 'date_range' );
				body.append( 'value', preset );
				window.fetch( s.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } );
			}

			function markActive( preset ) {
				var presets = root.querySelectorAll( '.sadanalytics-dr-preset' );
				for ( var i = 0; i < presets.length; i++ ) {
					presets[ i ].classList.toggle( 'sadanalytics-is-active', presets[ i ].getAttribute( 'data-range' ) === preset );
				}
			}

			// Toggle the popover.
			if ( btn ) {
				btn.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					if ( isOpen() ) { close(); } else { open(); }
				} );
			}

			// Preset row click → select, relabel, close, fire.
			root.addEventListener( 'click', function ( e ) {
				var p = e.target && e.target.closest ? e.target.closest( '.sadanalytics-dr-preset' ) : null;
				if ( ! p ) {
					return;
				}
				e.preventDefault();
				var preset = p.getAttribute( 'data-range' );
				var span   = p.querySelector( 'span' );
				markActive( preset );
				if ( label && span ) { label.textContent = span.textContent.trim(); }
				close();
				persist( preset );
				onChange( state( preset ) );
			} );

			// Custom Range → Apply commits both dates as preset 'custom'.
			function applyCustom() {
				if ( ! startEl || ! endEl || ! startEl.value || ! endEl.value ) {
					return;
				}
				markActive( 'custom' );
				if ( label ) { label.textContent = startEl.value + ' – ' + endEl.value; }
				close();
				onChange( state( 'custom' ) );
			}
			if ( applyEl ) {
				applyEl.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					applyCustom();
				} );
			}

			// Escape closes the popover (outside-click handled by open()/close()).
			root.addEventListener( 'keydown', function ( e ) {
				if ( 'Escape' === e.key || 27 === e.keyCode ) {
					close();
				}
			} );
		},

		/**
		 * Read the active preset + custom bounds without firing a change.
		 *
		 * @param {HTMLElement} root The [data-sadanalytics-range] element.
		 * @return {Object} { preset, start, end }
		 */
		read: function ( root ) {
			var active  = root.querySelector( '.sadanalytics-dr-preset.sadanalytics-is-active' );
			var startEl = root.querySelector( '.sadanalytics-range-start' );
			var endEl   = root.querySelector( '.sadanalytics-range-end' );
			return {
				preset: active ? active.getAttribute( 'data-range' ) : 'custom',
				start: startEl ? startEl.value : '',
				end: endEl ? endEl.value : ''
			};
		}
	};

	window.SadAnalytics.RangePicker = RangePicker;

} )( window, document );
