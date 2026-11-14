/**
 * SadAnalytics onboarding wizard — Phase 17.
 *
 * State machine for the onboarding modal:
 *  - Opens on DOMContentLoaded (removes [hidden] from .sadanalytics-onboarding-modal).
 *  - All state writes are AJAX-first: UI advances only after server confirms.
 *  - Connect Continue: test_connection → connect_provider → update_state(step=sync).
 *  - Sync Start: save_settings (awaited first) → Promise.all(start_sync, update_state(complete=1)).
 *  - Skip (any step): update_state(complete=1) → close modal.
 *  - ×, Escape, backdrop: close without any state write.
 *
 * Depends on sadanalytics-admin-shell (jQuery, window.sadanalyticsSettings, window.SadAnalytics.trapFocus,
 * window.sadanalyticsShell.requestMessage).
 */
( function ( $ ) {
	'use strict';

	var modal, panel, stepDots, stepLabelEl, liveRegion;
	var ajaxUrl, nonce;
	var activeSteps;
	var currentStepSlug;
	var pollInterval = null;
	var syncStarted  = false;
	var i18n = {};

	// The wp_sadanalytics_sync_jobs status vocabulary, localized once from SadAnalytics_Sync_Job's
	// own constants (SadAnalytics_Admin::sync_status_vocabulary) and bootstrapped once,
	// in admin-shell.js, which this file declares as a dependency. This file was
	// the only one of the three to group BOTH triples by hand; with no JS test
	// runner here nothing could see them drift. Never re-type a member of it.
	// Guarded for the same reason admin-settings.js is: a bare dereference turns
	// a missing shell into a TypeError that kills the whole wizard. The shell
	// owns the fallback shape; this only avoids throwing on the way to it.
	var SYNC = ( window.sadanalyticsShell && window.sadanalyticsShell.syncStatus )
		? window.sadanalyticsShell.syncStatus
		: { IN_PROGRESS: [], TERMINAL: [] };

	// ── Init ─────────────────────────────────────────────────────────────────

	$( function () {
		modal = document.querySelector( '.sadanalytics-onboarding-modal' );
		if ( ! modal ) { return; }

		if ( ! window.sadanalyticsSettings ) { return; }
		ajaxUrl = window.sadanalyticsSettings.ajaxUrl;
		nonce   = window.sadanalyticsSettings.nonce;
		i18n    = ( window.sadanalyticsOnboarding && window.sadanalyticsOnboarding.i18n ) || {};

		panel       = modal.querySelector( '.sadanalytics-onboarding-panel' );
		stepDots    = modal.querySelectorAll( '.sadanalytics-onboarding-dot' );
		stepLabelEl = modal.querySelector( '.sadanalytics-onboarding-step-label' );
		liveRegion  = modal.querySelector( '[data-sadanalytics-step-live-region]' );

		// Build ordered step list from DOM sections.
		activeSteps = [];
		modal.querySelectorAll( '.sadanalytics-onboarding-step' ).forEach( function ( el ) {
			activeSteps.push( el.dataset.step );
		} );

		currentStepSlug = modal.dataset.currentStep || activeSteps[0];

		// Wire buttons.
		$( modal ).on( 'click', onModalClick );

		// Live test/live mode badge as the credential is typed.
		$( modal ).on( 'input', '#sadanalytics-onboarding-api-key', onKeyInput );

		// Update the sync-step lead sentence when the historical window changes.
		$( modal ).on( 'change', '#sadanalytics-onboarding-history', onHistoryChange );

		// Escape key.
		$( document ).on( 'keydown.sadanalyticsOnboarding', function ( e ) {
			if ( 27 === e.which && ! modal.hidden ) { closeModal(); }
		} );

		// Backdrop click.
		$( modal ).on( 'click', '.sadanalytics-onboarding-backdrop', closeModal );

		// Clear poll interval on page navigation.
		$( window ).on( 'pagehide.sadanalyticsOnboarding', clearPollInterval );

		// The "Setup Wizard" header link reopens the modal on demand. It lives
		// outside the modal, so the handler is delegated from document.
		$( document ).on( 'click', '.sadanalytics-onboarding-launch', function ( e ) {
			e.preventDefault();
			openModal();
		} );

		// Auto-open on load unless this admin dismissed it this session.
		if ( window.sadanalyticsOnboarding && window.sadanalyticsOnboarding.autoOpen ) {
			openModal();
		}
	} );

	// ── Open / close ─────────────────────────────────────────────────────────

	function openModal() {
		modal.removeAttribute( 'hidden' );
		if ( window.SadAnalytics && window.SadAnalytics.trapFocus ) {
			window.SadAnalytics.trapFocus( panel );
		}
	}

	function closeModal() {
		modal.setAttribute( 'hidden', '' );
		clearPollInterval();
		if ( window.SadAnalytics && window.SadAnalytics.untrapFocus ) {
			window.SadAnalytics.untrapFocus( panel );
		}
		// Persist "skip auto-open for the rest of this session" so the modal
		// doesn't pop back up on the next SadAnalytics page. The header "Setup Wizard"
		// link still reopens it; the flag is cleared server-side on next login.
		updateState( { complete: 1 } );
		// If a sync was kicked off, hand the live status to the global header
		// pill so the running sync stays visible after the modal closes.
		if ( syncStarted && window.sadanalyticsShell && window.sadanalyticsShell.startSyncPolling ) {
			window.sadanalyticsShell.startSyncPolling();
		}
	}

	function clearPollInterval() {
		if ( pollInterval ) {
			clearInterval( pollInterval );
			pollInterval = null;
		}
	}

	// ── Button dispatch ───────────────────────────────────────────────────────

	function onModalClick( e ) {
		var target = e.target;

		if ( $( target ).closest( '.sadanalytics-onboarding-close' ).length ) {
			closeModal();
			return;
		}
		if ( $( target ).closest( '.sadanalytics-onboarding-skip' ).length ) {
			handleSkip( $( target ).closest( '.sadanalytics-onboarding-step' )[0] );
			return;
		}
		if ( $( target ).closest( '.sadanalytics-onboarding-back' ).length ) {
			navigateBack();
			return;
		}
		if ( $( target ).closest( '.sadanalytics-onboarding-continue' ).length ) {
			var step = $( target ).closest( '.sadanalytics-onboarding-step' )[0];
			if ( step ) { handleContinue( step ); }
			return;
		}
		if ( $( target ).closest( '.sadanalytics-onboarding-start-sync' ).length ) {
			handleStartSync( $( target ).closest( '.sadanalytics-onboarding-step' )[0] );
			return;
		}
		if ( $( target ).closest( '.sadanalytics-onboarding-trial-roles-save' ).length ) {
			handleTrialRoles( $( target ).closest( '.sadanalytics-onboarding-step' )[0], false );
			return;
		}
		if ( $( target ).closest( '.sadanalytics-onboarding-trial-roles-skip' ).length ) {
			handleTrialRoles( $( target ).closest( '.sadanalytics-onboarding-step' )[0], true );
			return;
		}
		if ( $( target ).closest( '.sadanalytics-onboarding-target-mrr-save' ).length ) {
			handleTargetMrr( $( target ).closest( '.sadanalytics-onboarding-step' )[0], false );
			return;
		}
		if ( $( target ).closest( '.sadanalytics-onboarding-target-mrr-skip' ).length ) {
			handleTargetMrr( $( target ).closest( '.sadanalytics-onboarding-step' )[0], true );
			return;
		}
		if ( $( target ).closest( '.sadanalytics-onboarding-close-dashboard' ).length ) {
			// Navigate to the SadAnalytics Dashboard so the page reloads with fresh server state
			// (sync pill, setup-wizard progress). Falls back to closing if URL unavailable.
			var dashUrl = ( window.sadanalyticsOnboarding && window.sadanalyticsOnboarding.dashboardUrl ) || '';
			if ( dashUrl ) {
				window.location.href = dashUrl;
			} else {
				closeModal();
			}
			return;
		}
	}

	// ── Step navigation ───────────────────────────────────────────────────────

	function getStepEl( slug ) {
		return modal.querySelector( '.sadanalytics-onboarding-step[data-step="' + slug + '"]' );
	}

	function transitionTo( newSlug ) {
		var oldEl = getStepEl( currentStepSlug );
		var newEl = getStepEl( newSlug );
		if ( oldEl ) { oldEl.setAttribute( 'hidden', '' ); }
		if ( newEl ) { newEl.removeAttribute( 'hidden' ); }
		currentStepSlug = newSlug;
		updateProgressIndicator();
		announceStep();
	}

	function navigateBack() {
		var idx = activeSteps.indexOf( currentStepSlug );
		if ( idx > 0 ) { transitionTo( activeSteps[ idx - 1 ] ); }
	}

	function nextStepSlug() {
		var idx = activeSteps.indexOf( currentStepSlug );
		return ( idx >= 0 && idx < activeSteps.length - 1 ) ? activeSteps[ idx + 1 ] : null;
	}

	// ── Progress indicator ────────────────────────────────────────────────────

	function updateProgressIndicator() {
		var currentIdx = activeSteps.indexOf( currentStepSlug );
		$( stepDots ).each( function ( i, dot ) {
			var state = i < currentIdx ? 'done' : ( i === currentIdx ? 'active' : 'pending' );
			dot.dataset.state = state;
			if ( 'active' === state ) {
				dot.setAttribute( 'aria-current', 'step' );
			} else {
				dot.removeAttribute( 'aria-current' );
			}
		} );
		if ( stepLabelEl ) {
			stepLabelEl.textContent = formatStepLabel( currentIdx + 1, activeSteps.length );
		}
	}

	function announceStep() {
		if ( liveRegion ) {
			var idx = activeSteps.indexOf( currentStepSlug );
			liveRegion.textContent = formatStepLabel( idx + 1, activeSteps.length );
		}
	}

	// Build the localized "Step N of M" label from the %1$d/%2$d format string.
	function formatStepLabel( current, total ) {
		return ( i18n.stepLabel || '' ).replace( '%1$d', current ).replace( '%2$d', total );
	}

	// ── Error display ─────────────────────────────────────────────────────────

	function showError( stepEl, message ) {
		$( stepEl ).find( '.sadanalytics-onboarding-inline-error' ).first()
			.text( message ).removeAttr( 'hidden' );
	}

	function clearError( stepEl ) {
		$( stepEl ).find( '.sadanalytics-onboarding-inline-error' ).first()
			.text( '' ).attr( 'hidden', '' );
	}

	function setLoading( btn, loading ) {
		$( btn ).prop( 'disabled', loading ).attr( 'aria-busy', loading ? 'true' : 'false' );
	}

	// ── Provider key mode detection (data-driven; provider-agnostic) ────────────
	// Specs come from window.sadanalyticsOnboarding.providerKeys, supplied per provider by
	// SadAnalytics_Provider_*::onboarding_key_spec(). No provider key formats live here.

	function providerKeySpec( providerType ) {
		var specs = ( window.sadanalyticsOnboarding && window.sadanalyticsOnboarding.providerKeys ) || {};
		return specs[ providerType ] || null;
	}

	function detectKeyMode( providerType, key ) {
		var spec = providerKeySpec( providerType );
		if ( ! spec || ! spec.modes ) { return null; }
		var modeNames = Object.keys( spec.modes );
		for ( var i = 0; i < modeNames.length; i++ ) {
			var prefixes = spec.modes[ modeNames[ i ] ] || [];
			for ( var j = 0; j < prefixes.length; j++ ) {
				if ( 0 === key.indexOf( prefixes[ j ] ) ) { return modeNames[ i ]; }
			}
		}
		return null;
	}

	function keyLooksValid( providerType, key ) {
		var spec = providerKeySpec( providerType );
		if ( ! spec || ! spec.pattern ) { return true; } // No spec — let the server decide.
		return new RegExp( spec.pattern ).test( key );
	}

	function onKeyInput() {
		var step = $( this ).closest( '.sadanalytics-onboarding-step' )[0];
		if ( step ) { updateModeBadge( step ); }
	}

	function updateModeBadge( stepEl ) {
		var input = stepEl.querySelector( '#sadanalytics-onboarding-api-key' );
		var badge = stepEl.querySelector( '.sadanalytics-onboarding-mode-badge' );
		if ( ! input || ! badge ) { return; }
		var mode = detectKeyMode( stepEl.dataset.provider || '', $.trim( input.value ) );
		if ( 'live' === mode || 'test' === mode ) {
			badge.dataset.mode = mode;
			badge.textContent  = ( 'live' === mode ) ? ( i18n.modeLive || '' ) : ( i18n.modeTest || '' );
			badge.removeAttribute( 'hidden' );
		} else {
			badge.setAttribute( 'hidden', '' );
			badge.removeAttribute( 'data-mode' );
			badge.textContent = '';
		}
	}

	// ── Sync window phrase ──────────────────────────────────────────────────────

	// Swap the in-place duration phrase in the sync-step lead when the historical
	// window changes. Phrases are localized (window.sadanalyticsOnboarding.durationPhrases),
	// so no user-facing copy lives here. Falls back to the option's own label.
	function onHistoryChange() {
		var phrases = ( window.sadanalyticsOnboarding && window.sadanalyticsOnboarding.durationPhrases ) || {};
		var target  = modal.querySelector( '[data-sadanalytics-sync-duration]' );
		if ( ! target ) { return; }
		var opt = this.options[ this.selectedIndex ];
		target.textContent = phrases[ this.value ] || ( opt ? opt.textContent : this.value );
	}

	// ── AJAX helper ───────────────────────────────────────────────────────────

	function ajaxPost( action, data ) {
		return $.post( ajaxUrl, $.extend( { action: action, nonce: nonce }, data ) );
	}

	function updateState( data ) {
		return ajaxPost( 'sadanalytics_onboarding_update_state', data );
	}

	// ── Skip ─────────────────────────────────────────────────────────────────

	function handleSkip( stepEl ) {
		clearError( stepEl );
		// closeModal() persists the per-session skip flag; no separate write here.
		closeModal();
	}

	// ── Connect step Continue ─────────────────────────────────────────────────
	// Chain: test_connection → connect_provider → update_state(step=sync)

	function handleContinue( stepEl ) {
		var stepSlug = stepEl.dataset.step;
		clearError( stepEl );

		if ( 'connect' === stepSlug ) {
			handleConnectContinue( stepEl );
			return;
		}

		// Any other step: just persist state and advance.
		var next = nextStepSlug();
		if ( ! next ) { return; }
		var btn = stepEl.querySelector( '.sadanalytics-onboarding-continue' );
		setLoading( btn, true );
		updateState( { step: next, complete: 0 } )
			.done( function ( res ) {
				setLoading( btn, false );
				if ( res && res.success ) {
					transitionTo( next );
				} else {
					showError( stepEl, ( res && res.data && res.data.message ) || i18n.errSavingState );
				}
			} )
			.fail( function ( jqXHR ) {
				setLoading( btn, false );
				showError( stepEl, window.sadanalyticsShell.requestMessage( jqXHR, i18n.errNetwork ) );
			} );
	}

	function handleConnectContinue( stepEl ) {
		var keyInput = stepEl.querySelector( '#sadanalytics-onboarding-api-key' );
		var apiKey   = keyInput ? $.trim( $( keyInput ).val() ) : '';
		var provider = stepEl.dataset.provider || '';
		var btn      = stepEl.querySelector( '.sadanalytics-onboarding-continue' );

		if ( ! apiKey ) {
			showError( stepEl, i18n.errEnterKey );
			return;
		}
		if ( ! keyLooksValid( provider, apiKey ) ) {
			var spec = providerKeySpec( provider );
			showError( stepEl, ( spec && spec.invalidKeyMessage ) || i18n.errInvalidKey );
			return;
		}

		var mode = detectKeyMode( provider, apiKey );

		setLoading( btn, true );

		// Step 1: test_connection.
		ajaxPost( 'sadanalytics_test_connection', { api_key: apiKey, provider_type: provider, mode: mode } )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					return $.Deferred().reject( ( res && res.data && res.data.message ) || i18n.errConnTest );
				}
				// Step 2: connect_provider.
				return ajaxPost( 'sadanalytics_connect_provider', { api_key: apiKey, provider_type: provider, mode: mode } );
			} )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					return $.Deferred().reject( ( res && res.data && res.data.message ) || i18n.errConnect );
				}
				// Step 3: update_state (advance to whatever step follows connect).
				return updateState( { step: nextStepSlug(), complete: 0 } );
			} )
			.done( function ( res ) {
				setLoading( btn, false );
				if ( res && res.success ) {
					transitionTo( nextStepSlug() );
				} else {
					showError( stepEl, i18n.errSavingState );
				}
			} )
			.fail( function ( errOrMsg ) {
				setLoading( btn, false );
				var msg;
				if ( typeof errOrMsg === 'string' ) {
					// Rejection from a 200 success:false branch above.
					msg = errOrMsg || i18n.errConnTest;
				} else {
					// A failed request: the server's own reason when its JSON body
					// carries one (an HTTP 4xx/5xx from wp_send_json_error()),
					// otherwise the generic error.
					msg = window.sadanalyticsShell.requestMessage( errOrMsg, i18n.errGeneric );
				}
				showError( stepEl, msg );
			} );
	}

	// ── Sync step Start ───────────────────────────────────────────────────────
	// Sequence: save_settings (awaited first) → Promise.all(start_sync, update_state)

	function handleStartSync( stepEl ) {
		clearError( stepEl );
		var months = $( stepEl ).find( '[name="historical_sync_months"]' ).val() || '24';
		var btn    = stepEl.querySelector( '.sadanalytics-onboarding-start-sync' );

		setLoading( btn, true );

		var settings = { historical_sync_months: months };

		// Step 1: save settings (must land before start_sync reads it).
		ajaxPost( 'sadanalytics_save_settings', { settings: settings } )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					return $.Deferred().reject( ( res && res.data && res.data.message ) || i18n.errSaveSettings );
				}
				// Step 2: start_sync + update_state in parallel.
				return $.when(
					ajaxPost( 'sadanalytics_start_sync', {} ),
					updateState( { complete: 1 } )
				);
			} )
			.done( function ( syncRes, stateRes ) {
				setLoading( btn, false );
				// $.when passes arrays [data, status, jqXHR] per deferred.
				// ⚠ stateRes is deliberately NOT unwrapped or inspected -- see the
				// non-fatal note below. It used to be unwrapped into a `stateData`
				// that nothing read, which reads as an unfinished check rather than
				// an omitted one. If you add a check here, change that note too.
				var syncData  = $.isArray( syncRes )  ? syncRes[0]  : syncRes;

				if ( ! syncData || ! syncData.success ) {
					// Settings persisted; sync failed — stay open so user can retry.
					var msg = ( syncData && syncData.data && syncData.data.message ) || i18n.errStartSync;
					showError( stepEl, msg );
					return;
				}
				// A failed state write here is non-fatal: the sync is already queued and
				// the modal can be closed manually, so we intentionally continue either way.

				syncStarted = true;
				if ( window.sadanalyticsSyncDriver && window.sadanalyticsSyncDriver.kick ) { window.sadanalyticsSyncDriver.kick(); }
				showSyncProgress( stepEl );
				startPolling( stepEl );
			} )
			.fail( function ( errOrMsg ) {
				setLoading( btn, false );
				var msg = ( typeof errOrMsg === 'string' ) ? errOrMsg : window.sadanalyticsShell.requestMessage( errOrMsg, i18n.errGeneric );
				showError( stepEl, msg );
			} );
	}

	// ── Trial-roles step: Save and continue / Skip for now ────────────────────
	// Both advance to the next step (Sync). Skip does NOT dismiss the wizard.

	function handleTrialRoles( stepEl, skip ) {
		clearError( stepEl );

		var btnClass = skip ? '.sadanalytics-onboarding-trial-roles-skip' : '.sadanalytics-onboarding-trial-roles-save';
		var btn      = stepEl.querySelector( btnClass );
		var payload  = { skip: skip ? 1 : 0 };

		if ( ! skip ) {
			payload.roles = [];
			$( stepEl ).find( 'input[name="trial_roles[]"]:checked' ).each( function () {
				payload.roles.push( this.value );
			} );
		}

		setLoading( btn, true );

		ajaxPost( 'sadanalytics_complete_trial_roles_step', payload )
			.done( function ( res ) {
				setLoading( btn, false );
				if ( res && res.success ) {
					transitionTo( nextStepSlug() );
				} else {
					showError( stepEl, ( res && res.data && res.data.message ) || i18n.errSavingState );
				}
			} )
			.fail( function ( jqXHR ) {
				setLoading( btn, false );
				showError( stepEl, window.sadanalyticsShell.requestMessage( jqXHR, i18n.errNetwork ) );
			} );
	}

	// ── Target-MRR step: Save and continue / Skip for now ─────────────────────
	// Both advance to the next step (Sync). Skip does NOT dismiss the wizard.
	// Posts Task 17's shared sadanalytics_save_target_mrr endpoint with onboarding=1 (+
	// skip=1 on Skip) -- there is no separate onboarding endpoint.

	function handleTargetMrr( stepEl, skip ) {
		clearError( stepEl );

		var btnClass = skip ? '.sadanalytics-onboarding-target-mrr-skip' : '.sadanalytics-onboarding-target-mrr-save';
		var btn      = stepEl.querySelector( btnClass );
		var input    = stepEl.querySelector( '#sadanalytics-onboarding-target-mrr' );
		// MAJOR units, not cents. The server converts with the site's majority
		// currency; nothing in this file knows what a cent is.
		var target   = 0;

		// Skip bypasses amount validation entirely (owner ruling, 2026-08-01):
		// skipping means "I am not setting this value", so the field's contents
		// are irrelevant to that action -- a user typing something odd and then
		// deciding to skip must not be trapped by the field they are trying to
		// bypass. Server-side this is also a no-op: persist_target_mrr_onboarding()
		// ignores $cents whenever $skip is true, so 0 is a safe placeholder.
		// Save keeps the shared strict parser (Task 17) exactly as built -- 0 for
		// blank input, null for malformed input, no local copy of this logic.
		if ( ! skip ) {
			target = window.sadanalyticsShell ? window.sadanalyticsShell.parseAmount( input ? input.value : '' ) : null;
			if ( null === target ) {
				showError( stepEl, window.sadanalyticsSettings.i18n.invalidAmount );
				return;
			}
		}

		var payload = {
			onboarding: 1,
			skip:       skip ? 1 : 0,
			target_mrr: target
		};

		setLoading( btn, true );

		ajaxPost( 'sadanalytics_save_target_mrr', payload )
			.done( function ( res ) {
				setLoading( btn, false );
				if ( res && res.success ) {
					transitionTo( nextStepSlug() );
				} else {
					showError( stepEl, ( res && res.data && res.data.message ) || i18n.errSavingState );
				}
			} )
			.fail( function ( jqXHR ) {
				setLoading( btn, false );
				showError( stepEl, window.sadanalyticsShell.requestMessage( jqXHR, i18n.errNetwork ) );
			} );
	}

	// ── Sync progress ─────────────────────────────────────────────────────────

	function showSyncProgress( stepEl ) {
		$( stepEl ).find( '[data-sync-state="idle"]' ).attr( 'hidden', '' );
		$( stepEl ).find( '[data-sync-state="progress"]' ).removeAttr( 'hidden' );
	}

	function startPolling( stepEl ) {
		// ~20 min at 5s. The sync runs in the background via Action Scheduler, so
		// on a slow/busy site the poller may stop before completion — we then show
		// a "still running in the background" message instead of a frozen bar.
		var maxPolls  = 240;
		var pollCount = 0;

		pollInterval = setInterval( function () {
			if ( modal.hidden ) {
				clearPollInterval();
				return;
			}
			if ( ++pollCount > maxPolls ) {
				clearPollInterval();
				$( stepEl ).find( '.sadanalytics-onboarding-sync-step-label' ).text( i18n.syncBackground );
				return;
			}
			ajaxPost( 'sadanalytics_sync_status', {} ).done( function ( res ) {
				if ( ! res || ! res.success || ! res.data ) { return; }
				updateSyncProgressUI( stepEl, res.data );
				// Normalised to a STRING before any comparison, as in the other
				// two pollers: with the vocabulary unlocalized every SYNC.*
				// member is undefined, and finalizeSyncUI() below fires the
				// dashboard REDIRECT on its completed branch.
				var status = ( 'string' === typeof res.data.status ) ? res.data.status : '';
				if ( -1 !== SYNC.TERMINAL.indexOf( status ) ) {
					clearPollInterval();
					finalizeSyncUI( stepEl, status );
				}
			} );
		}, 5000 );
	}

	function updateSyncProgressUI( stepEl, data ) {
		var $step    = $( stepEl );
		// The status endpoint returns the percentage as `overall_progress` (matches the
		// Settings-page poller); reading `progress` left the bar stuck at 0%.
		var progress = parseInt( data.overall_progress || 0, 10 );
		// Membership in the localized in-progress list, which is
		// SadAnalytics_Sync_Job::IN_PROGRESS_STATUSES. Every other status -- the terminal
		// three, or no job at all -- means the sync is not active. Normalised to
		// a string first, as the poller above is: harmless here today, but the
		// comment claiming normalisation while passing a raw value is how the
		// next reader concludes the guard exists when it does not.
		var status   = ( 'string' === typeof data.status ) ? data.status : '';
		var active   = -1 !== SYNC.IN_PROGRESS.indexOf( status );

		// Single render path for the fill width + records tween (Task 6's
		// window.sadanalyticsShell.onSyncProgress) so this 5s poller and the ~500ms foreground
		// driver never fight over the same DOM.
		if ( window.sadanalyticsShell && window.sadanalyticsShell.onSyncProgress ) {
			window.sadanalyticsShell.onSyncProgress( {
				active:           active,
				overall_progress: progress,
				items_processed:  parseInt( data.items_processed, 10 ) || 0
			} );
		}
		$step.find( '.sadanalytics-onboarding-progress-pct' ).text( progress + '%' );
		if ( data.message ) {
			$step.find( '.sadanalytics-onboarding-sync-step-label' ).text( data.message );
		}
	}

	// Switch the progress sub-state to a terminal state: stop the spinner and set
	// a matching title, so it never sits on "Syncing your data…" at 100%.
	function finalizeSyncUI( stepEl, status ) {
		var $step  = $( stepEl );
		var $title = $step.find( '#sadanalytics-onboarding-current-title' );

		$step.find( '.sadanalytics-onboarding-icon--spinning' ).removeClass( 'sadanalytics-onboarding-icon--spinning' );

		if ( SYNC.COMPLETED === status ) {
			$step.find( '.sadanalytics-onboarding-progress-fill' ).css( 'width', '100%' );
			$step.find( '.sadanalytics-onboarding-progress-pct' ).text( '100%' );
			$title.text( i18n.syncDoneTitle );
			// Auto-redirect to the dashboard once the sync finishes (closes the
			// modal with the navigation). Short beat so "Sync complete" is readable.
			if ( window.sadanalyticsOnboarding && window.sadanalyticsOnboarding.dashboardUrl ) {
				window.setTimeout( function () {
					window.location.href = window.sadanalyticsOnboarding.dashboardUrl;
				}, 1500 );
			}
		} else if ( SYNC.FAILED === status ) {
			$title.text( i18n.syncFailedTitle );
		} else {
			$title.text( i18n.syncCancelled );
		}
	}

} )( jQuery );
