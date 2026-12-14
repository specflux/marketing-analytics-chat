<?php
/**
 * Tests for Tile_Service: validation, running, states and error paths.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Tile_Normalizers;
use Specflux_Marketing_Analytics\Dashboard\Tile_Payload;
use Specflux_Marketing_Analytics\Dashboard\Tile_Service;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;
use WP_Error;

/**
 * Tile service test class.
 */
class TileServiceTest extends TestCase {

	/**
	 * Sources registered for the test.
	 *
	 * @var array
	 */
	private $sources = array();

	/**
	 * The service.
	 *
	 * @var Tile_Service
	 */
	private $service;

	/**
	 * Reset globals.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options;
		$mock_options                               = array();
		$this->sources                              = array();
		$this->service                              = new Tile_Service();
		$GLOBALS['specflux_mac_test_abilities']      = array();
		$GLOBALS['specflux_mac_test_ability_calls']  = array();
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = function ( $core ) {
			return array_merge( $core, $this->sources );
		};
		Tile_Source_Registry::reset();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_group_labels'] );
		$GLOBALS['specflux_mac_test_abilities']     = array();
		$GLOBALS['specflux_mac_test_ability_calls'] = array();
		Tile_Source_Registry::reset();
		parent::tearDown();
	}

	/**
	 * Register a fake ability.
	 *
	 * @param callable   $callback  What it returns.
	 * @param array|null $schema    Input schema (null = none).
	 * @param mixed      $readonly  The readonly annotation (null omits it).
	 * @param string     $name      Ability name.
	 */
	private function ability( callable $callback, ?array $schema = null, $readonly = true, string $name = 'test/get-count' ): void {
		$annotations = null === $readonly ? array() : array( 'readonly' => $readonly );
		$GLOBALS['specflux_mac_test_abilities'][ $name ] = array(
			'callback'     => $callback,
			'meta'         => array( 'annotations' => $annotations ),
			'input_schema' => $schema,
		);
		Tile_Source_Registry::reset();
	}

	/**
	 * Register a source.
	 *
	 * @param array $overrides Entry overrides.
	 */
	private function source( array $overrides = array() ): void {
		$this->sources[] = array_merge(
			array(
				'id'           => 'test_count',
				'label'        => 'Count',
				'group'        => 'test_group',
				'ability'      => 'test/get-count',
				'shapes'       => array( 'kpi', 'table' ),
				'default_args' => array( 'limit' => 5 ),
				'normalize'    => Tile_Normalizers::make(
					array(
						'kpi'     => static function ( $data ) {
							return array(
								'value' => $data['count'] ?? null,
								'unit'  => 'x',
							);
						},
						'columns' => array( array( 'key' => 'n', 'label' => 'N', 'type' => 'number' ) ),
						'rows'    => static function ( $data ) {
							return $data['rows'] ?? array();
						},
					)
				),
			),
			$overrides
		);
		Tile_Source_Registry::reset();
	}

	/**
	 * A schema with the usual date and limit arguments.
	 *
	 * @return array
	 */
	private function schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'limit'      => array( 'type' => 'integer' ),
				'group_by'   => array( 'type' => 'string', 'enum' => array( 'a', 'b' ) ),
				'start_date' => array( 'type' => 'string' ),
				'end_date'   => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Wrap data the way Ability_Response::tool() does.
	 *
	 * @param mixed $data Data.
	 * @return array
	 */
	private static function envelope( $data ): array {
		return array( 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( $data ) ) ) );
	}

	/**
	 * A normal run returns the normalized payload, stamped.
	 */
	public function test_runs_and_normalizes(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return self::envelope( array( 'count' => '12' ) );
			},
			$this->schema()
		);

		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );

		$this->assertSame( 'ok', $payload['state'] );
		$this->assertSame( 'kpi', $payload['shape'] );
		$this->assertSame( 12, $payload['value'] );
		$this->assertSame( 'x', $payload['unit'] );
		$this->assertSame( 'test_count', $payload['source'] );
		$this->assertIsInt( $payload['generated_at'] );
		$this->assertSame( array( 'limit' => 5 ), $GLOBALS['specflux_mac_test_ability_calls'][0][1], 'Default arguments were passed.' );
	}

	/**
	 * Default args, shape args and tile args merge in that order.
	 */
	public function test_argument_merge_order(): void {
		$this->source(
			array(
				'available'    => static function () {
					return true;
				},
				'default_args' => array( 'limit' => 5, 'group_by' => 'a' ),
				'shape_args'   => array( 'table' => array( 'limit' => 9 ) ),
			)
		);
		$this->ability(
			static function () {
				return self::envelope( array( 'rows' => array( array( 'n' => 1 ) ) ) );
			},
			$this->schema()
		);

		$this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );
		$this->service->run( array( 'source' => 'test_count', 'shape' => 'table' ) );
		$this->service->run( array( 'source' => 'test_count', 'shape' => 'table', 'args' => array( 'group_by' => 'b' ) ) );

		$calls = $GLOBALS['specflux_mac_test_ability_calls'];
		$this->assertSame( array( 'limit' => 5, 'group_by' => 'a' ), $calls[0][1] );
		$this->assertSame( array( 'limit' => 9, 'group_by' => 'a' ), $calls[1][1] );
		$this->assertSame( array( 'limit' => 9, 'group_by' => 'b' ), $calls[2][1] );
	}

	/**
	 * An unknown source id is an error state and nothing runs.
	 */
	public function test_unknown_source(): void {
		$payload = $this->service->run( array( 'source' => 'does_not_exist', 'shape' => 'kpi' ) );

		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'tile_unknown_source', $payload['reason'] );
		$this->assertSame( array(), $GLOBALS['specflux_mac_test_ability_calls'] );

		$this->assertSame( 'tile_unknown_source', $this->service->run( array( 'shape' => 'kpi' ) )['reason'] );
	}

	/**
	 * A shape the source does not offer is refused.
	 */
	public function test_invalid_shape(): void {
		$this->source();
		foreach ( array( 'funnel', 'pie', null ) as $shape ) {
			$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => $shape ) );

			$this->assertSame( 'error', $payload['state'] );
			$this->assertSame( 'tile_invalid_shape', $payload['reason'] );
		}
	}

	/**
	 * A source that is not available is "not connected" and its ability is never run.
	 */
	public function test_not_connected(): void {
		$this->source(
			array(
				'available' => static function () {
					return false;
				},
			)
		);
		$this->ability(
			static function () {
				return self::envelope( array( 'count' => 1 ) );
			},
			$this->schema()
		);

		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );

		$this->assertSame( 'not_connected', $payload['state'] );
		$this->assertSame( 'test_group_not_connected', $payload['reason'] );
		$this->assertSame( array(), $GLOBALS['specflux_mac_test_ability_calls'] );
	}

	/**
	 * The not-connected copy names the group through the group label filter, not the raw slug.
	 */
	public function test_not_connected_uses_group_label_filter(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_group_labels'] = static function ( $labels ) {
			$labels['test_group'] = 'Acme Ads';
			return $labels;
		};
		$this->source(
			array(
				'available' => static function () {
					return false;
				},
			)
		);

		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );

		$this->assertSame( 'Connect Acme Ads to show this tile', $payload['message'] );
	}

	/**
	 * A source with no available() callback is not connected while its ability is unregistered.
	 */
	public function test_default_availability_is_ability_registered(): void {
		$this->source();

		$this->assertSame( 'not_connected', $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) )['state'] );
	}

	/**
	 * Available but the ability vanished is an error, not a crash.
	 */
	public function test_available_but_ability_missing(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);

		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );

		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'tile_ability_unavailable', $payload['reason'] );
	}

	/**
	 * Abilities that are not annotated readonly are refused and never executed.
	 *
	 * @dataProvider non_readonly_annotations
	 *
	 * @param mixed $readonly The annotation value (null omits it).
	 */
	public function test_non_readonly_ability_is_refused( $readonly ): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return self::envelope( array( 'count' => 1 ) );
			},
			$this->schema(),
			$readonly
		);

		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );

		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'tile_not_readonly', $payload['reason'] );
		$this->assertSame( array(), $GLOBALS['specflux_mac_test_ability_calls'], 'The ability did not run.' );
		$this->assertInstanceOf( WP_Error::class, $this->service->validate( array( 'source' => 'test_count', 'shape' => 'kpi' ) ) );
	}

	/**
	 * What counts as not read-only.
	 *
	 * @return array
	 */
	public static function non_readonly_annotations(): array {
		return array(
			'false'   => array( false ),
			'missing' => array( null ),
			'truthy'  => array( 1 ),
			'string'  => array( 'true' ),
		);
	}

	/**
	 * Invalid arguments are refused before the ability runs.
	 *
	 * @dataProvider invalid_args
	 *
	 * @param array $args Tile args.
	 */
	public function test_invalid_args_are_refused( array $args ): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return self::envelope( array( 'count' => 1 ) );
			},
			$this->schema()
		);

		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi', 'args' => $args ) );

		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'tile_invalid_args', $payload['reason'] );
		$this->assertSame( array(), $GLOBALS['specflux_mac_test_ability_calls'] );
	}

	/**
	 * Argument sets the schema rejects.
	 *
	 * @return array
	 */
	public static function invalid_args(): array {
		return array(
			'unknown key' => array( array( 'bogus' => 1 ) ),
			'wrong type'  => array( array( 'limit' => 'ten' ) ),
			'bad enum'    => array( array( 'group_by' => 'zzz' ) ),
		);
	}

	/**
	 * Tile args that are not an array are refused too.
	 */
	public function test_args_must_be_an_array(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return self::envelope( array() );
			},
			$this->schema()
		);

		$this->assertSame( 'tile_invalid_args', $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi', 'args' => 'limit=5' ) )['reason'] );
	}

	/**
	 * A WP_Error from the ability becomes an error state with its message and code.
	 */
	public function test_ability_wp_error(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return new WP_Error( 'ability_invalid_permissions', 'Ability does not permit execution.' );
			},
			$this->schema()
		);

		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );

		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'Ability does not permit execution.', $payload['message'] );
		$this->assertSame( 'ability_invalid_permissions', $payload['reason'] );
	}

	/**
	 * An isError tool result and an exception thrown by the ability are error states carrying the message.
	 */
	public function test_ability_is_error_and_exception(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return array( 'content' => array( array( 'type' => 'text', 'text' => 'Error: GA4 API error: quota exceeded' ) ), 'isError' => true );
			},
			$this->schema()
		);
		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );
		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'GA4 API error: quota exceeded', $payload['message'] );

		$this->ability(
			static function () {
				throw new \RuntimeException( 'boom' );
			},
			$this->schema()
		);
		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );
		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'boom', $payload['message'] );
		$this->assertSame( 'exception', $payload['reason'] );
	}

	/**
	 * An empty result is no data, never a zero.
	 */
	public function test_empty_result_is_no_data(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return self::envelope( array() );
			},
			$this->schema()
		);

		$kpi = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );
		$this->assertSame( 'no_data', $kpi['state'] );
		$this->assertArrayNotHasKey( 'value', $kpi );

		$this->assertSame( 'no_data', $this->service->run( array( 'source' => 'test_count', 'shape' => 'table' ) )['state'] );
	}

	/**
	 * A result of the wrong kind (Clarity answers `false`) is an error state.
	 */
	public function test_unexpected_result_is_an_error(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return self::envelope( false );
			},
			$this->schema()
		);

		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );

		$this->assertSame( 'error', $payload['state'] );
		$this->assertSame( 'unexpected_result', $payload['reason'] );
	}

	/**
	 * A normalizer that throws or returns rubbish cannot break the tile.
	 */
	public function test_bad_normalizer_output(): void {
		$cases = array(
			'throws'      => array(
				static function () {
					throw new \LogicException( 'normalizer bug' );
				},
				'exception',
			),
			'not array'   => array(
				static function () {
					return 'hello';
				},
				'bad_normalizer_output',
			),
			'wrong shape' => array(
				static function () {
					return Tile_Payload::bar( array( 'a' ), array( 1 ) );
				},
				'bad_normalizer_output',
			),
			'no state'    => array(
				static function () {
					return array( 'value' => 3 );
				},
				'bad_normalizer_output',
			),
		);

		foreach ( $cases as $name => $case ) {
			$this->sources = array();
			$this->source(
				array(
					'available' => static function () {
						return true;
					},
					'normalize' => $case[0],
				)
			);
			$this->ability(
				static function () {
					return self::envelope( array( 'count' => 1 ) );
				},
				$this->schema()
			);

			$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );

			$this->assertSame( 'error', $payload['state'], $name );
			$this->assertSame( $case[1], $payload['reason'], $name );
		}
	}

	/**
	 * The range is written into start_date and end_date when the ability declares them.
	 */
	public function test_range_is_injected_when_declared(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return self::envelope( array( 'count' => 1 ) );
			},
			$this->schema()
		);

		$this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi', 'range' => array( 'start' => '2026-12-01', 'end' => '2026-12-07' ) ) );

		$this->assertSame( '2026-12-01', $GLOBALS['specflux_mac_test_ability_calls'][0][1]['start_date'] );
		$this->assertSame( '2026-12-07', $GLOBALS['specflux_mac_test_ability_calls'][0][1]['end_date'] );

		// An ability without date arguments is not sent any, and a malformed range is ignored.
		$GLOBALS['specflux_mac_test_ability_calls'] = array();
		$this->ability(
			static function () {
				return self::envelope( array( 'count' => 1 ) );
			},
			array( 'type' => 'object', 'properties' => array( 'limit' => array( 'type' => 'integer' ) ) )
		);
		$this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi', 'range' => array( 'start' => '2026-12-01', 'end' => '2026-12-07' ) ) );
		$this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi', 'range' => array( 'start' => '2026-12-09', 'end' => '2026-12-07' ) ) );
		$this->assertSame( array( 'limit' => 5 ), $GLOBALS['specflux_mac_test_ability_calls'][0][1] );
		$this->assertSame( array( 'limit' => 5 ), $GLOBALS['specflux_mac_test_ability_calls'][1][1] );
	}

	/**
	 * A source that needs a second run gets the previous period's result and shows a delta.
	 */
	public function test_compare_reruns_for_the_previous_period(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
				'compare'   => 'rerun',
			)
		);
		$this->ability(
			static function ( $input ) {
				return self::envelope( array( 'count' => '2026-12-08' === $input['start_date'] ? 150 : 100 ) );
			},
			$this->schema()
		);
		$tile = array( 'source' => 'test_count', 'shape' => 'kpi', 'compare' => true, 'range' => array( 'start' => '2026-12-08', 'end' => '2026-12-14' ) );

		$payload = $this->service->run( $tile );

		$this->assertSame( 150, $payload['value'] );
		$this->assertSame( 100, $payload['previous'] );
		$this->assertSame( 50.0, $payload['delta_pct'] );
		$calls = $GLOBALS['specflux_mac_test_ability_calls'];
		$this->assertCount( 2, $calls );
		$this->assertSame( '2026-12-01', $calls[1][1]['start_date'], 'Previous period is the same length, ending the day before.' );
		$this->assertSame( '2026-12-07', $calls[1][1]['end_date'] );

		// Not asked for: no second run and no previous value.
		$GLOBALS['specflux_mac_test_ability_calls'] = array();
		unset( $tile['compare'] );
		$plain = $this->service->run( $tile );
		$this->assertCount( 1, $GLOBALS['specflux_mac_test_ability_calls'] );
		$this->assertNull( $plain['previous'] );
		$this->assertNull( $plain['delta_pct'] );
	}

	/**
	 * Comparison without explicit dates is skipped, and a failing previous run leaves the tile intact.
	 */
	public function test_compare_degrades_quietly(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
				'compare'   => 'rerun',
			)
		);
		$this->ability(
			static function () {
				return self::envelope( array( 'count' => 7 ) );
			},
			$this->schema()
		);
		$no_dates = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi', 'compare' => true ) );
		$this->assertSame( 7, $no_dates['value'] );
		$this->assertNull( $no_dates['previous'] );
		$this->assertCount( 1, $GLOBALS['specflux_mac_test_ability_calls'] );

		$GLOBALS['specflux_mac_test_ability_calls'] = array();
		$this->ability(
			static function ( $input ) {
				return '2026-12-08' === $input['start_date'] ? self::envelope( array( 'count' => 7 ) ) : new WP_Error( 'x', 'previous failed' );
			},
			$this->schema()
		);
		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi', 'compare' => true, 'range' => array( 'start' => '2026-12-08', 'end' => '2026-12-14' ) ) );
		$this->assertSame( 'ok', $payload['state'] );
		$this->assertNull( $payload['previous'] );
	}

	/**
	 * Abilities without an input schema get null; abilities with one get an array even when empty.
	 */
	public function test_input_shape_for_no_arguments(): void {
		$this->source(
			array(
				'available'    => static function () {
					return true;
				},
				'default_args' => array(),
			)
		);

		$this->ability(
			static function () {
				return self::envelope( array( 'count' => 1 ) );
			},
			null
		);
		$this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );
		$this->assertNull( $GLOBALS['specflux_mac_test_ability_calls'][0][1] );

		$GLOBALS['specflux_mac_test_ability_calls'] = array();
		$this->ability(
			static function () {
				return self::envelope( array( 'count' => 1 ) );
			},
			$this->schema()
		);
		$this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );
		$this->assertSame( array(), $GLOBALS['specflux_mac_test_ability_calls'][0][1] );
	}

	/**
	 * A source added through the filter by a third party runs like a core one.
	 */
	public function test_third_party_source(): void {
		$this->sources[] = array(
			'id'        => 'acme_visits',
			'label'     => 'Acme visits',
			'group'     => 'acme',
			'ability'   => 'acme/get-visits',
			'shapes'    => array( 'bar' ),
			'available' => static function () {
				return true;
			},
			'normalize' => static function ( $data, $shape ) {
				return Tile_Payload::bar( array_keys( $data ), array_values( $data ) );
			},
		);
		Tile_Source_Registry::reset();
		$this->ability(
			static function () {
				return array( 'a' => 3, 'b' => 4 );
			},
			array( 'type' => 'object', 'properties' => array() ),
			true,
			'acme/get-visits'
		);

		$payload = $this->service->run( array( 'source' => 'acme_visits', 'shape' => 'bar' ) );

		$this->assertSame( 'ok', $payload['state'] );
		$this->assertSame( array( 'a', 'b' ), $payload['labels'] );
		$this->assertSame( 'acme_visits', $payload['source'] );
	}

	/**
	 * A pinned answer with no adapter runs through the generic normalizer.
	 */
	public function test_generic_source(): void {
		$this->ability(
			static function () {
				return self::envelope( array( 'rows' => array( array( 'page' => '/a', 'views' => 3 ) ) ) );
			},
			array( 'type' => 'object', 'properties' => array() ),
			true,
			'acme/get-pages'
		);

		$payload = $this->service->run( array( 'source' => 'generic', 'ability' => 'acme/get-pages', 'shape' => 'table' ) );

		$this->assertSame( 'ok', $payload['state'] );
		$this->assertSame( 'generic', $payload['source'] );
		$this->assertSame( '/a', $payload['rows'][0]['page'] );

		$this->assertSame( 'tile_invalid_shape', $this->service->run( array( 'source' => 'generic', 'ability' => 'acme/get-pages', 'shape' => 'trend' ) )['reason'] );
		$this->assertSame( 'tile_unknown_source', $this->service->run( array( 'source' => 'generic', 'shape' => 'table' ) )['reason'] );
		$this->assertSame( 'not_connected', $this->service->run( array( 'source' => 'generic', 'ability' => 'acme/not-registered', 'shape' => 'table' ) )['state'] );
	}

	/**
	 * A pinned answer from a non-readonly ability is refused too.
	 */
	public function test_generic_source_refuses_non_readonly(): void {
		$this->ability(
			static function () {
				return self::envelope( array( 'done' => true ) );
			},
			array( 'type' => 'object', 'properties' => array() ),
			false,
			'acme/delete-everything'
		);

		$payload = $this->service->run( array( 'source' => 'generic', 'ability' => 'acme/delete-everything', 'shape' => 'kpi' ) );

		$this->assertSame( 'tile_not_readonly', $payload['reason'] );
		$this->assertSame( array(), $GLOBALS['specflux_mac_test_ability_calls'] );
	}

	/**
	 * Long messages are trimmed so a state stays small.
	 */
	public function test_long_error_messages_are_trimmed(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return new WP_Error( 'x', str_repeat( 'long ', 200 ) );
			},
			$this->schema()
		);

		$payload = $this->service->run( array( 'source' => 'test_count', 'shape' => 'kpi' ) );

		$this->assertLessThanOrEqual( Tile_Service::MAX_MESSAGE + 3, strlen( $payload['message'] ) );
	}

	/**
	 * Validation accepts a good tile and returns WP_Error for each kind of bad one.
	 */
	public function test_validate(): void {
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$this->ability(
			static function () {
				return self::envelope( array() );
			},
			$this->schema()
		);

		$this->assertTrue( $this->service->validate( array( 'source' => 'test_count', 'shape' => 'kpi', 'args' => array( 'limit' => 3 ) ) ) );
		$this->assertSame( array(), $GLOBALS['specflux_mac_test_ability_calls'], 'Validation does not run the ability.' );

		foreach ( array(
			'tile_unknown_source' => array( 'source' => 'nope', 'shape' => 'kpi' ),
			'tile_invalid_shape'  => array( 'source' => 'test_count', 'shape' => 'funnel' ),
			'tile_invalid_args'   => array( 'source' => 'test_count', 'shape' => 'kpi', 'args' => array( 'limit' => 'x' ) ),
		) as $code => $tile ) {
			$result = $this->service->validate( $tile );
			$this->assertInstanceOf( WP_Error::class, $result, $code );
			$this->assertSame( $code, $result->get_error_code() );
		}
	}

	/**
	 * A tile whose platform is not connected still validates (it renders as not connected); an available source with no ability does not.
	 */
	public function test_validate_without_a_registered_ability(): void {
		$this->source(
			array(
				'available' => static function () {
					return false;
				},
			)
		);
		$this->assertTrue( $this->service->validate( array( 'source' => 'test_count', 'shape' => 'kpi' ) ) );

		$this->sources = array();
		$this->source(
			array(
				'available' => static function () {
					return true;
				},
			)
		);
		$result = $this->service->validate( array( 'source' => 'test_count', 'shape' => 'kpi' ) );
		$this->assertSame( 'tile_ability_unavailable', $result->get_error_code() );
	}
}
