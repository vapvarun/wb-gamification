/**
 * Admin REST utilities - shared by every Tier 0.C-migrated admin page.
 *
 * Exports a single global namespace `window.wbGamAdminRest` with:
 *   - apiFetch(method, path, body, settings) → { ok, status, data }
 *   - toast(message, tone)
 *   - clearChildren(node)
 *   - confirmAction(message) → Promise<boolean>   (a native <dialog> via assets/js/dialog.js)
 *
 * Per-page modules (admin-levels.js, admin-cohort.js, admin-api-keys.js,
 * admin-webhooks.js, admin-badges.js, admin-challenges.js,
 * admin-community-challenges.js, admin-redemption.js, admin-manual-award.js)
 * declare a `wbGamXSettings` localized object containing { restUrl, nonce, i18n }
 * and call wbGamAdminRest.apiFetch( method, path, body, settings ).
 *
 * confirmAction()'s default button labels are translated via the optional
 * `window.wbGamAdminRestI18n` global ({ confirm, cancel }), localized by PHP
 * onto the 'wb-gam-admin-rest-utils' handle on any page whose JS can call
 * confirmAction() without passing its own confirmText/cancelText.
 *
 * @package WB_Gamification
 * @since   1.0.0
 */
( function () {
	'use strict';

	if ( window.wbGamAdminRest ) {
		return;
	}

	// Translated strings shared by every admin page, localized once by
	// SettingsPage::localize_admin_rest_utils(). Read late: a page may localize after load.
	function i18n() {
		return window.wbGamAdminRestI18n || {};
	}

	/**
	 * Surface a transient toast message through the shared renderer (assets/js/toast-core.js).
	 *
	 * This used to build its own DOM with class names the admin stylesheet never styled, so every
	 * "Saved" and "Could not save" landed as bare text at the bottom of the page.
	 *
	 * @param {string} message Body text.
	 * @param {'success'|'error'|'info'} [tone='info'] Visual tone.
	 */
	function toast( message, tone ) {
		tone = tone || 'info';
		window.wbGam.toast( {
			tone: 'error' === tone ? 'danger' : tone,
			title: message,
		} );
	}

	/**
	 * Keep only the first "?" of a URL. On Plain permalinks the REST base is ?rest_route=..., so a
	 * path with its own query ("/members?search=x") would otherwise add a second "?" and break.
	 * The one rule for admin scripts; the front end's assets/js/rest.js applies the same rule
	 * (it loads without this file).
	 *
	 * @param {string} url Joined URL.
	 * @returns {string} URL with every later "?" turned into "&".
	 */
	function joinUrl( url ) {
		const first = url.indexOf( '?' );
		return first < 0 ? url : url.slice( 0, first + 1 ) + url.slice( first + 1 ).replace( /\?/g, '&' );
	}

	/**
	 * REST fetch wrapper with X-WP-Nonce + JSON body + safe response parsing.
	 *
	 * @param {string} method   HTTP verb.
	 * @param {string} path     Path relative to settings.restUrl (e.g. '/levels').
	 * @param {object|null} body  JSON body (omit for GET/DELETE).
	 * @param {{restUrl: string, nonce: string}} settings Page-level localized settings.
	 * @returns {Promise<{ok: boolean, status: number, data: object}>}
	 */
	async function apiFetch( method, path, body, settings ) {
		if ( ! settings || ! settings.restUrl || ! settings.nonce ) {
			return { ok: false, status: 0, data: { message: i18n().notLoaded || 'This screen did not load completely. Reload the page and try again.' } };
		}
		// _locale=user: answer in the admin's own language, as core's apiFetch does. Without it REST
		// replies (field errors included) come back in the site language.
		const url = joinUrl( settings.restUrl.replace( /\/$/, '' ) + path + '?_locale=user' );
		const init = {
			method: method,
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce': settings.nonce,
				'Content-Type': 'application/json',
			},
		};
		if ( body ) {
			init.body = JSON.stringify( body );
		}
		// Abort a hung request so a slow/dead host can never freeze the UI.
		// Default 15s; a page may override via settings.timeoutMs.
		const timeoutMs = ( settings.timeoutMs && settings.timeoutMs > 0 ) ? settings.timeoutMs : 15000;
		if ( typeof AbortSignal !== 'undefined' && AbortSignal.timeout ) {
			init.signal = AbortSignal.timeout( timeoutMs );
		}
		let response;
		try {
			response = await fetch( url, init );
		} catch ( e ) {
			// Network failure (offline, ad-blocker) OR a timeout abort. Surface
			// as a structured result so callers don't special-case rejection.
			const timedOut = e && ( e.name === 'TimeoutError' || e.name === 'AbortError' );
			return {
				ok: false,
				status: 0,
				data: { message: timedOut ? ( i18n().timedOut || 'Request timed out. Please try again.' ) : ( i18n().networkError || 'Network error. Please try again.' ) },
			};
		}
		let data = null;
		try {
			data = await response.json();
		} catch ( e ) {
			data = {};
		}
		return { ok: response.ok, status: response.status, data: data };
	}

	/**
	 * Remove every child node of an element via removeChild loop.
	 *
	 * Avoids assignment-based DOM reset to keep static-analysis tools happy.
	 *
	 * @param {Element} node Container to empty.
	 */
	function clearChildren( node ) {
		while ( node.firstChild ) {
			node.removeChild( node.firstChild );
		}
	}

	/**
	 * Confirm a destructive action via a shared promise-based modal.
	 *
	 * Replaces window.confirm() per admin-ux-rulebook Rule 10 (no native
	 * dialogs in admin). Returns a Promise<boolean> that resolves true on
	 * confirm, false on cancel/Esc/backdrop. Some legacy callers expect a
	 * synchronous boolean - they can `await` the result inside an async
	 * handler, which every Tier 0.C admin handler already is.
	 *
	 * @param {string|{title?: string, message: string, confirmText?: string, cancelText?: string, tone?: 'danger'|'primary'}} prompt
	 * @returns {Promise<boolean>}
	 */
	function confirmAction( prompt ) {
		const opts   = typeof prompt === 'string' ? { message: prompt } : ( prompt || {} );
		// PHP-localized fallback labels (window.wbGamAdminRestI18n), shared by
		// every admin page that enqueues this script - see the wp_localize_script()
		// call attached to the 'wb-gam-admin-rest-utils' handle. Falls back to the
		// English literal only if a page hasn't localized it (or JS ran pre-DOM).
		const g            = i18n();
		const title        = opts.title || '';
		const message      = opts.message || g.areYouSure || 'Are you sure?';
		const confirmText  = opts.confirmText || g.confirm || 'Confirm';
		const cancelText   = opts.cancelText || g.cancel || 'Cancel';
		const tone         = opts.tone === 'primary' ? 'primary' : 'danger';

		return new Promise( function ( resolve ) {
			// The shared dialog shell (popups.css) on a native <dialog> through assets/js/dialog.js:
			// Escape, the focus trap, the inert page behind it and focus-return come from the platform
			// and that one file, not from a second hand-rolled copy here.
			const dialog = document.createElement( 'dialog' );
			dialog.className = 'wb-gam-dialog';
			dialog.setAttribute( 'data-wb-gam-dialog', '' );

			const header = document.createElement( 'div' );
			header.className = 'wb-gam-dialog__header';

			const body = document.createElement( 'div' );
			body.className = 'wb-gam-dialog__body';
			body.id = 'wb-gam-confirm-body';
			body.textContent = message;

			if ( title ) {
				const h = document.createElement( 'h2' );
				h.className = 'wb-gam-dialog__title';
				h.id = 'wb-gam-confirm-title';
				h.textContent = title;
				header.appendChild( h );
				dialog.setAttribute( 'aria-labelledby', h.id );
			} else {
				// No title: the message is the dialog's name, and the header only holds the close.
				dialog.setAttribute( 'aria-labelledby', body.id );
				header.style.justifyContent = 'flex-end';
			}
			dialog.setAttribute( 'aria-describedby', body.id );

			const closeBtn = document.createElement( 'button' );
			closeBtn.type = 'button';
			closeBtn.className = 'wb-gam-close';
			closeBtn.setAttribute( 'aria-label', g.close || 'Close' );
			const x = document.createElement( 'i' );
			x.className = 'icon-x';
			x.setAttribute( 'aria-hidden', 'true' );
			closeBtn.appendChild( x );
			header.appendChild( closeBtn );

			dialog.appendChild( header );
			dialog.appendChild( body );

			const actions = document.createElement( 'div' );
			actions.className = 'wb-gam-dialog__footer';

			const cancelBtn = document.createElement( 'button' );
			cancelBtn.type = 'button';
			cancelBtn.className = 'wb-gam-btn wb-gam-btn--secondary';
			cancelBtn.textContent = cancelText;

			const confirmBtn = document.createElement( 'button' );
			confirmBtn.type = 'button';
			confirmBtn.className = 'wb-gam-btn wb-gam-btn--' + ( 'danger' === tone ? 'danger' : 'primary' );
			confirmBtn.textContent = confirmText;

			// A destructive action starts on Cancel, so a stray Enter or Space never deletes anything.
			( 'danger' === tone ? cancelBtn : confirmBtn ).setAttribute( 'autofocus', '' );

			actions.appendChild( cancelBtn );
			actions.appendChild( confirmBtn );
			dialog.appendChild( actions );
			document.body.appendChild( dialog );

			let result = false;

			closeBtn.addEventListener( 'click', function () { window.wbGam.dialog.close( dialog ); } );
			cancelBtn.addEventListener( 'click', function () { window.wbGam.dialog.close( dialog ); } );
			confirmBtn.addEventListener( 'click', function () {
				result = true;
				window.wbGam.dialog.close( dialog );
			} );

			// Every way of closing (buttons, Escape, backdrop click) ends here.
			dialog.addEventListener( 'close', function () {
				dialog.remove();
				resolve( result );
			} );

			window.wbGam.dialog.bind( dialog );
			window.wbGam.dialog.open( dialog, { initialFocus: '[autofocus]' } );
		} );
	}

	/**
	 * Convenience: surface a server error from a {ok,status,data} result.
	 *
	 * @param {{ok:boolean, status:number, data:object}} result
	 * @param {string} fallback Default text when no `data.message` is present.
	 */
	function toastError( result, fallback ) {
		const data = result && result.data;
		// A rejected field carries its own reason under data.params; the top-level message is only
		// core's "Invalid parameter(s): url".
		const params = data && data.data && data.data.params;
		const fieldMsg = params ? Object.values( params ).find( ( m ) => typeof m === 'string' && m ) : '';
		const msg = fieldMsg || ( data && data.message
			? data.message
			: ( fallback || i18n().failed || 'Request failed.' ) );
		toast( msg, 'error' );
	}

	// <form data-wb-gam-confirm="Question?">: ask before it submits. Nothing listened
	// for the attribute, so Delete on an automation rule went through at once
	// (Basecamp 10556255904). requestSubmit() re-sends with the same button, so the
	// page's own submit handlers still run on the confirmed submit.
	document.addEventListener( 'submit', function ( event ) {
		const form = event.target;
		if ( ! ( form instanceof HTMLFormElement ) || ! form.hasAttribute( 'data-wb-gam-confirm' ) ) {
			return;
		}
		if ( form.dataset.wbGamConfirmed === '1' ) {
			delete form.dataset.wbGamConfirmed;
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		const submitter = event.submitter || null;
		confirmAction( form.getAttribute( 'data-wb-gam-confirm' ) ).then( function ( ok ) {
			if ( ok ) {
				form.dataset.wbGamConfirmed = '1';
				form.requestSubmit( submitter );
			}
		} );
	}, true );

	// Show-once secrets (API keys, webhook secrets): a [data-wb-gam-copy] button copies the
	// <code> in its banner, and [data-wb-gam-banner-dismiss] hides the banner
	// (Basecamp 10556575231, 10556522551).
	document.addEventListener( 'click', function ( event ) {
		const copyBtn = event.target.closest && event.target.closest( '[data-wb-gam-copy]' );
		if ( copyBtn ) {
			const code = copyBtn.closest( '.wbgam-banner' ) && copyBtn.closest( '.wbgam-banner' ).querySelector( 'code' );
			const text = code ? code.textContent : '';
			const done = function () { toast( i18n().copied || 'Copied.', 'success' ); };
			const fail = function () {
				if ( code ) {
					const range = document.createRange();
					range.selectNodeContents( code );
					window.getSelection().removeAllRanges();
					window.getSelection().addRange( range );
				}
				toast( i18n().copyFailed || 'Could not copy. Select the text and copy it yourself.', 'error' );
			};
			if ( text && navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then( done, fail );
			} else {
				fail();
			}
			return;
		}
		const dismiss = event.target.closest && event.target.closest( '[data-wb-gam-banner-dismiss]' );
		if ( dismiss && dismiss.closest( '.wbgam-banner' ) ) {
			dismiss.closest( '.wbgam-banner' ).classList.add( 'wbgam-is-hidden' );
		}
	} );

	// A colour picker shows its hex and, once the admin picks a colour, unticks the "use the
	// theme default" box beside it, so Save keeps the colour they chose (Basecamp 10566182099).
	document.addEventListener( 'input', function ( event ) {
		const picker = event.target;
		if ( ! ( picker instanceof HTMLInputElement ) || 'color' !== picker.type ) {
			return;
		}
		const readout = picker.dataset.wbGamColorReadout && document.getElementById( picker.dataset.wbGamColorReadout );
		if ( readout ) {
			readout.textContent = picker.value;
		}
		const clears = picker.dataset.wbGamColorClears && picker.form && picker.form.elements.namedItem( picker.dataset.wbGamColorClears );
		if ( clears && 'checkbox' === clears.type ) {
			clears.checked = false;
		}
	} );

	/**
	 * Mark a field as invalid: red outline, aria-invalid="true" (never "", which assistive tech
	 * reads as false) and, with a message, a reason right after the field that the field
	 * describes itself with. The one way every admin form shows a field error.
	 *
	 * @param {HTMLElement} field   The field.
	 * @param {string}      [message] Reason to show; omit for the outline only.
	 * @param {{className?: string, alert?: boolean}} [opts] Message class (default wbgam-field-error); alert = announce at once.
	 * @returns {HTMLElement|null} The message element, if any.
	 */
	function markInvalid( field, message, opts ) {
		opts = opts || {};
		field.classList.add( 'wbgam-input--error' );
		field.setAttribute( 'aria-invalid', 'true' );
		if ( ! message ) {
			return null;
		}
		let msg = field.nextElementSibling && field.nextElementSibling.hasAttribute( 'data-wb-gam-field-error' ) ? field.nextElementSibling : null;
		if ( ! msg ) {
			msg = document.createElement( opts.alert ? 'span' : 'p' );
			msg.className = opts.className || 'wbgam-field-error';
			msg.id = 'wbgam-err-' + ( field.name || field.id || String( Date.now() ) ).replace( /[^a-z0-9_-]/gi, '' );
			msg.setAttribute( 'data-wb-gam-field-error', '' );
			if ( opts.alert ) {
				msg.setAttribute( 'role', 'alert' );
			}
			field.insertAdjacentElement( 'afterend', msg );
			field.dataset.wbGamDescribedby = field.getAttribute( 'aria-describedby' ) || '';
			field.setAttribute( 'aria-describedby', ( msg.id + ' ' + field.dataset.wbGamDescribedby ).trim() );
		}
		msg.textContent = message;
		return msg;
	}

	/**
	 * Undo markInvalid(): the outline, aria-invalid, and the reason this helper added.
	 *
	 * @param {HTMLElement} field The field.
	 */
	function clearInvalid( field ) {
		field.classList.remove( 'wbgam-input--error' );
		field.removeAttribute( 'aria-invalid' );
		const msg = field.nextElementSibling;
		if ( msg && msg.hasAttribute( 'data-wb-gam-field-error' ) ) {
			msg.remove();
			if ( field.dataset.wbGamDescribedby ) {
				field.setAttribute( 'aria-describedby', field.dataset.wbGamDescribedby );
			} else {
				field.removeAttribute( 'aria-describedby' );
			}
			delete field.dataset.wbGamDescribedby;
		}
	}

	window.wbGamAdminRest = {
		apiFetch: apiFetch,
		joinUrl: joinUrl,
		markInvalid: markInvalid,
		clearInvalid: clearInvalid,
		toast: toast,
		toastError: toastError,
		clearChildren: clearChildren,
		confirmAction: confirmAction,
	};
} )();
