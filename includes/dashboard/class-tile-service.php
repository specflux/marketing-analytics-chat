<?php
/**
 * Tile Service
 *
 * Takes a tile definition, runs the ability behind it and hands back the
 * normalized payload for the tile's shape. It never throws and never returns
 * a WP_Error from run(): every way a tile can fail is a typed state. It does
 * no caching, scheduling or rendering; those belong to later dashboard items.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Validates and runs dashboard tiles.
 *
 * A tile definition is an array:
 * - source  (string)  A Tile_Source_Registry id, or `generic` for a pinned answer from an ability with no adapter.
 * - shape   (string)  One of the source's shapes.
 * - args    (array)   Ability arguments, merged over the source's defaults. Keys the ability's input_schema does not declare are refused.
 * - range   (array)   Optional `{ start: Y-m-d, end: Y-m-d }`. Written into the ability's `start_date` and `end_date` when it declares them.
 * - compare (bool)    Optional. For sources whose previous period is not in the result, run the ability a second time for the period before `range`.
 * - ability (string)  Only for `generic`: the ability to run.
 */
class Tile_Service {

	/**
	 * Source id for a pinned answer with no adapter.
	 */
	const GENERIC_SOURCE = 'generic';

	/**
	 * Longest error message a tile state carries.
	 */
	const MAX_MESSAGE = 300;

	/**
	 * Run a tile and return its payload.
	 *
	 * @param array $tile Tile definition.
	 * @return array Payload with `state`, `shape`, `source` and `generated_at`; a typed state (never a thrown error) on any failure.
	 */
	public function run( array $tile ) {
		try {
			$payload = $this->execute( $tile );
		} catch ( \Throwable $e ) {
			$payload = Tile_Payload::state( Tile_Payload::STATE_ERROR, $e->getMessage(), 'exception' );
		}

		return $this->finish( $payload, $tile );
	}

	/**
	 * Check a tile definition without running it (for saving a tile).
	 *
	 * Fails on an unknown source, a shape the source does not offer, an ability that is not readonly,
	 * and arguments that do not satisfy the ability's input_schema. A tile whose ability is not
	 * registered because its platform is not connected still passes: it renders as "Not connected".
	 *
	 * @param array $tile Tile definition.
	 * @return true|WP_Error
	 */
	public function validate( array $tile ) {
		$resolved = $this->resolve( $tile );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$ability = Tile_Source_Registry::find_ability( $resolved['source']['ability'] );
		if ( null === $ability ) {
			if ( self::GENERIC_SOURCE === $resolved['source']['id'] || Tile_Source_Registry::is_available( $resolved['source'] ) ) {
				return new WP_Error( 'tile_ability_unavailable', __( 'The ability behind this tile is not registered.', 'specflux-marketing-analytics-chat' ) );
			}

			return true;
		}

		$checked = $this->check( $resolved['source'], $resolved['shape'], $tile, $ability );

		return is_wp_error( $checked ) ? $checked : true;
	}

	/**
	 * Run the tile and produce an un-stamped payload.
	 *
	 * @param array $tile Tile definition.
	 * @return array
	 */
	private function execute( array $tile ) {
		$resolved = $this->resolve( $tile );
		if ( is_wp_error( $resolved ) ) {
			return Tile_Payload::state( Tile_Payload::STATE_ERROR, $resolved->get_error_message(), $resolved->get_error_code() );
		}

		$source = $resolved['source'];
		$shape  = $resolved['shape'];

		if ( ! Tile_Source_Registry::is_available( $source ) ) {
			return Tile_Payload::state(
				Tile_Payload::STATE_NOT_CONNECTED,
				sprintf(
					/* translators: %s: the data source, for example "Google Analytics 4". */
					__( 'Connect %s to show this tile', 'specflux-marketing-analytics-chat' ),
					Tile_Source_Registry::group_label( $source['group'] )
				),
				$source['group'] . '_not_connected'
			);
		}

		$ability = Tile_Source_Registry::find_ability( $source['ability'] );
		if ( null === $ability ) {
			return Tile_Payload::state( Tile_Payload::STATE_ERROR, __( 'The ability behind this tile is not registered.', 'specflux-marketing-analytics-chat' ), 'tile_ability_unavailable' );
		}

		$checked = $this->check( $source, $shape, $tile, $ability );
		if ( is_wp_error( $checked ) ) {
			return Tile_Payload::state( Tile_Payload::STATE_ERROR, $checked->get_error_message(), $checked->get_error_code() );
		}

		$args    = $checked['args'];
		$decoded = Ability_Result::decode( $ability->execute( $this->input_for( $ability, $args ) ) );
		if ( ! $decoded['ok'] ) {
			return Tile_Payload::state( Tile_Payload::STATE_ERROR, $decoded['message'], $decoded['code'] );
		}

		return call_user_func( $source['normalize'], $decoded['data'], $shape, $this->previous( $source, $tile, $ability, $args ) );
	}

	/**
	 * Find the source and shape a tile names.
	 *
	 * @param array $tile Tile definition.
	 * @return array{source: array, shape: string}|WP_Error
	 */
	private function resolve( array $tile ) {
		$id = isset( $tile['source'] ) && is_string( $tile['source'] ) ? $tile['source'] : '';

		if ( self::GENERIC_SOURCE === $id ) {
			$ability = isset( $tile['ability'] ) && is_string( $tile['ability'] ) ? $tile['ability'] : '';
			if ( '' === $ability ) {
				return new WP_Error( 'tile_unknown_source', __( 'A pinned answer needs the name of the ability it came from.', 'specflux-marketing-analytics-chat' ) );
			}

			$source = array(
				'id'           => self::GENERIC_SOURCE,
				'label'        => __( 'Pinned answer', 'specflux-marketing-analytics-chat' ),
				'group'        => 'chat',
				'ability'      => $ability,
				'shapes'       => Generic_Tile_Normalizer::SHAPES,
				'default_args' => array(),
				'shape_args'   => array(),
				'available'    => null,
				'compare'      => 'native',
				'normalize'    => array( Generic_Tile_Normalizer::class, 'normalize' ),
				'description'  => '',
			);
		} else {
			$source = Tile_Source_Registry::get( $id );
			if ( null === $source ) {
				return new WP_Error( 'tile_unknown_source', __( 'This tile\'s data source is not available.', 'specflux-marketing-analytics-chat' ) );
			}
		}

		$shape = $tile['shape'] ?? null;
		if ( ! Tile_Payload::is_shape( $shape ) || ! in_array( $shape, $source['shapes'], true ) ) {
			return new WP_Error( 'tile_invalid_shape', __( 'This data source cannot be shown in that shape.', 'specflux-marketing-analytics-chat' ) );
		}

		return array(
			'source' => $source,
			'shape'  => $shape,
		);
	}

	/**
	 * Refuse a non-readonly ability, then build and validate the arguments.
	 *
	 * @param array  $source  Source entry.
	 * @param string $shape   Shape.
	 * @param array  $tile    Tile definition.
	 * @param object $ability WP_Ability.
	 * @return array{args: array}|WP_Error
	 */
	private function check( array $source, $shape, array $tile, $ability ) {
		$meta = $ability->get_meta();
		if ( true !== ( $meta['annotations']['readonly'] ?? null ) ) {
			return new WP_Error( 'tile_not_readonly', __( 'Dashboard tiles can only run read-only abilities.', 'specflux-marketing-analytics-chat' ) );
		}

		$tile_args = $tile['args'] ?? array();
		if ( ! is_array( $tile_args ) ) {
			return new WP_Error( 'tile_invalid_args', __( 'Tile arguments must be an object.', 'specflux-marketing-analytics-chat' ) );
		}

		$args       = array_merge( $source['default_args'], $source['shape_args'][ $shape ] ?? array(), $tile_args );
		$schema     = (array) $ability->get_input_schema();
		$properties = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();

		$range = $this->range( $tile );
		if ( null !== $range ) {
			foreach ( array(
				'start_date' => $range[0],
				'end_date'   => $range[1],
			) as $key => $value ) {
				if ( isset( $properties[ $key ] ) ) {
					$args[ $key ] = $value;
				}
			}
		}

		$unknown = array_diff( array_keys( $args ), array_keys( $properties ) );
		if ( ! empty( $unknown ) ) {
			return new WP_Error(
				'tile_invalid_args',
				sprintf(
					/* translators: %s: comma-separated argument names. */
					__( 'The ability does not accept: %s', 'specflux-marketing-analytics-chat' ),
					implode( ', ', array_map( 'strval', $unknown ) )
				)
			);
		}

		if ( ! empty( $schema ) && method_exists( $ability, 'validate_input' ) ) {
			$valid = $ability->validate_input( $args );
			if ( is_wp_error( $valid ) ) {
				return new WP_Error( 'tile_invalid_args', $valid->get_error_message() );
			}
		}

		return array( 'args' => $args );
	}

	/**
	 * Input to hand to WP_Ability::execute().
	 *
	 * Core rejects null for an ability that declares an object schema and an empty array for one that
	 * declares none, so the shape of "no arguments" depends on the ability.
	 *
	 * @param object $ability WP_Ability.
	 * @param array  $args    Arguments.
	 * @return array|null
	 */
	private function input_for( $ability, array $args ) {
		$schema = (array) $ability->get_input_schema();

		return ( empty( $schema ) && empty( $args ) ) ? null : $args;
	}

	/**
	 * Decoded result for the period before the tile's, when the source needs a second run to compare.
	 *
	 * Returns null whenever the comparison is not requested, not possible (no explicit dates) or fails;
	 * a missing previous period leaves the tile's previous value and delta empty rather than zero.
	 *
	 * @param array  $source  Source entry.
	 * @param array  $tile    Tile definition.
	 * @param object $ability WP_Ability.
	 * @param array  $args    Arguments of the current run.
	 * @return mixed Decoded previous result, or null.
	 */
	private function previous( array $source, array $tile, $ability, array $args ) {
		if ( empty( $tile['compare'] ) || 'rerun' !== $source['compare'] ) {
			return null;
		}

		if ( ! isset( $args['start_date'], $args['end_date'] ) || ! $this->is_date( $args['start_date'] ) || ! $this->is_date( $args['end_date'] ) ) {
			return null;
		}

		$start = new \DateTimeImmutable( $args['start_date'] );
		$end   = new \DateTimeImmutable( $args['end_date'] );
		$days  = (int) $start->diff( $end )->days + 1;

		$prev_end   = $start->modify( '-1 day' );
		$prev_start = $prev_end->modify( '-' . ( $days - 1 ) . ' days' );

		$previous_args               = $args;
		$previous_args['start_date'] = $prev_start->format( 'Y-m-d' );
		$previous_args['end_date']   = $prev_end->format( 'Y-m-d' );

		$decoded = Ability_Result::decode( $ability->execute( $this->input_for( $ability, $previous_args ) ) );

		return $decoded['ok'] ? $decoded['data'] : null;
	}

	/**
	 * The tile's date range as [start, end], or null when absent or malformed.
	 *
	 * @param array $tile Tile definition.
	 * @return array|null
	 */
	private function range( array $tile ) {
		$range = $tile['range'] ?? null;
		if ( ! is_array( $range ) ) {
			return null;
		}

		$start = $range['start'] ?? ( $range[0] ?? null );
		$end   = $range['end'] ?? ( $range[1] ?? null );
		if ( ! $this->is_date( $start ) || ! $this->is_date( $end ) || $start > $end ) {
			return null;
		}

		return array( $start, $end );
	}

	/**
	 * Whether a value is a real Y-m-d date.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	private function is_date( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}

		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );

		return false !== $date && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * Stamp the payload and make sure it is well-formed.
	 *
	 * @param mixed $payload Whatever the normalizer returned.
	 * @param array $tile    Tile definition.
	 * @return array
	 */
	private function finish( $payload, array $tile ) {
		$shape = isset( $tile['shape'] ) && is_string( $tile['shape'] ) ? $tile['shape'] : '';

		$well_formed = is_array( $payload ) && isset( $payload['state'] )
			&& ( Tile_Payload::is_state( $payload ) || ( Tile_Payload::STATE_OK === $payload['state'] && ( $payload['shape'] ?? null ) === $shape ) );

		if ( ! $well_formed ) {
			$payload = Tile_Payload::state( Tile_Payload::STATE_ERROR, __( 'The tile\'s data source returned an unreadable result', 'specflux-marketing-analytics-chat' ), 'bad_normalizer_output' );
		}

		if ( isset( $payload['message'] ) && strlen( $payload['message'] ) > self::MAX_MESSAGE ) {
			$payload['message'] = substr( $payload['message'], 0, self::MAX_MESSAGE - 1 ) . '…';
		}

		$payload['shape']        = $shape;
		$payload['source']       = isset( $tile['source'] ) && is_string( $tile['source'] ) ? $tile['source'] : '';
		$payload['generated_at'] = time();

		return $payload;
	}
}
