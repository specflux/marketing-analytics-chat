/**
 * Pin to dashboard: the small panel that opens under a tool call in the AI Assistant.
 *
 * The page (and chat-interface.js, for new answers) prints a "Pin" button next to every tool
 * call, carrying the tool name and the arguments the assistant used. This script asks the
 * server what that call would become (source, shapes it can be drawn in, period), lets the
 * user choose a dashboard and a shape, and pins it. The server maps the call again from
 * scratch when it pins; nothing the preview said is trusted.
 *
 * @package Specflux_Marketing_Analytics
 */

/* global jQuery, specfluxMacChat */
( function( $ ) {
	'use strict';

	var cfg = window.specfluxMacChat || {};
	var i18n = cfg.i18n || {};
	var seq = 0;
	var $open = null;
	var $opener = null;

	function t( key ) {
		var text = undefined !== i18n[ key ] ? i18n[ key ] : key;
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;
		return String( text ).replace( /%(?:(\d+)\$)?[sd]/g, function( match, pos ) {
			var idx = pos ? parseInt( pos, 10 ) - 1 : next++;
			return idx < args.length ? String( args[ idx ] ) : '';
		} );
	}

	function post( action, data ) {
		return $.ajax( {
			url: cfg.ajaxUrl,
			type: 'POST',
			dataType: 'json',
			data: $.extend( { action: 'specflux_mac_dashboard_' + action, nonce: cfg.dashboardNonce }, data )
		} );
	}

	function errorText( xhr ) {
		var body = xhr && xhr.responseJSON && xhr.responseJSON.data;
		return ( body && body.message ) || t( 'pinNetwork' );
	}

	function closePanel( keepFocus ) {
		if ( $open ) {
			$open.remove();
			$open = null;
		}
		if ( $opener ) {
			$opener.attr( 'aria-expanded', 'false' );
			if ( true !== keepFocus ) {
				$opener.trigger( 'focus' );
			}
			$opener = null;
		}
	}

	function field( id, label, control ) {
		var $field = $( '<div class="aui-field"></div>' );
		$field.append( $( '<label class="aui-label"></label>' ).attr( 'for', id ).text( label ) );
		$field.append( control );
		return $field;
	}

	function build( $button, plan ) {
		var uid = 'smac-pin-' + ( ++seq );
		var $form = $( '<form class="smac-pin-form" novalidate></form>' );

		var $name = $( '<input type="text" class="aui-input" maxlength="80">' ).attr( 'id', uid + '-name' ).val( plan.title || plan.source_label );
		$form.append( field( uid + '-name', t( 'pinTileName' ), $name ) );

		var $dash = $( '<select class="aui-select"></select>' ).attr( 'id', uid + '-dash' );
		( plan.dashboards || [] ).forEach( function( d ) {
			$dash.append( $( '<option></option>' ).val( String( d.id ) ).text( d.title ) );
		} );
		$dash.append( $( '<option></option>' ).val( '0' ).text( t( 'pinNewOption' ) ) );
		$form.append( field( uid + '-dash', t( 'pinDashboard' ), $dash ) );

		var $newName = $( '<input type="text" class="aui-input" maxlength="80">' ).attr( 'id', uid + '-new' );
		var $newField = field( uid + '-new', t( 'pinNewName' ), $newName ).prop( 'hidden', true );
		$form.append( $newField );

		function syncNew() {
			var isNew = '0' === $dash.val();
			$newField.prop( 'hidden', ! isNew );
			if ( isNew && '' === $newName.val() ) {
				$newName.val( $name.val() );
			}
		}
		$dash.on( 'change', syncNew );
		if ( ! ( plan.dashboards || [] ).length ) {
			$dash.val( '0' );
		}
		syncNew();

		var $shapes = $( '<fieldset class="smac-pin-shapes"></fieldset>' );
		$shapes.append( $( '<legend class="aui-label"></legend>' ).text( t( 'pinShape' ) ) );
		plan.shapes.forEach( function( shape, i ) {
			var $label = $( '<label class="smac-pin-shape"></label>' );
			$label.append( $( '<input type="radio" name="' + uid + '-shape">' ).val( shape ).prop( 'checked', 0 === i ) );
			$label.append( $( '<span></span>' ).text( t( 'shape_' + shape ) ) );
			$shapes.append( $label );
		} );
		$form.append( $shapes );

		if ( plan.range_note ) {
			$form.append( $( '<p class="smac-pin-note aui-muted"></p>' ).text( plan.range_note ) );
		}

		var $status = $( '<p class="smac-pin-status" role="status"></p>' );
		$form.append( $status );

		var $actions = $( '<div class="smac-pin-actions"></div>' );
		var $submit = $( '<button type="submit" class="aui-btn aui-btn--primary aui-btn--sm"></button>' ).text( t( 'pinSubmit' ) );
		var $cancel = $( '<button type="button" class="aui-btn aui-btn--secondary aui-btn--sm"></button>' ).text( t( 'pinCancel' ) );
		$actions.append( $submit, $cancel );
		$form.append( $actions );

		$cancel.on( 'click', function() {
			closePanel();
		} );

		$form.on( 'submit', function( e ) {
			e.preventDefault();
			var isNew = '0' === $dash.val();
			var title = $.trim( $newName.val() );

			if ( isNew && '' === title ) {
				$status.addClass( 'is-error' ).text( t( 'pinNeedName' ) );
				$newName.trigger( 'focus' );
				return;
			}

			$submit.prop( 'disabled', true );
			$status.removeClass( 'is-error' ).text( t( 'pinning' ) );

			post( 'pin', {
				tool: $button.attr( 'data-tool' ),
				arguments: $button.attr( 'data-args' ) || '{}',
				shape: $form.find( 'input[type=radio]:checked' ).val(),
				dashboard: $dash.val(),
				new_title: isNew ? title : '',
				tile_title: $.trim( $name.val() )
			} ).done( function( response ) {
				if ( ! response || ! response.success ) {
					$submit.prop( 'disabled', false );
					$status.addClass( 'is-error' ).text( ( response && response.data && response.data.message ) || t( 'pinNetwork' ) );
					return;
				}
				var data = response.data;
				$status.removeClass( 'is-error' ).empty()
					.append( document.createTextNode( t( 'pinned', data.dashboard_title ) + ' ' ) )
					.append( $( '<a></a>' ).attr( 'href', data.url ).text( t( 'pinOpen' ) ) );
				$actions.empty().append( $( '<button type="button" class="aui-btn aui-btn--secondary aui-btn--sm"></button>' ).text( t( 'pinClose' ) ).on( 'click', function() {
					closePanel();
				} ) );
			} ).fail( function( xhr ) {
				$submit.prop( 'disabled', false );
				$status.addClass( 'is-error' ).text( errorText( xhr ) );
			} );
		} );

		return $form;
	}

	$( document ).on( 'click', '.smac-pin', function() {
		var $button = $( this );

		if ( $open && $opener && $opener[ 0 ] === $button[ 0 ] ) {
			closePanel();
			return;
		}
		if ( $open ) {
			$open.remove();
			$open = null;
			if ( $opener ) {
				$opener.attr( 'aria-expanded', 'false' );
			}
		}

		$opener = $button;
		$button.attr( 'aria-expanded', 'true' );

		var uid = 'smac-pin-t' + ( ++seq );
		var $panel = $( '<div class="smac-pin-panel aui-card" role="dialog" aria-modal="false"></div>' ).attr( 'aria-labelledby', uid );
		var $body = $( '<div class="aui-card-b"></div>' );
		$body.append( $( '<h4 class="smac-pin-title"></h4>' ).attr( 'id', uid ).text( t( 'pinTitle' ) ) );
		var $loading = $( '<p class="smac-pin-status" role="status"></p>' ).text( t( 'pinLoading' ) );
		$body.append( $loading );
		$panel.append( $body );
		$button.closest( '.tool-calls' ).after( $panel );
		$open = $panel;

		$panel.on( 'keydown', function( e ) {
			if ( 27 === e.which ) {
				e.stopPropagation();
				closePanel();
			}
		} );

		post( 'pin_preview', {
			tool: $button.attr( 'data-tool' ),
			arguments: $button.attr( 'data-args' ) || '{}'
		} ).done( function( response ) {
			if ( ! response || ! response.success ) {
				$loading.addClass( 'is-error' ).text( ( response && response.data && response.data.message ) || t( 'pinNetwork' ) );
				return;
			}
			$loading.remove();
			var $form = build( $button, response.data );
			$body.append( $( '<p class="smac-pin-from aui-muted"></p>' ).text( t( 'pinFrom', response.data.source_label ) ) );
			$body.append( $form );
			$form.find( 'input:visible, select' ).first().trigger( 'focus' );
		} ).fail( function( xhr ) {
			$loading.addClass( 'is-error' ).text( errorText( xhr ) );
		} );
	} );

	// Click outside closes the panel; Escape closes it from anywhere inside.
	$( document ).on( 'mousedown', function( e ) {
		if ( $open && ! $( e.target ).closest( '.smac-pin-panel, .smac-pin' ).length ) {
			closePanel( true );
		}
	} );
}( jQuery ) );
