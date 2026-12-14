<?php
/**
 * Tests for the "Share totals with an agency" tab and the warm-up for shared dashboards.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use Specflux_Marketing_Analytics\Rollup\Rollup_Warm;
use Specflux_Marketing_Analytics\Rollup\Site_Link_Settings;
use Specflux_Marketing_Analytics\Rollup\Site_Links;
use Specflux_Marketing_Analytics\Tests\Rollup_Fixtures;

require_once dirname( __DIR__ ) . '/rollup-fixtures.php';

/**
 * Site_Link_Settings and Rollup_Warm tests.
 */
class SiteLinkSettingsTest extends TestCase {

	use Rollup_Fixtures;

	protected function setUp(): void {
		$this->fixtures_up();
		$GLOBALS['mock_user_can'] = true;
		$_POST                    = array();
	}

	protected function tearDown(): void {
		$this->fixtures_down();
		unset( $GLOBALS['mock_admin_ids'] );
		$GLOBALS['mock_user_can'] = true;
		$GLOBALS['mock_nonce_valid'] = true;
	}

	private function dashboard(): int {
		return $this->make_dashboard( array( array( 'id' => 'k1', 'shape' => 'kpi', 'title' => 'Revenue' ) ) );
	}

	private function render(): string {
		ob_start();
		try {
			( new Site_Link_Settings() )->render();
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}

		return (string) ob_get_clean();
	}

	public function test_creating_a_link_prints_the_secret_in_that_response_only(): void {
		$_POST = array(
			'specflux_mac_site_link_action' => 'create',
			'link_label'                    => 'North Agency',
			'dashboards'                    => array( (string) $this->dashboard() ),
		);

		$html = $this->render();
		preg_match( '/smac_[0-9a-f]{64}/', $html, $m );

		$this->assertNotEmpty( $m, 'the secret is shown' );
		$this->assertSame( 1, substr_count( $html, $m[0] ), 'once' );
		$this->assertStringContainsString( 'Copy this secret now', $html );
		// The real check found the secret masked as dots (.smac-secret hides text); it is shown once, so it must be readable.
		$this->assertMatchesRegularExpression( '/class="[^"]*smac-secret is-revealed[^"]*"[^>]*>smac_/', $html );

		// Planted-secret check: nothing the plugin stored holds it.
		$this->assertStringNotContainsString( $m[0], serialize( $GLOBALS['mock_options'] ) . serialize( $GLOBALS['mock_transients'] ?? array() ) . serialize( $GLOBALS['mock_post_meta'] ?? array() ) );

		// Opening the tab again shows the link, never the secret.
		$_POST = array();
		$again = $this->render();
		$this->assertStringNotContainsString( $m[0], $again );
		$this->assertStringContainsString( 'North Agency', $again );
		$this->assertStringContainsString( 'Active', $again );
	}

	public function test_a_wrong_nonce_changes_nothing(): void {
		$GLOBALS['mock_nonce_valid'] = false;
		$_POST                       = array(
			'specflux_mac_site_link_action' => 'create',
			'dashboards'                    => array( (string) $this->dashboard() ),
		);

		try {
			$this->render();
			$this->fail( 'check_admin_referer() must stop the request' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'nonce_failed', $e->getMessage() );
		}

		$this->assertSame( array(), ( new Site_Links() )->all() );
	}

	public function test_without_the_capability_nothing_is_made(): void {
		$GLOBALS['mock_user_can'] = false;
		$_POST                    = array(
			'specflux_mac_site_link_action' => 'create',
			'dashboards'                    => array( (string) $this->dashboard() ),
		);

		$html = $this->render();

		$this->assertDoesNotMatchRegularExpression( '/smac_[0-9a-f]{64}/', $html );
		$this->assertSame( array(), ( new Site_Links() )->all() );
	}

	public function test_creating_without_a_dashboard_shows_an_error_and_no_secret(): void {
		$_POST = array(
			'specflux_mac_site_link_action' => 'create',
			'link_label'                    => 'A',
		);

		$html = $this->render();

		$this->assertStringContainsString( 'Choose at least one dashboard', $html );
		$this->assertDoesNotMatchRegularExpression( '/smac_[0-9a-f]{64}/', $html );
	}

	public function test_revoke_and_remove(): void {
		$made = ( new Site_Links() )->create( 'A', array( $this->dashboard() ) );

		$_POST = array(
			'specflux_mac_site_link_action' => 'revoke',
			'link_id'                       => $made['link']['id'],
		);
		$html = $this->render();
		$this->assertStringContainsString( 'Link revoked', $html );
		$this->assertStringContainsString( 'Revoked', $html );
		$this->assertSame( array(), ( new Site_Links() )->active() );

		$_POST = array(
			'specflux_mac_site_link_action' => 'remove',
			'link_id'                       => $made['link']['id'],
		);
		$this->render();
		$this->assertSame( array(), ( new Site_Links() )->all() );
	}

	public function test_the_tab_warns_when_the_site_is_not_on_https_unless_it_is_a_development_site(): void {
		$GLOBALS['mock_is_ssl']   = false;
		$GLOBALS['mock_env_type'] = 'production';
		$this->assertStringContainsString( 'not on HTTPS', $this->render() );

		$GLOBALS['mock_env_type'] = 'local';
		$this->assertStringNotContainsString( 'not on HTTPS', $this->render() );
	}

	public function test_warm_prepare_marks_shared_dashboards_as_opened_by_an_administrator(): void {
		$shared   = $this->dashboard();
		$unshared = $this->make_dashboard( array( array( 'id' => 'k2', 'shape' => 'kpi' ) ), 'Private' );
		( new Site_Links() )->create( 'A', array( $shared ) );
		$GLOBALS['mock_admin_ids'] = array( 7 );

		$marked = ( new Rollup_Warm() )->prepare();

		$this->assertSame( 1, $marked );
		$this->assertGreaterThan( 0, (int) get_post_meta( $shared, Dashboard_Store::META_VIEWED, true ) );
		$this->assertSame( 7, (int) get_post_meta( $shared, Dashboard_Store::META_VIEWED_BY, true ) );
		$this->assertSame( 0, (int) get_post_meta( $unshared, Dashboard_Store::META_VIEWED, true ) );
	}

	public function test_warm_prepare_ignores_revoked_links_and_marks_nothing_without_a_runner(): void {
		$shared = $this->dashboard();
		$made   = ( new Site_Links() )->create( 'A', array( $shared ) );

		$this->assertSame( 0, ( new Rollup_Warm() )->prepare(), 'no administrator can run tiles' );

		$GLOBALS['mock_admin_ids'] = array( 7 );
		( new Site_Links() )->revoke( $made['link']['id'] );
		$this->assertSame( 0, ( new Rollup_Warm() )->prepare() );
	}
}
