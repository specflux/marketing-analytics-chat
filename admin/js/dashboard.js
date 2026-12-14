/**
 * Dashboard behaviour: make the "Ask about your data" box submit on Enter and
 * grow as the question gets longer.
 *
 * @package Marketing_Analytics_MCP
 */

/* global jQuery */
( function( $ ) {
	'use strict';

	$( function() {
		var $ask = $( '#smac-ask' );

		// Enter sends the question to the AI Assistant; Shift+Enter adds a line.
		$ask.on( 'keydown', function( e ) {
			if ( 13 === e.which && ! e.shiftKey && ! e.isComposing ) {
				e.preventDefault();
				$( '#smac-ask-form' ).trigger( 'submit' );
			}
		} );

		// Grow the box a little as the question gets longer (the kit caps the height).
		$ask.on( 'input', function() {
			this.style.height = 'auto';
			this.style.height = this.scrollHeight + 'px';
		} );
	} );
} )( jQuery );
