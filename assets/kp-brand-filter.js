/* Koushaplus — brand filter search. Delegated, so it keeps working after Woodmart's AJAX shop reloads the sidebar. */
( function () {
	'use strict';

	function norm( s ) {
		return ( s || '' )
			.toLowerCase()
			.replace( /[يى]/g, 'ی' )
			.replace( /ك/g, 'ک' )
			.replace( /[‌ً-ٟ]/g, '' )
			.replace( /\s+/g, ' ' )
			.trim();
	}

	document.addEventListener( 'input', function ( e ) {
		var input = e.target;
		if ( ! input.closest || ! input.closest( '.kp-brand-search' ) ) {
			return;
		}
		var box  = input.closest( '.kp-brand-search' ).parentNode;
		var list = box.querySelector( '.kp-brand-nav' );
		if ( ! list ) {
			return;
		}
		var q     = norm( input.value );
		var shown = 0;
		list.querySelectorAll( 'li' ).forEach( function ( li ) {
			var a   = li.querySelector( 'a, span:not(.count)' );
			var hit = ! q || norm( a ? a.textContent : li.textContent ).indexOf( q ) !== -1 || li.classList.contains( 'chosen' );
			li.hidden = ! hit;
			if ( hit ) {
				shown++;
			}
		} );
		var empty = box.querySelector( '.kp-brand-empty' );
		if ( empty ) {
			empty.hidden = shown > 0;
		}
	} );
} )();
