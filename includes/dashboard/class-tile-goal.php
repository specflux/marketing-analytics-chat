<?php
/**
 * Targets for KPI tiles
 *
 * A KPI tile can carry a target: a number, whether higher or lower is better, and
 * whether the figure is a running total for the period (revenue, orders) or an
 * average or rate (conversion rate, average order value). The target is stored in the
 * tile's layout entry and never in the tile cache, so two tiles that share one cached
 * answer can have different targets.
 *
 * attach() adds a `goal` block to an ok KPI payload:
 *
 *   percent  the figure as a share of the target
 *   status   met | ahead | near | behind | missed
 *   pace     null, or { expected, day, days } for a running total in a period that is still going
 *
 * Pace is pro-rata: target x days elapsed / days in the period. It exists only for a
 * running total in "This month so far" (the period is the whole month) or a custom
 * range that ends in the future. A rolling "Last 30 days" window is always complete,
 * so it is judged against the whole target.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Sanitize targets and work out progress and pace.
 */
class Tile_Goal {

	/**
	 * Largest target accepted.
	 */
	const MAX_TARGET = 1000000000000;

	/**
	 * Share of the expected (or target) figure that still counts as close.
	 */
	const NEAR = 0.9;

	/**
	 * Clean a tile's target.
	 *
	 * @param mixed $raw Raw target: null/empty for none, or { value, direction, basis }.
	 * @return array|null|WP_Error Null (no target), the clean target, or an error for a value that is not a number above zero.
	 */
	public static function sanitize( $raw ) {
		if ( is_object( $raw ) ) {
			$raw = (array) $raw;
		}

		if ( ! is_array( $raw ) || ! array_key_exists( 'value', $raw ) || null === $raw['value'] || '' === $raw['value'] ) {
			return null;
		}

		$value = $raw['value'];
		if ( is_string( $value ) ) {
			$value = str_replace( array( ',', ' ' ), '', trim( $value ) );
		}

		if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) || (float) $value <= 0 || (float) $value > self::MAX_TARGET ) {
			return new WP_Error( 'tile_invalid_target', __( 'A target must be a number above zero.', 'specflux-marketing-analytics-chat' ) );
		}

		$direction = isset( $raw['direction'] ) && 'lower' === $raw['direction'] ? 'lower' : 'higher';
		$basis     = isset( $raw['basis'] ) && 'rate' === $raw['basis'] ? 'rate' : 'total';

		return array(
			'value'     => round( (float) $value, 6 ),
			'direction' => $direction,
			'basis'     => $basis,
		);
	}

	/**
	 * Add progress toward the target to an ok KPI payload.
	 *
	 * @param array                   $payload    Tile payload.
	 * @param array                   $definition Tile definition: target, range { start, end }, range_preset.
	 * @param \DateTimeImmutable|null $now        Current time (tests).
	 * @return array The payload, with `goal` when the tile has a target and a figure.
	 */
	public static function attach( array $payload, array $definition, ?\DateTimeImmutable $now = null ) {
		if ( Tile_Payload::STATE_OK !== ( $payload['state'] ?? '' ) || 'kpi' !== ( $payload['shape'] ?? '' ) || ! isset( $payload['value'] ) || ! is_numeric( $payload['value'] ) ) {
			return $payload;
		}

		$target = self::sanitize( $definition['target'] ?? null );
		if ( ! is_array( $target ) ) {
			return $payload;
		}

		$payload['goal'] = self::progress( (float) $payload['value'], $target, self::period( $definition, $now ) );

		return $payload;
	}

	/**
	 * Progress of a figure toward a target.
	 *
	 * @param float      $value  The figure.
	 * @param array      $target Clean target.
	 * @param array|null $period { day, days } when the period is still going, else null.
	 * @return array
	 */
	public static function progress( $value, array $target, $period ) {
		$goal   = (float) $target['value'];
		$lower  = 'lower' === $target['direction'];
		$pace   = ( 'total' === $target['basis'] && null !== $period ) ? array(
			'expected' => $goal * $period['day'] / $period['days'],
			'day'      => $period['day'],
			'days'     => $period['days'],
		) : null;
		$status = '';

		if ( ! $lower ) {
			if ( $value >= $goal ) {
				$status = 'met';
			} elseif ( null !== $pace ) {
				$status = $value >= $pace['expected'] ? 'ahead' : ( $value >= self::NEAR * $pace['expected'] ? 'near' : 'behind' );
			} else {
				$status = $value >= self::NEAR * $goal ? 'near' : 'missed';
			}
		} elseif ( null !== $pace ) {
			if ( $value > $goal ) {
				$status = 'missed';
			} else {
				$status = $value <= $pace['expected'] ? 'ahead' : ( $value <= $pace['expected'] / self::NEAR ? 'near' : 'behind' );
			}
		} else {
			$status = $value <= $goal ? 'met' : ( $value <= $goal / self::NEAR ? 'near' : 'missed' );
		}

		return array(
			'target'    => $goal,
			'direction' => $target['direction'],
			'basis'     => $target['basis'],
			'percent'   => round( $value / $goal * 100, 1 ),
			'status'    => $status,
			'pace'      => $pace,
		);
	}

	/**
	 * Where the period stands: its length and how much of it has passed, for a period that is still going.
	 *
	 * @param array                   $definition Tile definition.
	 * @param \DateTimeImmutable|null $now        Current time (tests).
	 * @return array|null { day, days }; null when the period is complete (or the dates are unusable).
	 */
	public static function period( array $definition, ?\DateTimeImmutable $now = null ) {
		$now    = $now ?? new \DateTimeImmutable( 'now', function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' ) );
		$today  = $now->setTime( 0, 0 );
		$start  = self::date( $definition['range']['start'] ?? null, $now->getTimezone() );
		$end    = self::date( $definition['range']['end'] ?? null, $now->getTimezone() );
		$preset = (string) ( $definition['range_preset'] ?? '' );
		if ( null === $start || null === $end || $start > $end ) {
			return null;
		}

		if ( 'mtd' === $preset ) {
			// "This month so far" is judged against the whole month.
			$last = $start->modify( 'last day of this month' );
			$days = (int) $start->diff( $last )->days + 1;
			$day  = min( $days, (int) $start->diff( min( $end, $today ) )->days + 1 );

			return ( $end >= $last || $day >= $days ) ? null : array(
				'day'  => max( 1, $day ),
				'days' => $days,
			);
		}

		if ( 'custom' === $preset && $end > $today && $start <= $today ) {
			return array(
				'day'  => (int) $start->diff( $today )->days + 1,
				'days' => (int) $start->diff( $end )->days + 1,
			);
		}

		return null;
	}

	/**
	 * Parse a Y-m-d date at midnight.
	 *
	 * @param mixed         $value    Candidate.
	 * @param \DateTimeZone $timezone Zone the date is in.
	 * @return \DateTimeImmutable|null
	 */
	private static function date( $value, \DateTimeZone $timezone ) {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $timezone );

		return false === $date || $date->format( 'Y-m-d' ) !== $value ? null : $date;
	}
}
