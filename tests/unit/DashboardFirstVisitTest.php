<?php
/**
 * Tests for the first visit: the starter dashboards are made once per site, by
 * exactly one of two simultaneous requests, and never again after they are deleted.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_First_Visit;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Page;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Templates;
use Specflux_Marketing_Analytics\Dashboard\Tile_Normalizers;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;

/**
 * Dashboard_First_Visit test class.
 */
class DashboardFirstVisitTest extends TestCase {

	/**
	 * Store.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Which test sources are available (id => bool).
	 *
	 * @var array
	 */
	private $on = array();

	/**
	 * Reset globals and register a tiny set of templates over fake sources.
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
		$GLOBALS['specflux_mac_test_abilities'] = array(
			'test/get-count' => array(
				'callback'     => static function () {
					return array();
				},
				'meta'         => array( 'annotations' => array( 'readonly' => true ) ),
				'input_schema' => null,
			),
		);

		$this->on = array(
			'shop_count' => false,
			'form_count' => false,
		);

		$on = &$this->on;
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] = static function ( $core ) use ( &$on ) {
			foreach ( array( 'shop_count', 'form_count', 'base_count' ) as $id ) {
				$core[] = array(
					'id'        => $id,
					'label'     => $id,
					'group'     => 'test_group',
					'ability'   => 'test/get-count',
					'shapes'    => array( 'kpi' ),
					'normalize' => Tile_Normalizers::make( array( 'kpi' => static function ( $data ) {
						return array( 'value' => $data['count'] ?? null );
					} ) ),
					'available' => static function () use ( &$on, $id ) {
						return ! isset( $on[ $id ] ) || $on[ $id ];
					},
				);
			}
			return $core;
		};
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_dashboard_templates'] = static function () {
			$tile = static function ( $source ) {
				return array(
					'pick' => array( array( $source, 'kpi' ) ),
					'size' => 'M',
					'core' => true,
				);
			};
			return array(
				array(
					'id'      => 'overview',
					'title'   => 'Overview',
					'trigger' => array(),
					'tiles'   => array( $tile( 'base_count' ) ),
				),
				array(
					'id'      => 'shop',
					'title'   => 'Shop',
					'trigger' => array( 'shop_count' ),
					'tiles'   => array( $tile( 'shop_count' ) ),
				),
				array(
					'id'      => 'forms',
					'title'   => 'Forms',
					'trigger' => array( 'form_count' ),
					'tiles'   => array( $tile( 'form_count' ) ),
				),
			);
		};
		Tile_Source_Registry::reset();

		$this->store = new Dashboard_Store();
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'], $GLOBALS['specflux_mac_test_filters']['specflux_mac_dashboard_templates'] );
		$GLOBALS['specflux_mac_test_abilities'] = array();
		$GLOBALS['specflux_mac_test_posts']     = array();
		$GLOBALS['specflux_mac_test_user_meta'] = array();
		Tile_Source_Registry::reset();
		parent::tearDown();
	}

	/**
	 * A claim that succeeds once, like INSERT IGNORE on a unique option name.
	 *
	 * @param array $taken Shared record of claims made (by reference).
	 * @return \Closure
	 */
	private function claimer( array &$taken ): \Closure {
		return static function () use ( &$taken ) {
			if ( ! empty( $taken ) ) {
				return false;
			}
			$taken[] = 1;
			return true;
		};
	}

	/**
	 * Titles of every saved dashboard.
	 *
	 * @return string[]
	 */
	private function titles(): array {
		return array_column( $this->store->all(), 'title' );
	}

	/**
	 * Overview is always made, plus one dashboard per detected source; the user lands on Overview.
	 */
	public function test_creates_overview_and_a_template_for_each_detected_source(): void {
		$this->on['shop_count'] = true;
		$this->on['form_count'] = false;
		$taken                  = array();

		$made = ( new Dashboard_First_Visit( $this->store, null, $this->claimer( $taken ) ) )->maybe_run( 7 );

		$this->assertCount( 2, $made );
		$this->assertSame( array( 'Overview', 'Shop' ), $this->titles() );
		$overview = $made[0];
		$this->assertSame( 'Overview', $this->store->get( $overview )['title'], 'Overview is first in the list returned.' );
		$this->assertSame( 'base_count', $this->store->get( $overview )['layout']['tiles'][0]['source'] );

		$this->assertSame( $overview, get_option( Dashboard_First_Visit::DEFAULT_OPTION ), 'Everyone without a choice of their own opens Overview, whatever the alphabet says.' );
		$this->assertSame( $overview, get_user_meta( 7, Dashboard_Page::USER_META ) );
	}

	/**
	 * A site with nothing detected still gets Overview.
	 */
	public function test_a_bare_site_gets_overview_only(): void {
		$taken = array();
		( new Dashboard_First_Visit( $this->store, null, $this->claimer( $taken ) ) )->maybe_run( 7 );

		$this->assertSame( array( 'Overview' ), $this->titles() );
	}

	/**
	 * Idempotent: once claimed, later page loads make nothing, even after every dashboard is deleted.
	 */
	public function test_it_happens_once_and_deleting_everything_does_not_bring_it_back(): void {
		$taken = array();
		$first = new Dashboard_First_Visit( $this->store, null, $this->claimer( $taken ) );

		$this->assertCount( 1, $first->maybe_run( 7 ) );
		$this->assertCount( 1, $this->store->all() );

		// The marker option is what later page loads (new objects, same site) see.
		$GLOBALS['mock_options'][ Dashboard_First_Visit::OPTION ] = '1';

		foreach ( $this->store->all() as $dashboard ) {
			$this->store->delete( $dashboard['id'] );
		}
		$this->assertSame( array(), $this->store->all() );

		$this->on['shop_count'] = true;
		$this->assertSame( array(), ( new Dashboard_First_Visit( $this->store, null, $this->claimer( $taken ) ) )->maybe_run( 7 ) );
		$this->assertSame( array(), $this->store->all(), 'An empty dashboard list stays empty.' );
	}

	/**
	 * Two first visits at once: the database lets one claim the site, the other makes nothing.
	 */
	public function test_two_concurrent_first_visits_make_one_set(): void {
		$this->on['shop_count'] = true;
		$taken                  = array();
		$claim                  = $this->claimer( $taken );

		// Both requests read "no marker yet", then race to claim.
		$a = new Dashboard_First_Visit( $this->store, null, $claim );
		$b = new Dashboard_First_Visit( $this->store, null, $claim );

		$this->assertCount( 2, $a->maybe_run( 7 ) );
		$this->assertSame( array(), $b->maybe_run( 8 ), 'The losing request creates nothing.' );
		$this->assertCount( 2, $this->store->all(), 'No duplicates.' );
		$this->assertSame( '', get_user_meta( 8, Dashboard_Page::USER_META ), 'The losing request does not choose a dashboard for its user.' );
	}

	/**
	 * Dashboards that already exist (made before templates did) are left alone, and the first visit is still spent.
	 */
	public function test_existing_dashboards_are_kept_and_nothing_is_added(): void {
		$mine  = $this->store->create( 'My own' );
		$taken = array();

		$this->assertSame( array(), ( new Dashboard_First_Visit( $this->store, null, $this->claimer( $taken ) ) )->maybe_run( 7 ) );
		$this->assertSame( array( 'My own' ), $this->titles() );
		$this->assertSame( array( 1 ), $taken, 'The site was claimed, so a later empty list stays empty.' );
		$this->assertNotNull( $this->store->get( $mine ) );
	}

	/**
	 * A template that cannot be built (every tile fails) is skipped; the others are still made.
	 */
	public function test_a_broken_template_does_not_stop_the_rest(): void {
		$this->on['shop_count'] = true;
		$this->on['form_count'] = true;

		$GLOBALS['specflux_mac_test_filters']['specflux_mac_dashboard_templates'] = static function () {
			return array(
				array(
					'id'      => 'overview',
					'title'   => 'Overview',
					'trigger' => array(),
					'tiles'   => array(
						array(
							'pick' => array( array( 'base_count', 'kpi' ) ),
							'size' => 'M',
							'core' => true,
						),
					),
				),
				array(
					'id'      => 'forms',
					'title'   => 'Forms',
					'trigger' => array( 'form_count' ),
					'tiles'   => array(
						array(
							'pick' => array( array( 'form_count', 'table' ) ),
							'size' => 'M',
							'core' => true,
						),
					),
				),
			);
		};

		$taken = array();
		$made  = ( new Dashboard_First_Visit( $this->store, null, $this->claimer( $taken ) ) )->maybe_run( 7 );

		$this->assertCount( 1, $made );
		$this->assertSame( array( 'Overview' ), $this->titles(), 'No empty "Forms" dashboard was saved.' );
	}

	/**
	 * The database claim is INSERT IGNORE on the current site's options table: one winner per site, and every site has its own.
	 */
	public function test_the_database_claim_is_atomic_and_per_site(): void {
		$stub = new class() {
			/**
			 * Table name, which differs per site.
			 *
			 * @var string
			 */
			public $options = 'wp_options';

			/**
			 * Rows inserted, as "table|option".
			 *
			 * @var array
			 */
			public $rows = array();

			/**
			 * SQL seen.
			 *
			 * @var array
			 */
			public $queries = array();

			/**
			 * Quote the string placeholders.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Arguments.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
			}

			/**
			 * Behave like INSERT IGNORE against a unique option_name.
			 *
			 * @param string $query SQL.
			 * @return int Rows affected.
			 */
			public function query( $query ) {
				$this->queries[] = $query;
				if ( ! preg_match( "/^INSERT IGNORE INTO `(\\w+)` .* VALUES \\( '([^']+)'/", $query, $m ) ) {
					return false;
				}
				$key = $m[1] . '|' . $m[2];
				if ( in_array( $key, $this->rows, true ) ) {
					return 0;
				}
				$this->rows[] = $key;
				return 1;
			}
		};

		global $wpdb;
		$saved = $wpdb;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Swapping the database double for one test.
		$wpdb  = $stub;

		try {
			$visit = new Dashboard_First_Visit( $this->store );

			$this->assertTrue( $visit->claim(), 'The first request claims the site.' );
			$this->assertFalse( $visit->claim(), 'A request arriving together with it does not.' );
			$this->assertFalse( $visit->claim() );

			$stub->options = 'wp_2_options';
			$this->assertTrue( $visit->claim(), 'Another site on the network has its own first visit.' );
			$this->assertFalse( $visit->claim() );

			$this->assertStringStartsWith( 'INSERT IGNORE INTO `wp_options`', $stub->queries[0] );
			$this->assertStringContainsString( Dashboard_First_Visit::OPTION, $stub->queries[0] );
			$this->assertStringContainsString( "'no'", $stub->queries[0], 'The marker is not autoloaded.' );
			$this->assertSame( array( 'wp_options|' . Dashboard_First_Visit::OPTION, 'wp_2_options|' . Dashboard_First_Visit::OPTION ), $stub->rows );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the database double.
			$wpdb = $saved;
		}
	}

	/**
	 * Multisite: a second site runs its own first visit even though the first site already did.
	 */
	public function test_first_visit_is_per_site(): void {
		$GLOBALS['specflux_mac_test_multisite'] = true;
		$claimed                                = array();
		$claimer                                = static function () use ( &$claimed ) {
			$blog = (int) ( $GLOBALS['specflux_mac_test_blog_id'] ?? 1 );
			if ( isset( $claimed[ $blog ] ) ) {
				return false;
			}
			$claimed[ $blog ] = true;
			return true;
		};

		$this->assertCount( 1, ( new Dashboard_First_Visit( $this->store, null, $claimer ) )->maybe_run( 7 ) );
		$this->assertCount( 1, $this->store->all() );

		// Site 2 has its own options and its own dashboards.
		switch_to_blog( 2 );
		$GLOBALS['specflux_mac_test_posts'] = array();
		$this->assertCount( 1, ( new Dashboard_First_Visit( $this->store, null, $claimer ) )->maybe_run( 7 ), 'The second site gets its own Overview.' );
		$this->assertSame( array( 'Overview' ), $this->titles() );
		$this->assertSame( array( 1 => true, 2 => true ), $claimed );

		// And site 2 is spent now too.
		$GLOBALS['mock_options'][ Dashboard_First_Visit::OPTION ] = '1';
		$this->assertSame( array(), ( new Dashboard_First_Visit( $this->store, null, $claimer ) )->maybe_run( 7 ) );
		restore_current_blog();
		unset( $GLOBALS['specflux_mac_test_multisite'] );
	}

	/**
	 * The first visit is only ever reached from the Dashboard page, which needs the plugin capability; the class itself has no entry point of its own.
	 */
	public function test_there_is_no_ajax_entry_point_for_the_first_visit(): void {
		$this->assertFalse( method_exists( Dashboard_First_Visit::class, 'register_hooks' ) );
		$this->assertSame( array( 'overview', 'shop', 'forms' ), array_keys( Dashboard_Templates::all() ) );
	}
}
