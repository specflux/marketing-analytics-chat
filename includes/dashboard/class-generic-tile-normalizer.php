<?php
/**
 * Generic tile normalizer
 *
 * The fallback for a pinned chat answer whose ability has no adapter: a list
 * of objects becomes a table (or a bar), a single number becomes a kpi.
 * Anything else is reported as not tile-shaped rather than guessed at.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Best-effort normalizer for results nobody wrote an adapter for.
 */
class Generic_Tile_Normalizer {

	/**
	 * Shapes the fallback can produce.
	 */
	const SHAPES = array( Tile_Payload::SHAPE_KPI, Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR );

	/**
	 * Keys that conventionally hold the list in this plugin's abilities, in order of preference.
	 */
	const LIST_KEYS = array( 'rows', 'items', 'pages', 'sources', 'forms', 'goals', 'issues' );

	/**
	 * Normalize a decoded result.
	 *
	 * @param mixed  $data     Decoded ability result.
	 * @param string $shape    Requested shape.
	 * @param mixed  $previous Unused; kept so the signature matches Tile_Source_Registry sources.
	 * @return array Payload or typed state.
	 */
	public static function normalize( $data, $shape, $previous = null ) {
		unset( $previous );

		if ( ! in_array( $shape, self::SHAPES, true ) ) {
			return self::unsupported();
		}

		if ( Tile_Payload::SHAPE_KPI === $shape ) {
			$number = self::single_number( $data );

			return null === $number ? self::unsupported() : Tile_Payload::kpi( $number );
		}

		$rows = self::find_rows( $data );
		if ( null === $rows ) {
			return self::unsupported();
		}

		$columns = self::columns( $rows );
		if ( Tile_Payload::SHAPE_TABLE === $shape ) {
			return Tile_Payload::table( $columns, $rows );
		}

		// Bar: the first text column labels the bars and the first numeric column sizes them.
		$label_key = null;
		$value_key = null;
		foreach ( $columns as $column ) {
			if ( null === $label_key && 'text' === $column['type'] ) {
				$label_key = $column['key'];
			}
			if ( null === $value_key && 'number' === $column['type'] ) {
				$value_key = $column['key'];
			}
		}
		if ( null === $label_key || null === $value_key ) {
			return self::unsupported();
		}

		$labels = array();
		$values = array();
		foreach ( $rows as $row ) {
			$labels[] = $row[ $label_key ] ?? '';
			$values[] = $row[ $value_key ] ?? null;
		}

		return Tile_Payload::bar( $labels, $values );
	}

	/**
	 * A bare number, or the only numeric field of a flat object.
	 *
	 * @param mixed $data Decoded result.
	 * @return int|float|null
	 */
	private static function single_number( $data ) {
		if ( is_array( $data ) ) {
			$numbers = array();
			foreach ( $data as $value ) {
				if ( null !== Tile_Payload::number( $value ) && ! is_string( $value ) ) {
					$numbers[] = $value;
				}
			}

			return 1 === count( $numbers ) ? $numbers[0] : null;
		}

		return is_string( $data ) ? null : Tile_Payload::number( $data );
	}

	/**
	 * The list of objects inside a result.
	 *
	 * @param mixed $data Decoded result.
	 * @return array|null List of maps, or null when there is none.
	 */
	private static function find_rows( $data ) {
		if ( ! is_array( $data ) ) {
			return null;
		}

		if ( self::is_list_of_maps( $data ) ) {
			return $data;
		}

		foreach ( self::LIST_KEYS as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) && self::is_list_of_maps( $data[ $key ] ) ) {
				return $data[ $key ];
			}
		}

		// Otherwise the longest list of maps at the top level.
		$best = null;
		foreach ( $data as $value ) {
			if ( is_array( $value ) && self::is_list_of_maps( $value ) && ( null === $best || count( $value ) > count( $best ) ) ) {
				$best = $value;
			}
		}

		return $best;
	}

	/**
	 * Whether a value is a non-empty list whose items are all string-keyed maps.
	 *
	 * @param array $value Candidate.
	 * @return bool
	 */
	private static function is_list_of_maps( array $value ) {
		if ( empty( $value ) || array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			return false;
		}

		foreach ( $value as $item ) {
			if ( ! is_array( $item ) || empty( $item ) || array_keys( $item ) === range( 0, count( $item ) - 1 ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Table columns from the scalar keys of the first rows.
	 *
	 * A column is numeric only when every non-null cell in it is a number, so a text column never turns into a bar value.
	 *
	 * @param array $rows List of maps.
	 * @return array List of {key,label,type}.
	 */
	private static function columns( array $rows ) {
		$columns = array();

		foreach ( array_slice( $rows, 0, Tile_Payload::ROW_CAP ) as $row ) {
			foreach ( $row as $key => $cell ) {
				if ( ! is_scalar( $cell ) && null !== $cell ) {
					continue;
				}
				$is_number = null !== Tile_Payload::number( $cell ) && ! is_string( $cell );
				if ( ! isset( $columns[ $key ] ) ) {
					$columns[ $key ] = array(
						'key'   => (string) $key,
						'label' => ucfirst( str_replace( '_', ' ', (string) $key ) ),
						'type'  => 'number',
						'seen'  => false,
					);
				}
				if ( null !== $cell ) {
					$columns[ $key ]['seen'] = true;
					if ( ! $is_number ) {
						$columns[ $key ]['type'] = 'text';
					}
				}
			}
		}

		foreach ( $columns as &$column ) {
			if ( ! $column['seen'] ) {
				$column['type'] = 'text';
			}
			unset( $column['seen'] );
		}
		unset( $column );

		return array_values( $columns );
	}

	/**
	 * State for a result that is not tile-shaped.
	 *
	 * @return array
	 */
	private static function unsupported() {
		return Tile_Payload::state( Tile_Payload::STATE_NO_DATA, __( 'This answer has no figures that can be shown as a tile', 'specflux-marketing-analytics-chat' ), 'unsupported_shape' );
	}
}
