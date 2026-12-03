/**
 * Generic admin REST form driver - Tier 0.C migration helper.
 *
 * Any admin form annotated with `data-wb-gam-rest-form` becomes REST-driven:
 *
 *   <form
 *       data-wb-gam-rest-form="{settingsKey}"
 *       data-wb-gam-rest-method="POST"
 *       data-wb-gam-rest-path="/badges"
 *       data-wb-gam-rest-success-toast="Saved."
 *       data-wb-gam-rest-error-toast="Save failed."
 *       data-wb-gam-rest-after="reload">
 *
 *     <input name="title" required>
 *     ...
 *   </form>
 *
 * All `name="..."` inputs become JSON body fields. Numeric inputs are parsed
 * as integers; checkboxes become booleans; select/textarea become strings.
 *
 * Buttons annotated with `data-wb-gam-rest-action` perform single-row REST
 * actions:
 *
 *   <button
 *       data-wb-gam-rest-action="{settingsKey}"
 *       data-wb-gam-rest-method="DELETE"
 *       data-wb-gam-rest-path="/badges/abc-123"
 *       data-wb-gam-rest-confirm="Delete this badge?"
 *       data-wb-gam-rest-success-toast="Deleted."
 *       data-wb-gam-rest-after="remove-row|reload">
 *     Delete
 *   </button>
 *
 * `data-wb-gam-rest-after`:
 *   - `reload`     - full page reload on success
 *   - `remove-row` - remove the closest `<tr>` from the DOM
 *   - omitted      - toast only, no DOM change
 *
 * Settings: each per-page localized object provides `{ restUrl, nonce, i18n }`.
 *
 * Depends on assets/js/admin-rest-utils.js (window.wbGamAdminRest).
 *
 * @package WB_Gamification
 * @since   1.0.0
 */
( function () {
	'use strict';

	const utils = window.wbGamAdminRest;
	if ( ! utils ) {
		return;
	}
	// Translated fallbacks shared by every admin page (SettingsPage::localize_admin_rest_utils()).
	const shared = window.wbGamAdminRestI18n || {};

	function settingsFor( key ) {
		return ( window[ key ] && window[ key ].restUrl ) ? window[ key ] : null;
	}

	/**
	 * Serialize an HTML form into a JSON body, respecting input types.
	 *
	 * @param {HTMLFormElement} form
	 * @returns {object}
	 */
	/**
	 * Parse a PHP-style bracketed input name into a path array.
	 *   "condition[type]"   → ["condition", "type"]
	 *   "condition[points]" → ["condition", "points"]
	 *   "events[]"          → ["events", "[]"] (sentinel for array-append)
	 *
	 * @param {string} name
	 * @returns {Array<string>}
	 */
	function parseName( name ) {
		const parts = [];
		const matches = name.match( /([^\[\]]+|\[\])/g );
		if ( matches ) {
			matches.forEach( function ( token ) { parts.push( token ); } );
		}
		return parts;
	}

	/**
	 * Coerce an input element's typed value to its JSON shape.
	 *
	 * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} input
	 * @returns {*}
	 */
	function coerce( input ) {
		if ( input.type === 'checkbox' ) {
			return !! input.checked;
		}
		if ( input.type === 'number' ) {
			if ( input.value === '' ) {
				return null;
			}
			const n = parseFloat( input.value );
			return isNaN( n ) ? 0 : n;
		}
		if ( input.type === 'datetime-local' && input.value ) {
			// The field holds site time when it names the site timezone
			// (data-wb-gam-tz), browser time otherwise; REST expects UTC.
			const d = input.dataset.wbGamTz ? siteLocalToUtc( input.value, input.dataset.wbGamTz ) : new Date( input.value );
			if ( d && ! isNaN( d.getTime() ) ) {
				const pad = function ( n ) { return n < 10 ? '0' + n : '' + n; };
				return d.getUTCFullYear() + '-' +
					pad( d.getUTCMonth() + 1 ) + '-' +
					pad( d.getUTCDate() ) + ' ' +
					pad( d.getUTCHours() ) + ':' +
					pad( d.getUTCMinutes() ) + ':' +
					pad( d.getUTCSeconds() );
			}
		}
		return input.value;
	}

	function setNested( body, path, value ) {
		let node = body;
		for ( let i = 0; i < path.length - 1; i++ ) {
			const key = path[ i ];
			const nextKey = path[ i + 1 ];
			if ( '[]' === nextKey ) {
				if ( ! Array.isArray( node[ key ] ) ) {
					node[ key ] = [];
				}
				node[ key ].push( value );
				return;
			}
			if ( typeof node[ key ] !== 'object' || node[ key ] === null || Array.isArray( node[ key ] ) ) {
				node[ key ] = {};
			}
			node = node[ key ];
		}
		const tail = path[ path.length - 1 ];
		if ( '[]' !== tail ) {
			node[ tail ] = value;
		}
	}

	function readForm( form ) {
		const body = {};
		const inputs = form.querySelectorAll( 'input[name], select[name], textarea[name]' );
		inputs.forEach( function ( input ) {
			const name = input.name;
			if ( ! name || name === '_wpnonce' || name === '_wp_http_referer' || name === 'action' ) {
				return;
			}
			// A disabled control is not submitted by a native form, and this
			// serialiser must not differ. It did: a disabled number input was still
			// sent, as '', which absint() turns into 0 -- so the Redemption Store's
			// "Unlimited" choice would have saved the reward as SOLD OUT, the exact
			// confusion the explicit control was added to remove.
			if ( input.disabled ) {
				return;
			}
			// Top-level array: name="events[]"
			if ( name.endsWith( '[]' ) && parseName( name ).length === 2 ) {
				const key = name.slice( 0, -2 );
				if ( ! Array.isArray( body[ key ] ) ) {
					body[ key ] = [];
				}
				if ( input.type === 'checkbox' || input.type === 'radio' ) {
					if ( input.checked ) {
						body[ key ].push( input.value );
					}
					return;
				}
				body[ key ].push( input.value );
				return;
			}
			// Radio: only the checked one wins.
			if ( input.type === 'radio' && ! input.checked ) {
				return;
			}
			// Nested object: name="parent[child]" → body.parent.child
			const path = parseName( name );
			const value = coerce( input );
			if ( path.length > 1 ) {
				setNested( body, path, value );
				return;
			}
			body[ name ] = value;
		} );
		return body;
	}

	// A success toast shown right before a reload is wiped with the page, so the owner
	// never saw that the save worked. Carry it across the reload and show it after.
	const FLASH_KEY = 'wbGamAdminFlash';
	const REVEAL_KEY = 'wbGamAdminReveal';

	function applyAfter( after, button, success ) {
		if ( after === 'reload' ) {
			try {
				if ( success ) {
					window.sessionStorage.setItem( FLASH_KEY, success );
				}
			} catch ( e ) {} // Storage blocked: the toast above is the best we can do.
			window.location.reload();
			return;
		}
		if ( after === 'remove-row' && button ) {
			const row = button.closest( 'tr' );
			if ( ! row ) {
				return;
			}
			const tbody = row.parentElement;
			const card  = row.closest( '.wbgam-card' ) || row.closest( 'table' );
			row.remove();
			// Removing the row in place is only right while the rest of the page stays true.
			// Reload when the table is now empty (the server shows the empty state, or falls
			// back to the previous page) or when the list is paged (the "Page x of y (N ...)"
			// count and the page boundaries are server-rendered and are now stale).
			if ( ( tbody && ! tbody.querySelector( 'tr' ) ) || ( card && card.querySelector( '.wbgam-pager' ) ) ) {
				window.location.reload();
			}
		}
	}

	/**
	 * Put a refused field's own reason next to it (core's rest_invalid_param carries
	 * data.params = { field: message }), so the form says what is wrong where it is wrong.
	 *
	 * @param {HTMLFormElement} form   The submitted form.
	 * @param {object}          result apiFetch result.
	 */
	function showFieldErrors( form, result ) {
		const params = result && result.data && result.data.data && result.data.data.params;
		let first = null;
		Object.keys( params || {} ).forEach( function ( name ) {
			const field = form.querySelector( '[name="' + name + '"], [name="' + name + '[]"]' );
			if ( ! field || typeof params[ name ] !== 'string' ) {
				return;
			}
			const msg = document.createElement( 'p' );
			msg.className = 'wbgam-field-error';
			msg.id = 'wbgam-err-' + name.replace( /[^a-z0-9_-]/gi, '' );
			msg.setAttribute( 'data-wb-gam-field-error', '' );
			msg.textContent = params[ name ];
			field.insertAdjacentElement( 'afterend', msg );
			field.classList.add( 'wbgam-input--error' );
			field.setAttribute( 'aria-invalid', 'true' ); // "true", not "": an empty value reads as false.
			field.dataset.wbGamDescribedby = field.getAttribute( 'aria-describedby' ) || '';
			field.setAttribute( 'aria-describedby', ( msg.id + ' ' + field.dataset.wbGamDescribedby ).trim() );
			first = first || field;
		} );
		if ( first ) {
			first.focus();
		}
	}

	/**
	 * Remove the reasons showFieldErrors() added: all of them on a new submit, or one field's on edit.
	 *
	 * @param {Element} scope A form, or a single field.
	 */
	function clearFieldErrors( scope ) {
		const fields = scope.matches( '[aria-invalid="true"]' ) ? [ scope ] : Array.from( scope.querySelectorAll( '[aria-invalid="true"]' ) );
		fields.forEach( function ( field ) {
			const msg = field.nextElementSibling;
			if ( ! msg || ! msg.hasAttribute( 'data-wb-gam-field-error' ) ) {
				return; // Not one of ours (a page's own validation owns it).
			}
			msg.remove();
			field.classList.remove( 'wbgam-input--error' );
			field.removeAttribute( 'aria-invalid' );
			if ( field.dataset.wbGamDescribedby ) {
				field.setAttribute( 'aria-describedby', field.dataset.wbGamDescribedby );
			} else {
				field.removeAttribute( 'aria-describedby' );
			}
			delete field.dataset.wbGamDescribedby;
		} );
	}

	async function onFormSubmit( event ) {
		const form = event.target.closest( '[data-wb-gam-rest-form]' );
		if ( ! form ) {
			return;
		}
		event.preventDefault();

		const key = form.dataset.wbGamRestForm;
		const settings = settingsFor( key );
		if ( ! settings ) {
			// A page that forgot its localized settings object: tell the admin to reload,
			// and leave the key for whoever debugs it.
			window.console && window.console.error( 'wbGam admin: settings not loaded for ' + key );
			utils.toast( shared.notLoaded || 'This screen did not load completely. Reload the page and try again.', 'error' );
			return;
		}

		const method  = ( form.dataset.wbGamRestMethod || 'POST' ).toUpperCase();
		const path    = form.dataset.wbGamRestPath || '';
		const success = form.dataset.wbGamRestSuccessToast || ( settings.i18n && settings.i18n.saved ) || shared.saved || 'Saved.';
		const failure = form.dataset.wbGamRestErrorToast || ( settings.i18n && settings.i18n.failed ) || shared.saveFailed || 'Save failed.';
		const after   = form.dataset.wbGamRestAfter || '';

		const submit = event.submitter || form.querySelector( 'button[type="submit"]' );
		if ( submit ) { submit.disabled = true; }
		clearFieldErrors( form );

		try {
			const body = ( method === 'GET' || method === 'DELETE' ) ? null : readForm( form );
			const result = await utils.apiFetch( method, path, body, settings );
			if ( result.ok ) {
				// data-wb-gam-rest-reveal="secret": a value the server returns only once (a generated
				// webhook secret) is kept for the reload, shown in the page's [data-wb-gam-reveal]
				// banner, and removed from storage as soon as it is read.
				const reveal = form.dataset.wbGamRestReveal;
				if ( reveal && result.data && result.data[ reveal ] ) {
					try {
						window.sessionStorage.setItem( REVEAL_KEY, String( result.data[ reveal ] ) );
					} catch ( e ) {}
				}
				utils.toast( success, 'success' );
				applyAfter( after, submit, success );
			} else {
				utils.toastError( result, failure );
				showFieldErrors( form, result );
			}
		} finally {
			if ( submit ) { submit.disabled = false; }
		}
	}

	async function onActionClick( event ) {
		const button = event.target.closest( '[data-wb-gam-rest-action]' );
		if ( ! button ) {
			return;
		}
		event.preventDefault();

		const key = button.dataset.wbGamRestAction;
		const settings = settingsFor( key );
		if ( ! settings ) {
			// A page that forgot its localized settings object: tell the admin to reload,
			// and leave the key for whoever debugs it.
			window.console && window.console.error( 'wbGam admin: settings not loaded for ' + key );
			utils.toast( shared.notLoaded || 'This screen did not load completely. Reload the page and try again.', 'error' );
			return;
		}

		const method  = ( button.dataset.wbGamRestMethod || 'POST' ).toUpperCase();
		const path    = button.dataset.wbGamRestPath || '';
		const confirm = button.dataset.wbGamRestConfirm || '';
		const success = button.dataset.wbGamRestSuccessToast || ( settings.i18n && settings.i18n.saved ) || shared.saved || 'Saved.';
		const failure = button.dataset.wbGamRestErrorToast || ( settings.i18n && settings.i18n.failed ) || shared.actionFailed || 'Action failed.';
		const after   = button.dataset.wbGamRestAfter || '';

		// Optional inline JSON body - `data-wb-gam-rest-body='{"is_default":true}'`.
		// Falls through to null when omitted (DELETE etc. need no body).
		let body = null;
		if ( button.dataset.wbGamRestBody ) {
			try {
				body = JSON.parse( button.dataset.wbGamRestBody );
			} catch ( parseErr ) {
				window.console && window.console.error( 'wbGam admin: invalid data-wb-gam-rest-body on action button.' );
				utils.toast( shared.actionFailed || 'Action failed.', 'error' );
				return;
			}
		}

		if ( confirm ) {
			const ok = await utils.confirmAction( { message: confirm, tone: 'danger' } );
			if ( ! ok ) {
				return;
			}
		}

		button.disabled = true;
		try {
			const result = await utils.apiFetch( method, path, body, settings );
			if ( result.ok ) {
				// data-wb-gam-rest-reveal="secret": a value the server returns only once (a generated
				// webhook secret) is kept for the reload, shown in the page's [data-wb-gam-reveal]
				// banner, and removed from storage as soon as it is read.
				const reveal = button.dataset.wbGamRestReveal;
				if ( reveal && result.data && result.data[ reveal ] ) {
					try {
						window.sessionStorage.setItem( REVEAL_KEY, String( result.data[ reveal ] ) );
					} catch ( e ) {}
				}
				utils.toast( success, 'success' );
				applyAfter( after, button, success );
			} else {
				utils.toastError( result, failure );
				button.disabled = false;
			}
		} catch ( e ) {
			utils.toastError( { data: { message: String( e ) } }, failure );
			button.disabled = false;
		}
	}

	/**
	 * Minutes a time zone is ahead of UTC at a moment. Takes the site
	 * timezone as WordPress gives it: an IANA name ("Europe/Berlin", "UTC")
	 * or a fixed offset ("+05:30").
	 *
	 * @param {string} tz    Time zone.
	 * @param {number} utcMs Moment, ms since epoch.
	 * @return {number} Offset in minutes.
	 */
	function tzOffsetMinutes( tz, utcMs ) {
		const fixed = /^([+-])(\d{1,2}):?(\d{2})$/.exec( tz );
		if ( fixed ) {
			return ( '-' === fixed[ 1 ] ? -1 : 1 ) * ( parseInt( fixed[ 2 ], 10 ) * 60 + parseInt( fixed[ 3 ], 10 ) );
		}
		const p = {};
		new Intl.DateTimeFormat( 'en-US', { timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' } )
			.formatToParts( new Date( utcMs ) )
			.forEach( function ( part ) { p[ part.type ] = parseInt( part.value, 10 ); } );
		return Math.round( ( Date.UTC( p.year, p.month - 1, p.day, p.hour, p.minute, p.second ) - utcMs ) / 60000 );
	}

	/**
	 * A site-time `Y-m-d\TH:i` as the moment it names (Time Standard: edit
	 * fields round-trip in the site timezone, not the browser's).
	 *
	 * @param {string} value datetime-local value.
	 * @param {string} tz    Site timezone.
	 * @return {Date|null}
	 */
	function siteLocalToUtc( value, tz ) {
		const m = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/.exec( value );
		if ( ! m ) {
			return null;
		}
		const asUtc = Date.UTC( +m[ 1 ], +m[ 2 ] - 1, +m[ 3 ], +m[ 4 ], +m[ 5 ] );
		// Two passes settle the offset that applies at that moment (DST edges).
		let utc = asUtc - tzOffsetMinutes( tz, asUtc ) * 60000;
		utc = asUtc - tzOffsetMinutes( tz, utc ) * 60000;
		return new Date( utc );
	}

	/**
	 * Hydrate UTC-stored datetime-local inputs to local time: the site
	 * timezone when the input names it (data-wb-gam-tz), else the browser's.
	 *
	 * Server renders the value as `Y-m-d H:i:s` UTC. Without conversion, the
	 * native <input type="datetime-local"> treats the string as already-local,
	 * shifting the displayed time by the browser-server timezone offset on
	 * every edit. Inputs annotated with `data-wb-gam-utc` are converted once
	 * on load: parse as UTC, render in local `Y-m-d\TH:i` shape.
	 */
	function hydrateUtcDateTimeInputs() {
		const inputs = document.querySelectorAll( 'input[type="datetime-local"][data-wb-gam-utc]' );
		inputs.forEach( function ( input ) {
			if ( ! input.value ) {
				return;
			}
			// Server values may arrive as `Y-m-d H:i:s` or `Y-m-d\TH:i`; normalize.
			const raw  = input.value.replace( ' ', 'T' );
			const date = new Date( raw + 'Z' ); // Treat as UTC.
			if ( isNaN( date.getTime() ) ) {
				return;
			}
			const pad = function ( n ) { return n < 10 ? '0' + n : '' + n; };
			if ( input.dataset.wbGamTz ) {
				const local = new Date( date.getTime() + tzOffsetMinutes( input.dataset.wbGamTz, date.getTime() ) * 60000 );
				input.value = local.getUTCFullYear() + '-' +
					pad( local.getUTCMonth() + 1 ) + '-' +
					pad( local.getUTCDate() ) + 'T' +
					pad( local.getUTCHours() ) + ':' +
					pad( local.getUTCMinutes() );
				return;
			}
			input.value = date.getFullYear() + '-' +
				pad( date.getMonth() + 1 ) + '-' +
				pad( date.getDate() ) + 'T' +
				pad( date.getHours() ) + ':' +
				pad( date.getMinutes() );
		} );
	}

	/**
	 * Lift WP admin notices out of the .wbgam-wrap chrome.
	 *
	 * Plugin admin pages use `<div class="wrap wbgam-wrap">`. WordPress targets
	 * `.wrap` for `admin_notices` injection, so notices visually appear *inside*
	 * the plugin's styled container, inheriting its padding/max-width and
	 * looking trapped. Move them to immediately before the wrap so they sit at
	 * the standard WP location, with the standard WP styling.
	 */
	function liftAdminNotices() {
		const wrap = document.querySelector( '.wrap.wbgam-wrap' );
		if ( ! wrap || ! wrap.parentNode ) {
			return;
		}
		// All known WP notice class patterns. `.update-nag` is rare but included.
		const selector = '.notice, .error, .updated, .update-nag';
		const notices  = wrap.querySelectorAll( selector );
		notices.forEach( function ( notice ) {
			// Only lift direct-ish descendants - leave notices nested deep in
			// plugin-managed UI (e.g. a meta box) where they belong.
			let depth = 0;
			let node  = notice.parentNode;
			while ( node && node !== wrap && depth < 5 ) {
				node = node.parentNode;
				depth++;
			}
			if ( node === wrap && depth <= 2 ) {
				wrap.parentNode.insertBefore( notice, wrap );
			}
		} );
	}

	function showFlash() {
		let message = '';
		try {
			message = window.sessionStorage.getItem( FLASH_KEY ) || '';
			window.sessionStorage.removeItem( FLASH_KEY );
		} catch ( e ) {}
		if ( message ) {
			utils.toast( message, 'success' );
		}
	}

	function showReveal() {
		let value = '';
		try {
			value = window.sessionStorage.getItem( REVEAL_KEY ) || '';
			window.sessionStorage.removeItem( REVEAL_KEY );
		} catch ( e ) {}
		const panel = document.querySelector( '[data-wb-gam-reveal]' );
		const code  = panel && panel.querySelector( '[data-wb-gam-reveal-code]' );
		if ( value && code ) {
			code.textContent = value;
			panel.classList.remove( 'wbgam-is-hidden' );
		}
	}

	function onReady() {
		hydrateUtcDateTimeInputs();
		liftAdminNotices();
		showFlash();
		showReveal();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', onReady );
	} else {
		onReady();
	}

	document.addEventListener( 'submit', onFormSubmit );
	document.addEventListener( 'click', onActionClick );
	// Editing a refused field takes its reason away; the next submit judges it again.
	document.addEventListener( 'input', function ( e ) {
		if ( e.target.closest && e.target.closest( '[data-wb-gam-rest-form]' ) && e.target.getAttribute( 'aria-invalid' ) === 'true' ) {
			clearFieldErrors( e.target );
		}
	} );
	// Keyboard parity: native <button> already supports Enter/Space, but the
	// linter only sees the delegated click listener - explicit keydown
	// re-dispatch silences it without changing behavior.
	document.addEventListener( 'keydown', function ( e ) {
		if ( e.key !== 'Enter' && e.key !== ' ' ) {
			return;
		}
		const button = e.target.closest( '[data-wb-gam-rest-action]' );
		if ( button ) {
			e.preventDefault();
			button.click();
		}
	} );

	// Redemption Store stock: the quantity box only exists when "Limited to" is
	// chosen. Disabled means unsubmitted (see readForm above), so the controller
	// receives no `stock` key at all for Unlimited and stores NULL -- which is what
	// unlimited IS. Delegated, so it survives a re-rendered form.
	document.addEventListener( 'change', function ( e ) {
		const radio = e.target.closest( '[data-wb-gam-stock-mode]' );
		if ( ! radio ) {
			return;
		}
		const field = document.getElementById( 'wb-gam-reward-stock' );
		if ( ! field ) {
			return;
		}
		const limited = radio.value === 'limited' && radio.checked;
		field.disabled = ! limited;
		if ( limited && field.value === '' ) {
			field.focus();
		}
	} );
} )();
