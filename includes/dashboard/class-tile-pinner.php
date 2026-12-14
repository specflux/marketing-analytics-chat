<?php
/**
 * Tile Pinner
 *
 * Turns a tool call from the chat (an ability name and the arguments the assistant used)
 * into a dashboard tile.
 *
 * Which source: the ability's own sources (Tile_Source_Registry::for_ability()) are tried
 * first. A source fits when the arguments that say WHAT is asked for (everything except the
 * dates and the row limit) are the ones the source builds in, for the shape in question.
 * "Sessions by channel" from Google Analytics 4 therefore becomes the Sessions by channel
 * source, while a call with any other metric or dimension becomes a generic pinned answer
 * (Generic_Tile_Normalizer) that keeps every argument the assistant used.
 *
 * Which dates: when the ability takes start_date and end_date, the dates in the question
 * become the tile's own range if they map cleanly:
 * - start_date and end_date, or a date_range of "YYYY-MM-DD,YYYY-MM-DD" or one "YYYY-MM-DD": that exact range;
 * - date_range of 7daysAgo, 30daysAgo or 90daysAgo: the Last 7, 30 or 90 days preset;
 * - anything else ("28daysAgo", only a start date, "yesterday"): no range of its own, the tile follows the dashboard's.
 * An ability that has its own period argument (no start_date and end_date) keeps it as an argument.
 *
 * Only read-only abilities can be pinned, and the finished tile is always checked with
 * Tile_Service::validate(), the same check a saved layout goes through.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use Specflux_Marketing_Analytics\Chat\Tool_Policy;
use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Maps chat tool calls to tiles and pins them to dashboards.
 */
class Tile_Pinner {

	/**
	 * Arguments that choose the period or the number of rows, not what is measured.
	 */
	const NEUTRAL_KEYS = array( 'start_date', 'end_date', 'date_range', 'dates', 'limit' );

	/**
	 * Arguments that only choose which platform an ability reads. When the assistant leaves one out the ability picks
	 * the active platform itself, so the source that names it still fits (a store source, with the store it reads).
	 */
	const SELECTOR_KEYS = array( 'store' );

	/**
	 * Abilities whose answer is not a figure (the dashboard proposal answers with a button), so they are never pinned.
	 */
	const NOT_PINNABLE = array( 'marketing-analytics/propose-dashboard' );

	/**
	 * Relative periods that are exactly a dashboard preset.
	 */
	const PRESET_FOR = array(
		'7daysAgo'  => '7d',
		'30daysAgo' => '30d',
		'90daysAgo' => '90d',
	);

	/**
	 * Validator and runner.
	 *
	 * @var Tile_Service
	 */
	private $service;

	/**
	 * Dashboard storage.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param Tile_Service|null    $service Service.
	 * @param Dashboard_Store|null $store   Store.
	 */
	public function __construct( ?Tile_Service $service = null, ?Dashboard_Store $store = null ) {
		$this->service = $service ?? new Tile_Service();
		$this->store   = $store ?? new Dashboard_Store();
	}

	/**
	 * Work out the tile a tool call becomes.
	 *
	 * @param mixed $tool      Tool name as the chat shows it (`marketing-analytics/get-ga4-metrics` or core's `wpab__marketing-analytics__get-ga4-metrics`).
	 * @param mixed $arguments Arguments the assistant used.
	 * @param bool  $probe     For a generic answer: run it and offer only the shapes that draw. Costs one ability run per shape.
	 * @return array|WP_Error { ability, source, source_label, title, args, range (spec|null), range_note, shapes }
	 */
	public function plan( $tool, $arguments, $probe = false ) {
		$name = is_string( $tool ) ? Tool_Policy::canonical_name( $tool ) : '';
		if ( ! preg_match( '#^[a-z0-9_-]+/[a-z0-9_-]+$#', $name ) ) {
			return new WP_Error( 'pin_unknown_tool', __( 'That tool call cannot be pinned.', 'specflux-marketing-analytics-chat' ) );
		}

		if ( in_array( $name, self::NOT_PINNABLE, true ) ) {
			return new WP_Error( 'pin_not_pinnable', __( 'That answer is a proposal, not a figure, so it cannot be pinned.', 'specflux-marketing-analytics-chat' ) );
		}

		if ( null === $arguments ) {
			$arguments = array();
		}
		if ( ! is_array( $arguments ) ) {
			return new WP_Error( 'tile_invalid_args', __( 'Tile arguments must be an object.', 'specflux-marketing-analytics-chat' ) );
		}

		$ability = Tile_Source_Registry::find_ability( $name );
		if ( null === $ability ) {
			return new WP_Error( 'tile_ability_unavailable', __( 'That ability is not available on this site, so it cannot be pinned.', 'specflux-marketing-analytics-chat' ) );
		}

		$meta = $ability->get_meta();
		if ( true !== ( $meta['annotations']['readonly'] ?? null ) ) {
			return new WP_Error( 'tile_not_readonly', __( 'Dashboard tiles can only run read-only abilities.', 'specflux-marketing-analytics-chat' ) );
		}

		$arguments = map_deep( $arguments, array( Dashboard_Layout::class, 'clean_arg' ) );
		$schema    = (array) $ability->get_input_schema();
		$props     = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();

		$dates = self::map_dates( $arguments, isset( $props['start_date'], $props['end_date'] ) );
		$args  = $dates['args'];

		// An argument the assistant left out has the ability's default, so a source is matched on what the call really asked for.
		$defaults = array();
		foreach ( $props as $key => $prop ) {
			if ( is_array( $prop ) && array_key_exists( 'default', $prop ) ) {
				$defaults[ $key ] = $prop['default'];
			}
		}

		$match = $this->best_source( $name, $args, $defaults );
		if ( null === $match ) {
			$source_id    = Tile_Service::GENERIC_SOURCE;
			$source_label = __( 'Pinned answer', 'specflux-marketing-analytics-chat' );
			$shapes       = Generic_Tile_Normalizer::SHAPES;
			$title        = self::title_for( $name, (string) ( $meta['label'] ?? '' ), $ability );
		} else {
			$source_id    = $match['source']['id'];
			$source_label = $match['source']['label'];
			$shapes       = $match['shapes'];
			$title        = '';
		}

		$plan = array(
			'ability'      => $name,
			'source'       => $source_id,
			'source_label' => $source_label,
			'title'        => $title,
			'args'         => $args,
			'range'        => $dates['range'],
			'range_note'   => $dates['note'],
			'shapes'       => array(),
		);

		// Every shape on offer must pass the same check a saved tile passes.
		$last_error = null;
		foreach ( $shapes as $shape ) {
			$valid = $this->service->validate( $this->tile( $plan, $shape ) );
			if ( is_wp_error( $valid ) ) {
				$last_error = $valid;
				continue;
			}
			$plan['shapes'][] = $shape;
		}

		if ( empty( $plan['shapes'] ) ) {
			return $last_error ?? new WP_Error( 'tile_invalid_shape', __( 'This answer cannot be shown as a tile.', 'specflux-marketing-analytics-chat' ) );
		}

		if ( $probe && Tile_Service::GENERIC_SOURCE === $source_id ) {
			$plan['shapes'] = $this->shapes_that_draw( $plan );
			if ( empty( $plan['shapes'] ) ) {
				return new WP_Error( 'tile_unsupported_shape', __( 'This answer has no figures that can be shown as a tile. Try a tool that returns a number, a ranked list or a breakdown.', 'specflux-marketing-analytics-chat' ) );
			}
		}

		return $plan;
	}

	/**
	 * Pin a tool call to a dashboard (an existing one, or a new one).
	 *
	 * @param mixed $tool         Tool name.
	 * @param mixed $arguments    Arguments.
	 * @param mixed $shape        Shape the user chose.
	 * @param int   $dashboard_id Existing dashboard, or 0 to create one.
	 * @param mixed $new_title    Name of the new dashboard (only when `$dashboard_id` is 0).
	 * @param mixed $tile_title   Optional tile title.
	 * @return array|WP_Error { dashboard_id, dashboard_title, tile_id, shape }
	 */
	public function pin( $tool, $arguments, $shape, $dashboard_id, $new_title = '', $tile_title = '' ) {
		// Never trust what the preview said: plan again from the raw tool call.
		$plan = $this->plan( $tool, $arguments );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		if ( ! is_string( $shape ) || ! in_array( $shape, $plan['shapes'], true ) ) {
			return new WP_Error( 'tile_invalid_shape', __( 'This data source cannot be shown in that shape.', 'specflux-marketing-analytics-chat' ) );
		}

		$tile = $this->tile( $plan, $shape );

		$tile_title = is_string( $tile_title ) ? sanitize_text_field( $tile_title ) : '';
		if ( '' !== $tile_title ) {
			$tile['title'] = $tile_title;
		}

		$dashboard_id = (int) $dashboard_id;
		if ( $dashboard_id > 0 ) {
			$dashboard = $this->store->get( $dashboard_id );
			if ( null === $dashboard ) {
				return new WP_Error( 'not_found', __( 'That dashboard no longer exists.', 'specflux-marketing-analytics-chat' ) );
			}

			$layout            = $dashboard['layout'];
			$layout['tiles'][] = $tile;
			$saved             = $this->store->save_layout( $dashboard_id, $layout );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			$last = end( $saved['tiles'] );

			return array(
				'dashboard_id'    => $dashboard_id,
				'dashboard_title' => $dashboard['title'],
				'tile_id'         => is_array( $last ) ? (string) $last['id'] : '',
				'shape'           => $shape,
			);
		}

		$title = is_string( $new_title ) ? sanitize_text_field( $new_title ) : '';
		if ( '' === $title ) {
			return new WP_Error( 'invalid_title', __( 'Give the dashboard a name.', 'specflux-marketing-analytics-chat' ) );
		}

		$layout          = Dashboard_Layout::defaults();
		$layout['tiles'] = array( $tile );
		$clean           = Dashboard_Layout::sanitize( $layout, array(), $this->service );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$id = $this->store->create( $title, $clean );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		return array(
			'dashboard_id'    => (int) $id,
			'dashboard_title' => $title,
			'tile_id'         => (string) $clean['tiles'][0]['id'],
			'shape'           => $shape,
		);
	}

	/**
	 * Split the dates out of the arguments.
	 *
	 * @param array $args           Arguments.
	 * @param bool  $takes_range    Whether the ability takes start_date and end_date (so the tile's range applies to it).
	 * @return array { args, range (spec|null), note }
	 */
	public static function map_dates( array $args, $takes_range ) {
		if ( ! $takes_range ) {
			return array(
				'args'  => $args,
				'range' => null,
				'note'  => __( 'This answer sets its own period, so the dashboard date range does not apply to it.', 'specflux-marketing-analytics-chat' ),
			);
		}

		$start      = $args['start_date'] ?? null;
		$end        = $args['end_date'] ?? null;
		$date_range = $args['date_range'] ?? null;
		unset( $args['start_date'], $args['end_date'], $args['date_range'] );

		$follows = __( 'This tile follows the dashboard date range.', 'specflux-marketing-analytics-chat' );

		if ( self::is_date( $start ) && self::is_date( $end ) ) {
			return self::custom( $args, $start, $end );
		}

		if ( is_string( $date_range ) && '' !== $date_range ) {
			if ( isset( self::PRESET_FOR[ $date_range ] ) ) {
				$preset = self::PRESET_FOR[ $date_range ];

				return array(
					'args'  => $args,
					'range' => array( 'preset' => $preset ),
					'note'  => sprintf(
						/* translators: %s: a period such as "Last 30 days". */
						__( 'Period from the question: %s.', 'specflux-marketing-analytics-chat' ),
						Dashboard_Range::labels( false )[ $preset ]
					),
				);
			}

			$parts = explode( ',', $date_range );
			if ( 2 === count( $parts ) && self::is_date( $parts[0] ) && self::is_date( $parts[1] ) ) {
				return self::custom( $args, $parts[0], $parts[1] );
			}
			if ( 1 === count( $parts ) && self::is_date( $parts[0] ) ) {
				return self::custom( $args, $parts[0], $parts[0] );
			}

			return array(
				'args'  => $args,
				'range' => null,
				'note'  => sprintf(
					/* translators: %s: the period the question used, for example "28daysAgo". */
					__( 'The question used "%s", which is not one of the dashboard ranges. This tile follows the dashboard date range.', 'specflux-marketing-analytics-chat' ),
					$date_range
				),
			);
		}

		return array(
			'args'  => $args,
			'range' => null,
			'note'  => $follows,
		);
	}

	/**
	 * A custom range result.
	 *
	 * @param array  $args  Arguments without dates.
	 * @param string $start Start.
	 * @param string $end   End.
	 * @return array
	 */
	private static function custom( array $args, $start, $end ) {
		if ( $start > $end ) {
			return array(
				'args'  => $args,
				'range' => null,
				'note'  => __( 'The dates in the question run backwards, so this tile follows the dashboard date range.', 'specflux-marketing-analytics-chat' ),
			);
		}

		return array(
			'args'  => $args,
			'range' => array(
				'preset' => 'custom',
				'start'  => $start,
				'end'    => $end,
			),
			'note'  => sprintf(
				/* translators: 1: start date, 2: end date. */
				__( 'Period from the question: %1$s to %2$s.', 'specflux-marketing-analytics-chat' ),
				$start,
				$end
			),
		);
	}

	/**
	 * The raw tile for a plan and a shape.
	 *
	 * @param array  $plan  Plan.
	 * @param string $shape Shape.
	 * @return array
	 */
	private function tile( array $plan, $shape ) {
		return array(
			'source'  => $plan['source'],
			'shape'   => $shape,
			'args'    => $plan['args'],
			'ability' => Tile_Service::GENERIC_SOURCE === $plan['source'] ? $plan['ability'] : '',
			'title'   => $plan['title'],
			'size'    => Dashboard_Layout::default_size( $shape ),
			'range'   => $plan['range'],
			'compare' => null,
		);
	}

	/**
	 * The source that best fits the arguments, with the shapes it can show for them.
	 *
	 * @param string $ability  Ability name.
	 * @param array  $args     Arguments without dates.
	 * @param array  $defaults Defaults the ability's input schema declares, by argument name.
	 * @return array|null { source, shapes }, or null when no source of the ability fits.
	 */
	private function best_source( $ability, array $args, array $defaults = array() ) {
		$identity = array_diff_key( array_merge( $defaults, $args ), array_flip( self::NEUTRAL_KEYS ) );
		$best     = null;
		$best_n   = -1;

		$limit = $args['limit'] ?? $defaults['limit'] ?? null;

		foreach ( Tile_Source_Registry::for_ability( $ability ) as $source ) {
			// A source that reads one total (limit 1) is not what a call for a ranked list asked for.
			if ( 1 === ( $source['default_args']['limit'] ?? null ) && 1 !== $limit ) {
				continue;
			}

			$shapes = array();
			$score  = 0;

			foreach ( $source['shapes'] as $shape ) {
				$built = array_diff_key( array_merge( $source['default_args'], $source['shape_args'][ $shape ] ?? array() ), array_flip( self::NEUTRAL_KEYS ) );
				foreach ( self::SELECTOR_KEYS as $selector ) {
					if ( ! array_key_exists( $selector, $identity ) ) {
						unset( $built[ $selector ] );
					}
				}
				if ( self::same( $built, $identity ) ) {
					$shapes[] = $shape;
					$score    = count( $built ) + 1;
				}
			}

			// Prefer the source that builds in the most arguments; sources that can run now win a tie.
			$score = $score * 2 + ( ! empty( $shapes ) && Tile_Source_Registry::is_available( $source ) ? 1 : 0 );
			if ( ! empty( $shapes ) && $score > $best_n ) {
				$best   = array(
					'source' => $source,
					'shapes' => $shapes,
				);
				$best_n = $score;
			}
		}

		return $best;
	}

	/**
	 * Whether two argument maps hold the same keys and values, in any key order.
	 *
	 * @param array $a Map.
	 * @param array $b Map.
	 * @return bool
	 */
	private static function same( array $a, array $b ) {
		if ( count( $a ) !== count( $b ) ) {
			return false;
		}

		return Dashboard_Layout::ksort_deep( $a ) === Dashboard_Layout::ksort_deep( $b );
	}

	/**
	 * Shapes a generic answer can really be drawn in, found by running it.
	 *
	 * @param array $plan Plan.
	 * @return string[]
	 */
	private function shapes_that_draw( array $plan ) {
		$range = Dashboard_Range::resolve( $plan['range'] ?? Dashboard_Range::default_spec() );
		$ok    = array();

		foreach ( $plan['shapes'] as $shape ) {
			$payload = $this->service->run(
				array_merge(
					$this->tile( $plan, $shape ),
					array(
						'range'   => array(
							'start' => $range['start'],
							'end'   => $range['end'],
						),
						'compare' => false,
					)
				)
			);

			if ( Tile_Payload::STATE_OK === ( $payload['state'] ?? '' ) ) {
				$ok[] = $shape;
			}
		}

		return $ok;
	}

	/**
	 * A readable default title for a pinned answer.
	 *
	 * @param string $name    Ability name.
	 * @param string $label   Ability label, when it has one.
	 * @param object $ability WP_Ability.
	 * @return string
	 */
	private static function title_for( $name, $label, $ability ) {
		if ( '' === $label && is_object( $ability ) && method_exists( $ability, 'get_label' ) ) {
			$label = (string) $ability->get_label();
		}

		if ( '' === $label ) {
			$short = substr( $name, (int) strrpos( $name, '/' ) + 1 );
			$label = ucfirst( str_replace( '-', ' ', $short ) );
		}

		return function_exists( 'mb_substr' ) ? mb_substr( $label, 0, Dashboard_Layout::MAX_TITLE ) : substr( $label, 0, Dashboard_Layout::MAX_TITLE );
	}

	/**
	 * Whether a value is a real Y-m-d date.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	private static function is_date( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}

		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );

		return false !== $date && $date->format( 'Y-m-d' ) === $value;
	}
}
