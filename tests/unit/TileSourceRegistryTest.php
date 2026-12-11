<?php
/**
 * Tests for the tile source registry and the core source catalogue.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Credentials\Platform_Registry;
use Specflux_Marketing_Analytics\Dashboard\Core_Tile_Sources;
use Specflux_Marketing_Analytics\Dashboard\Tile_Payload;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;

/**
 * Tile source registry test class.
 */
class TileSourceRegistryTest extends TestCase {

	/**
	 * Reset registries, filters and options.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options;
		$mock_options = array();
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_group_labels'] );
		Tile_Source_Registry::reset();
		Platform_Registry::reset();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_group_labels'] );
		Tile_Source_Registry::reset();
		Platform_Registry::reset();
		parent::tearDown();
	}

	/**
	 * A source entry for tests.
	 *
	 * @param array $overrides Keys to override.
	 * @return array
	 */
	private function source( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'        => 'third_party_clicks',
				'label'     => 'Clicks',
				'group'     => 'third_party',
				'ability'   => 'third-party/get-clicks',
				'shapes'    => array( 'kpi' ),
				'normalize' => static function ( $data ) {
					return Tile_Payload::kpi( $data['n'] ?? null );
				},
			),
			$overrides
		);
	}

	/**
	 * Core ships sources and every one is well-formed.
	 */
	public function test_core_sources_are_valid_and_unique(): void {
		$raw = Core_Tile_Sources::all();
		$all = Tile_Source_Registry::all();

		$this->assertGreaterThan( 50, count( $raw ) );
		$this->assertCount( count( $raw ), $all, 'No core entry was dropped as invalid or as a duplicate id.' );

		foreach ( $all as $id => $source ) {
			$this->assertMatchesRegularExpression( '/^[a-z0-9_]+$/', $id );
			$this->assertStringStartsWith( 'marketing-analytics/', $source['ability'], $id );
			$this->assertSame( $source['shapes'], array_values( array_intersect( $source['shapes'], Tile_Payload::SHAPES ) ), $id );
			$this->assertIsCallable( $source['normalize'], $id );
			$this->assertNotSame( '', $source['label'], $id );
		}
	}

	/**
	 * A third party adds a source through the filter and it is returned like a core one.
	 */
	public function test_filter_added_source(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = function ( $sources ) {
			$sources[] = $this->source();
			return $sources;
		};

		$source = Tile_Source_Registry::get( 'third_party_clicks' );

		$this->assertNotNull( $source );
		$this->assertSame( 'third-party/get-clicks', $source['ability'] );
		$this->assertSame( array(), $source['default_args'] );
		$this->assertSame( 'native', $source['compare'] );
		$this->assertNotNull( Tile_Source_Registry::get( 'ga4_sessions' ), 'Core sources are still there.' );
		$this->assertSame( array( 'third_party_clicks' ), array_column( Tile_Source_Registry::for_ability( 'third-party/get-clicks' ), 'id' ) );
	}

	/**
	 * An id-keyed map works, and a filter result that is not an array falls back to nothing rather than fatal.
	 */
	public function test_keyed_map_and_junk_filter_result(): void {
		$entry = $this->source();
		unset( $entry['id'] );
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function () use ( $entry ) {
			return array( 'keyed_source' => $entry );
		};
		$this->assertNotNull( Tile_Source_Registry::get( 'keyed_source' ) );

		Tile_Source_Registry::reset();
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function () {
			return 'not an array';
		};
		$this->assertSame( array(), Tile_Source_Registry::all() );
	}

	/**
	 * Unusable entries are skipped, never registered half-valid.
	 *
	 * @dataProvider invalid_entries
	 *
	 * @param array $overrides Overrides that break the entry.
	 */
	public function test_invalid_entries_are_dropped( array $overrides ): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = function ( $sources ) use ( $overrides ) {
			$sources[] = $this->source( $overrides );
			return $sources;
		};

		$this->assertNull( Tile_Source_Registry::get( 'third_party_clicks' ) );
		$this->assertNotNull( Tile_Source_Registry::get( 'ga4_sessions' ) );
	}

	/**
	 * Ways an entry can be unusable.
	 *
	 * @return array
	 */
	public static function invalid_entries(): array {
		return array(
			'bad id'            => array( array( 'id' => 'Bad Id!' ) ),
			'no label'          => array( array( 'label' => '' ) ),
			'no ability'        => array( array( 'ability' => '' ) ),
			'no shapes'         => array( array( 'shapes' => array() ) ),
			'only bad shapes'   => array( array( 'shapes' => array( 'pie' ) ) ),
			'no normalizer'     => array( array( 'normalize' => 'not_a_function_xyz' ) ),
			'bad available'     => array( array( 'available' => 'not_a_function_xyz' ) ),
		);
	}

	/**
	 * Unknown shapes are filtered out of an otherwise valid entry.
	 */
	public function test_unknown_shapes_are_filtered_out(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = function ( $sources ) {
			$sources[] = $this->source( array( 'shapes' => array( 'kpi', 'pie' ) ) );
			return $sources;
		};

		$this->assertSame( array( 'kpi' ), Tile_Source_Registry::get( 'third_party_clicks' )['shapes'] );
	}

	/**
	 * Unknown ids return null.
	 */
	public function test_unknown_source_is_null(): void {
		$this->assertNull( Tile_Source_Registry::get( 'nope' ) );
		$this->assertNull( Tile_Source_Registry::get( null ) );
	}

	/**
	 * A source with its own available() is asked; a source without one needs its ability registered.
	 */
	public function test_is_available(): void {
		$yes = $this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$no  = $this->source(
			array(
				'available' => static function () {
					return false;
				},
			)
		);
		$this->assertTrue( Tile_Source_Registry::is_available( $this->clean( $yes ) ) );
		$this->assertFalse( Tile_Source_Registry::is_available( $this->clean( $no ) ) );

		$bare = $this->clean( $this->source() );
		$this->assertFalse( Tile_Source_Registry::is_available( $bare ), 'Ability not registered.' );
		$GLOBALS['specflux_mac_test_abilities']['third-party/get-clicks'] = static function () {
			return array();
		};
		$this->assertTrue( Tile_Source_Registry::is_available( $bare ) );
		unset( $GLOBALS['specflux_mac_test_abilities']['third-party/get-clicks'] );
	}

	/**
	 * Finding an ability returns null for one that is not registered and the ability for one that is.
	 */
	public function test_find_ability(): void {
		$this->assertNull( Tile_Source_Registry::find_ability( 'third-party/missing' ) );

		$GLOBALS['specflux_mac_test_abilities']['third-party/present'] = static function () {
			return array();
		};
		$this->assertIsObject( Tile_Source_Registry::find_ability( 'third-party/present' ) );
		unset( $GLOBALS['specflux_mac_test_abilities']['third-party/present'] );
	}

	/**
	 * Run an entry through the registry's own clean-up by registering it.
	 *
	 * @param array $entry Entry.
	 * @return array Clean entry.
	 */
	private function clean( array $entry ): array {
		Tile_Source_Registry::reset();
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function () use ( $entry ) {
			return array( $entry );
		};

		return Tile_Source_Registry::get( $entry['id'] );
	}

	/**
	 * Platforms that need credentials are connected only with them; none-auth platforms are connected when registered.
	 */
	public function test_platform_connected(): void {
		$this->assertFalse( Tile_Source_Registry::platform_connected( 'ga4' ), 'No stored sign-in.' );
		$this->assertFalse( Tile_Source_Registry::platform_connected( 'not_a_platform' ) );

		$GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] = static function ( $platforms ) {
			$platforms['woocommerce'] = array(
				'slug' => 'woocommerce',
				'auth' => 'none',
			);
			return $platforms;
		};
		Platform_Registry::reset();
		$this->assertTrue( Tile_Source_Registry::platform_connected( 'woocommerce' ) );
	}

	/**
	 * Group labels come from the platform registry, with a fallback.
	 */
	public function test_group_label(): void {
		$this->assertSame( 'Microsoft Clarity', Tile_Source_Registry::group_label( 'clarity' ) );
		$this->assertSame( 'Across platforms', Tile_Source_Registry::group_label( 'cross_platform' ) );
		$this->assertSame( 'something_else', Tile_Source_Registry::group_label( 'something_else' ) );
	}

	/**
	 * The group label filter names add-on groups, and bad entries are ignored.
	 */
	public function test_group_label_filter_applies(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_group_labels'] = static function ( $labels ) {
			$labels['affiliatewp'] = 'AffiliateWP';
			$labels['meta_ads']    = '  Meta Ads  ';
			$labels['anomalies']   = '';
			$labels['broken']      = array( 'x' );
			$labels['clarity']     = 'Clarity (renamed)';
			return $labels;
		};

		$this->assertSame( 'AffiliateWP', Tile_Source_Registry::group_label( 'affiliatewp' ) );
		$this->assertSame( 'Meta Ads', Tile_Source_Registry::group_label( 'meta_ads' ) );
		$this->assertSame( 'anomalies', Tile_Source_Registry::group_label( 'anomalies' ), 'An empty label falls back to the slug.' );
		$this->assertSame( 'broken', Tile_Source_Registry::group_label( 'broken' ), 'A non-string label is ignored.' );
		$this->assertSame( 'Clarity (renamed)', Tile_Source_Registry::group_label( 'clarity' ) );
	}

	/**
	 * A filter that returns something other than an array leaves labels alone.
	 */
	public function test_group_label_filter_non_array_ignored(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_group_labels'] = static function () {
			return 'nope';
		};

		$this->assertSame( 'Microsoft Clarity', Tile_Source_Registry::group_label( 'clarity' ) );
	}
}
