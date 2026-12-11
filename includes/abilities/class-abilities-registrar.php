<?php
/**
 * Abilities Registrar
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Abilities;

use Specflux_Marketing_Analytics\Utils\Logger;
use Specflux_Marketing_Analytics\Utils\Permission_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;
/**
 * Registers all MCP abilities with WordPress Abilities API
 */
class Abilities_Registrar {

	/**
	 * Registered tools
	 *
	 * @var array
	 */
	private static $registered_tools = array();

	/**
	 * Registered resources
	 *
	 * @var array
	 */
	private static $registered_resources = array();

	/**
	 * Registered prompts
	 *
	 * @var array
	 */
	private static $registered_prompts = array();

	/**
	 * Get all registered tools
	 *
	 * @return array Registered tools keyed by ability name.
	 */
	public static function get_registered_tools(): array {
		return self::$registered_tools;
	}

	/**
	 * Get all registered resources
	 *
	 * @return array Registered resources keyed by ability name.
	 */
	public static function get_registered_resources(): array {
		return self::$registered_resources;
	}

	/**
	 * Get all registered prompts
	 *
	 * @return array Registered prompts keyed by ability name.
	 */
	public static function get_registered_prompts(): array {
		return self::$registered_prompts;
	}

	/**
	 * Track a registered ability by type
	 *
	 * @param string $name   Ability name.
	 * @param array  $config Ability configuration.
	 */
	public static function track_ability( string $name, array $config ): void {
		$type = isset( $config['type'] ) ? $config['type'] : 'tool';

		switch ( $type ) {
			case 'resource':
				self::$registered_resources[ $name ] = $config;
				break;
			case 'prompt':
				self::$registered_prompts[ $name ] = $config;
				break;
			default:
				self::$registered_tools[ $name ] = $config;
				break;
		}
	}

	/**
	 * Reset all tracked abilities (useful for testing)
	 */
	public static function reset(): void {
		self::$registered_tools     = array();
		self::$registered_resources = array();
		self::$registered_prompts   = array();
	}

	/**
	 * Register ability category
	 *
	 * Called on the 'wp_abilities_api_categories_init' hook
	 */
	public function register_category() {
		// Register the marketing-analytics category.
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				'marketing-analytics',
				array(
					'label'       => __( 'Marketing Analytics', 'specflux-marketing-analytics-chat' ),
					'description' => __( 'Tools for accessing marketing analytics data from Microsoft Clarity, Google Analytics 4, and Google Search Console.', 'specflux-marketing-analytics-chat' ),
				)
			);
		}
	}

	/**
	 * Shared permission callback for every ability registered by this plugin
	 *
	 * Declared without parameters so it safely ignores the input payload the
	 * Abilities API passes to permission callbacks.
	 *
	 * @return bool True if the current user has permission, false otherwise.
	 */
	public static function can_access() {
		return Permission_Manager::can_access_plugin();
	}

	/**
	 * Register all abilities
	 *
	 * Called on the 'wp_abilities_api_init' hook
	 */
	public function register_all_abilities() {
		// Check if Abilities API is available.
		if ( ! function_exists( 'wp_register_ability' ) ) {
			// Log warning.
			Logger::debug( 'Abilities API not available. Please install wordpress/abilities-api.' );
			return;
		}

		// Register Clarity abilities.
		$clarity_abilities = new Clarity_Abilities();
		$clarity_abilities->register();

		// Register GA4 abilities.
		$ga4_abilities = new GA4_Abilities();
		$ga4_abilities->register();

		// Register GSC abilities.
		$gsc_abilities = new GSC_Abilities();
		$gsc_abilities->register();

		// Register Bing Webmaster Tools abilities.
		$bing_abilities = new Bing_Abilities();
		$bing_abilities->register();

		// Register Google Business Profile abilities (Beta).
		$gbp_abilities = new GBP_Abilities();
		$gbp_abilities->register();

		// Register Matomo abilities.
		$matomo_abilities = new Matomo_Abilities();
		$matomo_abilities->register();

		// Register PageSpeed Insights abilities.
		$pagespeed_abilities = new PageSpeed_Abilities();
		$pagespeed_abilities->register();

		// Register cross-platform abilities.
		$cross_platform_abilities = new Cross_Platform_Abilities();
		$cross_platform_abilities->register();

		// Register the dashboard proposal ability (always: it works from whatever is connected).
		$dashboard_abilities = new Dashboard_Abilities();
		$dashboard_abilities->register();

		// Register WordPress content and SEO abilities.
		$content_abilities = new Content_Abilities();
		$content_abilities->register();

		// Register form entry abilities (only when a supported form plugin is active).
		$form_abilities = new Form_Abilities();
		$form_abilities->register();

		// Register WooCommerce sales abilities (only when WooCommerce is active).
		$woo_abilities = new Woo_Abilities();
		$woo_abilities->register();

		// Register GiveWP donation abilities (only when GiveWP is active).
		$givewp_abilities = new Givewp_Abilities();
		$givewp_abilities->register();

		// Register site analytics plugin abilities (only when Burst, Independent Analytics, Koko or a connected Jetpack Stats has data).
		$local_analytics_abilities = new Local_Analytics_Abilities();
		$local_analytics_abilities->register();

		// Register prompts.
		$prompts = new Prompts();
		$prompts->register();

		/**
		 * Allow pro add-on and third-party plugins to register additional abilities.
		 *
		 * @param Abilities_Registrar $this The abilities registrar instance.
		 */
		do_action( 'specflux_mac_register_pro_abilities', $this );
	}
}
