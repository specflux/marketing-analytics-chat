<?php
/**
 * Proves the Business Profile scope reaches only the site's own Google client.
 *
 * The Specflux-hosted Google client's consent screen (Google Analytics and Search
 * Console) is verified by Google. Adding business.manage to it would need a new
 * verification, so Google Business Profile never goes through the hosted flow.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Credentials\OAuth_Handler;
use Specflux_Marketing_Analytics\Credentials\Platform_Registry;
use Specflux_Marketing_Analytics\Integrations\GBP_Integration;

/**
 * Scope handling tests.
 */
class GBPOAuthScopeTest extends TestCase {

	const BUSINESS_SCOPE = 'https://www.googleapis.com/auth/business.manage';

	/**
	 * Reset state and register the platform.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options;
		$mock_options                  = array();
		$GLOBALS['mock_http_requests'] = array();
		$GLOBALS['mock_http_handler']  = null;
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_gbp_hosted_enabled'] );
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] = array( new GBP_Integration(), 'register_platform' );
		Platform_Registry::reset();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_gbp_hosted_enabled'] );
		$GLOBALS['mock_http_handler'] = null;
		Platform_Registry::reset();
		parent::tearDown();
	}

	/**
	 * Hosted proxy that records what it is sent and answers like the live service.
	 *
	 * @param array $sent Receives each decoded request body, by path.
	 */
	private function hosted_proxy( array &$sent ): void {
		$GLOBALS['mock_http_handler'] = static function ( $url, $args ) use ( &$sent ) {
			$sent[ substr( $url, strlen( OAuth_Handler::DEFAULT_PROXY_URL ) ) ][] = json_decode( $args['body'], true );
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( array( 'success' => true, 'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth?state=x' ) ),
			);
		};
	}

	/**
	 * The two verified services keep exactly their scopes.
	 */
	public function test_verified_scopes_are_unchanged(): void {
		$this->assertSame( array( 'https://www.googleapis.com/auth/analytics.readonly' ), OAuth_Handler::SCOPES_GA4 );
		$this->assertSame( array( 'https://www.googleapis.com/auth/webmasters.readonly' ), OAuth_Handler::SCOPES_GSC );
		$this->assertSame( OAuth_Handler::SCOPES_GA4, Platform_Registry::get( 'ga4' )['scopes'] );
		$this->assertSame( OAuth_Handler::SCOPES_GSC, Platform_Registry::get( 'gsc' )['scopes'] );
		$this->assertSame( array( self::BUSINESS_SCOPE ), Platform_Registry::get( 'gbp' )['scopes'] );
	}

	/**
	 * Hosted mode, GA4 and Search Console: the request to the hosted service is what it always was.
	 */
	public function test_hosted_requests_for_verified_services_are_unchanged(): void {
		$sent = array();
		$this->hosted_proxy( $sent );
		$handler = new OAuth_Handler();

		$this->assertTrue( $handler->uses_hosted_auth() );
		foreach ( array( 'ga4', 'gsc' ) as $service ) {
			$this->assertSame( 'https://accounts.google.com/o/oauth2/v2/auth?state=x', $handler->get_auth_url( $service ) );
		}

		$bodies = $sent['/oauth/google/start'];
		$this->assertCount( 2, $bodies );
		foreach ( $bodies as $body ) {
			$this->assertSame( array( 'nonce', 'return_url', 'service' ), $this->sorted_keys( $body ), 'Nothing about scopes is added to the hosted request.' );
			$this->assertStringNotContainsString( 'business', wp_json_encode( $body ) );
		}
		$this->assertSame( array( 'ga4', 'gsc' ), array_column( $bodies, 'service' ) );
	}

	/**
	 * Hosted mode, Business Profile: no request leaves the site, and the card is told why.
	 */
	public function test_hosted_mode_never_requests_business_profile(): void {
		$sent = array();
		$this->hosted_proxy( $sent );
		$handler = new OAuth_Handler();

		$this->assertNull( $handler->get_auth_url( 'gbp' ) );
		$this->assertSame( array(), $GLOBALS['mock_http_requests'], 'The hosted service is never contacted.' );
		$this->assertStringContainsString( 'own Google Cloud OAuth client', $handler->get_last_error() );
		$this->assertStringContainsString( 'Settings > Google API', $handler->get_last_error() );
		$this->assertFalse( get_option( OAuth_Handler::OPTION_HOSTED_NONCE ), 'No pending hosted sign-in is stored.' );
	}

	/**
	 * A hosted callback naming Business Profile is refused before the exchange.
	 */
	public function test_hosted_callback_refuses_business_profile(): void {
		update_option( OAuth_Handler::OPTION_HOSTED_NONCE, array( 'nonce' => 'n0000000000000001', 'service' => 'gbp', 'created' => time() ), false );

		$result = ( new OAuth_Handler() )->handle_hosted_callback( str_repeat( 'a', 48 ), 'n0000000000000001', 'gbp' );

		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'own Google Cloud OAuth client', $result['message'] );
		$this->assertSame( array(), $GLOBALS['mock_http_requests'] );
	}

	/**
	 * Own client: Business Profile asks for business.manage, added to what is already granted.
	 */
	public function test_own_client_url_includes_the_business_scope_incrementally(): void {
		$handler = new OAuth_Handler();
		$handler->set_oauth_credentials( 'abc.apps.googleusercontent.com', 'GOCSPX-secret' );
		$this->assertFalse( $handler->uses_hosted_auth() );

		$url = $handler->get_auth_url( 'gbp' );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$this->assertSame( 'accounts.google.com', wp_parse_url( $url, PHP_URL_HOST ) );
		$this->assertSame( self::BUSINESS_SCOPE, $query['scope'] );
		$this->assertSame( 'true', $query['include_granted_scopes'] );
		$this->assertSame( 'offline', $query['access_type'] );
		$this->assertSame( 'abc.apps.googleusercontent.com', $query['client_id'] );
		$this->assertStringEndsWith( '|gbp', $query['state'] );
		$this->assertSame( array(), $GLOBALS['mock_http_requests'] );
	}

	/**
	 * Own client: the Google Analytics and Search Console URLs are unchanged (no business scope, no incremental flag).
	 */
	public function test_own_client_urls_for_verified_services_do_not_carry_the_business_scope(): void {
		$handler = new OAuth_Handler();
		$handler->set_oauth_credentials( 'abc.apps.googleusercontent.com', 'GOCSPX-secret' );

		foreach ( array(
			'ga4' => 'https://www.googleapis.com/auth/analytics.readonly',
			'gsc' => 'https://www.googleapis.com/auth/webmasters.readonly',
		) as $service => $scope ) {
			$url = $handler->get_auth_url( $service );
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

			$this->assertSame( $scope, $query['scope'] );
			$this->assertStringNotContainsString( 'business', $url );
			$this->assertArrayNotHasKey( 'include_granted_scopes', $query );
		}
	}

	/**
	 * The hosted switch exists for later: when on, Business Profile goes through the hosted flow like the others.
	 */
	public function test_hosted_switch_turns_the_hosted_path_on(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_gbp_hosted_enabled'] = static function () {
			return true;
		};
		Platform_Registry::reset();
		$sent = array();
		$this->hosted_proxy( $sent );

		$url = ( new OAuth_Handler() )->get_auth_url( 'gbp' );

		$this->assertSame( 'https://accounts.google.com/o/oauth2/v2/auth?state=x', $url );
		$this->assertSame( 'gbp', $sent['/oauth/google/start'][0]['service'] );
	}

	/**
	 * Removing the site's own client also disconnects Business Profile, which cannot refresh without it.
	 */
	public function test_removing_own_client_disconnects_business_profile(): void {
		$handler = new OAuth_Handler();
		$handler->set_oauth_credentials( 'abc.apps.googleusercontent.com', 'GOCSPX-secret' );
		( new \Specflux_Marketing_Analytics\Credentials\Credential_Manager() )->save_credentials( 'gbp', array( 'access_token' => 'a', 'refresh_token' => 'r' ) );

		$this->assertContains( 'gbp', $handler->clear_oauth_credentials() );
		$this->assertFalse( ( new \Specflux_Marketing_Analytics\Credentials\Credential_Manager() )->has_credentials( 'gbp' ) );
	}

	/**
	 * Sorted keys of an array.
	 *
	 * @param array $values Array.
	 * @return string[]
	 */
	private function sorted_keys( array $values ): array {
		$keys = array_keys( $values );
		sort( $keys );
		return $keys;
	}
}
