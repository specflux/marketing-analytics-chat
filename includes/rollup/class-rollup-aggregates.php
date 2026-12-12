<?php
/**
 * Rollup aggregates
 *
 * The one place that turns a site's dashboards into the small, shareable summary an agency's
 * rollup screen reads: for every single-figure (kpi) tile, its title, value, previous value,
 * unit, period and when the numbers were saved. The agency endpoint serves this to a linked site,
 * and Pro reads it straight from each Multisite sub-site.
 *
 * It only reads saved answers. It asks Tile_Cache::get() for a tile and, for a formula tile, works
 * the figure out from its inputs' saved answers. It never starts a tile run, never runs an
 * ability and never touches a credential. Charts, tables and funnels are left out entirely (they
 * can carry names, pages and queries); an error message from a source is replaced by a state word.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Rollup;

use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use Specflux_Marketing_Analytics\Dashboard\Formula_Tile;
use Specflux_Marketing_Analytics\Dashboard\Tile_Cache;
use Specflux_Marketing_Analytics\Dashboard\Tile_Loader;
use Specflux_Marketing_Analytics\Dashboard\Tile_Payload;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Builds the shareable summary from saved tile answers.
 */
class Rollup_Aggregates {

	/**
	 * Version of the summary format.
	 */
	const SCHEMA = 1;

	/**
	 * Most tiles one summary carries.
	 */
	const MAX_TILES = 60;

	/**
	 * Tile states a summary may carry. Anything else becomes `error`.
	 */
	const STATES = array( 'ok', 'no_data', 'not_tracked', 'not_connected', 'error', 'missing' );

	/**
	 * Dashboard store.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Tile cache.
	 *
	 * @var Tile_Cache
	 */
	private $cache;

	/**
	 * Loader, used only to build tile definitions (never to load).
	 *
	 * @var Tile_Loader
	 */
	private $loader;

	/**
	 * Constructor.
	 *
	 * @param Dashboard_Store|null $store  Store.
	 * @param Tile_Cache|null      $cache  Cache.
	 * @param Tile_Loader|null     $loader Loader (only definition() is used).
	 */
	public function __construct( ?Dashboard_Store $store = null, ?Tile_Cache $cache = null, ?Tile_Loader $loader = null ) {
		$this->store  = $store ?? new Dashboard_Store();
		$this->cache  = $cache ?? new Tile_Cache();
		$this->loader = $loader ?? new Tile_Loader( null, $this->cache );
	}

	/**
	 * The summary for some dashboards.
	 *
	 * @param int[]|null $dashboard_ids Dashboard post IDs, or null for every dashboard on this site.
	 * @return array { schema, generated_at, dashboards: [ { id, title, tiles: [ ... ] } ] }
	 */
	public function build( ?array $dashboard_ids = null ) {
		if ( null === $dashboard_ids ) {
			$dashboard_ids = array_map(
				static function ( $row ) {
					return (int) $row['id'];
				},
				$this->store->all()
			);
		}

		$out       = array();
		$remaining = self::MAX_TILES;

		foreach ( $dashboard_ids as $id ) {
			if ( $remaining < 1 ) {
				break;
			}

			$dashboard = $this->store->get( (int) $id );
			if ( null === $dashboard ) {
				continue;
			}

			$tiles      = array_slice( $this->tiles( $dashboard['layout'] ), 0, $remaining );
			$remaining -= count( $tiles );

			if ( empty( $tiles ) ) {
				continue;
			}

			$out[] = array(
				'id'    => (int) $dashboard['id'],
				'title' => (string) $dashboard['title'],
				'tiles' => $tiles,
			);
		}

		return array(
			'schema'       => self::SCHEMA,
			'generated_at' => time(),
			'dashboards'   => $out,
		);
	}

	/**
	 * The single-figure tiles of one layout.
	 *
	 * @param array $layout Dashboard layout.
	 * @return array[]
	 */
	private function tiles( array $layout ) {
		$rows = array();

		foreach ( (array) ( $layout['tiles'] ?? array() ) as $tile ) {
			if ( ! is_array( $tile ) || 'kpi' !== ( $tile['shape'] ?? '' ) ) {
				continue;
			}

			$definition = $this->loader->definition( $layout, $tile );
			$answer     = $this->answer( $definition );
			$payload    = $answer['payload'];
			$ok         = is_array( $payload ) && Tile_Payload::STATE_OK === ( $payload['state'] ?? '' ) && 'kpi' === ( $payload['shape'] ?? '' );
			$state      = null === $payload ? 'missing' : (string) ( $payload['state'] ?? 'error' );

			if ( ! in_array( $state, self::STATES, true ) ) {
				$state = 'error';
			}

			$applied = Formula_Tile::is_formula( $definition ) || Tile_Loader::range_applied( $definition );

			$rows[] = array(
				'id'         => (string) $tile['id'],
				'title'      => Formula_Tile::label_for( $tile ),
				'shape'      => 'kpi',
				'state'      => $ok ? 'ok' : $state,
				'value'      => $ok ? self::float_or_null( $payload['value'] ?? null ) : null,
				'previous'   => $ok ? self::float_or_null( $payload['previous'] ?? null ) : null,
				'delta_pct'  => $ok ? self::float_or_null( $payload['delta_pct'] ?? null ) : null,
				'unit'       => $ok ? (string) ( $payload['unit'] ?? '' ) : '',
				'period'     => $applied ? array(
					'label' => (string) ( $definition['range_label'] ?? '' ),
					'start' => (string) ( $definition['range']['start'] ?? '' ),
					'end'   => (string) ( $definition['range']['end'] ?? '' ),
				) : null,
				'updated_at' => $ok ? (int) $answer['stored_at'] : 0,
			);
		}

		return $rows;
	}

	/**
	 * The saved answer for a tile definition, without running anything.
	 *
	 * @param array $definition Tile definition.
	 * @return array { payload: array|null, stored_at: int }
	 */
	private function answer( array $definition ) {
		if ( Formula_Tile::is_formula( $definition ) ) {
			$result = Formula_Tile::compute(
				$definition,
				function ( array $input ) {
					$saved = $this->saved( $input );

					return array(
						'payload' => $saved['payload'],
						'age'     => $saved['payload'] ? max( 0, time() - $saved['stored_at'] ) : 0,
					);
				}
			);

			return array(
				'payload'   => is_array( $result['payload'] ) ? array_merge( array( 'shape' => 'kpi' ), $result['payload'] ) : null,
				'stored_at' => time() - (int) $result['age'],
			);
		}

		return $this->saved( $definition );
	}

	/**
	 * What the tile cache holds for an ordinary tile.
	 *
	 * @param array $definition Tile definition.
	 * @return array { payload: array|null, stored_at: int }
	 */
	private function saved( array $definition ) {
		$entry = $this->cache->get( Tile_Cache::key( $definition ) );

		if ( null === $entry || ! is_array( $entry['payload'] ) ) {
			return array(
				'payload'   => null,
				'stored_at' => 0,
			);
		}

		return array(
			'payload'   => Tile_Loader::present( $entry['payload'], ! empty( $definition['compare'] ) ),
			'stored_at' => (int) $entry['stored_at'],
		);
	}

	/**
	 * A finite float, or null.
	 *
	 * @param mixed $value Raw value.
	 * @return float|null
	 */
	private static function float_or_null( $value ) {
		$number = Tile_Payload::number( $value );

		return null === $number ? null : (float) $number;
	}
}
