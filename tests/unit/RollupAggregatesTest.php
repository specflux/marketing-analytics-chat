<?php
/**
 * Tests for the shareable summary: single figures only, saved answers only, honest states.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Tile_Payload;
use Specflux_Marketing_Analytics\Rollup\Rollup_Aggregates;
use Specflux_Marketing_Analytics\Tests\Rollup_Fixtures;

require_once dirname( __DIR__ ) . '/rollup-fixtures.php';

/**
 * Rollup_Aggregates tests.
 */
class RollupAggregatesTest extends TestCase {

	use Rollup_Fixtures;

	protected function setUp(): void {
		$this->fixtures_up();
	}

	protected function tearDown(): void {
		$this->fixtures_down();
	}

	public function test_only_kpi_tiles_are_included_and_each_carries_the_listed_fields(): void {
		$id = $this->make_dashboard(
			array(
				array( 'id' => 'k1', 'shape' => 'kpi', 'title' => 'Revenue' ),
				array( 'id' => 'tr', 'shape' => 'trend', 'title' => 'Orders per day' ),
				array( 'id' => 'ba', 'shape' => 'bar', 'title' => 'Sources' ),
				array( 'id' => 'fu', 'shape' => 'funnel', 'title' => 'Funnel' ),
				array( 'id' => 'ta', 'shape' => 'table', 'title' => 'Customers' ),
			)
		);
		$this->warm_tile( $id, 'k1', Tile_Payload::kpi( 1500, 'USD', 1000, array( array( 'date' => '2026-12-01', 'value' => 5 ) ) ) );
		$this->warm_tile( $id, 'ta', Tile_Payload::table( array( array( 'key' => 'n', 'label' => 'N', 'type' => 'text' ) ), array( array( 'n' => 'Private Person' ) ) ) );

		$out = ( new Rollup_Aggregates() )->build( array( $id ) );

		$this->assertCount( 1, $out['dashboards'] );
		$tiles = $out['dashboards'][0]['tiles'];
		$this->assertCount( 1, $tiles );
		$this->assertSame(
			array( 'id', 'title', 'shape', 'state', 'value', 'previous', 'delta_pct', 'unit', 'period', 'updated_at' ),
			array_keys( $tiles[0] ),
			'no series, no notes, nothing else'
		);
		$this->assertSame( 50.0, $tiles[0]['delta_pct'] );
		$this->assertSame( array( 'label', 'start', 'end' ), array_keys( $tiles[0]['period'] ) );
		$this->assertStringNotContainsString( 'Private Person', (string) wp_json_encode( $out ) );
	}

	public function test_nothing_is_run_and_an_unsaved_tile_is_reported_as_missing_not_zero(): void {
		$id  = $this->make_dashboard( array( array( 'id' => 'k1', 'shape' => 'kpi', 'title' => 'Revenue' ) ) );
		$out = ( new Rollup_Aggregates() )->build( array( $id ) );

		$tile = $out['dashboards'][0]['tiles'][0];
		$this->assertSame( 0, $this->ability_runs );
		$this->assertSame( 'missing', $tile['state'] );
		$this->assertNull( $tile['value'] );
		$this->assertSame( 0, $tile['updated_at'] );
	}

	public function test_states_other_than_ok_carry_no_numbers_and_no_error_text(): void {
		$id = $this->make_dashboard(
			array(
				array( 'id' => 'a', 'shape' => 'kpi', 'title' => 'A', 'args' => array( 'm' => 'a' ) ),
				array( 'id' => 'b', 'shape' => 'kpi', 'title' => 'B', 'args' => array( 'm' => 'b' ) ),
				array( 'id' => 'c', 'shape' => 'kpi', 'title' => 'C', 'args' => array( 'm' => 'c' ) ),
			)
		);
		$this->warm_tile( $id, 'a', Tile_Payload::state( Tile_Payload::STATE_NO_DATA ) );
		$this->warm_tile( $id, 'b', Tile_Payload::state( Tile_Payload::STATE_ERROR, 'SQLSTATE[HY000] password=hunter2 for user jane@example.com', 'boom' ) );
		$this->warm_tile( $id, 'c', Tile_Payload::state( Tile_Payload::STATE_NOT_TRACKED ) );

		$out  = ( new Rollup_Aggregates() )->build( array( $id ) );
		$json = (string) wp_json_encode( $out );

		$this->assertSame( array( 'no_data', 'error', 'not_tracked' ), array_column( $out['dashboards'][0]['tiles'], 'state' ) );
		$this->assertSame( array( null, null, null ), array_column( $out['dashboards'][0]['tiles'], 'value' ) );
		$this->assertStringNotContainsString( 'hunter2', $json );
		$this->assertStringNotContainsString( 'SQLSTATE', $json );
		$this->assertStringNotContainsString( 'jane@example.com', $json );
	}

	public function test_previous_is_hidden_when_the_dashboard_compare_is_off(): void {
		$id    = $this->make_dashboard( array( array( 'id' => 'k1', 'shape' => 'kpi', 'title' => 'Revenue', 'compare' => false ) ) );
		$this->warm_tile( $id, 'k1', Tile_Payload::kpi( 10, '', 5 ) );
		$tile  = ( new Rollup_Aggregates() )->build( array( $id ) )['dashboards'][0]['tiles'][0];

		$this->assertNull( $tile['previous'] );
		$this->assertNull( $tile['delta_pct'] );
		$this->assertSame( 10.0, $tile['value'] );
	}

	public function test_a_formula_tile_is_worked_out_from_saved_inputs_without_running_anything(): void {
		$id = $this->make_dashboard(
			array(
				array( 'id' => 'rev', 'shape' => 'kpi', 'title' => 'Revenue', 'args' => array( 'm' => 'rev' ) ),
				array( 'id' => 'ord', 'shape' => 'kpi', 'title' => 'Orders', 'args' => array( 'm' => 'ord' ) ),
				array(
					'id'     => 'aov',
					'source' => 'formula',
					'shape'  => 'kpi',
					'title'  => 'Order value',
					'args'   => array(
						'expression' => 'a / b',
						'unit'       => 'auto',
						'inputs'     => array(
							'a' => 'rev',
							'b' => 'ord',
						),
					),
				),
			)
		);
		$this->warm_tile( $id, 'rev', Tile_Payload::kpi( 1000, 'USD', 800 ) );
		$this->warm_tile( $id, 'ord', Tile_Payload::kpi( 20, '', 20 ) );

		$tiles = ( new Rollup_Aggregates() )->build( array( $id ) )['dashboards'][0]['tiles'];

		$this->assertSame( 0, $this->ability_runs );
		$this->assertSame( 'aov', $tiles[2]['id'] );
		$this->assertSame( 'ok', $tiles[2]['state'] );
		$this->assertSame( 50.0, $tiles[2]['value'] );
	}

	public function test_a_formula_with_an_unsaved_input_is_not_a_number(): void {
		$id = $this->make_dashboard(
			array(
				array( 'id' => 'rev', 'shape' => 'kpi', 'title' => 'Revenue' ),
				array(
					'id'     => 'dbl',
					'source' => 'formula',
					'shape'  => 'kpi',
					'title'  => 'Double',
					'args'   => array(
						'expression' => 'a * 2',
						'unit'       => 'auto',
						'inputs'     => array( 'a' => 'rev' ),
					),
				),
			)
		);

		$tile = ( new Rollup_Aggregates() )->build( array( $id ) )['dashboards'][0]['tiles'][1];

		$this->assertNotSame( 'ok', $tile['state'] );
		$this->assertNull( $tile['value'] );
		$this->assertSame( 0, $this->ability_runs );
	}

	public function test_unknown_and_deleted_dashboards_are_skipped_and_null_means_every_dashboard(): void {
		$one = $this->make_dashboard( array( array( 'id' => 'k1', 'shape' => 'kpi', 'title' => 'A' ) ), 'One' );
		$two = $this->make_dashboard( array( array( 'id' => 'k2', 'shape' => 'kpi', 'title' => 'B' ) ), 'Two' );
		$agg = new Rollup_Aggregates();

		$this->assertCount( 1, $agg->build( array( $one, 99999 ) )['dashboards'] );
		$this->assertCount( 2, $agg->build( null )['dashboards'] );
		$this->assertSame( array(), $agg->build( array() )['dashboards'] );
		$this->assertSame( array( $one, $two ), array_column( $agg->build( null )['dashboards'], 'id' ) );
	}

	public function test_a_dashboard_without_single_figures_is_left_out_and_the_tile_count_is_capped(): void {
		$charts = $this->make_dashboard( array( array( 'id' => 'tr', 'shape' => 'trend', 'title' => 'Only a chart' ) ), 'Charts' );
		$tiles  = array();
		for ( $i = 1; $i <= 70; $i++ ) {
			$tiles[] = array( 'id' => 'k' . $i, 'shape' => 'kpi', 'title' => 'T' . $i );
		}
		$big = $this->make_dashboard( $tiles, 'Big' );

		$out = ( new Rollup_Aggregates() )->build( array( $charts, $big ) );

		$this->assertCount( 1, $out['dashboards'] );
		$this->assertCount( Rollup_Aggregates::MAX_TILES, $out['dashboards'][0]['tiles'] );
	}

	public function test_title_falls_back_to_the_source_label(): void {
		$id = $this->make_dashboard( array( array( 'id' => 'k1', 'shape' => 'kpi', 'title' => '' ) ) );

		$this->assertSame( 'Fixture count', ( new Rollup_Aggregates() )->build( array( $id ) )['dashboards'][0]['tiles'][0]['title'] );
	}

	public function test_an_old_saved_answer_keeps_its_own_time(): void {
		$id = $this->make_dashboard( array( array( 'id' => 'k1', 'shape' => 'kpi', 'title' => 'Revenue' ) ) );
		$this->warm_tile( $id, 'k1', Tile_Payload::kpi( 5, '' ), 7200 );

		$tile = ( new Rollup_Aggregates() )->build( array( $id ) )['dashboards'][0]['tiles'][0];

		$this->assertEqualsWithDelta( time() - 7200, $tile['updated_at'], 5 );
	}
}
