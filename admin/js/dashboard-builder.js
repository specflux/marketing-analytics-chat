/**
 * Dashboard builder: switcher, create / rename / duplicate / delete, the tile grid,
 * the "Add tile" picker, layout editing (drag or keyboard reorder, S/M/L sizes,
 * per-tile range and comparison), targets on KPI tiles, formula tiles, and the tile loader.
 *
 * Page loads draw tiles from the cached answers embedded in specfluxMacBuilder.state;
 * tiles that are stale or missing are fetched afterwards over AJAX, three at a time,
 * with identical requests (same cache key and comparison) shared between tiles.
 *
 * Formula tiles are worked out on the server from the other tiles' cached answers, so they
 * load after every other tile has finished and again whenever other tiles bring new numbers.
 *
 * Rendering of a tile's contents is specfluxMacTiles (admin/js/tiles.js).
 *
 * @package Specflux_Marketing_Analytics
 */

/* global jQuery, specfluxMacBuilder, specfluxMacTiles */
( function( $ ) {
	'use strict';

	var B = window.specfluxMacBuilder;
	var T = window.specfluxMacTiles;
	if ( ! B || ! T ) {
		return;
	}

	var S = B.i18n || {};
	var MAX_PARALLEL = 3;
	var MAX_PENDING_RETRIES = 6;
	var SHAPE_ORDER = [ 'kpi', 'trend', 'bar', 'funnel', 'table' ];
	var SIZES = [ 'S', 'M', 'L' ];

	var $grid = $( '#smac-tiles' );
	var $status = $( '#smac-builder-status' );
	var $error = $( '#smac-builder-error' );

	var model = {
		layout: B.layout || { range: { preset: '30d' }, compare: true, tiles: [] },
		tiles: {},
		view: {},
		edit: false
	};

	/* ------------------------------------------------------------------ helpers */

	function fmt( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return String( text ).replace( /%(\d+\$)?[sd]/g, function( match, index ) {
			var i = index ? parseInt( index, 10 ) - 1 : 0;
			return undefined === args[ i ] ? '' : String( args[ i ] );
		} );
	}

	function str( key ) {
		return S[ key ] || key;
	}

	function el( tag, attrs, text ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function( name ) {
			if ( false !== attrs[ name ] && null !== attrs[ name ] && undefined !== attrs[ name ] ) {
				node.setAttribute( name, attrs[ name ] );
			}
		} );
		if ( undefined !== text ) {
			node.textContent = text;
		}
		return node;
	}

	function icon( name, extra ) {
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS( ns, 'svg' );
		svg.setAttribute( 'class', 'aui-i' + ( extra ? ' ' + extra : '' ) );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'focusable', 'false' );
		var use = document.createElementNS( ns, 'use' );
		use.setAttribute( 'href', '#aui-i-' + name );
		svg.appendChild( use );
		return svg;
	}

	function clone( value ) {
		return JSON.parse( JSON.stringify( value ) );
	}

	function announce( message ) {
		$status.text( '' );
		window.setTimeout( function() {
			$status.text( message );
		}, 30 );
	}

	function showError( message ) {
		$( '#smac-builder-error-text' ).text( message || str( 'genericError' ) );
		$error.prop( 'hidden', false );
	}

	function clearError() {
		$error.prop( 'hidden', true );
	}

	function newId() {
		return 't' + Math.random().toString( 36 ).slice( 2, 11 );
	}

	function request( action, data ) {
		return new Promise( function( resolve, reject ) {
			$.post( B.ajaxUrl, $.extend( { action: 'specflux_mac_dashboard_' + action, nonce: B.nonce }, data ), null, 'json' ).done( function( response ) {
				if ( response && response.success ) {
					resolve( response.data );
					return;
				}
				var error = new Error( ( response && response.data && response.data.message ) || str( 'genericError' ) );
				error.code = response && response.data && response.data.code;
				reject( error );
			} ).fail( function( xhr ) {
				var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
				reject( new Error( message || str( 'networkError' ) ) );
			} );
		} );
	}

	function dashboardUrl( id ) {
		return B.dashboardUrl + ( id ? '&dashboard=' + encodeURIComponent( id ) : '' );
	}

	function openDialog( id, focusSelector ) {
		var dialog = document.getElementById( id );
		dialog.hidden = false;
		var focus = focusSelector ? dialog.querySelector( focusSelector ) : null;
		if ( focus ) {
			focus.focus();
		}
	}

	function closeDialog( id ) {
		document.getElementById( id ).hidden = true;
	}

	function effectiveCompare( tile ) {
		return null !== tile.compare && undefined !== tile.compare ? !! tile.compare : !! model.layout.compare;
	}

	/* ------------------------------------------------------------------ dashboards: switcher, create, rename, duplicate, delete */

	var nameMode = 'create';

	$( '#smac-switcher' ).on( 'change', function() {
		window.location.href = dashboardUrl( this.value );
	} );

	// "New dashboard" (the bar button, or the one in the empty state): blank or from a template.
	$( '#smac-new, [data-smac-new]' ).on( 'click', function() {
		nameMode = 'create';
		$( '#smac-name-title' ).text( str( 'nameCreateTitle' ) );
		$( '#smac-tpls' ).prop( 'hidden', false ).find( 'input[value=""]' ).prop( 'checked', true );
		$( '#smac-name-input' ).val( '' ).attr( 'placeholder', str( 'nameExample' ) ).removeData( 'edited' );
		openDialog( 'smac-name-dialog', '#smac-name-input' );
	} );

	// Choosing a template fills in its name until the person types their own.
	$( '#smac-tpls' ).on( 'change', 'input[name="smac-template"]', function() {
		var $name = $( '#smac-name-input' );
		if ( ! $name.data( 'edited' ) ) {
			$name.val( $( this ).data( 'title' ) || '' );
		}
	} );

	$( '#smac-name-input' ).on( 'input', function() {
		$( this ).data( 'edited', '' !== $( this ).val() );
	} );

	$( '#smac-rename' ).on( 'click', function() {
		nameMode = 'rename';
		$( '#smac-tpls' ).prop( 'hidden', true );
		$( '#smac-name-title' ).text( str( 'nameRenameTitle' ) );
		$( '#smac-name-input' ).val( B.title ).removeAttr( 'placeholder' );
		openDialog( 'smac-name-dialog', '#smac-name-input' );
		$( '#smac-name-input' ).trigger( 'select' );
	} );

	$( '#smac-name-form' ).on( 'submit', function( event ) {
		event.preventDefault();
		var name = $.trim( $( '#smac-name-input' ).val() );
		var template = 'create' === nameMode ? $( 'input[name="smac-template"]:checked' ).val() || '' : '';
		if ( ! name ) {
			$( '#smac-name-input' ).attr( 'aria-invalid', 'true' ).trigger( 'focus' );
			return;
		}
		$( '#smac-name-input' ).removeAttr( 'aria-invalid' );
		var $save = $( '#smac-name-save' ).prop( 'disabled', true );

		var done = 'create' === nameMode ? request( 'create', { title: name, template: template } ) : request( 'rename', { id: B.dashboardId, title: name } );
		done.then( function( data ) {
			window.location.href = dashboardUrl( data.id );
		}, function( error ) {
			$save.prop( 'disabled', false );
			closeDialog( 'smac-name-dialog' );
			showError( error.message );
		} );
	} );

	$( '#smac-duplicate' ).on( 'click', function() {
		var $button = $( this ).prop( 'disabled', true );
		request( 'duplicate', { id: B.dashboardId } ).then( function( data ) {
			window.location.href = dashboardUrl( data.id );
		}, function( error ) {
			$button.prop( 'disabled', false );
			showError( error.message );
		} );
	} );

	$( '#smac-delete-confirm' ).on( 'click', function() {
		var $button = $( this ).prop( 'disabled', true );
		request( 'delete', { id: B.dashboardId } ).then( function( data ) {
			// Open the next saved dashboard; with none left, the page shows its empty state.
			window.location.href = dashboardUrl( data && data.next ? data.next : 0 );
		}, function( error ) {
			$button.prop( 'disabled', false );
			closeDialog( 'smac-delete-dialog' );
			showError( error.message );
		} );
	} );

	if ( ! $grid.length ) {
		return;
	}

	/* ------------------------------------------------------------------ tile elements */

	function tileById( id ) {
		return model.tiles[ id ];
	}

	function buildTile( tile ) {
		var label = tile.label;
		var $tile = $( '<article class="aui-card smac-tile" role="listitem"></article>' ).attr( { 'data-tile': tile.id, 'data-size': tile.size, 'data-shape': tile.shape } );

		var $head = $( '<div class="smac-tile-h"></div>' ).appendTo( $tile );
		var handle = el( 'span', { 'class': 'smac-handle', title: str( 'drag' ) } );
		handle.appendChild( icon( 'grid' ) );
		$head.append( handle );
		$head.append( el( 'h3', { 'class': 'smac-tile-t' }, label ) );
		$head.append( el( 'span', { 'class': 'smac-tile-meta aui-muted' } ) );

		var ask = el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--ghost aui-btn--icon aui-btn--sm smac-ask', 'aria-label': fmt( str( 'askAria' ), label ), title: str( 'ask' ) } );
		ask.appendChild( icon( 'chat' ) );
		$head.append( ask );

		var refresh = el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--ghost aui-btn--icon aui-btn--sm smac-refresh', 'aria-label': fmt( str( 'refreshAria' ), label ), title: str( 'refresh' ) } );
		refresh.appendChild( icon( 'undo' ) );
		$head.append( refresh );

		$tile.append( el( 'div', { 'class': 'smac-tile-b' } ) );
		$tile.append( buildEditBar( tile ) );
		var foot = el( 'div', { 'class': 'smac-tile-f aui-muted' } );
		var when = el( 'span', { 'class': 'smac-when' } );
		when.appendChild( el( 'span', { 'class': 'smac-foot-range' } ) );
		when.appendChild( el( 'span', { 'class': 'smac-updated' } ) );
		foot.appendChild( when );
		foot.appendChild( el( 'span', { 'class': 'smac-tile-tools' } ) );
		$tile.append( foot );

		return $tile;
	}

	function buildEditBar( tile ) {
		var label = tile.label;
		var bar = el( 'div', { 'class': 'smac-tile-edit' } );

		var move = el( 'div', { 'class': 'smac-edit-group' } );
		var up = el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--secondary aui-btn--sm smac-up', 'aria-label': fmt( str( 'moveUpAria' ), label ) } );
		up.appendChild( icon( 'caret-down', 'smac-flip' ) );
		up.appendChild( document.createTextNode( str( 'moveUp' ) ) );
		var down = el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--secondary aui-btn--sm smac-down', 'aria-label': fmt( str( 'moveDownAria' ), label ) } );
		down.appendChild( icon( 'caret-down' ) );
		down.appendChild( document.createTextNode( str( 'moveDown' ) ) );
		move.appendChild( up );
		move.appendChild( down );
		bar.appendChild( move );

		var seg = el( 'div', { 'class': 'aui-seg aui-seg--sm smac-size', role: 'group', 'aria-label': fmt( str( 'sizeAria' ), label ) } );
		SIZES.forEach( function( size ) {
			seg.appendChild( el( 'button', { type: 'button', 'data-size': size, 'aria-pressed': size === tile.size ? 'true' : 'false', title: str( 'size' + size ) }, size ) );
		} );
		bar.appendChild( seg );

		var rangeSelect = el( 'select', { 'class': 'aui-select smac-tile-range', 'aria-label': fmt( str( 'tileRangeAria' ), label ) } );
		rangeSelect.appendChild( el( 'option', { value: '' }, str( 'rangeInherit' ) ) );
		Object.keys( B.ranges ).forEach( function( id ) {
			if ( 'custom' !== id ) {
				rangeSelect.appendChild( el( 'option', { value: id }, B.ranges[ id ] ) );
			}
		} );
		bar.appendChild( rangeSelect );

		var compareSelect = el( 'select', { 'class': 'aui-select smac-tile-compare', 'aria-label': fmt( str( 'tileCompareAria' ), label ) } );
		compareSelect.appendChild( el( 'option', { value: '' }, str( 'compareInherit' ) ) );
		compareSelect.appendChild( el( 'option', { value: '1' }, str( 'compareOn' ) ) );
		compareSelect.appendChild( el( 'option', { value: '0' }, str( 'compareOff' ) ) );
		bar.appendChild( compareSelect );

		if ( 'kpi' === tile.shape ) {
			bar.appendChild( el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--secondary aui-btn--sm smac-target-btn', 'aria-label': fmt( str( 'targetAria' ), label ) }, tile.target ? str( 'targetEdit' ) : str( 'target' ) ) );
		}
		if ( 'formula' === tile.source ) {
			bar.appendChild( el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--secondary aui-btn--sm smac-formula-edit', 'aria-label': fmt( str( 'formulaEditAria' ), label ) }, str( 'formulaEdit' ) ) );
		}

		var remove = el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--danger-outline aui-btn--sm smac-remove', 'aria-label': fmt( str( 'removeAria' ), label ) }, str( 'remove' ) );
		bar.appendChild( remove );

		return bar;
	}

	function $tileEl( id ) {
		return $grid.children( '[data-tile="' + id + '"]' );
	}

	/**
	 * Bring the grid's elements in line with the layout: order, sizes, controls, removed and new tiles.
	 */
	function syncGrid() {
		var layoutTiles = model.layout.tiles;
		var wanted = {};

		layoutTiles.forEach( function( tile, index ) {
			wanted[ tile.id ] = true;
			var info = model.tiles[ tile.id ] || tile;
			model.tiles[ tile.id ] = $.extend( {}, info, tile );
			var $el = $tileEl( tile.id );
			if ( ! $el.length ) {
				$el = buildTile( model.tiles[ tile.id ] );
				model.view[ tile.id ] = model.view[ tile.id ] || { payload: null, receivedAt: 0, age: 0, loading: false, retries: 0 };
			}
			$el.attr( 'data-size', tile.size );
			$el.find( '.smac-size button' ).each( function() {
				this.setAttribute( 'aria-pressed', this.getAttribute( 'data-size' ) === tile.size ? 'true' : 'false' );
			} );
			$el.find( '.smac-tile-range' ).val( tile.range && tile.range.preset ? tile.range.preset : '' );
			$el.find( '.smac-tile-compare' ).val( null === tile.compare || undefined === tile.compare ? '' : ( tile.compare ? '1' : '0' ) );
			$el.find( '.smac-target-btn' ).text( tile.target ? str( 'targetEdit' ) : str( 'target' ) );
			$el.find( '.smac-up' ).attr( 'aria-disabled', 0 === index ? 'true' : 'false' );
			$el.find( '.smac-down' ).attr( 'aria-disabled', index === layoutTiles.length - 1 ? 'true' : 'false' );
			// Move an element only when it is out of place, so focus stays on a tile that did not move.
			var current = $grid.children( '.smac-tile' )[ index ];
			if ( current !== $el[ 0 ] ) {
				$grid[ 0 ].insertBefore( $el[ 0 ], current || null );
			}
		} );

		$grid.children( '.smac-tile' ).each( function() {
			var id = this.getAttribute( 'data-tile' );
			if ( ! wanted[ id ] ) {
				$( this ).remove();
				delete model.tiles[ id ];
				delete model.view[ id ];
			}
		} );

		var empty = 0 === layoutTiles.length;
		$( '#smac-blank' ).prop( 'hidden', ! empty );
		$( '#smac-builder' ).attr( 'data-empty', empty ? '1' : '0' );
	}

	/* ------------------------------------------------------------------ tile drawing */

	function drawTile( id ) {
		var tile = tileById( id );
		var view = model.view[ id ];
		var $el = $tileEl( id );
		if ( ! tile || ! view || ! $el.length ) {
			return;
		}

		var body = $el.find( '.smac-tile-b' )[ 0 ];
		$el.attr( 'aria-busy', view.loading ? 'true' : 'false' );

		if ( view.payload ) {
			if ( view.drawn !== view.payloadStamp ) {
				T.render( body, view.payload, {
					label: tile.label,
					connectUrl: B.connectUrl,
					toggleSlot: $el.find( '.smac-tile-tools' )[ 0 ],
					onRetry: function() {
						refreshTile( id );
					}
				} );
				view.drawn = view.payloadStamp;
			}
		} else if ( view.loading ) {
			if ( 'loading' !== view.drawn ) {
				T.loading( body, str( 'loading' ) );
				view.drawn = 'loading';
			}
		} else {
			T.render( body, { state: 'error', message: str( 'notLoaded' ) }, { onRetry: function() {
				refreshTile( id );
			} } );
			view.drawn = 'error';
		}

		var meta = '';
		if ( view.payload ) {
			meta = false === view.rangeApplied ? str( 'ownPeriod' ) : ( view.rangeLabel || '' );
		}
		$el.find( '.smac-tile-meta' ).text( meta );
		// Tiles too narrow for the label in their header show it on the footer line instead (CSS decides which).
		$el.find( '.smac-foot-range' ).text( meta && view.payload && 'not_connected' !== view.payload.state ? meta + ' · ' : '' );
		$el.toggleClass( 'is-loading', view.loading );
		updateFooter( id );
	}

	function updateFooter( id ) {
		var view = model.view[ id ];
		var $foot = $tileEl( id ).find( '.smac-updated' );
		if ( ! view || ! view.payload || 'not_connected' === view.payload.state ) {
			$foot.text( view && view.loading ? str( 'loading' ) : '' );
			return;
		}

		var age = view.age + Math.round( ( Date.now() - view.receivedAt ) / 1000 );
		var text;
		if ( age < 60 ) {
			text = str( 'updatedNow' );
		} else if ( age < 3600 ) {
			text = fmt( str( 'updatedMin' ), Math.round( age / 60 ) );
		} else if ( age < 86400 ) {
			text = fmt( str( 'updatedHour' ), Math.round( age / 3600 ) );
		} else {
			text = fmt( str( 'updatedDay' ), Math.round( age / 86400 ) );
		}
		if ( view.loading ) {
			text += ' · ' + str( 'updating' );
		}
		$foot.text( text );
	}

	function setPayload( id, entry ) {
		var view = model.view[ id ];
		if ( ! view || ! entry.payload ) {
			return;
		}
		view.payload = entry.payload;
		view.payloadStamp = ( view.payloadStamp || 0 ) + 1;
		view.age = entry.age || 0;
		view.receivedAt = Date.now();
		if ( entry.key ) {
			view.key = entry.key;
		}
		if ( undefined !== entry.range_applied ) {
			view.rangeApplied = entry.range_applied;
		}
		if ( entry.range_label ) {
			view.rangeLabel = entry.range_label;
		}
	}

	/* ------------------------------------------------------------------ loader: three at a time, identical requests shared */

	var queue = [];
	var inflight = {};
	var running = 0;
	var batch = null;
	var formulaDirty = false;

	function isFormula( id ) {
		var tile = tileById( id );
		return !! tile && 'formula' === tile.source;
	}

	/**
	 * Inputs of a formula tile (and of formulas it uses), so refreshing it refreshes the numbers it is worked out from.
	 *
	 * @param {string} id Tile id.
	 * @return {string[]}
	 */
	function formulaInputs( id, seen ) {
		seen = seen || {};
		var tile = tileById( id );
		var out = [];
		if ( ! tile || 'formula' !== tile.source || seen[ id ] ) {
			return out;
		}
		seen[ id ] = true;
		var inputs = ( tile.args && tile.args.inputs ) || {};
		Object.keys( inputs ).forEach( function( name ) {
			var inputId = inputs[ name ];
			if ( ! tileById( inputId ) || out.indexOf( inputId ) > -1 ) {
				return;
			}
			if ( isFormula( inputId ) ) {
				formulaInputs( inputId, seen ).forEach( function( nested ) {
					if ( out.indexOf( nested ) < 0 ) {
						out.push( nested );
					}
				} );
			} else {
				out.push( inputId );
			}
		} );
		return out;
	}

	/**
	 * Refresh one tile by hand. A formula has nothing of its own to fetch, so its inputs are refreshed first.
	 *
	 * @param {string} id Tile id.
	 */
	function refreshTile( id ) {
		if ( isFormula( id ) ) {
			enqueue( formulaInputs( id ), true );
			enqueue( [ id ], false );
			return;
		}
		enqueue( [ id ], true );
	}

	function requestKey( id ) {
		var view = model.view[ id ];
		var tile = tileById( id );
		return ( view && view.key ? view.key : 'tile:' + id ) + ( tile && effectiveCompare( tile ) ? ':c' : ':n' );
	}

	function enqueue( ids, refresh ) {
		ids.forEach( function( id ) {
			var view = model.view[ id ];
			if ( ! view ) {
				return;
			}
			var key = requestKey( id );
			var entry = inflight[ key ] || queue.filter( function( queued ) {
				return queued.key === key;
			} )[ 0 ];

			view.loading = true;
			if ( entry ) {
				if ( entry.ids.indexOf( id ) < 0 ) {
					entry.ids.push( id );
				}
			} else {
				queue.push( { key: key, ids: [ id ], refresh: !! refresh, formula: isFormula( id ) } );
			}
			drawTile( id );
		} );
		pump();
	}

	function pump() {
		while ( running < MAX_PARALLEL && queue.length ) {
			// Formulas wait until every other tile has finished, so they are worked out from the newest numbers.
			var next = -1;
			queue.some( function( entry, index ) {
				if ( ! entry.formula ) {
					next = index;
				}
				return ! entry.formula;
			} );
			if ( next < 0 ) {
				if ( running > 0 ) {
					return;
				}
				next = 0;
			}
			run( queue.splice( next, 1 )[ 0 ] );
		}
	}

	function run( entry ) {
		inflight[ entry.key ] = entry;
		running++;

		request( 'tile', { id: B.dashboardId, tile: entry.ids[ 0 ], refresh: entry.refresh ? 1 : 0 } ).then( function( data ) {
			entry.ids.forEach( function( id ) {
				var view = model.view[ id ];
				if ( ! view ) {
					return;
				}
				view.loading = false;
				if ( data.payload ) {
					setPayload( id, data );
				}
				if ( ! entry.formula ) {
					formulaDirty = true;
				}
				drawTile( id );

				if ( data.rate_limited ) {
					if ( batch ) {
						batch.limited++;
					} else {
						announce( fmt( str( 'rateLimited' ), data.retry_after ) );
					}
				}

				var payload = view.payload;
				if ( payload && 'no_data' === payload.state && 'pending' === payload.reason && view.retries < MAX_PENDING_RETRIES ) {
					view.retries++;
					window.setTimeout( function() {
						enqueue( [ id ], false );
					}, ( data.retry_after || 20 ) * 1000 );
				} else if ( 'ok' === ( payload && payload.state ) || ! payload || 'pending' !== payload.reason ) {
					view.retries = 0;
				}
			} );
		}, function( error ) {
			entry.ids.forEach( function( id ) {
				var view = model.view[ id ];
				if ( ! view ) {
					return;
				}
				view.loading = false;
				if ( ! view.payload ) {
					view.payload = { state: 'error', message: error.message, reason: 'request_failed' };
					view.payloadStamp = ( view.payloadStamp || 0 ) + 1;
					view.age = 0;
					view.receivedAt = Date.now();
				}
				drawTile( id );
			} );
		} ).then( finish, finish );

		function finish() {
			delete inflight[ entry.key ];
			running--;
			// New numbers arrived for other tiles: work every formula out again from them.
			if ( formulaDirty && 0 === queue.length && 0 === running ) {
				formulaDirty = false;
				var formulas = model.layout.tiles.filter( function( tile ) {
					return 'formula' === tile.source;
				} ).map( function( tile ) {
					return tile.id;
				} );
				if ( formulas.length ) {
					enqueue( formulas, false );
				}
			}
			if ( batch && 0 === queue.length && 0 === running ) {
				var done = batch;
				batch = null;
				var message = fmt( str( 'refreshedAll' ), done.total );
				if ( done.limited ) {
					message += ' ' + fmt( str( 'refreshedLimited' ), done.limited );
				}
				announce( message );
				$( '#smac-refresh-all' ).prop( 'disabled', false );
			}
			pump();
		}
	}

	/**
	 * Apply what the server says about tiles (after a save, or on page load): draw cached answers, queue the rest.
	 *
	 * @param {Object} server { tiles: [], state: {} }
	 * @param {boolean} onlyChanged Only touch tiles whose cache key changed or that are new.
	 */
	function applyServerState( server, onlyChanged ) {
		var toLoad = [];

		( server.tiles || [] ).forEach( function( tile ) {
			model.tiles[ tile.id ] = $.extend( {}, model.tiles[ tile.id ], tile );
		} );

		syncGrid();

		Object.keys( server.state || {} ).forEach( function( id ) {
			var info = server.state[ id ];
			var view = model.view[ id ];
			if ( ! view ) {
				return;
			}
			var changed = view.key !== info.key;
			view.rangeApplied = info.range_applied;
			view.rangeLabel = info.range_label;

			if ( onlyChanged && ! changed && view.payload ) {
				// A target is not part of the cache key, so a changed target arrives as a changed goal on the same figures.
				if ( info.payload && JSON.stringify( info.payload.goal || null ) !== JSON.stringify( view.payload.goal || null ) ) {
					setPayload( id, info );
				}
				drawTile( id );
				return;
			}

			view.key = info.key;
			view.retries = 0;
			if ( info.payload ) {
				setPayload( id, info );
			} else if ( changed ) {
				view.payload = null;
				view.drawn = null;
			}

			if ( 'fresh' !== info.status ) {
				toLoad.push( id );
				view.loading = true;
			}
			drawTile( id );
		} );

		if ( toLoad.length ) {
			enqueue( toLoad, false );
		}
	}

	/* ------------------------------------------------------------------ saving the layout */

	var saveChain = Promise.resolve();

	function saveLayout( layout ) {
		var result = saveChain.then( function() {
			return request( 'save', { id: B.dashboardId, layout: JSON.stringify( layout ) } );
		} );
		saveChain = result.catch( function() {} );
		return result;
	}

	/**
	 * Commit a changed layout.
	 *
	 * @param {Object}  next       The new layout.
	 * @param {boolean} optimistic Show the change at once and put things back if saving fails.
	 * @param {string}  message    Announced to screen readers on success.
	 * @return {Promise}
	 */
	function commit( next, optimistic, message ) {
		var previous = model.layout;
		if ( optimistic ) {
			model.layout = next;
			syncGrid();
		}

		return saveLayout( next ).then( function( data ) {
			clearError();
			model.layout = data.layout;
			applyServerState( data, true );
			if ( message ) {
				announce( message );
			}
			return data;
		}, function( error ) {
			if ( optimistic ) {
				model.layout = previous;
				syncGrid();
			}
			showError( error.message );
			throw error;
		} );
	}

	function layoutIndex( id ) {
		var index = -1;
		model.layout.tiles.forEach( function( tile, i ) {
			if ( tile.id === id ) {
				index = i;
			}
		} );
		return index;
	}

	/* ------------------------------------------------------------------ editing: move, resize, remove, overrides */

	function moveTile( id, delta, focusClass ) {
		var from = layoutIndex( id );
		var to = from + delta;
		if ( from < 0 || to < 0 || to >= model.layout.tiles.length ) {
			return;
		}
		var next = clone( model.layout );
		var item = next.tiles.splice( from, 1 )[ 0 ];
		next.tiles.splice( to, 0, item );
		var label = tileById( id ).label;
		commit( next, true, fmt( str( 'moved' ), label, to + 1, next.tiles.length ) ).catch( function() {} );
		announce( fmt( str( 'moved' ), label, to + 1, next.tiles.length ) );
		$tileEl( id ).find( focusClass ).trigger( 'focus' );
	}

	$grid.on( 'click', '.smac-up', function() {
		if ( 'true' !== this.getAttribute( 'aria-disabled' ) ) {
			moveTile( $( this ).closest( '.smac-tile' ).attr( 'data-tile' ), -1, '.smac-up' );
		}
	} );

	$grid.on( 'click', '.smac-down', function() {
		if ( 'true' !== this.getAttribute( 'aria-disabled' ) ) {
			moveTile( $( this ).closest( '.smac-tile' ).attr( 'data-tile' ), 1, '.smac-down' );
		}
	} );

	$grid.on( 'click', '.smac-size button', function() {
		var id = $( this ).closest( '.smac-tile' ).attr( 'data-tile' );
		var size = this.getAttribute( 'data-size' );
		var index = layoutIndex( id );
		if ( index < 0 || model.layout.tiles[ index ].size === size ) {
			return;
		}
		var next = clone( model.layout );
		next.tiles[ index ].size = size;
		commit( next, true, fmt( str( 'resized' ), tileById( id ).label, str( 'size' + size ) ) ).catch( function() {} );
	} );

	$grid.on( 'click', '.smac-remove', function() {
		var id = $( this ).closest( '.smac-tile' ).attr( 'data-tile' );
		var index = layoutIndex( id );
		if ( index < 0 ) {
			return;
		}
		var label = tileById( id ).label;
		var next = clone( model.layout );
		next.tiles.splice( index, 1 );
		commit( next, true, fmt( str( 'removed' ), label ) ).catch( function() {} );
	} );

	$grid.on( 'change', '.smac-tile-range', function() {
		var id = $( this ).closest( '.smac-tile' ).attr( 'data-tile' );
		var index = layoutIndex( id );
		var next = clone( model.layout );
		next.tiles[ index ].range = this.value ? { preset: this.value } : null;
		commit( next, false ).catch( function() {
			syncGrid();
		} );
	} );

	$grid.on( 'change', '.smac-tile-compare', function() {
		var id = $( this ).closest( '.smac-tile' ).attr( 'data-tile' );
		var index = layoutIndex( id );
		var next = clone( model.layout );
		next.tiles[ index ].compare = '' === this.value ? null : '1' === this.value;
		commit( next, false ).catch( function() {
			syncGrid();
		} );
	} );

	// Ask about this tile: the server writes the question from the cached figures and the chat opens with it filled in (never sent).
	$grid.on( 'click', '.smac-ask', function() {
		var $button = $( this );
		var id = $button.closest( '.smac-tile' ).attr( 'data-tile' );

		$button.prop( 'disabled', true );
		announce( str( 'asking' ) );
		request( 'ask', { id: B.dashboardId, tile: id } ).then( function( data ) {
			window.location.href = data.url;
		} ).catch( function( error ) {
			$button.prop( 'disabled', false );
			showError( error.message );
		} );
	} );

	$grid.on( 'click', '.smac-refresh', function() {
		refreshTile( $( this ).closest( '.smac-tile' ).attr( 'data-tile' ) );
	} );

	$( '#smac-edit' ).on( 'click', function() {
		setEdit( ! model.edit );
	} );

	function setEdit( on ) {
		model.edit = on;
		$grid.toggleClass( 'smac-edit', on );
		$( '#smac-edit' ).attr( 'aria-pressed', on ? 'true' : 'false' );
		$( '#smac-edit-label' ).text( on ? str( 'doneEditing' ) : str( 'edit' ) );

		if ( on ) {
			$grid.sortable( {
				items: '> .smac-tile',
				handle: '.smac-handle',
				tolerance: 'pointer',
				placeholder: 'smac-tile-ph',
				forcePlaceholderSize: true,
				start: function( event, ui ) {
					ui.placeholder.attr( 'data-size', ui.item.attr( 'data-size' ) );
				},
				update: function() {
					var order = $grid.children( '.smac-tile' ).map( function() {
						return this.getAttribute( 'data-tile' );
					} ).get();
					var next = clone( model.layout );
					var byId = {};
					next.tiles.forEach( function( tile ) {
						byId[ tile.id ] = tile;
					} );
					next.tiles = order.map( function( id ) {
						return byId[ id ];
					} );
					commit( next, true, str( 'reordered' ) ).catch( function() {} );
				}
			} );
		} else if ( $grid.hasClass( 'ui-sortable' ) ) {
			$grid.sortable( 'destroy' );
		}
	}

	/* ------------------------------------------------------------------ dashboard-level range and comparison */

	function todayIso( offsetDays ) {
		var d = new Date();
		d.setDate( d.getDate() + offsetDays );
		return d.getFullYear() + '-' + ( '0' + ( d.getMonth() + 1 ) ).slice( -2 ) + '-' + ( '0' + d.getDate() ).slice( -2 );
	}

	function applyRange( spec ) {
		var next = clone( model.layout );
		next.range = spec;
		commit( next, false, str( 'rangeChanged' ) ).catch( function() {
			$( '#smac-range' ).val( model.layout.range.preset );
		} );
	}

	$( '#smac-range' ).on( 'change', function() {
		if ( 'custom' === this.value ) {
			$( '#smac-custom-range' ).prop( 'hidden', false );
			if ( ! $( '#smac-range-start' ).val() ) {
				$( '#smac-range-start' ).val( todayIso( -29 ) );
				$( '#smac-range-end' ).val( todayIso( 0 ) );
			}
			applyCustomRange();
			return;
		}
		$( '#smac-custom-range' ).prop( 'hidden', true );
		applyRange( { preset: this.value } );
	} );

	function applyCustomRange() {
		var start = $( '#smac-range-start' ).val();
		var end = $( '#smac-range-end' ).val();
		if ( start && end && start <= end ) {
			applyRange( { preset: 'custom', start: start, end: end } );
		}
	}

	$( '#smac-range-start, #smac-range-end' ).on( 'change', applyCustomRange );

	document.addEventListener( 'aui:change', function( event ) {
		if ( event.target && 'smac-compare' === event.target.id ) {
			var next = clone( model.layout );
			next.compare = !! event.detail.value;
			commit( next, false, str( 'compareChanged' ) ).catch( function() {} );
		}
	} );

	$( '#smac-refresh-all' ).on( 'click', function() {
		var ids = model.layout.tiles.map( function( tile ) {
			return tile.id;
		} );
		if ( ! ids.length ) {
			return;
		}
		$( this ).prop( 'disabled', true );
		batch = { total: ids.length, limited: 0 };
		announce( str( 'refreshing' ) );
		enqueue( ids, true );
	} );

	/* ------------------------------------------------------------------ the Add tile picker */

	var pickerBuilt = false;
	var $list = $( '#smac-picker-list' );

	function shapeLabel( shape ) {
		return str( 'shape_' + shape );
	}

	function buildPicker() {
		$list.empty();

		( B.picker || [] ).forEach( function( group ) {
			var $group = $( '<section class="smac-pick-group"></section>' ).attr( 'data-group', group.id );
			var $head = $( '<div class="smac-pick-h"></div>' ).appendTo( $group );
			$head.append( el( 'h3', { 'class': 'smac-pick-t' }, group.label ) );
			$head.append( el( 'span', { 'class': 'aui-badge' + ( group.available ? ' aui-badge--ok' : '' ) }, group.available ? str( 'connected' ) : str( 'notAvailable' ) ) );

			if ( ! group.available ) {
				var $why = $( '<p class="aui-muted smac-pick-why"></p>' ).appendTo( $group );
				$why.append( document.createTextNode( group.reason + ' ' ) );
				if ( group.connect_url ) {
					$why.append( el( 'a', { href: group.connect_url }, str( 'connect' ) ) );
				}
				$group.append( el( 'p', { 'class': 'smac-pick-missing aui-muted' }, fmt( str( 'missingList' ), group.sources.length, group.sources.slice( 0, 4 ).map( function( s ) {
					return s.label;
				} ).join( ', ' ) ) ) );
				$list.append( $group );
				return;
			}

			var $rows = $( '<ul class="smac-pick-rows"></ul>' ).appendTo( $group );
			group.sources.forEach( function( source ) {
				var $row = $( '<li class="smac-pick-row"></li>' ).attr( 'data-search', ( source.label + ' ' + source.description + ' ' + group.label ).toLowerCase() );
				var $copy = $( '<div class="smac-pick-copy"></div>' ).appendTo( $row );
				$copy.append( el( 'span', { 'class': 'smac-pick-name' }, source.label ) );
				if ( source.description ) {
					$copy.append( el( 'span', { 'class': 'aui-muted smac-pick-desc' }, source.description ) );
				}
				var $shapes = $( '<div class="smac-pick-shapes"></div>' ).appendTo( $row );
				if ( source.available ) {
					SHAPE_ORDER.forEach( function( shape ) {
						if ( source.shapes.indexOf( shape ) > -1 ) {
							$shapes.append( el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--secondary aui-btn--sm smac-pick-add', 'data-source': source.id, 'data-shape': shape, 'aria-label': fmt( str( 'addAria' ), source.label, shapeLabel( shape ) ) }, shapeLabel( shape ) ) );
						}
					} );
				} else {
					$shapes.append( el( 'span', { 'class': 'aui-muted' }, str( 'needsConnection' ) ) );
				}
				$rows.append( $row );
			} );
			$list.append( $group );
		} );

		$list.append( el( 'p', { 'class': 'aui-muted smac-pick-none', hidden: 'hidden' }, str( 'pickerEmpty' ) ) );
		pickerBuilt = true;
	}

	$( document ).on( 'click', '[data-aui-open="smac-picker"]', function() {
		if ( ! pickerBuilt ) {
			buildPicker();
		}
		$( '#smac-picker-live' ).text( '' );
		window.setTimeout( function() {
			$( '#smac-picker-search' ).trigger( 'focus' );
		}, 0 );
	} );

	$( '#smac-picker-search' ).on( 'input', function() {
		var query = $.trim( this.value ).toLowerCase();
		var any = false;

		$list.find( '.smac-pick-group' ).each( function() {
			var $group = $( this );
			var $rows = $group.find( '.smac-pick-row' );
			if ( ! $rows.length ) {
				var text = $group.text().toLowerCase();
				var showMissing = ! query || text.indexOf( query ) > -1;
				$group.prop( 'hidden', ! showMissing );
				any = any || showMissing;
				return;
			}
			var visible = 0;
			$rows.each( function() {
				var match = ! query || this.getAttribute( 'data-search' ).indexOf( query ) > -1;
				this.hidden = ! match;
				visible += match ? 1 : 0;
			} );
			$group.prop( 'hidden', 0 === visible );
			any = any || visible > 0;
		} );

		$list.find( '.smac-pick-none' ).prop( 'hidden', any );
	} );

	$list.on( 'click', '.smac-pick-add', function() {
		var $button = $( this ).prop( 'disabled', true );
		var source = this.getAttribute( 'data-source' );
		var shape = this.getAttribute( 'data-shape' );
		var label = $button.closest( '.smac-pick-row' ).find( '.smac-pick-name' ).text();
		var next = clone( model.layout );
		next.tiles.push( { id: newId(), source: source, shape: shape, args: {}, ability: '', title: '', size: defaultSize( shape ), range: null, compare: null } );

		commit( next, false ).then( function() {
			$( '#smac-picker-live' ).text( fmt( str( 'added' ), label, shapeLabel( shape ) ) );
		}, function( error ) {
			$( '#smac-picker-live' ).text( error.message );
		} ).then( function() {
			$button.prop( 'disabled', false );
		} );
	} );

	function defaultSize( shape ) {
		return 'kpi' === shape ? 'S' : ( 'table' === shape ? 'L' : 'M' );
	}

	/* ------------------------------------------------------------------ targets */

	var targetId = null;

	function parseNumber( text ) {
		var clean = String( text || '' ).replace( /[,\s]/g, '' );
		return /^\d+(\.\d+)?$|^\.\d+$/.test( clean ) ? Number( clean ) : NaN;
	}

	$grid.on( 'click', '.smac-target-btn', function() {
		targetId = $( this ).closest( '.smac-tile' ).attr( 'data-tile' );
		var index = layoutIndex( targetId );
		var tile = model.layout.tiles[ index ];
		var target = tile && tile.target ? tile.target : null;
		var payload = model.view[ targetId ] ? model.view[ targetId ].payload : null;

		$( '#smac-target-for' ).text( fmt( str( 'targetFor' ), tileById( targetId ).label ) );
		$( '#smac-target-value' ).val( target ? String( target.value ) : '' ).removeAttr( 'aria-invalid' );
		$( '#smac-target-direction' ).val( target ? target.direction : 'higher' );
		// A percent, rate or average is judged as it is; money and counts are usually totals.
		$( '#smac-target-basis' ).val( target ? target.basis : ( payload && '%' === payload.unit ? 'rate' : 'total' ) );
		$( '#smac-target-msg' ).text( '' );
		$( '#smac-target-remove' ).prop( 'hidden', ! target );
		openDialog( 'smac-target-dialog', '#smac-target-value' );
	} );

	function saveTarget( target ) {
		var index = layoutIndex( targetId );
		if ( index < 0 ) {
			closeDialog( 'smac-target-dialog' );
			return;
		}
		var label = tileById( targetId ).label;
		var next = clone( model.layout );
		next.tiles[ index ].target = target;
		$( '#smac-target-save, #smac-target-remove' ).prop( 'disabled', true );
		commit( next, false, fmt( str( target ? 'targetSaved' : 'targetRemoved' ), label ) ).then( function() {
			closeDialog( 'smac-target-dialog' );
		}, function( error ) {
			$( '#smac-target-msg' ).text( error.message );
		} ).then( function() {
			$( '#smac-target-save, #smac-target-remove' ).prop( 'disabled', false );
		} );
	}

	$( '#smac-target-form' ).on( 'submit', function( event ) {
		event.preventDefault();
		var value = parseNumber( $( '#smac-target-value' ).val() );
		if ( ! isFinite( value ) || value <= 0 ) {
			$( '#smac-target-value' ).attr( 'aria-invalid', 'true' ).trigger( 'focus' );
			$( '#smac-target-msg' ).text( str( 'targetInvalid' ) );
			return;
		}
		$( '#smac-target-value' ).removeAttr( 'aria-invalid' );
		saveTarget( { value: value, direction: $( '#smac-target-direction' ).val(), basis: $( '#smac-target-basis' ).val() } );
	} );

	$( '#smac-target-remove' ).on( 'click', function() {
		saveTarget( null );
	} );

	/* ------------------------------------------------------------------ formula tiles */

	var LETTERS = 'abcdefghijkl'.split( '' );
	var formulaEditId = null;
	var formulaTimer = null;
	var formulaSeq = 0;
	var formulaOk = false;

	function kpiChoices( excludeId ) {
		return model.layout.tiles.filter( function( tile ) {
			return 'kpi' === tile.shape && tile.id !== excludeId && tileById( tile.id );
		} ).map( function( tile ) {
			return { id: tile.id, label: tileById( tile.id ).label };
		} );
	}

	function addFormulaRow( letter, selected, choices ) {
		var rows = document.getElementById( 'smac-formula-rows' );
		var row = el( 'div', { 'class': 'smac-formula-row', 'data-letter': letter } );
		var id = 'smac-formula-in-' + letter;
		row.appendChild( el( 'label', { 'class': 'smac-formula-letter', 'for': id }, letter.toUpperCase() ) );
		var select = el( 'select', { 'class': 'aui-select', id: id, 'aria-label': fmt( str( 'formulaInputAria' ), letter.toUpperCase() ) } );
		select.appendChild( el( 'option', { value: '' }, str( 'formulaPick' ) ) );
		choices.forEach( function( choice ) {
			var option = el( 'option', { value: choice.id }, choice.label );
			if ( choice.id === selected ) {
				option.selected = true;
			}
			select.appendChild( option );
		} );
		row.appendChild( select );
		if ( rows.children.length >= 2 ) {
			row.appendChild( el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--ghost aui-btn--sm smac-formula-drop', 'aria-label': fmt( str( 'formulaDropAria' ), letter.toUpperCase() ) }, str( 'remove' ) ) );
		}
		rows.appendChild( row );
	}

	function formulaForm() {
		var inputs = {};
		$( '#smac-formula-rows .smac-formula-row' ).each( function() {
			var value = $( this ).find( 'select' ).val();
			if ( value ) {
				inputs[ this.getAttribute( 'data-letter' ) ] = value;
			}
		} );
		return { expression: $.trim( $( '#smac-formula-expr' ).val() ), unit: $( '#smac-formula-unit' ).val(), inputs: inputs };
	}

	function openFormula( editId ) {
		formulaEditId = editId || null;
		var choices = kpiChoices( formulaEditId );
		var current = formulaEditId ? model.layout.tiles[ layoutIndex( formulaEditId ) ] : null;
		var args = current && current.args ? current.args : {};
		var inputs = args.inputs || {};

		$( '#smac-formula-title' ).text( str( formulaEditId ? 'formulaEditTitle' : 'formulaAddTitle' ) );
		$( '#smac-formula-name' ).val( current ? tileById( current.id ).label : '' );
		$( '#smac-formula-expr' ).val( args.expression || '' );
		$( '#smac-formula-unit' ).val( args.unit || 'auto' );
		$( '#smac-formula-rows' ).empty();
		var letters = Object.keys( inputs ).length ? Object.keys( inputs ) : [ 'a', 'b' ];
		letters.forEach( function( letter ) {
			addFormulaRow( letter, inputs[ letter ] || '', choices );
		} );
		$( '#smac-formula-none' ).prop( 'hidden', choices.length > 0 );
		$( '#smac-formula-more' ).prop( 'hidden', 0 === choices.length );
		$( '#smac-formula-msg' ).removeClass( 'is-ok is-bad' ).text( '' );
		formulaOk = false;
		openDialog( 'smac-formula-dialog', choices.length ? ( formulaEditId ? '#smac-formula-expr' : '#smac-formula-name' ) : '#smac-formula-name' );
		if ( formulaEditId ) {
			checkFormula();
		}
	}

	function checkFormula() {
		window.clearTimeout( formulaTimer );
		var form = formulaForm();
		var $msg = $( '#smac-formula-msg' );
		var seq = ++formulaSeq;
		formulaOk = false;

		if ( ! form.expression ) {
			$msg.removeClass( 'is-ok is-bad' ).text( '' );
			return Promise.resolve( false );
		}

		$msg.removeClass( 'is-ok is-bad' ).text( str( 'formulaChecking' ) );
		return request( 'formula_check', { id: B.dashboardId, expression: form.expression, unit: form.unit, inputs: JSON.stringify( form.inputs ), tile: formulaEditId || '' } ).then( function( data ) {
			if ( seq === formulaSeq ) {
				formulaOk = true;
				$msg.removeClass( 'is-bad' ).addClass( 'is-ok' ).text( data.message );
			}
			return true;
		}, function( error ) {
			if ( seq === formulaSeq ) {
				$msg.removeClass( 'is-ok' ).addClass( 'is-bad' ).text( error.message );
			}
			return false;
		} );
	}

	function queueFormulaCheck() {
		window.clearTimeout( formulaTimer );
		formulaOk = false;
		formulaTimer = window.setTimeout( checkFormula, 350 );
	}

	$( '#smac-add-formula' ).on( 'click', function() {
		openFormula( null );
	} );

	$grid.on( 'click', '.smac-formula-edit', function() {
		openFormula( $( this ).closest( '.smac-tile' ).attr( 'data-tile' ) );
	} );

	$( '#smac-formula-more' ).on( 'click', function() {
		var used = {};
		$( '#smac-formula-rows .smac-formula-row' ).each( function() {
			used[ this.getAttribute( 'data-letter' ) ] = true;
		} );
		var free = LETTERS.filter( function( letter ) {
			return ! used[ letter ];
		} )[ 0 ];
		if ( free ) {
			addFormulaRow( free, '', kpiChoices( formulaEditId ) );
			$( '#smac-formula-in-' + free ).trigger( 'focus' );
		}
	} );

	$( '#smac-formula-rows' ).on( 'click', '.smac-formula-drop', function() {
		$( this ).closest( '.smac-formula-row' ).remove();
		queueFormulaCheck();
	} );

	$( '#smac-formula-rows' ).on( 'change', 'select', queueFormulaCheck );
	$( '#smac-formula-expr' ).on( 'input', queueFormulaCheck );
	$( '#smac-formula-unit' ).on( 'change', queueFormulaCheck );

	// A name made from the formula itself when none is typed, for example "Revenue ÷ Paid orders".
	function defaultFormulaName( form ) {
		var labels = {};
		kpiChoices( formulaEditId ).forEach( function( choice ) {
			Object.keys( form.inputs ).forEach( function( letter ) {
				if ( form.inputs[ letter ] === choice.id ) {
					labels[ letter ] = choice.label;
				}
			} );
		} );
		var text = form.expression.replace( /[A-Za-z][A-Za-z0-9_]*/g, function( word ) {
			return labels[ word.toLowerCase() ] || word;
		} ).replace( /\*/g, '\u00d7' ).replace( /\//g, '\u00f7' ).replace( /\s+/g, ' ' );
		return text.length > 80 ? text.slice( 0, 79 ) + '\u2026' : text;
	}

	$( '#smac-formula-form' ).on( 'submit', function( event ) {
		event.preventDefault();
		var form = formulaForm();
		var $save = $( '#smac-formula-save' ).prop( 'disabled', true );

		checkFormula().then( function( ok ) {
			if ( ! ok ) {
				$( '#smac-formula-expr' ).trigger( 'focus' );
				return null;
			}
			var name = $.trim( $( '#smac-formula-name' ).val() ) || defaultFormulaName( form );
			var next = clone( model.layout );
			var args = { expression: form.expression, unit: form.unit, inputs: form.inputs };

			if ( formulaEditId ) {
				var index = layoutIndex( formulaEditId );
				next.tiles[ index ].args = args;
				next.tiles[ index ].title = name;
			} else {
				next.tiles.push( { id: newId(), source: 'formula', shape: 'kpi', args: args, ability: '', title: name, size: 'S', range: null, compare: null, target: null } );
			}

			return commit( next, false, fmt( str( formulaEditId ? 'formulaUpdated' : 'formulaAdded' ), name ) ).then( function() {
				closeDialog( 'smac-formula-dialog' );
			}, function( error ) {
				$( '#smac-formula-msg' ).removeClass( 'is-ok' ).addClass( 'is-bad' ).text( error.message );
			} );
		} ).then( function() {
			$save.prop( 'disabled', false );
		} );
	} );

	/* ------------------------------------------------------------------ start */

	( B.tiles || [] ).forEach( function( tile ) {
		model.tiles[ tile.id ] = tile;
	} );
	syncGrid();
	applyServerState( { tiles: B.tiles, state: B.state }, false );

	window.setInterval( function() {
		Object.keys( model.view ).forEach( updateFooter );
	}, 30000 );

	window.specfluxMacBuilderApi = { enqueue: enqueue, commit: commit, model: model };
}( jQuery ) );
