/**
 * Perforks Workflow Automations admin: confirmation before forms that delete or run something, and no double submits.
 */
( function () {
	'use strict';
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form || ! form.getAttribute || event.defaultPrevented ) {
			return; // Already stopped, e.g. by the recipe builder's own checks (its listener sits on the form).
		}
		var text = form.getAttribute( 'data-autoany-confirm' );
		if ( text && ! window.confirm( text ) ) {
			event.preventDefault();
			return;
		}
		// A second click while the first request is on its way would save or run everything twice.
		if ( 'post' !== ( form.getAttribute( 'method' ) || '' ).toLowerCase() || ! form.closest || ! form.closest( '.autoany' ) ) {
			return;
		}
		if ( form.getAttribute( 'data-autoany-sent' ) ) {
			event.preventDefault();
			return;
		}
		form.setAttribute( 'data-autoany-sent', '1' );
	} );
	// A page restored by the Back button must not keep its forms locked.
	window.addEventListener( 'pageshow', function ( event ) {
		var sent, i;
		if ( ! event.persisted ) {
			return;
		}
		sent = document.querySelectorAll( 'form[data-autoany-sent]' );
		for ( i = 0; i < sent.length; i++ ) {
			sent[ i ].removeAttribute( 'data-autoany-sent' );
		}
	} );
}() );
