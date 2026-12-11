<?php
/**
 * Google Analytics 4 API Client
 *
 * Handles interactions with Google Analytics Data API v1 for GA4 properties.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\API_Clients;

use Specflux_Marketing_Analytics\Credentials\OAuth_Handler;
use Specflux_Marketing_Analytics\Cache\Cache_Manager;
use Specflux_Marketing_Analytics\Utils\Logger;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;
/**
 * GA4 API Client class
 */
class GA4_Client {

	/**
	 * Largest property count match_property() will look up data streams for.
	 *
	 * @var int
	 */
	const MAX_PROPERTIES_TO_MATCH = 25;

	/**
	 * OAuth Handler instance
	 *
	 * @var OAuth_Handler
	 */
	private $oauth_handler;

	/**
	 * Cache Manager instance
	 *
	 * @var Cache_Manager
	 */
	private $cache_manager;

	/**
	 * GA4 Property ID
	 *
	 * @var string
	 */
	private $property_id;

	/**
	 * Injected Analytics Data service
	 *
	 * @var object|null
	 */
	private $analytics_service;

	/**
	 * Constructor
	 *
	 * @param object|null $analytics_service Analytics Data service to use; defaults to a
	 *                                       live OAuth-backed service. Tests pass a double.
	 */
	public function __construct( $analytics_service = null ) {
		$this->oauth_handler     = new OAuth_Handler();
		$this->cache_manager     = new Cache_Manager();
		$this->analytics_service = $analytics_service;

		// Get configured property ID from options.
		$this->property_id = get_option( 'specflux_mac_ga4_property_id' );
	}

	/**
	 * Initialize Google Analytics Data API client
	 *
	 * @return \Google\Service\AnalyticsData|object|null Analytics Data service or null on failure.
	 */
	private function init_analytics_client() {
		if ( null !== $this->analytics_service ) {
			return $this->analytics_service;
		}

		$access_token = $this->oauth_handler->get_access_token( 'ga4' );

		if ( empty( $access_token ) ) {
			return null;
		}

		try {
			$client = new \Google\Client();
			$client->setAccessToken( $access_token );

			return new \Google\Service\AnalyticsData( $client );
		} catch ( \Exception $e ) {
			Logger::debug( 'Failed to initialize GA4 client: ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Run a GA4 report
	 *
	 * @param array  $metrics Array of metric names (e.g., ['activeUsers', 'sessions']).
	 * @param array  $dimensions Array of dimension names (e.g., ['date', 'country']).
	 * @param string $date_range Date range string (e.g., '7daysAgo', 'yesterday').
	 * @param array  $options Additional options (limit, offset, order_by_metric, dimension_filter, metric_aggregations).
	 * @return array|null Report data or null on failure.
	 */
	public function run_report( $metrics, $dimensions = array(), $date_range = '7daysAgo', $options = array() ) {
		if ( empty( $this->property_id ) ) {
			throw new \Exception( 'GA4 property ID not configured' );
		}

		return $this->cache_manager->remember(
			'ga4',
			'run_report',
			array(
				'metrics'    => $metrics,
				'dimensions' => $dimensions,
				'date_range' => $date_range,
				'options'    => $options,
			),
			function () use ( $metrics, $dimensions, $date_range, $options ) {
				return $this->fetch_report( $metrics, $dimensions, $date_range, $options );
			}
		);
	}

	/**
	 * Fetch a report from the GA4 API
	 *
	 * @param array  $metrics    Metrics to fetch.
	 * @param array  $dimensions Dimensions to group by.
	 * @param string $date_range Date range identifier.
	 * @param array  $options    Additional request options.
	 * @return array Report data.
	 * @throws \Exception If the client cannot be initialised or the API call fails.
	 */
	private function fetch_report( $metrics, $dimensions, $date_range, $options ) {
		$analytics = $this->init_analytics_client();

		if ( null === $analytics ) {
			throw new \Exception( 'Failed to initialize GA4 client' );
		}

		try {
			// Build date range.
			$date_ranges = array(
				new \Google\Service\AnalyticsData\DateRange(
					array(
						'startDate' => $this->parse_date_range( $date_range, 'start' ),
						'endDate'   => $this->parse_date_range( $date_range, 'end' ),
					)
				),
			);

			// Build metrics.
			$metric_objects = array();
			foreach ( $metrics as $metric ) {
				$metric_objects[] = new \Google\Service\AnalyticsData\Metric( array( 'name' => $metric ) );
			}

			// Build dimensions.
			$dimension_objects = array();
			foreach ( $dimensions as $dimension ) {
				$dimension_objects[] = new \Google\Service\AnalyticsData\Dimension( array( 'name' => $dimension ) );
			}

			// Build request.
			$request = new \Google\Service\AnalyticsData\RunReportRequest(
				array(
					'dateRanges' => $date_ranges,
					'metrics'    => $metric_objects,
					'dimensions' => $dimension_objects,
				)
			);

			// Add optional parameters.
			if ( isset( $options['limit'] ) ) {
				$request->setLimit( absint( $options['limit'] ) );
			}

			if ( isset( $options['offset'] ) ) {
				$request->setOffset( absint( $options['offset'] ) );
			}

			// Without this the API leaves `totals` empty (runReport `metricAggregations`).
			if ( ! empty( $options['metric_aggregations'] ) ) {
				$request->setMetricAggregations( array_map( 'strval', (array) $options['metric_aggregations'] ) );
			}

			if ( isset( $options['order_by_metric'] ) ) {
				$request->setOrderBys(
					array(
						new \Google\Service\AnalyticsData\OrderBy(
							array(
								'metric' => new \Google\Service\AnalyticsData\MetricOrderBy( array( 'metricName' => (string) $options['order_by_metric'] ) ),
								'desc'   => true,
							)
						),
					)
				);
			}

			if ( isset( $options['dimension_filter'] ) ) {
				$filter = new \Google\Service\AnalyticsData\FilterExpression( $options['dimension_filter'] );
				$request->setDimensionFilter( $filter );
			}

			// Run report.
			$response = $analytics->properties->runReport( 'properties/' . $this->property_id, $request );

			$data           = $this->parse_report_response( $response );
			$data['period'] = array(
				'start_date' => $this->resolve_date( $this->parse_date_range( $date_range, 'start' ) ),
				'end_date'   => $this->resolve_date( $this->parse_date_range( $date_range, 'end' ) ),
			);

			/**
			 * Fires after analytics data has been fetched successfully.
			 *
			 * @param string $platform Platform key the data came from.
			 */
			do_action( 'specflux_mac_data_fetched', 'ga4' );

			return $data;
		} catch ( \Exception $e ) {
			throw new \Exception( 'GA4 API error: ' . esc_html( $e->getMessage() ) );
		}
	}

	/**
	 * Get real-time data
	 *
	 * @param array $metrics Array of metric names (optional).
	 * @return array|null Real-time data or null on failure.
	 */
	public function get_realtime_data( $metrics = array() ) {
		if ( empty( $this->property_id ) ) {
			throw new \Exception( 'GA4 property ID not configured' );
		}

		if ( empty( $metrics ) ) {
			$metrics = array( 'activeUsers' );
		}

		$analytics = $this->init_analytics_client();

		if ( null === $analytics ) {
			throw new \Exception( 'Failed to initialize GA4 client' );
		}

		try {
			// Build metrics.
			$metric_objects = array();
			foreach ( $metrics as $metric ) {
				$metric_objects[] = new \Google\Service\AnalyticsData\Metric( array( 'name' => $metric ) );
			}

			// Build request.
			$request = new \Google\Service\AnalyticsData\RunRealtimeReportRequest(
				array(
					'metrics' => $metric_objects,
				)
			);

			// Run realtime report.
			$response = $analytics->properties->runRealtimeReport( 'properties/' . $this->property_id, $request );

			return $this->parse_report_response( $response );
		} catch ( \Exception $e ) {
			throw new \Exception( 'GA4 realtime API error: ' . esc_html( $e->getMessage() ) );
		}
	}

	/**
	 * Get event data
	 *
	 * @param string $event_name Event name to filter (optional).
	 * @param string $date_range Date range string.
	 * @param int    $limit Result limit.
	 * @return array|null Event data or null on failure.
	 */
	public function get_event_data( $event_name = null, $date_range = '7daysAgo', $limit = 100 ) {
		$dimensions = array( 'eventName' );
		$metrics    = array( 'eventCount' );

		$options = array( 'limit' => $limit );

		// Add dimension filter for specific event name if provided.
		if ( ! empty( $event_name ) ) {
			$options['dimension_filter'] = array(
				'filter' => array(
					'fieldName'    => 'eventName',
					'stringFilter' => array(
						'matchType' => 'EXACT',
						'value'     => $event_name,
					),
				),
			);
		}

		return $this->run_report( $metrics, $dimensions, $date_range, $options );
	}

	/**
	 * Get traffic sources
	 *
	 * @param string $date_range Date range string.
	 * @param int    $limit Result limit.
	 * @return array|null Traffic source data or null on failure.
	 */
	public function get_traffic_sources( $date_range = '7daysAgo', $limit = 100 ) {
		$dimensions = array( 'sessionSource', 'sessionMedium', 'sessionCampaignName' );
		$metrics    = array( 'sessions', 'activeUsers' );

		$options = array( 'limit' => $limit );

		return $this->run_report( $metrics, $dimensions, $date_range, $options );
	}

	/**
	 * List available GA4 properties for the connected account
	 *
	 * @return array|null Array of properties or null on failure.
	 */
	public function list_properties() {
		$access_token = $this->oauth_handler->get_access_token( 'ga4' );

		if ( empty( $access_token ) ) {
			return null;
		}

		try {
			$client = new \Google\Client();
			$client->setAccessToken( $access_token );

			$analytics_admin = new \Google\Service\GoogleAnalyticsAdmin( $client );

			// Get account summaries.
			$account_summaries = $analytics_admin->accountSummaries->listAccountSummaries();

			$properties = array();

			foreach ( $account_summaries->getAccountSummaries() as $account_summary ) {
				$property_summaries = $account_summary->getPropertySummaries();

				if ( ! empty( $property_summaries ) ) {
					foreach ( $property_summaries as $property_summary ) {
						$properties[] = array(
							'property_id'  => str_replace( 'properties/', '', $property_summary->getProperty() ),
							'display_name' => $property_summary->getDisplayName(),
							'account_name' => $account_summary->getDisplayName(),
						);
					}
				}
			}

			return $properties;
		} catch ( \Exception $e ) {
			$error_message = $e->getMessage();
			Logger::error( 'Failed to list GA4 properties: ' . $error_message );

			// Check if the error is about the Admin API not being enabled.
			if ( strpos( $error_message, 'analyticsadmin.googleapis.com' ) !== false ||
				strpos( $error_message, 'Google Analytics Admin API' ) !== false ) {
				throw new \Exception( 'Google Analytics Admin API is not enabled. Please enable it in your Google Cloud Console: https://console.cloud.google.com/apis/library/analyticsadmin.googleapis.com' );
			}

			throw $e;
		}
	}

	/**
	 * Find the GA4 property whose web data stream points at a site URL.
	 *
	 * Costs one Admin API call per property, so accounts with more than
	 * MAX_PROPERTIES_TO_MATCH properties are not matched at all.
	 *
	 * @param array  $properties Entries from list_properties().
	 * @param string $home_url   Current site URL.
	 * @return array{property_id: string|null, confident: bool}
	 */
	public function match_property( $properties, $home_url ) {
		$properties = (array) $properties;
		if ( empty( $properties ) || count( $properties ) > self::MAX_PROPERTIES_TO_MATCH ) {
			return self::pick_property( array(), $home_url );
		}

		$access_token = $this->oauth_handler->get_access_token( 'ga4' );
		if ( empty( $access_token ) ) {
			return self::pick_property( array(), $home_url );
		}

		$client = new \Google\Client();
		$client->setAccessToken( $access_token );
		$http = $client->authorize();

		$property_ids = array_values(
			array_filter(
				array_map(
					static function ( $property ) {
						return (string) ( $property['property_id'] ?? '' );
					},
					$properties
				)
			)
		);

		// Each lookup takes over a second, so they run concurrently to stay well inside PHP's time limit.
		$stream_uris = array();
		$requests    = static function () use ( $property_ids ) {
			foreach ( $property_ids as $property_id ) {
				yield new \GuzzleHttp\Psr7\Request( 'GET', 'https://analyticsadmin.googleapis.com/v1beta/properties/' . rawurlencode( $property_id ) . '/dataStreams' );
			}
		};

		$pool = new \GuzzleHttp\Pool(
			$http,
			$requests(),
			array(
				'concurrency' => 10,
				'options'     => array( 'timeout' => 10 ),
				'fulfilled'   => static function ( $response, $index ) use ( $property_ids, &$stream_uris ) {
					$body = json_decode( (string) $response->getBody(), true );
					foreach ( (array) ( $body['dataStreams'] ?? array() ) as $stream ) {
						if ( ! empty( $stream['webStreamData']['defaultUri'] ) ) {
							$stream_uris[ $property_ids[ $index ] ][] = $stream['webStreamData']['defaultUri'];
						}
					}
				},
				'rejected'    => static function ( $reason, $index ) use ( $property_ids ) {
					$message = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
					Logger::debug( sprintf( 'GA4: could not list data streams for %s: %s', $property_ids[ $index ], $message ) );
				},
			)
		);
		$pool->promise()->wait();

		return self::pick_property( $stream_uris, $home_url );
	}

	/**
	 * Pick the property whose web stream URL matches a site URL.
	 *
	 * Scheme, www and trailing slashes are ignored. Confident only when exactly one
	 * property matches; several matching properties (a duplicate or stale property)
	 * are left for the user to choose.
	 *
	 * @param array  $stream_uris Web stream URLs keyed by property ID.
	 * @param string $home_url    Current site URL.
	 * @return array{property_id: string|null, confident: bool}
	 */
	public static function pick_property( $stream_uris, $home_url ) {
		$target  = GSC_Client::normalize_site_for_match( $home_url );
		$matches = array();

		foreach ( (array) $stream_uris as $property_id => $uris ) {
			foreach ( (array) $uris as $uri ) {
				if ( '' !== $target && GSC_Client::normalize_site_for_match( $uri ) === $target ) {
					$matches[] = (string) $property_id;
					break;
				}
			}
		}

		return array(
			'property_id' => 1 === count( $matches ) ? $matches[0] : null,
			'confident'   => 1 === count( $matches ),
		);
	}

	/**
	 * Set GA4 property ID
	 *
	 * @param string $property_id Property ID.
	 * @return bool True on success, false on failure.
	 */
	public function set_property_id( $property_id ) {
		$this->property_id = $property_id;
		return update_option( 'specflux_mac_ga4_property_id', $property_id, false );
	}

	/**
	 * Get configured property ID
	 *
	 * @return string|null Property ID or null if not set.
	 */
	public function get_property_id() {
		return $this->property_id;
	}

	/**
	 * Parse date range string
	 *
	 * @param string $date_range Date range string (e.g., '7daysAgo', 'yesterday').
	 * @param string $boundary 'start' or 'end'.
	 * @return string Formatted date string.
	 */
	private function parse_date_range( $date_range, $boundary = 'start' ) {
		// An explicit "start,end" pair (same convention as the GSC client).
		if ( false !== strpos( $date_range, ',' ) ) {
			list( $start, $end ) = array_map( 'trim', explode( ',', $date_range, 2 ) );
			return 'start' === $boundary ? $start : $end;
		}

		// If it's already a date, return it.
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_range ) ) {
			return $date_range;
		}

		// Handle relative dates.
		if ( 'start' === $boundary ) {
			return $date_range;
		}

		// For end boundary, return 'today' if not specified.
		return 'today';
	}

	/**
	 * Resolve a GA4 date token ('7daysAgo', 'yesterday', 'today') to Y-m-d.
	 *
	 * Reports return the resolved dates so the model can state the exact period.
	 * Anything that is not a recognised relative token is returned unchanged.
	 *
	 * @param string $date Date token.
	 * @return string Y-m-d date, or the original value.
	 */
	private function resolve_date( $date ) {
		$now = new \DateTimeImmutable( 'now', wp_timezone() );

		if ( 'today' === $date ) {
			return $now->format( 'Y-m-d' );
		}

		if ( 'yesterday' === $date ) {
			return $now->modify( '-1 day' )->format( 'Y-m-d' );
		}

		if ( preg_match( '/^(\d+)daysAgo$/', $date, $matches ) ) {
			return $now->modify( '-' . (int) $matches[1] . ' days' )->format( 'Y-m-d' );
		}

		return $date;
	}

	/**
	 * Parse GA4 report response
	 *
	 * @param mixed $response API response object.
	 * @return array Parsed data.
	 */
	private function parse_report_response( $response ) {
		$data = array(
			'rows'   => array(),
			'totals' => array(),
		);

		// Parse dimension headers.
		$dimension_headers = array();
		if ( $response->getDimensionHeaders() ) {
			foreach ( $response->getDimensionHeaders() as $header ) {
				$dimension_headers[] = $header->getName();
			}
		}

		// Parse metric headers.
		$metric_headers = array();
		if ( $response->getMetricHeaders() ) {
			foreach ( $response->getMetricHeaders() as $header ) {
				$metric_headers[] = $header->getName();
			}
		}

		// Parse rows.
		if ( $response->getRows() ) {
			foreach ( $response->getRows() as $row ) {
				$row_data = array();

				// Add dimensions.
				$dimension_values = $row->getDimensionValues();
				foreach ( $dimension_values as $index => $value ) {
					$row_data[ $dimension_headers[ $index ] ] = $value->getValue();
				}

				// Add metrics.
				$metric_values = $row->getMetricValues();
				foreach ( $metric_values as $index => $value ) {
					$row_data[ $metric_headers[ $index ] ] = $value->getValue();
				}

				$data['rows'][] = $row_data;
			}
		}

		// Parse totals.
		if ( $response->getTotals() ) {
			foreach ( $response->getTotals() as $total ) {
				$total_values = $total->getMetricValues();
				foreach ( $total_values as $index => $value ) {
					$data['totals'][ $metric_headers[ $index ] ] = $value->getValue();
				}
			}
		}

		// Add row count.
		$data['row_count'] = $response->getRowCount();

		return $data;
	}
}
