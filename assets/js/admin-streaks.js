/**
 * WB Gamification - Streaks moderation actions.
 *
 * The roster table is server-rendered (src/Admin/StreaksPage.php); this script
 * wires the per-row Adjust / Reset buttons to the write REST endpoints
 * (POST / DELETE /members/{id}/streak) through the shared admin REST wrapper.
 *
 * Uses an inline editor (a small in-row form) rather than native
 * prompt()/confirm() so the flow is accessible, keyboard-operable, and matches
 * the plugin's no-native-dialog rule. Each action is audited server-side.
 *
 * @package WBGamification
 * @since   1.6.2
 */
( function () {
	'use strict';

	var cfg  = window.wbGamStreaks;
	var rest = window.wbGamAdminRest;
	if ( ! cfg || ! rest ) {
		return;
	}
	var i18n = cfg.i18n || {};

	/**
	 * The member id for a row.
	 *
	 * @param {HTMLElement} el Element inside the row.
	 * @return {number} User ID, or 0.
	 */
	function rowUserId( el ) {
		var tr = el.closest( 'tr[data-user-id]' );
		return tr ? parseInt( tr.getAttribute( 'data-user-id' ), 10 ) || 0 : 0;
	}

	/**
	 * Redraw the row from the row the server saved: current, longest, last
	 * active and grace (Basecamp 10560854335: only current was redrawn, so
	 * longest, last active and grace showed stale values until a reload).
	 *
	 * @param {HTMLElement} tr  Row element.
	 * @param {Object}      row { current_streak, longest_streak, last_active, grace_used }.
	 */
	function updateRow( tr, row ) {
		var set = function ( col, text ) {
			var cell = tr.querySelector( '[data-col="' + col + '"]' );
			if ( cell ) {
				cell.textContent = text;
			}
		};
		set( 'current', String( row.current_streak ) );
		if ( undefined !== row.longest_streak ) {
			set( 'longest', String( row.longest_streak ) );
		}
		set( 'last', row.last_active ? String( row.last_active ) : '-' );
		var grace = tr.querySelector( '[data-col="grace"]' );
		if ( grace ) {
			var badge = document.createElement( 'span' );
			badge.className   = row.grace_used ? 'wbgam-badge wbgam-badge--warning' : 'wbgam-badge';
			badge.textContent = row.grace_used ? ( i18n.graceUsed || 'Used' ) : ( i18n.graceFree || 'Available' );
			grace.replaceChildren( badge );
		}
		var adjustBtn = tr.querySelector( '.wb-gam-streak-adjust' );
		if ( adjustBtn ) {
			adjustBtn.setAttribute( 'data-current', String( row.current_streak ) );
		}
	}

	/**
	 * Remove any open inline editor and restore the action buttons.
	 *
	 * @param {HTMLElement} tr Row element.
	 */
	function closeEditor( tr ) {
		var editor = tr.querySelector( '.wb-gam-streak-editor' );
		if ( editor ) {
			editor.remove();
		}
		var actions = tr.querySelector( '.wb-gam-streaks-table__actions' );
		if ( actions ) {
			actions.hidden = false;
		}
	}

	/**
	 * Build a labelled input.
	 *
	 * @param {string} type        Input type.
	 * @param {string} label       Accessible label.
	 * @param {string} value       Initial value.
	 * @param {object} [attrs]     Extra attributes (min, placeholder…).
	 * @return {HTMLInputElement}
	 */
	function makeInput( type, label, value, attrs ) {
		var input = document.createElement( 'input' );
		input.type = type;
		input.className = 'wbgam-input wb-gam-streak-editor__field';
		input.value = value;
		input.setAttribute( 'aria-label', label );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( k ) {
				input.setAttribute( k, attrs[ k ] );
			} );
		}
		return input;
	}

	/**
	 * Open an inline editor in the actions cell.
	 *
	 * @param {HTMLElement} tr      Row.
	 * @param {string}      mode    'adjust' | 'reset'.
	 * @param {number}      current Current streak (for the adjust prefill).
	 */
	function openEditor( tr, mode, current ) {
		closeEditor( tr );
		var actions = tr.querySelector( '.wb-gam-streaks-table__actions' );
		if ( ! actions ) {
			return;
		}
		actions.hidden = true;

		var box = document.createElement( 'div' );
		box.className = 'wb-gam-streak-editor';
		box.setAttribute( 'role', 'group' );

		var valueInput = null;
		if ( 'adjust' === mode ) {
			valueInput = makeInput( 'number', i18n.adjustPrompt || 'New current streak (days)', String( current ), { min: '0', step: '1' } );
			box.appendChild( valueInput );
		} else {
			var note = document.createElement( 'span' );
			note.className = 'wb-gam-streak-editor__note';
			note.textContent = i18n.resetConfirm || 'Reset this streak to 0?';
			box.appendChild( note );
		}

		var reasonInput = makeInput( 'text', i18n.reasonPrompt || 'Reason', '', { placeholder: i18n.reasonHint || 'Reason for the change' } );
		box.appendChild( reasonInput );

		var save = document.createElement( 'button' );
		save.type = 'button';
		save.className = 'button button-small button-primary wb-gam-streak-editor__save';
		save.textContent = ( 'adjust' === mode ) ? ( i18n.save || 'Save' ) : ( i18n.confirmReset || 'Confirm reset' );

		var cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'button button-small wb-gam-streak-editor__cancel';
		cancel.textContent = i18n.cancel || 'Cancel';

		box.appendChild( save );
		box.appendChild( cancel );
		actions.parentNode.appendChild( box );

		( valueInput || reasonInput ).focus();

		cancel.addEventListener( 'click', function () {
			closeEditor( tr );
		} );
		box.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key ) {
				closeEditor( tr );
			}
		} );
		save.addEventListener( 'click', function () {
			submit( tr, mode, valueInput, reasonInput, save );
		} );
	}

	/**
	 * Send the write request and update the row.
	 *
	 * @param {HTMLElement}       tr          Row.
	 * @param {string}            mode        'adjust' | 'reset'.
	 * @param {HTMLInputElement?} valueInput  Number field (adjust only).
	 * @param {HTMLInputElement}  reasonInput Reason field.
	 * @param {HTMLElement}       save        Save button (busy state).
	 */
	async function submit( tr, mode, valueInput, reasonInput, save ) {
		var id = rowUserId( tr );
		if ( ! id ) {
			return;
		}
		var reason = reasonInput.value || '';
		var res;

		save.disabled = true;
		save.setAttribute( 'aria-busy', 'true' );

		if ( 'adjust' === mode ) {
			var next = parseInt( valueInput.value, 10 );
			if ( isNaN( next ) || next < 0 ) {
				save.disabled = false;
				save.removeAttribute( 'aria-busy' );
				valueInput.focus();
				return;
			}
			res = await rest.apiFetch( 'POST', '/members/' + id + '/streak', { current_streak: next, reason: reason }, cfg );
		} else {
			res = await rest.apiFetch( 'DELETE', '/members/' + id + '/streak', { reason: reason }, cfg );
		}

		save.disabled = false;
		save.removeAttribute( 'aria-busy' );

		if ( res.ok && res.data ) {
			updateRow( tr, res.data );
			closeEditor( tr );
			var histBtn = tr.querySelector( '.wb-gam-streak-history[aria-expanded="true"]' );
			if ( histBtn ) {
				toggleHistory( tr, histBtn ); // Close, then reopen with the new entry.
				toggleHistory( tr, histBtn );
			}
			rest.toast && rest.toast( ( 'adjust' === mode ) ? ( i18n.adjusted || 'Streak updated.' ) : ( i18n.reset || 'Streak reset.' ), 'success' );
		} else {
			rest.toast && rest.toast( ( res.data && res.data.message ) || i18n.failed || 'Action failed.', 'error' );
		}
	}

	document.addEventListener( 'click', function ( e ) {
		if ( ! e.target.closest ) {
			return;
		}
		var adjust = e.target.closest( '.wb-gam-streak-adjust' );
		if ( adjust ) {
			e.preventDefault();
			openEditor( adjust.closest( 'tr[data-user-id]' ), 'adjust', parseInt( adjust.getAttribute( 'data-current' ), 10 ) || 0 );
			return;
		}
		var reset = e.target.closest( '.wb-gam-streak-reset' );
		if ( reset ) {
			e.preventDefault();
			openEditor( reset.closest( 'tr[data-user-id]' ), 'reset', 0 );
			return;
		}
		var history = e.target.closest( '.wb-gam-streak-history' );
		if ( history ) {
			e.preventDefault();
			toggleHistory( history.closest( 'tr[data-user-id]' ), history );
		}
	} );

	/**
	 * Format a UTC 'Y-m-d H:i:s' in the site time zone.
	 *
	 * @param {string} utc Stored UTC time.
	 * @return {string} Local date and time.
	 */
	function localTime( utc ) {
		var d = new Date( String( utc ).replace( ' ', 'T' ) + 'Z' );
		try {
			return new Intl.DateTimeFormat( undefined, { timeZone: cfg.timeZone || 'UTC', dateStyle: 'medium', timeStyle: 'short' } ).format( d );
		} catch ( err ) {
			return String( utc );
		}
	}

	/**
	 * Show or hide a member's streak history (admin adjust and reset events)
	 * in a row under theirs. Reads GET /members/{id}/events filtered to the
	 * two streak event types.
	 *
	 * @param {HTMLElement} tr  Member row.
	 * @param {HTMLElement} btn History button.
	 */
	async function toggleHistory( tr, btn ) {
		var open = tr.nextElementSibling;
		if ( open && open.classList.contains( 'wb-gam-streak-history-row' ) ) {
			open.remove();
			btn.setAttribute( 'aria-expanded', 'false' );
			return;
		}
		var id   = rowUserId( tr );
		var row  = document.createElement( 'tr' );
		var cell = document.createElement( 'td' );
		row.className = 'wb-gam-streak-history-row';
		cell.colSpan  = tr.children.length;
		cell.setAttribute( 'aria-busy', 'true' );
		cell.textContent = i18n.loading || 'Loading…';
		row.appendChild( cell );
		tr.after( row );
		btn.setAttribute( 'aria-expanded', 'true' );

		var res = await rest.apiFetch( 'GET', '/members/' + id + '/events?action=streak_adjusted,streak_reset&per_page=20', null, cfg );
		cell.removeAttribute( 'aria-busy' );
		cell.replaceChildren();

		// The table scrolls sideways on narrow screens; keep the history inside the visible part.
		var panel  = document.createElement( 'div' );
		var scroll = tr.closest( '.wbgam-table-scroll' );
		panel.className = 'wb-gam-streak-history__panel';
		if ( scroll ) {
			panel.style.maxWidth = ( scroll.clientWidth - 32 ) + 'px';
		}
		cell.appendChild( panel );
		cell = panel;

		var title = document.createElement( 'strong' );
		title.className   = 'wb-gam-streak-history__title';
		title.textContent = i18n.history || 'Streak history';
		cell.appendChild( title );

		if ( ! res.ok ) {
			var err = document.createElement( 'p' );
			err.textContent = ( res.data && res.data.message ) || i18n.failed || 'Action failed.';
			cell.appendChild( err );
			return;
		}
		var events = Array.isArray( res.data ) ? res.data : [];
		if ( ! events.length ) {
			var none = document.createElement( 'p' );
			none.className   = 'wb-gam-streak-history__empty';
			none.textContent = i18n.historyEmpty || 'No admin changes to this streak yet.';
			cell.appendChild( none );
			return;
		}
		var list = document.createElement( 'ul' );
		list.className = 'wb-gam-streak-history';
		events.forEach( function ( ev ) {
			var m      = ev.metadata || {};
			var before = m.before ? m.before.current_streak : null;
			var after  = m.after ? m.after.current_streak : ev.object_id;
			var li     = document.createElement( 'li' );
			var parts  = [ localTime( ev.created_at ), ev.label ];
			if ( null !== before && undefined !== before && null !== after && undefined !== after ) {
				parts.push( ( i18n.change || '%1$d → %2$d days' ).replace( '%1$d', before ).replace( '%2$d', after ) );
			}
			if ( ev.actor ) {
				parts.push( ( i18n.by || 'by %s' ).replace( '%s', ev.actor ) );
			}
			li.textContent = parts.join( ' · ' );
			var reason = document.createElement( 'span' );
			reason.className   = 'wb-gam-streak-history__reason';
			reason.textContent = m.reason ? m.reason : ( i18n.noReason || 'No reason given' );
			li.appendChild( reason );
			list.appendChild( li );
		} );
		cell.appendChild( list );
	}
}() );
