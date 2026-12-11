<?php
/**
 * Tile normalizer toolkit
 *
 * Builds the `normalize` callables the tile sources use, so each source
 * declares how to find its rows and figures instead of repeating the same
 * shape-switching code.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Normalizer factory and small value helpers.
 */
class Tile_Normalizers {

	/**
	 * Build a normalizer from a spec.
	 *
	 * Spec keys (every callable is a Closure):
	 * - gate    `function ( array $data ): ?array`   Return a typed state to stop early (for example "not tracked"), or null to carry on.
	 * - rows    `function ( array $data ): array`    Rows as maps. Used by table, bar and trend. A missing figure stays null in the row. `table_rows`, `bar_rows` and `trend_rows` override it for one shape.
	 * - columns array                                 Table columns: list of {key,label,type}.
	 * - label   string                                Row key holding a bar's label.
	 * - value   string                                Row key holding a bar's value (and a trend's, unless `trend_value` is set).
	 * - date    string                                Row key holding a trend's date (its presence is what allows a trend).
	 * - date_fn Closure                               Converts a raw date cell to Y-m-d.
	 * - kpi     `function ( array $data ): ?array`   `{value, unit?, previous?, series?}` or null when the figure is missing. Used for kpi shapes.
	 * - unit    string|Closure                        Unit for bar, trend and kpi payloads.
	 * - note    Closure                               `function ( array $data ): string` caveat shown with the tile.
	 *
	 * The returned callable is `function ( $data, string $shape, $previous = null ): array`.
	 *
	 * @param array $spec Spec.
	 * @return \Closure
	 */
	public static function make( array $spec ) {
		return static function ( $data, $shape, $previous = null ) use ( $spec ) {
			if ( ! is_array( $data ) ) {
				return self::unexpected();
			}

			if ( ( $spec['gate'] ?? null ) instanceof \Closure ) {
				$state = $spec['gate']( $data );
				if ( is_array( $state ) ) {
					return $state;
				}
			}

			$unit = $spec['unit'] ?? '';
			$unit = $unit instanceof \Closure ? (string) $unit( $data ) : (string) $unit;
			$note = ( $spec['note'] ?? null ) instanceof \Closure ? (string) $spec['note']( $data ) : '';

			switch ( $shape ) {
				case Tile_Payload::SHAPE_KPI:
					if ( ! ( ( $spec['kpi'] ?? null ) instanceof \Closure ) ) {
						break;
					}
					$current = $spec['kpi']( $data );
					if ( ! is_array( $current ) ) {
						return Tile_Payload::state( Tile_Payload::STATE_NO_DATA );
					}
					$before = $current['previous'] ?? null;
					if ( null === $before && is_array( $previous ) && ! self::gated( $spec, $previous ) ) {
						// A previous period the source would call "no data" has no previous value, not a previous value of 0.
						$earlier = $spec['kpi']( $previous );
						$before  = is_array( $earlier ) ? ( $earlier['value'] ?? null ) : null;
					}
					return Tile_Payload::kpi( $current['value'] ?? null, $current['unit'] ?? $unit, $before, (array) ( $current['series'] ?? array() ), $note );

				case Tile_Payload::SHAPE_TABLE:
					$rows = self::rows_for( $spec, $shape );
					if ( ! isset( $spec['columns'] ) || null === $rows ) {
						break;
					}
					return Tile_Payload::table( $spec['columns'], $rows( $data ), $note, $unit );

				case Tile_Payload::SHAPE_BAR:
					$rows = self::rows_for( $spec, $shape );
					if ( ! isset( $spec['label'], $spec['value'] ) || null === $rows ) {
						break;
					}
					$labels = array();
					$values = array();
					foreach ( $rows( $data ) as $row ) {
						$labels[] = is_array( $row ) ? ( $row[ $spec['label'] ] ?? '' ) : '';
						$values[] = is_array( $row ) ? ( $row[ $spec['value'] ] ?? null ) : null;
					}
					return Tile_Payload::bar( $labels, $values, $unit, $note );

				case Tile_Payload::SHAPE_TREND:
					$rows = self::rows_for( $spec, $shape );
					if ( ! isset( $spec['date'] ) || null === $rows ) {
						break;
					}
					$value_key  = $spec['trend_value'] ?? ( $spec['value'] ?? 'value' );
					$comparison = is_array( $previous ) ? self::points( $rows( $previous ), $spec, $value_key ) : array();
					return Tile_Payload::trend( self::points( $rows( $data ), $spec, $value_key ), $comparison, $unit, $note );
			}

			return Tile_Payload::state( Tile_Payload::STATE_NO_DATA, __( 'This source cannot be shown in that shape', 'specflux-marketing-analytics-chat' ), 'unsupported_shape' );
		};
	}

	/**
	 * The error state for a result that is not the shape the source expects.
	 *
	 * @return array
	 */
	public static function unexpected() {
		return Tile_Payload::state( Tile_Payload::STATE_ERROR, __( 'The source returned something this tile cannot read', 'specflux-marketing-analytics-chat' ), 'unexpected_result' );
	}

	/**
	 * Number from a raw cell, or null.
	 *
	 * @param mixed $value Raw value.
	 * @return int|float|null
	 */
	public static function num( $value ) {
		return Tile_Payload::number( $value );
	}

	/**
	 * Round a figure to a number of decimals without turning a whole number into a float.
	 *
	 * @param mixed $value    Raw value.
	 * @param int   $decimals Decimals.
	 * @return int|float|null
	 */
	public static function rounded( $value, $decimals = 1 ) {
		$number = Tile_Payload::number( $value );

		return ( null === $number || is_int( $number ) ) ? $number : round( $number, $decimals );
	}

	/**
	 * A fraction (0.056) as a percentage (5.6), or null when it is not a number.
	 *
	 * @param mixed $fraction Raw value.
	 * @return float|null
	 */
	public static function percent( $fraction ) {
		$number = Tile_Payload::number( $fraction );

		return null === $number ? null : round( $number * 100, 1 );
	}

	/**
	 * GA4 dates arrive as YYYYMMDD; return Y-m-d, or the input unchanged when it is already dashed.
	 *
	 * @param mixed $date Raw date.
	 * @return string
	 */
	public static function ga4_date( $date ) {
		$date = (string) $date;

		return preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $date, $m ) ? $m[1] . '-' . $m[2] . '-' . $m[3] : $date;
	}

	/**
	 * Whether the spec's gate would stop on this data.
	 *
	 * @param array $spec Normalizer spec.
	 * @param array $data Decoded result.
	 * @return bool
	 */
	private static function gated( array $spec, array $data ) {
		return ( $spec['gate'] ?? null ) instanceof \Closure && is_array( $spec['gate']( $data ) );
	}

	/**
	 * The rows callable for a shape: `{shape}_rows` when the spec has one, otherwise `rows`.
	 *
	 * @param array  $spec  Normalizer spec.
	 * @param string $shape Shape.
	 * @return \Closure|null
	 */
	private static function rows_for( array $spec, $shape ) {
		foreach ( array( $shape . '_rows', 'rows' ) as $key ) {
			if ( ( $spec[ $key ] ?? null ) instanceof \Closure ) {
				return $spec[ $key ];
			}
		}

		return null;
	}

	/**
	 * Rows to {date,value} points.
	 *
	 * @param array  $rows      Rows.
	 * @param array  $spec      Normalizer spec.
	 * @param string $value_key Row key holding the figure.
	 * @return array
	 */
	private static function points( array $rows, array $spec, $value_key ) {
		$points = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$date     = $row[ $spec['date'] ] ?? '';
			$points[] = array(
				'date'  => ( $spec['date_fn'] ?? null ) instanceof \Closure ? $spec['date_fn']( $date ) : $date,
				'value' => $row[ $value_key ] ?? null,
			);
		}

		return $points;
	}
}
