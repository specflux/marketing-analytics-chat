<?php
/**
 * Tests for the tile cache, the loader (refresh and rate limit) and the
 * hourly dashboard warm-up job.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Cache\Cache_Manager;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Warmer;
use Specflux_Marketing_Analytics\Dashboard\Tile_Cache;
use Specflux_Marketing_Analytics\Dashboard\Tile_Loader;
use Specflux_Marketing_Analytics\Dashboard\Tile_Normalizers;
use Specflux_Marketing_Analytics\Dashboard\Tile_Payload;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;

/**
 * Tile cache, loader and warmer test class.
 */
class TileCacheTest extends TestCase {

	/**
	 * Sources registered for the test.
	 *
	 * @var array
	 */
	private $sources = array();

	/**
	 * Calls made to the fake ability, by source group.
	 *
	 * @var int
	 */
	private $calls = 0;

	/**
	 * Set up fakes: one ability, sources in several groups.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_transients, $mock_post_meta, $mock_user_can, $mock_options;
		$mock_transients = array();
		$mock_post_meta  = array();
		$mock_options    = array();
		$mock_user_can   = true;
		$this->calls     = 0;

		$GLOBALS['specflux_mac_test_posts']         = array();
		$GLOBALS['specflux_mac_test_user_id']       = 1;
		$GLOBALS['specflux_mac_test_ability_calls'] = array();
		$GLOBALS['specflux_mac_test_cron']          = array();
		$GLOBALS['specflux_mac_test_abilities']     = array(
			'test/get-count' => array(
				'callback'     => function () {
					++$this->calls;
					return $this->envelope( $GLOBALS['specflux_mac_test_response'] );
				},
				'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'start_date' => array( 'type' => 'string' ),
						'end_date'   => array( 'type' => 'string' ),
						'n'          => array( 'type' => 'integer' ),
					),
				),
			),
		);
		$GLOBALS['specflux_mac_test_response']                              = array( 'count' => 5 );
		$this->sources                                                      = array();
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = function ( $core ) {
			return array_merge( $core, $this->sources );
		};
		foreach ( array( 'ga4', 'gsc', 'clarity', 'woocommerce', 'pagespeed' ) as $group ) {
			$this->add_source( 'q_' . $group, $group );
		}
		$this->add_source( 'q_ga4_rerun', 'ga4', array( 'compare' => 'rerun' ) );
		$this->add_source(
			'q_pending',
			'cross_platform',
			array(
				'normalize' => Tile_Normalizers::make(
					array(
						'kpi'  => static function ( $data ) {
							return array( 'value' => $data['count'] ?? null );
						},
						'gate' => static function ( $data ) {
							return ! empty( $data['pending'] ) ? Tile_Payload::state( Tile_Payload::STATE_NO_DATA, 'Measuring', 'pending' ) : null;
						},
					)
				),
			)
		);
		Tile_Source_Registry::reset();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		global $mock_user_can, $mock_nonce_valid;
		$mock_user_can    = true;
		$mock_nonce_valid = true;
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_warm_skip_groups'], $GLOBALS['specflux_mac_test_response'] );
		$GLOBALS['specflux_mac_test_abilities'] = array();
		$GLOBALS['specflux_mac_test_posts']     = array();
		$GLOBALS['specflux_mac_test_user_id']   = 1;
		Cache_Manager::bypass_reads( false );
		Tile_Source_Registry::reset();
		parent::tearDown();
	}

	/**
	 * Wrap data the way Ability_Response::tool() does.
	 *
	 * @param mixed $data Data.
	 * @return array
	 */
	private function envelope( $data ): array {
		return array( 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( $data ) ) ) );
	}

	/**
	 * Register a fake source.
	 *
	 * @param string $id    Source id.
	 * @param string $group Group slug.
	 * @param array  $extra Overrides.
	 */
	private function add_source( string $id, string $group, array $extra = array() ): void {
		$this->sources[] = array_merge(
			array(
				'id'        => $id,
				'label'     => $id,
				'group'     => $group,
				'ability'   => 'test/get-count',
				'shapes'    => array( 'kpi' ),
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
			),
			$extra
		);
	}

	/**
	 * A tile definition.
	 *
	 * @param string $source  Source id.
	 * @param array  $extra   Overrides.
	 * @return array
	 */
	private function tile( string $source, array $extra = array() ): array {
		return array_merge(
			array(
				'source'  => $source,
				'shape'   => 'kpi',
				'args'    => array(),
				'range'   => array( 'start' => '2026-12-01', 'end' => '2026-12-07' ),
				'compare' => false,
			),
			$extra
		);
	}

	/**
	 * The documented time to live per source group.
	 */
	public function test_ttl_by_group(): void {
		$this->assertSame( HOUR_IN_SECONDS, Tile_Cache::ttl( $this->tile( 'q_clarity' ) ) );
		$this->assertSame( 30 * MINUTE_IN_SECONDS, Tile_Cache::ttl( $this->tile( 'q_ga4' ) ) );
		$this->assertSame( DAY_IN_SECONDS, Tile_Cache::ttl( $this->tile( 'q_gsc' ) ) );
		$this->assertSame( 15 * MINUTE_IN_SECONDS, Tile_Cache::ttl( $this->tile( 'q_woocommerce' ) ) );
		$this->assertSame( 15 * MINUTE_IN_SECONDS, Tile_Cache::ttl( $this->tile( 'not_registered' ) ), 'Anything else gets the default.' );

		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_ttl'] = static function () {
			return 5;
		};
		$this->assertSame( MINUTE_IN_SECONDS, Tile_Cache::ttl( $this->tile( 'q_ga4' ) ), 'A filter cannot go under one minute.' );
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_ttl'] );
	}

	/**
	 * The key changes with every input that changes the answer, and with nothing else.
	 */
	public function test_cache_key(): void {
		$base = Tile_Cache::key( $this->tile( 'q_ga4' ) );

		$this->assertSame( 32, strlen( $base ) );
		$this->assertSame( $base, Tile_Cache::key( $this->tile( 'q_ga4', array( 'args' => array() ) ) ) );
		$this->assertNotSame( $base, Tile_Cache::key( $this->tile( 'q_gsc' ) ), 'Source.' );
		$this->assertNotSame( $base, Tile_Cache::key( $this->tile( 'q_ga4', array( 'args' => array( 'limit' => 5 ) ) ) ), 'Args.' );
		$this->assertNotSame( $base, Tile_Cache::key( $this->tile( 'q_ga4', array( 'range' => array( 'start' => '2026-12-02', 'end' => '2026-12-07' ) ) ) ), 'Range.' );
		$this->assertSame(
			Tile_Cache::key( $this->tile( 'q_ga4', array( 'args' => array( 'a' => 1, 'b' => 2 ) ) ) ),
			Tile_Cache::key( $this->tile( 'q_ga4', array( 'args' => array( 'b' => 2, 'a' => 1 ) ) ) ),
			'Argument order does not matter.'
		);

		// Compare only matters to sources that rerun the ability for the previous period.
		$this->assertSame( $base, Tile_Cache::key( $this->tile( 'q_ga4', array( 'compare' => true ) ) ) );
		$this->assertNotSame( Tile_Cache::key( $this->tile( 'q_ga4_rerun' ) ), Tile_Cache::key( $this->tile( 'q_ga4_rerun', array( 'compare' => true ) ) ) );
	}

	/**
	 * Hit, miss, fresh versus stale, and expiry.
	 */
	public function test_cache_hit_miss_and_expiry(): void {
		global $mock_transients;
		$cache   = new Tile_Cache();
		$tile    = $this->tile( 'q_ga4' );
		$key     = Tile_Cache::key( $tile );
		$payload = array( 'state' => 'ok', 'shape' => 'kpi', 'value' => 3 );

		$this->assertNull( $cache->get( $key ), 'Miss.' );
		$this->assertTrue( $cache->put( $key, $payload, $tile ) );

		$entry = $cache->get( $key );
		$this->assertSame( 3, $entry['payload']['value'] );
		$this->assertTrue( $entry['fresh'], 'Hit.' );

		// Past the time to live but inside the keep window: still served, marked stale.
		$mock_transients[ Tile_Cache::PREFIX . $key ]['value']['fresh_until'] = time() - 1;
		$stale                                                                = $cache->get( $key );
		$this->assertFalse( $stale['fresh'] );
		$this->assertSame( 3, $stale['payload']['value'] );

		// The transient itself keeps for twice the time to live, then is gone.
		$this->assertEqualsWithDelta( time() + 2 * 30 * MINUTE_IN_SECONDS, $mock_transients[ Tile_Cache::PREFIX . $key ]['expiration'], 2 );
		$mock_transients[ Tile_Cache::PREFIX . $key ]['expiration'] = time() - 1;
		$this->assertNull( $cache->get( $key ), 'Expired.' );

		$cache->put( $key, $payload, $tile );
		$cache->forget( $key );
		$this->assertNull( $cache->get( $key ) );
	}

	/**
	 * Not connected, a permission refusal and a queued run are never stored; errors are stored briefly.
	 */
	public function test_what_is_not_cached(): void {
		global $mock_transients;
		$cache = new Tile_Cache();
		$tile  = $this->tile( 'q_ga4' );
		$key   = Tile_Cache::key( $tile );

		$this->assertFalse( $cache->put( $key, Tile_Payload::state( Tile_Payload::STATE_NOT_CONNECTED, 'x' ), $tile ) );
		$this->assertFalse( $cache->put( $key, Tile_Payload::state( Tile_Payload::STATE_NO_DATA, 'x', 'pending' ), $tile ), 'Pending is not cached.' );
		$this->assertFalse( $cache->put( $key, Tile_Payload::state( Tile_Payload::STATE_ERROR, 'x', 'ability_invalid_permissions' ), $tile ), 'A permission error depends on who asked.' );
		$this->assertNull( $cache->get( $key ) );

		$this->assertTrue( $cache->put( $key, Tile_Payload::state( Tile_Payload::STATE_NO_DATA, 'x' ), $tile ), 'Real no-data is cached.' );
		$this->assertTrue( $cache->put( $key, Tile_Payload::state( Tile_Payload::STATE_ERROR, 'boom', 'other' ), $tile ) );
		$this->assertEqualsWithDelta( time() + Tile_Cache::ERROR_TTL, $mock_transients[ Tile_Cache::PREFIX . $key ]['expiration'], 2, 'Errors are kept for a minute only.' );
	}

	/**
	 * A second load inside the time to live does not call the ability.
	 */
	public function test_loader_serves_from_cache(): void {
		$loader = new Tile_Loader();
		$tile   = $this->tile( 'q_ga4' );

		$first = $loader->load( $tile );
		$this->assertSame( 'live', $first['source'] );
		$this->assertSame( 5, $first['payload']['value'] );
		$this->assertSame( 1, $this->calls );

		$second = ( new Tile_Loader() )->load( $tile );
		$this->assertSame( 1, $this->calls, 'Served from the transient.' );
		$this->assertSame( 5, $second['payload']['value'] );
		$this->assertSame( 'fresh', ( new Tile_Loader() )->peek( $tile )['status'] );
	}

	/**
	 * Identical tiles in one request share one run.
	 */
	public function test_identical_tiles_share_one_run(): void {
		$loader = new Tile_Loader();
		$loader->load( $this->tile( 'q_ga4' ) );
		$loader->load( $this->tile( 'q_ga4' ) );
		$this->assertSame( 1, $this->calls );
	}

	/**
	 * Manual refresh runs the ability again, then the minute limit applies.
	 */
	public function test_refresh_is_rate_limited_to_once_a_minute(): void {
		global $mock_transients;
		$tile   = $this->tile( 'q_ga4' );
		$loader = new Tile_Loader();
		$loader->load( $tile );
		$this->assertSame( 1, $this->calls );

		$GLOBALS['specflux_mac_test_response'] = array( 'count' => 9 );
		$forced                               = ( new Tile_Loader() )->load( $tile, true );
		$this->assertSame( 2, $this->calls );
		$this->assertFalse( $forced['rate_limited'] );
		$this->assertSame( 9, $forced['payload']['value'] );

		$again = ( new Tile_Loader() )->load( $tile, true );
		$this->assertSame( 2, $this->calls, 'Second refresh inside a minute calls nothing.' );
		$this->assertTrue( $again['rate_limited'] );
		$this->assertGreaterThan( 0, $again['retry_after'] );
		$this->assertLessThanOrEqual( Tile_Cache::RATE_WINDOW, $again['retry_after'] );
		$this->assertSame( 9, $again['payload']['value'], 'The cached numbers come back with the notice.' );

		// After the minute it works again.
		$mock_transients[ Tile_Cache::RATE_PREFIX . Tile_Cache::key( $tile ) ]['expiration'] = time() - 1;
		( new Tile_Loader() )->load( $tile, true );
		$this->assertSame( 3, $this->calls );
	}

	/**
	 * A failed refresh does not use up the minute, so Retry works straight away.
	 */
	public function test_failed_refresh_can_be_retried_at_once(): void {
		$tile                                 = $this->tile( 'q_ga4' );
		$GLOBALS['specflux_mac_test_response'] = 'not an object';

		$failed = ( new Tile_Loader() )->load( $tile, true );
		$this->assertSame( 'error', $failed['payload']['state'] );

		$GLOBALS['specflux_mac_test_response'] = array( 'count' => 4 );
		$retry                                = ( new Tile_Loader() )->load( $tile, true );
		$this->assertFalse( $retry['rate_limited'] );
		$this->assertSame( 4, $retry['payload']['value'] );
		$this->assertSame( 2, $this->calls );
	}

	/**
	 * A forced refresh bypasses the lower-level API caches, and releases the bypass afterwards.
	 */
	public function test_refresh_bypasses_lower_caches_only_while_running(): void {
		$manager = new Cache_Manager();
		$manager->set( 'probe', 'cached', 60 );
		$this->assertSame( 'cached', $manager->get( 'probe' ) );

		$seen = null;
		$GLOBALS['specflux_mac_test_abilities']['test/get-count']['callback'] = function () use ( &$seen ) {
			$seen = ( new Cache_Manager() )->get( 'probe' );
			return $this->envelope( array( 'count' => 1 ) );
		};
		( new Tile_Loader() )->load( $this->tile( 'q_ga4' ), true );

		$this->assertFalse( $seen, 'The ability saw no cached value during a refresh.' );
		$this->assertSame( 'cached', $manager->get( 'probe' ), 'Normal reads work again afterwards.' );
	}

	/**
	 * A queued run is answered, asked to be re-checked, and not stored.
	 */
	public function test_pending_is_not_cached(): void {
		global $mock_transients;
		$tile                                 = $this->tile( 'q_pending' );
		$GLOBALS['specflux_mac_test_response'] = array( 'pending' => true );

		$first = ( new Tile_Loader() )->load( $tile );
		$this->assertSame( 'no_data', $first['payload']['state'] );
		$this->assertSame( Tile_Loader::PENDING_RETRY, $first['retry_after'] );
		$this->assertNull( ( new Tile_Cache() )->get( Tile_Cache::key( $tile ) ) );
		$this->assertSame( array(), array_filter( array_keys( $mock_transients ), static function ( $k ) {
			return 0 === strpos( $k, Tile_Cache::PREFIX );
		} ) );

		$GLOBALS['specflux_mac_test_response'] = array( 'count' => 77 );
		$second                                = ( new Tile_Loader() )->load( $tile );
		$this->assertSame( 77, $second['payload']['value'], 'The next look runs again and gets the answer.' );
		$this->assertSame( 2, $this->calls );
	}

	/**
	 * A source that is not connected answers from peek without any ability call.
	 */
	public function test_peek_answers_not_connected_without_a_call(): void {
		$this->add_source(
			'q_off',
			'ga4',
			array(
				'available' => static function () {
					return false;
				},
			)
		);
		Tile_Source_Registry::reset();

		$peek = ( new Tile_Loader() )->peek( $this->tile( 'q_off' ) );
		$this->assertSame( 'not_connected', $peek['payload']['state'] );
		$this->assertSame( 0, $this->calls );
		$this->assertSame( 'missing', ( new Tile_Loader() )->peek( $this->tile( 'q_ga4' ) )['status'], 'A connected tile with nothing cached is missing.' );
	}

	/**
	 * With comparison off the delta is stripped from native sources.
	 */
	public function test_present_strips_comparison_when_off(): void {
		$payload = array( 'state' => 'ok', 'shape' => 'kpi', 'value' => 5, 'previous' => 4, 'delta' => 1, 'delta_pct' => 25.0 );

		$this->assertNull( Tile_Loader::present( $payload, false )['previous'] );
		$this->assertNull( Tile_Loader::present( $payload, false )['delta_pct'] );
		$this->assertSame( 4, Tile_Loader::present( $payload, true )['previous'] );
	}

	/**
	 * A tile range only counts as applied when the ability takes dates.
	 */
	public function test_range_applied(): void {
		$this->assertTrue( Tile_Loader::range_applied( $this->tile( 'q_ga4' ) ) );

		$GLOBALS['specflux_mac_test_abilities']['test/get-count']['input_schema'] = array( 'type' => 'object', 'properties' => array() );
		Tile_Source_Registry::reset();
		$this->assertFalse( Tile_Loader::range_applied( $this->tile( 'q_ga4' ) ), 'An ability without date arguments ignores the range.' );
	}

	/**
	 * Warm-up cost: one call, two with a rerun comparison, and the extra quota groups.
	 */
	public function test_warm_cost(): void {
		$this->assertSame( array( 'ga4' => 1 ), Dashboard_Warmer::cost( $this->tile( 'q_ga4' ) ) );
		$this->assertSame( array( 'ga4' => 1 ), Dashboard_Warmer::cost( $this->tile( 'q_ga4_rerun' ) ) );
		$this->assertSame( array( 'ga4' => 2 ), Dashboard_Warmer::cost( $this->tile( 'q_ga4_rerun', array( 'compare' => true ) ) ), 'A rerun comparison is two calls.' );
		$this->assertSame( array( 'ga4' => 1, 'gsc' => 1 ), Dashboard_Warmer::cost( $this->tile( 'content_performance' ) ) );
	}

	/**
	 * Save a dashboard with tiles, viewed at a given time.
	 *
	 * @param array $tiles     Tiles.
	 * @param int   $age       Seconds since viewed.
	 * @param int   $viewed_by User who viewed it.
	 * @param bool  $compare   Dashboard comparison flag.
	 * @return int Dashboard id.
	 */
	private function dashboard( array $tiles, int $age = 60, int $viewed_by = 1, bool $compare = false ): int {
		global $mock_post_meta;
		$store = new Dashboard_Store();
		$id    = $store->create( 'Warm ' . count( $GLOBALS['specflux_mac_test_posts'] ) );
		$list  = array();
		foreach ( $tiles as $i => $source ) {
			$list[] = array( 'id' => 'w' . $id . '_' . $i, 'source' => $source, 'shape' => 'kpi', 'args' => array( 'n' => $i ) );
		}
		$saved = $store->save_layout( $id, array( 'compare' => $compare, 'range' => array( 'preset' => '7d' ), 'tiles' => $list ) );
		$this->assertNotInstanceOf( \WP_Error::class, $saved, $saved instanceof \WP_Error ? $saved->get_error_message() : '' );
		$mock_post_meta[ $id ][ Dashboard_Store::META_VIEWED ]    = time() - $age;
		$mock_post_meta[ $id ][ Dashboard_Store::META_VIEWED_BY ] = $viewed_by;
		return $id;
	}

	/**
	 * The job is scheduled hourly once.
	 */
	public function test_warmer_schedules_hourly_once(): void {
		$warmer = new Dashboard_Warmer();
		$warmer->sync_schedule();
		$this->assertNotFalse( wp_next_scheduled( Dashboard_Warmer::HOOK ) );
		$this->assertSame( 'specflux_mac_warm_dashboards', Dashboard_Warmer::HOOK );
	}

	/**
	 * Only dashboards viewed in the last seven days are warmed.
	 */
	public function test_warmer_only_warms_recently_viewed_dashboards(): void {
		$recent = $this->dashboard( array( 'q_woocommerce' ), 3600 );
		$old    = $this->dashboard( array( 'q_gsc' ), 8 * DAY_IN_SECONDS );
		$never  = $this->dashboard( array( 'q_ga4' ), 60 );
		global $mock_post_meta;
		unset( $mock_post_meta[ $never ][ Dashboard_Store::META_VIEWED ] );

		$summary = ( new Dashboard_Warmer() )->run();

		$this->assertSame( 1, $summary['warmed'] );
		$this->assertSame( 1, $this->calls, 'Only the recent dashboard made a call.' );
		$this->assertNotNull( ( new Tile_Cache() )->get( Tile_Cache::key( ( new Tile_Loader() )->definition( ( new Dashboard_Store() )->get( $recent )['layout'], ( new Dashboard_Store() )->get( $recent )['layout']['tiles'][0] ) ) ) );
		$this->assertNotSame( $old, $never );
	}

	/**
	 * A fresh tile is not run again, and Clarity and PageSpeed are never warmed.
	 */
	public function test_warmer_skips_fresh_clarity_and_pagespeed(): void {
		$this->dashboard( array( 'q_woocommerce', 'q_clarity', 'q_pagespeed' ) );

		$first = ( new Dashboard_Warmer() )->run();
		$this->assertSame( 1, $first['warmed'] );
		$this->assertSame( 2, $first['skipped_group'] );

		$second = ( new Dashboard_Warmer() )->run();
		$this->assertSame( 0, $second['warmed'] );
		$this->assertSame( 1, $second['fresh'], 'Already fresh, not run again.' );
		$this->assertSame( 1, $this->calls );
	}

	/**
	 * An add-on can add paid groups to the skip list: the job leaves them alone, but opening the dashboard still loads them.
	 */
	public function test_warmer_skip_list_is_filterable_and_skipped_tiles_still_load_on_view(): void {
		$this->assertSame( array( 'clarity', 'pagespeed' ), Dashboard_Warmer::skip_groups() );

		$GLOBALS['specflux_mac_test_filters']['specflux_mac_warm_skip_groups'] = static function ( $groups ) {
			$groups[] = 'woocommerce';
			return $groups;
		};
		$this->assertSame( array( 'clarity', 'pagespeed', 'woocommerce' ), Dashboard_Warmer::skip_groups() );

		$this->dashboard( array( 'q_woocommerce', 'q_gsc' ) );
		$summary = ( new Dashboard_Warmer() )->run();

		$this->assertSame( 1, $summary['warmed'], 'Only the Search Console tile was warmed.' );
		$this->assertSame( 1, $summary['skipped_group'] );
		$this->assertSame( 1, $this->calls, 'The skipped group made no call.' );

		// Opening the dashboard loads the tile through the loader, which has no skip list.
		$loader = new Tile_Loader();
		$layout = array( 'range' => array( 'preset' => '7d' ), 'tiles' => array() );
		$tile   = array( 'id' => 'v1', 'source' => 'q_woocommerce', 'shape' => 'kpi', 'args' => array( 'n' => 0 ) );
		$loader->load( $loader->definition( $layout, $tile ), false );
		$this->assertSame( 2, $this->calls, 'Viewing runs the skipped tile.' );
	}

	/**
	 * A filter that returns something other than a list falls back to the built-in groups.
	 */
	public function test_warmer_skip_list_ignores_a_bad_filter_value(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_warm_skip_groups'] = static function () {
			return 'ahrefs';
		};
		$this->assertSame( array( 'clarity', 'pagespeed' ), Dashboard_Warmer::skip_groups() );
	}

	/**
	 * Warm-up stays inside the Google Analytics call budget, counting a rerun comparison twice.
	 */
	public function test_warmer_stays_inside_the_ga4_budget(): void {
		$sources = array_fill( 0, 40, 'q_ga4_rerun' );
		$this->dashboard( $sources, 60, 1, true );

		$summary = ( new Dashboard_Warmer() )->run();

		$this->assertSame( 30, $summary['warmed'], '60 calls at two per comparison tile.' );
		$this->assertSame( 10, $summary['skipped_budget'] );
		$this->assertSame( Dashboard_Warmer::GA4_CALLS_PER_RUN, $this->calls );
	}

	/**
	 * A quota error stops that group for the rest of the run.
	 */
	public function test_warmer_stops_a_group_on_a_quota_error(): void {
		$GLOBALS['specflux_mac_test_abilities']['test/get-count']['callback'] = function () {
			++$this->calls;
			return new \WP_Error( 'quota', 'Resource has been exhausted (e.g. check quota).' );
		};
		$this->dashboard( array( 'q_ga4', 'q_ga4', 'q_ga4', 'q_woocommerce' ) );

		$summary = ( new Dashboard_Warmer() )->run();

		$this->assertSame( 'ga4_quota', $summary['stopped'] );
		$this->assertSame( 2, $this->calls, 'One Google Analytics call, then it stops; the store tile still runs.' );
		$this->assertSame( 2, $summary['skipped_budget'] );
	}

	/**
	 * The job runs as the person who opened the dashboard and refuses users who lost access.
	 */
	public function test_warmer_runs_as_the_viewer(): void {
		$seen_user                                                            = null;
		$GLOBALS['specflux_mac_test_abilities']['test/get-count']['callback'] = function () use ( &$seen_user ) {
			$seen_user = get_current_user_id();
			return $this->envelope( array( 'count' => 1 ) );
		};
		$this->dashboard( array( 'q_woocommerce' ), 60, 42 );
		$GLOBALS['specflux_mac_test_user_id'] = 0;

		( new Dashboard_Warmer() )->run();
		$this->assertSame( 42, $seen_user );
		$this->assertSame( 0, get_current_user_id(), 'The previous user is restored.' );

		global $mock_user_can;
		$mock_user_can = false;
		$this->calls   = 0;
		$summary       = ( new Dashboard_Warmer() )->run();
		$this->assertSame( 1, $summary['skipped_user'] );
		$this->assertSame( 0, $this->calls );
	}
}
