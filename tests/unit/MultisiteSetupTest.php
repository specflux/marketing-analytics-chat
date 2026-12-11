<?php
/**
 * Tests for per-site setup on multisite.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use Specflux_Marketing_Analytics\Activator;
use Specflux_Marketing_Analytics\Site_Installer;
use PHPUnit\Framework\TestCase;

/**
 * Multisite setup test class.
 */
class MultisiteSetupTest extends TestCase {

	/**
	 * Original $wpdb, restored after each test.
	 *
	 * @var mixed
	 */
	private $saved_db;

	/**
	 * Reset mocks.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options, $wpdb;
		$mock_options    = array();
		$this->saved_db  = $wpdb;
		$wpdb            = new class() {
			public $prefix  = 'wp_';
			public $options = 'wp_options';
			public $queries = array();

			public function query( $query ) {
				$this->queries[] = $query;
				return true;
			}

			public function get_blog_prefix( $blog_id = null ) {
				return ( 1 === (int) $blog_id ) ? 'wp_' : 'wp_' . (int) $blog_id . '_';
			}

			public function get_charset_collate() {
				return 'DEFAULT CHARACTER SET utf8mb4';
			}

			public function prepare( $query, ...$args ) {
				return $query;
			}

			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\' );
			}

			public function get_col( $query ) {
				return array();
			}
		};
		$GLOBALS['specflux_mac_test_multisite']      = true;
		$GLOBALS['specflux_mac_test_network_active'] = true;
		$GLOBALS['specflux_mac_test_sites']          = array( 1, 2, 3 );
		$GLOBALS['specflux_mac_test_blog_id']        = 1;
		$GLOBALS['specflux_mac_test_blog_stack']     = array();
		$GLOBALS['specflux_mac_test_blog_options']   = array();
		$GLOBALS['specflux_mac_test_switched']       = array();
		$GLOBALS['specflux_mac_test_dbdelta']        = array();
	}

	/**
	 * Restore single-site defaults.
	 */
	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->saved_db;
		unset( $GLOBALS['specflux_mac_test_multisite'], $GLOBALS['specflux_mac_test_network_active'] );
		parent::tearDown();
	}

	/**
	 * Prefixes dbDelta ran for.
	 *
	 * @return string[]
	 */
	private function dbdelta_prefixes(): array {
		return array_column( $GLOBALS['specflux_mac_test_dbdelta'], 'prefix' );
	}

	/**
	 * First run on a subsite creates its tables.
	 */
	public function test_subsite_gets_tables_on_first_run(): void {
		global $wpdb;
		$wpdb->prefix = 'wp_2_';

		( new Site_Installer() )->maybe_install();

		$this->assertSame( array( 'wp_2_' ), $this->dbdelta_prefixes() );
		$this->assertStringContainsString( 'wp_2_specflux_mac_conversations', $GLOBALS['specflux_mac_test_dbdelta'][0]['sql'] );
		$this->assertStringContainsString( 'wp_2_specflux_mac_messages', $GLOBALS['specflux_mac_test_dbdelta'][0]['sql'] );
		$this->assertNotFalse( get_option( 'specflux_mac_settings' ) );
		$this->assertNotFalse( get_option( 'specflux_mac_encryption_key' ) );
		$this->assertSame( Site_Installer::VERSION, get_option( Site_Installer::VERSION_OPTION ) );
	}

	/**
	 * The version option stops setup from running twice.
	 */
	public function test_version_option_prevents_rerun(): void {
		$installer = new Site_Installer();
		$installer->maybe_install();
		$installer->maybe_install();

		$this->assertCount( 1, $GLOBALS['specflux_mac_test_dbdelta'] );
	}

	/**
	 * A newly created site is set up and the previous site is restored.
	 */
	public function test_new_site_is_initialized(): void {
		global $wpdb;

		( new Site_Installer() )->initialize_site( (object) array( 'blog_id' => 5 ) );

		$this->assertSame( array( 'wp_5_' ), $this->dbdelta_prefixes() );
		$this->assertSame( 'wp_', $wpdb->prefix );
		$this->assertSame( 1, $GLOBALS['specflux_mac_test_blog_id'] );
		$this->assertSame( Site_Installer::VERSION, $GLOBALS['specflux_mac_test_blog_options'][5][ Site_Installer::VERSION_OPTION ] );
	}

	/**
	 * New sites are left alone when the plugin is not network active.
	 */
	public function test_new_site_skipped_when_not_network_active(): void {
		$GLOBALS['specflux_mac_test_network_active'] = false;

		( new Site_Installer() )->initialize_site( (object) array( 'blog_id' => 5 ) );

		$this->assertSame( array(), $GLOBALS['specflux_mac_test_dbdelta'] );
	}

	/**
	 * Deleting a site drops its chat tables.
	 */
	public function test_site_deletion_drops_site_tables(): void {
		$tables = ( new Site_Installer() )->add_tables_to_drop( array( 'wp_4_posts' ), 4 );

		$this->assertContains( 'wp_4_specflux_mac_conversations', $tables );
		$this->assertContains( 'wp_4_specflux_mac_messages', $tables );
		$this->assertContains( 'wp_4_posts', $tables );
	}

	/**
	 * Single-site installs register nothing and behave as before.
	 */
	public function test_single_site_unchanged(): void {
		$GLOBALS['specflux_mac_test_multisite'] = false;
		global $mock_actions, $mock_filters;
		$mock_actions = array();
		$mock_filters = array();

		( new Site_Installer() )->register_hooks();
		$this->assertEmpty( $mock_actions );
		$this->assertEmpty( $mock_filters );

		Activator::activate();
		$this->assertCount( 1, $GLOBALS['specflux_mac_test_dbdelta'] );
		$this->assertSame( array( 'wp_' ), $this->dbdelta_prefixes() );
		$this->assertSame( array(), $GLOBALS['specflux_mac_test_switched'] );
	}

	/**
	 * Network uninstall cleans every site, switching to each.
	 */
	public function test_uninstall_cleans_each_site(): void {
		global $wpdb;
		define_wp_uninstall_once();

		include dirname( __DIR__, 2 ) . '/uninstall.php';

		$this->assertSame( array( 1, 2, 3 ), $GLOBALS['specflux_mac_test_switched'] );
		foreach ( array( 'wp_', 'wp_2_', 'wp_3_' ) as $prefix ) {
			$this->assertContains( "DROP TABLE IF EXISTS {$prefix}specflux_mac_conversations", $wpdb->queries );
			$this->assertContains( "DROP TABLE IF EXISTS {$prefix}specflux_mac_messages", $wpdb->queries );
		}
		$this->assertSame( 'wp_', $wpdb->prefix );
	}
}

/**
 * Define WP_UNINSTALL_PLUGIN once so uninstall.php will run.
 */
function define_wp_uninstall_once(): void {
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', 'specflux-marketing-analytics-chat/uninstall.php' );
	}
}
