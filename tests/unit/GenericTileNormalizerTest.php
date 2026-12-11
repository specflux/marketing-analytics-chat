<?php
/**
 * Tests for the generic fallback normalizer used for pinned answers with no adapter.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Generic_Tile_Normalizer;

/**
 * Generic tile normalizer test class.
 */
class GenericTileNormalizerTest extends TestCase {

	/**
	 * A list of objects becomes a table.
	 */
	public function test_list_of_objects_becomes_a_table(): void {
		$payload = Generic_Tile_Normalizer::normalize(
			array(
				array( 'page' => '/a', 'views' => 10 ),
				array( 'page' => '/b', 'views' => 4 ),
			),
			'table'
		);

		$this->assertSame( 'table', $payload['shape'] );
		$this->assertSame( array( 'page', 'views' ), array_column( $payload['columns'], 'key' ) );
		$this->assertSame( array( 'text', 'number' ), array_column( $payload['columns'], 'type' ) );
		$this->assertCount( 2, $payload['rows'] );
	}

	/**
	 * The list may sit under a conventional key next to other fields.
	 */
	public function test_list_under_a_conventional_key(): void {
		$payload = Generic_Tile_Normalizer::normalize( array( 'period' => 'x', 'items' => array( array( 'k' => 'a', 'n' => 1 ) ) ), 'table' );

		$this->assertSame( 'table', $payload['shape'] );
		$this->assertSame( 'a', $payload['rows'][0]['k'] );
	}

	/**
	 * The longest list wins when there is no conventional key.
	 */
	public function test_longest_list_wins(): void {
		$payload = Generic_Tile_Normalizer::normalize(
			array(
				'small' => array( array( 'a' => 1 ) ),
				'big'   => array( array( 'b' => 1 ), array( 'b' => 2 ), array( 'b' => 3 ) ),
			),
			'table'
		);

		$this->assertSame( 'b', $payload['columns'][0]['key'] );
		$this->assertCount( 3, $payload['rows'] );
	}

	/**
	 * Table rows are capped at 25.
	 */
	public function test_table_cap(): void {
		$rows = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$rows[] = array( 'n' => $i );
		}

		$payload = Generic_Tile_Normalizer::normalize( $rows, 'table' );

		$this->assertCount( 25, $payload['rows'] );
		$this->assertTrue( $payload['truncated'] );
	}

	/**
	 * A single number becomes a kpi, including a lone numeric field of an object.
	 */
	public function test_single_number_becomes_a_kpi(): void {
		$this->assertSame( 42, Generic_Tile_Normalizer::normalize( 42, 'kpi' )['value'] );
		$this->assertSame( 3.5, Generic_Tile_Normalizer::normalize( array( 'label' => 'Score', 'score' => 3.5 ), 'kpi' )['value'] );
		$this->assertSame( 0, Generic_Tile_Normalizer::normalize( 0, 'kpi' )['value'], 'A number that arrived as 0 is real.' );
	}

	/**
	 * Ambiguous or missing figures are not guessed at.
	 */
	public function test_unfit_results_are_a_state_not_a_guess(): void {
		foreach ( array(
			'two numbers'     => array( array( 'a' => 1, 'b' => 2 ), 'kpi' ),
			'text'            => array( 'hello', 'kpi' ),
			'numeric string'  => array( '2026', 'kpi' ),
			'false'           => array( false, 'kpi' ),
			'null'            => array( null, 'table' ),
			'no list'         => array( array( 'a' => 1 ), 'table' ),
			'trend unsupported' => array( array( array( 'a' => 1 ) ), 'trend' ),
			'funnel unsupported' => array( array( array( 'a' => 1 ) ), 'funnel' ),
		) as $name => $case ) {
			$payload = Generic_Tile_Normalizer::normalize( $case[0], $case[1] );

			$this->assertSame( 'no_data', $payload['state'], $name );
			$this->assertSame( 'unsupported_shape', $payload['reason'], $name );
		}
	}

	/**
	 * A bar takes the first text column for labels and the first numeric column for values.
	 */
	public function test_bar_from_rows(): void {
		$payload = Generic_Tile_Normalizer::normalize( array( array( 'name' => 'A', 'n' => 5 ), array( 'name' => 'B', 'n' => 2 ) ), 'bar' );

		$this->assertSame( array( 'A', 'B' ), $payload['labels'] );
		$this->assertSame( array( 5, 2 ), $payload['values'] );

		$no_numbers = Generic_Tile_Normalizer::normalize( array( array( 'name' => 'A', 'other' => 'x' ) ), 'bar' );
		$this->assertSame( 'no_data', $no_numbers['state'] );
	}

	/**
	 * A text column stays text even when it is full of digits, so it never becomes a bar value.
	 */
	public function test_digit_strings_are_text(): void {
		$payload = Generic_Tile_Normalizer::normalize( array( array( 'id' => '10', 'label' => 'x' ) ), 'table' );

		$this->assertSame( 'text', $payload['columns'][0]['type'] );
	}
}
