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
	 * @param int   $depth  Formula levels above this tile (a formula's inputs are defined one level down).
	 * @return array Definition for Tile_Service, plus `range_label`, `range_preset`, `target` and, for a formula, `formula`.
	 */
	public function definition( array $layout, array $tile, $depth = 0 ) {
		$spec  = is_array( $tile['range'] ?? null ) ? $tile['range'] : ( $layout['range'] ?? null );
		$range = Dashboard_Range::resolve( $spec );

		$definition = array(
			'source'       => (string) $tile['source'],
			'shape'        => (string) $tile['shape'],
			'args'         => is_array( $tile['args'] ?? null ) ? $tile['args'] : array(),
			'range'        => array(
				'start' => $range['start'],
				'end'   => $range['end'],
			),
			'compare'      => isset( $tile['compare'] ) && null !== $tile['compare'] ? (bool) $tile['compare'] : ! empty( $layout['compare'] ),
			'range_label'  => $range['label'],
			'range_preset' => (string) ( Dashboard_Range::sanitize( $spec )['preset'] ?? Dashboard_Range::DEFAULT_PRESET ),
			'target'       => $tile['target'] ?? null,
		);

		if ( Tile_Service::GENERIC_SOURCE === $definition['source'] ) {
			$definition['ability'] = (string) ( $tile['ability'] ?? '' );
		}

		if ( Formula_Tile::SOURCE === $definition['source'] ) {
			$definition['formula'] = $this->formula_definition( $layout, $tile, (int) $depth );
		}

		return $definition;
	}

	/**
	 * The inputs of a formula tile as concrete tile definitions.
	 *
	 * @param array $layout Dashboard layout.
	 * @param array $tile   Stored formula tile.
	 * @param int   $depth  Formula levels above this one.
	 * @return array { expression, unit, inputs: name => { id, label, definition | missing } }
	 */
	private function formula_definition( array $layout, array $tile, $depth ) {
		$args   = Formula_Tile::clean_args( $tile['args'] ?? array() );
		$by_id  = array();
		$inputs = array();

		foreach ( (array) ( $layout['tiles'] ?? array() ) as $candidate ) {
			if ( is_array( $candidate ) && isset( $candidate['id'] ) ) {
				$by_id[ $candidate['id'] ] = $candidate;
			}
		}

		foreach ( $args['inputs'] as $name => $id ) {
			if ( isset( $by_id[ $id ] ) && $depth >= Formula_Tile::MAX_DEPTH ) {
				$inputs[ $name ] = array(
					'id'       => $id,
					'label'    => Formula_Tile::label_for( $by_id[ $id ] ),
					'too_deep' => true,
				);
				continue;
			}

			if ( ! isset( $by_id[ $id ] ) ) {
				$inputs[ $name ] = array(
					'id'      => $id,
					'label'   => strtoupper( $name ),
					'missing' => true,
				);
				continue;
			}

			$inputs[ $name ] = array(
				'id'         => $id,
				'label'      => Formula_Tile::label_for( $by_id[ $id ] ),
				'definition' => $this->definition( $layout, $by_id[ $id ], $depth + 1 ),
			);
		}

		return array(
			'expression' => $args['expression'],
			'unit'       => $args['unit'],
			'inputs'     => $inputs,
		);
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
		$out = $this->peek_cached( $definition );

		if ( isset( $out['payload'] ) && is_array( $out['payload'] ) ) {
			$out['payload'] = Tile_Markers::attach( Tile_Goal::attach( $out['payload'], $definition ), $definition );
		}

		return $out;
	}

	/**
	 * What the cache holds for a tile, without the target's progress.
	 *
	 * @param array $definition Tile definition.
	 * @return array See peek().
	 */
	private function peek_cached( array $definition ) {
		if ( Formula_Tile::is_formula( $definition ) ) {
			return $this->peek_formula( $definition );
		}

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
		$out = $this->load_cached( $definition, $force );

		if ( isset( $out['payload'] ) && is_array( $out['payload'] ) ) {
			$out['payload'] = Tile_Markers::attach( Tile_Goal::attach( $out['payload'], $definition ), $definition );
		}

		return $out;
	}

	/**
	 * Answer for a tile, without the target's progress.
	 *
	 * @param array $definition Tile definition.
	 * @param bool  $force      Manual refresh.
	 * @return array See load().
	 */
	private function load_cached( array $definition, $force ) {
		if ( Formula_Tile::is_formula( $definition ) ) {
			return $this->load_formula( $definition );
		}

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
	 * A formula tile's answer from its inputs' cached answers; never runs an ability and never stores anything.
	 *
	 * @param array $definition Formula definition.
	 * @return array { payload: array|null, age: int, waiting: string }
	 */
	private function formula_answer( array $definition ) {
		return Formula_Tile::compute(
			$definition,
			function ( array $input ) {
				return $this->peek( $input );
			}
		);
	}

	/**
	 * Peek at a formula tile: computed now when every input has a cached answer, otherwise "missing" until they load.
	 *
	 * @param array $definition Formula definition.
	 * @return array See peek().
	 */
	private function peek_formula( array $definition ) {
		$answer = $this->formula_answer( $definition );

		$out = array(
			'key'           => Tile_Cache::key( $definition ),
			'status'        => 'missing',
			'range_applied' => true,
			'range_label'   => (string) ( $definition['range_label'] ?? '' ),
		);

		if ( null !== $answer['payload'] ) {
			$payload = $this->stamp_formula( $answer['payload'], $definition );

			$out['status']    = 'fresh';
			$out['payload']   = self::present( $payload, ! empty( $definition['compare'] ) );
			$out['stored_at'] = time() - $answer['age'];
			$out['age']       = $answer['age'];
		}

		return $out;
	}

	/**
	 * Answer for a formula tile when the browser asks: the same computation, and an honest "not loaded yet" when an input still has no cached answer.
	 *
	 * @param array $definition Formula definition.
	 * @return array See load().
	 */
	private function load_formula( array $definition ) {
		$answer  = $this->formula_answer( $definition );
		$payload = $answer['payload'];

		if ( null === $payload ) {
			$payload = Tile_Payload::state(
				Tile_Payload::STATE_NO_DATA,
				sprintf(
					/* translators: %s: the name of a dashboard tile. */
					__( '“%s” has not loaded yet. Refresh it, then refresh this tile.', 'specflux-marketing-analytics-chat' ),
					$answer['waiting']
				),
				'formula_input_pending'
			);
		}

		return array(
			'key'           => Tile_Cache::key( $definition ),
			'rate_limited'  => false,
			'retry_after'   => 0,
			'range_applied' => true,
			'range_label'   => (string) ( $definition['range_label'] ?? '' ),
			'payload'       => self::present( $this->stamp_formula( $payload, $definition ), ! empty( $definition['compare'] ) ),
			'stored_at'     => time() - $answer['age'],
			'age'           => $answer['age'],
			'source'        => 'cache',
		);
	}

	/**
	 * Give a formula payload the fields every tile payload carries.
	 *
	 * @param array $payload    Payload from Formula_Tile::compute().
	 * @param array $definition Formula definition.
	 * @return array
	 */
	private function stamp_formula( array $payload, array $definition ) {
		$payload['shape']        = (string) ( $definition['shape'] ?? 'kpi' );
		$payload['source']       = Formula_Tile::SOURCE;
		$payload['generated_at'] = time();

		return $payload;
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
