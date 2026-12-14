<?php
/**
 * Tests for agency links: a secret shown once, kept only as a hash, compared in constant time.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Rollup\Site_Links;
use Specflux_Marketing_Analytics\Tests\Rollup_Fixtures;

require_once dirname( __DIR__ ) . '/rollup-fixtures.php';

/**
 * Site_Links tests.
 */
class SiteLinksTest extends TestCase {

	use Rollup_Fixtures;

	protected function setUp(): void {
		$this->fixtures_up();
	}

	protected function tearDown(): void {
		$this->fixtures_down();
	}

	private function dashboard(): int {
		return $this->make_dashboard( array( array( 'id' => 'k1', 'shape' => 'kpi', 'title' => 'Revenue' ) ) );
	}

	public function test_create_returns_a_32_byte_secret_once_and_stores_only_its_hash(): void {
		$links = new Site_Links();
		$made  = $links->create( 'North Agency', array( $this->dashboard() ) );

		$this->assertIsArray( $made );
		$this->assertTrue( Site_Links::is_secret_format( $made['secret'] ) );
		$this->assertSame( 5 + 64, strlen( $made['secret'] ), '32 random bytes as hex plus the smac_ prefix' );

		// Planted-secret check: the secret is in the return value and nowhere in storage.
		$stored = serialize( $GLOBALS['mock_options'] ) . serialize( $GLOBALS['mock_transients'] ?? array() );
		$this->assertStringNotContainsString( $made['secret'], $stored );
		$this->assertStringNotContainsString( substr( $made['secret'], 5 ), $stored );
		$this->assertStringContainsString( Site_Links::hash_secret( $made['secret'] ), $stored );

		// Neither listing nor lookup ever hands the secret back.
		$this->assertStringNotContainsString( $made['secret'], serialize( $links->all() ) );
		$this->assertArrayNotHasKey( 'secret', $links->all()[0] );
	}

	public function test_secrets_are_random(): void {
		$links = new Site_Links();
		$a     = $links->create( 'A', array( $this->dashboard() ) );
		$b     = $links->create( 'B', array( $this->dashboard() ) );

		$this->assertNotSame( $a['secret'], $b['secret'] );
	}

	public function test_stored_in_a_non_autoloaded_option(): void {
		$links = new Site_Links();
		$links->create( 'A', array( $this->dashboard() ) );

		$this->assertIsArray( get_option( Site_Links::OPTION ) );
	}

	public function test_find_by_secret_matches_only_the_right_one(): void {
		$links = new Site_Links();
		$one   = $links->create( 'One', array( $this->dashboard() ) );
		$two   = $links->create( 'Two', array( $this->dashboard() ) );

		$this->assertSame( 'One', $links->find_by_secret( $one['secret'] )['label'] );
		$this->assertSame( 'Two', $links->find_by_secret( $two['secret'] )['label'] );
		$this->assertNull( $links->find_by_secret( Site_Links::SECRET_PREFIX . str_repeat( 'a', 64 ) ) );
		$this->assertNull( $links->find_by_secret( 'nope' ) );
		$this->assertNull( $links->find_by_secret( '' ) );
		$this->assertNull( $links->find_by_secret( $one['secret'] . 'x' ) );
	}

	public function test_comparison_uses_hash_equals_and_never_returns_early(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/rollup/class-site-links.php' );
		$this->assertStringContainsString( 'hash_equals( $link[\'hash\'], $hash )', $src );
		$this->assertDoesNotMatchRegularExpression( '/\$link\[\'hash\'\]\s*===/', $src );
		$this->assertDoesNotMatchRegularExpression( '/===\s*\$link\[\'hash\'\]/', $src );
		// The loop in find_by_secret() must not stop at the first match.
		$body = substr( $src, (int) strpos( $src, 'function find_by_secret' ), 900 );
		$this->assertStringNotContainsString( 'return $link', $body );
		$this->assertStringNotContainsString( 'break', $body );
	}

	public function test_revoke_keeps_the_hash_so_the_old_secret_is_recognised_as_revoked(): void {
		$links = new Site_Links();
		$made  = $links->create( 'A', array( $this->dashboard() ) );

		$this->assertTrue( $links->revoke( $made['link']['id'] ) );
		$found = $links->find_by_secret( $made['secret'] );

		$this->assertNotNull( $found );
		$this->assertGreaterThan( 0, $found['revoked_at'] );
		$this->assertSame( array(), $links->active() );
		$this->assertFalse( $links->revoke( $made['link']['id'] ), 'revoking twice reports nothing to revoke' );
	}

	public function test_remove_forgets_the_link_altogether(): void {
		$links = new Site_Links();
		$made  = $links->create( 'A', array( $this->dashboard() ) );

		$this->assertTrue( $links->remove( $made['link']['id'] ) );
		$this->assertNull( $links->find_by_secret( $made['secret'] ) );
		$this->assertFalse( $links->remove( 'lmissing' ) );
	}

	public function test_a_link_needs_a_real_dashboard(): void {
		$links = new Site_Links();

		$this->assertInstanceOf( \WP_Error::class, $links->create( 'A', array() ) );
		$this->assertInstanceOf( \WP_Error::class, $links->create( 'A', array( 987654 ) ) );
		$this->assertSame( array(), $links->all() );
	}

	public function test_at_most_five_links(): void {
		$links = new Site_Links();
		$id    = $this->dashboard();

		for ( $i = 0; $i < Site_Links::MAX_LINKS; $i++ ) {
			$this->assertIsArray( $links->create( 'L' . $i, array( $id ) ) );
		}

		$this->assertInstanceOf( \WP_Error::class, $links->create( 'One too many', array( $id ) ) );
	}

	public function test_label_is_cleaned_and_defaults(): void {
		$links = new Site_Links();
		$made  = $links->create( '<b>Acme</b> ' . str_repeat( 'x', 100 ), array( $this->dashboard() ) );

		$this->assertStringNotContainsString( '<', $made['link']['label'] );
		$this->assertLessThanOrEqual( Site_Links::MAX_LABEL, strlen( $made['link']['label'] ) );
		$this->assertSame( 'Agency', $links->create( '', array( $this->dashboard() ) )['link']['label'] );
	}

	public function test_set_dashboards_changes_what_an_active_link_shares(): void {
		$links = new Site_Links();
		$first = $this->dashboard();
		$other = $this->make_dashboard( array( array( 'id' => 'k2', 'shape' => 'kpi' ) ), 'Other' );
		$made  = $links->create( 'A', array( $first ) );

		$this->assertTrue( $links->set_dashboards( $made['link']['id'], array( $other ) ) );
		$this->assertSame( array( $other ), $links->all()[0]['dashboards'] );
		$this->assertInstanceOf( \WP_Error::class, $links->set_dashboards( $made['link']['id'], array() ) );
		$this->assertInstanceOf( \WP_Error::class, $links->set_dashboards( 'lmissing', array( $other ) ) );
	}

	public function test_shared_dashboard_ids_skip_revoked_links(): void {
		$links = new Site_Links();
		$one   = $this->dashboard();
		$two   = $this->make_dashboard( array( array( 'id' => 'k2', 'shape' => 'kpi' ) ), 'Two' );
		$a     = $links->create( 'A', array( $one ) );
		$links->create( 'B', array( $two ) );
		$links->revoke( $a['link']['id'] );

		$this->assertSame( array( $two ), $links->shared_dashboard_ids() );
	}

	public function test_touch_used_is_throttled(): void {
		$links = new Site_Links();
		$made  = $links->create( 'A', array( $this->dashboard() ) );

		$links->touch_used( $made['link']['id'] );
		$first = $links->all()[0]['last_used_at'];
		$this->assertGreaterThan( 0, $first );

		$stored                                              = $GLOBALS['mock_options'][ Site_Links::OPTION ];
		$stored[0]['last_used_at']                           = $first - 10;
		$GLOBALS['mock_options'][ Site_Links::OPTION ] = $stored;
		$links->touch_used( $made['link']['id'] );
		$this->assertSame( $first - 10, $links->all()[0]['last_used_at'], 'a use within five minutes is not written again' );
	}
}
