<?php
/**
 * Tests for the dashboard templates: data only, built from sources that exist,
 * validated through Tile_Service, and tolerant of sources that are not available.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Layout;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Templates;
use Specflux_Marketing_Analytics\Dashboard\Tile_Service;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;
use WP_Error;

/**
 * Dashboard templates test class.
 */
class DashboardTemplatesTest extends TestCase {

	/**
	 * Reset globals.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options, $mock_post_meta, $mock_transients;
		$mock_options    = array();
		$mock_post_meta  = array();
		$mock_transients = array();

		$GLOBALS['specflux_mac_test_posts']     = array();
		$GLOBALS['specflux_mac_test_abilities'] = array();
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_dashboard_templates'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] );
		Tile_Source_Registry::reset();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_dashboard_templates'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] );
		$GLOBALS['specflux_mac_test_abilities'] = array();
		$GLOBALS['specflux_mac_test_posts']     = array();
		Tile_Source_Registry::reset();
		parent::tearDown();
	}

	/**
	 * Decide exactly which sources are available, and register a read-only fake ability for each so
	 * the real Tile_Service::validate() has something to check against.
	 *
	 * @param string[] $available Source ids that are available.
	 * @param bool     $abilities Whether to register the fake abilities.
	 */
	private function available( array $available, bool $abilities = true ): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function ( $core ) use ( $available ) {
			foreach ( $core as $i => $source ) {
				$on                      = in_array( $source['id'], $available, true );
				$core[ $i ]['available'] = static function () use ( $on ) {
					return $on;
				};
			}
			return $core;
		};
		Tile_Source_Registry::reset();

		$GLOBALS['specflux_mac_test_abilities'] = array();
		if ( ! $abilities ) {
			return;
		}

		foreach ( Tile_Source_Registry::all() as $source ) {
			$properties = array(
				'start_date' => array( 'type' => 'string' ),
				'end_date'   => array( 'type' => 'string' ),
			);
			$keys       = array_merge( array_keys( $source['default_args'] ), array_keys( $source['shape_args'] ? array_merge( ...array_values( $source['shape_args'] ) ) : array() ) );
			foreach ( $keys as $key ) {
				$properties[ $key ] = array();
			}

			$GLOBALS['specflux_mac_test_abilities'][ $source['ability'] ] = array(
				'callback'     => static function () {
					return array();
				},
				'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
				'input_schema' => array(
					'type'       => 'object',
					'properties' => $properties,
				),
			);
		}
	}

	/**
	 * Sources and sizes of a built layout, in order.
	 *
	 * @param array $layout Clean layout.
	 * @return string[] Entries like "woo_revenue:kpi:S".
	 */
	private function summary( array $layout ): array {
		return array_map(
			static function ( $tile ) {
				return $tile['source'] . ':' . $tile['shape'] . ':' . $tile['size'];
			},
			$layout['tiles']
		);
	}

	/**
	 * Build a template and assert it is a layout, not an error.
	 *
	 * @param string $id Template id.
	 * @return array
	 */
	private function build( string $id ): array {
		$layout = ( new Dashboard_Templates() )->build( $id );
		$this->assertNotInstanceOf( WP_Error::class, $layout, $id );
		return $layout;
	}

	/**
	 * Templates are data: every tile names a source and a shape that really exist in the registry.
	 */
	public function test_every_template_tile_names_an_existing_source_and_shape(): void {
		$all = Dashboard_Templates::all();
		$this->assertSame( array( 'overview', 'store', 'content_seo', 'leads', 'donations' ), array_keys( $all ) );

		foreach ( $all as $id => $template ) {
			foreach ( $template['trigger'] as $source_id ) {
				$this->assertNotNull( Tile_Source_Registry::get( $source_id ), "$id trigger $source_id" );
			}
			foreach ( $template['tiles'] as $tile ) {
				foreach ( $tile['pick'] as $candidate ) {
					$source = Tile_Source_Registry::get( $candidate[0] );
					$this->assertNotNull( $source, "$id uses unknown source {$candidate[0]}" );
					$this->assertContains( $candidate[1], $source['shapes'], "$id: {$candidate[0]} cannot be a {$candidate[1]}" );
				}
			}
		}
	}

	/**
	 * Overview shows Google Analytics traffic, and the on-site stats plugin's visitors when Analytics is not connected.
	 */
	public function test_overview_traffic_comes_from_ga4_or_the_local_fallback(): void {
		$this->available( array( 'ga4_sessions', 'gsc_clicks', 'gsc_top_queries', 'top_content', 'site_visitors', 'content_inventory' ) );
		$layout = $this->build( 'overview' );
		$this->assertSame( 'ga4_sessions', $layout['tiles'][0]['source'], 'Google Analytics wins when both exist.' );
		$this->assertSame( 'ga4_sessions', $layout['tiles'][3]['source'] );
		$this->assertSame( 'trend', $layout['tiles'][3]['shape'] );

		$this->available( array( 'site_visitors', 'content_inventory' ) );
		$layout = $this->build( 'overview' );
		$this->assertSame( 'site_visitors', $layout['tiles'][0]['source'], 'The local analytics plugin stands in without Google Analytics.' );
		$this->assertContains( 'site_visitors:trend:L', $this->summary( $layout ), 'Alone in its row, the trend takes the full width.' );
	}

	/**
	 * A core tile whose source is not available is still placed (it shows Not connected with a Connect link);
	 * an optional one is left out, so a bare site gets prompts for the three headline numbers and real content, not a wall of empty tiles.
	 */
	public function test_unavailable_core_tiles_are_placed_and_optional_ones_left_out(): void {
		$this->available( array( 'content_inventory', 'seo_issues' ) );
		$layout = $this->build( 'overview' );

		$this->assertSame(
			array( 'ga4_sessions:kpi:S', 'gsc_clicks:kpi:S', 'clarity_sessions:kpi:S', 'content_inventory:table:L' ),
			$this->summary( $layout ),
			'Three Not connected headline tiles that tell you what to connect, plus the one thing that has data.'
		);

		// Every tile kept stays valid: an unavailable source passes validation because it renders as Not connected.
		$service = new Tile_Service();
		foreach ( $layout['tiles'] as $tile ) {
			$this->assertTrue( $service->validate( $tile ) );
		}
	}

	/**
	 * Store uses whichever shop plugin is there; a lone short row is widened, never left half empty.
	 */
	public function test_store_follows_the_shop_plugin_and_fills_its_rows(): void {
		$this->available( array( 'woo_revenue', 'woo_orders', 'woo_average_order_value', 'woo_sales_by_source', 'woo_funnel' ) );
		$this->assertSame(
			array( 'woo_revenue:kpi:S', 'woo_orders:kpi:S', 'woo_average_order_value:kpi:S', 'woo_sales_by_source:bar:M', 'woo_funnel:funnel:M' ),
			$this->summary( $this->build( 'store' ) )
		);

		$this->available( array( 'edd_revenue', 'edd_orders', 'edd_sales_by_source', 'edd_top_downloads' ) );
		$this->assertSame(
			array( 'edd_revenue:kpi:M', 'edd_orders:kpi:M', 'edd_sales_by_source:bar:L', 'edd_top_downloads:table:L' ),
			$this->summary( $this->build( 'store' ) ),
			'Without Woo-only tiles the two numbers share a row and the lone chart takes the full width.'
		);

		$this->available( array( 'surecart_revenue', 'surecart_orders', 'surecart_sales_by_source' ) );
		$this->assertSame(
			array( 'surecart_revenue:kpi:M', 'surecart_orders:kpi:M', 'surecart_sales_by_source:bar:L' ),
			$this->summary( $this->build( 'store' ) )
		);
	}

	/**
	 * With no shop plugin the Store template is still built on request: its core tiles prompt for the connection.
	 */
	public function test_store_with_no_shop_shows_connect_prompts(): void {
		$this->available( array() );
		$this->assertSame(
			array( 'woo_revenue:kpi:M', 'woo_orders:kpi:M', 'woo_sales_by_source:bar:L' ),
			$this->summary( $this->build( 'store' ) )
		);
	}

	/**
	 * Leads, Donations and Content & SEO come out as designed.
	 */
	public function test_leads_donations_and_content_seo(): void {
		$this->available( array( 'forms_entries', 'forms_lead_sources', 'forms_leads_by_page', 'give_donations_amount', 'give_donations_count', 'give_by_source', 'gsc_clicks', 'gsc_impressions', 'gsc_top_queries', 'gsc_top_pages', 'seo_issues', 'top_content' ) );

		$this->assertSame( array( 'forms_entries:kpi:M', 'forms_lead_sources:bar:M', 'forms_leads_by_page:table:L' ), $this->summary( $this->build( 'leads' ) ) );
		$this->assertSame( array( 'give_donations_amount:kpi:M', 'give_donations_count:kpi:M', 'give_by_source:table:L' ), $this->summary( $this->build( 'donations' ) ) );
		$this->assertSame(
			array( 'seo_issues:kpi:S', 'gsc_clicks:kpi:S', 'gsc_impressions:kpi:S', 'gsc_top_queries:table:M', 'gsc_top_pages:table:M', 'core_web_vitals:table:M', 'top_content:table:M' ),
			$this->summary( $this->build( 'content_seo' ) ),
			'Core Web Vitals is a core tile: placed (as Not connected) so people see PageSpeed is a connection they can add.'
		);
	}

	/**
	 * Every tile goes through Tile_Service::validate(); one it rejects is dropped and the rest are still made.
	 */
	public function test_every_tile_is_validated_through_tile_service(): void {
		$this->available( array( 'woo_revenue', 'woo_orders', 'woo_sales_by_source' ) );

		$service = new class() extends Tile_Service {
			/**
			 * Tiles asked about.
			 *
			 * @var array
			 */
			public $seen = array();

			/**
			 * Reject the orders tile.
			 *
			 * @param array $tile Tile.
			 * @return true|WP_Error
			 */
			public function validate( array $tile ) {
				$this->seen[] = $tile['source'];
				return 'woo_orders' === $tile['source'] ? new WP_Error( 'tile_invalid_args', 'No.' ) : parent::validate( $tile );
			}
		};

		$layout = ( new Dashboard_Templates( $service ) )->build( 'store' );

		$this->assertNotInstanceOf( WP_Error::class, $layout );
		$this->assertSame( array( 'woo_revenue', 'woo_orders', 'woo_sales_by_source' ), $service->seen );
		$this->assertSame( array( 'woo_revenue:kpi:M', 'woo_sales_by_source:bar:M' ), $this->summary( $layout ), 'The rejected tile is gone and the two left share its row.' );
	}

	/**
	 * A source that says it is available but whose ability is not registered fails validation, so its tile is left out rather than saved broken.
	 */
	public function test_a_tile_whose_ability_is_missing_is_dropped(): void {
		$this->available( array( 'woo_revenue', 'woo_orders', 'woo_sales_by_source' ), false );
		$layout = ( new Dashboard_Templates() )->build( 'store' );

		$this->assertInstanceOf( WP_Error::class, $layout, 'Available sources with no ability behind them cannot be saved.' );
		$this->assertSame( 'template_empty', $layout->get_error_code() );
	}

	/**
	 * The result is exactly what a saved layout looks like: clean, unique ids, order set.
	 */
	public function test_build_returns_a_clean_layout(): void {
		$this->available( array( 'woo_revenue', 'woo_orders', 'woo_average_order_value', 'woo_sales_by_source', 'woo_funnel' ) );
		$layout = $this->build( 'store' );

		$this->assertSame( Dashboard_Layout::VERSION, $layout['version'] );
		$this->assertSame( array( 0, 1, 2, 3, 4 ), array_column( $layout['tiles'], 'order' ) );
		$this->assertCount( 5, array_unique( array_column( $layout['tiles'], 'id' ) ) );
		foreach ( $layout['tiles'] as $tile ) {
			$this->assertContains( $tile['size'], Dashboard_Layout::SIZES );
			$this->assertSame( array(), $tile['args'], 'Templates add no arguments: the source defaults apply.' );
		}

		$again = Dashboard_Layout::sanitize( $layout );
		$this->assertNotInstanceOf( WP_Error::class, $again, 'A built layout passes the same validation as one saved from the page.' );
		$this->assertSame( $layout['tiles'], $again['tiles'] );
	}

	/**
	 * An unknown template is an error, not an empty dashboard.
	 */
	public function test_unknown_template_is_an_error(): void {
		$result = ( new Dashboard_Templates() )->build( 'nope' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'unknown_template', $result->get_error_code() );
	}

	/**
	 * The first visit makes Overview plus the template for each source the site has.
	 */
	public function test_first_visit_templates_follow_the_detected_sources(): void {
		$this->available( array() );
		$this->assertSame( array( 'overview' ), Dashboard_Templates::for_first_visit() );

		$this->available( array( 'edd_revenue' ) );
		$this->assertSame( array( 'overview', 'store' ), Dashboard_Templates::for_first_visit(), 'Any one shop plugin is enough for Store.' );

		$this->available( array( 'surecart_revenue', 'forms_entries', 'give_donations_amount', 'gsc_clicks' ) );
		$this->assertSame( array( 'overview', 'store', 'content_seo', 'leads', 'donations' ), Dashboard_Templates::for_first_visit() );
	}

	/**
	 * The "New dashboard" list says what a template still needs.
	 */
	public function test_picker_says_what_an_unready_template_needs(): void {
		$this->available( array( 'forms_entries' ) );
		$by_id = array_column( Dashboard_Templates::for_picker(), null, 'id' );

		$this->assertTrue( $by_id['overview']['ready'] );
		$this->assertTrue( $by_id['leads']['ready'] );
		$this->assertSame( '', $by_id['leads']['needs'] );
		$this->assertFalse( $by_id['store']['ready'] );
		$this->assertStringContainsString( 'WooCommerce', $by_id['store']['needs'] );
		$this->assertStringContainsString( 'Search Console', $by_id['content_seo']['needs'] );
	}

	/**
	 * Other plugins add templates through the filter; broken entries are skipped.
	 */
	public function test_the_filter_adds_templates_and_skips_broken_ones(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_dashboard_templates'] = static function ( $templates ) {
			$templates[] = array(
				'id'    => 'paid_ads',
				'title' => 'Paid ads',
				'tiles' => array(
					array(
						'pick' => array( array( 'woo_revenue', 'kpi' ) ),
						'size' => 'S',
						'core' => true,
					),
				),
			);
			$templates[] = array( 'id' => 'Bad Id', 'title' => 'x', 'tiles' => array( array( 'pick' => array( array( 'a', 'kpi' ) ) ) ) );
			$templates[] = array( 'id' => 'no_tiles', 'title' => 'x', 'tiles' => array() );
			$templates[] = 'not an array';
			return $templates;
		};

		$all = Dashboard_Templates::all();
		$this->assertSame( array( 'overview', 'store', 'content_seo', 'leads', 'donations', 'paid_ads' ), array_keys( $all ) );
		$this->assertTrue( $all['paid_ads']['auto'] );
		$this->assertNull( Dashboard_Templates::get( 'Bad Id' ) );
		$this->assertNull( Dashboard_Templates::get( 'no_tiles' ) );
	}

	/**
	 * Template tiles never add a source that is not in the registry, even when a template asks for one.
	 */
	public function test_unknown_sources_and_shapes_are_left_out(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_dashboard_templates'] = static function () {
			return array(
				array(
					'id'    => 'odd',
					'title' => 'Odd',
					'tiles' => array(
						array(
							'pick' => array( array( 'no_such_source', 'kpi' ) ),
							'size' => 'M',
							'core' => true,
						),
						array(
							'pick' => array( array( 'woo_revenue', 'table' ) ),
							'size' => 'M',
							'core' => true,
						),
						array(
							'pick' => array( array( 'woo_revenue', 'kpi' ) ),
							'size' => 'M',
							'core' => true,
						),
					),
				),
			);
		};
		$this->available( array() );

		$this->assertSame( array( 'woo_revenue:kpi:M' ), $this->summary( $this->build( 'odd' ) ), 'Only the tile with a real source and shape is kept (a lone number takes half the width).' );
	}
}
