<?php
/**
 * Google Business Profile Abilities (Beta)
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Abilities;

use Specflux_Marketing_Analytics\API_Clients\GBP_Client;
use Specflux_Marketing_Analytics\Credentials\Credential_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Registers Google Business Profile MCP abilities.
 *
 * Every figure is an aggregate over the locations chosen on the Connections
 * screen. Reviews are reduced to a count and an average rating; reviewer names
 * and comments are never read.
 */
class GBP_Abilities {

	/**
	 * Default window in days
	 */
	const DEFAULT_DAYS = 28;

	/**
	 * Longest window in days
	 */
	const MAX_DAYS = 366;

	/**
	 * Days the newest data is held back; Google publishes these figures a few days late.
	 */
	const LAG_DAYS = 3;

	/**
	 * Register the abilities, once Google Business Profile is connected
	 */
	public function register() {
		if ( ! ( new Credential_Manager() )->has_credentials( 'gbp' ) ) {
			return;
		}

		$this->register_performance();
		$this->register_keywords();
		$this->register_reviews();
	}

	/**
	 * Register get-gbp-performance
	 */
	private function register_performance() {
		$this->register_ability(
			'get-gbp-performance',
			__( 'Get Google Business Profile Performance', 'specflux-marketing-analytics-chat' ),
			__( 'Returns how people found and contacted the business on Google Business Profile (Beta): impressions split by Search and Maps and by mobile and desktop, website clicks, call clicks, direction requests, and bookings or message clicks where the profile has them, as totals and by day, summed over the chosen locations, with the previous period of the same length for comparison. Use it for local visibility and for what people do on the Google listing, such as how many ask for directions or tap to call. It is not website traffic (use the Google Analytics tools) or web search clicks (use Search Console). Google publishes these figures a few days late, so the default window ends 3 days ago.', 'specflux-marketing-analytics-chat' ),
			'execute_get_performance',
			array(
				'start_date'       => array(
					'type'        => 'string',
					'description' => 'Period start, YYYY-MM-DD, inclusive. Defaults to 27 days before end_date (a 28-day window).',
				),
				'end_date'         => array(
					'type'        => 'string',
					'description' => 'Period end, YYYY-MM-DD, inclusive. Defaults to 3 days ago, the latest date Google has reliably published.',
				),
				'include_previous' => array(
					'type'        => 'boolean',
					'description' => 'Also return the previous period of the same length and the change. Default true.',
					'default'     => true,
				),
			),
			array(
				'period'          => array(
					'type'        => 'object',
					'description' => 'start_date and end_date used',
				),
				'totals'          => array(
					'type'        => 'object',
					'description' => 'Impressions, website clicks, call clicks, direction requests, bookings and message clicks',
				),
				'previous_totals' => array(
					'type'        => 'object',
					'description' => 'The same figures for the previous period',
				),
				'rows'            => array(
					'type'        => 'array',
					'description' => 'One row per day',
				),
			)
		);
	}

	/**
	 * Register get-gbp-search-keywords
	 */
	private function register_keywords() {
		$this->register_ability(
			'get-gbp-search-keywords',
			__( 'Get Google Business Profile Search Keywords', 'specflux-marketing-analytics-chat' ),
			__( 'Returns the searches on Google that showed the business on Google Business Profile (Beta), as lower-case keywords with monthly impressions (unique people) summed over the chosen months and locations. Google hides small counts: a keyword with fewer_than set and no impressions was seen by fewer people than that number. Use it to see what people type to find the business locally, for example "plumber near me" versus the brand name. These are not website search queries (use get-top-queries for Search Console). Months update at the start of the next month.', 'specflux-marketing-analytics-chat' ),
			'execute_get_search_keywords',
			array(
				'start_month' => array(
					'type'        => 'string',
					'description' => 'First month, YYYY-MM, inclusive. Defaults to 2 months before end_month (3 months).',
				),
				'end_month'   => array(
					'type'        => 'string',
					'description' => 'Last month, YYYY-MM, inclusive. Defaults to last month.',
				),
				'limit'       => array(
					'type'        => 'integer',
					'description' => 'Most keywords to return',
					'default'     => 25,
					'minimum'     => 1,
					'maximum'     => 500,
				),
			),
			array(
				'period' => array(
					'type'        => 'object',
					'description' => 'start_month and end_month used',
				),
				'rows'   => array(
					'type'        => 'array',
					'description' => 'Keywords with impressions, highest first',
				),
			)
		);
	}

	/**
	 * Register get-gbp-review-summary
	 */
	private function register_reviews() {
		$this->register_ability(
			'get-gbp-review-summary',
			__( 'Get Google Business Profile Review Summary', 'specflux-marketing-analytics-chat' ),
			__( 'Returns the number of Google reviews and the average star rating for the chosen locations on Google Business Profile (Beta), per location and combined. Counts and averages only: reviewer names and review text are never read. Use it to answer how many reviews the business has and how it is rated. It has no date range and shows the current totals.', 'specflux-marketing-analytics-chat' ),
			'execute_get_review_summary',
			array(),
			array(
				'total_reviews'  => array(
					'type'        => 'integer',
					'description' => 'Reviews across the chosen locations',
				),
				'average_rating' => array(
					'type'        => 'number',
					'description' => 'Average star rating, 1 to 5',
				),
			)
		);
	}

	/**
	 * Register one read-only ability
	 *
	 * @param string $slug       Ability slug after marketing-analytics/.
	 * @param string $label      Label.
	 * @param string $desc       Description.
	 * @param string $callback   Execute method.
	 * @param array  $properties Input properties.
	 * @param array  $output     Output properties.
	 */
	private function register_ability( $slug, $label, $desc, $callback, array $properties, array $output ) {
		wp_register_ability(
			'marketing-analytics/' . $slug,
			array(
				'label'               => $label,
				'description'         => $desc,
				'category'            => 'marketing-analytics',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => $properties,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => $output,
				),
				'execute_callback'    => array( $this, $callback ),
				'permission_callback' => array( Abilities_Registrar::class, 'can_access' ),
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Execute get-gbp-performance
	 *
	 * @param array $args Tool arguments.
	 * @return array Tool result.
	 */
	public function execute_get_performance( $args = array() ) {
		return Ability_Response::tool(
			function () use ( $args ) {
				$args    = is_array( $args ) ? $args : array();
				$period  = self::resolve_period( $args );
				$client  = new GBP_Client();
				$current = $client->get_performance( $period['start_date'], $period['end_date'] );
				$totals  = self::summarise( $current['totals'] );

				$out = array(
					'period'    => $period,
					'locations' => array_column( $current['locations'], 'title' ),
					'totals'    => $totals,
					'breakdown' => array(
						'search_mobile'  => $current['totals']['impressions_search_mobile'],
						'search_desktop' => $current['totals']['impressions_search_desktop'],
						'maps_mobile'    => $current['totals']['impressions_maps_mobile'],
						'maps_desktop'   => $current['totals']['impressions_maps_desktop'],
					),
					'rows'      => array_map( array( __CLASS__, 'summarise_row' ), $current['rows'] ),
					'row_count' => count( $current['rows'] ),
				);

				if ( 0 === $totals['impressions'] && 0 === $totals['total_actions'] ) {
					$out['no_data'] = true;
					$out['message'] = __( 'Google returned no Business Profile activity for this period. The profile may be new, unverified or quiet, or the most recent days may not be published yet. Try an earlier period.', 'specflux-marketing-analytics-chat' );
				}

				if ( ! isset( $args['include_previous'] ) || filter_var( $args['include_previous'], FILTER_VALIDATE_BOOLEAN ) ) {
					$earlier = $client->get_performance( $period['previous_start_date'], $period['previous_end_date'] );
					$before  = self::summarise( $earlier['totals'] );

					$out['previous_period'] = array(
						'start_date' => $period['previous_start_date'],
						'end_date'   => $period['previous_end_date'],
					);
					$out['previous_totals'] = $before;
					$out['change']          = self::change( $totals, $before );
				}

				unset( $out['period']['previous_start_date'], $out['period']['previous_end_date'] );

				if ( ! empty( $current['skipped'] ) ) {
					$out['locations_skipped'] = $current['skipped'];
				}

				$out['notes'] = array(
					'Impressions count unique people per day, so adding days or locations can count one person more than once.',
					'Google publishes Business Profile figures a few days late; the newest days can look low until they are final.',
					'Bookings and message clicks only appear for profiles that have those features.',
				);

				return $out;
			}
		);
	}

	/**
	 * Execute get-gbp-search-keywords
	 *
	 * @param array $args Tool arguments.
	 * @return array Tool result.
	 */
	public function execute_get_search_keywords( $args = array() ) {
		return Ability_Response::tool(
			function () use ( $args ) {
				$args   = is_array( $args ) ? $args : array();
				$period = self::resolve_months( $args );
				$limit  = isset( $args['limit'] ) ? max( 1, min( 500, (int) $args['limit'] ) ) : 25;
				$data   = ( new GBP_Client() )->get_search_keywords( $period['start_month'], $period['end_month'], $limit );

				$out = array(
					'period'    => $period,
					'locations' => array_column( $data['locations'], 'title' ),
					'rows'      => $data['rows'],
					'row_count' => count( $data['rows'] ),
					'notes'     => array(
						'Impressions are unique people who searched the keyword, summed over the months and locations.',
						'Google hides small counts: where fewer_than is set the keyword was seen by fewer people than that number.',
					),
				);

				if ( array() === $data['rows'] ) {
					$out['no_data'] = true;
					$out['message'] = __( 'Google returned no search keywords for these months. Keywords need enough searches to be shown, and a month appears once it has ended.', 'specflux-marketing-analytics-chat' );
				}

				if ( ! empty( $data['skipped'] ) ) {
					$out['locations_skipped'] = $data['skipped'];
				}

				return $out;
			}
		);
	}

	/**
	 * Execute get-gbp-review-summary
	 *
	 * @return array Tool result.
	 */
	public function execute_get_review_summary() {
		return Ability_Response::tool(
			static function () {
				$data = ( new GBP_Client() )->get_review_summary();

				$out = array(
					'total_reviews'  => $data['total_reviews'],
					'average_rating' => $data['average_rating'],
					'locations'      => $data['locations'],
					'notes'          => array( 'Counts and average rating only. Reviewer names and review text are not read.' ),
				);

				if ( 0 === $data['total_reviews'] ) {
					$out['no_data'] = true;
					$out['message'] = __( 'The chosen locations have no Google reviews yet.', 'specflux-marketing-analytics-chat' );
				}

				if ( ! empty( $data['skipped'] ) ) {
					$out['locations_skipped'] = $data['skipped'];
				}

				return $out;
			}
		);
	}

	/**
	 * Resolve the day window and the previous window
	 *
	 * @param array $args Tool arguments.
	 * @return array start_date, end_date, previous_start_date, previous_end_date (Y-m-d).
	 * @throws \InvalidArgumentException On malformed, inverted, future or over-long windows.
	 */
	public static function resolve_period( array $args ) {
		$timezone = wp_timezone();
		$start    = isset( $args['start_date'] ) ? trim( (string) $args['start_date'] ) : '';
		$end      = isset( $args['end_date'] ) ? trim( (string) $args['end_date'] ) : '';

		foreach ( array(
			'start_date' => $start,
			'end_date'   => $end,
		) as $name => $value ) {
			if ( '' !== $value && ! self::is_date( $value, 'Y-m-d' ) ) {
				throw new \InvalidArgumentException( esc_html( $name . ' must be a real date in YYYY-MM-DD format.' ) );
			}
		}

		$today = ( new \DateTimeImmutable( 'today', $timezone ) )->format( 'Y-m-d' );

		if ( '' === $end ) {
			$end = ( new \DateTimeImmutable( $today, $timezone ) )->modify( '-' . self::LAG_DAYS . ' days' )->format( 'Y-m-d' );
		}
		if ( '' === $start ) {
			$start = ( new \DateTimeImmutable( $end, $timezone ) )->modify( '-' . ( self::DEFAULT_DAYS - 1 ) . ' days' )->format( 'Y-m-d' );
		}

		if ( $start > $end ) {
			throw new \InvalidArgumentException( 'start_date must not be after end_date.' );
		}
		if ( $end > $today ) {
			throw new \InvalidArgumentException( 'end_date must not be in the future.' );
		}

		$length = (int) ( new \DateTimeImmutable( $start ) )->diff( new \DateTimeImmutable( $end ) )->days + 1;
		if ( $length > self::MAX_DAYS ) {
			throw new \InvalidArgumentException( esc_html( 'Choose a period of at most ' . self::MAX_DAYS . ' days.' ) );
		}

		$previous_end   = ( new \DateTimeImmutable( $start ) )->modify( '-1 day' );
		$previous_start = $previous_end->modify( '-' . ( $length - 1 ) . ' days' );

		return array(
			'start_date'          => $start,
			'end_date'            => $end,
			'previous_start_date' => $previous_start->format( 'Y-m-d' ),
			'previous_end_date'   => $previous_end->format( 'Y-m-d' ),
		);
	}

	/**
	 * Resolve the month window for keywords
	 *
	 * @param array $args Tool arguments.
	 * @return array start_month, end_month (Y-m).
	 * @throws \InvalidArgumentException On malformed, inverted or future months.
	 */
	public static function resolve_months( array $args ) {
		$start = isset( $args['start_month'] ) ? trim( (string) $args['start_month'] ) : '';
		$end   = isset( $args['end_month'] ) ? trim( (string) $args['end_month'] ) : '';

		foreach ( array(
			'start_month' => $start,
			'end_month'   => $end,
		) as $name => $value ) {
			if ( '' !== $value && ! self::is_date( $value, 'Y-m' ) ) {
				throw new \InvalidArgumentException( esc_html( $name . ' must be a real month in YYYY-MM format.' ) );
			}
		}

		$this_month = ( new \DateTimeImmutable( 'first day of this month', wp_timezone() ) )->format( 'Y-m' );

		if ( '' === $end ) {
			$end = ( new \DateTimeImmutable( $this_month . '-01' ) )->modify( '-1 month' )->format( 'Y-m' );
		}
		if ( '' === $start ) {
			$start = ( new \DateTimeImmutable( $end . '-01' ) )->modify( '-2 months' )->format( 'Y-m' );
		}

		if ( $start > $end ) {
			throw new \InvalidArgumentException( 'start_month must not be after end_month.' );
		}
		if ( $end > $this_month ) {
			throw new \InvalidArgumentException( 'end_month must not be in the future.' );
		}

		return array(
			'start_month' => $start,
			'end_month'   => $end,
		);
	}

	/**
	 * Roll the raw metric totals into the figures people ask about
	 *
	 * @param array $raw Totals by raw metric key.
	 * @return array
	 */
	public static function summarise( array $raw ) {
		$g = static function ( $key ) use ( $raw ) {
			return (int) ( $raw[ $key ] ?? 0 );
		};

		$search = $g( 'impressions_search_mobile' ) + $g( 'impressions_search_desktop' );
		$maps   = $g( 'impressions_maps_mobile' ) + $g( 'impressions_maps_desktop' );

		return array(
			'impressions'        => $search + $maps,
			'impressions_search' => $search,
			'impressions_maps'   => $maps,
			'impressions_mobile' => $g( 'impressions_search_mobile' ) + $g( 'impressions_maps_mobile' ),
			'impressions_desktop' => $g( 'impressions_search_desktop' ) + $g( 'impressions_maps_desktop' ),
			'website_clicks'     => $g( 'website_clicks' ),
			'call_clicks'        => $g( 'call_clicks' ),
			'direction_requests' => $g( 'direction_requests' ),
			'bookings'           => $g( 'bookings' ),
			'messaging_clicks'   => $g( 'messaging_clicks' ),
			'total_actions'      => $g( 'website_clicks' ) + $g( 'call_clicks' ) + $g( 'direction_requests' ) + $g( 'bookings' ) + $g( 'messaging_clicks' ),
		);
	}

	/**
	 * One day row: the headline figures only
	 *
	 * @param array $row Raw daily row.
	 * @return array
	 */
	public static function summarise_row( array $row ) {
		$all = self::summarise( $row );

		// The Search/Maps and device split is in the totals; a day only needs the headline figures.
		return array_merge( array( 'date' => $row['date'] ), array_intersect_key( $all, array_flip( array( 'impressions', 'website_clicks', 'call_clicks', 'direction_requests', 'bookings', 'messaging_clicks' ) ) ) );
	}

	/**
	 * Percent change of each figure against the previous period
	 *
	 * @param array $now    Current figures.
	 * @param array $before Previous figures.
	 * @return array Figure => percent change, or null when the previous period was 0.
	 */
	public static function change( array $now, array $before ) {
		$out = array();
		foreach ( $now as $key => $value ) {
			$was         = $before[ $key ] ?? 0;
			$out[ $key ] = $was > 0 ? round( ( $value - $was ) / $was * 100, 1 ) : null;
		}

		return $out;
	}

	/**
	 * Whether a string is a real date in a format
	 *
	 * @param string $value  Date string.
	 * @param string $format 'Y-m-d' or 'Y-m'.
	 * @return bool
	 */
	private static function is_date( $value, $format ) {
		$date = \DateTimeImmutable::createFromFormat( '!' . $format, $value );
		return false !== $date && $date->format( $format ) === $value;
	}
}
