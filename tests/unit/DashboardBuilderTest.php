<?php
/**
 * Tests for the dashboard builder: storage, layout validation, range
 * resolution and the AJAX handlers (capability, nonce, error paths).
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Ajax;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Layout;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Range;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use Specflux_Marketing_Analytics\Dashboard\Tile_Normalizers;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;
use WP_Error;

/**
 * Dashboard builder test class.
 */
class DashboardBuilderTest extends TestCase {

	/**
	 * Store under test.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Reset globals and register one readonly and one writing fake ability.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_post_meta, $mock_json_responses, $mock_user_can, $mock_nonce_valid, $mock_options, $mock_transients;
		$mock_post_meta      = array();
		$mock_json_responses = array();
		$mock_user_can       = true;
		$mock_nonce_valid    = true;
		$mock_options        = array();
		$mock_transients     = array();
		$_POST               = array();

		$GLOBALS['specflux_mac_test_posts']         = array();
		$GLOBALS['specflux_mac_test_user_id']       = 1;
		$GLOBALS['specflux_mac_test_ability_calls'] = array();
		$GLOBALS['specflux_mac_test_abilities']     = array(
			'test/get-count' => array(
				'callback'     => static function () {
					return array( 'content' => array( array( 'type' => 'text', 'text' => '{"count":7}' ) ) );
				},
				'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
				'input_schema' => null,
			),
			'test/delete-all' => array(
				'callback'     => static function () {
					return array( 'content' => array( array( 'type' => 'text', 'text' => '{}' ) ) );
				},
				'meta'         => array( 'annotations' => array( 'readonly' => false ) ),
				'input_schema' => null,
			),
		);
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function ( $core ) {
			return array_merge(
				$core,
				array(
					array(
						'id'        => 'test_count',
						'label'     => 'Count',
						'group'     => 'test_group',
						'ability'   => 'test/get-count',
						'shapes'    => array( 'kpi' ),
						'normalize' => Tile_Normalizers::make( array( 'kpi' => static function ( $data ) {
							return array( 'value' => $data['count'] ?? null );
						} ) ),
						'available' => static function () {
							return true;
						},
					),
				)
			);
		};
		Tile_Source_Registry::reset();

		$this->store = new Dashboard_Store();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		global $mock_user_can, $mock_nonce_valid;
		$mock_user_can    = true;
		$mock_nonce_valid = true;
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_dashboard_templates'] );
		$GLOBALS['specflux_mac_test_abilities']   = array();
		$GLOBALS['specflux_mac_test_user_id']     = 1;
		$GLOBALS['specflux_mac_test_posts']       = array();
		$_POST                                    = array();
		Tile_Source_Registry::reset();
		parent::tearDown();
	}

	/**
	 * A one-tile layout.
	 *
	 * @param array $tile Tile overrides.
	 * @return array
	 */
	private function layout( array $tile = array() ): array {
		return array(
			'range'   => array( 'preset' => '7d' ),
			'compare' => false,
			'tiles'   => array( array_merge( array( 'id' => 't1', 'source' => 'test_count', 'shape' => 'kpi' ), $tile ) ),
		);
	}

	/**
	 * The last JSON response sent.
	 *
	 * @return array
	 */
	private function last_response(): array {
		global $mock_json_responses;
		return end( $mock_json_responses );
	}

	/**
	 * The post type is private and out of the REST API and menus.
	 */
	public function test_post_type_is_private_and_within_the_slug_limit(): void {
		$this->store->register_post_type();
		$args = $GLOBALS['specflux_mac_test_post_types'][ Dashboard_Store::POST_TYPE ];

		$this->assertLessThanOrEqual( 20, strlen( Dashboard_Store::POST_TYPE ), 'WordPress limits post type slugs to 20 characters.' );
		$this->assertFalse( $args['public'] );
		$this->assertFalse( $args['show_in_rest'] );
		$this->assertFalse( $args['show_ui'] );
	}

	/**
	 * Create, read back, rename, duplicate.
	 */
	public function test_create_rename_duplicate(): void {
		$id = $this->store->create( '  Weekly <b>view</b> ' );
		$this->assertIsInt( $id );

		$dashboard = $this->store->get( $id );
		$this->assertSame( 'Weekly view', $dashboard['title'], 'Title is sanitized.' );
		$this->assertSame( array(), $dashboard['layout']['tiles'] );
		$this->assertTrue( $dashboard['layout']['compare'], 'Comparison defaults on.' );

		$this->assertTrue( $this->store->rename( $id, 'Renamed' ) );
		$this->assertSame( 'Renamed', $this->store->get( $id )['title'] );

		$saved = $this->store->save_layout( $id, $this->layout() );
		$this->assertNotWPError( $saved );

		$copy = $this->store->duplicate( $id );
		$this->assertNotSame( $id, $copy );
		$this->assertSame( 'Renamed (copy)', $this->store->get( $copy )['title'] );
		$this->assertSame( 't1', $this->store->get( $copy )['layout']['tiles'][0]['id'] );
		$this->assertCount( 2, $this->store->all() );
	}

	/**
	 * Empty names, unknown dashboards and other posts are refused.
	 */
	public function test_error_paths(): void {
		$this->assertSame( 'invalid_title', $this->store->create( '   ' )->get_error_code() );
		$this->assertSame( 'not_found', $this->store->rename( 999, 'x' )->get_error_code() );
		$this->assertSame( 'not_found', $this->store->delete( 999 )->get_error_code() );
		$this->assertSame( 'not_found', $this->store->save_layout( 999, $this->layout() )->get_error_code() );
		$this->assertNull( $this->store->get( 0 ) );

		$GLOBALS['specflux_mac_test_posts'][5] = (object) array( 'ID' => 5, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Home' );
		$this->assertNull( $this->store->get( 5 ), 'A post of another type is not a dashboard.' );
		$this->assertSame( 'not_found', $this->store->delete( 5 )->get_error_code(), 'Another post type cannot be deleted through the store.' );
		$this->assertArrayHasKey( 5, $GLOBALS['specflux_mac_test_posts'] );
	}

	/**
	 * Deleting removes the post and its meta, and there is no cap on how many exist.
	 */
	public function test_delete_removes_meta_and_there_is_no_cap(): void {
		global $mock_post_meta;

		for ( $i = 0; $i < 60; $i++ ) {
			$last = $this->store->create( 'Dashboard ' . $i );
			$this->assertIsInt( $last );
		}
		$this->assertCount( 60, $this->store->all(), 'No limit on dashboards (WordPress.org guideline 5).' );

		$this->store->touch_viewed( $last );
		$this->assertArrayHasKey( Dashboard_Store::META_LAYOUT, $mock_post_meta[ $last ] );
		$this->assertArrayHasKey( Dashboard_Store::META_VIEWED, $mock_post_meta[ $last ] );

		$this->assertTrue( $this->store->delete( $last ) );
		$this->assertArrayNotHasKey( $last, $mock_post_meta, 'Meta is deleted with the dashboard.' );
		$this->assertNull( $this->store->get( $last ) );
		$this->assertCount( 59, $this->store->all() );
	}

	/**
	 * A layout with many tiles is stored without trimming.
	 */
	public function test_no_cap_on_tiles(): void {
		$tiles = array();
		for ( $i = 0; $i < 80; $i++ ) {
			$tiles[] = array( 'id' => 't' . $i, 'source' => 'test_count', 'shape' => 'kpi' );
		}
		$id = $this->store->create( 'Big' );
		$this->store->save_layout( $id, array( 'tiles' => $tiles ) );

		$this->assertCount( 80, $this->store->get( $id )['layout']['tiles'] );
	}

	/**
	 * Layout JSON that does not decode is refused.
	 */
	public function test_invalid_layout_json(): void {
		foreach ( array( '', 'not json', '"a string"', '[1,2' ) as $json ) {
			$result = Dashboard_Layout::decode( $json );
			$this->assertInstanceOf( WP_Error::class, $result, var_export( $json, true ) );
			$this->assertSame( 'invalid_layout_json', $result->get_error_code() );
		}

		$this->assertIsArray( Dashboard_Layout::decode( '{"tiles":[]}' ) );
	}

	/**
	 * Server-side validation: unknown source, bad shape, non-readonly ability, tiles that are not arrays.
	 */
	public function test_layout_validation_errors(): void {
		$id = $this->store->create( 'D' );

		$unknown = $this->store->save_layout( $id, $this->layout( array( 'source' => 'nope' ) ) );
		$this->assertInstanceOf( WP_Error::class, $unknown );
		$this->assertSame( 'tile_unknown_source', $unknown->get_error_code() );
		$this->assertSame( 't1', $unknown->get_error_data()['tile_id'] );

		$shape = $this->store->save_layout( $id, $this->layout( array( 'shape' => 'pie' ) ) );
		$this->assertInstanceOf( WP_Error::class, $shape );

		$writes = $this->store->save_layout( $id, $this->layout( array( 'source' => 'generic', 'ability' => 'test/delete-all' ) ) );
		$this->assertInstanceOf( WP_Error::class, $writes, 'A non-readonly ability cannot be a tile.' );
		$this->assertSame( 'tile_not_readonly', $writes->get_error_code() );

		$this->assertInstanceOf( WP_Error::class, $this->store->save_layout( $id, 'junk' ) );
		$this->assertInstanceOf( WP_Error::class, $this->store->save_layout( $id, array( 'tiles' => 'junk' ) ) );
		$this->assertInstanceOf( WP_Error::class, $this->store->save_layout( $id, array( 'tiles' => array( 'junk' ) ) ) );

		$duplicate = $this->store->save_layout( $id, array( 'tiles' => array( $this->layout()['tiles'][0], $this->layout()['tiles'][0] ) ) );
		$this->assertNotWPError( $duplicate );
		$this->assertNotSame( $duplicate['tiles'][0]['id'], $duplicate['tiles'][1]['id'], 'A repeated tile id is replaced so ids stay unique.' );
		$this->store->save_layout( $id, array( 'tiles' => array() ) );

		$this->assertSame( array(), $this->store->get( $id )['layout']['tiles'], 'Nothing was stored by any failed save.' );
	}

	/**
	 * Tiles are sanitized: size, title, range override and order.
	 */
	public function test_layout_is_sanitized(): void {
		$id    = $this->store->create( 'D' );
		$saved = $this->store->save_layout(
			$id,
			array(
				'range'   => array( 'preset' => 'bogus' ),
				'compare' => 'yes',
				'tiles'   => array(
					array( 'id' => 'A B!', 'source' => 'test_count', 'shape' => 'kpi', 'size' => 'XL', 'title' => '<i>Hi</i>', 'range' => array( 'preset' => '90d' ) ),
					array( 'id' => 'b', 'source' => 'test_count', 'shape' => 'kpi', 'size' => 'L' ),
				),
			)
		);

		$this->assertNotWPError( $saved );
		$this->assertSame( '30d', $saved['range']['preset'], 'An unknown preset falls back to the default.' );
		$this->assertSame( 'Hi', $saved['tiles'][0]['title'] );
		$this->assertContains( $saved['tiles'][0]['size'], Dashboard_Layout::SIZES );
		$this->assertSame( 'L', $saved['tiles'][1]['size'] );
		$this->assertSame( array( 0, 1 ), array_column( $saved['tiles'], 'order' ) );
		$this->assertSame( '90d', $saved['tiles'][0]['range']['preset'] );
	}

	/**
	 * A stored tile whose ability has gone away can still be saved when it is unchanged.
	 */
	public function test_unchanged_tile_skips_validation(): void {
		$id = $this->store->create( 'D' );
		$this->store->save_layout( $id, $this->layout() );

		unset( $GLOBALS['specflux_mac_test_abilities']['test/get-count'] );
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] );
		Tile_Source_Registry::reset();

		$layout          = $this->layout( array( 'size' => 'L' ) );
		$layout['range'] = array( 'preset' => '90d' );
		$this->assertNotWPError( $this->store->save_layout( $id, $layout ), 'Resizing a tile whose plugin was deactivated still saves.' );

		$layout['tiles'][] = array( 'id' => 't2', 'source' => 'test_count', 'shape' => 'kpi' );
		$this->assertInstanceOf( WP_Error::class, $this->store->save_layout( $id, $layout ), 'A new tile on the missing source is validated.' );
	}

	/**
	 * Stored layout meta survives a round trip through slashing, with quotes in a title.
	 */
	public function test_layout_meta_round_trip_keeps_quotes(): void {
		$id = $this->store->create( 'Q' );
		$this->store->save_layout( $id, $this->layout( array( 'title' => 'The "best" \\ one' ) ) );

		$this->assertSame( 'The "best" \\ one', $this->store->get( $id )['layout']['tiles'][0]['title'] );
	}

	/**
	 * Damaged layout meta reads as an empty dashboard rather than fatal.
	 */
	public function test_damaged_meta_reads_as_empty(): void {
		global $mock_post_meta;
		$id = $this->store->create( 'D' );
		$mock_post_meta[ $id ][ Dashboard_Store::META_LAYOUT ] = '{broken';

		$this->assertSame( array(), $this->store->get( $id )['layout']['tiles'] );
	}

	/**
	 * Viewing is recorded (throttled) and only recent dashboards are returned.
	 */
	public function test_recently_viewed(): void {
		global $mock_post_meta;
		$a = $this->store->create( 'A' );
		$b = $this->store->create( 'B' );
		$c = $this->store->create( 'C' );

		$GLOBALS['specflux_mac_test_user_id'] = 7;
		$this->store->touch_viewed( $a );
		$first = $mock_post_meta[ $a ][ Dashboard_Store::META_VIEWED ];
		$this->assertSame( 7, $mock_post_meta[ $a ][ Dashboard_Store::META_VIEWED_BY ] );

		$earlier = time() - 5;
		$mock_post_meta[ $a ][ Dashboard_Store::META_VIEWED ] = $earlier;
		$this->store->touch_viewed( $a );
		$this->assertSame( $earlier, $mock_post_meta[ $a ][ Dashboard_Store::META_VIEWED ], 'A second view by the same user within ten minutes is not rewritten.' );
		$this->assertGreaterThan( 0, $first );

		$this->store->touch_viewed( $b );
		$mock_post_meta[ $b ][ Dashboard_Store::META_VIEWED ] = time() - 8 * DAY_IN_SECONDS;

		$ids = array_column( $this->store->recently_viewed( WEEK_IN_SECONDS ), 'id' );
		$this->assertSame( array( $a ), $ids, 'Not viewed (C) and viewed eight days ago (B) are left out.' );
		$this->assertNotContains( $c, $ids );

		$this->store->touch_viewed( 12345 );
		$this->assertArrayNotHasKey( 12345, $mock_post_meta, 'Viewing an unknown dashboard writes nothing.' );
	}

	/**
	 * Range presets resolve against a fixed date.
	 */
	public function test_range_resolution(): void {
		$now = new \DateTimeImmutable( '2026-12-12 15:30:00', new \DateTimeZone( 'UTC' ) );

		$r = Dashboard_Range::resolve( array( 'preset' => '7d' ), $now );
		$this->assertSame( array( '2026-12-06', '2026-12-12' ), array( $r['start'], $r['end'] ) );

		$r = Dashboard_Range::resolve( array( 'preset' => 'mtd' ), $now );
		$this->assertSame( array( '2026-12-01', '2026-12-12' ), array( $r['start'], $r['end'] ) );

		$r = Dashboard_Range::resolve( array( 'preset' => 'last_month' ), $now );
		$this->assertSame( array( '2026-11-01', '2026-11-30' ), array( $r['start'], $r['end'] ) );

		$r = Dashboard_Range::resolve( array( 'preset' => 'custom', 'start' => '2026-01-05', 'end' => '2026-01-09' ), $now );
		$this->assertSame( array( '2026-01-05', '2026-01-09' ), array( $r['start'], $r['end'] ) );

		$this->assertSame( Dashboard_Range::resolve( Dashboard_Range::default_spec(), $now ), Dashboard_Range::resolve( 'junk', $now ), 'Junk resolves to the default.' );
		$this->assertNull( Dashboard_Range::sanitize( array( 'preset' => 'custom', 'start' => '2026-02-31', 'end' => '2026-03-01' ) ), 'An impossible date is refused.' );
		$this->assertNull( Dashboard_Range::sanitize( array( 'preset' => 'custom', 'start' => '2026-03-05', 'end' => '2026-03-01' ) ), 'An end before the start is refused.' );
	}

	/**
	 * Run a handler and return what it sent.
	 *
	 * @param string $handler Handler method.
	 * @param array  $post    POST data.
	 * @return array
	 */
	private function ajax( string $handler, array $post ): array {
		global $mock_json_responses;
		$mock_json_responses = array();
		$_POST               = $post + array( 'nonce' => 'n' );
		( new Dashboard_Ajax( $this->store ) )->$handler();
		$this->assertCount( 1, $mock_json_responses, 'Exactly one response is sent.' );
		return $this->last_response();
	}

	/**
	 * Every handler refuses a request with no nonce, and does nothing.
	 */
	public function test_ajax_requires_a_nonce(): void {
		$id = $this->store->create( 'D' );

		foreach ( array( 'handle_create', 'handle_rename', 'handle_duplicate', 'handle_delete', 'handle_save', 'handle_tile' ) as $handler ) {
			global $mock_json_responses;
			$mock_json_responses = array();
			$_POST               = array( 'id' => $id, 'title' => 'X', 'layout' => '{"tiles":[]}', 'tile' => 't1' );
			( new Dashboard_Ajax( $this->store ) )->$handler();

			$this->assertFalse( $this->last_response()['success'], $handler );
			$this->assertSame( 403, $this->last_response()['status'], $handler );
		}

		$this->assertCount( 1, $this->store->all(), 'No handler changed anything.' );
		$this->assertSame( 'D', $this->store->get( $id )['title'] );
	}

	/**
	 * A bad nonce is refused too.
	 */
	public function test_ajax_rejects_an_invalid_nonce(): void {
		global $mock_nonce_valid;
		$mock_nonce_valid = false;

		$response = $this->ajax( 'handle_create', array( 'title' => 'X' ) );
		$this->assertFalse( $response['success'] );
		$this->assertSame( 403, $response['status'] );
		$this->assertSame( array(), $this->store->all() );
	}

	/**
	 * Without the plugin capability every handler is refused.
	 */
	public function test_ajax_requires_the_capability(): void {
		global $mock_user_can;
		$id            = $this->store->create( 'D' );
		$mock_user_can = false;

		foreach ( array( 'handle_create', 'handle_rename', 'handle_duplicate', 'handle_delete', 'handle_save', 'handle_tile' ) as $handler ) {
			$response = $this->ajax( $handler, array( 'id' => $id, 'title' => 'X', 'layout' => '{"tiles":[]}', 'tile' => 't1' ) );
			$this->assertFalse( $response['success'], $handler );
			$this->assertSame( 403, $response['status'], $handler );
		}

		$this->assertCount( 1, $this->store->all() );
		$this->assertSame( 'D', $this->store->get( $id )['title'] );
	}

	/**
	 * Create, rename, duplicate, delete over AJAX.
	 */
	public function test_ajax_happy_path_and_missing_dashboards(): void {
		$created = $this->ajax( 'handle_create', array( 'title' => 'Sales' ) );
		$this->assertTrue( $created['success'] );
		$id = $created['data']['id'];

		$this->assertTrue( $this->ajax( 'handle_rename', array( 'id' => $id, 'title' => 'Sales 2' ) )['success'] );
		$this->assertSame( 'Sales 2', $this->store->get( $id )['title'] );

		$this->assertTrue( $this->ajax( 'handle_duplicate', array( 'id' => $id ) )['success'] );
		$this->assertCount( 2, $this->store->all() );

		$this->assertTrue( $this->ajax( 'handle_delete', array( 'id' => $id ) )['success'] );
		$this->assertFalse( $this->ajax( 'handle_delete', array( 'id' => $id ) )['success'], 'Deleting twice reports not found.' );
		$this->assertFalse( $this->ajax( 'handle_rename', array( 'id' => 999, 'title' => 'x' ) )['success'] );
		$this->assertFalse( $this->ajax( 'handle_create', array( 'title' => '' ) )['success'] );
	}

	/**
	 * Deleting the open dashboard hands back the next one in the switcher (else the previous one), or 0 when none is left.
	 */
	public function test_ajax_delete_returns_the_dashboard_to_open_next(): void {
		$a = $this->store->create( 'Alpha' );
		$b = $this->store->create( 'Bravo' );
		$c = $this->store->create( 'Charlie' );

		$this->assertSame( $c, $this->store->neighbour_of( $b ) );
		$this->assertSame( $b, $this->store->neighbour_of( $c ), 'The last one falls back to the one before it.' );
		$this->assertSame( 0, $this->store->neighbour_of( 999 ), 'An unknown dashboard has no neighbour.' );

		$response = $this->ajax( 'handle_delete', array( 'id' => $b ) );
		$this->assertTrue( $response['success'] );
		$this->assertSame( $c, $response['data']['next'] );
		$this->assertNull( $this->store->get( $b ) );

		$response = $this->ajax( 'handle_delete', array( 'id' => $c ) );
		$this->assertSame( $a, $response['data']['next'] );

		$response = $this->ajax( 'handle_delete', array( 'id' => $a ) );
		$this->assertTrue( $response['success'] );
		$this->assertSame( 0, $response['data']['next'], 'Nothing left: the page shows its empty state.' );
		$this->assertSame( array(), $this->store->all() );

		$response = $this->ajax( 'handle_delete', array( 'id' => $a ) );
		$this->assertFalse( $response['success'] );
		$this->assertArrayNotHasKey( 'next', $response['data'] );
	}

	/**
	 * A template for the create tests, over the fake source this class registers.
	 */
	private function register_test_template(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_dashboard_templates'] = static function () {
			return array(
				array(
					'id'          => 'counting',
					'title'       => 'Counting',
					'description' => 'Counts.',
					'tiles'       => array(
						array(
							'pick' => array( array( 'test_count', 'kpi' ) ),
							'size' => 'M',
							'core' => true,
						),
					),
				),
			);
		};
	}

	/**
	 * New dashboard from a template: the layout comes from the template, the name defaults to the template's, and a name typed by the person wins.
	 */
	public function test_ajax_create_from_a_template(): void {
		$this->register_test_template();

		$response = $this->ajax( 'handle_create', array( 'template' => 'counting' ) );
		$this->assertTrue( $response['success'] );
		$made = $this->store->get( $response['data']['id'] );
		$this->assertSame( 'Counting', $made['title'] );
		$this->assertSame( 'test_count', $made['layout']['tiles'][0]['source'] );

		$response = $this->ajax( 'handle_create', array( 'template' => 'counting', 'title' => 'My numbers' ) );
		$this->assertSame( 'My numbers', $this->store->get( $response['data']['id'] )['title'] );

		$blank = $this->ajax( 'handle_create', array( 'template' => '', 'title' => 'Blank one' ) );
		$this->assertTrue( $blank['success'] );
		$this->assertSame( array(), $this->store->get( $blank['data']['id'] )['layout']['tiles'] );
		$this->assertCount( 3, $this->store->all() );
	}

	/**
	 * An unknown template is refused and nothing is made; a blank dashboard still needs a name.
	 */
	public function test_ajax_create_refuses_an_unknown_template(): void {
		$this->register_test_template();

		$response = $this->ajax( 'handle_create', array( 'template' => 'does_not_exist', 'title' => 'X' ) );
		$this->assertFalse( $response['success'] );
		$this->assertSame( 'unknown_template', $response['data']['code'] );
		$this->assertSame( array(), $this->store->all() );

		$this->assertFalse( $this->ajax( 'handle_create', array( 'template' => '', 'title' => '' ) )['success'] );
	}

	/**
	 * Creating from a template needs the nonce and the capability, like every other action.
	 */
	public function test_ajax_create_from_a_template_needs_nonce_and_capability(): void {
		global $mock_user_can, $mock_nonce_valid, $mock_json_responses;
		$this->register_test_template();

		$mock_json_responses = array();
		$_POST               = array( 'template' => 'counting', 'title' => 'X' );
		( new Dashboard_Ajax( $this->store ) )->handle_create();
		$this->assertSame( 403, $this->last_response()['status'], 'No nonce.' );

		$mock_nonce_valid = false;
		$this->assertSame( 403, $this->ajax( 'handle_create', array( 'template' => 'counting' ) )['status'], 'Bad nonce.' );
		$mock_nonce_valid = true;

		$mock_user_can = false;
		$this->assertSame( 403, $this->ajax( 'handle_create', array( 'template' => 'counting' ) )['status'], 'No capability.' );
		$mock_user_can = true;

		$this->assertSame( array(), $this->store->all(), 'Nothing was created by any refused request.' );
	}

	/**
	 * Saving over AJAX: invalid JSON and an unknown source come back as errors; a valid layout is stored.
	 */
	public function test_ajax_save(): void {
		$id = $this->store->create( 'D' );

		$bad = $this->ajax( 'handle_save', array( 'id' => $id, 'layout' => '{nope' ) );
		$this->assertFalse( $bad['success'] );
		$this->assertSame( 'invalid_layout_json', $bad['data']['code'] );

		$unknown = $this->ajax( 'handle_save', array( 'id' => $id, 'layout' => wp_json_encode( $this->layout( array( 'source' => 'nope' ) ) ) ) );
		$this->assertFalse( $unknown['success'] );
		$this->assertSame( 'tile_unknown_source', $unknown['data']['code'] );

		$ok = $this->ajax( 'handle_save', array( 'id' => $id, 'layout' => wp_slash( wp_json_encode( $this->layout() ) ) ) );
		$this->assertTrue( $ok['success'] );
		$this->assertSame( 't1', $ok['data']['layout']['tiles'][0]['id'] );
		$this->assertArrayHasKey( 't1', $ok['data']['state'] );
	}

	/**
	 * The tile endpoint runs the stored definition; the browser cannot name a source.
	 */
	public function test_ajax_tile_uses_the_stored_definition(): void {
		$id = $this->store->create( 'D' );
		$this->store->save_layout( $id, $this->layout() );

		$ok = $this->ajax( 'handle_tile', array( 'id' => $id, 'tile' => 't1', 'source' => 'generic', 'ability' => 'test/delete-all' ) );
		$this->assertTrue( $ok['success'] );
		$this->assertSame( 7, $ok['data']['payload']['value'] );
		$this->assertSame( 't1', $ok['data']['tile'] );
		$this->assertSame( 'test/get-count', $GLOBALS['specflux_mac_test_ability_calls'][0][0], 'Extra POST fields are ignored.' );

		$this->assertFalse( $this->ajax( 'handle_tile', array( 'id' => $id, 'tile' => 'zzz' ) )['success'] );
		$this->assertSame( 404, $this->last_response()['status'] );
		$this->assertFalse( $this->ajax( 'handle_tile', array( 'id' => 999, 'tile' => 't1' ) )['success'] );
	}

	/**
	 * A title that kses stored as "&amp;" (saved by a user without unfiltered_html) reads back as plain text.
	 */
	public function test_titles_saved_through_kses_read_back_decoded(): void {
		$GLOBALS['specflux_mac_test_posts'][500] = (object) array(
			'ID'          => 500,
			'post_type'   => Dashboard_Store::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => 'Content &amp; SEO',
		);

		$all = $this->store->all();
		$this->assertSame( 'Content & SEO', $all[0]['title'] );
		$this->assertSame( 'Content & SEO', $this->store->get( 500 )['title'] );
		// Printing still escapes exactly once.
		$this->assertSame( 'Content &amp; SEO', esc_html( $all[0]['title'] ) );
	}

	/**
	 * Assert a value is not a WP_Error.
	 *
	 * @param mixed $value Value.
	 */
	private function assertNotWPError( $value ): void {
		$this->assertNotInstanceOf( WP_Error::class, $value, $value instanceof WP_Error ? $value->get_error_message() : '' );
	}
}
