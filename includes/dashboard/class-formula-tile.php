<?php
/**
 * Formula tiles
 *
 * A Formula tile shows one figure worked out from other tiles on the same dashboard,
 * for example Revenue ÷ Paid orders. Its inputs are those tiles' CACHED values only:
 * a formula never runs an ability, never calls a platform and never writes to the
 * tile cache. It is recomputed from the cache every time it is asked for, so it can
 * never show a figure older than its inputs.
 *
 * Stored in the layout as a tile with source `formula`, shape `kpi` and
 *
 *   args: { "expression": "a / b", "unit": "auto", "inputs": { "a": "<tile id>", "b": "<tile id>" } }
 *
 * where unit is auto, number, currency, percent or ratio. An input can itself be a
 * formula tile (cycles are refused when the layout is saved, and evaluation stops
 * at MAX_DEPTH levels as a second guard). Inputs shown in percent count as
 * fractions (42.5% is 0.425) so formulas stay consistent; the percent unit multiplies
 * the result by 100 for display.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Validate, key and compute formula tiles.
 */
class Formula_Tile {

	/**
	 * Source id of a formula tile.
	 */
	const SOURCE = 'formula';

	/**
	 * Most inputs one formula can name.
	 */
	const MAX_INPUTS = 12;

	/**
	 * Most levels of formulas built on formulas.
	 */
	const MAX_DEPTH = 5;

	/**
	 * Result units.
	 */
	const UNITS = array( 'auto', 'number', 'currency', 'percent', 'ratio' );

	/**
	 * Whether a stored or requested tile is a formula tile.
	 *
	 * @param mixed $tile Tile or definition.
	 * @return bool
	 */
	public static function is_formula( $tile ) {
		return is_array( $tile ) && self::SOURCE === ( $tile['source'] ?? '' );
	}

	/**
	 * Clean the arguments of a formula tile.
	 *
	 * Anything that is not an expression, a unit and a map of input name to tile id is dropped.
	 *
	 * @param mixed $args Raw arguments.
	 * @return array { expression: string, unit: string, inputs: array<string,string> }
	 */
	public static function clean_args( $args ) {
		$args = is_object( $args ) ? (array) $args : ( is_array( $args ) ? $args : array() );

		$expression = isset( $args['expression'] ) && is_string( $args['expression'] ) ? sanitize_text_field( $args['expression'] ) : '';
		$unit       = isset( $args['unit'] ) && is_string( $args['unit'] ) && in_array( $args['unit'], self::UNITS, true ) ? $args['unit'] : 'auto';

		$inputs = array();
		$raw    = isset( $args['inputs'] ) ? $args['inputs'] : array();
		$raw    = is_object( $raw ) ? (array) $raw : ( is_array( $raw ) ? $raw : array() );
		foreach ( $raw as $name => $id ) {
			$name = is_string( $name ) ? strtolower( $name ) : '';
			if ( ! preg_match( '/^[a-z][a-z0-9_]{0,15}$/', $name ) || ! is_string( $id ) || count( $inputs ) >= self::MAX_INPUTS ) {
				continue;
			}

			$id = substr( preg_replace( '/[^a-z0-9_]/', '', strtolower( $id ) ), 0, 32 );
			if ( '' !== $id ) {
				$inputs[ $name ] = $id;
			}
		}

		return array(
			'expression' => $expression,
			'unit'       => $unit,
			'inputs'     => $inputs,
		);
	}

	/**
	 * The name a tile goes by: its title, else its source's label.
	 *
	 * @param array $tile Stored tile.
	 * @return string
	 */
	public static function label_for( array $tile ) {
		if ( '' !== (string) ( $tile['title'] ?? '' ) ) {
			return (string) $tile['title'];
		}

		$source_id = (string) ( $tile['source'] ?? '' );
		if ( self::SOURCE === $source_id ) {
			return __( 'Formula', 'specflux-marketing-analytics-chat' );
		}

		if ( Tile_Service::GENERIC_SOURCE === $source_id ) {
			return __( 'Pinned answer', 'specflux-marketing-analytics-chat' );
		}

		$source = Tile_Source_Registry::get( $source_id );

		return null === $source ? $source_id : $source['label'];
	}

	/**
	 * Check a formula tile against the tiles of its dashboard.
	 *
	 * @param array $tile  Clean tile (source formula).
	 * @param array $tiles Every clean tile of the layout, by id.
	 * @return true|WP_Error
	 */
	public static function validate( array $tile, array $tiles ) {
		$args = self::clean_args( $tile['args'] ?? array() );
		$id   = (string) ( $tile['id'] ?? '' );

		if ( empty( $args['inputs'] ) ) {
			return new WP_Error( 'formula_no_input', __( 'Choose at least one tile for the formula to use.', 'specflux-marketing-analytics-chat' ) );
		}

		foreach ( $args['inputs'] as $name => $input_id ) {
			if ( $input_id === $id ) {
				return new WP_Error( 'formula_cycle', __( 'A formula cannot use itself as an input.', 'specflux-marketing-analytics-chat' ) );
			}

			if ( ! isset( $tiles[ $input_id ] ) ) {
				return new WP_Error(
					'formula_unknown_tile',
					sprintf(
						/* translators: %s: the letter of a formula input. */
						__( 'Input %s points to a tile that is not on this dashboard.', 'specflux-marketing-analytics-chat' ),
						strtoupper( $name )
					)
				);
			}

			if ( 'kpi' !== ( $tiles[ $input_id ]['shape'] ?? '' ) ) {
				return new WP_Error(
					'formula_input_not_kpi',
					sprintf(
						/* translators: %s: the name of a tile. */
						__( '“%s” shows more than one figure. A formula can only use single-figure tiles.', 'specflux-marketing-analytics-chat' ),
						self::label_for( $tiles[ $input_id ] )
					)
				);
			}
		}

		$tree = Formula_Parser::parse( $args['expression'], array_keys( $args['inputs'] ) );
		if ( is_wp_error( $tree ) ) {
			return $tree;
		}

		if ( empty( Formula_Parser::inputs_used( $tree ) ) ) {
			return new WP_Error( 'formula_no_input', __( 'The formula needs at least one of the input tiles, not only numbers.', 'specflux-marketing-analytics-chat' ) );
		}

		$levels = self::chain( $id, $args['inputs'], $tiles, array( $id => true ) );
		if ( is_wp_error( $levels ) ) {
			return $levels;
		}

		if ( $levels > self::MAX_DEPTH ) {
			return new WP_Error( 'formula_too_deep', __( 'Formulas built on formulas can only go a few levels deep.', 'specflux-marketing-analytics-chat' ) );
		}

		return true;
	}

	/**
	 * Levels of formulas under one tile, or a cycle error.
	 *
	 * @param string $id     The formula's tile id.
	 * @param array  $inputs Its inputs (name => tile id).
	 * @param array  $tiles  Layout tiles by id.
	 * @param array  $path   Ids on the path so far, as id => true.
	 * @return int|WP_Error 1 for a formula over ordinary tiles, 2 for a formula over such a formula, and so on.
	 */
	private static function chain( $id, array $inputs, array $tiles, array $path ) {
		$deepest = 0;

		foreach ( $inputs as $input_id ) {
			if ( isset( $path[ $input_id ] ) ) {
				return new WP_Error( 'formula_cycle', __( 'Formulas cannot use each other in a circle.', 'specflux-marketing-analytics-chat' ) );
			}

			if ( ! isset( $tiles[ $input_id ] ) || ! self::is_formula( $tiles[ $input_id ] ) ) {
				continue;
			}

			$sub = self::clean_args( $tiles[ $input_id ]['args'] ?? array() );
			$res = self::chain( $input_id, $sub['inputs'], $tiles, $path + array( $input_id => true ) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$deepest = max( $deepest, $res );
		}

		return $deepest + 1;
	}

	/**
	 * Cache-style key for a formula definition: changes when anything that changes its answer changes.
	 *
	 * @param array $definition Formula definition (see Tile_Loader::definition()).
	 * @return string 32 hex characters.
	 */
	public static function key( array $definition ) {
		$formula = isset( $definition['formula'] ) && is_array( $definition['formula'] ) ? $definition['formula'] : array();
		$inputs  = array();

		foreach ( (array) ( $formula['inputs'] ?? array() ) as $name => $input ) {
			$inner          = isset( $input['definition'] ) && is_array( $input['definition'] ) ? $input['definition'] : null;
			$inputs[ $name ] = null === $inner ? ( $input['id'] ?? '' ) : Tile_Cache::key( $inner );
		}

		return substr(
			hash(
				'sha256',
				(string) wp_json_encode(
					array(
						'formula'  => $formula['expression'] ?? '',
						'unit'     => $formula['unit'] ?? 'auto',
						'inputs'   => $inputs,
						'range'    => array( $definition['range']['start'] ?? '', $definition['range']['end'] ?? '' ),
						'compare'  => ! empty( $definition['compare'] ),
					)
				)
			),
			0,
			32
		);
	}

	/**
	 * Work a formula out from its inputs' cached answers.
	 *
	 * @param array    $definition Formula definition: source, shape, range, compare and `formula` (expression, unit, inputs).
	 * @param callable $peek       `function ( array $input_definition ): array` returning Tile_Loader::peek() for an ordinary input. It must not run anything.
	 * @param int      $depth      Formula levels above this one.
	 * @return array { payload: array|null (null while an input has no cached answer), waiting: string (name of the first input without one), age: int (seconds, oldest input) }
	 */
	public static function compute( array $definition, callable $peek, $depth = 0 ) {
		$result = array(
			'payload' => null,
			'waiting' => '',
			'age'     => 0,
		);

		$formula = isset( $definition['formula'] ) && is_array( $definition['formula'] ) ? $definition['formula'] : array();
		$inputs  = isset( $formula['inputs'] ) && is_array( $formula['inputs'] ) ? $formula['inputs'] : array();

		$tree = Formula_Parser::parse( $formula['expression'] ?? '', array_keys( $inputs ) );
		if ( is_wp_error( $tree ) ) {
			$result['payload'] = Tile_Payload::state( Tile_Payload::STATE_ERROR, $tree->get_error_message(), $tree->get_error_code() );

			return $result;
		}

		$labels  = array();
		$values  = array();
		$before  = array();
		$has_old = true;

		foreach ( $inputs as $name => $input ) {
			$labels[ $name ] = (string) ( $input['label'] ?? $name );
		}

		foreach ( Formula_Parser::inputs_used( $tree ) as $name ) {
			$input = $inputs[ $name ];
			$label = $labels[ $name ];

			if ( ! empty( $input['too_deep'] ) ) {
				$result['payload'] = Tile_Payload::state(
					Tile_Payload::STATE_ERROR,
					sprintf(
						/* translators: %s: the name of a dashboard tile. */
						__( '“%s” is part of a loop of formulas, so it cannot be worked out.', 'specflux-marketing-analytics-chat' ),
						$label
					),
					'formula_cycle'
				);

				return $result;
			}

			if ( ! empty( $input['missing'] ) || ! isset( $input['definition'] ) || ! is_array( $input['definition'] ) ) {
				$result['payload'] = Tile_Payload::state(
					Tile_Payload::STATE_ERROR,
					sprintf(
						/* translators: %s: the name of a dashboard tile. */
						__( 'A tile this formula used was removed from the dashboard. Edit the formula to pick another tile for input %s.', 'specflux-marketing-analytics-chat' ),
						strtoupper( $name )
					),
					'formula_input_removed'
				);

				return $result;
			}

			$found = self::input_answer( $input['definition'], $peek, (int) $depth );
			if ( null === $found ) {
				$result['payload'] = Tile_Payload::state(
					Tile_Payload::STATE_ERROR,
					sprintf(
						/* translators: %s: the name of a dashboard tile. */
						__( '“%s” is part of a loop of formulas, so it cannot be worked out.', 'specflux-marketing-analytics-chat' ),
						$label
					),
					'formula_cycle'
				);

				return $result;
			}

			if ( null === $found['payload'] ) {
				if ( '' === $result['waiting'] ) {
					$result['waiting'] = $label;
				}
				continue;
			}

			$payload = $found['payload'];
			$result['age'] = max( $result['age'], (int) $found['age'] );

			// A formula under this one already explained what is wrong, naming the tile that caused it.
			if ( self::is_formula( $input['definition'] ) && Tile_Payload::is_state( $payload ) && 0 === strpos( (string) ( $payload['reason'] ?? '' ), 'formula_' ) ) {
				$result['payload'] = $payload;

				return $result;
			}

			$problem = self::input_problem( $payload, $label );
			if ( null !== $problem ) {
				$result['payload'] = $problem;

				return $result;
			}

			if ( Tile_Loader::range_applied( $input['definition'] ) && ( $input['definition']['range']['start'] ?? '' ) . '|' . ( $input['definition']['range']['end'] ?? '' ) !== ( $definition['range']['start'] ?? '' ) . '|' . ( $definition['range']['end'] ?? '' ) ) {
				$result['payload'] = Tile_Payload::state(
					Tile_Payload::STATE_ERROR,
					sprintf(
						/* translators: 1: the name of a dashboard tile, 2: its period, for example "Last 7 days". */
						__( '“%1$s” covers a different period (%2$s) from this formula. Give them the same period.', 'specflux-marketing-analytics-chat' ),
						$label,
						(string) ( $input['definition']['range_label'] ?? '' )
					),
					'formula_range_mismatch'
				);

				return $result;
			}

			$values[ $name ] = self::input_value( $payload['value'], (string) ( $payload['unit'] ?? '' ) );

			if ( isset( $payload['previous'] ) && is_numeric( $payload['previous'] ) ) {
				$before[ $name ] = self::input_value( $payload['previous'], (string) ( $payload['unit'] ?? '' ) );
			} else {
				$has_old = false;
			}
		}

		if ( '' !== $result['waiting'] ) {
			return $result;
		}

		$now = self::result( $tree, $values, $labels, (string) ( $formula['unit'] ?? 'auto' ) );
		if ( is_wp_error( $now ) ) {
			$code = $now->get_error_code();
			$type = 'formula_div_zero' === $code ? Tile_Payload::STATE_NO_DATA : Tile_Payload::STATE_ERROR;

			$result['payload'] = Tile_Payload::state( $type, $now->get_error_message(), $code );

			return $result;
		}

		$old = null;
		if ( $has_old && ! empty( $before ) ) {
			$old_result = self::result( $tree, $before, $labels, (string) ( $formula['unit'] ?? 'auto' ) );
			$old        = is_wp_error( $old_result ) ? null : $old_result['n'];
		}

		$result['payload'] = Tile_Payload::kpi( $now['n'], $now['unit'], $old );

		return $result;
	}

	/**
	 * A figure for an input in the formula's terms: a currency code, or a plain number (percent shown values count as fractions).
	 *
	 * @param mixed  $value Value.
	 * @param string $unit  The input tile's unit.
	 * @return array { n, cur }
	 */
	private static function input_value( $value, $unit ) {
		$n = (float) $value;

		if ( preg_match( '/^[A-Z]{3}$/', $unit ) ) {
			return array(
				'n'   => $n,
				'cur' => $unit,
			);
		}

		return array(
			'n'   => '%' === $unit ? $n / 100 : $n,
			'cur' => null,
		);
	}

	/**
	 * The cached answer of one input.
	 *
	 * @param array    $definition Input definition.
	 * @param callable $peek       Reads the cache for an ordinary tile.
	 * @param int      $depth      Formula levels above.
	 * @return array|null { payload: array|null, age: int }, or null when formulas are nested too deep.
	 */
	private static function input_answer( array $definition, callable $peek, $depth ) {
		if ( self::is_formula( $definition ) ) {
			if ( $depth + 1 >= self::MAX_DEPTH ) {
				return null;
			}

			$inner = self::compute( $definition, $peek, $depth + 1 );

			return array(
				'payload' => $inner['payload'],
				'age'     => $inner['age'],
			);
		}

		$peeked = $peek( $definition );

		return array(
			'payload' => isset( $peeked['payload'] ) && is_array( $peeked['payload'] ) ? $peeked['payload'] : null,
			'age'     => (int) ( $peeked['age'] ?? 0 ),
		);
	}

	/**
	 * A state to show when an input's answer cannot be used.
	 *
	 * @param array  $payload An input's payload.
	 * @param string $label   The input tile's name.
	 * @return array|null A typed state, or null when the payload is a usable number.
	 */
	private static function input_problem( array $payload, $label ) {
		$state = (string) ( $payload['state'] ?? '' );
		$why   = (string) ( $payload['reason'] ?? '' );

		switch ( $state ) {
			case Tile_Payload::STATE_OK:
				if ( 'kpi' !== ( $payload['shape'] ?? '' ) || ! isset( $payload['value'] ) || ! is_numeric( $payload['value'] ) ) {
					return Tile_Payload::state(
						Tile_Payload::STATE_ERROR,
						sprintf(
							/* translators: %s: the name of a dashboard tile. */
							__( '“%s” does not show a single figure, so a formula cannot use it.', 'specflux-marketing-analytics-chat' ),
							$label
						),
						'formula_input_not_kpi'
					);
				}

				return null;

			case Tile_Payload::STATE_NO_DATA:
				return Tile_Payload::state(
					Tile_Payload::STATE_NO_DATA,
					sprintf(
						/* translators: %s: the name of a dashboard tile. */
						__( '“%s” has no data for this period, so this cannot be worked out.', 'specflux-marketing-analytics-chat' ),
						$label
					),
					'' === $why ? 'formula_input_no_data' : 'formula_input_' . $why
				);

			case Tile_Payload::STATE_NOT_TRACKED:
				return Tile_Payload::state(
					Tile_Payload::STATE_NOT_TRACKED,
					sprintf(
						/* translators: %s: the name of a dashboard tile. */
						__( '“%s” is not tracked on this site, so this cannot be worked out.', 'specflux-marketing-analytics-chat' ),
						$label
					),
					'formula_input_not_tracked'
				);

			case Tile_Payload::STATE_NOT_CONNECTED:
				return Tile_Payload::state(
					Tile_Payload::STATE_NOT_CONNECTED,
					sprintf(
						/* translators: 1: the name of a dashboard tile, 2: what to connect, for example "Connect WooCommerce to show this tile". */
						__( '“%1$s”: %2$s', 'specflux-marketing-analytics-chat' ),
						$label,
						(string) ( $payload['message'] ?? '' )
					),
					$why
				);

			default:
				return Tile_Payload::state(
					Tile_Payload::STATE_ERROR,
					sprintf(
						/* translators: 1: the name of a dashboard tile, 2: the reason it failed. */
						__( '“%1$s” could not be loaded: %2$s', 'specflux-marketing-analytics-chat' ),
						$label,
						(string) ( $payload['message'] ?? '' )
					),
					'formula_input_error'
				);
		}
	}

	/**
	 * Evaluate a tree and put the result in the chosen unit.
	 *
	 * @param array                $tree   Parsed expression.
	 * @param array                $values Input values.
	 * @param array<string,string> $labels Input labels.
	 * @param string               $unit   One of UNITS.
	 * @return array|WP_Error { n: float, unit: string }
	 */
	private static function result( array $tree, array $values, array $labels, $unit ) {
		$value = Formula_Parser::evaluate( $tree, $values, $labels );
		if ( is_wp_error( $value ) ) {
			return $value;
		}

		$cur = $value['cur'];
		$n   = $value['n'];

		switch ( $unit ) {
			case 'currency':
				if ( null === $cur ) {
					return new WP_Error( 'formula_unit_mismatch', __( 'The result is not an amount of money, so it cannot be shown as currency. Choose Number, Percent or Ratio.', 'specflux-marketing-analytics-chat' ) );
				}

				return array(
					'n'    => $n,
					'unit' => $cur,
				);

			case 'number':
			case 'percent':
			case 'ratio':
				if ( null !== $cur ) {
					return new WP_Error(
						'formula_unit_mismatch',
						sprintf(
							/* translators: %s: a currency code. */
							__( 'The result is an amount in %s. Set the unit to Currency (or Automatic) so the currency is not lost.', 'specflux-marketing-analytics-chat' ),
							$cur
						)
					);
				}

				if ( 'percent' === $unit ) {
					return array(
						'n'    => $n * 100,
						'unit' => '%',
					);
				}

				return array(
					'n'    => $n,
					'unit' => 'ratio' === $unit ? 'x' : '',
				);

			default:
				return array(
					'n'    => $n,
					'unit' => null === $cur ? '' : $cur,
				);
		}
	}
}
