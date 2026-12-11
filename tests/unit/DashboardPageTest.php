<?php
/**
 * Tests for which dashboard the Dashboard page opens. There is no built-in
 * dashboard any more: a site has saved dashboards or the empty state.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_First_Visit;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Page;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;

/**
 * Dashboard_Page test class.
 */
class DashboardPageTest extends TestCase {

	/**
	 * Store.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Reset globals.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options, $mock_post_meta, $mock_transients;
		$mock_options    = array();
		$mock_post_meta  = array();
		$mock_transients = array();

		$GLOBALS['specflux_mac_test_posts']     = array();
		$GLOBALS['specflux_mac_test_user_meta'] = array();
		$GLOBALS['specflux_mac_test_user_id']   = 7;

		$this->store = new Dashboard_Store();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		$GLOBALS['specflux_mac_test_posts']     = array();
		$GLOBALS['specflux_mac_test_user_meta'] = array();
		parent::tearDown();
	}

	/**
	 * Context for a request.
	 *
	 * @param mixed $requested Dashboard id from the URL.
	 * @return array
	 */
	private function context( $requested = null ): array {
		return ( new Dashboard_Page( $this->store ) )->context( $requested, 7 );
	}

	/**
	 * No dashboards: the empty state, not a built-in dashboard.
	 */
	public function test_no_dashboards_is_the_empty_state(): void {
		$ctx = $this->context();

		$this->assertTrue( $ctx['empty'] );
		$this->assertSame( 0, $ctx['active'] );
		$this->assertSame( array(), $ctx['tiles'] );
		$this->assertArrayNotHasKey( 'classic', $ctx, 'The Classic overview no longer exists.' );

		$old_link = $this->context( 'classic' );
		$this->assertTrue( $old_link['empty'], 'An old bookmark to the Classic overview lands on the empty state, not an error.' );
	}

	/**
	 * Which dashboard opens: the one in the URL, else the one this person opened last, else the site default, else the first.
	 */
	public function test_which_dashboard_opens(): void {
		$alpha    = $this->store->create( 'Alpha' );
		$overview = $this->store->create( 'Overview' );
		$zulu     = $this->store->create( 'Zulu' );

		$this->assertSame( $alpha, $this->context()['active'], 'With no hint the first in the switcher opens.' );

		update_option( Dashboard_First_Visit::DEFAULT_OPTION, $overview );
		$this->assertSame( $overview, $this->context()['active'], 'The site default (Overview) beats alphabetical order.' );

		$this->assertSame( $zulu, $this->context( $zulu )['active'], 'The URL wins and is remembered.' );
		$this->assertSame( $zulu, $this->context()['active'], 'The next visit reopens what this person used last.' );
		$this->assertSame( $zulu, get_user_meta( 7, Dashboard_Page::USER_META ) );

		$this->assertSame( $zulu, $this->context( 99999 )['active'], 'An id that is not a dashboard is ignored.' );
		$this->assertFalse( $this->context()['empty'] );
	}

	/**
	 * A remembered dashboard that was deleted, or a leftover "classic" from before, falls back cleanly.
	 */
	public function test_a_deleted_or_legacy_choice_falls_back(): void {
		$one = $this->store->create( 'One' );
		$two = $this->store->create( 'Two' );

		update_user_meta( 7, Dashboard_Page::USER_META, 'classic' );
		$this->assertSame( $one, $this->context()['active'], 'The old "classic" value is ignored.' );

		update_user_meta( 7, Dashboard_Page::USER_META, $two );
		$this->store->delete( $two );
		$this->assertSame( $one, $this->context()['active'], 'The deleted dashboard is replaced by the next saved one.' );

		$this->store->delete( $one );
		$this->assertTrue( $this->context()['empty'], 'With none left, the empty state.' );
	}

	/**
	 * The tiles and layout of the open dashboard come back, and opening it is recorded for the warm-up job.
	 */
	public function test_the_open_dashboard_is_loaded_and_marked_viewed(): void {
		global $mock_post_meta;
		$id  = $this->store->create( 'Open me' );
		$ctx = $this->context( $id );

		$this->assertSame( 'Open me', $ctx['title'] );
		$this->assertSame( array(), $ctx['layout']['tiles'] );
		$this->assertArrayHasKey( Dashboard_Store::META_VIEWED, $mock_post_meta[ $id ] );
	}
}
