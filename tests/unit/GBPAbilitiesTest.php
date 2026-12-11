<?php
/**
 * Tests for the GBP_Abilities class (Google Business Profile, Beta).
 *
 * HTTP answers are simulated with the shapes in Google's reference pages.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Abilities\Abilities_Registrar;
use Specflux_Marketing_Analytics\Abilities\GBP_Abilities;
use Specflux_Marketing_Analytics\API_Clients\GBP_Client;
use Specflux_Marketing_Analytics\Credentials\Credential_Manager;
use Specflux_Marketing_Analytics\Credentials\Platform_Registry;
use Specflux_Marketing_Analytics\Integrations\GBP_Integration;

/**
 * GBP abilities test class.
 */
class GBPAbilitiesTest extends TestCase {

	/**
	 * Reset state.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options, $mock_transients;
		$mock_options                  = array();
		$mock_transients               = array();
		$GLOBALS['mock_http_requests'] = array();
		unset( $GLOBALS['mock_http_handler'] );
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] = array( new GBP_Integration(), 'register_platform' );
		Platform_Registry::reset();
		Abilities_Registrar::reset();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['mock_http_handler'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] );
		Platform_Registry::reset();
		parent::tearDown();
	}

	/**
	 * Sign in and choose one location.
	 */
	private function connect(): void {
		( new Credential_Manager() )->save_credentials( 'gbp', array( 'access_token' => 'ya29.t', 'refresh_token' => 'r', 'expires_at' => time() + 3600 ) );
		( new GBP_Client() )->save_selection( 'accounts/999', array( array( 'name' => 'locations/111', 'title' => 'Main Street Dental' ) ) );
	}

	/**
	 * Decode a tool result.
	 *
	 * @param array $result Tool result.
	 * @return array
	 */
	private function decode( array $result ): array {
		return json_decode( $result['content'][0]['text'], true ) ?? array();
	}

	/**
	 * Performance API that gives the current window 10 website clicks and the previous 5.
	 *
	 * @param string $current_start Start date of the current window.
	 */
	private function performance_handler( string $current_start ): void {
		$GLOBALS['mock_http_handler'] = static function ( $url ) use ( $current_start ) {
			list( $y, $m, $d ) = array_map( 'intval', explode( '-', $current_start ) );
			$is_current        = false !== strpos( $url, "dailyRange.start_date.year=$y&dailyRange.start_date.month=$m&dailyRange.start_date.day=$d" );
			$date              = $is_current ? array( $y, $m, $d ) : array_map( 'intval', explode( '-', gmdate( 'Y-m-d', strtotime( $current_start . ' -28 days' ) ) ) );

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'multiDailyMetricTimeSeries' => array(
							array(
								'dailyMetricTimeSeries' => array(
									array(
										'dailyMetric' => 'WEBSITE_CLICKS',
										'timeSeries'  => array( 'datedValues' => array( array( 'date' => array( 'year' => $date[0], 'month' => $date[1], 'day' => $date[2] ), 'value' => $is_current ? '10' : '5' ) ) ),
									),
									array(
										'dailyMetric' => 'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
										'timeSeries'  => array( 'datedValues' => array( array( 'date' => array( 'year' => $date[0], 'month' => $date[1], 'day' => $date[2] ), 'value' => $is_current ? '200' : '100' ) ) ),
									),
								),
							),
						),
					)
				),
			);
		};
	}

	/**
	 * Nothing is registered until Business Profile is connected.
	 */
	public function test_not_registered_without_credentials(): void {
		$before = count( Abilities_Registrar::get_registered_tools() );
		( new GBP_Abilities() )->register();
		$this->assertCount( $before, Abilities_Registrar::get_registered_tools() );
	}

	/**
	 * Three read-only tools register with descriptions that say when to use them.
	 */
	public function test_registers_three_read_only_tools(): void {
		$this->connect();
		( new GBP_Abilities() )->register();
		$tools = Abilities_Registrar::get_registered_tools();

		foreach ( array( 'get-gbp-performance', 'get-gbp-search-keywords', 'get-gbp-review-summary' ) as $slug ) {
			$tool = $tools[ 'marketing-analytics/' . $slug ];
			$this->assertTrue( $tool['meta']['annotations']['readonly'] );
			$this->assertSame( array( Abilities_Registrar::class, 'can_access' ), $tool['permission_callback'] );
			$this->assertGreaterThan( 120, strlen( $tool['description'] ) );
			$this->assertMatchesRegularExpression( '/\b(use|Use)\b/', $tool['description'] );
			$this->assertStringContainsString( 'Beta', $tool['description'] );
		}
		$this->assertStringContainsString( '3 days ago', $tools['marketing-analytics/get-gbp-performance']['description'], 'The data lag is stated.' );
	}

	/**
	 * Not connected: a clear error pointing at Connections.
	 */
	public function test_not_connected_error(): void {
		$result = ( new GBP_Abilities() )->execute_get_performance( array() );

		$this->assertTrue( $result['isError'] );
		$this->assertStringContainsString( 'Connections', $result['content'][0]['text'] );
		$this->assertSame( array(), $GLOBALS['mock_http_requests'] );
	}

	/**
	 * Performance: totals, split by Search/Maps and device, previous period and change.
	 */
	public function test_performance_with_previous_period(): void {
		$this->connect();
		$period = GBP_Abilities::resolve_period( array() );
		$this->performance_handler( $period['start_date'] );

		$out = $this->decode( ( new GBP_Abilities() )->execute_get_performance( array() ) );

		$this->assertSame( 10, $out['totals']['website_clicks'] );
		$this->assertSame( 200, $out['totals']['impressions'] );
		$this->assertSame( 200, $out['totals']['impressions_maps'] );
		$this->assertSame( 200, $out['totals']['impressions_mobile'] );
		$this->assertSame( 200, $out['breakdown']['maps_mobile'] );
		$this->assertSame( 5, $out['previous_totals']['website_clicks'] );
		$this->assertSame( 100.0, (float) $out['change']['website_clicks'] );
		$this->assertSame( $period['previous_start_date'], $out['previous_period']['start_date'] );
		$this->assertSame( 28, $out['row_count'] );
		$this->assertSame( array( 'Main Street Dental' ), $out['locations'] );
		$this->assertArrayNotHasKey( 'no_data', $out );
		$this->assertArrayNotHasKey( 'previous_start_date', $out['period'] );
		$this->assertStringContainsString( 'a few days late', implode( ' ', $out['notes'] ) );
	}

	/**
	 * The default window ends 3 days ago, and the previous window is the same length right before it.
	 */
	public function test_default_and_previous_windows(): void {
		$period = GBP_Abilities::resolve_period( array() );
		$today  = ( new \DateTimeImmutable( 'today', wp_timezone() ) );

		$this->assertSame( $today->modify( '-3 days' )->format( 'Y-m-d' ), $period['end_date'] );
		$this->assertSame( $today->modify( '-30 days' )->format( 'Y-m-d' ), $period['start_date'] );
		$this->assertSame( ( new \DateTimeImmutable( $period['start_date'] ) )->modify( '-1 day' )->format( 'Y-m-d' ), $period['previous_end_date'] );
		$this->assertSame( ( new \DateTimeImmutable( $period['previous_end_date'] ) )->modify( '-27 days' )->format( 'Y-m-d' ), $period['previous_start_date'] );
	}

	/**
	 * Bad windows are refused with a reason.
	 */
	public function test_invalid_periods_rejected(): void {
		$future = ( new \DateTimeImmutable( 'tomorrow', wp_timezone() ) )->format( 'Y-m-d' );
		foreach ( array(
			array( 'start_date' => '2026-13-40' ),
			array( 'end_date' => 'yesterday' ),
			array( 'start_date' => '2026-02-02', 'end_date' => '2026-01-01' ),
			array( 'end_date' => $future ),
			array( 'start_date' => '2020-01-01', 'end_date' => '2026-01-01' ),
		) as $args ) {
			try {
				GBP_Abilities::resolve_period( $args );
				$this->fail( 'Expected exception for ' . wp_json_encode( $args ) );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}

		$this->connect();
		$result = ( new GBP_Abilities() )->execute_get_performance( array( 'start_date' => 'soon' ) );
		$this->assertTrue( $result['isError'] );
	}

	/**
	 * include_previous false skips the second round of requests.
	 */
	public function test_previous_period_can_be_skipped(): void {
		$this->connect();
		$this->performance_handler( GBP_Abilities::resolve_period( array() )['start_date'] );

		$out = $this->decode( ( new GBP_Abilities() )->execute_get_performance( array( 'include_previous' => false ) ) );

		$this->assertArrayNotHasKey( 'previous_totals', $out );
		$this->assertCount( 1, $GLOBALS['mock_http_requests'] );
	}

	/**
	 * Empty data is an honest "no data", not an error and not a made-up zero trend.
	 */
	public function test_empty_data_says_so(): void {
		$this->connect();
		$GLOBALS['mock_http_handler'] = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '{}',
			);
		};

		$result = ( new GBP_Abilities() )->execute_get_performance( array() );
		$out    = $this->decode( $result );

		$this->assertArrayNotHasKey( 'isError', $result );
		$this->assertTrue( $out['no_data'] );
		$this->assertStringContainsString( 'no Business Profile activity', $out['message'] );
		$this->assertSame( 0, $out['totals']['impressions'] );
	}

	/**
	 * Google's "API not enabled", "no approval yet" and "slow down" answers reach the model as clear errors.
	 */
	public function test_api_errors_are_clear_tool_errors(): void {
		$this->connect();

		$GLOBALS['mock_http_handler'] = static function () {
			return array(
				'response' => array( 'code' => 403 ),
				'body'     => wp_json_encode( array( 'error' => array( 'code' => 403, 'message' => 'My Business Account Management API has not been used in project 1 before or it is disabled.', 'status' => 'PERMISSION_DENIED', 'details' => array( array( 'reason' => 'SERVICE_DISABLED', 'metadata' => array( 'service' => 'businessprofileperformance.googleapis.com' ) ) ) ) ) ),
			);
		};
		$disabled = ( new GBP_Abilities() )->execute_get_performance( array() );
		$this->assertTrue( $disabled['isError'] );
		$this->assertStringContainsString( 'is not turned on in your Google Cloud project', $disabled['content'][0]['text'] );

		$GLOBALS['mock_transients'] = array();
		$GLOBALS['mock_http_handler'] = static function () {
			return array(
				'response' => array( 'code' => 429 ),
				'body'     => wp_json_encode( array( 'error' => array( 'code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Quota exceeded' ) ) ),
			);
		};
		$limited = ( new GBP_Abilities() )->execute_get_search_keywords( array() );
		$this->assertTrue( $limited['isError'] );
		$this->assertStringContainsString( 'limiting requests', $limited['content'][0]['text'] );
	}

	/**
	 * Keywords: default window is the last three full months; rows carry impressions or fewer_than.
	 */
	public function test_search_keywords(): void {
		$this->connect();
		$GLOBALS['mock_http_handler'] = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'searchKeywordsCounts' => array(
							array( 'searchKeyword' => 'dentist near me', 'insightsValue' => array( 'value' => '120' ) ),
							array( 'searchKeyword' => 'braces', 'insightsValue' => array( 'threshold' => '15' ) ),
						),
					)
				),
			);
		};

		$out    = $this->decode( ( new GBP_Abilities() )->execute_get_search_keywords( array( 'limit' => 1 ) ) );
		$months = GBP_Abilities::resolve_months( array() );

		$this->assertSame( 1, $out['row_count'] );
		$this->assertSame( 'dentist near me', $out['rows'][0]['keyword'] );
		$this->assertSame( 120, $out['rows'][0]['impressions'] );
		$this->assertSame( ( new \DateTimeImmutable( 'first day of last month', wp_timezone() ) )->format( 'Y-m' ), $months['end_month'] );
		$this->assertSame( ( new \DateTimeImmutable( 'first day of -3 months', wp_timezone() ) )->format( 'Y-m' ), $months['start_month'] );
		$this->assertSame( $months, $out['period'] );
	}

	/**
	 * Keywords: nothing returned is "no data"; bad months are refused.
	 */
	public function test_search_keywords_empty_and_invalid(): void {
		$this->connect();
		$GLOBALS['mock_http_handler'] = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '{}',
			);
		};
		$out = $this->decode( ( new GBP_Abilities() )->execute_get_search_keywords( array() ) );
		$this->assertTrue( $out['no_data'] );

		$next = ( new \DateTimeImmutable( 'first day of next month', wp_timezone() ) )->format( 'Y-m' );
		foreach ( array( array( 'start_month' => '2026-13' ), array( 'end_month' => $next ), array( 'start_month' => '2026-05', 'end_month' => '2026-01' ) ) as $args ) {
			$this->assertTrue( ( new GBP_Abilities() )->execute_get_search_keywords( $args )['isError'] );
		}
	}

	/**
	 * Reviews: counts and rating only, and nothing personal appears anywhere in the output.
	 */
	public function test_review_summary_has_no_personal_data(): void {
		$this->connect();
		$GLOBALS['mock_http_handler'] = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'reviews'          => array( array( 'reviewer' => array( 'displayName' => 'Maria Gonzalez' ), 'comment' => 'Maria here, lovely staff', 'starRating' => 'FIVE' ) ),
						'averageRating'    => 4.8,
						'totalReviewCount' => 52,
					)
				),
			);
		};

		$result = ( new GBP_Abilities() )->execute_get_review_summary();
		$text   = $result['content'][0]['text'];
		$out    = json_decode( $text, true );

		$this->assertSame( 52, $out['total_reviews'] );
		$this->assertSame( 4.8, $out['average_rating'] );
		$this->assertStringNotContainsString( 'Maria', $text );
		$this->assertStringNotContainsString( 'lovely', $text );
		$this->assertStringNotContainsString( 'reviewer', $text );
	}

	/**
	 * Reviews: none yet is "no data".
	 */
	public function test_review_summary_without_reviews(): void {
		$this->connect();
		$GLOBALS['mock_http_handler'] = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '{}',
			);
		};

		$out = $this->decode( ( new GBP_Abilities() )->execute_get_review_summary() );

		$this->assertTrue( $out['no_data'] );
		$this->assertSame( 0, $out['total_reviews'] );
		$this->assertNull( $out['average_rating'] );
	}

	/**
	 * Change is null, not infinity, when the earlier period was zero.
	 */
	public function test_change_handles_a_zero_previous_period(): void {
		$change = GBP_Abilities::change( array( 'calls' => 5, 'views' => 50 ), array( 'calls' => 0, 'views' => 100 ) );

		$this->assertNull( $change['calls'] );
		$this->assertSame( -50.0, $change['views'] );
	}
}
