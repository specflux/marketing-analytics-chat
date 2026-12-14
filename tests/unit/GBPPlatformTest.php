<?php
/**
 * Tests for Google Business Profile's platform registration, Connections panel,
 * location pickers (AJAX) and dashboard tile sources.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\API_Clients\GBP_Client;
use Specflux_Marketing_Analytics\Credentials\Credential_Manager;
use Specflux_Marketing_Analytics\Credentials\OAuth_Handler;
use Specflux_Marketing_Analytics\Credentials\Platform_Registry;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;
use Specflux_Marketing_Analytics\Integrations\GBP_Integration;

/**
 * GBP platform test class.
 */
class GBPPlatformTest extends TestCase {

	/**
	 * Reset state.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options, $mock_transients, $mock_json_responses, $mock_nonce_valid, $mock_user_can;
		$mock_options                  = array();
		$mock_transients               = array();
		$mock_json_responses           = array();
		$mock_nonce_valid              = true;
		$mock_user_can                 = true;
		$_POST                         = array();
		$GLOBALS['mock_http_requests'] = array();
		unset( $GLOBALS['mock_http_handler'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_gbp_hosted_enabled'] );
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] = array( new GBP_Integration(), 'register_platform' );
		Platform_Registry::reset();
		Tile_Source_Registry::reset();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['mock_http_handler'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] );
		$_POST = array();
		Platform_Registry::reset();
		Tile_Source_Registry::reset();
		parent::tearDown();
	}

	/**
	 * Sign in, and optionally choose a location.
	 *
	 * @param bool $with_location Whether to choose one.
	 */
	private function connect( bool $with_location = true ): void {
		( new Credential_Manager() )->save_credentials( 'gbp', array( 'access_token' => 'ya29.t', 'refresh_token' => 'r', 'expires_at' => time() + 3600 ) );
		if ( $with_location ) {
			( new GBP_Client() )->save_selection( 'accounts/999', array( array( 'name' => 'locations/111', 'title' => 'Main Street Dental' ) ) );
		}
	}

	/**
	 * The platform is registered as a Beta Google sign-in that needs the site's own client.
	 */
	public function test_platform_definition(): void {
		$gbp = Platform_Registry::get( 'gbp' );

		$this->assertSame( 'google_oauth', $gbp['auth'] );
		$this->assertStringContainsString( 'Beta', $gbp['label'] );
		$this->assertFalse( $gbp['hosted'] );
		$this->assertTrue( $gbp['incremental'] );
		$this->assertSame( OAuth_Handler::SCOPES_GBP, $gbp['scopes'] );
		$this->assertSame( array( 'specflux_mac_gbp_locations' ), $gbp['cleanup_options'] );
		$this->assertSame( 6 * HOUR_IN_SECONDS, $gbp['cache_ttl'] );
		$this->assertStringContainsString( 'Beta', $gbp['prompt_hint'] );
		$this->assertTrue( is_callable( $gbp['connection_test'] ) );

		// The verified services stay on the hosted client.
		$this->assertTrue( Platform_Registry::get( 'ga4' )['hosted'] );
		$this->assertTrue( Platform_Registry::get( 'gsc' )['hosted'] );
		$this->assertFalse( Platform_Registry::get( 'gsc' )['incremental'] );
	}

	/**
	 * The chat's system prompt names Business Profile, says it is Beta, and flips with the connection.
	 */
	public function test_system_prompt_mentions_business_profile(): void {
		$before = ( new \Specflux_Marketing_Analytics\Chat\System_Prompt() )->build();
		$this->assertStringContainsString( 'Google Business Profile (Beta): NOT connected', $before );
		$this->assertStringContainsString( 'Say it is in Beta', $before );

		$this->connect();
		$after = ( new \Specflux_Marketing_Analytics\Chat\System_Prompt() )->build();
		$this->assertStringContainsString( 'Google Business Profile (Beta): connected', $after );
	}

	/**
	 * The location list needs a nonce and the plugin capability.
	 */
	public function test_ajax_requires_nonce_and_capability(): void {
		global $mock_json_responses, $mock_nonce_valid, $mock_user_can;
		$integration = new GBP_Integration();

		$mock_nonce_valid = false;
		$_POST['nonce']   = 'bad';
		$integration->ajax_list();
		$this->assertFalse( $mock_json_responses[0]['success'] );
		$this->assertStringContainsString( 'Security check failed', $mock_json_responses[0]['data']['message'] );

		$mock_nonce_valid    = true;
		$mock_user_can       = false;
		$mock_json_responses = array();
		$_POST['nonce']      = 'ok';
		$integration->ajax_save();
		$this->assertStringContainsString( 'permission', $mock_json_responses[0]['data']['message'] );
		$this->assertFalse( GBP_Client::has_locations() );
	}

	/**
	 * Listing returns the accounts, the first account's locations and what is already chosen.
	 */
	public function test_ajax_list(): void {
		global $mock_json_responses;
		$this->connect();
		$GLOBALS['mock_http_handler'] = static function ( $url ) {
			$body = false !== strpos( $url, 'mybusinessaccountmanagement' )
				? array( 'accounts' => array( array( 'name' => 'accounts/999', 'accountName' => 'Dental Group' ) ) )
				: array( 'locations' => array( array( 'name' => 'locations/111', 'title' => 'Main Street Dental' ), array( 'name' => 'locations/222', 'title' => 'Second Street Dental' ) ) );
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( $body ),
			);
		};
		$_POST['nonce'] = 'ok';

		( new GBP_Integration() )->ajax_list();

		$this->assertTrue( $mock_json_responses[0]['success'] );
		$data = $mock_json_responses[0]['data'];
		$this->assertSame( 'accounts/999', $data['account'] );
		$this->assertCount( 2, $data['locations'] );
		$this->assertSame( array( 'locations/111' ), $data['selected'] );
	}

	/**
	 * Saving keeps only locations Google listed for that account, with Google's titles, not the browser's.
	 */
	public function test_ajax_save_trusts_google_not_the_browser(): void {
		global $mock_json_responses;
		$this->connect( false );
		$GLOBALS['mock_http_handler'] = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( array( 'locations' => array( array( 'name' => 'locations/111', 'title' => 'Main Street Dental' ) ) ) ),
			);
		};
		$_POST = array(
			'nonce'     => 'ok',
			'account'   => 'accounts/999',
			'locations' => array( 'locations/111', 'locations/666' ),
		);

		( new GBP_Integration() )->ajax_save();

		$this->assertTrue( $mock_json_responses[0]['success'] );
		$this->assertSame( 1, $mock_json_responses[0]['data']['count'] );
		$this->assertSame( array( array( 'name' => 'locations/111', 'title' => 'Main Street Dental' ) ), GBP_Client::get_selection()['locations'] );
	}

	/**
	 * Saving nothing Google listed is an error and saves nothing.
	 */
	public function test_ajax_save_rejects_unlisted_locations(): void {
		global $mock_json_responses;
		$this->connect( false );
		$GLOBALS['mock_http_handler'] = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( array( 'locations' => array( array( 'name' => 'locations/111', 'title' => 'Main' ) ) ) ),
			);
		};
		$_POST = array(
			'nonce'     => 'ok',
			'account'   => 'accounts/999',
			'locations' => array( 'locations/666' ),
		);

		( new GBP_Integration() )->ajax_save();

		$this->assertFalse( $mock_json_responses[0]['success'] );
		$this->assertFalse( GBP_Client::has_locations() );
	}

	/**
	 * Tile sources exist for the group and are available only with a sign-in and a chosen location.
	 */
	public function test_tile_sources_availability(): void {
		$ids = array();
		foreach ( Tile_Source_Registry::all() as $id => $source ) {
			if ( 'gbp' === $source['group'] ) {
				$ids[ $id ] = $source;
			}
		}

		$this->assertSame(
			array( 'gbp_impressions', 'gbp_website_clicks', 'gbp_call_clicks', 'gbp_direction_requests', 'gbp_views_by_surface', 'gbp_search_keywords', 'gbp_review_count', 'gbp_average_rating' ),
			array_keys( $ids )
		);
		$this->assertSame( 'Google Business Profile (Beta)', Tile_Source_Registry::group_label( 'gbp' ) );
		$this->assertFalse( Tile_Source_Registry::is_available( $ids['gbp_impressions'] ) );

		$this->connect( false );
		$this->assertFalse( Tile_Source_Registry::is_available( $ids['gbp_impressions'] ), 'Signed in but no location chosen.' );

		$this->connect();
		$this->assertTrue( Tile_Source_Registry::is_available( $ids['gbp_impressions'] ) );
	}

	/**
	 * Figures, the previous period, trend points and "no data" come out right.
	 */
	public function test_tile_normalizers(): void {
		$data = array(
			'totals'    => array( 'impressions' => 300, 'website_clicks' => 12, 'call_clicks' => 3, 'direction_requests' => 4 ),
			'breakdown' => array( 'search_mobile' => 100, 'search_desktop' => 50, 'maps_mobile' => 120, 'maps_desktop' => 30 ),
			'rows'      => array(
				array( 'date' => '2026-05-01', 'impressions' => 100, 'website_clicks' => 5 ),
				array( 'date' => '2026-05-02', 'impressions' => 200, 'website_clicks' => 7 ),
			),
		);
		$norm = static function ( string $id, string $shape, $d, $previous = null ) {
			$source = Tile_Source_Registry::get( $id );
			return call_user_func( $source['normalize'], $d, $shape, $previous );
		};

		$kpi = $norm( 'gbp_website_clicks', 'kpi', $data, array_merge( $data, array( 'totals' => array( 'website_clicks' => 6 ) ) ) );
		$this->assertSame( 12, $kpi['value'] );
		$this->assertSame( 6, $kpi['previous'] );

		$trend = $norm( 'gbp_impressions', 'trend', $data );
		$this->assertCount( 2, $trend['series'] );
		$this->assertSame( 200, $trend['series'][1]['value'] );

		$bar = $norm( 'gbp_views_by_surface', 'bar', $data );
		$this->assertSame( array( 'Search on mobile', 'Search on desktop', 'Maps on mobile', 'Maps on desktop' ), $bar['labels'] );
		$this->assertSame( array( 100, 50, 120, 30 ), $bar['values'] );

		$empty = array( 'no_data' => true, 'message' => 'Google returned no Business Profile activity.', 'totals' => array( 'website_clicks' => 0 ), 'rows' => array() );
		foreach ( array( 'kpi', 'trend' ) as $shape ) {
			$state = $norm( 'gbp_website_clicks', $shape, $empty );
			$this->assertSame( 'no_data', $state['state'], 'A quiet profile is "no data", not a zero.' );
		}
		$this->assertSame( 'Google returned no Business Profile activity.', $norm( 'gbp_website_clicks', 'kpi', $empty )['message'] );
	}

	/**
	 * Keywords: a table keeps hidden-count rows, a bar leaves them out.
	 */
	public function test_keyword_tile_shapes(): void {
		$data = array(
			'rows' => array(
				array( 'keyword' => 'dentist near me', 'impressions' => 120, 'fewer_than' => null ),
				array( 'keyword' => 'braces', 'impressions' => null, 'fewer_than' => 15 ),
			),
		);
		$source = Tile_Source_Registry::get( 'gbp_search_keywords' );

		$table = call_user_func( $source['normalize'], $data, 'table', null );
		$bar   = call_user_func( $source['normalize'], $data, 'bar', null );

		$this->assertCount( 2, $table['rows'] );
		$this->assertNull( $table['rows'][1]['impressions'] );
		$this->assertSame( array( 'dentist near me' ), $bar['labels'] );
	}

	/**
	 * Reviews: count and rating kpis.
	 */
	public function test_review_tiles(): void {
		$data = array( 'total_reviews' => 52, 'average_rating' => 4.8, 'locations' => array() );

		$count  = call_user_func( Tile_Source_Registry::get( 'gbp_review_count' )['normalize'], $data, 'kpi', null );
		$rating = call_user_func( Tile_Source_Registry::get( 'gbp_average_rating' )['normalize'], $data, 'kpi', null );

		$this->assertSame( 52, $count['value'] );
		$this->assertSame( 4.8, $rating['value'] );
		$this->assertSame( 'no_data', call_user_func( Tile_Source_Registry::get( 'gbp_review_count' )['normalize'], array( 'no_data' => true, 'total_reviews' => 0 ), 'kpi', null )['state'] );
	}

	/**
	 * Hosted mode: the panel explains the own-client requirement and offers no sign-in button.
	 */
	public function test_panel_in_hosted_mode(): void {
		$html = $this->render_panel();

		$this->assertStringContainsString( 'data-smac-gbp-needs-own-client', $html );
		$this->assertStringContainsString( 'needs your own Google Cloud OAuth client for now', $html );
		$this->assertStringContainsString( 'Beta', $html );
		$this->assertStringContainsString( 'https://support.google.com/business/contact/api_default', $html );
		$this->assertStringContainsString( 'My Business Account Management API', $html );
		$this->assertStringNotContainsString( 'smac-google-connect', $html );
	}

	/**
	 * Own client: the panel has the Connect button and the access steps.
	 */
	public function test_panel_with_own_client(): void {
		( new OAuth_Handler() )->set_oauth_credentials( 'abc.apps.googleusercontent.com', 'GOCSPX-secret' );

		$html = $this->render_panel();

		$this->assertStringNotContainsString( 'data-smac-gbp-needs-own-client', $html );
		$this->assertStringContainsString( 'data-service="gbp"', $html );
		$this->assertStringContainsString( 'Application for Basic API Access', $html );
	}

	/**
	 * Connected: the panel shows the location picker and the disconnect form.
	 */
	public function test_panel_when_connected(): void {
		( new OAuth_Handler() )->set_oauth_credentials( 'abc.apps.googleusercontent.com', 'GOCSPX-secret' );
		$this->connect();

		$html = $this->render_panel();

		$this->assertStringContainsString( 'id="save-gbp"', $html );
		$this->assertStringContainsString( 'Main Street Dental', $html );
		$this->assertStringContainsString( 'name="service" value="gbp"', $html );
		$this->assertStringContainsString( 'reviewer names and text are never read', $html );
	}

	/**
	 * Render the Connections panel the way connections.php does.
	 *
	 * @return string
	 */
	private function render_panel(): string {
		if ( ! function_exists( 'wp_nonce_field' ) ) {
			// The panel prints a nonce field in its disconnect form.
			eval( 'function wp_nonce_field( $action = -1, $name = "_wpnonce" ) { echo "<input type=\"hidden\" name=\"" . $name . "\" value=\"nonce\" />"; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		}

		$oauth_handler      = new OAuth_Handler();
		$credential_manager = new Credential_Manager();

		ob_start();
		try {
			include dirname( __DIR__, 2 ) . '/admin/views/connections/gbp.php';
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}
}
