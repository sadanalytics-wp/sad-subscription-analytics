/**
 * SadAnalytics Settings Page Scripts
 *
 * Handles settings page interactions including:
 * - Provider connection testing and connecting/disconnecting
 * - Masked key display (write-only — the stored key is never shown in full)
 * - Settings saving
 * - Manual sync triggering
 * - Sync progress polling
 * - Test/Live mode switching
 */

(function($) {
	'use strict';

	// The wp_sadanalytics_sync_jobs status vocabulary, localized once from SadAnalytics_Sync_Job's
	// own constants (SadAnalytics_Admin::sync_status_vocabulary) and bootstrapped once,
	// in admin-shell.js, which this file declares as a dependency. This file and
	// admin-onboarding.js used to type the individual spellings out and each
	// group the in-progress triple by hand; with no JS test runner here nothing
	// could see them drift. Never re-type a member of it.
	// Guarded even though sadanalytics-admin-shell is a declared dependency: a bare
	// dereference turns a missing shell into a TypeError that kills this entire
	// file, taking the connector toggle and the Access tab with it. The shell
	// owns the fallback shape; this only avoids throwing on the way to it.
	var SYNC = ( window.sadanalyticsShell && window.sadanalyticsShell.syncStatus )
		? window.sadanalyticsShell.syncStatus
		: { IN_PROGRESS: [], TERMINAL: [] };

	// Cache DOM elements
	var $apiKeyInput      = $('#sadanalytics-stripe-api-key');
	var $keyInputWrap     = $('#sadanalytics-key-input-wrap');
	var $maskedKeyRow     = $('#sadanalytics-masked-key-row');
	var $maskedKeyDisplay = $('#sadanalytics-masked-key');
	var $changeKeyBtn     = $('#sadanalytics-change-key');
	var $modeRadios       = $('input[name="stripe_mode"]');
	var $keyMismatchWarn  = $('#sadanalytics-key-mismatch');
	var $testButton       = $('#sadanalytics-test-connection');
	var $connectButton    = $('#sadanalytics-connect-provider');
	var $disconnectButton = $('#sadanalytics-disconnect-provider');
	var $providerStatus   = $('#sadanalytics-stripe-status');
	var $manualSyncButton = $('#sadanalytics-manual-sync');
	var $cancelSyncButton = $('#sadanalytics-cancel-sync');
	var $syncProgress     = $('#sadanalytics-sync-progress');
	var $progressFill     = $('#sadanalytics-progress-fill');
	var $progressText     = $('#sadanalytics-progress-text');
	var $saveButton       = $('#sadanalytics-save-settings');
	var $saveStatus       = $('#sadanalytics-save-status');
	// $headerSyncStatus / $headerSyncText cached selectors removed in Phase 13 M2 —
	// the shell's window.sadanalyticsShell.renderSyncStatus() resolves .sadanalytics-sync-pill directly.

	// State
	var isSyncing        = false;
	var syncPollInterval = null;
	// Snapshot of collectSettings() taken at page-init, used by saveSettings()
	// to post only fields the user actually changed in THIS tab (a stale tab
	// loaded before someone else's change must not re-post its old values).
	var settingsSnapshot  = null;

	/**
	 * Initialize the settings page.
	 */
	function init() {
		initTabs();
		initPasswordToggles();
		bindEvents();
		checkConnectionStatus();
		updatePlaceholder();

		// Baseline for the dirty-field diff in saveSettings() — captured once,
		// right after the DOM is wired up, so it reflects this tab's page-load state.
		settingsSnapshot = collectSettings();

		// Resume polling if a sync was already running before this page load.
		if (sadanalyticsSettings.activeJobId && parseInt(sadanalyticsSettings.activeJobId, 10) > 0) {
			isSyncing = true;
			window.sadanalyticsShell.renderSyncStatus(null, 'syncing');
			$syncProgress.show();
			$manualSyncButton.prop('disabled', true);
			$cancelSyncButton.show();
			pollSyncStatus(parseInt(sadanalyticsSettings.activeJobId, 10));
		} else {
			window.sadanalyticsShell.renderSyncStatus(sadanalyticsSettings.lastSyncData || null);
		}
	}

	/**
	 * Tab switching.
	 */
	function initTabs() {
		// The settings sub-tabs live in the header contextual sub-nav now; each
		// carries data-panel + an href (?tab=) so it deep-links + works without
		// JS. Here we intercept the click to toggle the panel instantly (no
		// reload) and sync the URL so a refresh / share lands on the same panel.
		var $tabs   = $( '.sadanalytics-subnav-item[data-panel]' );
		var $panels = $( '.sadanalytics-panel' );

		function activate( panelId ) {
			$tabs.removeClass( 'sadanalytics-is-active' ).removeAttr( 'aria-current' );
			$panels.removeClass( 'sadanalytics-is-active' );
			$( '.sadanalytics-subnav-item[data-panel="' + panelId + '"]' ).addClass( 'sadanalytics-is-active' ).attr( 'aria-current', 'page' );
			$( '#' + panelId ).addClass( 'sadanalytics-is-active' );
		}

		$tabs.on( 'click', function ( e ) {
			e.preventDefault();
			var panelId = $( this ).data( 'panel' );
			if ( ! panelId ) { return; }
			activate( panelId );
			// Mirror the panel into the URL (?tab=) so refresh/back keep state.
			var href = $( this ).attr( 'href' );
			if ( href && window.history && window.history.replaceState ) {
				window.history.replaceState( null, '', href );
			}
			window.scrollTo( { top: 0, behavior: 'smooth' } );
		} );

		// Deep-link via hash (e.g. #sadanalytics-panel-providers) — kept for legacy links.
		// Looked up by id, never as a jQuery selector: the hash comes from the URL.
		var hash = window.location.hash.slice( 1 );
		if ( hash ) {
			var target = document.getElementById( hash );
			if ( target && target.classList.contains( 'sadanalytics-panel' ) ) {
				activate( hash );
			}
		}
	}

	/**
	 * Password show / hide toggles.
	 */
	function initPasswordToggles() {
		$(document).on('click', '.sadanalytics-pw-toggle', function() {
			var $input  = $(this).prev();
			var hidden  = $input.attr('type') === 'password';
			$input.attr('type', hidden ? 'text' : 'password');
			$(this).find('.sadanalytics-icon-eye').toggle(!hidden);
			$(this).find('.sadanalytics-icon-eye-off').toggle(hidden);
		});
	}

	/**
	 * Bind event handlers.
	 */
	function bindEvents() {
		$testButton.on('click', testConnection);
		$connectButton.on('click', connectProvider);
		$disconnectButton.on('click', disconnectProvider);
		$saveButton.on('click', saveSettings);
		$manualSyncButton.on('click', startSync);
		$cancelSyncButton.on('click', cancelSync);
		$changeKeyBtn.on('click', showKeyInput);

		$modeRadios.on('change', function() {
			updatePlaceholder();
			validateKeyMode();
		});

		$apiKeyInput.on('input', validateKeyMode);

		// If the not-configured notice's "Go to Settings" link points to a panel
		// on this page, activate the tab directly instead of reloading. Selector
		// targets the sadanalytics_notice() partial's data attribute (Phase 13 M3 — was
		// .sadanalytics-config-banner a before the notice refactor).
		$( document ).on( 'click', '[data-notice-id="not_configured"] a', function( e ) {
			var href    = $( this ).attr( 'href' ) || '';
			var hash    = href.slice( href.indexOf( '#' ) );
			var $panel  = hash ? $( hash ) : $();
			if ( ! $panel.length || ! $panel.hasClass( 'sadanalytics-panel' ) ) { return; }
			e.preventDefault();
			var panelId = hash.slice( 1 );
			$( '.sadanalytics-subnav-item[data-panel]' ).removeClass( 'sadanalytics-is-active' ).removeAttr( 'aria-current' );
			$( '.sadanalytics-panel' ).removeClass( 'sadanalytics-is-active' );
			$( '.sadanalytics-subnav-item[data-panel="' + panelId + '"]' ).addClass( 'sadanalytics-is-active' ).attr( 'aria-current', 'page' );
			$panel.addClass( 'sadanalytics-is-active' );
			window.scrollTo( { top: 0, behavior: 'smooth' } );
		} );

		$( document ).on( 'click', '#sadanalytics-change-fx-key', function() {
			$( '#sadanalytics-fx-masked-row' ).hide();
			$( '#sadanalytics-fx-key-wrap' ).show();
			$( '#sadanalytics-freecurrencyapi-key' ).val( '' ).focus();
		} );

		// Cancel discards unsaved edits by reloading the settings page.
		$( document ).on( 'click', '#sadanalytics-settings-cancel', function() {
			window.location.reload();
		} );

		$( document ).on( 'click', '#sadanalytics-dismiss-review', function( e ) {
			e.preventDefault();
			$.post( sadanalyticsSettings.ajaxUrl, {
				action: 'sadanalytics_dismiss_review',
				nonce:  sadanalyticsSettings.nonce
			} );
			$( '#sadanalytics-review-notice' ).fadeOut();
		} );

		// Stage 2.4 — Diagnostics: clear stored errors.
		$( document ).on( 'click', '#sadanalytics-clear-errors', function( e ) {
			e.preventDefault();
			var $btn    = $( this );
			var $status = $( '#sadanalytics-clear-errors-status' );
			$btn.prop( 'disabled', true );
			$.post( sadanalyticsSettings.ajaxUrl, {
				action: 'sadanalytics_clear_errors',
				nonce:  sadanalyticsSettings.nonce
			} ).done( function( res ) {
				if ( res && res.success ) {
					$( '.sadanalytics-diag-table' ).remove();
					$( '.sadanalytics-diag-actions' ).remove();
					$status.text( ( res.data && res.data.message ) || '' );
				}
			} ).fail( function( jqXHR ) {
				$status.text( window.sadanalyticsShell.requestMessage( jqXHR, sadanalyticsSettings.i18n.genericError ) );
			} ).always( function() {
				$btn.prop( 'disabled', false );
			} );
		} );
	}

	/**
	 * Set initial connection UI using per-provider state embedded by PHP on page load.
	 * sadanalyticsSettings.providers is keyed by provider type; this card handles 'stripe'.
	 * No AJAX call needed — the map is authoritative at render time.
	 */
	function checkConnectionStatus() {
		var state = sadanalyticsSettings.providers && sadanalyticsSettings.providers['stripe'];
		if (state && state.connected) {
			updateConnectionUI(true, state.mode, state.maskedKey);
		} else {
			updateConnectionUI(false);
		}
	}

	/**
	 * Update placeholder based on selected mode.
	 */
	function updatePlaceholder() {
		var mode = $('input[name="stripe_mode"]:checked').val();
		$apiKeyInput.attr('placeholder', mode === 'test' ? 'sk_test_...' : 'sk_live_...');
	}

	/**
	 * Validate that key prefix matches selected mode.
	 *
	 * @return {boolean}
	 */
	function validateKeyMode() {
		var key  = $apiKeyInput.val().trim();
		var mode = $('input[name="stripe_mode"]:checked').val();

		if (!key) {
			$keyMismatchWarn.hide();
			return true;
		}

		// Accept both standard secret (sk_*) and restricted (rk_*) key prefixes.
		var isTestKey = key.indexOf('sk_test_') === 0 || key.indexOf('rk_test_') === 0;
		var isLiveKey = key.indexOf('sk_live_') === 0 || key.indexOf('rk_live_') === 0;

		if ((mode === 'test' && isLiveKey) || (mode === 'live' && isTestKey)) {
			$keyMismatchWarn.show();
			return false;
		}

		$keyMismatchWarn.hide();
		return true;
	}

	/**
	 * Get currently selected mode.
	 *
	 * @return {string}
	 */
	function getSelectedMode() {
		return $('input[name="stripe_mode"]:checked').val();
	}

	/**
	 * Test the API connection without saving anything.
	 */
	function testConnection() {
		var apiKey = $apiKeyInput.val().trim();

		// A typed key must match the selected environment. When the field is
		// empty we re-test the stored credentials, so the mode check is skipped.
		if (apiKey && !validateKeyMode()) {
			showMessage('error', sadanalyticsSettings.i18n.keyModeMismatch);
			return;
		}

		$testButton.prop('disabled', true).text(sadanalyticsSettings.i18n.testing);

		$.ajax({
			url:  sadanalyticsSettings.ajaxUrl,
			type: 'POST',
			data: {
				action:        'sadanalytics_test_connection',
				nonce:         sadanalyticsSettings.nonce,
				api_key:       apiKey,
				mode:          getSelectedMode(),
				provider_type: 'stripe'
			},
			success: function(response) {
				if (response.success) {
					showMessage('success', sadanalyticsSettings.i18n.connected);
				} else {
					showMessage('error', respMessage(response, sadanalyticsSettings.i18n.connectionError));
				}
			},
			error: function(xhr) {
				showMessage('error', window.sadanalyticsShell.requestMessage(xhr, sadanalyticsSettings.i18n.connectionError));
			},
			complete: function() {
				$testButton.prop('disabled', false).text(sadanalyticsSettings.i18n.testConnectionBtn);
			}
		});
	}

	/**
	 * Connect the provider — saves encrypted credentials to the DB.
	 * On success, switches UI to masked-key display; the full key is cleared immediately.
	 */
	function connectProvider() {
		var apiKey = $apiKeyInput.val().trim();

		if (!apiKey) {
			return;
		}

		$connectButton.prop('disabled', true);

		$.ajax({
			url:  sadanalyticsSettings.ajaxUrl,
			type: 'POST',
			data: {
				action:        'sadanalytics_connect_provider',
				nonce:         sadanalyticsSettings.nonce,
				api_key:       apiKey,
				mode:          getSelectedMode(),
				provider_type: 'stripe'
			},
			success: function(response) {
				if (response.success) {
					// Clear the input immediately — the full key must not linger in the DOM.
					$apiKeyInput.val('');
					updateConnectionUI(true, response.data.mode, response.data.masked_key);
					showMessage('success', sadanalyticsSettings.i18n.connectSuccess);
				} else {
					showMessage('error', respMessage(response, sadanalyticsSettings.i18n.connectFailed));
				}
			},
			error: function(xhr) {
				showMessage('error', window.sadanalyticsShell.requestMessage(xhr, sadanalyticsSettings.i18n.connectFailed));
			},
			complete: function() {
				$connectButton.prop('disabled', false);
			}
		});
	}

	/**
	 * Disconnect the provider — shows inline confirmation before acting.
	 * First click shows confirm row; second click (Yes) calls doDisconnect().
	 */
	function disconnectProvider() {
		if ($('#sadanalytics-disconnect-confirm').length) {
			return;
		}

		var label  = sadanalyticsSettings.i18n.confirmDisconnect || 'Disconnect this provider?';
		var yesLbl = sadanalyticsSettings.i18n.yes    || 'Yes, Disconnect';
		var noLbl  = sadanalyticsSettings.i18n.cancel || 'Cancel';

		var $confirm = $('<span id="sadanalytics-disconnect-confirm" class="sadanalytics-inline-confirm"></span>')
			.append($('<span class="sadanalytics-inline-confirm-label"></span>').text(label + ' '))
			.append(
				$('<button type="button" class="sadanalytics-btn sadanalytics-btn-danger sadanalytics-btn-sm"></button>')
					.text(yesLbl)
					.on('click', function() {
						$('#sadanalytics-disconnect-confirm').remove();
						$disconnectButton.prop('disabled', false);
						doDisconnect();
					})
			)
			.append(' ')
			.append(
				$('<button type="button" class="sadanalytics-btn sadanalytics-btn-secondary sadanalytics-btn-sm"></button>')
					.text(noLbl)
					.on('click', function() {
						$('#sadanalytics-disconnect-confirm').remove();
						$disconnectButton.prop('disabled', false);
					})
			);

		$disconnectButton.prop('disabled', true).after($confirm);
	}

	/**
	 * Execute the provider disconnect AJAX call.
	 */
	function doDisconnect() {
		$disconnectButton.prop('disabled', true);

		$.ajax({
			url:  sadanalyticsSettings.ajaxUrl,
			type: 'POST',
			data: {
				action:        'sadanalytics_disconnect_provider',
				nonce:         sadanalyticsSettings.nonce,
				provider_type: 'stripe'
			},
			success: function(response) {
				if (response.success) {
					updateConnectionUI(false);
					showMessage('success', sadanalyticsSettings.i18n.disconnected);
				} else {
					showMessage('error', respMessage(response, sadanalyticsSettings.i18n.disconnectFailed));
				}
			},
			error: function(xhr) {
				showMessage('error', window.sadanalyticsShell.requestMessage(xhr, sadanalyticsSettings.i18n.disconnectFailed));
			},
			complete: function() {
				$disconnectButton.prop('disabled', false);
			}
		});
	}

	/**
	 * Swap the masked-key display back to the password input so the admin
	 * can enter a new key. Called when "Change key" is clicked.
	 */
	function showKeyInput() {
		$maskedKeyRow.hide();
		$keyInputWrap.show();
		$apiKeyInput.val('').focus();
		// Both actions stay available for the new key — Test and Connect are independent.
		$testButton.show();
		$connectButton.show().prop('disabled', false);
	}

	/**
	 * Update the connection UI state.
	 *
	 * @param {boolean} connected
	 * @param {string}  [mode]      'test' | 'live'
	 * @param {string}  [maskedKey] e.g. 'sk_test_••••••••3fZA'
	 */
	function updateConnectionUI(connected, mode, maskedKey) {
		if (connected) {
			var modeLabel = mode === 'test' ? sadanalyticsSettings.i18n.connectedTest : sadanalyticsSettings.i18n.connectedLive;
			var modeClass = mode === 'test' ? 'sadanalytics-test-mode' : 'sadanalytics-live-mode';

			$providerStatus
				.text(modeLabel)
				.removeClass('sadanalytics-test-mode sadanalytics-live-mode')
				.addClass('sadanalytics-connected ' + modeClass);

			// Show masked key; hide the password input.
			$maskedKeyDisplay.text(maskedKey || '');
			$keyInputWrap.hide();
			$maskedKeyRow.show();

			// Keep Test Connection available so the admin can re-verify the
			// stored key at any time (e.g. after it may have been revoked).
			$testButton.show();
			$connectButton.hide();
			$disconnectButton.show();
			$modeRadios.prop('disabled', true);
			$manualSyncButton.prop('disabled', false);
		} else {
			$providerStatus
				.text(sadanalyticsSettings.i18n.notConnected)
				.removeClass('sadanalytics-connected sadanalytics-test-mode sadanalytics-live-mode');

			// Show password input; hide masked key.
			$maskedKeyRow.hide();
			$keyInputWrap.show();

			$testButton.show();
			$connectButton.show().prop('disabled', false);
			$disconnectButton.hide();
			$modeRadios.prop('disabled', false);
			$manualSyncButton.prop('disabled', true);
		}
	}

	/**
	 * Read the current DOM state of every settings field into a plain map.
	 *
	 * Used both to take the page-load snapshot (init()) and to compute the
	 * current state at save time (saveSettings()), so the two can be diffed.
	 *
	 * `trial_roles_submitted` is deliberately NOT included here — it is not a
	 * real field, just an always-present marker saveSettings() adds only when
	 * trial_roles is actually dirty (so deselecting every chip can still be
	 * told apart from "trial roles untouched").
	 *
	 * @return {Object}
	 */
	function collectSettings() {
		// Send hour is a real 0-23 select (00:00 is a valid choice), so a lossy
		// `|| 8` default would alias an explicit "0" to "8" on BOTH sides of the
		// dirty diff, making a deliberate midnight selection silently fail to
		// persist. Guard with isNaN() instead so 0 survives; day (1-7) and the
		// historical-months select (3/6/12/18/24) have no falsy option, so they
		// keep the simpler `||` default.
		var hour = parseInt($('#sadanalytics-digest-hour').val(), 10);

		return {
			debug_mode:                $('#sadanalytics-debug-mode').is(':checked'),
			error_reporting_enabled:   $('#sadanalytics-error-reporting').is(':checked'),
			delete_data_on_uninstall:  $('#sadanalytics-delete-data-on-uninstall').is(':checked'),
			// Scoped to the Settings panel on purpose. trial-roles-field.php is
			// ALSO rendered into admin_footer by SadAnalytics_Onboarding_Wizard on any
			// install with incomplete onboarding, so an unscoped selector reads
			// the wizard modal's checkboxes too -- and a role unticked here
			// could then never be removed, because the modal's still-checked
			// copy kept it in the union. collectSettings() also builds the
			// page-load dirty-diff baseline, so scoping fixes the snapshot and
			// the save symmetrically.
			trial_roles:               $('#sadanalytics-panel-general input[name="trial_roles[]"]:checked').map(function () { return this.value; }).get(),
			sync_frequency:            $('#sadanalytics-sync-frequency').val(),
			historical_sync_months:    parseInt($('#sadanalytics-historical-limit').val(), 10) || 12,
			pattern_detection_enabled: $('#sadanalytics-pattern-detection').is(':checked'),
			digest_enabled:            $('#sadanalytics-digest-enabled').is(':checked'),
			digest_recipient:          $('#sadanalytics-digest-recipient').val(),
			digest_day:                parseInt($('#sadanalytics-digest-day').val(), 10) || 1,
			digest_hour:               isNaN(hour) ? 8 : hour,
			freecurrencyapi_key:       $('#sadanalytics-freecurrencyapi-key').val() || '',
			referral_sources:          $('#sadanalytics-referral-sources').val() || '',
			exempt_accounts:           $('#sadanalytics-exempt-accounts').val() || '',
			// MAJOR units, not cents. The server converts with the site's
			// majority currency; nothing in this file knows what a cent is.
			// A missing shell yields null, which saveSettings() already treats
			// as "malformed, do not post" -- it must never masquerade as the
			// valid clear-to-zero, which is what an unguarded throw here would
			// have made impossible to distinguish anyway.
			target_mrr:                window.sadanalyticsShell ? window.sadanalyticsShell.parseAmount($('#sadanalytics-target-mrr').val()) : null
		};
	}

	// The pending "clear the save message" timer. A new save cancels it, so an
	// earlier save's timer cannot wipe this save's message (1.3.0).
	var saveStatusTimer = null;

	/**
	 * Save general plugin settings.
	 *
	 * Posts only the fields whose value differs from the page-load snapshot,
	 * so a browser tab left open before an unrelated change (or another
	 * admin's tab) cannot silently revert that change on the next save. The
	 * server's presence-gated merge (handle_save_settings()) already applies
	 * only the keys present in the payload; this is what makes that possible.
	 */
	function saveSettings() {
		var keepStatus = false;
		window.clearTimeout(saveStatusTimer);
		$saveButton.prop('disabled', true);
		$saveStatus.text(sadanalyticsSettings.i18n.saving).removeClass('sadanalytics-success sadanalytics-error');

		var current  = collectSettings();
		var settings = {};

		Object.keys(current).forEach(function (key) {
			var was = settingsSnapshot ? settingsSnapshot[key] : undefined;
			if (JSON.stringify(current[key]) !== JSON.stringify(was)) {
				settings[key] = current[key];
			}
		});

		// Shared parser (Task 17) -- collectSettings() returns null for a
		// malformed target-MRR field. The baseline snapshot can never itself be
		// null (see collectSettings()), so a null here only ever means the user
		// typed something unparseable; abort before the wire, don't post it.
		// jQuery serialises null as '', which the server reads as the "clear the
		// target" command, so posting it would DELETE the value the user was
		// trying to correct.
		if ( null === settings.target_mrr ) {
			// 'sadanalytics-error', not the brief's 'is-error' -- #sadanalytics-save-status only has
			// CSS rules for .sadanalytics-success/.sadanalytics-error (admin-settings.css), matching
			// the class this same function already uses on every other failure path.
			$saveStatus.text( sadanalyticsSettings.i18n.invalidAmount ).addClass( 'sadanalytics-error' );
			$saveButton.prop( 'disabled', false );
			return;
		}

		if (settings.hasOwnProperty('trial_roles')) {
			// Always-present marker so deselecting every chip persists as empty.
			settings.trial_roles_submitted = 1;
		}

		$.ajax({
			url:  sadanalyticsSettings.ajaxUrl,
			type: 'POST',
			data: {
				action:   'sadanalytics_save_settings',
				nonce:    sadanalyticsSettings.nonce,
				settings: settings
			},
			success: function(response) {
				if (response.success) {
					// The server's message can add to "Settings saved." (exchange
					// rates updated, or why they could not be fetched).
					var saved = response.data || {};
					keepStatus = !!saved.rates_failed;
					$saveStatus.text(saved.message || sadanalyticsSettings.i18n.saved).addClass(keepStatus ? 'sadanalytics-error' : 'sadanalytics-success');
					// Re-baseline so a second save in the same tab diffs against
					// what was just persisted, not the original page-load state.
					settingsSnapshot = current;
				} else {
					$saveStatus.text(respMessage(response, sadanalyticsSettings.i18n.saveFailed)).addClass('sadanalytics-error');
				}
			},
			error: function(xhr) {
				$saveStatus.text(window.sadanalyticsShell.requestMessage(xhr, sadanalyticsSettings.i18n.saveFailed)).addClass('sadanalytics-error');
			},
			complete: function() {
				$saveButton.prop('disabled', false);
				// A failed rate fetch stays on screen until the next save.
				if (!keepStatus) {
					saveStatusTimer = window.setTimeout(function() { $saveStatus.text(''); }, 3000);
				}
			}
		});
	}

	/**
	 * Start a manual sync.
	 */
	function startSync() {
		if (isSyncing) {
			return;
		}

		isSyncing = true;
		window.sadanalyticsShell.renderSyncStatus(null, 'syncing');
		$manualSyncButton.prop('disabled', true).text(sadanalyticsSettings.i18n.syncing);
		// Cancel is shown immediately (the user needs to see a sync is starting)
		// but held DISABLED until the sadanalytics_start_sync response lands and assigns a
		// job id to THIS run -- the AJAX round trip below is a real window during
		// which sadanalyticsSettings.activeJobId still holds whatever the PREVIOUS run left
		// behind. An enabled-looking Cancel clicked in that window posts the stale
		// id: the server correctly rejects it (cancel_failed), but the run actually
		// starting is never targeted, and the user who clicked Cancel sees a
		// confusing failure while their sync keeps going anyway. Disabling (rather
		// than leaving it clickable-but-a-silent-no-op) is the deliberate choice:
		// the button's state always matches what it can actually do right now.
		// sadanalyticsSettings.activeJobId is also cleared defensively -- cancelSync()
		// already no-ops on a falsy job id, so even a click that somehow reaches
		// the handler before the disable takes effect (e.g. a racing keyboard
		// activation) finds nothing to send rather than a wrong, stale id.
		$cancelSyncButton.prop('disabled', true).show();
		sadanalyticsSettings.activeJobId = 0;
		$syncProgress.show();
		$progressFill.css('width', '0%').removeClass('sadanalytics-is-cancelled sadanalytics-is-failed sadanalytics-is-syncing');
		// Reset the records counter so a second sync in the same page load starts from 0
		// rather than showing the previous run's final total until the new run passes it.
		$('[data-sadanalytics-sync-count]').text('0').removeAttr('data-sadanalytics-count').removeAttr('data-sadanalytics-gen');
		$progressText.text(sadanalyticsSettings.i18n.syncStarting);

		$.ajax({
			url:  sadanalyticsSettings.ajaxUrl,
			type: 'POST',
			data: {
				action: 'sadanalytics_start_sync',
				nonce:  sadanalyticsSettings.nonce
			},
			success: function(response) {
				if (response.success) {
					if ( window.sadanalyticsSyncDriver && window.sadanalyticsSyncDriver.kick ) { window.sadanalyticsSyncDriver.kick(); }
					var jobIds     = (response.data && response.data.job_ids) ? response.data.job_ids : {};
					var activeJobId = 0;
					for (var k in jobIds) {
						if (jobIds.hasOwnProperty(k)) {
							activeJobId = parseInt(jobIds[k], 10) || 0;
							break;
						}
					}
					if (activeJobId > 0) {
						sadanalyticsSettings.activeJobId = activeJobId;
						// Only now does activeJobId genuinely belong to a run the
						// server confirms exists -- safe to let Cancel act on it.
						$cancelSyncButton.prop('disabled', false);
						pollSyncStatus(activeJobId);
					} else {
						syncComplete(false, sadanalyticsSettings.i18n.syncError || 'Sync failed to start.');
					}
				} else {
					syncComplete(false, respMessage(response, sadanalyticsSettings.i18n.syncError));
				}
			},
			error: function(xhr) {
				syncComplete(false, window.sadanalyticsShell.requestMessage(xhr, sadanalyticsSettings.i18n.syncError));
			}
		});
	}

	/**
	 * Poll for sync status every 3 seconds.
	 *
	 * @param {number} jobId
	 */
	function pollSyncStatus(jobId) {
		if (syncPollInterval) {
			clearInterval(syncPollInterval);
			syncPollInterval = null;
		}

		var pollCount = 0;
		var maxPolls  = 200; // 200 × 3 s = 10 min max

		syncPollInterval = setInterval(function() {
			if (++pollCount > maxPolls) {
				clearInterval(syncPollInterval);
				syncPollInterval = null;
				syncComplete(false, sadanalyticsSettings.i18n.syncTimeout || 'Sync timed out.');
				return;
			}

			$.ajax({
				url:  sadanalyticsSettings.ajaxUrl,
				type: 'POST',
				data: {
					action:  'sadanalytics_sync_status',
					nonce:   sadanalyticsSettings.nonce,
					job_id:  jobId
				},
				success: function(response) {
					if (response.success) {
						var data   = response.data;
						// Keep activeJobId aligned with the server's authoritative current
						// job on every tick -- cancelSync() reads sadanalyticsSettings.activeJobId
						// directly (not this poll loop's own jobId closure), so if the
						// tracked run finishes and a NEW one starts underneath (daily cron,
						// a connector re-enable, another admin tab) without refreshing this,
						// Cancel keeps targeting the finished run and silently fails.
						if (data.job_id) {
							sadanalyticsSettings.activeJobId = parseInt(data.job_id, 10) || 0;
						}
						// Normalised to a STRING before any comparison, for the same
						// reason admin-shell.js does it: every SYNC.* member is
						// undefined on a page where the vocabulary failed to
						// localize, so comparing an undefined data.status against
						// them would match the FIRST branch below and report a sync
						// that did not finish as complete. '' matches none of them
						// and falls through to the unknown-status branch.
						var status = ('string' === typeof data.status) ? data.status : '';

						// Membership in the localized in-progress list, which is
						// SadAnalytics_Sync_Job::IN_PROGRESS_STATUSES. Every other status --
						// the terminal three, or no job at all -- means not active.
						var active = SYNC.IN_PROGRESS.indexOf(status) !== -1;

						// Single render path for the fill width + records tween (Task 6's
						// window.sadanalyticsShell.onSyncProgress) so this 3s poller and the ~500ms
						// foreground driver never fight over the same DOM.
						if (window.sadanalyticsShell && window.sadanalyticsShell.onSyncProgress) {
							window.sadanalyticsShell.onSyncProgress({
								active:           active,
								overall_progress: parseInt(data.overall_progress, 10) || 0,
								items_processed:  parseInt(data.items_processed, 10) || 0
							});
						}
						$progressText.text(data.message || sadanalyticsSettings.i18n.syncing);

						if (status === SYNC.COMPLETED) {
							syncComplete(true);
						} else if (status === SYNC.FAILED) {
							// data.message is the server's "Sync failed: {reason}." sentence.
							syncComplete(false, data.message || data.error_message || sadanalyticsSettings.i18n.syncError);
						} else if (status === SYNC.CANCELLED) {
							syncComplete(false, sadanalyticsSettings.i18n.syncCancelled || 'Sync was cancelled.', SYNC.CANCELLED);
						} else if (status === SYNC.PROCESSING) {
							// overall_progress is normally 100 by the processing phase (fetch
							// finishes before the post-sync stages run), and onSyncProgress above
							// already drove the fill. In a mixed multi-provider run it can read a
							// true sub-100 fraction; that honest percentage is fine, so no forced
							// full-width write here.
							$progressText.text(sadanalyticsSettings.i18n.syncStatusProcessing || 'Processing…');
							window.sadanalyticsShell.renderSyncStatus({ status: SYNC.PROCESSING });
						} else if (!active) {
							// Not terminal, not processing, and not in-progress either:
							// an unknown status, or no job at all. `active` was computed
							// above from the same localized list the old pair of !==
							// comparisons spelled out by hand.
							syncComplete(false, sadanalyticsSettings.i18n.syncError || 'Sync ended with unknown status.');
						}
					}
				},
				error: function(xhr) {
					clearInterval(syncPollInterval);
					syncPollInterval = null;
					syncComplete(false, window.sadanalyticsShell.requestMessage(xhr, sadanalyticsSettings.i18n.syncError || 'Network error during sync polling.'));
				}
			});
		}, 3000);
	}

	/**
	 * Cancel a running sync job.
	 * Wires to the Cancel Sync button rendered by PHP.
	 */
	function cancelSync() {
		var jobId = parseInt(sadanalyticsSettings.activeJobId, 10) || 0;

		if (!jobId || !isSyncing) {
			return;
		}

		$cancelSyncButton.prop('disabled', true).text(sadanalyticsSettings.i18n.cancelling || 'Cancelling…');

		$.ajax({
			url:  sadanalyticsSettings.ajaxUrl,
			type: 'POST',
			data: {
				action:  'sadanalytics_cancel_sync',
				nonce:   sadanalyticsSettings.nonce,
				job_id:  jobId
			},
			success: function(response) {
				if (response.success) {
					syncComplete(false, sadanalyticsSettings.i18n.syncCancelled || 'Sync was cancelled.', SYNC.CANCELLED);
				}
			},
			error: function(xhr) {
				// A refusal does not mean the sync goes on: cancel_failed means
				// cancel_run() cancelled nothing, usually because the run had
				// already ended. While this page still tracks the sync, the next
				// status poll overwrites this line; once syncComplete() has run,
				// the line already says how the sync ended, so it is left alone.
				if (isSyncing) {
					$progressText.text(window.sadanalyticsShell.requestMessage(xhr, sadanalyticsSettings.i18n.genericError));
				}
			},
			complete: function() {
				$cancelSyncButton.prop('disabled', false).text(sadanalyticsSettings.i18n.cancelSync || 'Cancel Sync');
			}
		});
	}

	/**
	 * Handle sync completion.
	 *
	 * @param {boolean} success
	 * @param {string}  [message]
	 * @param {string}  [type]
	 */
	function syncComplete(success, message, type) {
		isSyncing = false;

		if (syncPollInterval) {
			clearInterval(syncPollInterval);
			syncPollInterval = null;
		}

		$cancelSyncButton.hide();
		$manualSyncButton.prop('disabled', false).text(sadanalyticsSettings.i18n.syncNow);

		if (success) {
			$progressFill.css('width', '100%').removeClass('sadanalytics-is-syncing');
			$progressText.text(sadanalyticsSettings.i18n.syncComplete);
			window.sadanalyticsShell.renderSyncStatus({
				status:      SYNC.COMPLETED,
				completedAt: window.sadanalyticsShell.nowUtcMysql()
			});
			setTimeout(function() { $syncProgress.fadeOut(); }, 2000);
		} else {
			$progressText.text(message || sadanalyticsSettings.i18n.syncError);
			// `type &&` is load-bearing, not defensive noise. Most of this
			// function's callers pass no type at all, so `type` is undefined --
			// and if the vocabulary failed to localize then SYNC.CANCELLED is
			// undefined too, making `undefined === undefined` TRUE and rendering
			// every failure, timeout and network error as a CANCELLED sync. It
			// cannot suppress a real cancel: the only callers that DO pass a type
			// pass SYNC.CANCELLED, which is never falsy when localized. Same
			// possibly-undefined comparison the pollers above normalise against,
			// missed one function away.
			if (type && type === SYNC.CANCELLED) {
				// removeClass('sadanalytics-is-syncing') so a stale in-flight tick (fast driver or
				// the next poll) can't leave the animated stripe over the cancelled color.
				$progressFill.addClass('sadanalytics-is-cancelled').removeClass('sadanalytics-is-syncing');
				window.sadanalyticsShell.renderSyncStatus({ status: SYNC.CANCELLED });
			} else {
				$progressFill.addClass('sadanalytics-is-failed').removeClass('sadanalytics-is-syncing');
				window.sadanalyticsShell.renderSyncStatus({ status: SYNC.FAILED });
			}
			setTimeout(function() {
				$syncProgress.fadeOut();
			}, 5000);
		}
	}

	/**
	 * Show a temporary inline message below the provider action buttons.
	 *
	 * @param {string} type  'success' | 'error'
	 * @param {string} text  Message text.
	 */
	function showMessage(type, text) {
		var $msg = $('<div>').addClass('sadanalytics-connection-message sadanalytics-' + type).text(text);
		$('.sadanalytics-provider-body .sadanalytics-connection-message').remove();
		$('.sadanalytics-provider-actions').after($msg);

		// Errors stay so the user can read and act on them (e.g. a missing-scope
		// list to fix in the Stripe Dashboard). They are cleared by the next
		// action — each new message removes the previous one — or on reload.
		// Success/info messages auto-dismiss.
		if ('error' !== type) {
			setTimeout(function() {
				$msg.fadeOut(function() { $(this).remove(); });
			}, 5000);
		}
	}

	/**
	 * Safely pull a message from a parsed AJAX response (HTTP 200 success:false).
	 *
	 * Some failure replies arrive with no `data` object; reading `.message`
	 * directly throws and aborts the callback (leaving buttons stuck). Guard it.
	 *
	 * @param {Object} response Parsed JSON response.
	 * @param {string} fallback Generic message when the body has none.
	 * @return {string}
	 */
	function respMessage(response, fallback) {
		if (response && response.data && response.data.message) {
			return response.data.message;
		}
		return fallback;
	}

	// renderSyncStatus + formatSyncDate were relocated to admin-shell.js in
	// Phase 13 M2. Callers in this file now use window.sadanalyticsShell.renderSyncStatus(...).

	// -------------------------------------------------------------------------
	// Connectors tab: enable/disable toggle + preview.
	// -------------------------------------------------------------------------

	/**
	 * Toggle a connector on or off, update its On/Off label, and persist via AJAX.
	 * Delegated so it works after dynamic DOM inserts. A failed request says why
	 * in the save bar's status line, which every tab shows.
	 */
	$( document ).on( 'change', '.sadanalytics-connector-enable', function () {
		var $cb    = $( this );
		var on     = $cb.is( ':checked' );
		var $state = $cb.closest( '.sadanalytics-conn-item' ).find( '.sadanalytics-conn-state' );
		function paint( isOn ) {
			$cb.prop( 'checked', isOn );
			$state.text( isOn ? $state.data( 'on' ) : $state.data( 'off' ) ).toggleClass( 'sadanalytics-is-on', isOn );
		}
		paint( on );
		// One request per switch at a time: the rollback below restores the
		// state from before THIS change, which is the saved state only while
		// no other change of this switch is in flight.
		$cb.prop( 'disabled', true );
		$saveStatus.text( '' ).removeClass( 'sadanalytics-success sadanalytics-error' );
		$.post( sadanalyticsSettings.ajaxUrl, {
			action:    'sadanalytics_connector_toggle',
			nonce:     sadanalyticsSettings.nonce,
			connector: $cb.data( 'connector-id' ),
			enabled:   on ? 1 : 0
		} ).fail( function ( jqXHR ) {
			// Every 4xx comes before anything is saved: handle_connector_toggle()
			// refuses an expired nonce, a lost capability or an unknown connector
			// before set_enabled(), and admin-ajax.php refuses a logged-out
			// session before the handler runs. So a 4xx puts the switch back. A
			// 5xx can come after the save, and a request with no reply may have
			// been saved, so for those the switch stays as set.
			if ( jqXHR.status >= 400 && jqXHR.status < 500 ) {
				paint( ! on );
			}
			$saveStatus.text( window.sadanalyticsShell.requestMessage( jqXHR, sadanalyticsSettings.i18n.genericError ) ).removeClass( 'sadanalytics-success' ).addClass( 'sadanalytics-error' );
		} ).always( function () {
			$cb.prop( 'disabled', false );
		} );
	} );

	/**
	 * Load the connector preview and fill each handling group's table. The group
	 * shells (headings, tooltips, column headers) are server-rendered + translated;
	 * JS only injects the data rows, hides empty groups, and reveals the panel.
	 *
	 * The panel now renders only for a connector whose descriptor declares a
	 * preview (SadAnalytics_Connector_Registry::descriptors()'s has_preview), and
	 * carries that connector's id in data-connector-id so the generic
	 * handle_connector_preview() (class-sadanalytics-ajax-handler.php) knows which
	 * connector's preview_cb to run -- see that method's own docblock.
	 */
	$( function () {
		var $preview = $( '#sadanalytics-connector-preview' );
		if ( ! $preview.length ) { return; }
		var connectorId = $preview.attr( 'data-connector-id' ) || '';
		if ( ! connectorId ) { return; }

		$.post( sadanalyticsSettings.ajaxUrl, {
			action:    'sadanalytics_connector_preview',
			nonce:     sadanalyticsSettings.nonce,
			connector: connectorId
		}, function ( res ) {
			if ( ! res || ! res.success || ! res.data ) { return; }

			var buckets = res.data.buckets || res.data; // tolerate flat or wrapped payload.
			var anyRows = false;

			[ 'offline', 'external', 'unclassified' ].forEach( function ( key ) {
				var rows   = ( buckets && buckets[ key ] ) || [];
				var $group = $preview.find( '.sadanalytics-conn-group[data-bucket="' + key + '"]' );
				var $tbody = $group.find( 'tbody' ).empty();
				if ( ! rows.length ) { $group.prop( 'hidden', true ); return; }

				// r.total arrives pre-formatted (currency symbol, locale separators,
				// correct decimal places) from sadanalytics_format_currency() server-side --
				// each connector's own preview_cb formats it before the generic
				// handle_connector_preview() (class-sadanalytics-ajax-handler.php) returns it.
				rows.forEach( function ( r ) {
					var $tr = $( '<tr>' );
					// PMPro's gateway column can be empty, so this placeholder is
					// reachable and is therefore user-facing copy: it comes from
					// sadanalyticsSettings.i18n like every other string in this file, with
					// the same English fallback idiom. The fallback text is the
					// literal this line used to hard-code, so an untranslated site
					// renders exactly what it rendered before.
					$tr.append( $( '<td>' ).addClass( 'sadanalytics-conn-gw' ).text( r.gateway || ( sadanalyticsSettings.i18n.noGateway || '(none)' ) ) );
					$tr.append( $( '<td>' ).text( r.env || '' ) );
					$tr.append( $( '<td>' ).text( r.status || '' ) );
					$tr.append( $( '<td>' ).addClass( 'sadanalytics-conn-num' ).text( r.n ) );
					$tr.append( $( '<td>' ).addClass( 'sadanalytics-conn-num' ).text( r.total ) );
					$tbody.append( $tr );
				} );
				$group.prop( 'hidden', false );
				anyRows = true;
			} );

			$preview.find( '.sadanalytics-conn-empty' ).prop( 'hidden', anyRows );
			$preview.prop( 'hidden', false );
		} );
	} );

	// Initialize when document is ready.
	$(document).ready(init);

})(jQuery);
