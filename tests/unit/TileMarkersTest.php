<?php
/**
 * Tests for trend tile markers: the filter contract, cleaning and the tile loader.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Tile_Markers;
use Specflux_Marketing_Analytics\Dashboard\Tile_Payload;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;

/**
 * Tile markers test class.
 */
class TileMarkersTest extends TestCase {

	/**
	 * Clear the test filter.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_markers'] );
		parent::tearDown();
	}

	/**
	 * A 5-day ok trend payload.
	 *
	 * @return array
	 */
	private function trend(): array {
		$payload = Tile_Payload::trend(
			array(
				array( 'date' => '2026-12-01', 'value' => 10 ),
				array( 'date' => '2026-12-02', 'value' => 12 ),
				array( 'date' => '2026-12-03', 'value' => 2 ),
				array( 'date' => '2026-12-04', 'value' => 11 ),
				array( 'date' => '2026-12-05', 'value' => 13 ),
			)
		);
		$payload['shape'] = 'trend';

		return $payload;
	}

	/**
	 * Without a filter callback a trend carries no `markers` key at all.
	 */
	public function test_no_markers_by_default(): void {
		$out = Tile_Markers::attach( $this->trend(), array( 'source' => 'ga4_sessions' ) );

		$this->assertArrayNotHasKey( 'markers', $out );
		$this->assertSame( $this->trend()['series'], $out['series'] );
	}

	/**
	 * The filter gets the source id, the metric, the definition and the payload.
	 */
	public function test_filter_receives_source_metric_definition_and_payload(): void {
		$seen = array();
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_markers'] = static function ( $markers, $source, $metric, $definition, $payload ) use ( &$seen ) {
			$seen = compact( 'markers', 'source', 'metric', 'definition', 'payload' );

			return array( array( 'date' => '2026-12-03', 'label' => 'Drop in sessions', 'severity' => 'high' ) );
		};

		$definition = array(
			'source' => 'ga4_sessions',
			'range'  => array( 'start' => '2026-12-01', 'end' => '2026-12-05' ),
		);
		$out        = Tile_Markers::attach( $this->trend(), $definition );

		$this->assertSame( array(), $seen['markers'] );
		$this->assertSame( 'ga4_sessions', $seen['source'] );
		$this->assertSame( 'sessions', $seen['metric'], 'The source declares the metric it reads.' );
		$this->assertSame( $definition, $seen['definition'] );
		$this->assertSame( 5, count( $seen['payload']['series'] ) );
		$this->assertSame(
			array( array( 'date' => '2026-12-03', 'label' => 'Drop in sessions', 'severity' => 'high' ) ),
			$out['markers']
		);
	}

	/**
	 * Only ok trend payloads are offered to the filter.
	 */
	public function test_only_ok_trends_are_offered(): void {
		$calls = 0;
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_markers'] = static function () use ( &$calls ) {
			++$calls;

			return array( array( 'date' => '2026-12-03', 'label' => 'x', 'severity' => 'low' ) );
		};

		$kpi          = Tile_Payload::kpi( 5 );
		$kpi['shape'] = 'kpi';
		$error        = Tile_Payload::state( Tile_Payload::STATE_ERROR, 'boom' );
		$empty        = Tile_Payload::state( Tile_Payload::STATE_NO_DATA );

		foreach ( array( $kpi, $error, $empty ) as $payload ) {
			$out = Tile_Markers::attach( $payload, array( 'source' => 'ga4_sessions' ) );
			$this->assertArrayNotHasKey( 'markers', $out );
		}
		$this->assertSame( 0, $calls );
	}

	/**
	 * A marker must sit on a date the series has; anything else is dropped, never moved.
	 */
	public function test_markers_outside_the_series_are_dropped(): void {
		$series = $this->trend()['series'];

		$out = Tile_Markers::sanitize(
			array(
				array( 'date' => '2026-12-04', 'label' => 'In range', 'severity' => 'low' ),
				array( 'date' => '2026-11-20', 'label' => 'Before the range', 'severity' => 'high' ),
				array( 'date' => '2026-12-09', 'label' => 'After the range', 'severity' => 'high' ),
				array( 'date' => '2026-12-04 10:00:00', 'label' => 'Not a plain date', 'severity' => 'high' ),
			),
			$series
		);

		$this->assertCount( 1, $out );
		$this->assertSame( 'In range', $out[0]['label'] );
	}

	/**
	 * Cleaning: bad shapes, empty labels, tags, long labels, unknown severities, duplicates and the cap.
	 */
	public function test_sanitize_cleans_the_list(): void {
		$series = $this->trend()['series'];

		$this->assertSame( array(), Tile_Markers::sanitize( 'nonsense', $series ) );
		$this->assertSame( array(), Tile_Markers::sanitize( null, $series ) );
		$this->assertSame( array(), Tile_Markers::sanitize( array( 'a string', 7, array(), array( 'date' => '2026-12-01' ), array( 'label' => 'No date' ) ), $series ) );
		$this->assertSame( array(), Tile_Markers::sanitize( array( array( 'date' => '2026-12-01', 'label' => '   ' ) ), $series ), 'A blank label is no marker.' );
		$this->assertSame( array(), Tile_Markers::sanitize( array( array( 'date' => '2026-12-01', 'label' => array( 'x' ) ) ), $series ) );

		$out = Tile_Markers::sanitize(
			array(
				array( 'date' => '2026-12-01', 'label' => "  <b>Spike</b>\n in   sessions ", 'severity' => 'bogus' ),
				array( 'date' => '2026-12-01', 'label' => 'Spike in sessions', 'severity' => 'low' ),
				array( 'date' => '2026-12-02', 'label' => str_repeat( 'x', 300 ), 'severity' => 'low' ),
			),
			$series
		);
		$this->assertCount( 2, $out, 'The same date and label collapse into one, keeping the more severe.' );
		$this->assertSame( 'Spike in sessions', $out[0]['label'] );
		$this->assertSame( 'medium', $out[0]['severity'], 'An unknown severity becomes medium.' );
		$this->assertLessThanOrEqual( Tile_Markers::MAX_LABEL + 3, strlen( $out[1]['label'] ) );

		$many = array();
		foreach ( range( 1, 30 ) as $n ) {
			$many[] = array( 'date' => '2026-12-0' . ( 1 + ( $n % 5 ) ), 'label' => 'Event ' . $n, 'severity' => 1 === $n ? 'critical' : 'low' );
		}
		$out = Tile_Markers::sanitize( $many, $series );
		$this->assertCount( Tile_Markers::MAX_MARKERS, $out );
		$this->assertContains( 'Event 1', array_column( $out, 'label' ), 'The most severe survives the cap.' );
		$dates = array_column( $out, 'date' );
		$sorted = $dates;
		sort( $sorted );
		$this->assertSame( $sorted, $dates, 'Markers come back in date order.' );
	}

	/**
	 * A callback that throws, or returns junk, costs the tile its markers and nothing else.
	 */
	public function test_a_broken_filter_never_breaks_the_tile(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_markers'] = static function () {
			throw new \RuntimeException( 'add-on failed' );
		};
		$out = Tile_Markers::attach( $this->trend(), array( 'source' => 'ga4_sessions' ) );
		$this->assertArrayNotHasKey( 'markers', $out );
		$this->assertSame( 5, count( $out['series'] ) );

		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_markers'] = static function () {
			return 'junk';
		};
		$out = Tile_Markers::attach( $this->trend(), array( 'source' => 'ga4_sessions' ) );
		$this->assertArrayNotHasKey( 'markers', $out );
	}

	/**
	 * Stale markers on a payload are replaced, not kept (a cached payload never carries them).
	 */
	public function test_markers_already_on_the_payload_are_replaced(): void {
		$payload            = $this->trend();
		$payload['markers'] = array( array( 'date' => '2026-12-01', 'label' => 'Old', 'severity' => 'low' ) );

		$out = Tile_Markers::attach( $payload, array( 'source' => 'ga4_sessions' ) );

		$this->assertArrayNotHasKey( 'markers', $out );
	}

	/**
	 * The metric comes from the source, else the tile's own `metrics` argument, else empty.
	 */
	public function test_metric_for(): void {
		$this->assertSame( 'sessions', Tile_Markers::metric_for( array( 'source' => 'ga4_sessions' ) ) );
		$this->assertSame( 'activeUsers', Tile_Markers::metric_for( array( 'source' => 'ga4_users' ) ) );
		$this->assertSame( 'visitors', Tile_Markers::metric_for( array( 'source' => 'site_visitors' ) ) );
		$this->assertSame( 'clicks', Tile_Markers::metric_for( array( 'source' => 'bing_clicks' ) ) );
		$this->assertSame( 'call_clicks', Tile_Markers::metric_for( array( 'source' => 'gbp_call_clicks' ) ) );
		$this->assertSame( 'revenue', Tile_Markers::metric_for( array( 'source' => 'unknown_source', 'args' => array( 'metrics' => array( 'revenue', 'orders' ) ) ) ) );
		$this->assertSame( 'ctr', Tile_Markers::metric_for( array( 'source' => 'unknown_source', 'args' => array( 'metric' => 'ctr' ) ) ) );
		$this->assertSame( '', Tile_Markers::metric_for( array( 'source' => 'unknown_source' ) ) );
		$this->assertSame( '', Tile_Markers::metric_for( array() ) );

		$source = Tile_Source_Registry::get( 'forms_entries' );
		$this->assertSame( '', $source['metric'], 'A source that does not declare a metric reports an empty one.' );
	}

	/**
	 * The renderer reads the marker fields by these exact names (a guard against the PHP and JS drifting apart).
	 */
	public function test_renderer_uses_the_contract_field_names(): void {
		$js = file_get_contents( dirname( __DIR__, 2 ) . '/admin/js/tiles.js' );

		$this->assertStringContainsString( 'payload.markers', $js );
		$this->assertStringContainsString( 'm.date', $js );
		$this->assertStringContainsString( 'm.label', $js );
		$this->assertStringContainsString( 'm.severity', $js );
		foreach ( Tile_Markers::SEVERITIES as $severity ) {
			$this->assertStringContainsString( "severity_{$severity}", $js );
			$this->assertStringContainsString( ".smac-marker--{$severity}", file_get_contents( dirname( __DIR__, 2 ) . '/admin/css/aui-tiles.css' ) );
		}
	}

	/**
	 * Add-ons print their card through `specflux_mac_dashboard_top`, above the tile grid and only for a saved dashboard.
	 */
	public function test_the_dashboard_top_action_fires_above_the_tiles(): void {
		$view = file_get_contents( dirname( __DIR__, 2 ) . '/admin/views/partials/dashboard-builder.php' );

		$action = strpos( $view, "do_action( 'specflux_mac_dashboard_top', (int) \$specflux_mac_ctx['active'] )" );
		$tiles  = strpos( $view, 'id="smac-tiles"' );

		$this->assertNotFalse( $action );
		$this->assertNotFalse( $tiles );
		$this->assertLessThan( $tiles, $action );
		$this->assertSame( 1, substr_count( $view, "'specflux_mac_dashboard_top'" ) );
	}
}
