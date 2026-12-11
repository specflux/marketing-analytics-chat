/**
 * Dashboard tile renderers for Specflux Marketing Analytics Chat.
 *
 * Draws a tile payload (see includes/dashboard/class-tile-payload.php) into a
 * container: kpi (with sparkline), trend (with an optional comparison line),
 * bar, funnel and a plain table, plus the four empty states and a loading state.
 * Dependency-free SVG and DOM, no chart library, no remote code, no jQuery.
 * Every chart gets an aria-label summary and a visible "Show as table" toggle;
 * all text goes in through textContent, never innerHTML.
 *
 * Public API (window.specfluxMacTiles):
 *   render( container, payload, options ) -> { destroy() }
 *   loading( container, label )
 *   sparkline( values, options ) -> SVGElement | null
 *   summary( payload ) -> string                (the aria-label text)
 *   format.number / format.value / format.delta / format.date
 * options: { onRetry: function, connectUrl: string, showTable: bool, toggleSlot: Element (where the Show as table button goes; default: below the chart) }
 *
 * @package Specflux_Marketing_Analytics
 */

/* global specfluxMacTilesConfig, ResizeObserver */
( function( root ) {
	'use strict';

	var SVG_NS = 'http://www.w3.org/2000/svg';
	var cfg = root.specfluxMacTilesConfig || {};
	var strings = cfg.i18n || {};
	var locale = cfg.locale || ( root.document && root.document.documentElement.lang ) || undefined;

	var DEFAULTS = {
		showTable: 'Show as table',
		showChart: 'Show as chart',
		retry: 'Retry',
		connect: 'Connect',
		loading: 'Loading',
		notReported: 'Not reported',
		previous: 'Previous period',
		thisPeriod: 'This period',
		up: 'up',
		down: 'down',
		vsPrevious: 'compared with the previous period',
		showing: 'Showing %1$s of %2$s rows',
		trendSummary: 'Line chart, %1$s points from %2$s to %3$s. Latest %4$s, highest %5$s, lowest %6$s.',
		trendCompared: ' A dashed line shows the previous period.',
		markersSummary: ' %s points on the line are marked.',
		markerKey: 'Anomaly',
		markerColumn: 'Marker',
		markerTitle: '%1$s: %2$s (%3$s severity)',
		markersListLabel: 'Marked points',
		severity_low: 'low',
		severity_medium: 'medium',
		severity_high: 'high',
		severity_critical: 'critical',
		barSummary: 'Bar chart with %1$s bars. Largest: %2$s.',
		funnelSummary: 'Funnel with %1$s stages: %2$s.',
		sparkSummary: 'Trend over %1$s points, from %2$s to %3$s.',
		stage: '%1$s %2$s (%3$s of the previous stage)',
		stageFirst: '%1$s %2$s',
		basis: 'Counts: %s',
		date: 'Date',
		value: 'Value',
		label: 'Label',
		stageCol: 'Stage',
		rate: 'Rate from previous stage',
		chartTable: 'Chart data',
		tableLabel: '%s, table (scrolls sideways)',
		tableLabelPlain: 'Table (scrolls sideways)',
		more: 'More',
		less: 'Less',
		noteAbout: 'About this figure',
		goalOfTarget: '%s of target',
		goalTarget: 'Target %s',
		goalLower: 'Lower is better.',
		goalPace: 'Pace so far: %1$s expected by day %2$s of %3$s (target × %2$s ÷ %3$s).',
		goalMet: 'Target met',
		goalAhead: 'Ahead of pace',
		goalNear: 'Close to target',
		goalNearPace: 'Just behind pace',
		goalBehind: 'Behind pace',
		goalMissed: 'Target missed',
		goalOver: 'Over target',
		goalAria: 'Progress toward the target: %s'
	};

	/**
	 * Translated string with %1$s style placeholders filled in.
	 *
	 * @param {string} key  String key.
	 * @param {...*}   args Values for the placeholders.
	 * @return {string}
	 */
	function t( key ) {
		var text = strings[ key ] || DEFAULTS[ key ] || key;
		var args = Array.prototype.slice.call( arguments, 1 );
		return text.replace( /%(\d+\$)?s/g, function( match, index ) {
			var i = index ? parseInt( index, 10 ) - 1 : 0;
			return undefined === args[ i ] ? '' : String( args[ i ] );
		} );
	}

	function el( tag, attrs, text ) {
		var node = root.document.createElement( tag );
		setAttrs( node, attrs );
		if ( undefined !== text && null !== text ) {
			node.textContent = text;
		}
		return node;
	}

	function svgEl( tag, attrs, text ) {
		var node = root.document.createElementNS( SVG_NS, tag );
		setAttrs( node, attrs );
		if ( undefined !== text && null !== text ) {
			node.textContent = text;
		}
		return node;
	}

	function setAttrs( node, attrs ) {
		if ( ! attrs ) {
			return;
		}
		Object.keys( attrs ).forEach( function( name ) {
			if ( null !== attrs[ name ] && undefined !== attrs[ name ] && false !== attrs[ name ] ) {
				node.setAttribute( name, attrs[ name ] );
			}
		} );
	}

	/* ------------------------------------------------------------------ formatting */

	var nf = {};

	function numberFormat( key, options ) {
		if ( ! nf[ key ] ) {
			try {
				nf[ key ] = new Intl.NumberFormat( locale, options );
			} catch ( e ) {
				nf[ key ] = new Intl.NumberFormat( undefined, options );
			}
		}
		return nf[ key ];
	}

	/**
	 * Locale number: whole numbers from 1000 up, otherwise at most two decimals.
	 *
	 * @param {number} value Value.
	 * @return {string}
	 */
	function formatNumber( value ) {
		if ( 'number' !== typeof value || ! isFinite( value ) ) {
			return '';
		}
		return numberFormat( Math.abs( value ) >= 1000 ? 'n0' : 'n2', { maximumFractionDigits: Math.abs( value ) >= 1000 ? 0 : 2 } ).format( value );
	}

	function formatCompact( value ) {
		if ( Math.abs( value ) < 1000 ) {
			return formatNumber( value );
		}
		return numberFormat( 'compact', { notation: 'compact', maximumFractionDigits: 1 } ).format( value );
	}

	function isCurrency( unit ) {
		return /^[A-Z]{3}$/.test( unit || '' );
	}

	function formatSeconds( value ) {
		var total = Math.round( value );
		if ( total < 60 ) {
			return total + 's';
		}
		var minutes = Math.floor( total / 60 );
		var seconds = total % 60;
		return minutes + 'm ' + ( seconds < 10 ? '0' : '' ) + seconds + 's';
	}

	/**
	 * A value with its unit: a currency code, %, s, /100 or free text.
	 *
	 * @param {number} value Value.
	 * @param {string} unit  Unit label from the payload.
	 * @param {boolean} compact Use compact notation for axis labels.
	 * @return {string}
	 */
	function formatValue( value, unit, compact ) {
		if ( 'number' !== typeof value || ! isFinite( value ) ) {
			return '';
		}
		unit = unit || '';
		if ( isCurrency( unit ) ) {
			try {
				return numberFormat( 'c' + unit + ( compact ? 'k' : ( Math.abs( value ) >= 1000 ? '0' : '2' ) ), compact ? { style: 'currency', currency: unit, notation: 'compact', maximumFractionDigits: 1 } : { style: 'currency', currency: unit, maximumFractionDigits: Math.abs( value ) >= 1000 ? 0 : 2 } ).format( value );
			} catch ( e ) {
				return formatNumber( value ) + ' ' + unit;
			}
		}
		var text = compact ? formatCompact( value ) : formatNumber( value );
		if ( '%' === unit ) {
			return text + '%';
		}
		if ( 's' === unit ) {
			return formatSeconds( value );
		}
		if ( 'x' === unit ) {
			return text + '\u00d7';
		}
		if ( '' === unit ) {
			return text;
		}
		return text + ' ' + unit;
	}

	function formatDelta( pct ) {
		if ( 'number' !== typeof pct || ! isFinite( pct ) ) {
			return '';
		}
		var rounded = Math.abs( pct ) >= 100 ? Math.round( pct ) : Math.round( pct * 10 ) / 10;
		return ( rounded > 0 ? '+' : '' ) + rounded.toLocaleString( locale ) + '%';
	}

	function parseDate( raw ) {
		var s = String( raw );
		if ( /^\d{8}$/.test( s ) ) {
			s = s.slice( 0, 4 ) + '-' + s.slice( 4, 6 ) + '-' + s.slice( 6 );
		}
		if ( /^\d{4}-\d{2}-\d{2}$/.test( s ) ) {
			return new Date( s + 'T00:00:00' );
		}
		return null;
	}

	function formatDate( raw ) {
		var d = parseDate( raw );
		if ( ! d || isNaN( d.getTime() ) ) {
			return String( raw );
		}
		return d.toLocaleDateString( locale, { month: 'short', day: 'numeric' } );
	}

	function formatCell( value, column, unit ) {
		if ( null === value || undefined === value || '' === value ) {
			return null;
		}
		var type = column.type || 'text';
		if ( 'number' === type && 'number' === typeof value ) {
			return formatNumber( value );
		}
		if ( 'percent' === type && 'number' === typeof value ) {
			return formatNumber( value ) + '%';
		}
		if ( 'currency' === type && 'number' === typeof value ) {
			return isCurrency( unit ) ? formatValue( value, unit ) : numberFormat( 'cur2', { minimumFractionDigits: 2, maximumFractionDigits: 2 } ).format( value );
		}
		if ( 'date' === type ) {
			return formatDate( value );
		}
		return String( value );
	}

	function truncate( text, max ) {
		text = String( text );
		return text.length > max ? text.slice( 0, Math.max( 1, max - 1 ) ) + '…' : text;
	}

	/* ------------------------------------------------------------------ markers */

	var SEVERITIES = [ 'low', 'medium', 'high', 'critical' ];

	/**
	 * The markers of a trend payload that are well formed (date, label, known severity).
	 *
	 * @param {Object} payload Trend payload.
	 * @return {Array}
	 */
	function markersOf( payload ) {
		if ( ! Array.isArray( payload.markers ) ) {
			return [];
		}
		return payload.markers.filter( function( m ) {
			return m && 'string' === typeof m.date && 'string' === typeof m.label && m.label;
		} ).map( function( m ) {
			return { date: m.date, label: m.label, severity: SEVERITIES.indexOf( m.severity ) > -1 ? m.severity : 'medium' };
		} );
	}

	function markerText( marker ) {
		return t( 'markerTitle', formatDate( marker.date ), marker.label, t( 'severity_' + marker.severity ) );
	}

	/* ------------------------------------------------------------------ summaries */

	function seriesStats( series ) {
		var hi = series[ 0 ];
		var lo = series[ 0 ];
		series.forEach( function( point ) {
			if ( point.value > hi.value ) {
				hi = point;
			}
			if ( point.value < lo.value ) {
				lo = point;
			}
		} );
		return { hi: hi, lo: lo, last: series[ series.length - 1 ], first: series[ 0 ] };
	}

	/**
	 * The text read out for a chart (also the aria-label).
	 *
	 * @param {Object} payload Tile payload in the ok state.
	 * @return {string}
	 */
	function summary( payload ) {
		var unit = payload.unit || '';
		var text = '';
		var s;

		switch ( payload.shape ) {
			case 'kpi':
				text = formatValue( payload.value, unit );
				if ( null !== payload.delta_pct && undefined !== payload.delta_pct ) {
					text += ', ' + t( payload.delta_pct < 0 ? 'down' : 'up' ) + ' ' + formatDelta( Math.abs( payload.delta_pct ) ).replace( '+', '' ) + ' ' + t( 'vsPrevious' );
				}
				return text + '.';
			case 'trend':
				s = seriesStats( payload.series );
				text = t( 'trendSummary', payload.series.length, formatDate( s.first.date ), formatDate( s.last.date ), formatValue( s.last.value, unit ), formatValue( s.hi.value, unit ) + ' (' + formatDate( s.hi.date ) + ')', formatValue( s.lo.value, unit ) + ' (' + formatDate( s.lo.date ) + ')' );
				text = payload.comparison ? text + t( 'trendCompared' ) : text;
				return markersOf( payload ).length ? text + t( 'markersSummary', markersOf( payload ).length ) : text;
			case 'bar':
				return t( 'barSummary', payload.labels.length, payload.labels.slice( 0, 3 ).map( function( label, i ) {
					return label + ' ' + formatValue( payload.values[ i ], unit );
				} ).join( ', ' ) );
			case 'funnel':
				return t( 'funnelSummary', payload.stages.length, payload.stages.map( function( stage ) {
					return null === stage.rate_from_previous || undefined === stage.rate_from_previous ? t( 'stageFirst', stage.label, formatNumber( stage.value ) ) : t( 'stage', stage.label, formatNumber( stage.value ), formatNumber( stage.rate_from_previous ) + '%' );
				} ).join( '; ' ) );
			default:
				return '';
		}
	}

	/* ------------------------------------------------------------------ charts */

	/**
	 * Small inline line (the kit's .aui-spark), or null when there are fewer than two points.
	 *
	 * @param {Array}  values  Numbers or {date,value} points.
	 * @param {Object} options { width, height, label }.
	 * @return {SVGElement|null}
	 */
	function sparkline( values, options ) {
		options = options || {};
		var nums = ( values || [] ).map( function( v ) {
			return v && 'object' === typeof v ? v.value : v;
		} ).filter( function( v ) {
			return 'number' === typeof v && isFinite( v );
		} );
		if ( nums.length < 2 ) {
			return null;
		}

		var w = options.width || 96;
		var h = options.height || 32;
		var pad = 3;
		var min = Math.min.apply( null, nums );
		var max = Math.max.apply( null, nums );
		if ( max === min ) {
			max = min + 1;
		}
		var step = ( w - pad * 2 ) / ( nums.length - 1 );
		var points = nums.map( function( v, i ) {
			return ( pad + i * step ).toFixed( 1 ) + ',' + ( h - pad - ( ( v - min ) / ( max - min ) ) * ( h - pad * 2 ) ).toFixed( 1 );
		} );
		var last = points[ points.length - 1 ].split( ',' );

		var svg = svgEl( 'svg', { 'class': 'aui-spark smac-spark', width: w, height: h, viewBox: '0 0 ' + w + ' ' + h, role: 'img', 'aria-label': options.label || '', focusable: 'false' } );
		svg.appendChild( svgEl( 'polyline', { points: points.join( ' ' ) } ) );
		svg.appendChild( svgEl( 'circle', { cx: last[ 0 ], cy: last[ 1 ], r: 2.5 } ) );
		return svg;
	}

	function baseSvg( width, height, label ) {
		return svgEl( 'svg', { 'class': 'smac-chart', width: width, height: height, viewBox: '0 0 ' + width + ' ' + height, role: 'img', 'aria-label': label, focusable: 'false' } );
	}

	/**
	 * Round axis bounds to a "nice" step (1, 2, 2.5, 5 times a power of ten).
	 *
	 * @param {number} lo        Lowest value.
	 * @param {number} hi        Highest value.
	 * @param {number} intervals Number of gaps between gridlines.
	 * @return {{lo: number, hi: number, ticks: number[]}}
	 */
	function niceScale( lo, hi, intervals ) {
		var raw = ( hi - lo ) / intervals;
		var pow = Math.pow( 10, Math.floor( Math.log( raw ) / Math.LN10 ) );
		var step = pow;
		[ 1, 2, 2.5, 5, 10 ].some( function( m ) {
			step = m * pow;
			return step >= raw;
		} );
		var niceLo = Math.floor( lo / step ) * step;
		var niceHi = Math.ceil( hi / step ) * step;
		var ticks = [];
		for ( var v = niceLo; v <= niceHi + step / 2; v += step ) {
			ticks.push( Math.round( v / step * 1000 ) / 1000 * step );
		}
		return { lo: niceLo, hi: niceHi, ticks: ticks };
	}

	function drawTrend( payload, width ) {
		var unit = payload.unit || '';
		var height = 168;
		var left = 44;
		var right = 8;
		var top = 10;
		var bottom = 22;
		var series = payload.series;
		var comparison = payload.comparison || [];
		var all = series.concat( comparison ).map( function( p ) {
			return p.value;
		} );
		var max = Math.max.apply( null, all );
		var min = Math.min.apply( null, all );
		var lo = ( min >= 0 && min <= max * 0.6 ) ? 0 : min - ( max - min ) * 0.1;
		var scale = niceScale( lo, max === lo ? lo + 1 : max, 2 );
		lo = scale.lo;
		var hi = scale.hi;
		var plotW = Math.max( 40, width - left - right );
		var plotH = height - top - bottom;
		var svg = baseSvg( width, height, summary( payload ) );

		function x( i, count ) {
			return left + ( count < 2 ? plotW / 2 : ( i / ( count - 1 ) ) * plotW );
		}
		function y( v ) {
			return top + plotH - ( ( v - lo ) / ( hi - lo ) ) * plotH;
		}

		scale.ticks.forEach( function( tick, i ) {
			var ty = y( tick );
			svg.appendChild( svgEl( 'line', { 'class': 'smac-grid', x1: left, x2: width - right, y1: ty, y2: ty } ) );
			svg.appendChild( svgEl( 'text', { 'class': 'smac-axis', x: left - 6, y: ty + 4, 'text-anchor': 'end' }, formatValue( tick, unit, true ) ) );
		} );

		var count = series.length;
		var line = function( points, count2 ) {
			return points.map( function( p, i ) {
				return x( i, count2 ).toFixed( 1 ) + ',' + y( p.value ).toFixed( 1 );
			} ).join( ' ' );
		};

		if ( comparison.length > 1 ) {
			svg.appendChild( svgEl( 'polyline', { 'class': 'smac-line smac-line--prev', points: line( comparison, comparison.length ) } ) );
		}

		if ( count > 1 ) {
			var area = line( series, count ) + ' ' + x( count - 1, count ).toFixed( 1 ) + ',' + ( top + plotH ) + ' ' + x( 0, count ).toFixed( 1 ) + ',' + ( top + plotH );
			svg.appendChild( svgEl( 'polygon', { 'class': 'smac-area', points: area } ) );
			svg.appendChild( svgEl( 'polyline', { 'class': 'smac-line', points: line( series, count ) } ) );
		}

		// One focusable-by-hover dot per point; the native tooltip carries date and value.
		series.forEach( function( p, i ) {
			var dot = svgEl( 'circle', { 'class': i === count - 1 || count < 2 ? 'smac-dot smac-dot--last' : 'smac-dot', cx: x( i, count ).toFixed( 1 ), cy: y( p.value ).toFixed( 1 ), r: i === count - 1 || count < 2 ? 3.5 : ( count > 60 ? 2 : 3 ) } );
			dot.appendChild( svgEl( 'title', null, formatDate( p.date ) + ': ' + formatValue( p.value, unit ) ) );
			svg.appendChild( dot );
		} );

		// Anomaly markers sit on the real point for their date: a ring in the severity colour, with the text in a native tooltip.
		markersOf( payload ).forEach( function( marker ) {
			var at = -1;
			series.forEach( function( p, i ) {
				if ( p.date === marker.date ) {
					at = i;
				}
			} );
			if ( at < 0 ) {
				return;
			}
			var dot = svgEl( 'circle', { 'class': 'smac-marker smac-marker--' + marker.severity, cx: x( at, count ).toFixed( 1 ), cy: y( series[ at ].value ).toFixed( 1 ), r: 'critical' === marker.severity ? 6 : 5, 'data-smac-marker': markerText( marker ) } );
			dot.appendChild( svgEl( 'title', null, markerText( marker ) ) );
			svg.appendChild( dot );
		} );

		svg.appendChild( svgEl( 'text', { 'class': 'smac-axis', x: left, y: height - 6, 'text-anchor': 'start' }, formatDate( series[ 0 ].date ) ) );
		if ( count > 1 ) {
			svg.appendChild( svgEl( 'text', { 'class': 'smac-axis', x: width - right, y: height - 6, 'text-anchor': 'end' }, formatDate( series[ count - 1 ].date ) ) );
		}
		return svg;
	}

	function drawBar( payload, width ) {
		var unit = payload.unit || '';
		var rowH = 24;
		var count = payload.labels.length;
		var height = count * rowH + 4;
		var valueW = 64;
		var labelW = Math.min( 150, Math.max( 70, Math.round( width * 0.36 ) ) );
		var trackW = Math.max( 30, width - labelW - valueW - 12 );
		var max = Math.max.apply( null, payload.values.concat( [ 0 ] ) );
		var min = Math.min.apply( null, payload.values.concat( [ 0 ] ) );
		var span = max - min || 1;
		var zeroX = labelW + 6 + ( ( 0 - min ) / span ) * trackW;
		var svg = baseSvg( width, height, summary( payload ) );

		payload.labels.forEach( function( label, i ) {
			var yy = 2 + i * rowH;
			var value = payload.values[ i ];
			var barX = labelW + 6 + ( ( Math.min( value, 0 ) - min ) / span ) * trackW;
			var barW = Math.max( 2, ( Math.abs( value ) / span ) * trackW );
			var text = svgEl( 'text', { 'class': 'smac-label', x: 0, y: yy + 15 }, truncate( label, Math.floor( labelW / 6.4 ) ) );
			text.appendChild( svgEl( 'title', null, label ) );
			svg.appendChild( text );
			var bar = svgEl( 'rect', { 'class': 'smac-bar', x: barX.toFixed( 1 ), y: yy + 4, width: barW.toFixed( 1 ), height: rowH - 10, rx: 3 } );
			bar.appendChild( svgEl( 'title', null, label + ': ' + formatValue( value, unit ) ) );
			svg.appendChild( bar );
			svg.appendChild( svgEl( 'text', { 'class': 'smac-value', x: width, y: yy + 15, 'text-anchor': 'end' }, formatValue( value, unit, true ) ) );
		} );

		if ( min < 0 ) {
			svg.appendChild( svgEl( 'line', { 'class': 'smac-grid smac-grid--zero', x1: zeroX, x2: zeroX, y1: 0, y2: height } ) );
		}
		return svg;
	}

	function drawFunnel( payload, width ) {
		var stages = payload.stages;
		var rowH = 46;
		var height = stages.length * rowH;
		var max = Math.max.apply( null, stages.map( function( s ) {
			return s.value;
		} ) ) || 1;
		var svg = baseSvg( width, height, summary( payload ) );

		stages.forEach( function( stage, i ) {
			var yy = i * rowH;
			var barW = Math.max( 4, ( stage.value / max ) * width );
			svg.appendChild( svgEl( 'text', { 'class': 'smac-label', x: 0, y: yy + 14 }, truncate( stage.label, Math.floor( ( width * 0.62 ) / 6.4 ) ) ) );
			var rate = ( null === stage.rate_from_previous || undefined === stage.rate_from_previous ) ? '' : '  ·  ' + formatNumber( stage.rate_from_previous ) + '%';
			svg.appendChild( svgEl( 'text', { 'class': 'smac-value', x: width, y: yy + 14, 'text-anchor': 'end' }, formatNumber( stage.value ) + rate ) );
			var bar = svgEl( 'rect', { 'class': 'smac-bar smac-bar--stage', x: 0, y: yy + 20, width: barW.toFixed( 1 ), height: 16, rx: 3 } );
			bar.setAttribute( 'fill-opacity', String( Math.max( 0.45, 1 - i * 0.14 ) ) );
			bar.appendChild( svgEl( 'title', null, stage.label + ': ' + formatNumber( stage.value ) ) );
			svg.appendChild( bar );
		} );
		return svg;
	}

	/* ------------------------------------------------------------------ tables */

	function buildTable( columns, rows, unit, caption, label ) {
		// A scroll region must be reachable and named for keyboard and screen reader users: wide tables scroll sideways inside the card.
		var wrap = el( 'div', {
			'class': 'aui-table-wrap smac-table-wrap',
			role: 'region',
			tabindex: '0',
			'aria-label': label ? t( 'tableLabel', label ) : t( 'tableLabelPlain' )
		} );
		var table = el( 'table', { 'class': 'aui-table smac-table' } );
		table.appendChild( el( 'caption', { 'class': 'aui-sr' }, caption ) );
		var head = el( 'tr' );
		columns.forEach( function( column ) {
			var numeric = 'text' !== column.type && 'date' !== column.type;
			head.appendChild( el( 'th', { scope: 'col', 'class': numeric ? 'aui-r' : null }, column.label ) );
		} );
		table.appendChild( el( 'thead' ) ).appendChild( head );
		var body = el( 'tbody' );
		rows.forEach( function( row ) {
			var tr = el( 'tr' );
			columns.forEach( function( column ) {
				var numeric = 'text' !== column.type && 'date' !== column.type;
				var text = formatCell( row[ column.key ], column, unit );
				var td = el( 'td', { 'class': numeric ? 'aui-r aui-num' : null } );
				if ( null === text && column.blank ) {
					td.textContent = '';
				} else if ( null === text ) {
					td.appendChild( el( 'span', { 'class': 'smac-null', 'aria-hidden': 'true' }, '–' ) );
					td.appendChild( el( 'span', { 'class': 'aui-sr' }, t( 'notReported' ) ) );
				} else {
					td.textContent = text;
				}
				tr.appendChild( td );
			} );
			body.appendChild( tr );
		} );
		table.appendChild( body );
		wrap.appendChild( table );
		return wrap;
	}

	/**
	 * A tile note: one clamped line with a More button, so long explanations do not make small tiles tall.
	 * The whole text stays in the page, so screen readers always read all of it.
	 *
	 * @param {Element} container Tile body.
	 * @param {string}  text      Note text.
	 * @return {void}
	 */
	function appendNote( container, text ) {
		var id = 'smac-nt-' + Math.random().toString( 36 ).slice( 2, 9 );
		var wrap = el( 'div', { 'class': 'smac-note-wrap' } );
		var note = el( 'p', { 'class': 'aui-muted smac-note is-clamped', id: id }, text );
		var more = el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--ghost aui-btn--sm smac-more', 'aria-controls': id, 'aria-expanded': 'false', 'data-aui-manual': '', hidden: 'hidden' }, t( 'more' ) );
		wrap.appendChild( note );
		wrap.appendChild( more );
		container.appendChild( wrap );

		function measure() {
			if ( ! note.classList.contains( 'is-clamped' ) ) {
				return;
			}
			more.hidden = note.scrollHeight <= note.clientHeight + 1;
		}

		more.addEventListener( 'click', function() {
			var open = note.classList.toggle( 'is-clamped' );
			more.setAttribute( 'aria-expanded', open ? 'false' : 'true' );
			more.textContent = t( open ? 'more' : 'less' );
			measure();
		} );

		if ( root.requestAnimationFrame ) {
			root.requestAnimationFrame( measure );
		}
		if ( root.ResizeObserver ) {
			var watch = new ResizeObserver( measure );
			watch.observe( note );
			var previous = container.__smacNoteObserver;
			container.__smacNoteObserver = { disconnect: function() {
				watch.disconnect();
				if ( previous ) {
					previous.disconnect();
				}
			} };
		}
	}

	/**
	 * The chart data as table columns and rows, for the "Show as table" view.
	 *
	 * @param {Object} payload Ok payload (kpi, trend, bar or funnel).
	 * @return {{columns: Array, rows: Array, unit: string}|null}
	 */
	function tableFor( payload ) {
		var unit = payload.unit || '';
		var rows;

		if ( 'kpi' === payload.shape || 'trend' === payload.shape ) {
			var series = payload.series || [];
			if ( ! series.length ) {
				return null;
			}
			var comparison = payload.comparison || [];
			var columns = [ { key: 'date', label: t( 'date' ), type: 'date' }, { key: 'value', label: t( 'thisPeriod' ), type: 'number' } ];
			if ( comparison.length ) {
				columns.push( { key: 'previous', label: t( 'previous' ), type: 'number' } );
			}
			var marked = markersOf( payload );
			if ( marked.length ) {
				columns.push( { key: 'marker', label: t( 'markerColumn' ), type: 'text', blank: true } );
			}
			rows = series.map( function( point, i ) {
				var row = { date: point.date, value: point.value };
				if ( comparison.length ) {
					row.previous = comparison[ i ] ? comparison[ i ].value : null;
				}
				if ( marked.length ) {
					var here = marked.filter( function( m ) {
						return m.date === point.date;
					} ).map( function( m ) {
						return m.label + ' (' + t( 'severity_' + m.severity ) + ')';
					} );
					row.marker = here.length ? here.join( '; ' ) : null;
				}
				return row;
			} );
			return { columns: columns, rows: rows, unit: unit, valueText: true };
		}
		if ( 'bar' === payload.shape ) {
			return { columns: [ { key: 'label', label: t( 'label' ), type: 'text' }, { key: 'value', label: t( 'value' ), type: 'number' } ], rows: payload.labels.map( function( label, i ) {
				return { label: label, value: payload.values[ i ] };
			} ), unit: unit };
		}
		if ( 'funnel' === payload.shape ) {
			return { columns: [ { key: 'label', label: t( 'stageCol' ), type: 'text' }, { key: 'value', label: t( 'value' ), type: 'number' }, { key: 'rate', label: t( 'rate' ), type: 'percent' } ], rows: payload.stages.map( function( stage ) {
				return { label: stage.label, value: stage.value, rate: stage.rate_from_previous };
			} ), unit: '' };
		}
		return null;
	}

	/* ------------------------------------------------------------------ shapes */

	function renderKpi( payload ) {
		var wrap = el( 'div', { 'class': 'smac-kpi' } );
		var row = el( 'div', { 'class': 'smac-kpi-row' } );
		var figure = el( 'div', { 'class': 'smac-kpi-v aui-stat-v' } );
		figure.textContent = formatValue( payload.value, payload.unit );
		row.appendChild( figure );

		var spark = sparkline( payload.series || [], { label: t( 'sparkSummary', ( payload.series || [] ).length, ( payload.series || [] )[ 0 ] ? formatDate( payload.series[ 0 ].date ) : '', ( payload.series || [] ).length ? formatDate( payload.series[ payload.series.length - 1 ].date ) : '' ) } );
		if ( spark ) {
			row.appendChild( spark );
		}
		wrap.appendChild( row );

		if ( null !== payload.delta_pct && undefined !== payload.delta_pct ) {
			var down = payload.delta_pct < 0;
			var delta = el( 'span', { 'class': 'smac-delta' + ( down ? ' smac-delta--down' : '' ) } );
			delta.appendChild( el( 'span', { 'aria-hidden': 'true' }, ( down ? '▼ ' : ( payload.delta_pct > 0 ? '▲ ' : '' ) ) + formatDelta( payload.delta_pct ).replace( /^[+-]/, '' ) ) );
			delta.appendChild( el( 'span', { 'class': 'aui-sr' }, t( down ? 'down' : 'up' ) + ' ' + formatDelta( Math.abs( payload.delta_pct ) ).replace( '+', '' ) + ' ' + t( 'vsPrevious' ) ) );
			var prev = el( 'span', { 'class': 'aui-muted smac-kpi-prev' }, null !== payload.previous && undefined !== payload.previous ? '(' + formatValue( payload.previous, payload.unit ) + ')' : '' );
			var line = el( 'div', { 'class': 'smac-kpi-delta' } );
			line.appendChild( delta );
			if ( prev.textContent ) {
				line.appendChild( prev );
			}
			wrap.appendChild( line );
		}
		if ( payload.goal && 'object' === typeof payload.goal ) {
			wrap.appendChild( renderGoal( payload ) );
		}
		return wrap;
	}

	/**
	 * Progress toward a KPI tile's target: a bar, the share reached, a status in words (never colour alone) and how pace is worked out.
	 *
	 * @param {Object} payload Ok KPI payload with a `goal` block.
	 * @return {Element}
	 */
	function renderGoal( payload ) {
		var goal = payload.goal;
		var unit = payload.unit;
		var pct = Number( goal.percent );
		var pctText = formatNumber( Math.abs( pct ) < 10 ? Math.round( pct * 10 ) / 10 : Math.round( pct ) ) + '%';
		var lower = 'lower' === goal.direction;
		var label;
		switch ( goal.status ) {
			case 'met':
				label = t( 'goalMet' );
				break;
			case 'ahead':
				label = t( 'goalAhead' );
				break;
			case 'near':
				label = t( goal.pace ? 'goalNearPace' : 'goalNear' );
				break;
			case 'behind':
				label = t( 'goalBehind' );
				break;
			default:
				label = t( lower ? 'goalOver' : 'goalMissed' );
		}
		var tone = ( 'met' === goal.status || 'ahead' === goal.status ) ? 'good' : ( 'near' === goal.status ? 'warn' : 'bad' );

		var box = el( 'div', { 'class': 'smac-goal smac-goal--' + tone } );
		var bar = el( 'div', {
			'class': 'smac-goal-bar',
			role: 'progressbar',
			'aria-valuemin': '0',
			'aria-valuemax': '100',
			'aria-valuenow': String( Math.max( 0, Math.min( 100, Math.round( pct ) ) ) ),
			'aria-valuetext': t( 'goalOfTarget', pctText ) + ', ' + label,
			'aria-label': t( 'goalAria', formatValue( goal.target, unit ) )
		} );
		bar.appendChild( el( 'span', { 'class': 'smac-goal-fill', style: 'width:' + Math.max( 0, Math.min( 100, pct ) ) + '%' } ) );
		if ( goal.pace && goal.target > 0 ) {
			bar.appendChild( el( 'span', { 'class': 'smac-goal-pace', 'aria-hidden': 'true', style: 'left:' + Math.max( 0, Math.min( 100, goal.pace.expected / goal.target * 100 ) ) + '%' } ) );
		}
		box.appendChild( bar );

		var line = el( 'div', { 'class': 'smac-goal-line' } );
		line.appendChild( el( 'span', { 'class': 'smac-goal-pct' }, t( 'goalOfTarget', pctText ) ) );
		line.appendChild( el( 'span', { 'class': 'smac-goal-status' }, label ) );
		box.appendChild( line );

		var detail = t( 'goalTarget', formatValue( goal.target, unit ) ) + '.' + ( lower ? ' ' + t( 'goalLower' ) : '' );
		if ( goal.pace ) {
			detail += ' ' + t( 'goalPace', formatValue( goal.pace.expected, unit ), goal.pace.day, goal.pace.days );
		}
		box.appendChild( el( 'div', { 'class': 'aui-muted smac-goal-detail' }, detail ) );

		return box;
	}

	/**
	 * Build the chart node for a shape at a pixel width.
	 *
	 * @param {Object} payload Ok payload.
	 * @param {number} width   Pixel width.
	 * @return {Element}
	 */
	function chartFor( payload, width ) {
		switch ( payload.shape ) {
			case 'trend':
				var box = el( 'div', { 'class': 'smac-chart-box' } );
				var trendSvg = drawTrend( payload, width );
				box.appendChild( trendSvg );
				var marked = markersOf( payload );
				if ( payload.comparison || marked.length ) {
					var legend = el( 'div', { 'class': 'smac-legend aui-muted' } );
					if ( payload.comparison ) {
						legend.appendChild( el( 'span', { 'class': 'smac-key' }, t( 'thisPeriod' ) ) );
						legend.appendChild( el( 'span', { 'class': 'smac-key smac-key--prev' }, t( 'previous' ) ) );
					}
					if ( marked.length ) {
						legend.appendChild( el( 'span', { 'class': 'smac-key smac-key--marker' }, t( 'markerKey' ) ) );
					}
					box.appendChild( legend );
				}
				if ( marked.length ) {
					// The chart is an image to a screen reader, so the marks are also a plain list outside it,
					// and a tap on a mark (where there is no hover) reads its text in a line under the chart.
					var list = el( 'ul', { 'class': 'aui-sr', 'aria-label': t( 'markersListLabel' ) } );
					marked.forEach( function( marker ) {
						list.appendChild( el( 'li', null, markerText( marker ) ) );
					} );
					box.appendChild( list );
					var note = el( 'div', { 'class': 'aui-muted smac-marker-note', 'aria-hidden': 'true' } );
					box.appendChild( note );
					Array.prototype.forEach.call( trendSvg.querySelectorAll( '.smac-marker' ), function( node ) {
						node.addEventListener( 'click', function() {
							note.textContent = node.getAttribute( 'data-smac-marker' ) || '';
						} );
					} );
				}
				return box;
			case 'bar':
				var bbox = el( 'div', { 'class': 'smac-chart-box' } );
				bbox.appendChild( drawBar( payload, width ) );
				return bbox;
			case 'funnel':
				var fbox = el( 'div', { 'class': 'smac-chart-box' } );
				fbox.appendChild( drawFunnel( payload, width ) );
				fbox.appendChild( el( 'div', { 'class': 'aui-muted smac-basis' }, t( 'basis', basisLabel( payload.basis ) ) ) );
				return fbox;
			default:
				return renderKpi( payload );
		}
	}

	function basisLabel( basis ) {
		var labels = cfg.basis || {};
		return labels[ basis ] || String( basis || '' ).replace( /_/g, ' ' );
	}

	/* ------------------------------------------------------------------ states */

	var STATE_ICON = { not_connected: 'plug', no_data: 'chart', not_tracked: 'info', error: 'warning' };

	function icon( name ) {
		var svg = svgEl( 'svg', { 'class': 'aui-i', 'aria-hidden': 'true', focusable: 'false' } );
		var use = svgEl( 'use' );
		use.setAttributeNS( 'http://www.w3.org/1999/xlink', 'xlink:href', '#aui-i-' + name );
		use.setAttribute( 'href', '#aui-i-' + name );
		svg.appendChild( use );
		return svg;
	}

	function renderState( container, payload, options ) {
		var type = payload.state;
		var box = el( 'div', { 'class': 'smac-state smac-state--' + type, role: 'error' === type ? 'alert' : 'status' } );
		box.appendChild( icon( STATE_ICON[ type ] || 'info' ) );
		var copy = el( 'div', { 'class': 'smac-state-copy' } );
		copy.appendChild( el( 'p', { 'class': 'smac-state-msg' }, payload.message || '' ) );
		box.appendChild( copy );

		if ( 'error' === type && options.onRetry ) {
			var retry = el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--secondary aui-btn--sm smac-retry' }, t( 'retry' ) );
			retry.addEventListener( 'click', function() {
				options.onRetry();
			} );
			box.appendChild( retry );
		}
		if ( 'not_connected' === type && options.connectUrl ) {
			var group = String( payload.reason || '' ).replace( /_not_connected$/, '' );
			var link = el( 'a', { 'class': 'aui-btn aui-btn--secondary aui-btn--sm', href: options.connectUrl + ( group ? ( options.connectUrl.indexOf( '?' ) > -1 ? '&' : '?' ) + 'tab=' + encodeURIComponent( group ) : '' ) }, t( 'connect' ) );
			box.appendChild( link );
		}
		container.appendChild( box );
	}

	/* ------------------------------------------------------------------ public render */

	function clear( container ) {
		if ( container.__smacNoteObserver ) {
			container.__smacNoteObserver.disconnect();
			container.__smacNoteObserver = null;
		}
		if ( container.__smacObserver ) {
			container.__smacObserver.disconnect();
			container.__smacObserver = null;
		}
		while ( container.firstChild ) {
			container.removeChild( container.firstChild );
		}
		container.removeAttribute( 'aria-busy' );
		if ( container.__smacToggle && container.__smacToggle.parentNode ) {
			container.__smacToggle.parentNode.removeChild( container.__smacToggle );
		}
		container.__smacToggle = null;
	}

	/**
	 * Show a loading placeholder.
	 *
	 * @param {Element} container Target.
	 * @param {string}  label     Accessible label.
	 * @return {void}
	 */
	function loading( container, label ) {
		clear( container );
		container.setAttribute( 'aria-busy', 'true' );
		var box = el( 'div', { 'class': 'smac-loading', role: 'status' } );
		box.appendChild( el( 'span', { 'class': 'aui-sr' }, label || t( 'loading' ) ) );
		box.appendChild( el( 'span', { 'class': 'smac-skel smac-skel--lg', 'aria-hidden': 'true' } ) );
		box.appendChild( el( 'span', { 'class': 'smac-skel', 'aria-hidden': 'true' } ) );
		container.appendChild( box );
	}

	/**
	 * Render a payload (an ok payload or a typed state) into a container.
	 *
	 * @param {Element} container Target; its previous content is replaced.
	 * @param {Object}  payload   Tile payload.
	 * @param {Object}  options   onRetry, connectUrl, showTable, label (the tile's name, for the table's accessible name).
	 * @return {{destroy: function}}
	 */
	function render( container, payload, options ) {
		options = options || {};
		clear( container );

		var handle = { destroy: function() {
			clear( container );
		} };

		if ( ! payload || 'object' !== typeof payload ) {
			renderState( container, { state: 'error', message: '' }, options );
			return handle;
		}

		if ( 'ok' !== payload.state ) {
			renderState( container, payload, options );
			return handle;
		}

		if ( 'table' === payload.shape ) {
			container.appendChild( buildTable( payload.columns, payload.rows, payload.unit || '', '', options.label ) );
			if ( payload.truncated ) {
				container.appendChild( el( 'p', { 'class': 'aui-muted smac-note' }, t( 'showing', payload.rows.length, payload.total_rows ) ) );
			}
			if ( payload.note ) {
				appendNote( container, payload.note );
			}
			return handle;
		}

		var tableData = tableFor( payload );
		var body = el( 'div', { 'class': 'smac-view smac-view--chart' } );
		var tableView = el( 'div', { 'class': 'smac-view smac-view--table', hidden: 'hidden' } );
		var lastWidth = 0;

		function draw() {
			var width = Math.round( container.clientWidth ) || 320;
			if ( Math.abs( width - lastWidth ) < 8 && body.firstChild ) {
				return;
			}
			lastWidth = width;
			while ( body.firstChild ) {
				body.removeChild( body.firstChild );
			}
			body.appendChild( chartFor( payload, width ) );
		}

		container.appendChild( body );
		draw();
		if ( 'kpi' !== payload.shape && root.ResizeObserver ) {
			container.__smacObserver = new ResizeObserver( function() {
				root.requestAnimationFrame( draw );
			} );
			container.__smacObserver.observe( container );
		}

		if ( payload.note ) {
			appendNote( container, payload.note );
		}

		if ( tableData ) {
			tableView.appendChild( buildTable( tableData.columns, tableData.rows, tableData.unit, t( 'chartTable' ), options.label ) );
			var viewId = 'smac-tv-' + Math.random().toString( 36 ).slice( 2, 9 );
			tableView.id = viewId;
			var toggle = el( 'button', { type: 'button', 'class': 'aui-btn aui-btn--ghost aui-btn--sm smac-toggle', 'aria-controls': viewId, 'aria-expanded': 'false', 'data-aui-manual': '' }, t( 'showTable' ) );
			var setTable = function( on ) {
				tableView.hidden = ! on;
				body.hidden = on;
				toggle.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
				toggle.textContent = t( on ? 'showChart' : 'showTable' );
				if ( ! on ) {
					lastWidth = 0;
					draw();
				}
			};
			toggle.addEventListener( 'click', function() {
				setTable( tableView.hidden );
			} );
			container.appendChild( tableView );
			if ( options.toggleSlot ) {
				options.toggleSlot.appendChild( toggle );
				container.__smacToggle = toggle;
			} else {
				container.appendChild( toggle );
			}
			if ( options.showTable ) {
				setTable( true );
			}
		}

		return handle;
	}

	root.specfluxMacTiles = {
		render: render,
		loading: loading,
		sparkline: sparkline,
		summary: summary,
		format: {
			number: formatNumber,
			value: formatValue,
			delta: formatDelta,
			date: formatDate
		}
	};
}( window ) );
