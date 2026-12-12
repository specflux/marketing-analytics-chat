<?php
/**
 * Tile payloads and states
 *
 * The one place that builds what a dashboard tile receives. Every payload is an
 * array with a `state` key: `ok` plus the shape's fields, or one of four typed
 * states that stand in for data the tile does not have. Nothing here ever
 * turns a missing value into a zero.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Builders for the five tile shapes and the typed empty states.
 *
 * Payload shapes (every one also carries `state` = 'ok', and the service adds `shape`, `source` and `generated_at`):
 *
 * - kpi:    value (int|float), unit (string), previous (int|float|null), delta_pct (float|null), series (list of {date,value}), note.
 * - trend:  series (list of {date,value}, oldest first), comparison (list of {date,value}|null), unit, note, and optionally markers (list of {date,label,severity}, added by Tile_Markers when read, never cached).
 * - table:  columns (list of {key,label,type}), rows (list of maps keyed by column key, at most 25), total_rows, truncated, note, unit (a currency code for `currency` columns, or empty).
 * - bar:    labels (string[]), values (int|float[]), unit, note.
 * - funnel: stages (list of {label,value,rate_from_previous}), basis (string), note.
 *
 * Typed states: `not_connected`, `no_data`, `not_tracked`, `error`, each with `message` and `reason`.
 */
class Tile_Payload {

	const SHAPE_KPI    = 'kpi';
	const SHAPE_TREND  = 'trend';
	const SHAPE_TABLE  = 'table';
	const SHAPE_BAR    = 'bar';
	const SHAPE_FUNNEL = 'funnel';

	const SHAPES = array( self::SHAPE_KPI, self::SHAPE_TREND, self::SHAPE_TABLE, self::SHAPE_BAR, self::SHAPE_FUNNEL );

	const STATE_OK            = 'ok';
	const STATE_NOT_CONNECTED = 'not_connected';
	const STATE_NO_DATA       = 'no_data';
	const STATE_NOT_TRACKED   = 'not_tracked';
	const STATE_ERROR         = 'error';

	const STATES = array( self::STATE_NOT_CONNECTED, self::STATE_NO_DATA, self::STATE_NOT_TRACKED, self::STATE_ERROR );

	/**
	 * Most table rows and bars a tile carries.
	 */
	const ROW_CAP = 25;

	/**
	 * Column types a table may declare.
	 */
	const COLUMN_TYPES = array( 'text', 'number', 'percent', 'currency', 'date' );

	/**
	 * Whether a value names a tile shape.
	 *
	 * @param mixed $shape Candidate.
	 * @return bool
	 */
	public static function is_shape( $shape ) {
		return is_string( $shape ) && in_array( $shape, self::SHAPES, true );
	}

	/**
	 * Whether a payload is one of the typed empty states rather than data.
	 *
	 * @param mixed $payload Payload.
	 * @return bool
	 */
	public static function is_state( $payload ) {
		return is_array( $payload ) && isset( $payload['state'] ) && in_array( $payload['state'], self::STATES, true );
	}

	/**
	 * Build a typed empty state.
	 *
	 * @param string $type    One of self::STATES. Anything else becomes an error state.
	 * @param string $message Human-readable message; a default is used when empty.
	 * @param string $reason  Short machine-readable reason (for example `ga4_not_connected`, `pending`, an error code).
	 * @return array
	 */
	public static function state( $type, $message = '', $reason = '' ) {
		if ( ! in_array( $type, self::STATES, true ) ) {
			$type = self::STATE_ERROR;
		}

		return array(
			'state'   => $type,
			'message' => '' !== (string) $message ? (string) $message : self::default_message( $type ),
			'reason'  => (string) $reason,
		);
	}

	/**
	 * Default message for a state.
	 *
	 * @param string $type State type.
	 * @return string
	 */
	public static function default_message( $type ) {
		switch ( $type ) {
			case self::STATE_NOT_CONNECTED:
				return __( 'Not connected', 'specflux-marketing-analytics-chat' );
			case self::STATE_NO_DATA:
				return __( 'No data for this period', 'specflux-marketing-analytics-chat' );
			case self::STATE_NOT_TRACKED:
				return __( 'Not tracked', 'specflux-marketing-analytics-chat' );
			default:
				return __( 'This tile could not be loaded', 'specflux-marketing-analytics-chat' );
		}
	}

	/**
	 * Build a kpi payload.
	 *
	 * @param mixed  $value    The figure. Anything non-numeric yields a no-data state, never a zero.
	 * @param string $unit     Unit label such as a currency code, `%`, `s` or ''.
	 * @param mixed  $previous Value for the previous period, or null when unknown.
	 * @param array  $series   Optional list of {date,value} points for a sparkline.
	 * @param string $note     Optional caveat shown with the tile.
	 * @return array
	 */
	public static function kpi( $value, $unit = '', $previous = null, array $series = array(), $note = '' ) {
		$value = self::number( $value );
		if ( null === $value ) {
			return self::state( self::STATE_NO_DATA );
		}

		$previous  = self::number( $previous );
		$delta_pct = ( null !== $previous && 0.0 !== (float) $previous ) ? round( ( $value - $previous ) / abs( $previous ) * 100, 1 ) : null;

		return array(
			'state'     => self::STATE_OK,
			'shape'     => self::SHAPE_KPI,
			'value'     => $value,
			'unit'      => (string) $unit,
			'previous'  => $previous,
			'delta_pct' => $delta_pct,
			'series'    => self::clean_series( $series ),
			'note'      => (string) $note,
		);
	}

	/**
	 * Build a trend payload.
	 *
	 * @param array  $series     List of {date,value}; points without a numeric value are dropped, not zero-filled.
	 * @param array  $comparison Optional list of {date,value} for the previous period.
	 * @param string $unit       Unit label.
	 * @param string $note       Optional caveat.
	 * @return array
	 */
	public static function trend( array $series, array $comparison = array(), $unit = '', $note = '' ) {
		$series = self::clean_series( $series );
		if ( empty( $series ) ) {
			return self::state( self::STATE_NO_DATA );
		}

		$comparison = self::clean_series( $comparison );

		return array(
			'state'      => self::STATE_OK,
			'shape'      => self::SHAPE_TREND,
			'series'     => $series,
			'comparison' => empty( $comparison ) ? null : $comparison,
			'unit'       => (string) $unit,
			'note'       => (string) $note,
		);
	}

	/**
	 * Build a table payload.
	 *
	 * @param array  $columns List of {key,label,type}; type is one of self::COLUMN_TYPES.
	 * @param array  $rows    List of maps; only the declared column keys are kept and non-scalar cells become null.
	 * @param string $note    Optional caveat.
	 * @param string $unit    Optional unit (a currency code) for the table's `currency` columns.
	 * @return array
	 */
	public static function table( array $columns, array $rows, $note = '', $unit = '' ) {
		$clean_columns = array();
		foreach ( $columns as $column ) {
			if ( ! is_array( $column ) || empty( $column['key'] ) ) {
				continue;
			}
			$type            = isset( $column['type'] ) && in_array( $column['type'], self::COLUMN_TYPES, true ) ? $column['type'] : 'text';
			$clean_columns[] = array(
				'key'   => (string) $column['key'],
				'label' => isset( $column['label'] ) ? (string) $column['label'] : (string) $column['key'],
				'type'  => $type,
			);
		}

		$clean_rows = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$clean = array();
			foreach ( $clean_columns as $column ) {
				$cell                     = $row[ $column['key'] ] ?? null;
				$clean[ $column['key'] ] = ( is_scalar( $cell ) || null === $cell ) ? $cell : null;
			}
			$clean_rows[] = $clean;
		}

		if ( empty( $clean_columns ) || empty( $clean_rows ) ) {
			return self::state( self::STATE_NO_DATA );
		}

		$total = count( $clean_rows );

		return array(
			'state'      => self::STATE_OK,
			'shape'      => self::SHAPE_TABLE,
			'columns'    => $clean_columns,
			'rows'       => array_slice( $clean_rows, 0, self::ROW_CAP ),
			'total_rows' => $total,
			'truncated'  => $total > self::ROW_CAP,
			'note'       => (string) $note,
			'unit'       => (string) $unit,
		);
	}

	/**
	 * Build a bar payload.
	 *
	 * @param array  $labels Labels.
	 * @param array  $values Values, same order. A pair with an empty label or a non-numeric value is dropped, never zero-filled.
	 * @param string $unit   Unit label.
	 * @param string $note   Optional caveat.
	 * @return array
	 */
	public static function bar( array $labels, array $values, $unit = '', $note = '' ) {
		$out_labels = array();
		$out_values = array();

		foreach ( array_values( $labels ) as $i => $label ) {
			$value = self::number( array_values( $values )[ $i ] ?? null );
			if ( ! is_scalar( $label ) || '' === trim( (string) $label ) || null === $value ) {
				continue;
			}
			$out_labels[] = (string) $label;
			$out_values[] = $value;
		}

		if ( empty( $out_labels ) ) {
			return self::state( self::STATE_NO_DATA );
		}

		return array(
			'state'  => self::STATE_OK,
			'shape'  => self::SHAPE_BAR,
			'labels' => array_slice( $out_labels, 0, self::ROW_CAP ),
			'values' => array_slice( $out_values, 0, self::ROW_CAP ),
			'unit'   => (string) $unit,
			'note'   => (string) $note,
		);
	}

	/**
	 * Build a funnel payload.
	 *
	 * @param array  $stages List of {label,value}; a stage without a numeric value is left out, never shown as 0.
	 * @param string $basis  What the stages count (for example `ga4_ecommerce_events`). Required: a funnel nobody can interpret is an error.
	 * @param string $note   Optional caveat.
	 * @return array
	 */
	public static function funnel( array $stages, $basis, $note = '' ) {
		if ( ! is_string( $basis ) || '' === $basis ) {
			return self::state( self::STATE_ERROR, __( 'This funnel did not say what its stages count, so it was not drawn.', 'specflux-marketing-analytics-chat' ), 'missing_basis' );
		}

		$clean    = array();
		$previous = null;
		foreach ( $stages as $stage ) {
			$value = is_array( $stage ) ? self::number( $stage['value'] ?? null ) : null;
			if ( null === $value || empty( $stage['label'] ) ) {
				continue;
			}
			$clean[]  = array(
				'label'                => (string) $stage['label'],
				'value'                => $value,
				'rate_from_previous'   => ( null !== $previous && $previous > 0 ) ? round( $value / $previous * 100, 1 ) : null,
			);
			$previous = $value;
		}

		if ( count( $clean ) < 2 ) {
			return self::state( self::STATE_NO_DATA, __( 'Not enough stages were reported to draw a funnel', 'specflux-marketing-analytics-chat' ), 'too_few_stages' );
		}

		return array(
			'state'  => self::STATE_OK,
			'shape'  => self::SHAPE_FUNNEL,
			'stages' => $clean,
			'basis'  => $basis,
			'note'   => (string) $note,
		);
	}

	/**
	 * Numeric value of a figure, or null when it is missing or not a number.
	 *
	 * Numeric strings (GA4 returns every metric as a string) are converted; '' and null stay null.
	 *
	 * @param mixed $value Raw value.
	 * @return int|float|null
	 */
	public static function number( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return is_finite( (float) $value ) ? $value : null;
		}

		if ( is_string( $value ) && '' !== trim( $value ) && is_numeric( trim( $value ) ) ) {
			$number = trim( $value ) + 0;
			return is_finite( (float) $number ) ? $number : null;
		}

		return null;
	}

	/**
	 * Keep only well-formed {date,value} points, oldest first.
	 *
	 * @param array $series Raw points.
	 * @return array
	 */
	private static function clean_series( array $series ) {
		$clean = array();
		foreach ( $series as $point ) {
			if ( ! is_array( $point ) || empty( $point['date'] ) || ! is_scalar( $point['date'] ) ) {
				continue;
			}
			$value = self::number( $point['value'] ?? null );
			if ( null === $value ) {
				continue;
			}
			$clean[] = array(
				'date'  => (string) $point['date'],
				'value' => $value,
			);
		}

		usort(
			$clean,
			static function ( $a, $b ) {
				return strcmp( $a['date'], $b['date'] );
			}
		);

		return $clean;
	}
}
