<?php
/**
 * Multisite per-site setup
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Makes sure every site of a network gets the plugin's per-site setup.
 *
 * Network activation fires the activation hook once, so only one site would
 * get its tables, options, capabilities and cron events. Other sites are set
 * up lazily on their first request (one cheap option read afterwards), new
 * sites are set up as they are created, and deleted sites lose their tables.
 */
class Site_Installer {

	/**
	 * Per-site option holding the setup version that last ran.
	 */
	const VERSION_OPTION = 'specflux_mac_site_version';

	/**
	 * Current per-site setup version. Bump when setup_site() gains new work.
	 */
	const VERSION = '1';

	/**
	 * Register hooks. Does nothing on a single site.
	 */
	public function register_hooks() {
		if ( ! is_multisite() ) {
			return;
		}

		add_action( 'init', array( $this, 'maybe_install' ), 5 );
		add_action( 'wp_initialize_site', array( $this, 'initialize_site' ), 900 );
		add_filter( 'wpmu_drop_tables', array( $this, 'add_tables_to_drop' ), 10, 2 );
	}

	/**
	 * Run the per-site setup once for the current site.
	 */
	public function maybe_install() {
		if ( self::VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}

		Activator::setup_site();
	}

	/**
	 * Set up a site that has just been created.
	 *
	 * @param \WP_Site $site New site.
	 */
	public function initialize_site( $site ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		// Sites created while the plugin is only active on single sites get
		// their setup from the activation hook instead.
		if ( ! is_plugin_active_for_network( SPECFLUX_MAC_BASENAME ) ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		Activator::setup_site();
		restore_current_blog();
	}

	/**
	 * Have WordPress drop the chat tables when a site is deleted.
	 *
	 * @param string[] $tables  Tables WordPress will drop.
	 * @param int      $site_id Site being deleted.
	 * @return string[]
	 */
	public function add_tables_to_drop( $tables, $site_id ) {
		global $wpdb;

		$prefix   = $wpdb->get_blog_prefix( (int) $site_id );
		$tables[] = $prefix . 'specflux_mac_messages';
		$tables[] = $prefix . 'specflux_mac_conversations';

		return $tables;
	}
}
