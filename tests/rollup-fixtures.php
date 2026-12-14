<?php
/**
 * Fixtures for the agency link tests: a saved dashboard, a tile cache filled the way the warm job fills
 * it, and a fake ability whose every run is counted so a test can prove the endpoint never ran one.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests;

use Specflux_Marketing_Analytics\Dashboard\Dashboard_Layout;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use Specflux_Marketing_Analytics\Dashboard\Tile_Cache;
use Specflux_Marketing_Analytics\Dashboard\Tile_Loader;
use Specflux_Marketing_Analytics\Dashboard\Tile_Normalizers;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;

trait Rollup_Fixtures {

	/**
	 * Times the fake ability ran.
	 *
	 * @var int
	 */
	protected $ability_runs = 0;

	/**
	 * Reset globals and register a fake source whose ability counts its runs.
	 */
	protected function fixtures_up(): void {
		global $mock_options, $mock_post_meta, $mock_transients;
		$mock_options    = array();
		$mock_post_meta  = array();
		$mock_transients = array();

		$this->ability_runs                     = 0;
		$GLOBALS['specflux_mac_test_posts']     = array();
		$GLOBALS['mock_user_caps']              = array();
		$GLOBALS['mock_nonce_valid']            = true;
		$GLOBALS['mock_env_type']               = 'production';
		$GLOBALS['mock_is_ssl']                 = true;
		$GLOBALS['mock_http_requests']          = array();
		$GLOBALS['specflux_mac_test_abilities'] = array(
			'test/get-count' => array(
				'callback'     => function () {
					++$this->ability_runs;
					return array( 'content' => array( array( 'type' => 'text', 'text' => '{"count":1}' ) ) );
				},
				'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'start_date' => array( 'type' => 'string' ),
						'end_date'   => array( 'type' => 'string' ),
					),
				),
			),
		);

		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function ( $core ) {
			$source = array(
				'id'        => 'fx_count',
				'label'     => 'Fixture count',
				'group'     => 'woocommerce',
				'ability'   => 'test/get-count',
				'shapes'    => array( 'kpi', 'trend', 'table', 'bar', 'funnel' ),
				'normalize' => Tile_Normalizers::make(
					array(
						'kpi' => static function ( $data ) {
							return array( 'value' => $data['count'] ?? null );
						},
					)
				),
				'available' => static function () {
					return true;
				},
			);

			return array_merge( $core, array( $source ) );
		};
		Tile_Source_Registry::reset();
	}

	/**
	 * Remove what fixtures_up() set.
	 */
	protected function fixtures_down(): void {
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'], $GLOBALS['mock_env_type'], $GLOBALS['mock_is_ssl'], $GLOBALS['mock_http_handler'] );
		$GLOBALS['specflux_mac_test_abilities'] = array();
		$GLOBALS['specflux_mac_test_posts']     = array();
		$_POST                                  = array();
		$_SERVER['REMOTE_ADDR']                 = '203.0.113.9';
		Tile_Source_Registry::reset();
	}

	/**
	 * Save a dashboard.
	 *
	 * @param array  $tiles Tiles (id, shape, title, size, source optional).
	 * @param string $title Dashboard name.
	 * @return int Post ID.
	 */
	protected function make_dashboard( array $tiles, string $title = 'Store overview' ): int {
		$store = new Dashboard_Store();
		$id    = $store->create( $title );
		$clean = array();

		foreach ( $tiles as $tile ) {
			$clean[] = array_merge(
				array(
					'source'  => 'fx_count',
					'args'    => array(),
					'ability' => '',
					'size'    => 'M',
					'range'   => null,
					'compare' => null,
				),
				$tile
			);
		}

		$layout = array(
			'version' => Dashboard_Layout::VERSION,
			'range'   => array( 'preset' => '30d' ),
			'compare' => true,
			'tiles'   => $clean,
		);

		update_post_meta( $id, Dashboard_Store::META_LAYOUT, wp_slash( wp_json_encode( $layout ) ) );

		return (int) $id;
	}

	/**
	 * Put an answer in the tile cache, as the hourly warm job would.
	 *
	 * @param int    $dashboard_id Dashboard.
	 * @param string $tile_id      Tile id.
	 * @param array  $payload      Tile payload.
	 * @param int    $age          Seconds since it was stored.
	 */
	protected function warm_tile( int $dashboard_id, string $tile_id, array $payload, int $age = 0 ): void {
		$dashboard = ( new Dashboard_Store() )->get( $dashboard_id );
		$loader    = new Tile_Loader();

		foreach ( $dashboard['layout']['tiles'] as $tile ) {
			if ( $tile['id'] === $tile_id ) {
				$definition = $loader->definition( $dashboard['layout'], $tile );
				$key        = Tile_Cache::key( $definition );
				( new Tile_Cache() )->put( $key, $payload, $definition );

				if ( $age > 0 ) {
					$entry                                                            = get_transient( Tile_Cache::PREFIX . $key );
					$entry['stored_at']                                               = time() - $age;
					$entry['fresh_until']                                             = time() - $age + Tile_Cache::ttl( $definition );
					$GLOBALS['mock_transients'][ Tile_Cache::PREFIX . $key ]['value'] = $entry;
				}
				return;
			}
		}
	}
}
