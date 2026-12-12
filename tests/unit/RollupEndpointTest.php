<?php
/**
 * Tests for the agency link endpoint: authentication, HTTPS, rate limits and what it returns.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Tile_Payload;
use Specflux_Marketing_Analytics\Rollup\Rollup_Endpoint;
use Specflux_Marketing_Analytics\Rollup\Site_Links;
use Specflux_Marketing_Analytics\Tests\Rollup_Fixtures;

require_once dirname( __DIR__ ) . '/rollup-fixtures.php';

/**
 * Rollup_Endpoint tests.
 */
class RollupEndpointTest extends TestCase {

	use Rollup_Fixtures;

	/**
	 * Shared secret of the link made in setUp.
	 *
	 * @var string
	 */
	private $secret;

	/**
	 * Link id.
	 *
	 * @var string
	 */
	private $link_id;

	/**
	 * Dashboard shared by the link.
	 *
	 * @var int
	 */
	private $dashboard;

	protected function setUp(): void {
		$this->fixtures_up();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

		$this->dashboard = $this->make_dashboard(
			array(
				array( 'id' => 'k1', 'shape' => 'kpi', 'title' => 'Revenue' ),
				array( 'id' => 'ta', 'shape' => 'table', 'title' => 'Top customers' ),
			)
		);
		$this->warm_tile( $this->dashboard, 'k1', Tile_Payload::kpi( 1500, 'USD', 1000 ) );
		$this->warm_tile( $this->dashboard, 'ta', Tile_Payload::table( array( array( 'key' => 'name', 'label' => 'Name', 'type' => 'text' ) ), array( array( 'name' => 'Jane Doe jane@example.com' ) ) ) );

		$made          = ( new Site_Links() )->create( 'Agency', array( $this->dashboard ) );
		$this->secret  = $made['secret'];
		$this->link_id = $made['link']['id'];
	}

	protected function tearDown(): void {
		$this->fixtures_down();
	}

	private function http_status( $result ): int {
		return $result instanceof \WP_Error ? (int) ( $result->error_data[ $result->get_error_code() ]['status'] ?? 0 ) : 200;
	}

	public function test_valid_secret_over_https_is_accepted(): void {
		$result = ( new Rollup_Endpoint() )->authenticate( $this->secret, '203.0.113.9', true );

		$this->assertIsArray( $result );
		$this->assertSame( $this->link_id, $result['id'] );
	}

	public function test_missing_token_is_401(): void {
		$result = ( new Rollup_Endpoint() )->authenticate( null, '203.0.113.9', true );

		$this->assertSame( 401, $this->http_status( $result ) );
		$this->assertSame( 'specflux_mac_unauthorized', $result->get_error_code() );
	}

	public function test_wrong_token_is_401_and_says_nothing_about_which_part_is_wrong(): void {
		$wrong  = Site_Links::SECRET_PREFIX . str_repeat( 'b', 64 );
		$result = ( new Rollup_Endpoint() )->authenticate( $wrong, '203.0.113.9', true );

		$this->assertSame( 401, $this->http_status( $result ) );
		$this->assertSame( 'specflux_mac_unauthorized', $result->get_error_code() );
		$this->assertStringNotContainsString( 'revoked', strtolower( $result->get_error_message() ) );
	}

	public function test_malformed_token_is_401(): void {
		foreach ( array( 'abc', str_repeat( 'a', 300 ), Site_Links::SECRET_PREFIX . 'zz' ) as $bad ) {
			$this->assertSame( 401, $this->http_status( ( new Rollup_Endpoint() )->authenticate( $bad, '198.51.100.1', true ) ) );
		}
	}

	public function test_revoked_link_is_401_with_the_revoked_code_only_for_its_own_secret(): void {
		( new Site_Links() )->revoke( $this->link_id );
		$endpoint = new Rollup_Endpoint();

		$mine = $endpoint->authenticate( $this->secret, '203.0.113.9', true );
		$this->assertSame( 401, $this->http_status( $mine ) );
		$this->assertSame( 'specflux_mac_link_revoked', $mine->get_error_code() );

		$other = $endpoint->authenticate( Site_Links::SECRET_PREFIX . str_repeat( 'c', 64 ), '203.0.113.10', true );
		$this->assertSame( 'specflux_mac_unauthorized', $other->get_error_code() );
	}

	public function test_removed_link_is_an_ordinary_401(): void {
		( new Site_Links() )->remove( $this->link_id );

		$this->assertSame( 'specflux_mac_unauthorized', ( new Rollup_Endpoint() )->authenticate( $this->secret, '203.0.113.9', true )->get_error_code() );
	}

	public function test_http_is_refused_in_production_with_403_before_the_token_is_looked_at(): void {
		$result = ( new Rollup_Endpoint() )->authenticate( $this->secret, '203.0.113.9', false );

		$this->assertSame( 403, $this->http_status( $result ) );
		$this->assertSame( 'specflux_mac_https_required', $result->get_error_code() );
	}

	public function test_permission_refuses_plain_http_in_production_and_allows_it_on_local_and_development(): void {
		$request = new class( $this->secret ) {
			private $secret;
			public function __construct( $secret ) {
				$this->secret = $secret;
			}
			public function get_header( $name ) {
				return 'Bearer ' . $this->secret;
			}
		};

		$GLOBALS['mock_is_ssl']  = false;
		$GLOBALS['mock_env_type'] = 'production';
		$this->assertSame( 403, $this->http_status( ( new Rollup_Endpoint() )->permission( $request ) ) );

		$GLOBALS['mock_env_type'] = 'staging';
		$this->assertSame( 403, $this->http_status( ( new Rollup_Endpoint() )->permission( $request ) ) );

		foreach ( array( 'local', 'development' ) as $env ) {
			$GLOBALS['mock_env_type'] = $env;
			$this->assertTrue( ( new Rollup_Endpoint() )->permission( $request ), $env );
		}

		$GLOBALS['mock_is_ssl']   = true;
		$GLOBALS['mock_env_type'] = 'production';
		$this->assertTrue( ( new Rollup_Endpoint() )->permission( $request ) );
	}

	public function test_permission_reads_a_bearer_header_and_nothing_else(): void {
		$make = static function ( $header ) {
			return new class( $header ) {
				private $header;
				public function __construct( $header ) {
					$this->header = $header;
				}
				public function get_header( $name ) {
					return $this->header;
				}
			};
		};

		$_SERVER['HTTP_AUTHORIZATION'] = '';
		$this->assertSame( 401, $this->http_status( ( new Rollup_Endpoint() )->permission( $make( 'Basic ' . base64_encode( 'a:b' ) ) ) ) );
		$this->assertSame( 401, $this->http_status( ( new Rollup_Endpoint() )->permission( $make( $this->secret ) ) ), 'a bare secret without "Bearer" is not accepted' );
		$this->assertTrue( ( new Rollup_Endpoint() )->permission( $make( 'bearer ' . $this->secret ) ) );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
	}

	public function test_a_secret_in_the_query_string_is_not_read(): void {
		$_GET['secret'] = $this->secret;
		$_GET['token']  = $this->secret;
		$request        = new class() {
			public function get_header( $name ) {
				return null;
			}
			public function get_param( $name ) {
				return $GLOBALS['mock_unused'] ?? null;
			}
		};

		$this->assertSame( 401, $this->http_status( ( new Rollup_Endpoint() )->permission( $request ) ) );
		$_GET = array();
	}

	public function test_parse_bearer(): void {
		$this->assertSame( 'abc', Rollup_Endpoint::parse_bearer( 'Bearer abc' ) );
		$this->assertSame( 'abc', Rollup_Endpoint::parse_bearer( '  BEARER   abc ' ) );
		$this->assertNull( Rollup_Endpoint::parse_bearer( 'Bearer' ) );
		$this->assertNull( Rollup_Endpoint::parse_bearer( 'Bearer a b' ) );
		$this->assertNull( Rollup_Endpoint::parse_bearer( 'Token abc' ) );
		$this->assertNull( Rollup_Endpoint::parse_bearer( null ) );
	}

	public function test_ten_failed_attempts_from_one_address_lock_it_out_with_429(): void {
		$endpoint = new Rollup_Endpoint();

		for ( $i = 0; $i < Rollup_Endpoint::FAIL_LIMIT; $i++ ) {
			$this->assertSame( 401, $this->http_status( $endpoint->authenticate( 'wrong', '198.51.100.7', true ) ) );
		}

		$locked = $endpoint->authenticate( 'wrong', '198.51.100.7', true );
		$this->assertSame( 429, $this->http_status( $locked ) );
		$this->assertGreaterThan( 0, $locked->error_data['specflux_mac_rate_limited']['retry_after'] );

		// A lockout answers even the right secret, from that address only.
		$this->assertSame( 429, $this->http_status( $endpoint->authenticate( $this->secret, '198.51.100.7', true ) ) );
		$this->assertIsArray( $endpoint->authenticate( $this->secret, '203.0.113.9', true ) );
	}

	public function test_a_link_is_limited_per_window_and_the_limit_is_per_link(): void {
		$endpoint = new Rollup_Endpoint();
		$other    = ( new Site_Links() )->create( 'Second', array( $this->dashboard ) );

		for ( $i = 0; $i < Rollup_Endpoint::LINK_LIMIT; $i++ ) {
			$this->assertIsArray( $endpoint->authenticate( $this->secret, '203.0.113.9', true ), 'request ' . $i );
		}

		$this->assertSame( 429, $this->http_status( $endpoint->authenticate( $this->secret, '203.0.113.9', true ) ) );
		$this->assertIsArray( $endpoint->authenticate( $other['secret'], '203.0.113.9', true ), 'another link is not affected' );
	}

	public function test_the_link_limit_can_be_tightened_by_filter_but_not_below_one(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_rollup_link_rate_limit'] = static function () {
			return array( 0, 1 );
		};
		$endpoint = new Rollup_Endpoint();

		$this->assertIsArray( $endpoint->authenticate( $this->secret, '203.0.113.9', true ) );
		$this->assertSame( 429, $this->http_status( $endpoint->authenticate( $this->secret, '203.0.113.9', true ) ) );
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_rollup_link_rate_limit'] );
	}

	public function test_counters_do_not_store_addresses_in_clear(): void {
		( new Rollup_Endpoint() )->authenticate( 'wrong', '198.51.100.99', true );

		$this->assertStringNotContainsString( '198.51.100.99', implode( ' ', array_keys( $GLOBALS['mock_transients'] ) ) );
	}

	public function test_response_carries_totals_only_and_never_runs_an_ability(): void {
		$endpoint = new Rollup_Endpoint();
		$link     = $endpoint->authenticate( $this->secret, '203.0.113.9', true );
		$data     = $endpoint->data_for( $link );
		$json     = (string) wp_json_encode( $data );

		$this->assertSame( 0, $this->ability_runs, 'the endpoint must not run an ability' );
		$this->assertSame( 1, $data['schema'] );
		$this->assertCount( 1, $data['dashboards'] );
		$this->assertCount( 1, $data['dashboards'][0]['tiles'], 'the table tile is left out' );

		$tile = $data['dashboards'][0]['tiles'][0];
		$this->assertSame( 'k1', $tile['id'] );
		$this->assertSame( 'Revenue', $tile['title'] );
		$this->assertSame( 'kpi', $tile['shape'] );
		$this->assertSame( 1500.0, $tile['value'] );
		$this->assertSame( 1000.0, $tile['previous'] );
		$this->assertSame( 'USD', $tile['unit'] );
		$this->assertSame( 'ok', $tile['state'] );
		$this->assertGreaterThan( 0, $tile['updated_at'] );

		$this->assertStringNotContainsString( 'jane@example.com', $json );
		$this->assertStringNotContainsString( 'Top customers', $json );
		$this->assertStringNotContainsString( $this->secret, $json );
		$this->assertStringNotContainsString( Site_Links::hash_secret( $this->secret ), $json );
		$this->assertStringNotContainsString( 'credential', strtolower( $json ) );
	}

	public function test_handle_returns_the_totals_for_an_authenticated_request_and_401_otherwise(): void {
		$endpoint = new Rollup_Endpoint();
		$request  = new class( $this->secret ) {
			private $secret;
			public function __construct( $secret ) {
				$this->secret = $secret;
			}
			public function get_header( $name ) {
				return 'Bearer ' . $this->secret;
			}
		};

		$this->assertSame( 401, $this->http_status( $endpoint->handle( $request ) ), 'handle() without a passed permission check refuses' );
		$this->assertTrue( $endpoint->permission( $request ) );
		$answer = $endpoint->handle( $request );
		$this->assertSame( 1, $answer['schema'] );
		$this->assertSame( 0, $this->ability_runs );
		$this->assertGreaterThan( 0, ( new Site_Links() )->all()[0]['last_used_at'] );
	}

	public function test_the_endpoint_source_never_calls_an_ability_or_a_credential(): void {
		foreach ( array( 'class-rollup-endpoint.php', 'class-rollup-aggregates.php', 'class-site-links.php' ) as $file ) {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/rollup/' . $file );
			foreach ( array( 'wp_get_ability', '->execute(', 'Tile_Service', '->run(', 'Credential_Manager', 'Encryption::decrypt', 'Tile_Loader->load', '->load(' ) as $needle ) {
				$this->assertStringNotContainsString( $needle, $src, $file . ' must not contain ' . $needle );
			}
		}
	}

	public function test_decorate_sets_headers_on_this_route_only(): void {
		$response = new class( 429, array( 'data' => array( 'retry_after' => 42 ) ) ) {
			public $headers = array();
			private $status;
			private $data;
			public function __construct( $status, $data ) {
				$this->status = $status;
				$this->data   = $data;
			}
			public function header( $key, $value ) {
				$this->headers[ $key ] = $value;
			}
			public function get_status() {
				return $this->status;
			}
			public function get_data() {
				return $this->data;
			}
		};
		$route    = static function ( $path ) {
			return new class( $path ) {
				private $path;
				public function __construct( $path ) {
					$this->path = $path;
				}
				public function get_route() {
					return $this->path;
				}
			};
		};

		$endpoint = new Rollup_Endpoint();
		$endpoint->decorate( $response, null, $route( '/wp/v2/posts' ) );
		$this->assertSame( array(), $response->headers );

		$endpoint->decorate( $response, null, $route( '/specflux-mac/v1/rollup' ) );
		$this->assertSame( 'no-store', $response->headers['Cache-Control'] );
		$this->assertSame( '42', $response->headers['Retry-After'] );
		$this->assertSame( 'noindex', $response->headers['X-Robots-Tag'] );
	}
}
