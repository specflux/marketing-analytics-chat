<?php
/**
 * Dashboard date ranges
 *
 * A dashboard (and optionally each tile) stores a range as a small spec, for
 * example `{ "preset": "30d" }` or `{ "preset": "custom", "start": "2026-11-01",
 * "end": "2026-11-30" }`. Presets are resolved to concrete dates on the server,
 * in the site's timezone, every time a tile is loaded, so "last 30 days" keeps
 * moving while the stored layout stays the same.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Range presets and their resolution to start and end dates.
 */
class Dashboard_Range {

	/**
	 * Range used when none is stored.
	 */
	const DEFAULT_PRESET = '30d';

	/**
	 * Presets the page offers, in menu order (id => days, or a keyword).
	 */
	const PRESETS = array( '7d', '30d', '90d', 'mtd', 'last_month' );

	/**
	 * Preset labels for menus.
	 *
	 * @param bool $with_custom Include "Custom range".
	 * @return array<string,string> Preset id => label.
	 */
	public static function labels( $with_custom = true ) {
		$labels = array(
			'7d'         => __( 'Last 7 days', 'specflux-marketing-analytics-chat' ),
			'30d'        => __( 'Last 30 days', 'specflux-marketing-analytics-chat' ),
			'90d'        => __( 'Last 90 days', 'specflux-marketing-analytics-chat' ),
			'mtd'        => __( 'This month so far', 'specflux-marketing-analytics-chat' ),
			'last_month' => __( 'Last month', 'specflux-marketing-analytics-chat' ),
		);

		if ( $with_custom ) {
			$labels['custom'] = __( 'Custom range', 'specflux-marketing-analytics-chat' );
		}

		return $labels;
	}

	/**
	 * Turn anything into a valid range spec.
	 *
	 * @param mixed $spec Raw spec (array), or null.
	 * @return array|null A clean spec, or null when the input names no valid range.
	 */
	public static function sanitize( $spec ) {
		if ( ! is_array( $spec ) || ! isset( $spec['preset'] ) || ! is_string( $spec['preset'] ) ) {
			return null;
		}

		if ( in_array( $spec['preset'], self::PRESETS, true ) ) {
			return array( 'preset' => $spec['preset'] );
		}

		if ( 'custom' === $spec['preset'] && self::is_date( $spec['start'] ?? null ) && self::is_date( $spec['end'] ?? null ) && $spec['start'] <= $spec['end'] ) {
			return array(
				'preset' => 'custom',
				'start'  => $spec['start'],
				'end'    => $spec['end'],
			);
		}

		return null;
	}

	/**
	 * The default spec.
	 *
	 * @return array
	 */
	public static function default_spec() {
		return array( 'preset' => self::DEFAULT_PRESET );
	}

	/**
	 * Resolve a spec to dates.
	 *
	 * @param mixed                   $spec Range spec; anything invalid falls back to the default.
	 * @param \DateTimeImmutable|null $now  Current time (tests).
	 * @return array{start: string, end: string, label: string} Dates are Y-m-d in the site's timezone.
	 */
	public static function resolve( $spec, ?\DateTimeImmutable $now = null ) {
		$spec = self::sanitize( $spec ) ?? self::default_spec();
		$now  = $now ?? new \DateTimeImmutable( 'now', function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' ) );
		$day  = $now->setTime( 0, 0 );

		switch ( $spec['preset'] ) {
			case 'custom':
				return array(
					'start' => $spec['start'],
					'end'   => $spec['end'],
					'label' => $spec['start'] . ' – ' . $spec['end'],
				);
			case 'mtd':
				$start = $day->modify( 'first day of this month' );
				$end   = $day;
				break;
			case 'last_month':
				$start = $day->modify( 'first day of last month' );
				$end   = $day->modify( 'last day of last month' );
				break;
			default:
				$days  = (int) $spec['preset'];
				$start = $day->modify( '-' . ( $days - 1 ) . ' days' );
				$end   = $day;
		}

		return array(
			'start' => $start->format( 'Y-m-d' ),
			'end'   => $end->format( 'Y-m-d' ),
			'label' => self::labels( false )[ $spec['preset'] ],
		);
	}

	/**
	 * Whether a value is a real Y-m-d date.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	private static function is_date( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}

		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );

		return false !== $date && $date->format( 'Y-m-d' ) === $value;
	}
}
