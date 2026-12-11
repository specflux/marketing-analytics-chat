<?php
/**
 * Tests for D5: pinning chat answers to dashboards, the AI's dashboard proposals
 * and "Ask about this tile".
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Abilities\Abilities_Registrar;
use Specflux_Marketing_Analytics\Abilities\Dashboard_Abilities;
use Specflux_Marketing_Analytics\Chat\Pending_Actions;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Chat_Ajax;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Proposer;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use Specflux_Marketing_Analytics\Dashboard\Tile_Normalizers;
use Specflux_Marketing_Analytics\Dashboard\Tile_Pinner;
use Specflux_Marketing_Analytics\Dashboard\Tile_Prompt;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;
use WP_Error;

/**
 * Pin, propose and ask tests.
 */
class DashboardChatLinksTest extends TestCase {

	/**
	 * Store.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Reset globals and fake a few abilities.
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

		$envelope = static function ( $data ) {
			return static function () use ( $data ) {
				return array( 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( $data ) ) ) );
			};
		};

		$ga4_schema = array(
			'type'       => 'object',
			'properties' => array(
				'metrics'    => array( 'type' => 'array' ),
				'dimensions' => array( 'type' => 'array' ),
				'start_date' => array( 'type' => 'string' ),
				'end_date'   => array( 'type' => 'string' ),
				'date_range' => array( 'type' => 'string' ),
				'limit'      => array( 'type' => 'integer' ),
			),
		);

		$GLOBALS['specflux_mac_test_abilities'] = array(
			'marketing-analytics/get-ga4-metrics' => array(
				'callback'     => $envelope( array( 'rows' => array( array( 'sessionDefaultChannelGroup' => 'Organic Search', 'sessions' => '120' ) ) ) ),
				'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
				'input_schema' => $ga4_schema,
			),
			'test/ranked'                         => array(
				'callback'     => $envelope( array( 'rows' => array( array( 'page' => '/a', 'views' => 10 ), array( 'page' => '/b', 'views' => 4 ) ) ) ),
				'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
				'input_schema' => array( 'type' => 'object', 'properties' => array( 'period' => array( 'type' => 'string' ), 'start_date' => array( 'type' => 'string' ), 'end_date' => array( 'type' => 'string' ) ) ),
			),
			'test/own-period'                     => array(
				'callback'     => $envelope( array( 'total' => 42 ) ),
				'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
				'input_schema' => array( 'type' => 'object', 'properties' => array( 'period' => array( 'type' => 'string' ) ) ),
			),
			'test/prose'                          => array(
				'callback'     => $envelope( 'A written report with no figures.' ),
				'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
				'input_schema' => null,
			),
			'test/delete-all'                     => array(
				'callback'     => $envelope( array() ),
				'meta'         => array( 'annotations' => array( 'readonly' => false ) ),
				'input_schema' => null,
			),
		);

		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_dashboard_templates'] );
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
		$GLOBALS['specflux_mac_test_abilities'] = array();
		$GLOBALS['specflux_mac_test_user_id']   = 1;
		$GLOBALS['specflux_mac_test_posts']     = array();
		$_POST                                  = array();
		Tile_Source_Registry::reset();
		Abilities_Registrar::reset();
		parent::tearDown();
	}

	/**
	 * Register two available store sources and an unavailable one.
	 */
	private function with_store_sources(): void {
		$GLOBALS['specflux_mac_test_abilities']['test/revenue'] = array(
			'callback'     => static function () {
				return array( 'content' => array( array( 'type' => 'text', 'text' => '{"revenue":1500,"previous":1000}' ) ) );
			},
			'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
			'input_schema' => null,
		);

		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function ( $core ) {
			$kpi = Tile_Normalizers::make(
				array(
					'kpi' => static function ( $data ) {
						return array( 'value' => $data['revenue'] ?? null, 'previous' => $data['previous'] ?? null );
					},
				)
			);

			$base = array(
				'group'     => 'woocommerce',
				'ability'   => 'test/revenue',
				'shapes'    => array( 'kpi' ),
				'normalize' => $kpi,
				'available' => static function () {
					return true;
				},
			);

			return array_merge(
				// Nothing from the real sources is available in a test site.
				array_filter(
					$core,
					static function ( $entry ) {
						return empty( $entry['id'] ) || 0 !== strpos( $entry['id'], 'woo_' );
					}
				),
				array(
					array_merge( $base, array( 'id' => 'woo_revenue', 'label' => 'Revenue' ) ),
					array_merge( $base, array( 'id' => 'woo_orders', 'label' => 'Orders' ) ),
				)
			);
		};
		Tile_Source_Registry::reset();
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
	 * Number of dashboards stored.
	 *
	 * @return int
	 */
	private function dashboard_count(): int {
		return count( $this->store->all() );
	}

	/**
	 * Read the plan, failing the test on an error.
	 *
	 * @param string $tool Tool name.
	 * @param array  $args Arguments.
	 * @return array
	 */
	private function plan( string $tool, array $args ): array {
		$plan = ( new Tile_Pinner() )->plan( $tool, $args );
		$this->assertNotInstanceOf( WP_Error::class, $plan, $plan instanceof WP_Error ? $plan->get_error_message() : '' );

		return $plan;
	}

	// ---------------------------------------------------------------- mapping

	/**
	 * Grouped Google Analytics 4 calls become the matching source, and the dates become the tile's range.
	 */
	public function test_ga4_channel_call_becomes_its_source_with_a_custom_range(): void {
		$plan = $this->plan(
			'wpab__marketing-analytics__get-ga4-metrics',
			array(
				'metrics'    => array( 'sessions' ),
				'dimensions' => array( 'sessionDefaultChannelGroup' ),
				'start_date' => '2026-11-01',
				'end_date'   => '2026-11-30',
			)
		);

		$this->assertSame( 'ga4_sessions_by_channel', $plan['source'] );
		$this->assertSame( 'marketing-analytics/get-ga4-metrics', $plan['ability'] );
		$this->assertEqualsCanonicalizing( array( 'bar', 'table' ), $plan['shapes'] );
		$this->assertSame(
			array(
				'preset' => 'custom',
				'start'  => '2026-11-01',
				'end'    => '2026-11-30',
			),
			$plan['range']
		);
		$this->assertArrayNotHasKey( 'start_date', $plan['args'], 'The dates moved into the range.' );
		$this->assertSame( array( 'sessionDefaultChannelGroup' ), $plan['args']['dimensions'] );
		$this->assertStringContainsString( '2026-11-01', $plan['range_note'] );
	}

	/**
	 * A relative period that is exactly a preset becomes that preset; one that is not follows the dashboard.
	 */
	public function test_relative_dates_map_only_when_they_match_a_preset(): void {
		$args = array( 'metrics' => array( 'sessions' ) );

		$thirty = $this->plan( 'marketing-analytics/get-ga4-metrics', $args + array( 'date_range' => '30daysAgo' ) );
		$this->assertSame( 'ga4_sessions', $thirty['source'] );
		$this->assertSame( array( 'preset' => '30d' ), $thirty['range'] );

		$odd = $this->plan( 'marketing-analytics/get-ga4-metrics', $args + array( 'date_range' => '28daysAgo' ) );
		$this->assertNull( $odd['range'], '28 days is not a dashboard preset.' );
		$this->assertStringContainsString( '28daysAgo', $odd['range_note'] );
		$this->assertArrayNotHasKey( 'date_range', $odd['args'] );

		$pair = $this->plan( 'marketing-analytics/get-ga4-metrics', $args + array( 'date_range' => '2026-10-01,2026-10-15' ) );
		$this->assertSame( 'custom', $pair['range']['preset'] );
		$this->assertSame( '2026-10-15', $pair['range']['end'] );

		$only_start = $this->plan( 'marketing-analytics/get-ga4-metrics', $args + array( 'start_date' => '2026-10-01' ) );
		$this->assertNull( $only_start['range'], 'One date alone does not make a range.' );

		$backwards = $this->plan( 'marketing-analytics/get-ga4-metrics', $args + array( 'start_date' => '2026-10-20', 'end_date' => '2026-10-01' ) );
		$this->assertNull( $backwards['range'] );
	}

	/**
	 * A daily series asks for a trend, and only a trend; a plain metric offers the number and the trend.
	 */
	public function test_shapes_follow_the_arguments(): void {
		$daily = $this->plan( 'marketing-analytics/get-ga4-metrics', array( 'metrics' => array( 'sessions' ), 'dimensions' => array( 'date' ) ) );
		$this->assertSame( 'ga4_sessions', $daily['source'] );
		$this->assertSame( array( 'trend' ), $daily['shapes'] );

		$total = $this->plan( 'marketing-analytics/get-ga4-metrics', array( 'metrics' => array( 'sessions' ) ) );
		$this->assertSame( array( 'kpi' ), $total['shapes'], 'Without a date dimension the answer is one number.' );
	}

	/**
	 * A call no source builds in falls back to the generic source and keeps every argument.
	 */
	public function test_unmatched_call_falls_back_to_generic_and_keeps_arguments(): void {
		$plan = $this->plan( 'marketing-analytics/get-ga4-metrics', array( 'metrics' => array( 'bounceRate' ), 'dimensions' => array( 'browser' ) ) );

		$this->assertSame( 'generic', $plan['source'] );
		$this->assertSame( array( 'bounceRate' ), $plan['args']['metrics'] );
		$this->assertSame( array( 'browser' ), $plan['args']['dimensions'] );
		$this->assertSame( array( 'kpi', 'table', 'bar' ), $plan['shapes'] );
		$this->assertNotSame( '', $plan['title'], 'A pinned answer gets a readable default name.' );
	}

	/**
	 * An argument the assistant left out counts as the ability's default when choosing the source.
	 */
	public function test_schema_defaults_count_when_matching(): void {
		$GLOBALS['specflux_mac_test_abilities']['marketing-analytics/get-sales-by-source'] = array(
			'callback'     => static function () {
				return array( 'content' => array( array( 'type' => 'text', 'text' => '{"rows":[]}' ) ) );
			},
			'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
			'input_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'start_date' => array( 'type' => 'string' ),
					'end_date'   => array( 'type' => 'string' ),
					'group_by'   => array( 'type' => 'string', 'default' => 'channel' ),
					'store'      => array( 'type' => 'string' ),
					'limit'      => array( 'type' => 'integer', 'default' => 20 ),
				),
			),
		);

		$plan = $this->plan( 'marketing-analytics/get-sales-by-source', array( 'start_date' => '2026-11-01', 'end_date' => '2026-11-30' ) );
		$this->assertSame( 'woo_sales_by_source', $plan['source'] );
		$this->assertArrayNotHasKey( 'group_by', $plan['args'], 'Defaults are used to match, not stored.' );

		$other = $this->plan( 'marketing-analytics/get-sales-by-source', array( 'group_by' => 'campaign' ) );
		$this->assertSame( 'generic', $other['source'], 'A different grouping is a different tile.' );
	}

	/**
	 * An ability with its own period argument keeps it, and the dashboard range is said not to apply.
	 */
	public function test_own_period_ability_keeps_its_argument(): void {
		$plan = $this->plan( 'test/own-period', array( 'period' => '30d' ) );

		$this->assertSame( array( 'period' => '30d' ), $plan['args'] );
		$this->assertNull( $plan['range'] );
		$this->assertStringContainsString( 'own period', $plan['range_note'] );
	}

	// ---------------------------------------------------------------- refusals

	/**
	 * Only read-only abilities pin; everything else is refused with a reason.
	 */
	public function test_pin_refusals(): void {
		$pinner = new Tile_Pinner();

		$write = $pinner->plan( 'test/delete-all', array() );
		$this->assertInstanceOf( WP_Error::class, $write );
		$this->assertSame( 'tile_not_readonly', $write->get_error_code() );

		$unknown = $pinner->plan( 'test/not-registered', array() );
		$this->assertSame( 'tile_ability_unavailable', $unknown->get_error_code() );

		$bad_name = $pinner->plan( '../etc/passwd', array() );
		$this->assertSame( 'pin_unknown_tool', $bad_name->get_error_code() );

		$not_array = $pinner->plan( 'test/ranked', 'metrics=sessions' );
		$this->assertSame( 'tile_invalid_args', $not_array->get_error_code() );

		$unknown_key = $pinner->plan( 'test/ranked', array( 'secret' => 'x' ) );
		$this->assertSame( 'tile_invalid_args', $unknown_key->get_error_code(), 'Arguments the ability does not declare are refused.' );

		$wrong_type = $pinner->plan( 'marketing-analytics/get-ga4-metrics', array( 'metrics' => 'sessions' ) );
		$this->assertSame( 'tile_invalid_args', $wrong_type->get_error_code(), 'The ability\'s own input check runs.' );
	}

	/**
	 * The proposal tool answers with a button, so it is never pinned.
	 */
	public function test_the_proposal_ability_is_not_pinnable(): void {
		$GLOBALS['specflux_mac_test_abilities']['marketing-analytics/propose-dashboard'] = array(
			'callback'     => static function () {
				return array();
			},
			'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
			'input_schema' => null,
		);

		$result = ( new Tile_Pinner() )->plan( 'marketing-analytics/propose-dashboard', array() );
		$this->assertSame( 'pin_not_pinnable', $result->get_error_code() );
	}

	/**
	 * Probing a generic answer keeps only the shapes that draw, and refuses prose.
	 */
	public function test_probe_offers_only_shapes_that_draw(): void {
		$pinner = new Tile_Pinner();

		$ranked = $pinner->plan( 'test/ranked', array(), true );
		$this->assertEqualsCanonicalizing( array( 'table', 'bar' ), $ranked['shapes'] );

		$total = $pinner->plan( 'test/own-period', array(), true );
		$this->assertSame( array( 'kpi' ), $total['shapes'] );

		$prose = $pinner->plan( 'test/prose', array(), true );
		$this->assertInstanceOf( WP_Error::class, $prose );
		$this->assertSame( 'tile_unsupported_shape', $prose->get_error_code() );
	}

	// ---------------------------------------------------------------- pin

	/**
	 * Pinning to an existing dashboard appends a tile that passes the layout check.
	 */
	public function test_pin_appends_to_an_existing_dashboard(): void {
		$id = $this->store->create( 'Traffic' );

		$pinned = ( new Tile_Pinner( null, $this->store ) )->pin(
			'marketing-analytics/get-ga4-metrics',
			array( 'metrics' => array( 'sessions' ), 'dimensions' => array( 'sessionDefaultChannelGroup' ), 'date_range' => '90daysAgo' ),
			'bar',
			$id,
			'',
			'Channels'
		);

		$this->assertIsArray( $pinned );
		$layout = $this->store->get( $id )['layout'];
		$this->assertCount( 1, $layout['tiles'] );
		$tile = $layout['tiles'][0];
		$this->assertSame( 'ga4_sessions_by_channel', $tile['source'] );
		$this->assertSame( 'bar', $tile['shape'] );
		$this->assertSame( 'Channels', $tile['title'] );
		$this->assertSame( array( 'preset' => '90d' ), $tile['range'] );
		$this->assertSame( $tile['id'], $pinned['tile_id'] );
	}

	/**
	 * Pinning with no dashboard creates one; a missing name creates nothing.
	 */
	public function test_pin_to_a_new_dashboard_and_its_error_paths(): void {
		$pinner = new Tile_Pinner( null, $this->store );

		$no_name = $pinner->pin( 'test/ranked', array(), 'table', 0, '   ' );
		$this->assertSame( 'invalid_title', $no_name->get_error_code() );
		$this->assertSame( 0, $this->dashboard_count(), 'A refused pin creates no dashboard.' );

		$missing = $pinner->pin( 'test/ranked', array(), 'table', 9999 );
		$this->assertSame( 'not_found', $missing->get_error_code() );

		$bad_shape = $pinner->pin( 'test/ranked', array(), 'funnel', 0, 'New' );
		$this->assertSame( 'tile_invalid_shape', $bad_shape->get_error_code() );
		$this->assertSame( 0, $this->dashboard_count() );

		$write = $pinner->pin( 'test/delete-all', array(), 'kpi', 0, 'New' );
		$this->assertSame( 'tile_not_readonly', $write->get_error_code() );

		$ok = $pinner->pin( 'test/ranked', array(), 'table', 0, 'Pinned' );
		$this->assertSame( 1, $this->dashboard_count() );
		$this->assertSame( 'generic', $this->store->get( $ok['dashboard_id'] )['layout']['tiles'][0]['source'] );
		$this->assertSame( 'test/ranked', $this->store->get( $ok['dashboard_id'] )['layout']['tiles'][0]['ability'] );
	}

	// ---------------------------------------------------------------- pin AJAX

	/**
	 * A request without a nonce or without the capability does nothing.
	 */
	public function test_pin_endpoints_need_nonce_and_capability(): void {
		global $mock_nonce_valid, $mock_user_can;
		$id = $this->store->create( 'Traffic' );

		$_POST = array(
			'nonce'     => 'x',
			'tool'      => 'test/ranked',
			'arguments' => '{}',
			'shape'     => 'table',
			'dashboard' => (string) $id,
		);

		$ajax = new Dashboard_Chat_Ajax( $this->store );

		foreach ( array( 'handle_preview', 'handle_pin', 'handle_ask' ) as $handler ) {
			$mock_nonce_valid = false;
			$mock_user_can    = true;
			$ajax->$handler();
			$this->assertFalse( $this->last_response()['success'], $handler . ' without a valid nonce' );
			$this->assertSame( 403, $this->last_response()['status'] );

			$mock_nonce_valid = true;
			$mock_user_can    = false;
			$ajax->$handler();
			$this->assertFalse( $this->last_response()['success'], $handler . ' without the capability' );
			$this->assertSame( 403, $this->last_response()['status'] );
		}

		$no_nonce = $_POST;
		unset( $no_nonce['nonce'] );
		$_POST         = $no_nonce;
		$mock_user_can = true;
		$ajax->handle_pin();
		$this->assertSame( 403, $this->last_response()['status'], 'A missing nonce field is refused too.' );

		$this->assertCount( 0, $this->store->get( $id )['layout']['tiles'], 'Nothing was pinned by any refused request.' );
	}

	/**
	 * The preview names the shapes, the period rule and the dashboards; bad input is refused.
	 */
	public function test_preview_and_pin_through_ajax(): void {
		$id = $this->store->create( 'Traffic' );

		$_POST = array(
			'nonce'     => 'x',
			'tool'      => 'test/ranked',
			'arguments' => wp_json_encode( array( 'start_date' => '2026-11-01', 'end_date' => '2026-11-07' ) ),
		);
		$ajax  = new Dashboard_Chat_Ajax( $this->store );
		$ajax->handle_preview();

		$data = $this->last_response()['data'];
		$this->assertTrue( $this->last_response()['success'] );
		$this->assertEqualsCanonicalizing( array( 'table', 'bar' ), $data['shapes'] );
		$this->assertStringContainsString( '2026-11-01', $data['range_note'] );
		$this->assertSame( array( array( 'id' => $id, 'title' => 'Traffic' ) ), $data['dashboards'] );

		$_POST['arguments'] = 'not json';
		$ajax->handle_preview();
		$this->assertFalse( $this->last_response()['success'] );
		$this->assertSame( 'tile_invalid_args', $this->last_response()['data']['code'] );

		$_POST['arguments'] = '{}';
		$_POST['tool']      = 'test/delete-all';
		$ajax->handle_preview();
		$this->assertSame( 'tile_not_readonly', $this->last_response()['data']['code'] );

		$_POST['tool']      = 'test/ranked';
		$_POST['shape']     = 'table';
		$_POST['dashboard'] = '4242';
		$ajax->handle_pin();
		$this->assertSame( 'not_found', $this->last_response()['data']['code'], 'An unknown dashboard id is refused.' );

		$_POST['dashboard'] = (string) $id;
		$ajax->handle_pin();
		$this->assertTrue( $this->last_response()['success'] );
		$this->assertStringContainsString( 'dashboard=' . $id, $this->last_response()['data']['url'] );
		$this->assertCount( 1, $this->store->get( $id )['layout']['tiles'] );
	}

	// ---------------------------------------------------------------- proposals

	/**
	 * With nothing that can answer the goal, the proposal is empty, says so, and creates nothing.
	 */
	public function test_proposal_with_no_available_source_is_empty_and_honest(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function () {
			return array();
		};
		Tile_Source_Registry::reset();

		$proposal = ( new Dashboard_Proposer( null, null, $this->store ) )->propose( 'ad spend' );

		$this->assertSame( array(), $proposal['tiles'] );
		$this->assertNull( $proposal['layout'] );
		$this->assertNotSame( '', $proposal['message'] );

		$chat = ( new Dashboard_Proposer( null, null, $this->store ) )->propose_for_chat( 'ad spend' );
		$this->assertNull( $chat['proposal'] );
		$this->assertArrayNotHasKey( 'proposed_action', $chat, 'No Apply button for an empty proposal.' );
		$this->assertSame( 0, $this->dashboard_count() );
	}

	/**
	 * A store goal uses the Store template's tiles for sources that are available, and nothing else.
	 */
	public function test_store_goal_uses_only_available_sources_and_the_stated_period(): void {
		$this->with_store_sources();

		$proposal = ( new Dashboard_Proposer( null, null, $this->store ) )->propose( 'My store this month' );

		$this->assertSame( 'mtd', $proposal['range'], '"this month" is the month-to-date preset.' );
		$this->assertSame( 'My store this month', $proposal['title'] );
		$sources = array_column( $proposal['tiles'], 'source' );
		$this->assertContains( 'woo_revenue', $sources );
		$this->assertContains( 'woo_orders', $sources );
		foreach ( $proposal['layout']['tiles'] as $tile ) {
			$source = Tile_Source_Registry::get( $tile['source'] );
			$this->assertTrue( Tile_Source_Registry::is_available( $source ), $tile['source'] . ' must be available.' );
		}
		$this->assertSame( array( 'preset' => 'mtd' ), $proposal['layout']['range'] );
	}

	/**
	 * The chat gets a proposal plus an Apply card; nothing is created until Apply runs.
	 */
	public function test_proposal_makes_a_pending_action_and_apply_creates_the_dashboard(): void {
		$this->with_store_sources();
		$proposer = new Dashboard_Proposer( null, null, $this->store );

		$out = $proposer->propose_for_chat( 'store revenue' );
		$this->assertSame( 0, $this->dashboard_count(), 'Proposing creates nothing.' );
		$this->assertNotEmpty( $out['proposed_action']['id'] );
		$this->assertSame( 'create_dashboard', $out['proposed_action']['type'] );

		$record = Pending_Actions::get( $out['proposed_action']['id'] );
		$this->assertSame( 'access_specflux_mac', $record['capability'], 'Applying needs the plugin capability.' );

		$result = $proposer->apply( null, $record['payload'], $record );
		$this->assertIsArray( $result );
		$this->assertSame( 1, $this->dashboard_count() );
		$this->assertStringContainsString( 'page=specflux-mac&dashboard=', $result['url'] );
	}

	/**
	 * Apply checks every tile again: a tampered proposal creates nothing.
	 */
	public function test_apply_refuses_tampered_tiles(): void {
		$this->with_store_sources();
		$proposer = new Dashboard_Proposer( null, null, $this->store );
		$good     = $proposer->propose( 'store revenue' )['layout'];

		$tamper = function ( callable $change ) use ( $good ) {
			$layout          = $good;
			$layout['tiles'] = $change( $layout['tiles'] );

			return array(
				'title'  => 'Tampered',
				'layout' => $layout,
			);
		};

		$cases = array(
			'a write ability behind a generic tile' => function ( array $tiles ) {
				$tiles[] = array( 'id' => 'tx', 'source' => 'generic', 'ability' => 'test/delete-all', 'shape' => 'kpi', 'args' => array() );
				return $tiles;
			},
			'an unknown source' => function ( array $tiles ) {
				$tiles[0]['source'] = 'made_up_source';
				return $tiles;
			},
			'a shape the source does not offer' => function ( array $tiles ) {
				$tiles[0]['shape'] = 'funnel';
				return $tiles;
			},
			'arguments the ability does not take' => function ( array $tiles ) {
				$tiles[0]['args'] = array( 'drop_table' => '1' );
				return $tiles;
			},
		);

		foreach ( $cases as $name => $change ) {
			$result = $proposer->apply( null, $tamper( $change ), array() );
			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertSame( 'invalid_proposal', $result->get_error_code(), $name );
			$this->assertSame( 0, $this->dashboard_count(), $name . ' must create nothing.' );
		}

		foreach ( array( array(), array( 'title' => 'x' ), array( 'title' => '', 'layout' => $good ), array( 'title' => 'x', 'layout' => 'nope' ) ) as $payload ) {
			$this->assertSame( 'invalid_proposal', $proposer->apply( null, $payload, array() )->get_error_code() );
		}
		$this->assertSame( 0, $this->dashboard_count() );
	}

	/**
	 * Apply is for people with the capability, and it leaves other handlers' results alone.
	 */
	public function test_apply_needs_the_capability_and_respects_earlier_results(): void {
		global $mock_user_can;
		$this->with_store_sources();
		$proposer = new Dashboard_Proposer( null, null, $this->store );
		$payload  = array(
			'title'  => 'Store',
			'layout' => $proposer->propose( 'store' )['layout'],
		);

		$mock_user_can = false;
		$this->assertSame( 'forbidden', $proposer->apply( null, $payload, array() )->get_error_code() );
		$this->assertSame( 0, $this->dashboard_count() );

		$mock_user_can = true;
		$this->assertTrue( $proposer->apply( true, $payload, array() ) );
		$this->assertSame( 0, $this->dashboard_count(), 'An earlier handler\'s result wins.' );
	}

	/**
	 * The ability is registered read-only, refuses an empty goal and needs the capability.
	 */
	public function test_the_ability_is_readonly_and_checks_its_input(): void {
		global $mock_user_can;
		$this->with_store_sources();

		$ability = new Dashboard_Abilities( new Dashboard_Proposer( null, null, $this->store ) );
		$ability->register();
		$tools = Abilities_Registrar::get_registered_tools();
		$this->assertArrayHasKey( 'marketing-analytics/propose-dashboard', $tools );
		$this->assertTrue( $tools['marketing-analytics/propose-dashboard']['meta']['annotations']['readonly'] );
		$this->assertContains( 'goal', $tools['marketing-analytics/propose-dashboard']['input_schema']['required'] );

		$empty = $ability->execute_propose_dashboard( array( 'goal' => '  ' ) );
		$this->assertTrue( $empty['isError'] );

		$mock_user_can = false;
		$denied        = $ability->execute_propose_dashboard( array( 'goal' => 'store' ) );
		$this->assertTrue( $denied['isError'] );

		$mock_user_can = true;
		$ok            = $ability->execute_propose_dashboard( array( 'goal' => 'store' ) );
		$decoded       = json_decode( $ok['content'][0]['text'], true );
		$this->assertArrayNotHasKey( 'isError', $ok );
		$this->assertNotEmpty( $decoded['proposed_action']['id'] );
		$this->assertSame( 0, $this->dashboard_count(), 'The read-only ability never creates the dashboard.' );
	}

	// ---------------------------------------------------------------- ask about this tile

	/**
	 * A tile with cached figures.
	 *
	 * @param array $payload Cached payload.
	 * @return array [ dashboard id, tile ]
	 */
	private function dashboard_with_cached_tile( array $payload, array $tile = array() ): array {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function ( $core ) {
			return array_merge(
				$core,
				array(
					array(
						'id'        => 'test_figure',
						'label'     => 'Figure',
						'group'     => 'test_group',
						'ability'   => 'test/ranked',
						'shapes'    => array( 'kpi', 'table', 'bar', 'trend' ),
						'normalize' => static function () {
							return array( 'state' => 'no_data' );
						},
						'available' => static function () {
							return true;
						},
					),
				)
			);
		};
		Tile_Source_Registry::reset();

		$id = $this->store->create(
			'Test',
			array(
				'range'   => array( 'preset' => '7d' ),
				'compare' => true,
				'tiles'   => array( array_merge( array( 'id' => 'tfig', 'source' => 'test_figure', 'shape' => $payload['shape'] ), $tile ) ),
			)
		);

		$loader = new \Specflux_Marketing_Analytics\Dashboard\Tile_Loader();
		$layout = $this->store->get( $id )['layout'];
		$def    = $loader->definition( $layout, $layout['tiles'][0] );
		( new \Specflux_Marketing_Analytics\Dashboard\Tile_Cache() )->put( \Specflux_Marketing_Analytics\Dashboard\Tile_Cache::key( $def ), $payload + array( 'generated_at' => time() ), $def );

		return array( $id, $layout['tiles'][0] );
	}

	/**
	 * The prompt names the tile, its source and period, carries the cached figures, and stays under 500 characters.
	 */
	public function test_ask_prompt_has_the_context_and_the_cached_values(): void {
		list( $id ) = $this->dashboard_with_cached_tile(
			array(
				'state'     => 'ok',
				'shape'     => 'kpi',
				'value'     => 1234.5,
				'unit'      => '',
				'previous'  => 1000,
				'delta_pct' => 23.5,
				'series'    => array(),
				'note'      => '',
			),
			array( 'title' => 'Visits' )
		);

		$_POST = array(
			'nonce' => 'x',
			'id'    => (string) $id,
			'tile'  => 'tfig',
		);
		( new Dashboard_Chat_Ajax( $this->store ) )->handle_ask();

		$response = $this->last_response();
		$this->assertTrue( $response['success'] );
		$prompt = $response['data']['prompt'];
		$this->assertStringContainsString( 'Visits', $prompt );
		$this->assertStringContainsString( 'Figure', $prompt, 'The data source is named.' );
		$this->assertStringContainsString( ' to ', $prompt, 'The period is named with its dates.' );
		$this->assertStringContainsString( '1,234.5', $prompt );
		$this->assertStringContainsString( '1,000', $prompt, 'The previous figure is there.' );
		$this->assertLessThanOrEqual( 500, mb_strlen( $prompt ) );
		$this->assertStringContainsString( 'page=specflux-mac-ai-assistant&prompt=', $response['data']['url'] );
		$this->assertStringContainsString( rawurlencode( 'Visits' ), $response['data']['url'] );
	}

	/**
	 * Asking about an unknown dashboard or tile, without a nonce or capability, makes no prompt.
	 */
	public function test_ask_error_paths(): void {
		list( $id ) = $this->dashboard_with_cached_tile(
			array(
				'state' => 'ok',
				'shape' => 'kpi',
				'value' => 5,
				'unit'  => '',
			)
		);

		$ajax  = new Dashboard_Chat_Ajax( $this->store );
		$_POST = array(
			'nonce' => 'x',
			'id'    => '777',
			'tile'  => 'tfig',
		);
		$ajax->handle_ask();
		$this->assertSame( 404, $this->last_response()['status'] );
		$this->assertSame( 'not_found', $this->last_response()['data']['code'] );

		$_POST = array(
			'nonce' => 'x',
			'id'    => (string) $id,
			'tile'  => 'nope',
		);
		$ajax->handle_ask();
		$this->assertSame( 404, $this->last_response()['status'] );
		$this->assertSame( 'tile_not_found', $this->last_response()['data']['code'] );
	}

	/**
	 * No personal data reaches the prompt: addresses and numbers that identify people are replaced, and personal columns are skipped.
	 */
	public function test_ask_prompt_contains_no_personal_data(): void {
		list( $id ) = $this->dashboard_with_cached_tile(
			array(
				'state'      => 'ok',
				'shape'      => 'table',
				'columns'    => array(
					array( 'key' => 'customer_email', 'label' => 'Email', 'type' => 'text' ),
					array( 'key' => 'page', 'label' => 'Page', 'type' => 'text' ),
					array( 'key' => 'orders', 'label' => 'Orders', 'type' => 'number' ),
				),
				'rows'       => array(
					array( 'customer_email' => 'jane.doe@example.com', 'page' => 'Contact jane.doe@example.com or +60 12-345 6789 from 203.0.113.7', 'orders' => 3 ),
					array( 'customer_email' => 'sam@example.org', 'page' => '/pricing', 'orders' => 2 ),
				),
				'total_rows' => 2,
				'truncated'  => false,
				'note'       => '',
				'unit'       => '',
			)
		);

		$_POST = array(
			'nonce' => 'x',
			'id'    => (string) $id,
			'tile'  => 'tfig',
		);
		( new Dashboard_Chat_Ajax( $this->store ) )->handle_ask();

		$prompt = $this->last_response()['data']['prompt'];
		$this->assertStringNotContainsString( '@', $prompt );
		$this->assertStringNotContainsString( 'jane', $prompt );
		$this->assertStringNotContainsString( '203.0.113.7', $prompt );
		$this->assertStringNotContainsString( '12-345', $prompt );
		$this->assertStringContainsString( '(hidden)', $prompt );
		$this->assertStringContainsString( '/pricing', $prompt, 'Aggregate labels still come through.' );
	}

	/**
	 * Figures are cut before the question, never the other way round, and a missing or failed tile is said plainly.
	 */
	public function test_prompt_length_and_non_figure_states(): void {
		$rows = array();
		foreach ( range( 1, 6 ) as $i ) {
			$rows[] = array( 'page' => str_repeat( 'long-label-', 6 ) . $i, 'views' => 1000 * $i );
		}
		$table = array(
			'state'   => 'ok',
			'shape'   => 'table',
			'columns' => array(
				array( 'key' => 'page', 'label' => 'Page', 'type' => 'text' ),
				array( 'key' => 'views', 'label' => 'Views', 'type' => 'number' ),
			),
			'rows'    => $rows,
			'unit'    => '',
		);

		$long = Tile_Prompt::build(
			array( 'source' => 'generic', 'ability' => 'test/ranked', 'args' => array( 'metrics' => str_repeat( 'x', 300 ) ) ),
			str_repeat( 'Very long tile name ', 10 ),
			array( 'range' => array( 'start' => '2026-11-01', 'end' => '2026-11-30' ) ),
			array( 'status' => 'fresh', 'payload' => $table )
		);
		$this->assertLessThanOrEqual( 500, mb_strlen( $long ) );
		$this->assertStringEndsWith( 'what should I do next?', $long );

		$none = Tile_Prompt::build( array( 'source' => 'generic', 'ability' => 'test/ranked' ), 'Tile', array(), array( 'status' => 'missing' ) );
		$this->assertStringContainsString( 'No figures have loaded', $none );

		$failed = Tile_Prompt::build( array( 'source' => 'generic', 'ability' => 'test/ranked' ), 'Tile', array(), array( 'payload' => array( 'state' => 'not_connected', 'message' => 'Connect Google Analytics 4 to show this tile' ) ) );
		$this->assertStringContainsString( 'It currently shows: Connect Google Analytics 4 to show this tile.', $failed );
	}
}
