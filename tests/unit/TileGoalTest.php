<?php
/**
 * Tests for KPI tile targets: sanitizing, progress, status and pace.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Tile_Goal;
use Specflux_Marketing_Analytics\Dashboard\Tile_Payload;
use WP_Error;

/**
 * Tile goal test class.
 */
class TileGoalTest extends TestCase {

	/**
	 * A fixed "now": 12 December 2026, noon.
	 *
	 * @return \DateTimeImmutable
	 */
	private function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( '2026-12-12 12:00:00', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Target sanitizing: values, direction, basis, and what is refused.
	 */
	public function test_sanitize(): void {
		$this->assertNull( Tile_Goal::sanitize( null ) );
		$this->assertNull( Tile_Goal::sanitize( array() ) );
		$this->assertNull( Tile_Goal::sanitize( array( 'value' => '' ) ) );
		$this->assertNull( Tile_Goal::sanitize( array( 'value' => null ) ) );
		$this->assertNull( Tile_Goal::sanitize( 'nonsense' ) );

		$this->assertSame(
			array( 'value' => 1500.0, 'direction' => 'higher', 'basis' => 'total' ),
			Tile_Goal::sanitize( array( 'value' => '1,500' ) ),
			'Commas and spaces are removed; defaults are higher and total.'
		);
		$this->assertSame(
			array( 'value' => 2.5, 'direction' => 'lower', 'basis' => 'rate' ),
			Tile_Goal::sanitize( (object) array( 'value' => 2.5, 'direction' => 'lower', 'basis' => 'rate' ) )
		);
		$this->assertSame( 'higher', Tile_Goal::sanitize( array( 'value' => 5, 'direction' => 'sideways' ) )['direction'] );
		$this->assertSame( 'total', Tile_Goal::sanitize( array( 'value' => 5, 'basis' => '<script>' ) )['basis'] );

		foreach ( array( 0, '0', -5, 'abc', '12abc', INF, NAN, 2.0e15, array( 1 ), '1e400' ) as $bad ) {
			$out = Tile_Goal::sanitize( array( 'value' => $bad ) );
			$this->assertInstanceOf( WP_Error::class, $out, 'Refused: ' . wp_json_encode( $bad ) );
			$this->assertSame( 'tile_invalid_target', $out->get_error_code() );
		}
	}

	/**
	 * A rolling window is complete, so there is no pace; progress is against the whole target.
	 */
	public function test_rolling_window_has_no_pace(): void {
		$def = array(
			'range'        => array( 'start' => '2026-11-13', 'end' => '2026-12-12' ),
			'range_preset' => '30d',
			'target'       => array( 'value' => 2000, 'direction' => 'higher', 'basis' => 'total' ),
		);

		$out = Tile_Goal::attach( Tile_Payload::kpi( 1440, 'USD' ) + array( 'shape' => 'kpi' ), $def, $this->now() );

		$this->assertNull( $out['goal']['pace'] );
		$this->assertSame( 72.0, $out['goal']['percent'] );
		$this->assertSame( 'missed', $out['goal']['status'], '72% of the target, period complete.' );
	}

	/**
	 * Pace is pro-rata for a month still going: target x day / days in the month.
	 */
	public function test_pace_month_to_date(): void {
		$def = array(
			'range'        => array( 'start' => '2026-12-01', 'end' => '2026-12-12' ),
			'range_preset' => 'mtd',
			'target'       => array( 'value' => 3100, 'direction' => 'higher', 'basis' => 'total' ),
		);
		$kpi = static function ( $value ) {
			return Tile_Payload::kpi( $value, 'USD' );
		};

		$period = Tile_Goal::period( $def, $this->now() );
		$this->assertSame( array( 'day' => 12, 'days' => 31 ), $period );

		// Expected so far: 3100 x 12 / 31 = 1200.
		$ahead = Tile_Goal::attach( $kpi( 1300 ), $def, $this->now() )['goal'];
		$this->assertEqualsWithDelta( 1200.0, $ahead['pace']['expected'], 0.0001 );
		$this->assertSame( 'ahead', $ahead['status'] );
		$this->assertSame( 12, $ahead['pace']['day'] );
		$this->assertSame( 31, $ahead['pace']['days'] );

		$this->assertSame( 'ahead', Tile_Goal::attach( $kpi( 1200 ), $def, $this->now() )['goal']['status'], 'Exactly on pace counts as ahead.' );
		$this->assertSame( 'near', Tile_Goal::attach( $kpi( 1100 ), $def, $this->now() )['goal']['status'], '92% of expected pace is close.' );
		$this->assertSame( 'behind', Tile_Goal::attach( $kpi( 900 ), $def, $this->now() )['goal']['status'] );
		$this->assertSame( 'met', Tile_Goal::attach( $kpi( 3100 ), $def, $this->now() )['goal']['status'] );
	}

	/**
	 * A rate or average is judged against the target as it is, never pro-rata.
	 */
	public function test_rate_basis_has_no_pace(): void {
		$def = array(
			'range'        => array( 'start' => '2026-12-01', 'end' => '2026-12-12' ),
			'range_preset' => 'mtd',
			'target'       => array( 'value' => 3, 'direction' => 'higher', 'basis' => 'rate' ),
		);

		$out = Tile_Goal::attach( Tile_Payload::kpi( 2.8, '%' ), $def, $this->now() )['goal'];

		$this->assertNull( $out['pace'] );
		$this->assertSame( 'near', $out['status'] );
		$this->assertSame( 'missed', Tile_Goal::attach( Tile_Payload::kpi( 1.0, '%' ), $def, $this->now() )['goal']['status'] );
	}

	/**
	 * Lower is better: under the pace is good, over the whole target is missed.
	 */
	public function test_lower_is_better(): void {
		$def = array(
			'range'        => array( 'start' => '2026-12-01', 'end' => '2026-12-12' ),
			'range_preset' => 'mtd',
			'target'       => array( 'value' => 3100, 'direction' => 'lower', 'basis' => 'total' ),
		);

		$this->assertSame( 'ahead', Tile_Goal::attach( Tile_Payload::kpi( 1000, 'USD' ), $def, $this->now() )['goal']['status'] );
		$this->assertSame( 'near', Tile_Goal::attach( Tile_Payload::kpi( 1300, 'USD' ), $def, $this->now() )['goal']['status'] );
		$this->assertSame( 'behind', Tile_Goal::attach( Tile_Payload::kpi( 2000, 'USD' ), $def, $this->now() )['goal']['status'] );
		$this->assertSame( 'missed', Tile_Goal::attach( Tile_Payload::kpi( 3200, 'USD' ), $def, $this->now() )['goal']['status'], 'Already over the limit.' );

		$rate = $def;
		$rate['target']['basis'] = 'rate';
		$this->assertSame( 'met', Tile_Goal::attach( Tile_Payload::kpi( 3000, 'USD' ), $rate, $this->now() )['goal']['status'] );
	}

	/**
	 * Custom ranges: pace only when the range ends in the future.
	 */
	public function test_custom_range_pace(): void {
		$future = array(
			'range'        => array( 'start' => '2026-12-01', 'end' => '2026-12-20' ),
			'range_preset' => 'custom',
			'target'       => array( 'value' => 200, 'direction' => 'higher', 'basis' => 'total' ),
		);
		$this->assertSame( array( 'day' => 12, 'days' => 20 ), Tile_Goal::period( $future, $this->now() ) );

		$past = $future;
		$past['range']['end'] = '2026-12-10';
		$this->assertNull( Tile_Goal::period( $past, $this->now() ) );

		$not_started = $future;
		$not_started['range']['start'] = '2026-12-15';
		$this->assertNull( Tile_Goal::period( $not_started, $this->now() ), 'A range that has not begun has no pace.' );

		$this->assertNull( Tile_Goal::period( array( 'range' => array( 'start' => 'nope', 'end' => 'nope' ), 'range_preset' => 'custom' ), $this->now() ) );
	}

	/**
	 * The last day of the month is a complete period.
	 */
	public function test_last_day_of_month_is_complete(): void {
		$def = array(
			'range'        => array( 'start' => '2026-12-01', 'end' => '2026-12-31' ),
			'range_preset' => 'mtd',
		);

		$this->assertNull( Tile_Goal::period( $def, new \DateTimeImmutable( '2026-12-31 09:00:00', new \DateTimeZone( 'UTC' ) ) ) );
	}

	/**
	 * Only an ok KPI with a figure and a valid target gets a goal; states and other shapes are untouched.
	 */
	public function test_attach_only_where_it_applies(): void {
		$def = array(
			'range'        => array( 'start' => '2026-11-13', 'end' => '2026-12-12' ),
			'range_preset' => '30d',
			'target'       => array( 'value' => 10 ),
		);

		$no_data = Tile_Payload::state( Tile_Payload::STATE_NO_DATA );
		$this->assertArrayNotHasKey( 'goal', Tile_Goal::attach( $no_data, $def, $this->now() ) );

		$bar = Tile_Payload::bar( array( 'a' ), array( 3 ) );
		$this->assertArrayNotHasKey( 'goal', Tile_Goal::attach( $bar, $def, $this->now() ) );

		$kpi = Tile_Payload::kpi( 5, '' );
		$this->assertArrayHasKey( 'goal', Tile_Goal::attach( $kpi, $def, $this->now() ) );

		$bad               = $def;
		$bad['target']     = array( 'value' => -1 );
		$this->assertArrayNotHasKey( 'goal', Tile_Goal::attach( $kpi, $bad, $this->now() ), 'An invalid stored target shows no goal rather than a wrong one.' );
		$none              = $def;
		$none['target']    = null;
		$this->assertArrayNotHasKey( 'goal', Tile_Goal::attach( $kpi, $none, $this->now() ) );
	}
}
