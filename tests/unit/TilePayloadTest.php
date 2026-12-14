<?php
/**
 * Tests for the Tile_Payload builders and typed states.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Tile_Payload;

/**
 * Tile payload test class.
 */
class TilePayloadTest extends TestCase {

	/**
	 * A kpi carries value, unit, previous, delta and series.
	 */
	public function test_kpi_payload(): void {
		$payload = Tile_Payload::kpi( '1200', 'USD', 1000, array( array( 'date' => '2026-12-02', 'value' => 5 ), array( 'date' => '2026-12-01', 'value' => 3 ) ), 'Note' );

		$this->assertSame( 'ok', $payload['state'] );
		$this->assertSame( 'kpi', $payload['shape'] );
		$this->assertSame( 1200, $payload['value'] );
		$this->assertSame( 'USD', $payload['unit'] );
		$this->assertSame( 1000, $payload['previous'] );
		$this->assertSame( 20.0, $payload['delta_pct'] );
		$this->assertSame( '2026-12-01', $payload['series'][0]['date'], 'Series is sorted oldest first.' );
		$this->assertSame( 'Note', $payload['note'] );
	}

	/**
	 * A missing or non-numeric value is a no-data state, never a zero.
	 *
	 * @dataProvider missing_values
	 *
	 * @param mixed $value Raw value.
	 */
	public function test_kpi_without_a_number_is_no_data( $value ): void {
		$payload = Tile_Payload::kpi( $value );

		$this->assertSame( 'no_data', $payload['state'] );
		$this->assertArrayNotHasKey( 'value', $payload );
	}

	/**
	 * Values that must never become 0.
	 *
	 * @return array
	 */
	public static function missing_values(): array {
		return array(
			'null'         => array( null ),
			'empty string' => array( '' ),
			'text'         => array( 'n/a' ),
			'array'        => array( array() ),
			'nan'          => array( NAN ),
			'infinity'     => array( INF ),
		);
	}

	/**
	 * A real zero stays a zero.
	 */
	public function test_real_zero_is_kept(): void {
		$payload = Tile_Payload::kpi( 0, '', 0 );

		$this->assertSame( 'ok', $payload['state'] );
		$this->assertSame( 0, $payload['value'] );
		$this->assertNull( $payload['delta_pct'], 'Delta against a previous value of 0 is undefined, not 0 or infinite.' );
	}

	/**
	 * Delta is empty when there is no previous value.
	 */
	public function test_kpi_without_previous_has_no_delta(): void {
		$payload = Tile_Payload::kpi( 10 );

		$this->assertNull( $payload['previous'] );
		$this->assertNull( $payload['delta_pct'] );
		$this->assertSame( array(), $payload['series'] );
	}

	/**
	 * A trend sorts, keeps the comparison and drops points without a number.
	 */
	public function test_trend_payload_drops_missing_points(): void {
		$payload = Tile_Payload::trend(
			array(
				array( 'date' => '2026-12-03', 'value' => '7' ),
				array( 'date' => '2026-12-01', 'value' => 5 ),
				array( 'date' => '2026-12-02', 'value' => null ),
				array( 'value' => 9 ),
			),
			array( array( 'date' => '2026-11-30', 'value' => 4 ) ),
			'visits'
		);

		$this->assertSame( 'trend', $payload['shape'] );
		$this->assertSame(
			array(
				array( 'date' => '2026-12-01', 'value' => 5 ),
				array( 'date' => '2026-12-03', 'value' => 7 ),
			),
			$payload['series'],
			'The missing day is left out rather than zero-filled.'
		);
		$this->assertSame( array( array( 'date' => '2026-11-30', 'value' => 4 ) ), $payload['comparison'] );
		$this->assertSame( 'visits', $payload['unit'] );
	}

	/**
	 * A trend with nothing usable is no data; no comparison is null.
	 */
	public function test_trend_states_and_null_comparison(): void {
		$this->assertSame( 'no_data', Tile_Payload::trend( array() )['state'] );
		$this->assertSame( 'no_data', Tile_Payload::trend( array( array( 'date' => '2026-12-01', 'value' => '' ) ) )['state'] );
		$this->assertNull( Tile_Payload::trend( array( array( 'date' => '2026-12-01', 'value' => 1 ) ) )['comparison'] );
	}

	/**
	 * A table keeps only declared columns, nulls non-scalars and counts rows.
	 */
	public function test_table_payload(): void {
		$payload = Tile_Payload::table(
			array(
				array( 'key' => 'name', 'label' => 'Name', 'type' => 'text' ),
				array( 'key' => 'views', 'label' => 'Views', 'type' => 'bogus' ),
			),
			array(
				array( 'name' => 'A', 'views' => 3, 'extra' => 'dropped' ),
				array( 'name' => array( 'nested' ), 'views' => null ),
				'not a row',
			)
		);

		$this->assertSame( 'table', $payload['shape'] );
		$this->assertSame( 'text', $payload['columns'][1]['type'], 'An unknown column type becomes text.' );
		$this->assertSame( array( 'name' => 'A', 'views' => 3 ), $payload['rows'][0] );
		$this->assertSame( array( 'name' => null, 'views' => null ), $payload['rows'][1], 'Missing cells stay null.' );
		$this->assertSame( 2, $payload['total_rows'] );
		$this->assertFalse( $payload['truncated'] );
	}

	/**
	 * Tables are capped at 25 rows and say so.
	 */
	public function test_table_row_cap(): void {
		$rows = array();
		for ( $i = 1; $i <= 40; $i++ ) {
			$rows[] = array( 'n' => $i );
		}

		$payload = Tile_Payload::table( array( array( 'key' => 'n', 'label' => 'N', 'type' => 'number' ) ), $rows );

		$this->assertCount( 25, $payload['rows'] );
		$this->assertSame( 40, $payload['total_rows'] );
		$this->assertTrue( $payload['truncated'] );
		$this->assertSame( 25, $payload['rows'][24]['n'], 'The first 25 rows are kept in order.' );
	}

	/**
	 * A table with no rows or no columns is no data.
	 */
	public function test_empty_table_is_no_data(): void {
		$columns = array( array( 'key' => 'n', 'label' => 'N', 'type' => 'number' ) );

		$this->assertSame( 'no_data', Tile_Payload::table( $columns, array() )['state'] );
		$this->assertSame( 'no_data', Tile_Payload::table( array(), array( array( 'n' => 1 ) ) )['state'] );
	}

	/**
	 * Bars pair labels with values and drop pairs without a number.
	 */
	public function test_bar_payload_drops_incomplete_pairs(): void {
		$payload = Tile_Payload::bar( array( 'A', 'B', '', 'D' ), array( 5, null, 3, '8' ), 'USD' );

		$this->assertSame( 'bar', $payload['shape'] );
		$this->assertSame( array( 'A', 'D' ), $payload['labels'] );
		$this->assertSame( array( 5, 8 ), $payload['values'] );
		$this->assertSame( 'USD', $payload['unit'] );
	}

	/**
	 * Bars are capped at 25 and an empty bar is no data.
	 */
	public function test_bar_cap_and_empty(): void {
		$labels = array();
		$values = array();
		for ( $i = 1; $i <= 30; $i++ ) {
			$labels[] = 'L' . $i;
			$values[] = $i;
		}

		$this->assertCount( 25, Tile_Payload::bar( $labels, $values )['labels'] );
		$this->assertSame( 'no_data', Tile_Payload::bar( array(), array() )['state'] );
		$this->assertSame( 'no_data', Tile_Payload::bar( array( 'A' ), array( null ) )['state'] );
	}

	/**
	 * A funnel carries its basis and the step-to-step rate.
	 */
	public function test_funnel_payload(): void {
		$payload = Tile_Payload::funnel(
			array(
				array( 'label' => 'Views', 'value' => 200 ),
				array( 'label' => 'Cart', 'value' => '50' ),
				array( 'label' => 'Bought', 'value' => 10 ),
			),
			'ga4_ecommerce_events'
		);

		$this->assertSame( 'funnel', $payload['shape'] );
		$this->assertSame( 'ga4_ecommerce_events', $payload['basis'] );
		$this->assertNull( $payload['stages'][0]['rate_from_previous'] );
		$this->assertSame( 25.0, $payload['stages'][1]['rate_from_previous'] );
		$this->assertSame( 20.0, $payload['stages'][2]['rate_from_previous'] );
	}

	/**
	 * A funnel without a basis is refused, never drawn.
	 *
	 * @dataProvider missing_bases
	 *
	 * @param mixed $basis Basis.
	 */
	public function test_funnel_without_basis_is_an_error( $basis ): void {
		$payload = Tile_Payload::funnel( array( array( 'label' => 'A', 'value' => 5 ), array( 'label' => 'B', 'value' => 2 ) ), $basis );

		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'missing_basis', $payload['reason'] );
	}

	/**
	 * Bases that are not a usable string.
	 *
	 * @return array
	 */
	public static function missing_bases(): array {
		return array(
			'empty' => array( '' ),
			'null'  => array( null ),
			'array' => array( array( 'x' ) ),
		);
	}

	/**
	 * Stages without a number are left out, not shown as 0; fewer than two stages is no data.
	 */
	public function test_funnel_never_zero_fills(): void {
		$payload = Tile_Payload::funnel(
			array(
				array( 'label' => 'Views', 'value' => 100 ),
				array( 'label' => 'Cart', 'value' => null ),
				array( 'label' => 'Bought', 'value' => 4 ),
			),
			'ga4_ecommerce_events'
		);

		$this->assertSame( array( 'Views', 'Bought' ), array_column( $payload['stages'], 'label' ) );

		$single = Tile_Payload::funnel( array( array( 'label' => 'Views', 'value' => 100 ), array( 'label' => 'Cart', 'value' => '' ) ), 'x' );
		$this->assertSame( 'no_data', $single['state'] );
		$this->assertSame( 'too_few_stages', $single['reason'] );
	}

	/**
	 * Typed states carry a message and reason and fall back to an error for unknown types.
	 */
	public function test_state_types(): void {
		foreach ( Tile_Payload::STATES as $type ) {
			$state = Tile_Payload::state( $type, '', 'why' );
			$this->assertSame( $type, $state['state'] );
			$this->assertNotSame( '', $state['message'], 'Every state has a default message.' );
			$this->assertSame( 'why', $state['reason'] );
			$this->assertTrue( Tile_Payload::is_state( $state ) );
		}

		$this->assertSame( 'error', Tile_Payload::state( 'made_up' )['state'] );
		$this->assertSame( 'Custom', Tile_Payload::state( 'no_data', 'Custom' )['message'] );
		$this->assertFalse( Tile_Payload::is_state( Tile_Payload::kpi( 1 ) ) );
		$this->assertFalse( Tile_Payload::is_state( 'nope' ) );
	}

	/**
	 * Shape names are exactly the five the roadmap allows.
	 */
	public function test_shapes(): void {
		$this->assertSame( array( 'kpi', 'trend', 'table', 'bar', 'funnel' ), Tile_Payload::SHAPES );
		$this->assertTrue( Tile_Payload::is_shape( 'bar' ) );
		$this->assertFalse( Tile_Payload::is_shape( 'pie' ) );
		$this->assertFalse( Tile_Payload::is_shape( null ) );
	}
}
