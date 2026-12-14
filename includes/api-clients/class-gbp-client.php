<?php
/**
 * Google Business Profile API Client
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\API_Clients;

use Specflux_Marketing_Analytics\Cache\Cache_Manager;
use Specflux_Marketing_Analytics\Credentials\Credential_Manager;
use Specflux_Marketing_Analytics\Credentials\OAuth_Handler;
use Specflux_Marketing_Analytics\Utils\Logger;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Client for the Google Business Profile APIs (Beta).
 *
 * Plain REST over wp_remote_get() with the stored OAuth access token, because
 * the bundled Google API client only ships GA4 and Search Console.
 *
 * - Accounts:   GET https://mybusinessaccountmanagement.googleapis.com/v1/accounts
 *               https://developers.google.com/my-business/reference/accountmanagement/rest/v1/accounts/list
 * - Locations:  GET https://mybusinessbusinessinformation.googleapis.com/v1/{accounts/ID}/locations?readMask=name,title
 *               https://developers.google.com/my-business/reference/businessinformation/rest/v1/accounts.locations/list
 * - Metrics:    GET https://businessprofileperformance.googleapis.com/v1/{locations/ID}:fetchMultiDailyMetricsTimeSeries
 *               https://developers.google.com/my-business/reference/performance/rest/v1/locations/fetchMultiDailyMetricsTimeSeries
 * - Keywords:   GET https://businessprofileperformance.googleapis.com/v1/{locations/ID}/searchkeywords/impressions/monthly
 *               https://developers.google.com/my-business/reference/performance/rest/v1/locations.searchkeywords.impressions.monthly/list
 * - Reviews:    GET https://mybusiness.googleapis.com/v4/{accounts/ID/locations/ID}/reviews (only the two summary figures are read)
 *               https://developers.google.com/my-business/reference/rest/v4/accounts.locations.reviews/list
 *
 * Reviews carry reviewer names and comments. Those are personal data and are
 * never read: only `averageRating` and `totalReviewCount` are taken from the
 * response, the review list is dropped, and response bodies are never logged.
 */
class GBP_Client {

	/**
	 * Cache/platform identifier
	 */
	const PLATFORM = 'gbp';

	/**
	 * Option holding the chosen account and locations
	 */
	const OPTION_SELECTION = 'specflux_mac_gbp_locations';

	/**
	 * Most locations that can be selected (each costs one request per read)
	 */
	const MAX_LOCATIONS = 20;

	/**
	 * Request timeout in seconds
	 */
	const TIMEOUT = 30;

	/**
	 * Most result pages followed per location for keywords
	 */
	const MAX_KEYWORD_PAGES = 5;

	const ACCOUNTS_URL    = 'https://mybusinessaccountmanagement.googleapis.com/v1/accounts';
	const LOCATIONS_URL   = 'https://mybusinessbusinessinformation.googleapis.com/v1/';
	const PERFORMANCE_URL = 'https://businessprofileperformance.googleapis.com/v1/';
	const REVIEWS_URL     = 'https://mybusiness.googleapis.com/v4/';

	/**
	 * Daily metric => output key. Impressions count unique users per day.
	 */
	const CORE_METRICS = array(
		'BUSINESS_IMPRESSIONS_MOBILE_SEARCH'  => 'impressions_search_mobile',
		'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH' => 'impressions_search_desktop',
		'BUSINESS_IMPRESSIONS_MOBILE_MAPS'    => 'impressions_maps_mobile',
		'BUSINESS_IMPRESSIONS_DESKTOP_MAPS'   => 'impressions_maps_desktop',
		'WEBSITE_CLICKS'                      => 'website_clicks',
		'CALL_CLICKS'                         => 'call_clicks',
		'BUSINESS_DIRECTION_REQUESTS'         => 'direction_requests',
	);

	/**
	 * Metrics only some profiles have; asked for too, and dropped if Google refuses the request.
	 * (BUSINESS_CONVERSATIONS is deprecated by Google, so MESSAGING_CLICKS is used instead.)
	 */
	const EXTRA_METRICS = array(
		'BUSINESS_BOOKINGS' => 'bookings',
		'MESSAGING_CLICKS'  => 'messaging_clicks',
	);

	/**
	 * OAuth handler
	 *
	 * @var OAuth_Handler
	 */
	private $oauth_handler;

	/**
	 * Cache manager
	 *
	 * @var Cache_Manager
	 */
	private $cache_manager;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->oauth_handler = new OAuth_Handler();
		$this->cache_manager = new Cache_Manager();
	}

	/**
	 * Whether the site has a Google Business Profile sign-in stored
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return ( new Credential_Manager() )->has_credentials( self::PLATFORM );
	}

	/**
	 * The saved account and locations
	 *
	 * @return array Array with 'account' (accounts/ID or '') and 'locations' (list of array( name, title )).
	 */
	public static function get_selection() {
		$saved = get_option( self::OPTION_SELECTION, array() );
		$out   = array(
			'account'   => '',
			'locations' => array(),
		);

		if ( ! is_array( $saved ) ) {
			return $out;
		}

		if ( isset( $saved['account'] ) && is_string( $saved['account'] ) && preg_match( '#^accounts/[A-Za-z0-9_-]+$#', $saved['account'] ) ) {
			$out['account'] = $saved['account'];
		}

		foreach ( isset( $saved['locations'] ) && is_array( $saved['locations'] ) ? $saved['locations'] : array() as $location ) {
			if ( is_array( $location ) && isset( $location['name'] ) && preg_match( '#^locations/\d+$#', (string) $location['name'] ) ) {
				$out['locations'][] = array(
					'name'  => (string) $location['name'],
					'title' => isset( $location['title'] ) ? (string) $location['title'] : (string) $location['name'],
				);
			}
		}

		return $out;
	}

	/**
	 * Whether at least one location is chosen
	 *
	 * @return bool
	 */
	public static function has_locations() {
		return array() !== self::get_selection()['locations'];
	}

	/**
	 * Save the chosen account and locations
	 *
	 * @param string $account   Account resource name, accounts/ID.
	 * @param array  $locations List of array( name => locations/ID, title => string ).
	 * @return bool True when saved.
	 * @throws \InvalidArgumentException When the account or a location is malformed or too many are chosen.
	 */
	public function save_selection( $account, array $locations ) {
		if ( ! is_string( $account ) || ! preg_match( '#^accounts/[A-Za-z0-9_-]+$#', $account ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose a Business Profile account.', 'specflux-marketing-analytics-chat' ) );
		}

		$clean = array();
		foreach ( $locations as $location ) {
			$name = is_array( $location ) && isset( $location['name'] ) ? (string) $location['name'] : '';
			if ( ! preg_match( '#^locations/\d+$#', $name ) ) {
				continue;
			}
			$clean[ $name ] = array(
				'name'  => $name,
				'title' => isset( $location['title'] ) ? sanitize_text_field( (string) $location['title'] ) : $name,
			);
		}

		if ( array() === $clean ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose at least one location.', 'specflux-marketing-analytics-chat' ) );
		}

		if ( count( $clean ) > self::MAX_LOCATIONS ) {
			throw new \InvalidArgumentException(
				esc_html(
					sprintf(
						/* translators: %d: maximum number of locations. */
						__( 'Choose at most %d locations.', 'specflux-marketing-analytics-chat' ),
						self::MAX_LOCATIONS
					)
				)
			);
		}

		update_option(
			self::OPTION_SELECTION,
			array(
				'account'   => $account,
				'locations' => array_values( $clean ),
			),
			false
		);

		// Earlier answers were for different locations.
		$this->cache_manager->clear_platform_cache( self::PLATFORM );

		return true;
	}

	/**
	 * List the Business Profile accounts the signed-in Google user can access
	 *
	 * @return array List of array( name, account_name, type ).
	 * @throws GBP_Api_Exception On failure.
	 */
	public function list_accounts() {
		$accounts = array();
		$token    = '';

		for ( $page = 0; $page < 5; $page++ ) {
			$query = array( 'pageSize' => 20 );
			if ( '' !== $token ) {
				$query['pageToken'] = $token;
			}

			$body = $this->request( self::ACCOUNTS_URL, $query );

			foreach ( isset( $body['accounts'] ) && is_array( $body['accounts'] ) ? $body['accounts'] : array() as $account ) {
				if ( ! is_array( $account ) || empty( $account['name'] ) ) {
					continue;
				}
				$accounts[] = array(
					'name'         => (string) $account['name'],
					'account_name' => isset( $account['accountName'] ) ? (string) $account['accountName'] : (string) $account['name'],
					'type'         => isset( $account['type'] ) ? (string) $account['type'] : '',
				);
			}

			$token = isset( $body['nextPageToken'] ) ? (string) $body['nextPageToken'] : '';
			if ( '' === $token ) {
				break;
			}
		}

		return $accounts;
	}

	/**
	 * List the locations of one account
	 *
	 * @param string $account Account resource name, accounts/ID.
	 * @return array List of array( name, title ).
	 * @throws GBP_Api_Exception On failure.
	 */
	public function list_locations( $account ) {
		if ( ! is_string( $account ) || ! preg_match( '#^accounts/[A-Za-z0-9_-]+$#', $account ) ) {
			throw new GBP_Api_Exception( GBP_Api_Exception::KIND_BAD_REQUEST, __( 'Choose a Business Profile account.', 'specflux-marketing-analytics-chat' ) );
		}

		$locations = array();
		$token     = '';

		for ( $page = 0; $page < 5; $page++ ) {
			$query = array(
				'readMask' => 'name,title',
				'pageSize' => 100,
			);
			if ( '' !== $token ) {
				$query['pageToken'] = $token;
			}

			$body = $this->request( self::LOCATIONS_URL . $account . '/locations', $query );

			foreach ( isset( $body['locations'] ) && is_array( $body['locations'] ) ? $body['locations'] : array() as $location ) {
				if ( ! is_array( $location ) || empty( $location['name'] ) || ! preg_match( '#^locations/\d+$#', (string) $location['name'] ) ) {
					continue;
				}
				$locations[] = array(
					'name'  => (string) $location['name'],
					'title' => isset( $location['title'] ) ? (string) $location['title'] : (string) $location['name'],
				);
			}

			$token = isset( $body['nextPageToken'] ) ? (string) $body['nextPageToken'] : '';
			if ( '' === $token ) {
				break;
			}
		}

		return $locations;
	}

	/**
	 * Test the connection
	 *
	 * Succeeds when Google lists at least one Business Profile account.
	 *
	 * @return array Array with 'success' and 'message'.
	 */
	public function test_connection() {
		try {
			$accounts = $this->list_accounts();
		} catch ( \Exception $e ) {
			return array(
				'success' => false,
				'message' => $e->getMessage(),
			);
		}

		if ( array() === $accounts ) {
			return array(
				'success' => false,
				'message' => __( 'Google lists no Business Profile accounts for the Google user you signed in with. Sign in with the account that owns or manages your Business Profile.', 'specflux-marketing-analytics-chat' ),
			);
		}

		return array(
			'success' => true,
			'message' => sprintf(
				/* translators: %d: number of Business Profile accounts. */
				_n(
					'Connected to Google Business Profile. Found %d account.',
					'Connected to Google Business Profile. Found %d accounts.',
					count( $accounts ),
					'specflux-marketing-analytics-chat'
				),
				count( $accounts )
			),
			'data'    => array( 'account_count' => count( $accounts ) ),
		);
	}

	/**
	 * Daily performance metrics summed over the chosen locations
	 *
	 * Google leaves a day out of a series when its value is zero, so missing
	 * days are filled with 0 here. The newest days may also be missing because
	 * the data lags; callers should end the window a few days back.
	 *
	 * @param string $start_date Inclusive Y-m-d.
	 * @param string $end_date   Inclusive Y-m-d.
	 * @return array Array with 'rows' (one per day), 'totals', 'locations', 'skipped'.
	 * @throws GBP_Api_Exception On failure.
	 */
	public function get_performance( $start_date, $end_date ) {
		$locations = $this->require_locations();

		return $this->cache_manager->remember(
			self::PLATFORM,
			'performance',
			array(
				'locations' => array_column( $locations, 'name' ),
				'start'     => $start_date,
				'end'       => $end_date,
			),
			function () use ( $locations, $start_date, $end_date ) {
				$data = $this->fetch_performance( $locations, $start_date, $end_date );
				$this->announce_fetch();
				return $data;
			}
		);
	}

	/**
	 * Search keywords that showed the profiles, by monthly impressions
	 *
	 * @param string $start_month Y-m, inclusive.
	 * @param string $end_month   Y-m, inclusive.
	 * @param int    $limit       Most keywords returned.
	 * @return array Array with 'rows', 'locations', 'skipped'.
	 * @throws GBP_Api_Exception On failure.
	 */
	public function get_search_keywords( $start_month, $end_month, $limit = 25 ) {
		$locations = $this->require_locations();

		$data = $this->cache_manager->remember(
			self::PLATFORM,
			'keywords',
			array(
				'locations' => array_column( $locations, 'name' ),
				'start'     => $start_month,
				'end'       => $end_month,
			),
			function () use ( $locations, $start_month, $end_month ) {
				$data = $this->fetch_keywords( $locations, $start_month, $end_month );
				$this->announce_fetch();
				return $data;
			}
		);

		$data['rows'] = array_slice( $data['rows'], 0, max( 1, (int) $limit ) );

		return $data;
	}

	/**
	 * Review count and average rating, never the reviews themselves
	 *
	 * @return array Array with 'total_reviews', 'average_rating', 'locations', 'skipped'.
	 * @throws GBP_Api_Exception On failure.
	 */
	public function get_review_summary() {
		$locations = $this->require_locations();
		$account   = self::get_selection()['account'];

		return $this->cache_manager->remember(
			self::PLATFORM,
			'reviews',
			array( 'locations' => array_column( $locations, 'name' ) ),
			function () use ( $locations, $account ) {
				$rows    = array();
				$skipped = array();
				$total   = 0;
				$weight  = 0.0;

				foreach ( $locations as $location ) {
					try {
						// One review is the smallest page; its content is thrown away by summarise_reviews().
						$body = $this->request( self::REVIEWS_URL . $account . '/' . $location['name'] . '/reviews', array( 'pageSize' => 1 ) );
					} catch ( GBP_Api_Exception $e ) {
						if ( $e->is_connection_wide() ) {
							throw $e;
						}
						$skipped[] = array(
							'location' => $location['title'],
							'reason'   => $e->getMessage(),
						);
						continue;
					}

					$summary = self::summarise_reviews( $body );
					$rows[]  = array_merge( array( 'location' => $location['title'] ), $summary );
					$total  += $summary['total_reviews'];
					$weight += ( $summary['average_rating'] ?? 0 ) * $summary['total_reviews'];
				}

				if ( array() === $rows && array() !== $skipped ) {
					throw new GBP_Api_Exception( GBP_Api_Exception::KIND_FORBIDDEN, $skipped[0]['reason'] );
				}

				$this->announce_fetch();

				return array(
					'total_reviews'  => $total,
					'average_rating' => $total > 0 ? round( $weight / $total, 2 ) : null,
					'locations'      => $rows,
					'skipped'        => $skipped,
				);
			}
		);
	}

	/**
	 * Tell the rest of the plugin that fresh data was read
	 *
	 * @return void
	 */
	private function announce_fetch() {
		/** This action is documented in includes/api-clients/class-ga4-client.php */
		do_action( 'specflux_mac_data_fetched', self::PLATFORM );
	}

	/**
	 * Reduce a reviews response to its two aggregate figures
	 *
	 * Everything else in the response, including each review's reviewer name and
	 * comment, is ignored on purpose.
	 *
	 * @param array $body Decoded reviews response.
	 * @return array Array with 'total_reviews' (int) and 'average_rating' (float|null).
	 */
	public static function summarise_reviews( $body ) {
		$body  = is_array( $body ) ? $body : array();
		$total = isset( $body['totalReviewCount'] ) ? max( 0, (int) $body['totalReviewCount'] ) : 0;

		return array(
			'total_reviews'  => $total,
			'average_rating' => ( $total > 0 && isset( $body['averageRating'] ) ) ? round( (float) $body['averageRating'], 2 ) : null,
		);
	}

	/**
	 * The chosen locations, or an error that says how to choose some
	 *
	 * @return array List of array( name, title ).
	 * @throws GBP_Api_Exception When not connected or nothing is chosen.
	 */
	private function require_locations() {
		if ( ! self::is_connected() ) {
			throw new GBP_Api_Exception( GBP_Api_Exception::KIND_NOT_CONNECTED, __( 'Google Business Profile is not connected. Go to Connections > Google Business Profile and connect it.', 'specflux-marketing-analytics-chat' ) );
		}

		$selection = self::get_selection();
		if ( array() === $selection['locations'] ) {
			throw new GBP_Api_Exception( GBP_Api_Exception::KIND_NOT_CONNECTED, __( 'Choose which Business Profile location to read. Go to Connections > Google Business Profile and pick one or more locations.', 'specflux-marketing-analytics-chat' ) );
		}

		return $selection['locations'];
	}

	/**
	 * Fetch and sum daily metrics for every chosen location
	 *
	 * @param array  $locations  List of array( name, title ).
	 * @param string $start_date Y-m-d.
	 * @param string $end_date   Y-m-d.
	 * @return array See get_performance().
	 * @throws GBP_Api_Exception On a connection-wide failure, or when every location failed.
	 */
	private function fetch_performance( array $locations, $start_date, $end_date ) {
		$keys = array_merge( array_values( self::CORE_METRICS ), array_values( self::EXTRA_METRICS ) );
		$days = array();

		$day = new \DateTimeImmutable( $start_date );
		while ( $day->format( 'Y-m-d' ) <= $end_date ) {
			$days[ $day->format( 'Y-m-d' ) ] = array_fill_keys( $keys, 0 );
			$day                             = $day->modify( '+1 day' );
		}

		$skipped = array();
		$used    = 0;
		$failure = null;

		foreach ( $locations as $location ) {
			try {
				$series = $this->fetch_location_series( $location['name'], $start_date, $end_date );
			} catch ( GBP_Api_Exception $e ) {
				if ( $e->is_connection_wide() ) {
					throw $e;
				}
				$failure   = $e;
				$skipped[] = array(
					'location' => $location['title'],
					'reason'   => $e->getMessage(),
				);
				continue;
			}

			++$used;
			foreach ( $series as $date => $values ) {
				if ( ! isset( $days[ $date ] ) ) {
					continue;
				}
				foreach ( $values as $key => $value ) {
					$days[ $date ][ $key ] += $value;
				}
			}
		}

		if ( 0 === $used && null !== $failure ) {
			throw $failure;
		}

		$rows   = array();
		$totals = array_fill_keys( $keys, 0 );
		foreach ( $days as $date => $values ) {
			$rows[] = array_merge( array( 'date' => $date ), $values );
			foreach ( $values as $key => $value ) {
				$totals[ $key ] += $value;
			}
		}

		return array(
			'rows'      => $rows,
			'totals'    => $totals,
			'locations' => $locations,
			'skipped'   => $skipped,
		);
	}

	/**
	 * One location's daily series as date => metric key => value
	 *
	 * @param string $location   locations/ID.
	 * @param string $start_date Y-m-d.
	 * @param string $end_date   Y-m-d.
	 * @return array
	 * @throws GBP_Api_Exception On failure.
	 */
	private function fetch_location_series( $location, $start_date, $end_date ) {
		$metrics = array_merge( array_keys( self::CORE_METRICS ), array_keys( self::EXTRA_METRICS ) );

		try {
			$body = $this->request( $this->performance_url( $location, $metrics, $start_date, $end_date ) );
		} catch ( GBP_Api_Exception $e ) {
			if ( GBP_Api_Exception::KIND_BAD_REQUEST !== $e->get_kind() ) {
				throw $e;
			}
			// A profile type that does not support bookings or messaging: ask for the core metrics alone.
			$body = $this->request( $this->performance_url( $location, array_keys( self::CORE_METRICS ), $start_date, $end_date ) );
		}

		$map    = array_merge( self::CORE_METRICS, self::EXTRA_METRICS );
		$series = array();

		foreach ( isset( $body['multiDailyMetricTimeSeries'] ) && is_array( $body['multiDailyMetricTimeSeries'] ) ? $body['multiDailyMetricTimeSeries'] : array() as $group ) {
			foreach ( isset( $group['dailyMetricTimeSeries'] ) && is_array( $group['dailyMetricTimeSeries'] ) ? $group['dailyMetricTimeSeries'] : array() as $metric_series ) {
				$metric = isset( $metric_series['dailyMetric'] ) ? (string) $metric_series['dailyMetric'] : '';
				if ( ! isset( $map[ $metric ] ) ) {
					continue;
				}
				foreach ( isset( $metric_series['timeSeries']['datedValues'] ) && is_array( $metric_series['timeSeries']['datedValues'] ) ? $metric_series['timeSeries']['datedValues'] : array() as $point ) {
					$date = self::format_date( $point['date'] ?? null );
					if ( null === $date ) {
						continue;
					}
					// Google sends int64 as a string and omits the field when the value is zero.
					$series[ $date ][ $map[ $metric ] ] = isset( $point['value'] ) ? (int) $point['value'] : 0;
				}
			}
		}

		return $series;
	}

	/**
	 * Build the fetchMultiDailyMetricsTimeSeries URL
	 *
	 * The metric parameter repeats and the dates are dotted snake_case fields, as in Google's example.
	 *
	 * @param string   $location   locations/ID.
	 * @param string[] $metrics    DailyMetric names.
	 * @param string   $start_date Y-m-d.
	 * @param string   $end_date   Y-m-d.
	 * @return string
	 */
	private function performance_url( $location, array $metrics, $start_date, $end_date ) {
		$parts = array();
		foreach ( $metrics as $metric ) {
			$parts[] = 'dailyMetrics=' . rawurlencode( $metric );
		}
		foreach ( array(
			'start_date' => $start_date,
			'end_date'   => $end_date,
		) as $field => $date ) {
			list( $y, $m, $d ) = array_map( 'intval', explode( '-', $date ) );
			$parts[]           = 'dailyRange.' . $field . '.year=' . $y;
			$parts[]           = 'dailyRange.' . $field . '.month=' . $m;
			$parts[]           = 'dailyRange.' . $field . '.day=' . $d;
		}

		return self::PERFORMANCE_URL . $location . ':fetchMultiDailyMetricsTimeSeries?' . implode( '&', $parts );
	}

	/**
	 * Fetch and merge keyword impressions for every chosen location
	 *
	 * @param array  $locations   List of array( name, title ).
	 * @param string $start_month Y-m.
	 * @param string $end_month   Y-m.
	 * @return array See get_search_keywords().
	 * @throws GBP_Api_Exception On a connection-wide failure, or when every location failed.
	 */
	private function fetch_keywords( array $locations, $start_month, $end_month ) {
		list( $sy, $sm ) = array_map( 'intval', explode( '-', $start_month ) );
		list( $ey, $em ) = array_map( 'intval', explode( '-', $end_month ) );

		$merged  = array();
		$skipped = array();
		$used    = 0;
		$failure = null;

		foreach ( $locations as $location ) {
			$token = '';

			try {
				for ( $page = 0; $page < self::MAX_KEYWORD_PAGES; $page++ ) {
					$url = self::PERFORMANCE_URL . $location['name'] . '/searchkeywords/impressions/monthly?' . http_build_query(
						array(
							'monthlyRange.start_month.year'  => $sy,
							'monthlyRange.start_month.month' => $sm,
							'monthlyRange.end_month.year'    => $ey,
							'monthlyRange.end_month.month'   => $em,
							'pageSize'                       => 100,
						) + ( '' !== $token ? array( 'pageToken' => $token ) : array() ),
						'',
						'&',
						PHP_QUERY_RFC3986
					);

					$body = $this->request( $url );

					foreach ( isset( $body['searchKeywordsCounts'] ) && is_array( $body['searchKeywordsCounts'] ) ? $body['searchKeywordsCounts'] : array() as $row ) {
						$keyword = isset( $row['searchKeyword'] ) ? trim( (string) $row['searchKeyword'] ) : '';
						if ( '' === $keyword ) {
							continue;
						}
						if ( ! isset( $merged[ $keyword ] ) ) {
							$merged[ $keyword ] = array(
								'keyword'     => $keyword,
								'impressions' => null,
								'fewer_than'  => null,
							);
						}
						// Google sets either an exact value or, for small counts, a threshold meaning "fewer than".
						if ( isset( $row['insightsValue']['value'] ) ) {
							$merged[ $keyword ]['impressions'] = (int) $merged[ $keyword ]['impressions'] + (int) $row['insightsValue']['value'];
						} elseif ( isset( $row['insightsValue']['threshold'] ) ) {
							$merged[ $keyword ]['fewer_than'] = (int) $merged[ $keyword ]['fewer_than'] + (int) $row['insightsValue']['threshold'];
						}
					}

					$token = isset( $body['nextPageToken'] ) ? (string) $body['nextPageToken'] : '';
					if ( '' === $token ) {
						break;
					}
				}
			} catch ( GBP_Api_Exception $e ) {
				if ( $e->is_connection_wide() ) {
					throw $e;
				}
				$failure   = $e;
				$skipped[] = array(
					'location' => $location['title'],
					'reason'   => $e->getMessage(),
				);
				continue;
			}

			++$used;
		}

		if ( 0 === $used && null !== $failure ) {
			throw $failure;
		}

		$rows = array_values( $merged );
		usort(
			$rows,
			static function ( $a, $b ) {
				return array( (int) $b['impressions'], (int) $b['fewer_than'] ) <=> array( (int) $a['impressions'], (int) $a['fewer_than'] );
			}
		);

		return array(
			'rows'      => $rows,
			'locations' => $locations,
			'skipped'   => $skipped,
		);
	}

	/**
	 * Convert Google's { year, month, day } to Y-m-d
	 *
	 * @param mixed $date Date object.
	 * @return string|null
	 */
	public static function format_date( $date ) {
		if ( ! is_array( $date ) || ! isset( $date['year'], $date['month'], $date['day'] ) ) {
			return null;
		}

		return sprintf( '%04d-%02d-%02d', (int) $date['year'], (int) $date['month'], (int) $date['day'] );
	}

	/**
	 * GET a Google endpoint with the stored access token
	 *
	 * @param string $url   Full URL, optionally already carrying a query string.
	 * @param array  $query Extra query parameters.
	 * @param bool   $retry Whether a 401 may trigger one token refresh and a second try.
	 * @return array Decoded JSON body.
	 * @throws GBP_Api_Exception On any failure.
	 */
	private function request( $url, array $query = array(), $retry = true ) {
		$token = $this->oauth_handler->get_access_token( self::PLATFORM );

		if ( empty( $token ) ) {
			throw new GBP_Api_Exception(
				self::is_connected() ? GBP_Api_Exception::KIND_AUTH : GBP_Api_Exception::KIND_NOT_CONNECTED,
				self::is_connected()
					? __( 'The Google sign-in for Business Profile has expired and could not be renewed. Disconnect it and connect again.', 'specflux-marketing-analytics-chat' )
					: __( 'Google Business Profile is not connected. Go to Connections > Google Business Profile and connect it.', 'specflux-marketing-analytics-chat' )
			);
		}

		if ( array() !== $query ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}

		// The path only: no token is in the URL, and no response body is ever logged.
		Logger::debug( sprintf( 'GBP: GET %s', strtok( $url, '?' ) ) );

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new GBP_Api_Exception( GBP_Api_Exception::KIND_TRANSPORT, __( 'Could not reach Google. Check this site\'s connection and try again.', 'specflux-marketing-analytics-chat' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 401 === $code && $retry && $this->oauth_handler->refresh_token( self::PLATFORM ) ) {
			return $this->request( $url, array(), false );
		}

		if ( $code >= 400 ) {
			throw GBP_Api_Exception::from_response( $code, is_array( $body ) ? $body : null );
		}

		if ( ! is_array( $body ) ) {
			// An empty 200 is an empty result, not an error.
			return array();
		}

		return $body;
	}
}
