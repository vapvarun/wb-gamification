/**
 * Admin shell behaviour shared by every Gamification screen.
 *
 * On a phone the side menu closes behind a Menu button. Tables that do not fit their card
 * (phone, tablet) show each row as a labelled card, with labels from the table's own header.
 */
( function () {
	'use strict';

	// The class is added here, so without this script the menu simply stays open.
	var menu = document.querySelector( '.wbgam-settings-sidebar' );
	var toggle = menu && menu.querySelector( '.wbgam-nav-toggle' );
	if ( toggle ) {
		var setOpen = function ( open ) {
			menu.classList.toggle( 'is-open', open );
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		};
		menu.classList.add( 'has-toggle' );
		toggle.hidden = false;
		toggle.addEventListener( 'click', function () {
			setOpen( ! menu.classList.contains( 'is-open' ) );
		} );
		// Settings sections switch without a page load, so picking one has to close the menu.
		menu.addEventListener( 'click', function ( event ) {
			if ( event.target.closest( 'a' ) ) {
				setOpen( false );
			}
		} );
		// The button names the highlighted item, however it got highlighted (click, #hash on load, back button).
		var current = toggle.querySelector( '.wbgam-nav-toggle__current' );
		var name = function () {
			var active = menu.querySelector( '.wbgam-settings-nav-item.is-active' );
			if ( active ) {
				current.textContent = active.textContent.trim();
			}
		};
		new MutationObserver( name ).observe( menu, { attributes: true, attributeFilter: [ 'class' ], subtree: true } );
		name();
		menu.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && menu.classList.contains( 'is-open' ) ) {
				setOpen( false );
				toggle.focus();
			}
		} );
	}

	var wrap = document.querySelector( '.wbgam-wrap' );
	if ( ! wrap ) {
		return;
	}

	function label( table ) {
		var heads = table.querySelectorAll( 'thead th' );
		table.querySelectorAll( 'tbody tr' ).forEach( function ( row ) {
			Array.prototype.forEach.call( row.children, function ( cell, i ) {
				var text = heads[ i ] ? heads[ i ].textContent.trim() : '';
				if ( text && cell.colSpan === 1 ) {
					cell.setAttribute( 'data-label', text );
				}
			} );
		} );
	}

	// Measured unstacked every time, so a table goes back to columns when there is room again.
	function fit() {
		wrap.querySelectorAll( 'table.wbgam-table, table.widefat:not(.form-table)' ).forEach( function ( table ) {
			if ( ! table.querySelector( 'thead th' ) || ! table.parentElement.clientWidth ) {
				return;
			}
			label( table );
			var over = function () {
				return table.scrollWidth > table.parentElement.clientWidth + 2;
			};
			table.classList.remove( 'is-compact', 'is-stacked' );
			if ( over() ) {
				table.classList.add( 'is-compact' );
				if ( over() ) {
					table.classList.replace( 'is-compact', 'is-stacked' );
				}
			}
		} );
	}

	var queued = false;
	function queue() {
		if ( ! queued ) {
			queued = true;
			window.requestAnimationFrame( function () {
				queued = false;
				fit();
			} );
		}
	}

	// Width changes, hidden panels opening, and rows or whole tables built by a page's own script.
	new ResizeObserver( queue ).observe( wrap );
	new MutationObserver( queue ).observe( wrap, { childList: true, subtree: true } );
	queue();
}() );
