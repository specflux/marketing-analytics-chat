<?php
/**
 * Markers on trend tiles
 *
 * A trend payload may carry a `markers` list: points on the line that deserve a
 * second look, such as an anomaly. Free draws them but never produces them; an
 * add-on supplies them through the `specflux_mac_tile_markers` filter. Markers
 * are attached to the payload after it leaves the tile cache, so they are
 * always current and never stored with the cached numbers.
 *
 * Each marker is `{ date, label, severity }`:
 *
 *   date      a date that is one of the series' own dates (Y-m-d), so a marker always sits on a real point
 *   label     short plain text, for example "Drop in sessions"
 *   severity  low | medium | high | critical
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Collects and cleans the markers for a trend tile.
 */
class Tile_Markers {

	/**
	 * Severities a marker may carry, mildest first.
	 */
	const SEVERITIES = array( 'low', 'medium', 'high', 'critical' );

	/**
	 * Most markers one tile carries.
	 */
	const MAX_MARKERS = 10;

	/**
	 * Longest marker label.
	 */
	const MAX_LABEL = 120;

	/**
	 * Add the markers an add-on supplies to an ok trend payload.
	 *
	 * Any other payload is returned untouched. A filter callback that throws costs the tile its
	 * markers, never its numbers.
	 *
	 * @param array $payload    Tile payload.
	 * @param array $definition Tile definition (source, args, range, ...).
	 * @return array
	 */
	public static function attach( array $payload, array $definition ) {
		if ( Tile_Payload::STATE_OK !== ( $payload['state'] ?? '' ) || Tile_Payload::SHAPE_TREND !== ( $payload['shape'] ?? '' ) || empty( $payload['series'] ) || ! is_array( $payload['series'] ) ) {
			return $payload;
		}

		unset( $payload['markers'] );

		$source = (string) ( $definition['source'] ?? '' );

		try {
			/**
			 * Filter the markers drawn on a trend tile.
			 *
			 * Add `{ date, label, severity }` entries to mark points on the line. Dates that are not
			 * one of the series' dates are dropped. Called for trend tiles only, on every read, so
			 * keep it to a cheap local lookup and never call an external API here.
			 *
			 * @param array  $markers    Markers so far (empty to start).
			 * @param string $source     Tile source id, for example `ga4_sessions`.
			 * @param string $metric     The metric the source reads, for example `sessions`, or an empty string when unknown.
			 * @param array  $definition Tile definition, including `range` { start, end }.
			 * @param array  $payload    The trend payload (series, comparison, unit).
			 */
			$markers = apply_filters( 'specflux_mac_tile_markers', array(), $source, self::metric_for( $definition ), $definition, $payload );
		} catch ( \Throwable $e ) {
			return $payload;
		}

		$markers = self::sanitize( $markers, $payload['series'] );
		if ( ! empty( $markers ) ) {
			$payload['markers'] = $markers;
		}

		return $payload;
	}

	/**
	 * The metric a tile reads: the source's own `metric`, else the first of the tile's `metrics` arguments.
	 *
	 * @param array $definition Tile definition.
	 * @return string Empty when the source does not say.
	 */
	public static function metric_for( array $definition ) {
		$source = Tile_Source_Registry::get( (string) ( $definition['source'] ?? '' ) );
		if ( null !== $source && '' !== $source['metric'] ) {
			return $source['metric'];
		}

		$args = is_array( $definition['args'] ?? null ) ? $definition['args'] : array();
		if ( isset( $args['metrics'] ) && is_array( $args['metrics'] ) ) {
			$first = reset( $args['metrics'] );

			return is_string( $first ) ? $first : '';
		}

		return isset( $args['metric'] ) && is_string( $args['metric'] ) ? $args['metric'] : '';
	}

	/**
	 * Clean a marker list for a series.
	 *
	 * Drops anything that is not an array with a label and a date the series has. An unknown severity
	 * becomes `medium`. Duplicates (same date and label) collapse. At most MAX_MARKERS are kept, the
	 * most severe first, and the result is in date order.
	 *
	 * @param mixed $raw    Whatever the filter returned.
	 * @param array $series The trend's series (list of {date,value}).
	 * @return array List of { date, label, severity }.
	 */
	public static function sanitize( $raw, array $series ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$dates = array();
		foreach ( $series as $point ) {
			if ( is_array( $point ) && isset( $point['date'] ) && is_string( $point['date'] ) ) {
				$dates[ $point['date'] ] = true;
			}
		}

		$clean = array();
		foreach ( $raw as $marker ) {
			if ( ! is_array( $marker ) || ! isset( $marker['date'], $marker['label'] ) || ! is_string( $marker['date'] ) || ! is_scalar( $marker['label'] ) || ! isset( $dates[ $marker['date'] ] ) ) {
				continue;
			}

			$label = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $marker['label'] ) ) );
			if ( '' === $label ) {
				continue;
			}
			if ( strlen( $label ) > self::MAX_LABEL ) {
				$label = rtrim( substr( $label, 0, self::MAX_LABEL - 1 ) ) . '…';
			}

			$severity = isset( $marker['severity'] ) && is_string( $marker['severity'] ) && in_array( $marker['severity'], self::SEVERITIES, true ) ? $marker['severity'] : 'medium';

			// The same date and label collapse into one, keeping the more severe.
			$key = $marker['date'] . '|' . $label;
			if ( isset( $clean[ $key ] ) && array_search( $clean[ $key ]['severity'], self::SEVERITIES, true ) >= array_search( $severity, self::SEVERITIES, true ) ) {
				continue;
			}

			$clean[ $key ] = array(
				'date'     => $marker['date'],
				'label'    => $label,
				'severity' => $severity,
			);
		}

		$clean = array_values( $clean );

		// Keep the most severe when there are too many, then put the survivors in date order.
		usort(
			$clean,
			static function ( $a, $b ) {
				$by_severity = array_search( $b['severity'], self::SEVERITIES, true ) <=> array_search( $a['severity'], self::SEVERITIES, true );

				return 0 !== $by_severity ? $by_severity : strcmp( $a['date'], $b['date'] );
			}
		);
		$clean = array_slice( $clean, 0, self::MAX_MARKERS );
		usort(
			$clean,
			static function ( $a, $b ) {
				return strcmp( $a['date'], $b['date'] );
			}
		);

		return $clean;
	}
}
