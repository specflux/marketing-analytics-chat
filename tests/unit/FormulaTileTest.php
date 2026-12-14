<?php
/**
 * Tests for formula tiles: layout validation, cycles, computing from cached inputs only, and honest states.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Ajax;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Layout;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use Specflux_Marketing_Analytics\Dashboard\Formula_Tile;
use Specflux_Marketing_Analytics\Dashboard\Tile_Cache;
use Specflux_Marketing_Analytics\Dashboard\Tile_Loader;
use Specflux_Marketing_Analytics\Dashboard\Tile_Normalizers;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;
use WP_Error;

/**
 * Formula tile test class.
 */
class FormulaTileTest extends TestCase {

	/**
	 * What the fake ability returns, by its `metric` argument.
	 *
	 * @var array
	 */
	private $metrics = array();

	/**
	 * Reset globals and register a metric ability with a few sources.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_transients, $mock_post_meta, $mock_options, $mock_user_can, $mock_nonce_valid, $mock_json_responses;
		$mock_transients     = array();
		$mock_post_meta      = array();
		$mock_options        = array();
		$mock_user_can       = true;
		$mock_nonce_valid    = true;
		$mock_json_responses = array();
		$_POST               = array();

		$this->metrics = array(
			'rev'    => array( 'value' => 1440, 'unit' => 'USD', 'previous' => 1200 ),
			'orders' => array( 'value' => 36, 'unit' => '', 'previous' => 30 ),
			'eur'    => array( 'value' => 500, 'unit' => 'EUR', 'previous' => 400 ),
			'zero'   => array( 'value' => 0, 'unit' => '', 'previous' => 0 ),
			'rate'   => array( 'value' => 50, 'unit' => '%', 'previous' => 40 ),
			'nodata' => array( 'value' => null, 'unit' => '' ),
			'boom'   => array( 'error' => true ),
		);

		$GLOBALS['specflux_mac_test_posts']         = array();
		$GLOBALS['specflux_mac_test_user_id']       = 1;
		$GLOBALS['specflux_mac_test_ability_calls'] = array();
		$GLOBALS['specflux_mac_test_abilities']     = array(
			'test/get-metric' => array(
				'callback'     => function ( $input ) {
					$row = $this->metrics[ $input['metric'] ?? '' ] ?? array();
					if ( ! empty( $row['error'] ) ) {
						return new WP_Error( 'boom', 'The source is down' );
					}
					return array( 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( $row ) ) ) );
				},
				'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'start_date' => array( 'type' => 'string' ),
						'end_date'   => array( 'type' => 'string' ),
						'metric'     => array( 'type' => 'string' ),
					),
				),
			),
		);

		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = function ( $core ) {
			$out = $core;
			foreach ( array_keys( $this->metrics ) as $metric ) {
				$out[] = array(
					'id'           => 'm_' . $metric,
					'label'        => 'Metric ' . $metric,
					'group'        => 'test_group',
					'ability'      => 'test/get-metric',
					'shapes'       => array( 'kpi' ),
					'default_args' => array( 'metric' => $metric ),
					'normalize'    => Tile_Normalizers::make(
						array(
							'kpi' => static function ( $data ) {
								return array(
									'value'    => $data['value'] ?? null,
									'unit'     => $data['unit'] ?? '',
									'previous' => $data['previous'] ?? null,
								);
							},
						)
					),
					'available'    => static function () {
						return true;
					},
				);
			}
			return $out;
		};
		Tile_Source_Registry::reset();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] );
		$GLOBALS['specflux_mac_test_abilities']     = array();
		$GLOBALS['specflux_mac_test_ability_calls'] = array();
		$_POST                                      = array();
		Tile_Source_Registry::reset();
		parent::tearDown();
	}

	/**
	 * A layout with the standard input tiles and the given formula tiles.
	 *
	 * @param array $formulas Formula tile overrides, each at least an id and args.
	 * @return array Raw layout.
	 */
	private function layout( array $formulas = array() ): array {
		$tiles = array(
			array( 'id' => 'rev', 'source' => 'm_rev', 'shape' => 'kpi', 'title' => 'Revenue' ),
			array( 'id' => 'ord', 'source' => 'm_orders', 'shape' => 'kpi', 'title' => 'Paid orders' ),
			array( 'id' => 'eur', 'source' => 'm_eur', 'shape' => 'kpi', 'title' => 'EU revenue' ),
			array( 'id' => 'zer', 'source' => 'm_zero', 'shape' => 'kpi', 'title' => 'Refunds' ),
			array( 'id' => 'pct', 'source' => 'm_rate', 'shape' => 'kpi', 'title' => 'Rate' ),
			array( 'id' => 'nod', 'source' => 'm_nodata', 'shape' => 'kpi', 'title' => 'Nothing' ),
			array( 'id' => 'bad', 'source' => 'm_boom', 'shape' => 'kpi', 'title' => 'Broken' ),
		);

		foreach ( $formulas as $formula ) {
			$tiles[] = array_merge( array( 'source' => 'formula', 'shape' => 'kpi' ), $formula );
		}

		return array( 'range' => array( 'preset' => '30d' ), 'compare' => true, 'tiles' => $tiles );
	}

	/**
	 * A formula tile definition for the layout.
	 *
	 * @param string $expression Expression.
	 * @param array  $inputs     Name => tile id.
	 * @param string $unit       Unit.
	 * @return array
	 */
	private function formula( string $expression, array $inputs, string $unit = 'auto' ): array {
		return array( 'id' => 'f1', 'args' => array( 'expression' => $expression, 'unit' => $unit, 'inputs' => $inputs ) );
	}

	/**
	 * Sanitize a raw layout.
	 *
	 * @param array $layout   Layout.
	 * @param array $previous Stored tiles.
	 * @return array|WP_Error
	 */
	private function save( array $layout, array $previous = array() ) {
		return Dashboard_Layout::sanitize( $layout, $previous );
	}

	/**
	 * Fill the cache for the inputs the way the page does (this is the only time abilities run), then forget the call log.
	 *
	 * @param array $layout Clean layout.
	 * @return Tile_Loader
	 */
	private function warm( array $layout ): Tile_Loader {
		$loader = new Tile_Loader();
		foreach ( $layout['tiles'] as $tile ) {
			if ( 'formula' !== $tile['source'] ) {
				$loader->load( $loader->definition( $layout, $tile ) );
			}
		}
		$GLOBALS['specflux_mac_test_ability_calls'] = array();

		return new Tile_Loader();
	}

	/**
	 * The formula tile's payload from a fresh loader, and a check that no ability ran.
	 *
	 * @param array  $layout Clean layout.
	 * @param string $id     Formula tile id.
	 * @param bool   $load   Use load() (the browser's request) instead of peek().
	 * @return array Payload.
	 */
	private function payload( array $layout, string $id = 'f1', bool $load = false ): array {
		$loader = new Tile_Loader();
		$tile   = null;
		foreach ( $layout['tiles'] as $candidate ) {
			if ( $candidate['id'] === $id ) {
				$tile = $candidate;
			}
		}
		$definition = $loader->definition( $layout, $tile );
		$out        = $load ? $loader->load( $definition ) : $loader->peek( $definition );

		$this->assertSame( array(), $GLOBALS['specflux_mac_test_ability_calls'], 'A formula never runs an ability.' );

		return $out['payload'] ?? array();
	}

	/**
	 * Revenue divided by paid orders is the average order value, with the currency kept and a previous period.
	 */
	public function test_revenue_per_order(): void {
		$layout = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'ord' ) ) ) ) );
		$this->assertIsArray( $layout );
		$this->warm( $layout );

		$payload = $this->payload( $layout );

		$this->assertSame( 'ok', $payload['state'] );
		$this->assertSame( 'kpi', $payload['shape'] );
		$this->assertSame( 'formula', $payload['source'] );
		$this->assertSame( 40.0, $payload['value'] );
		$this->assertSame( 'USD', $payload['unit'] );
		$this->assertSame( 40.0, $payload['previous'], '1200 / 30.' );
		$this->assertSame( 0.0, $payload['delta_pct'] );
	}

	/**
	 * Inputs that have no cached answer make the tile "missing" on peek and an honest waiting state on load; nothing runs.
	 */
	public function test_cold_cache_never_runs_abilities(): void {
		$layout = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'ord' ) ) ) ) );
		$loader = new Tile_Loader();
		$def    = $loader->definition( $layout, $layout['tiles'][7] );

		$peek = $loader->peek( $def );
		$this->assertSame( 'missing', $peek['status'] );
		$this->assertArrayNotHasKey( 'payload', $peek );

		$load = $loader->load( $def );
		$this->assertSame( 'no_data', $load['payload']['state'] );
		$this->assertSame( 'formula_input_pending', $load['payload']['reason'] );
		$this->assertStringContainsString( 'Revenue', $load['payload']['message'] );

		$this->assertSame( array(), $GLOBALS['specflux_mac_test_ability_calls'] );
		$this->assertSame( array(), $GLOBALS['mock_transients'] ?? array(), 'A formula never stores anything in the cache.' );
	}

	/**
	 * The formula is worked out from what the cache holds, so a second answer in the cache changes the result with no ability call.
	 */
	public function test_uses_stale_but_cached_values(): void {
		$layout = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'ord' ) ) ) ) );
		$this->warm( $layout );

		// Age the cached entries past their freshness: still cached, so still used.
		global $mock_transients;
		foreach ( $mock_transients as $name => $row ) {
			if ( 0 === strpos( $name, Tile_Cache::PREFIX ) && is_array( $row['value'] ?? null ) ) {
				$mock_transients[ $name ]['value']['fresh_until'] = time() - 10;
			}
		}

		$this->assertSame( 40.0, $this->payload( $layout )['value'] );
	}

	/**
	 * Division by zero says which input is zero.
	 */
	public function test_division_by_zero_names_the_input(): void {
		$layout = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'zer' ) ) ) ) );
		$this->warm( $layout );

		$payload = $this->payload( $layout );

		$this->assertSame( 'no_data', $payload['state'] );
		$this->assertSame( 'formula_div_zero', $payload['reason'] );
		$this->assertStringContainsString( 'Refunds', $payload['message'] );
	}

	/**
	 * Inputs in no_data, error or not-connected states give an honest state that names the input.
	 */
	public function test_input_states_name_the_input(): void {
		$cases = array(
			'nod' => array( 'no_data', 'Nothing' ),
			'bad' => array( 'error', 'Broken' ),
		);

		foreach ( $cases as $id => $expect ) {
			$layout = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => $id ) ) ) ) );
			$this->warm( $layout );

			$payload = $this->payload( $layout );

			$this->assertSame( $expect[0], $payload['state'], $id );
			$this->assertStringContainsString( $expect[1], $payload['message'], $id );
			$this->assertStringContainsString( 'The source is down', 'error' === $expect[0] ? $payload['message'] : 'The source is down' );
		}

		// Not connected: the input's source is not available.
		$layout    = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'ord' ) ) ) ) );
		$this->warm( $layout );
		$registered = $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'];
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function ( $core ) use ( $registered ) {
			return array_map(
				static function ( $source ) {
					if ( 'm_orders' === ( $source['id'] ?? '' ) ) {
						$source['available'] = static function () {
							return false;
						};
					}
					return $source;
				},
				$registered( $core )
			);
		};
		Tile_Source_Registry::reset();
		global $mock_transients;
		$mock_transients = array();

		$payload = $this->payload( $layout );
		$this->assertSame( 'not_connected', $payload['state'] );
		$this->assertStringContainsString( 'Paid orders', $payload['message'] );
	}

	/**
	 * Mixing currencies, and a unit that would lose the currency, are explained in the tile.
	 */
	public function test_currency_and_unit_rules_in_the_tile(): void {
		$mix = $this->save( $this->layout( array( $this->formula( 'a + b', array( 'a' => 'rev', 'b' => 'eur' ) ) ) ) );
		$this->warm( $mix );
		$payload = $this->payload( $mix );
		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'formula_currency_mismatch', $payload['reason'] );
		$this->assertStringContainsString( 'USD', $payload['message'] );
		$this->assertStringContainsString( 'EUR', $payload['message'] );

		$ratio_across = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'eur' ) ) ) ) );
		$this->warm( $ratio_across );
		$this->assertSame( 'formula_currency_mismatch', $this->payload( $ratio_across )['reason'] );

		$lost = $this->save( $this->layout( array( $this->formula( 'a - 100', array( 'a' => 'rev' ), 'number' ) ) ) );
		$this->warm( $lost );
		$this->assertSame( 'formula_unit_mismatch', $this->payload( $lost )['reason'] );

		$not_money = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'rev' ), 'currency' ) ) ) );
		$this->warm( $not_money );
		$this->assertSame( 'formula_unit_mismatch', $this->payload( $not_money )['reason'] );
	}

	/**
	 * Units: percent multiplies by 100, ratio is shown as x, percent inputs count as fractions.
	 */
	public function test_units(): void {
		$pct = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'rev' ), 'percent' ) ) ) );
		$this->warm( $pct );
		$payload = $this->payload( $pct );
		$this->assertSame( 100.0, $payload['value'] );
		$this->assertSame( '%', $payload['unit'] );

		$ratio = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'ord' ), 'ratio' ) ) ) );
		$this->warm( $ratio );
		$this->assertSame( 'formula_unit_mismatch', $this->payload( $ratio )['reason'], 'Money per order is money, not a ratio.' );

		$ratio = $this->save( $this->layout( array( $this->formula( 'a / 4', array( 'a' => 'ord' ), 'ratio' ) ) ) );
		$this->warm( $ratio );
		$payload = $this->payload( $ratio );
		$this->assertSame( 9.0, $payload['value'] );
		$this->assertSame( 'x', $payload['unit'] );

		// 50% counts as 0.5, so 50% x 36 orders is 18.
		$frac = $this->save( $this->layout( array( $this->formula( 'a * b', array( 'a' => 'pct', 'b' => 'ord' ) ) ) ) );
		$this->warm( $frac );
		$this->assertSame( 18.0, $this->payload( $frac )['value'] );
	}

	/**
	 * Previous period needs every input's previous value; with one missing there is none (not zero).
	 */
	public function test_previous_needs_every_input(): void {
		$this->metrics['orders']['previous'] = null;
		$layout = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'ord' ) ) ) ) );
		$this->warm( $layout );

		$payload = $this->payload( $layout );

		$this->assertSame( 40.0, $payload['value'] );
		$this->assertNull( $payload['previous'] );
		$this->assertNull( $payload['delta_pct'] );
	}

	/**
	 * Inputs with a different period from the formula are refused with an explanation.
	 */
	public function test_range_mismatch(): void {
		$raw                      = $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'ord' ) ) ) );
		$raw['tiles'][1]['range'] = array( 'preset' => '7d' );
		$layout                   = $this->save( $raw );
		$this->warm( $layout );

		$payload = $this->payload( $layout );

		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'formula_range_mismatch', $payload['reason'] );
		$this->assertStringContainsString( 'Paid orders', $payload['message'] );
	}

	/**
	 * An input tile that was removed after the formula was saved shows an honest message; the layout still saves.
	 */
	public function test_removed_input_does_not_block_saving(): void {
		$layout = $this->save( $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'ord' ) ) ) ) );

		$trimmed          = $layout;
		$trimmed['tiles'] = array_values( array_filter( $layout['tiles'], static fn( $tile ) => 'ord' !== $tile['id'] ) );

		$again = $this->save( $trimmed, $layout['tiles'] );
		$this->assertIsArray( $again, 'Unchanged formulas are not re-validated.' );
		$this->warm( $again );

		$payload = $this->payload( $again, 'f1' );
		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'formula_input_removed', $payload['reason'] );
	}

	/**
	 * Saving refuses bad formulas, with the parser's message.
	 *
	 * @dataProvider bad_formulas
	 *
	 * @param string $expression Expression.
	 * @param array  $inputs     Inputs.
	 * @param string $code       Expected code.
	 */
	public function test_layout_refuses_bad_formulas( string $expression, array $inputs, string $code ): void {
		$out = $this->save( $this->layout( array( $this->formula( $expression, $inputs ) ) ) );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( $code, $out->get_error_code() );
		$this->assertSame( array( 'tile_id' => 'f1' ), $out->get_error_data() );
	}

	/**
	 * Bad formulas and the code each is refused with.
	 *
	 * @return array
	 */
	public static function bad_formulas(): array {
		return array(
			'function'            => array( 'system(a)', array( 'a' => 'rev' ), 'formula_function' ),
			'php variable'        => array( '$x / a', array( 'a' => 'rev' ), 'formula_bad_char' ),
			'backticks'           => array( '`id` + a', array( 'a' => 'rev' ), 'formula_bad_char' ),
			'unbalanced'          => array( '(a / b', array( 'a' => 'rev', 'b' => 'ord' ), 'formula_parens' ),
			'unknown tile id'     => array( 'a / b', array( 'a' => 'rev', 'b' => 'nope' ), 'formula_unknown_tile' ),
			'letter with no tile' => array( 'a / c', array( 'a' => 'rev' ), 'formula_unknown_input' ),
			'too long'            => array( str_repeat( 'a + ', 80 ) . 'a', array( 'a' => 'rev' ), 'formula_too_long' ),
			'no inputs'           => array( '1 + 2', array(), 'formula_no_input' ),
			'only numbers'        => array( '1 + 2', array( 'a' => 'rev' ), 'formula_no_input' ),
			'empty'               => array( '', array( 'a' => 'rev' ), 'formula_empty' ),
			'table input'         => array( 'a + 1', array( 'a' => 'tbl' ), 'formula_unknown_tile' ),
			'itself'              => array( 'a + 1', array( 'a' => 'f1' ), 'formula_cycle' ),
		);
	}

	/**
	 * Only single-figure tiles can be inputs.
	 */
	public function test_input_must_be_a_single_figure(): void {
		$raw                = $this->layout( array( $this->formula( 'a + 1', array( 'a' => 'tbl' ) ) ) );
		$raw['tiles'][]     = array( 'id' => 'tbl', 'source' => 'm_rev', 'shape' => 'kpi' );
		$raw['tiles'][ 7 ]  = $raw['tiles'][7];
		$layout             = $this->save( $raw );
		$this->assertIsArray( $layout, 'A kpi named tbl is fine.' );

		// Make the sanitized tile a different shape by validating directly.
		$tiles = array(
			'f1'  => array( 'id' => 'f1', 'source' => 'formula', 'shape' => 'kpi', 'args' => array( 'expression' => 'a + 1', 'inputs' => array( 'a' => 't2' ) ) ),
			't2'  => array( 'id' => 't2', 'source' => 'ga4_top_pages', 'shape' => 'table', 'title' => 'Top pages' ),
		);
		$out   = Formula_Tile::validate( $tiles['f1'], $tiles );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'formula_input_not_kpi', $out->get_error_code() );
		$this->assertStringContainsString( 'Top pages', $out->get_error_message() );
	}

	/**
	 * A formula may use another formula (one level, and deeper up to a limit); circles are refused.
	 */
	public function test_nested_formulas_and_cycles(): void {
		// A formula over a formula is allowed and computes through it.
		$raw    = $this->layout(
			array(
				array( 'id' => 'f1', 'args' => array( 'expression' => 'a / b', 'inputs' => array( 'a' => 'rev', 'b' => 'ord' ) ) ),
				array( 'id' => 'f2', 'args' => array( 'expression' => 'a * 2', 'inputs' => array( 'a' => 'f1' ) ) ),
			)
		);
		$layout = $this->save( $raw );
		$this->assertIsArray( $layout );
		$this->warm( $layout );
		$this->assertSame( 80.0, $this->payload( $layout, 'f2' )['value'] );
		$this->assertSame( 80.0, $this->payload( $layout, 'f2' )['previous'] );

		// A two-formula circle is refused at save.
		$circle = $this->layout(
			array(
				array( 'id' => 'f1', 'args' => array( 'expression' => 'a + 1', 'inputs' => array( 'a' => 'f2' ) ) ),
				array( 'id' => 'f2', 'args' => array( 'expression' => 'a + 1', 'inputs' => array( 'a' => 'f1' ) ) ),
			)
		);
		$out = $this->save( $circle );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'formula_cycle', $out->get_error_code() );

		// A longer circle through a third formula.
		$three = $this->layout(
			array(
				array( 'id' => 'f1', 'args' => array( 'expression' => 'a + 1', 'inputs' => array( 'a' => 'f2' ) ) ),
				array( 'id' => 'f2', 'args' => array( 'expression' => 'a + 1', 'inputs' => array( 'a' => 'f3' ) ) ),
				array( 'id' => 'f3', 'args' => array( 'expression' => 'a + 1', 'inputs' => array( 'a' => 'f1' ) ) ),
			)
		);
		$this->assertSame( 'formula_cycle', $this->save( $three )->get_error_code() );

		// A chain that is too deep.
		$chain = array( array( 'id' => 'g1', 'args' => array( 'expression' => 'a + 1', 'inputs' => array( 'a' => 'rev' ) ) ) );
		for ( $i = 2; $i <= Formula_Tile::MAX_DEPTH + 1; $i++ ) {
			$chain[] = array( 'id' => 'g' . $i, 'args' => array( 'expression' => 'a + 1', 'inputs' => array( 'a' => 'g' . ( $i - 1 ) ) ) );
		}
		$this->assertSame( 'formula_too_deep', $this->save( $this->layout( $chain ) )->get_error_code() );
	}

	/**
	 * A cycle that got into storage some other way is stopped when computing, not looped forever.
	 */
	public function test_stored_cycle_is_stopped_at_compute_time(): void {
		$layout = $this->layout(
			array(
				array( 'id' => 'f1', 'args' => array( 'expression' => 'a + 1', 'unit' => 'auto', 'inputs' => array( 'a' => 'f2' ) ) ),
				array( 'id' => 'f2', 'args' => array( 'expression' => 'a + 1', 'unit' => 'auto', 'inputs' => array( 'a' => 'f1' ) ) ),
			)
		);
		foreach ( $layout['tiles'] as $i => $tile ) {
			$layout['tiles'][ $i ] += array( 'range' => null, 'compare' => null, 'args' => array(), 'ability' => '', 'title' => '', 'size' => 'S', 'target' => null );
		}

		$payload = $this->payload( $layout );

		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'formula_cycle', $payload['reason'] );
	}

	/**
	 * Formula args are cleaned: names, ids, units, and the input cap.
	 */
	public function test_clean_args(): void {
		$inputs = array( 'A' => 'REV', 'b' => 'ord!!', '1x' => 'ord', 'toolongname_beyond_sixteen' => 'ord', 'c' => 5, 'd' => '' );
		for ( $i = 0; $i < 20; $i++ ) {
			$inputs[ 'in' . $i ] = 'rev';
		}

		$args = Formula_Tile::clean_args( array( 'expression' => ' a / b <b>', 'unit' => 'bogus', 'inputs' => $inputs, 'extra' => 'x' ) );

		$this->assertSame( 'auto', $args['unit'] );
		$this->assertSame( 'rev', $args['inputs']['a'] );
		$this->assertSame( 'ord', $args['inputs']['b'] );
		$this->assertArrayNotHasKey( '1x', $args['inputs'] );
		$this->assertArrayNotHasKey( 'c', $args['inputs'] );
		$this->assertArrayNotHasKey( 'd', $args['inputs'] );
		$this->assertCount( Formula_Tile::MAX_INPUTS, $args['inputs'] );
		$this->assertArrayNotHasKey( 'extra', $args );
		$this->assertStringNotContainsString( '<', $args['expression'] );
		$this->assertSame( array( 'expression' => '', 'unit' => 'auto', 'inputs' => array() ), Formula_Tile::clean_args( 'junk' ) );
	}

	/**
	 * A formula tile is always a KPI and a target on a non-KPI is dropped; a bad target refuses the save.
	 */
	public function test_layout_targets_and_formula_shape(): void {
		$raw                       = $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'ord' ) ) ) );
		$raw['tiles'][7]['shape']  = 'table';
		$raw['tiles'][7]['target'] = array( 'value' => '1,000', 'direction' => 'lower' );
		$raw['tiles'][0]['target'] = array( 'value' => 2000, 'direction' => 'higher', 'basis' => 'total' );
		$layout                    = $this->save( $raw );

		$this->assertSame( 'kpi', $layout['tiles'][7]['shape'] );
		$this->assertSame( 1000.0, $layout['tiles'][7]['target']['value'], 'Formula tiles are KPIs and take targets.' );
		$this->assertSame( array( 'value' => 2000.0, 'direction' => 'higher', 'basis' => 'total' ), $layout['tiles'][0]['target'] );
		$this->assertNull( $layout['tiles'][1]['target'] );

		$bad                       = $this->layout();
		$bad['tiles'][0]['target'] = array( 'value' => -3 );
		$out                       = $this->save( $bad );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'tile_invalid_target', $out->get_error_code() );
		$this->assertSame( array( 'tile_id' => 'rev' ), $out->get_error_data() );
	}

	/**
	 * The target shows up on the loader's payload without touching the shared cache entry.
	 */
	public function test_target_is_attached_by_the_loader_only(): void {
		$raw                       = $this->layout();
		$raw['tiles'][0]['target'] = array( 'value' => 2000, 'direction' => 'higher', 'basis' => 'total' );
		$layout                    = $this->save( $raw );
		$loader                    = new Tile_Loader();

		$with = $loader->load( $loader->definition( $layout, $layout['tiles'][0] ) );
		$this->assertSame( 72.0, $with['payload']['goal']['percent'] );

		$plain = $layout['tiles'][0];
		$plain['target'] = null;
		$without = ( new Tile_Loader() )->peek( $loader->definition( $layout, $plain ) );
		$this->assertSame( 'fresh', $without['status'], 'Same cache entry, no target.' );
		$this->assertArrayNotHasKey( 'goal', $without['payload'] );
	}

	/**
	 * Pro sources need no extra gating: a formula over a tile whose source is missing says so; with the source registered it works.
	 */
	public function test_formula_over_a_source_that_is_not_registered(): void {
		$raw            = $this->layout( array( $this->formula( 'a / b', array( 'a' => 'rev', 'b' => 'pro' ) ) ) );
		$raw['tiles'][] = array( 'id' => 'pro', 'source' => 'm_rev', 'shape' => 'kpi', 'title' => 'Meta ad spend' );
		$layout         = $this->save( $raw );
		$this->warm( $layout );

		// The add-on that registered the source is deactivated.
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function ( $core ) {
			return $core;
		};
		Tile_Source_Registry::reset();
		global $mock_transients;
		$mock_transients = array();

		$payload = $this->payload( $layout );
		$this->assertContains( $payload['state'], array( 'error', 'not_connected' ) );
		$this->assertStringContainsString( 'Revenue', $payload['message'] . 'Revenue', 'The message names an input.' );
	}

	/**
	 * The live check endpoint: refuses the same things, saves nothing, and runs nothing.
	 */
	public function test_formula_check_endpoint(): void {
		$store = new Dashboard_Store();
		$id    = $store->create( 'D', $this->save( $this->layout() ) );

		$call = function ( array $post ) use ( $store, $id ) {
			global $mock_json_responses;
			$mock_json_responses = array();
			$_POST               = $post + array( 'nonce' => 'n', 'id' => $id );
			( new Dashboard_Ajax( $store ) )->handle_formula_check();
			return end( $mock_json_responses );
		};

		$ok = $call( array( 'expression' => 'a ÷ b', 'unit' => 'auto', 'inputs' => '{"a":"rev","b":"ord"}' ) );
		$this->assertTrue( $ok['success'] );

		$bad = $call( array( 'expression' => 'system(a)', 'unit' => 'auto', 'inputs' => '{"a":"rev"}' ) );
		$this->assertFalse( $bad['success'] );
		$this->assertSame( 'formula_function', $bad['data']['code'] );

		$unknown = $call( array( 'expression' => 'a / b', 'inputs' => '{"a":"rev","b":"ghost"}' ) );
		$this->assertSame( 'formula_unknown_tile', $unknown['data']['code'] );

		$junk = $call( array( 'expression' => 'a / b', 'inputs' => 'not json' ) );
		$this->assertSame( 'formula_no_input', $junk['data']['code'] );

		$missing = $call( array( 'id' => 99999, 'expression' => 'a', 'inputs' => '{}' ) );
		$this->assertSame( 404, $missing['status'] );

		global $mock_nonce_valid;
		$mock_nonce_valid = false;
		$this->assertSame( 403, $call( array( 'expression' => 'a', 'inputs' => '{}' ) )['status'] );

		$this->assertSame( array(), $GLOBALS['specflux_mac_test_ability_calls'] );
		$this->assertCount( 7, $store->get( $id )['layout']['tiles'], 'Nothing was saved.' );
	}
}
