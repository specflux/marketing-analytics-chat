<?php
/**
 * Main Plugin Class
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics;

use Specflux_Marketing_Analytics\Utils\Permission_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;
/**
 * Main plugin class that initializes all components
 */
class Plugin {

	/**
	 * The loader that's responsible for maintaining and registering all hooks.
	 *
	 * @var Loader
	 */
	protected $loader;

	/**
	 * Initialize the plugin
	 */
	public function __construct() {
		$this->load_dependencies();
		( new Site_Installer() )->register_hooks();
		$this->define_admin_hooks();
		$this->define_ajax_hooks();
		$this->define_post_stats_hooks();
		$this->define_abilities_hooks();
		( new Content\Content_Platform() )->register_hooks();
		( new Content\Forms_Platform() )->register_hooks();
		( new Commerce\Woo_Platform() )->register_hooks();
		( new Commerce\Edd_Platform() )->register_hooks();
		( new Commerce\Surecart_Platform() )->register_hooks();
		( new Donations\Givewp_Platform() )->register_hooks();
		( new Content\Local_Analytics_Platform() )->register_hooks();
		$this->define_review_prompt_hooks();
		$this->define_weekly_summary_hooks();
		$this->define_dashboard_hooks();
		( new Integrations\Bing_Integration() )->register_hooks();
		( new Integrations\Matomo_Integration() )->register_hooks();
		( new Integrations\GBP_Integration() )->register_hooks();
		( new Integrations\PageSpeed_Platform() )->register_hooks();
		( new Attribution\Source_Capture() )->register_hooks();
	}

	/**
	 * Load required dependencies
	 */
	private function load_dependencies() {
		$this->loader = new Loader();
	}

	/**
	 * Register admin-related hooks
	 */
	private function define_admin_hooks() {
		if ( ! is_admin() ) {
			return;
		}

		$this->loader->add_action( 'admin_init', Permission_Manager::class, 'register_capabilities' );

		$admin = new Admin\Admin();

		$this->loader->add_action( 'admin_menu', $admin, 'add_admin_menu' );
		$this->loader->add_action( 'admin_enqueue_scripts', $admin, 'enqueue_styles' );
		$this->loader->add_action( 'admin_enqueue_scripts', $admin, 'enqueue_scripts' );
		$this->loader->add_action( 'wp_dashboard_setup', $admin, 'register_dashboard_widget' );
		$this->loader->add_action( 'admin_bar_menu', $admin, 'add_admin_bar_item', 100 );
		$this->loader->add_action( 'admin_enqueue_scripts', $admin, 'enqueue_admin_bar_styles' );
	}

	/**
	 * Register the per-post analytics column (admin only).
	 */
	private function define_post_stats_hooks() {
		if ( ! is_admin() ) {
			return;
		}

		$post_stats = new Admin\Post_Stats();

		$this->loader->add_action( 'admin_init', $post_stats, 'register_columns' );
		$this->loader->add_action( 'admin_enqueue_scripts', $post_stats, 'enqueue_assets' );
		$this->loader->add_action( 'wp_ajax_' . Admin\Post_Stats::AJAX_ACTION, $post_stats, 'handle_ajax' );
		$this->loader->add_action( 'enqueue_block_editor_assets', $post_stats, 'enqueue_editor_assets' );
		$this->loader->add_action( 'wp_ajax_' . Admin\Post_Stats::PANEL_AJAX_ACTION, $post_stats, 'handle_panel_ajax' );
	}

	/**
	 * Register the WordPress.org review prompt
	 *
	 * Registered outside the `is_admin()` guard because the fetch counter has
	 * to observe `specflux_mac_data_fetched` wherever it fires (REST/MCP
	 * requests included). The notice itself only renders on `admin_notices`,
	 * and only on this plugin's own screens.
	 */
	private function define_review_prompt_hooks() {
		$review_prompt = new Admin\Review_Prompt();
		$review_prompt->init();
	}

	/**
	 * Register the weekly summary email hooks
	 *
	 * Outside the `is_admin()` guard: the cron event fires on front-end and
	 * cron requests, and `init` self-heals a missing event on any request.
	 */
	private function define_weekly_summary_hooks() {
		$scheduler = new Reports\Weekly_Summary_Scheduler();

		$this->loader->add_action( Reports\Weekly_Summary_Scheduler::HOOK, $scheduler, 'run' );
		$this->loader->add_action( 'init', $scheduler, 'sync_schedule' );
	}

	/**
	 * Register the dashboard builder hooks
	 *
	 * Outside the `is_admin()` guard: the post type must exist for cron runs, and the
	 * hourly warm-up fires on any request type.
	 */
	private function define_dashboard_hooks() {
		$store  = new Dashboard\Dashboard_Store();
		$warmer = new Dashboard\Dashboard_Warmer( $store );

		$this->loader->add_action( 'init', $store, 'register_post_type' );
		$this->loader->add_action( Dashboard\Dashboard_Warmer::HOOK, $warmer, 'run' );
		$this->loader->add_action( 'init', $warmer, 'sync_schedule' );

		( new Dashboard\Dashboard_Ajax( $store ) )->register_hooks();
		( new Dashboard\Dashboard_Chat_Ajax( $store ) )->register_hooks();
		( new Dashboard\Dashboard_Proposer( null, null, $store ) )->register_hooks();

		// Agency link: a REST route that serves saved totals to a linked agency, and the warm-up that keeps them filled.
		( new Rollup\Rollup_Endpoint() )->register_hooks();
		( new Rollup\Rollup_Warm() )->register_hooks();
	}

	/**
	 * Register AJAX hooks
	 */
	private function define_ajax_hooks() {
		$ajax_handler = new Admin\Ajax_Handler();
		$ajax_handler->register_hooks();

		// Weekly email preview (admin-post.php).
		( new Reports\Weekly_Summary_Preview() )->register_hooks();

		// Register chat AJAX handlers.
		$chat_ajax = new Chat\Chat_Ajax_Handler();
		$chat_ajax->register_handlers();
	}

	/**
	 * Register abilities-related hooks
	 */
	private function define_abilities_hooks() {
		$abilities_registrar = new Abilities\Abilities_Registrar();

		// Register category when categories are initialized.
		$this->loader->add_action( 'wp_abilities_api_categories_init', $abilities_registrar, 'register_category' );

		// Register abilities when the Abilities API is ready.
		$this->loader->add_action( 'wp_abilities_api_init', $abilities_registrar, 'register_all_abilities' );

		// Background PageSpeed runs (WP-Cron), so uncached audits never block a chat request.
		$this->loader->add_action( API_Clients\PageSpeed_Client::CRON_HOOK, API_Clients\PageSpeed_Client::class, 'run_background', 10, 2 );
	}

	/**
	 * Run the plugin
	 */
	public function run() {
		$this->loader->run();

		/**
		 * Fires after the free plugin is fully loaded.
		 *
		 * Pro add-on and third-party plugins can hook here for initialization.
		 *
		 * @param Plugin $this The main plugin instance.
		 */
		do_action( 'specflux_mac_loaded', $this );
	}
}
