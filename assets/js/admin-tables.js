/**
 * Admin tables: when a roster does not fit its card (phone, tablet), each row becomes a
 * labelled card. The labels come from the table's own header, so no page repeats them.
 */
( function () {
	'use strict';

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
			table.classList.remove( 'is-stacked' );
			table.classList.toggle( 'is-stacked', table.scrollWidth > table.parentElement.clientWidth + 2 );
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
