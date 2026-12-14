<?php
/**
 * Tests for the GBP_Client class (Google Business Profile, Beta).
 *
 * Response shapes follow Google's reference pages for the Business Profile
 * Performance, Account Management, Business Information and v4 Reviews APIs.
 * The HTTP calls are simulated; nothing here talks to Google.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\API_Clients\GBP_Api_Exception;
use Specflux_Marketing_Analytics\API_Clients\GBP_Client;
use Specflux_Marketing_Analytics\Credentials\Credential_Manager;
use Specflux_Marketing_Analytics\Credentials\Platform_Registry;
use Specflux_Marketing_Analytics\Integrations\GBP_Integration;

/**
 * GBP client test class.
 */
class GBPClientTest extends TestCase {

	/**
	 * Reset state and the HTTP mock.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options, $mock_transients;
		$mock_options                  = array();
		$mock_transients               = array();
		$GLOBALS['mock_http_requests'] = array();
		unset( $GLOBALS['mock_http_handler'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_gbp_hosted_enabled'] );
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] = array( new GBP_Integration(), 'register_platform' );
		Platform_Registry::reset();
	}

	/**
	 * Clean up globals.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['mock_http_handler'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_gbp_hosted_enabled'] );
		Platform_Registry::reset();
		parent::tearDown();
	}

	/**
	 * Store a valid sign-in and one or more chosen locations.
	 *
	 * @param array $locations Locations, name => title.
	 * @param array $token     Token overrides.
	 */
	private function connect( array $locations = array( 'locations/111' => 'Main Street Dental' ), array $token = array() ): void {
		( new Credential_Manager() )->save_credentials(
			'gbp',
			array_merge(
				array(
					'access_token'  => 'ya29.test-access',
					'refresh_token' => 'refresh-1',
					'expires_at'    => time() + 3600,
				),
				$token
			)
		);

		$list = array();
		foreach ( $locations as $name => $title ) {
			$list[] = array(
				'name'  => $name,
				'title' => $title,
			);
		}
		( new GBP_Client() )->save_selection( 'accounts/999', $list );
	}

	/**
	 * Answer every request with one JSON body.
	 *
	 * @param array $body Body.
	 * @param int   $code HTTP status.
	 */
	private function respond( array $body, int $code = 200 ): void {
		$GLOBALS['mock_http_handler'] = static function () use ( $body, $code ) {
			return array(
				'response' => array( 'code' => $code ),
				'body'     => wp_json_encode( $body ),
			);
		};
	}

	/**
	 * A Performance API body for fetchMultiDailyMetricsTimeSeries.
	 *
	 * @param array $series Metric => list of array( day, value ) for 2026-05.
	 */
	private function performance_body( array $series ): array {
		$out = array();
		foreach ( $series as $metric => $points ) {
			$dated = array();
			foreach ( $points as $point ) {
				$dated[] = array(
					'date'  => array(
						'year'  => 2026,
						'month' => 5,
						'day'   => $point[0],
					),
					'value' => (string) $point[1],
				);
			}
			$out[] = array(
				'dailyMetric' => $metric,
				'timeSeries'  => array( 'datedValues' => $dated ),
			);
		}

		return array( 'multiDailyMetricTimeSeries' => array( array( 'dailyMetricTimeSeries' => $out ) ) );
	}

	/**
	 * Performance: the request is shaped per the docs and the figures are read.
	 */
	public function test_performance_request_shape_and_zero_fill(): void {
		$this->connect();
		$this->respond(
			$this->performance_body(
				array(
					'WEBSITE_CLICKS'                    => array( array( 1, 4 ), array( 3, 2 ) ), // Day 2 omitted: zero.
					'BUSINESS_IMPRESSIONS_MOBILE_SEARCH' => array( array( 1, 100 ) ),
				)
			)
		);

		$data = ( new GBP_Client() )->get_performance( '2026-05-01', '2026-05-03' );

		$this->assertSame( 6, $data['totals']['website_clicks'] );
		$this->assertSame( 100, $data['totals']['impressions_search_mobile'] );
		$this->assertCount( 3, $data['rows'] );
		$this->assertSame( 0, $data['rows'][1]['website_clicks'], 'A day Google leaves out is a zero.' );
		$this->assertSame( 2, $data['rows'][2]['website_clicks'] );

		$request = $GLOBALS['mock_http_requests'][0];
		$this->assertStringStartsWith( 'https://businessprofileperformance.googleapis.com/v1/locations/111:fetchMultiDailyMetricsTimeSeries?', $request['url'] );
		$this->assertStringContainsString( 'dailyMetrics=WEBSITE_CLICKS&dailyMetrics=CALL_CLICKS', str_replace( array( 'dailyMetrics=BUSINESS_IMPRESSIONS_MOBILE_SEARCH&', 'dailyMetrics=BUSINESS_IMPRESSIONS_DESKTOP_SEARCH&', 'dailyMetrics=BUSINESS_IMPRESSIONS_MOBILE_MAPS&', 'dailyMetrics=BUSINESS_IMPRESSIONS_DESKTOP_MAPS&' ), '', $request['url'] ) );
		$this->assertStringContainsString( 'dailyRange.start_date.year=2026&dailyRange.start_date.month=5&dailyRange.start_date.day=1', $request['url'] );
		$this->assertStringContainsString( 'dailyRange.end_date.day=3', $request['url'] );
		$this->assertSame( 'Bearer ya29.test-access', $request['args']['headers']['Authorization'] );
		$this->assertStringNotContainsString( 'ya29', $request['url'], 'The token is sent in a header, not the URL.' );
	}

	/**
	 * Performance: several locations are summed.
	 */
	public function test_multi_location_aggregation(): void {
		$this->connect(
			array(
				'locations/111' => 'North',
				'locations/222' => 'South',
			)
		);
		$GLOBALS['mock_http_handler'] = function ( $url ) {
			$value = false !== strpos( $url, 'locations/111' ) ? 10 : 5;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( $this->performance_body( array( 'CALL_CLICKS' => array( array( 2, $value ) ) ) ) ),
			);
		};

		$data = ( new GBP_Client() )->get_performance( '2026-05-01', '2026-05-03' );

		$this->assertSame( 15, $data['totals']['call_clicks'] );
		$this->assertCount( 2, $GLOBALS['mock_http_requests'] );
		$this->assertSame( array( 'North', 'South' ), array_column( $data['locations'], 'title' ) );
	}

	/**
	 * Performance: one location Google refuses does not sink the rest, and is reported.
	 */
	public function test_one_location_failing_is_skipped_and_reported(): void {
		$this->connect(
			array(
				'locations/111' => 'North',
				'locations/222' => 'South',
			)
		);
		$GLOBALS['mock_http_handler'] = function ( $url ) {
			if ( false !== strpos( $url, 'locations/222' ) ) {
				return array(
					'response' => array( 'code' => 404 ),
					'body'     => wp_json_encode( array( 'error' => array( 'status' => 'NOT_FOUND' ) ) ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( $this->performance_body( array( 'CALL_CLICKS' => array( array( 2, 7 ) ) ) ) ),
			);
		};

		$data = ( new GBP_Client() )->get_performance( '2026-05-01', '2026-05-03' );

		$this->assertSame( 7, $data['totals']['call_clicks'] );
		$this->assertSame( 'South', $data['skipped'][0]['location'] );
	}

	/**
	 * Performance: a 400 for the optional metrics is retried with the core metrics only.
	 */
	public function test_optional_metrics_dropped_on_bad_request(): void {
		$this->connect();
		$GLOBALS['mock_http_handler'] = function ( $url ) {
			if ( false !== strpos( $url, 'BUSINESS_BOOKINGS' ) ) {
				return array(
					'response' => array( 'code' => 400 ),
					'body'     => wp_json_encode( array( 'error' => array( 'message' => 'Unsupported metric' ) ) ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( $this->performance_body( array( 'WEBSITE_CLICKS' => array( array( 1, 3 ) ) ) ) ),
			);
		};

		$data = ( new GBP_Client() )->get_performance( '2026-05-01', '2026-05-02' );

		$this->assertSame( 3, $data['totals']['website_clicks'] );
		$this->assertSame( 0, $data['totals']['bookings'] );
		$this->assertCount( 2, $GLOBALS['mock_http_requests'] );
	}

	/**
	 * Performance: nothing returned is zeros with every day present, not an error.
	 */
	public function test_empty_response_is_zero_rows(): void {
		$this->connect();
		$this->respond( array() );

		$data = ( new GBP_Client() )->get_performance( '2026-05-01', '2026-05-03' );

		$this->assertCount( 3, $data['rows'] );
		$this->assertSame( 0, array_sum( $data['totals'] ) );
	}

	/**
	 * The second identical read comes from the cache.
	 */
	public function test_results_are_cached(): void {
		$this->connect();
		$this->respond( array() );
		$client = new GBP_Client();

		$client->get_performance( '2026-05-01', '2026-05-03' );
		$client->get_performance( '2026-05-01', '2026-05-03' );

		$this->assertCount( 1, $GLOBALS['mock_http_requests'] );
		$this->assertSame( 6 * HOUR_IN_SECONDS, ( new \Specflux_Marketing_Analytics\Cache\Cache_Manager() )->get_default_ttl( 'gbp' ) );
	}

	/**
	 * Not connected, and connected with no location, each say what to do.
	 */
	public function test_not_connected_and_no_location(): void {
		try {
			( new GBP_Client() )->get_performance( '2026-05-01', '2026-05-03' );
			$this->fail( 'Expected exception.' );
		} catch ( GBP_Api_Exception $e ) {
			$this->assertSame( GBP_Api_Exception::KIND_NOT_CONNECTED, $e->get_kind() );
			$this->assertStringContainsString( 'Connections', $e->getMessage() );
		}

		( new Credential_Manager() )->save_credentials( 'gbp', array( 'access_token' => 'x', 'refresh_token' => 'y', 'expires_at' => time() + 3600 ) );
		try {
			( new GBP_Client() )->get_performance( '2026-05-01', '2026-05-03' );
			$this->fail( 'Expected exception.' );
		} catch ( GBP_Api_Exception $e ) {
			$this->assertStringContainsString( 'Choose which Business Profile location', $e->getMessage() );
		}
		$this->assertSame( array(), $GLOBALS['mock_http_requests'], 'No request without a location.' );
	}

	/**
	 * The API is not enabled in the customer's Cloud project (HTTP 403 SERVICE_DISABLED).
	 */
	public function test_api_not_enabled_is_mapped_to_the_fix(): void {
		$this->connect();
		$this->respond(
			array(
				'error' => array(
					'code'    => 403,
					'message' => 'Business Profile Performance API has not been used in project 123 before or it is disabled. Enable it by visiting https://console.developers.google.com/apis/api/businessprofileperformance.googleapis.com/overview?project=123 then retry.',
					'status'  => 'PERMISSION_DENIED',
					'details' => array(
						array(
							'@type'    => 'type.googleapis.com/google.rpc.ErrorInfo',
							'reason'   => 'SERVICE_DISABLED',
							'metadata' => array( 'service' => 'businessprofileperformance.googleapis.com' ),
						),
					),
				),
			),
			403
		);

		try {
			( new GBP_Client() )->get_performance( '2026-05-01', '2026-05-03' );
			$this->fail( 'Expected exception.' );
		} catch ( GBP_Api_Exception $e ) {
			$this->assertSame( GBP_Api_Exception::KIND_API_DISABLED, $e->get_kind() );
			$this->assertStringContainsString( 'Business Profile Performance API', $e->getMessage() );
			$this->assertStringContainsString( 'Enable', $e->getMessage() );
		}
		$this->assertCount( 1, $GLOBALS['mock_http_requests'], 'A connection-wide error stops after the first location.' );
	}

	/**
	 * A 403 that is not "API disabled" points at ownership and approval.
	 */
	public function test_permission_denied_without_service_disabled(): void {
		$this->connect();
		$this->respond( array( 'error' => array( 'code' => 403, 'message' => 'The caller does not have permission', 'status' => 'PERMISSION_DENIED' ) ), 403 );

		try {
			( new GBP_Client() )->list_accounts();
			$this->fail( 'Expected exception.' );
		} catch ( GBP_Api_Exception $e ) {
			$this->assertSame( GBP_Api_Exception::KIND_FORBIDDEN, $e->get_kind() );
			$this->assertStringContainsString( 'owner or manager', $e->getMessage() );
		}
	}

	/**
	 * HTTP 429 is a rate limit, and a zero quota means Google has not approved API access.
	 */
	public function test_quota_errors(): void {
		$this->connect();
		$this->respond( array( 'error' => array( 'code' => 429, 'message' => 'Quota exceeded for quota metric', 'status' => 'RESOURCE_EXHAUSTED' ) ), 429 );
		try {
			( new GBP_Client() )->get_performance( '2026-05-01', '2026-05-02' );
			$this->fail( 'Expected exception.' );
		} catch ( GBP_Api_Exception $e ) {
			$this->assertSame( GBP_Api_Exception::KIND_RATE_LIMITED, $e->get_kind() );
			$this->assertStringContainsString( 'Wait a minute', $e->getMessage() );
		}

		$this->respond(
			array(
				'error' => array(
					'code'    => 429,
					'message' => 'Quota exceeded for quota metric \'Requests\' and limit \'Requests per minute\' of service \'mybusinessaccountmanagement.googleapis.com\'',
					'status'  => 'RESOURCE_EXHAUSTED',
					'details' => array( array( 'reason' => 'RATE_LIMIT_EXCEEDED', 'metadata' => array( 'quota_limit_value' => '0' ) ) ),
				),
			),
			429
		);
		try {
			( new GBP_Client() )->list_accounts();
			$this->fail( 'Expected exception.' );
		} catch ( GBP_Api_Exception $e ) {
			$this->assertSame( GBP_Api_Exception::KIND_NOT_APPROVED, $e->get_kind() );
			$this->assertStringContainsString( 'not approved', $e->getMessage() );
		}
	}

	/**
	 * An expired token that cannot be refreshed says to reconnect, and makes no request.
	 */
	public function test_token_refresh_failure(): void {
		$this->connect( array( 'locations/111' => 'Main' ), array( 'expires_at' => time() - 60 ) );

		try {
			( new GBP_Client() )->get_performance( '2026-05-01', '2026-05-03' );
			$this->fail( 'Expected exception.' );
		} catch ( GBP_Api_Exception $e ) {
			$this->assertSame( GBP_Api_Exception::KIND_AUTH, $e->get_kind() );
			$this->assertStringContainsString( 'connect again', $e->getMessage() );
		}
		$this->assertSame( array(), $GLOBALS['mock_http_requests'] );
	}

	/**
	 * A 401 from Google with a token that cannot be refreshed ends in the same message, after one request.
	 */
	public function test_401_without_working_refresh(): void {
		$this->connect();
		$this->respond( array( 'error' => array( 'code' => 401, 'status' => 'UNAUTHENTICATED' ) ), 401 );

		try {
			( new GBP_Client() )->list_accounts();
			$this->fail( 'Expected exception.' );
		} catch ( GBP_Api_Exception $e ) {
			$this->assertSame( GBP_Api_Exception::KIND_AUTH, $e->get_kind() );
		}
		$this->assertCount( 1, $GLOBALS['mock_http_requests'] );
	}

	/**
	 * A transport failure does not expose internals.
	 */
	public function test_transport_failure(): void {
		$this->connect();
		$GLOBALS['mock_http_handler'] = static function () {
			return new \WP_Error( 'http_request_failed', 'cURL error 6: could not resolve host with ya29.test-access' );
		};

		try {
			( new GBP_Client() )->list_accounts();
			$this->fail( 'Expected exception.' );
		} catch ( GBP_Api_Exception $e ) {
			$this->assertSame( GBP_Api_Exception::KIND_TRANSPORT, $e->get_kind() );
			$this->assertStringNotContainsString( 'ya29', $e->getMessage() );
		}
	}

	/**
	 * Accounts and locations are listed with the documented parameters.
	 */
	public function test_list_accounts_and_locations(): void {
		$this->connect();
		$GLOBALS['mock_http_handler'] = static function ( $url ) {
			if ( 0 === strpos( $url, 'https://mybusinessaccountmanagement.googleapis.com/v1/accounts' ) ) {
				$body = array( 'accounts' => array( array( 'name' => 'accounts/999', 'accountName' => 'Dental Group', 'type' => 'ORGANIZATION' ) ) );
			} else {
				$body = array( 'locations' => array( array( 'name' => 'locations/111', 'title' => 'Main Street Dental' ), array( 'name' => 'bad', 'title' => 'x' ) ) );
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( $body ),
			);
		};

		$client    = new GBP_Client();
		$accounts  = $client->list_accounts();
		$locations = $client->list_locations( 'accounts/999' );

		$this->assertSame( 'Dental Group', $accounts[0]['account_name'] );
		$this->assertSame( array( array( 'name' => 'locations/111', 'title' => 'Main Street Dental' ) ), $locations, 'A malformed name is dropped.' );
		$this->assertStringContainsString( 'pageSize=20', $GLOBALS['mock_http_requests'][0]['url'] );
		$this->assertStringStartsWith( 'https://mybusinessbusinessinformation.googleapis.com/v1/accounts/999/locations?', $GLOBALS['mock_http_requests'][1]['url'] );
		$this->assertStringContainsString( 'readMask=name%2Ctitle', $GLOBALS['mock_http_requests'][1]['url'] );
	}

	/**
	 * The connection test reports accounts found, and a Google user with none.
	 */
	public function test_connection_test(): void {
		$this->connect();
		$this->respond( array( 'accounts' => array( array( 'name' => 'accounts/1' ), array( 'name' => 'accounts/2' ) ) ) );
		$ok = ( new GBP_Client() )->test_connection();
		$this->assertTrue( $ok['success'] );
		$this->assertStringContainsString( '2 accounts', $ok['message'] );

		$this->respond( array() );
		$none = ( new GBP_Client() )->test_connection();
		$this->assertFalse( $none['success'] );
		$this->assertStringContainsString( 'no Business Profile accounts', $none['message'] );
	}

	/**
	 * Keywords: monthly range parameters, merging across locations, thresholds and paging.
	 */
	public function test_search_keywords_merge_thresholds_and_paging(): void {
		$this->connect(
			array(
				'locations/111' => 'North',
				'locations/222' => 'South',
			)
		);
		$GLOBALS['mock_http_handler'] = static function ( $url ) {
			if ( false !== strpos( $url, 'locations/111' ) && false === strpos( $url, 'pageToken' ) ) {
				$body = array(
					'searchKeywordsCounts' => array(
						array( 'searchKeyword' => 'dentist near me', 'insightsValue' => array( 'value' => '120' ) ),
						array( 'searchKeyword' => 'tooth whitening', 'insightsValue' => array( 'threshold' => '15' ) ),
					),
					'nextPageToken'        => 'tok2',
				);
			} elseif ( false !== strpos( $url, 'locations/111' ) ) {
				$body = array( 'searchKeywordsCounts' => array( array( 'searchKeyword' => 'emergency dentist', 'insightsValue' => array( 'value' => '40' ) ) ) );
			} else {
				$body = array(
					'searchKeywordsCounts' => array(
						array( 'searchKeyword' => 'dentist near me', 'insightsValue' => array( 'value' => '30' ) ),
						array( 'searchKeyword' => 'tooth whitening', 'insightsValue' => array( 'threshold' => '15' ) ),
					),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( $body ),
			);
		};

		$data = ( new GBP_Client() )->get_search_keywords( '2026-03', '2026-05', 10 );
		$rows = array_column( $data['rows'], null, 'keyword' );

		$this->assertSame( 150, $rows['dentist near me']['impressions'] );
		$this->assertSame( 40, $rows['emergency dentist']['impressions'] );
		$this->assertNull( $rows['tooth whitening']['impressions'], 'Only thresholds: no exact figure.' );
		$this->assertSame( 30, $rows['tooth whitening']['fewer_than'] );
		$this->assertSame( 'dentist near me', $data['rows'][0]['keyword'], 'Highest first.' );
		$this->assertSame( 'tooth whitening', end( $data['rows'] )['keyword'], 'Hidden counts last.' );

		$first = $GLOBALS['mock_http_requests'][0]['url'];
		$this->assertStringContainsString( '/locations/111/searchkeywords/impressions/monthly?', $first );
		$this->assertStringContainsString( 'monthlyRange.start_month.year=2026&monthlyRange.start_month.month=3&monthlyRange.end_month.year=2026&monthlyRange.end_month.month=5', $first );
		$this->assertStringContainsString( 'pageToken=tok2', $GLOBALS['mock_http_requests'][1]['url'] );
	}

	/**
	 * Reviews: only the two aggregate figures survive; reviewer names and comments do not.
	 */
	public function test_review_summary_never_returns_reviewer_names(): void {
		$this->connect();
		$this->respond(
			array(
				'reviews'          => array(
					array(
						'reviewId'   => 'abc',
						'reviewer'   => array( 'displayName' => 'Jane Q. Smith', 'profilePhotoUrl' => 'https://example.com/jane.jpg' ),
						'starRating' => 'FIVE',
						'comment'    => 'Dr Lee was wonderful, call Jane on 555-0100',
					),
				),
				'averageRating'    => 4.6,
				'totalReviewCount' => 87,
			)
		);

		$data = ( new GBP_Client() )->get_review_summary();
		$json = wp_json_encode( $data );

		$this->assertSame( 87, $data['total_reviews'] );
		$this->assertSame( 4.6, $data['average_rating'] );
		foreach ( array( 'Jane', 'Smith', 'wonderful', '555-0100', 'profilePhotoUrl', 'reviewer', 'comment' ) as $leak ) {
			$this->assertStringNotContainsString( $leak, $json );
		}
		$this->assertStringContainsString( '/v4/accounts/999/locations/111/reviews?pageSize=1', $GLOBALS['mock_http_requests'][0]['url'] );
	}

	/**
	 * Reviews: several locations give a count-weighted average.
	 */
	public function test_review_summary_weighted_average(): void {
		$this->connect(
			array(
				'locations/111' => 'North',
				'locations/222' => 'South',
			)
		);
		$GLOBALS['mock_http_handler'] = static function ( $url ) {
			$body = false !== strpos( $url, 'locations/111' ) ? array( 'averageRating' => 5, 'totalReviewCount' => 10 ) : array( 'averageRating' => 3, 'totalReviewCount' => 30 );
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( $body ),
			);
		};

		$data = ( new GBP_Client() )->get_review_summary();

		$this->assertSame( 40, $data['total_reviews'] );
		$this->assertSame( 3.5, $data['average_rating'] );
	}

	/**
	 * The chosen locations are validated before they are saved.
	 */
	public function test_save_selection_validation(): void {
		$client = new GBP_Client();

		foreach ( array(
			array( 'not-an-account', array( array( 'name' => 'locations/1', 'title' => 'a' ) ) ),
			array( 'accounts/1', array( array( 'name' => 'locations/abc', 'title' => 'a' ) ) ),
			array( 'accounts/1', array() ),
		) as $case ) {
			try {
				$client->save_selection( $case[0], $case[1] );
				$this->fail( 'Expected exception.' );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}

		$many = array();
		for ( $i = 1; $i <= GBP_Client::MAX_LOCATIONS + 1; $i++ ) {
			$many[] = array( 'name' => 'locations/' . $i, 'title' => 'L' . $i );
		}
		$this->expectException( \InvalidArgumentException::class );
		$client->save_selection( 'accounts/1', $many );
	}

	/**
	 * Disconnecting removes the saved locations along with the sign-in.
	 */
	public function test_disconnect_forgets_locations(): void {
		$this->connect();
		$this->assertTrue( GBP_Client::has_locations() );

		( new Credential_Manager() )->delete_credentials( 'gbp' );

		$this->assertFalse( GBP_Client::has_locations() );
		$this->assertFalse( GBP_Client::is_connected() );
	}
}
