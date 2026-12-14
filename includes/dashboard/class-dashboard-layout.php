<?php
/**
 * Dashboard layout JSON
 *
 * The one place that turns what the browser (or a template, or a pinned chat
 * answer) sends into the layout stored in post meta. A layout is:
 *
 *   {
 *     "version": 1,
 *     "range":   { "preset": "30d" },
 *     "compare": true,
 *     "tiles": [
 *       { "id": "t3k9x0abcd", "source": "ga4_sessions", "shape": "kpi", "args": {},
 *         "ability": "",            only for source "generic"
 *         "title": "",              optional; the source label is used when empty
 *         "size": "S",              S, M or L on the 12-column grid (4, 6, 12 columns)
 *         "target": null,           KPI tiles only: { value, direction: higher|lower, basis: total|rate } (see Tile_Goal)
 *         "range": null,            per-tile override, same spec as the dashboard's
 *         "compare": null,          per-tile override; null inherits
 *         "order": 0 }              position, rewritten from the array order on every save
 *     ]
 *   }
 *
 * Every new or changed tile is checked with Tile_Service::validate(), so an unknown
 * source, a shape the source does not offer, a non-readonly ability or arguments the
 * ability's input_schema rejects never reach storage. A Formula tile (source `formula`, see
 * Formula_Tile) runs no ability; its expression, inputs and cycles are checked against the
 * other tiles of the layout instead. There is deliberately no limit
 * on the number of tiles (WordPress.org guideline 5).
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Decode, sanitize and validate dashboard layouts.
 */
class Dashboard_Layout {

	/**
	 * Layout schema version.
	 */
	const VERSION = 1;

	/**
	 * Tile sizes: columns taken on the 12-column grid are 4, 6 and 12.
	 */
	const SIZES = array( 'S', 'M', 'L' );

	/**
	 * Longest tile title.
	 */
	const MAX_TITLE = 80;

	/**
	 * An empty layout with the defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'version' => self::VERSION,
			'range'   => Dashboard_Range::default_spec(),
			'compare' => true,
			'tiles'   => array(),
		);
	}

	/**
	 * Size a tile gets when the request names none.
	 *
	 * @param string $shape Tile shape.
	 * @return string
	 */
	public static function default_size( $shape ) {
		switch ( $shape ) {
			case 'kpi':
				return 'S';
			case 'table':
				return 'L';
			default:
				return 'M';
		}
	}

	/**
	 * Decode a layout JSON string.
	 *
	 * @param mixed $json JSON text.
	 * @return array|WP_Error The decoded array, or invalid_layout_json.
	 */
	public static function decode( $json ) {
		$decoded = is_string( $json ) ? json_decode( $json, true ) : null;

		if ( ! is_array( $decoded ) || JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error( 'invalid_layout_json', __( 'The dashboard layout could not be read. Reload the page and try again.', 'specflux-marketing-analytics-chat' ) );
		}

		return $decoded;
	}

	/**
	 * Sanitize and validate a layout.
	 *
	 * @param mixed             $layout   Decoded layout.
	 * @param array             $previous Tiles already stored for this dashboard; a tile that is unchanged from one of them is not re-validated, so a dashboard with a tile whose plugin was deactivated can still be edited.
	 * @param Tile_Service|null $service  Validator.
	 * @return array|WP_Error Clean layout, or the first tile's validation error.
	 */
	public static function sanitize( $layout, array $previous = array(), ?Tile_Service $service = null ) {
		if ( ! is_array( $layout ) ) {
			return new WP_Error( 'invalid_layout', __( 'The dashboard layout is not valid.', 'specflux-marketing-analytics-chat' ) );
		}

		$service = $service ?? new Tile_Service();
		$known   = array();
		foreach ( $previous as $old ) {
			if ( is_array( $old ) && isset( $old['id'] ) ) {
				$known[ $old['id'] ] = self::identity( $old );
			}
		}

		$raw_tiles = $layout['tiles'] ?? array();
		if ( ! is_array( $raw_tiles ) ) {
			return new WP_Error( 'invalid_layout', __( 'The dashboard layout is not valid.', 'specflux-marketing-analytics-chat' ) );
		}

		$tiles = array();
		$seen  = array();

		foreach ( array_values( $raw_tiles ) as $raw ) {
			$tile = self::sanitize_tile( $raw, $seen );
			if ( is_wp_error( $tile ) ) {
				return $tile;
			}

			$seen[ $tile['id'] ] = true;

			if ( Formula_Tile::is_formula( $tile ) ) {
				// Checked against the whole layout below, once every tile is known.
				$tile['order'] = count( $tiles );
				$tiles[]       = $tile;
				continue;
			}

			if ( ! isset( $known[ $tile['id'] ] ) || self::identity( $tile ) !== $known[ $tile['id'] ] ) {
				$valid = $service->validate(
					array(
						'source'  => $tile['source'],
						'shape'   => $tile['shape'],
						'args'    => $tile['args'],
						'ability' => $tile['ability'],
					)
				);
				if ( is_wp_error( $valid ) ) {
					return new WP_Error( $valid->get_error_code(), $valid->get_error_message(), array( 'tile_id' => $tile['id'] ) );
				}
			}

			$tile['order'] = count( $tiles );
			$tiles[]       = $tile;
		}

		$by_id = array();
		foreach ( $tiles as $tile ) {
			$by_id[ $tile['id'] ] = $tile;
		}

		foreach ( $tiles as $tile ) {
			// A formula that is unchanged from what is stored is not re-checked, so removing a tile it uses does not block saving; it shows an honest message instead.
			if ( ! Formula_Tile::is_formula( $tile ) || ( isset( $known[ $tile['id'] ] ) && self::identity( $tile ) === $known[ $tile['id'] ] ) ) {
				continue;
			}

			$valid = Formula_Tile::validate( $tile, $by_id );
			if ( is_wp_error( $valid ) ) {
				return new WP_Error( $valid->get_error_code(), $valid->get_error_message(), array( 'tile_id' => $tile['id'] ) );
			}
		}

		return array(
			'version' => self::VERSION,
			'range'   => Dashboard_Range::sanitize( $layout['range'] ?? null ) ?? Dashboard_Range::default_spec(),
			'compare' => array_key_exists( 'compare', $layout ) ? (bool) $layout['compare'] : true,
			'tiles'   => $tiles,
		);
	}

	/**
	 * The layout as the browser wants it (empty args stay objects).
	 *
	 * @param array $layout Clean layout.
	 * @return array
	 */
	public static function for_json( array $layout ) {
		foreach ( $layout['tiles'] as $i => $tile ) {
			if ( empty( $tile['args'] ) ) {
				$layout['tiles'][ $i ]['args'] = new \stdClass();
			}
		}

		return $layout;
	}

	/**
	 * The parts of a tile that decide whether it needs validating again.
	 *
	 * @param array $tile Tile.
	 * @return string
	 */
	private static function identity( array $tile ) {
		$args = isset( $tile['args'] ) && is_array( $tile['args'] ) ? $tile['args'] : array();

		return wp_json_encode(
			array(
				$tile['source'] ?? '',
				$tile['shape'] ?? '',
				$tile['ability'] ?? '',
				self::ksort_deep( $args ),
			)
		);
	}

	/**
	 * Sort an array's keys recursively so equal arguments compare and hash equal.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function ksort_deep( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		foreach ( $value as $k => $v ) {
			$value[ $k ] = self::ksort_deep( $v );
		}

		$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value );
		}

		return $value;
	}

	/**
	 * Sanitize one tile (without the ability check).
	 *
	 * @param mixed $raw  Raw tile.
	 * @param array $seen Tile ids already used, as id => true.
	 * @return array|WP_Error
	 */
	private static function sanitize_tile( $raw, array $seen ) {
		if ( ! is_array( $raw ) ) {
			return new WP_Error( 'invalid_layout', __( 'The dashboard layout is not valid.', 'specflux-marketing-analytics-chat' ) );
		}

		$source = isset( $raw['source'] ) && is_string( $raw['source'] ) ? preg_replace( '/[^a-z0-9_]/', '', strtolower( $raw['source'] ) ) : '';
		$shape  = isset( $raw['shape'] ) && is_string( $raw['shape'] ) ? $raw['shape'] : '';
		if ( '' === $source || '' === $shape ) {
			return new WP_Error( 'tile_unknown_source', __( 'A tile needs a data source and a shape.', 'specflux-marketing-analytics-chat' ) );
		}

		$id = isset( $raw['id'] ) && is_string( $raw['id'] ) ? substr( preg_replace( '/[^a-z0-9_]/', '', strtolower( $raw['id'] ) ), 0, 32 ) : '';
		while ( '' === $id || isset( $seen[ $id ] ) ) {
			$id = 't' . strtolower( wp_generate_password( 10, false, false ) );
		}

		$args = $raw['args'] ?? array();
		if ( is_object( $args ) ) {
			$args = (array) $args;
		}
		if ( ! is_array( $args ) ) {
			return new WP_Error( 'tile_invalid_args', __( 'Tile arguments must be an object.', 'specflux-marketing-analytics-chat' ), array( 'tile_id' => $id ) );
		}

		if ( Formula_Tile::SOURCE === $source ) {
			// A formula is always one figure; its arguments are an expression, a unit and its input tiles.
			$shape = 'kpi';
			$args  = Formula_Tile::clean_args( $args );
		}

		$ability = '';
		if ( Tile_Service::GENERIC_SOURCE === $source ) {
			$ability = isset( $raw['ability'] ) && is_string( $raw['ability'] ) ? $raw['ability'] : '';
			if ( ! preg_match( '#^[a-z0-9_-]+/[a-z0-9_-]+$#', $ability ) ) {
				return new WP_Error( 'tile_unknown_source', __( 'A pinned answer needs the name of the ability it came from.', 'specflux-marketing-analytics-chat' ), array( 'tile_id' => $id ) );
			}
		}

		$title = isset( $raw['title'] ) && is_string( $raw['title'] ) ? sanitize_text_field( $raw['title'] ) : '';
		if ( strlen( $title ) > self::MAX_TITLE ) {
			$title = function_exists( 'mb_substr' ) ? mb_substr( $title, 0, self::MAX_TITLE ) : substr( $title, 0, self::MAX_TITLE );
		}

		$size = isset( $raw['size'] ) && is_string( $raw['size'] ) ? strtoupper( $raw['size'] ) : '';
		if ( ! in_array( $size, self::SIZES, true ) ) {
			$size = self::default_size( $shape );
		}

		// A target only makes sense on a single figure.
		$target = null;
		if ( 'kpi' === $shape ) {
			$target = Tile_Goal::sanitize( $raw['target'] ?? null );
			if ( is_wp_error( $target ) ) {
				return new WP_Error( $target->get_error_code(), $target->get_error_message(), array( 'tile_id' => $id ) );
			}
		}

		return array(
			'id'      => $id,
			'source'  => $source,
			'shape'   => $shape,
			'args'    => Formula_Tile::SOURCE === $source ? $args : map_deep( $args, array( self::class, 'clean_arg' ) ),
			'ability' => $ability,
			'title'   => $title,
			'size'    => $size,
			'range'   => Dashboard_Range::sanitize( $raw['range'] ?? null ),
			'compare' => isset( $raw['compare'] ) ? (bool) $raw['compare'] : null,
			'target'  => $target,
			'order'   => 0,
		);
	}

	/**
	 * Clean one scalar tile argument: strings are sanitized, numbers and booleans pass through.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function clean_arg( $value ) {
		return is_string( $value ) ? sanitize_text_field( $value ) : $value;
	}
}
