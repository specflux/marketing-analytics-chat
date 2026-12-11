<?php
/**
 * Tile loader
 *
 * The cache in front of Tile_Service. Turns a stored tile plus its dashboard's
 * range and compare setting into a concrete tile definition, answers from the
 * cache when it can, and otherwise runs the ability once, stores the result and
 * hands it back. A page view only ever calls peek() (never an ability); the AJAX
 * endpoint and the hourly warm job call load().
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use Specflux_Marketing_Analytics\Cache\Cache_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Cache-aware tile execution.
 */
class Tile_Loader {

	/**
	 * Seconds the browser waits before asking again about a queued (pending) answer.
	 */
	const PENDING_RETRY = 20;

	/**
	 * Tile service.
	 *
	 * @var Tile_Service
	 */
	private $service;

	/**
	 * Cache.
	 *
	 * @var Tile_Cache
	 */
	private $cache;

	/**
	 * Results already produced in this request, by cache key (identical tiles share one run).
	 *
	 * @var array
	 */
	private $memo = array();

	/**
	 * Constructor.
	 *
	 * @param Tile_Service|null $service Service.
	 * @param Tile_Cache|null   $cache   Cache.
	 */
	public function __construct( ?Tile_Service $service = null, ?Tile_Cache $cache = null ) {
		$this->service = $service ?? new Tile_Service();
		$this->cache   = $cache ?? new Tile_Cache();
	}

	/**
	 * Concrete tile definition for a stored tile.
	 *
	 * The tile's own range and compare setting win over the dashboard's.
	 *
	 * @param array $layout Dashboard layout.
	 * @param array $tile   Stored tile.
	 * @return array Definition for Tile_Service, plus `range_label`.
	 */
	public function definition( array $layout, array $tile ) {
		$spec  = is_array( $tile['range'] ?? null ) ? $tile['range'] : ( $layout['range'] ?? null );
		$range = Dashboard_Range::resolve( $spec );

		$definition = array(
			'source'      => (string) $tile['source'],
			'shape'       => (string) $tile['shape'],
			'args'        => is_array( $tile['args'] ?? null ) ? $tile['args'] : array(),
			'range'       => array(
				'start' => $range['start'],
				'end'   => $range['end'],
			),
			'compare'     => isset( $tile['compare'] ) && null !== $tile['compare'] ? (bool) $tile['compare'] : ! empty( $layout['compare'] ),
			'range_label' => $range['label'],
		);

		if ( Tile_Service::GENERIC_SOURCE === $definition['source'] ) {
			$definition['ability'] = (string) ( $tile['ability'] ?? '' );
		}

		return $definition;
	}

	/**
	 * Whether the ability behind a tile takes start_date and end_date, so the range actually applies.
	 *
	 * Sources whose ability has its own period arguments (a fixed window, num_of_days) keep them.
	 * An ability that is not registered (not connected) reports true: the range is irrelevant then.
	 *
	 * @param array $tile Tile definition.
	 * @return bool
	 */
	public static function range_applied( array $tile ) {
		$id = (string) ( $tile['source'] ?? '' );
		if ( Tile_Service::GENERIC_SOURCE === $id ) {
			$name = (string) ( $tile['ability'] ?? '' );
		} else {
			$source = Tile_Source_Registry::get( $id );
			$name   = null === $source ? '' : $source['ability'];
		}

		$ability = '' === $name ? null : Tile_Source_Registry::find_ability( $name );
		if ( null === $ability ) {
			return true;
		}

		$schema = (array) $ability->get_input_schema();
		$props  = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();

		return isset( $props['start_date'], $props['end_date'] );
	}

	/**
	 * What the cache holds for a tile, without running anything.
	 *
	 * @param array $definition Tile definition.
	 * @return array { key, status: fresh|stale|missing, payload?, stored_at?, age?, range_applied, range_label }
	 */
	public function peek( array $definition ) {
		$key   = Tile_Cache::key( $definition );
		$entry = $this->cache->get( $key );

		$out = array(
			'key'           => $key,
			'status'        => 'missing',
			'range_applied' => self::range_applied( $definition ),
			'range_label'   => (string) ( $definition['range_label'] ?? '' ),
		);

		if ( null !== $entry ) {
			$out['status']    = $entry['fresh'] ? 'fresh' : 'stale';
			$out['payload']   = self::present( $entry['payload'], ! empty( $definition['compare'] ) );
			$out['stored_at'] = (int) $entry['stored_at'];
			$out['age']       = max( 0, time() - (int) $entry['stored_at'] );

			return $out;
		}

		// A source that is not connected (or no longer registered) answers without calling anything, so say so now instead of after a round trip.
		$source = Tile_Source_Registry::get( (string) ( $definition['source'] ?? '' ) );
		if ( Tile_Service::GENERIC_SOURCE !== ( $definition['source'] ?? '' ) && ( null === $source || ! Tile_Source_Registry::is_available( $source ) ) ) {
			$out['status']    = 'fresh';
			$out['payload']   = $this->service->run( $definition );
			$out['stored_at'] = time();
			$out['age']       = 0;
		}

		return $out;
	}

	/**
	 * Answer for a tile: from the cache when fresh, otherwise by running it.
	 *
	 * @param array $definition Tile definition.
	 * @param bool  $force      A manual refresh: skip the cache and the client caches below it, at most once a minute per tile.
	 * @return array { key, payload, stored_at, age, source: cache|live, rate_limited, retry_after, range_applied, range_label }
	 */
	public function load( array $definition, $force = false ) {
		$key     = Tile_Cache::key( $definition );
		$compare = ! empty( $definition['compare'] );
		$entry   = $this->cache->get( $key );

		$base = array(
			'key'           => $key,
			'rate_limited'  => false,
			'retry_after'   => 0,
			'range_applied' => self::range_applied( $definition ),
			'range_label'   => (string) ( $definition['range_label'] ?? '' ),
		);

		if ( $force ) {
			$wait = $this->cache->retry_after( $key );
			if ( $wait > 0 ) {
				$base['rate_limited'] = true;
				$base['retry_after']  = $wait;

				return $base + $this->from_entry( $entry, $compare );
			}
		} elseif ( null !== $entry && $entry['fresh'] ) {
			return $base + $this->from_entry( $entry, $compare );
		} elseif ( isset( $this->memo[ $key ] ) ) {
			return $base + $this->memo[ $key ];
		}

		if ( $force ) {
			Cache_Manager::bypass_reads( true );
		}

		try {
			$payload = $this->service->run( $definition );
		} finally {
			if ( $force ) {
				Cache_Manager::bypass_reads( false );
			}
		}

		$now = time();
		$this->cache->put( $key, $payload, $definition );

		// A failed or queued run does not use up the minute, so Retry works straight away.
		if ( $force && Tile_Payload::STATE_ERROR !== ( $payload['state'] ?? '' ) && Tile_Cache::is_cacheable( $payload ) ) {
			$this->cache->mark_refreshed( $key );
		}

		$result = array(
			'payload'   => self::present( $payload, $compare ),
			'stored_at' => $now,
			'age'       => 0,
			'source'    => 'live',
		);

		if ( 'pending' === ( $payload['reason'] ?? '' ) ) {
			$result['retry_after'] = self::PENDING_RETRY;
		}

		if ( Tile_Cache::is_cacheable( $payload ) ) {
			$this->memo[ $key ] = $result;
		}

		return array_merge( $base, $result );
	}

	/**
	 * The payload as the tile should show it: with compare off, previous values are hidden.
	 *
	 * Sources that carry their previous period in the same answer always return it; the
	 * dashboard's compare setting decides whether it is shown. Sources that need a second
	 * call simply never made it when compare was off.
	 *
	 * @param array $payload Cached payload.
	 * @param bool  $compare Whether comparison is on for this tile.
	 * @return array
	 */
	public static function present( array $payload, $compare ) {
		if ( $compare || Tile_Payload::STATE_OK !== ( $payload['state'] ?? '' ) ) {
			return $payload;
		}

		if ( 'kpi' === ( $payload['shape'] ?? '' ) ) {
			$payload['previous']  = null;
			$payload['delta_pct'] = null;
		} elseif ( 'trend' === ( $payload['shape'] ?? '' ) ) {
			$payload['comparison'] = null;
		}

		return $payload;
	}

	/**
	 * Result fields from a cache entry (or an empty answer when there is none).
	 *
	 * @param array|null $entry   Cache entry.
	 * @param bool       $compare Compare flag.
	 * @return array
	 */
	private function from_entry( $entry, $compare ) {
		if ( null === $entry ) {
			return array(
				'payload'   => null,
				'stored_at' => 0,
				'age'       => 0,
				'source'    => 'cache',
			);
		}

		return array(
			'payload'   => self::present( $entry['payload'], $compare ),
			'stored_at' => (int) $entry['stored_at'],
			'age'       => max( 0, time() - (int) $entry['stored_at'] ),
			'source'    => 'cache',
		);
	}
}
