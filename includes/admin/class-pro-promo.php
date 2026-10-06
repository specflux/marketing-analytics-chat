<?php
/**
 * Pro Promo Surfaces
 *
 * Quiet, contextual mentions of the Pro add-on on this plugin's own screens.
 * Free stays licensing-blind: the only gate is the `specflux_mac_show_pro_promos`
 * filter, which the add-on sets to false.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Admin;

use Specflux_Marketing_Analytics\Utils\Permission_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Helper and AJAX handler for the Pro promo surfaces.
 */
class Pro_Promo {

	/**
	 * Base URL of the Pro page.
	 *
	 * @var string
	 */
	public const PRO_URL = 'https://www.specflux.com/pro/';

	/**
	 * User meta key set once a user dismisses the dashboard Pro line.
	 *
	 * @var string
	 */
	public const META_DISMISSED = 'specflux_mac_pro_promo_dismissed';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'wp_ajax_specflux_mac_dismiss_pro_promo', array( $this, 'handle_dismiss' ) );
	}

	/**
	 * Whether Pro promo surfaces may be shown at all.
	 *
	 * @return bool
	 */
	public static function should_show_promos() {
		/**
		 * Filters whether the Pro promo surfaces are shown.
		 *
		 * @param bool $show Whether to show promo surfaces. Default true.
		 */
		return (bool) apply_filters( 'specflux_mac_show_pro_promos', true );
	}

	/**
	 * Build the Pro page URL for a surface.
	 *
	 * @param string $surface One of connections-tab, abilities-catalog, dashboard, readme, chat, seo-panel.
	 * @return string
	 */
	public static function get_url( $surface ) {
		return self::PRO_URL . '?utm_source=plugin&utm_medium=' . rawurlencode( $surface );
	}

	/**
	 * SEO issue types that concern titles and meta descriptions.
	 *
	 * @var string[]
	 */
	public const SEO_TEXT_ISSUES = array(
		'missing_seo_title',
		'title_too_long',
		'duplicate_seo_title',
		'missing_meta_description',
		'description_too_long',
		'description_too_short',
	);

	/**
	 * One-sentence Pro mention for SEO title and description issues.
	 *
	 * @param string $surface Surface slug for the utm_medium parameter.
	 * @return string
	 */
	public static function get_seo_note( $surface ) {
		return self::get_seo_sentence() . ' ' . self::get_url( $surface );
	}

	/**
	 * The Pro mention for SEO titles and descriptions, without a URL.
	 *
	 * @return string
	 */
	public static function get_seo_sentence() {
		return __( 'Specflux Marketing Analytics Chat Pro can rewrite SEO titles and descriptions and apply them with one click.', 'specflux-marketing-analytics-chat' );
	}

	/**
	 * The Pro note for a find-seo-issues result, or an empty string.
	 *
	 * Empty when promos are disabled or no title or description issue was found.
	 *
	 * @param array $counts_by_type Issue type => count.
	 * @return string
	 */
	public static function get_seo_issues_note( array $counts_by_type ) {
		if ( ! self::should_show_promos() ) {
			return '';
		}
		foreach ( self::SEO_TEXT_ISSUES as $type ) {
			if ( ! empty( $counts_by_type[ $type ] ) ) {
				return self::get_seo_note( 'chat' );
			}
		}
		return '';
	}

	/**
	 * Whether a user has dismissed the dashboard Pro line.
	 *
	 * @param int $user_id User ID; defaults to the current user.
	 * @return bool
	 */
	public static function is_dashboard_line_dismissed( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();

		return (bool) get_user_meta( $user_id, self::META_DISMISSED, true );
	}

	/**
	 * Whether the dashboard Pro line should render for the current user.
	 *
	 * @return bool
	 */
	public static function should_show_dashboard_line() {
		return self::should_show_promos() && ! self::is_dashboard_line_dismissed();
	}

	/**
	 * Cards for the "More platforms" connections tab.
	 *
	 * @return array[] Each with title and description.
	 */
	public static function get_platform_cards() {
		return array(
			array(
				'title'       => __( 'Meta Business Suite', 'specflux-marketing-analytics-chat' ),
				'description' => __( 'Bring Facebook and Instagram reach, engagement, and follower data into the same conversation as your site analytics.', 'specflux-marketing-analytics-chat' ),
			),
			array(
				'title'       => __( 'DataForSEO', 'specflux-marketing-analytics-chat' ),
				'description' => __( 'Add keyword volume, SERP rankings, and backlink data so you can ask about search demand as well as search performance.', 'specflux-marketing-analytics-chat' ),
			),
			array(
				'title'       => __( 'WooCommerce revenue attribution', 'specflux-marketing-analytics-chat' ),
				'description' => __( 'See which traffic sources and keywords produce orders and revenue, not just visits.', 'specflux-marketing-analytics-chat' ),
			),
		);
	}

	/**
	 * Hand-curated list of Pro abilities for the catalog.
	 *
	 * Deliberately static: Free never reads the add-on's ability list.
	 *
	 * @return array[] Each with name, slug, description, category, icon.
	 */
	public static function get_curated_abilities() {
		$items = array(
			array( 'Get Facebook Insights', 'marketing-analytics/get-facebook-insights', __( 'Facebook Page reach, engagement, and follower metrics.', 'specflux-marketing-analytics-chat' ) ),
			array( 'Get Keyword Data', 'marketing-analytics/get-keyword-data', __( 'Search volume, CPC, competition, and trends for keywords.', 'specflux-marketing-analytics-chat' ) ),
			array( 'Get SERP Rankings', 'marketing-analytics/get-serp-rankings', __( 'Track keyword rankings in Google results for a domain.', 'specflux-marketing-analytics-chat' ) ),
			array( 'Revenue Attribution', 'marketing-analytics/revenue-attribution', __( 'WooCommerce revenue by traffic source.', 'specflux-marketing-analytics-chat' ) ),
			array( 'Calculate Quick Wins', 'marketing-analytics/calculate-quickwins', __( 'SEO quick wins with estimated revenue impact.', 'specflux-marketing-analytics-chat' ) ),
			array( 'Generate AI Insights', 'marketing-analytics/generate-ai-insights', __( 'AI-written insights from your analytics data.', 'specflux-marketing-analytics-chat' ) ),
			array( 'Check Anomalies', 'marketing-analytics/check-anomalies', __( 'Flag unusual changes in your analytics data.', 'specflux-marketing-analytics-chat' ) ),
			array( 'White-Label Export', 'marketing-analytics/white-label-export', __( 'Client-ready reports with your own branding.', 'specflux-marketing-analytics-chat' ) ),
		);

		$abilities = array();
		foreach ( $items as $item ) {
			$abilities[] = array(
				'name'        => $item[0],
				'slug'        => $item[1],
				'description' => $item[2],
				'category'    => 'pro',
				'tier'        => 'pro',
				'icon'        => 'dashicons-star-empty',
			);
		}

		return $abilities;
	}

	/**
	 * Handle the AJAX dismissal of the dashboard Pro line.
	 */
	public function handle_dismiss() {
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'specflux_mac_admin' ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Security check failed. Please refresh the page and try again.', 'specflux-marketing-analytics-chat' ),
				)
			);
			return;
		}

		if ( ! Permission_Manager::can_access_plugin() ) {
			wp_send_json_error(
				array(
					'message' => __( 'You do not have permission to perform this action.', 'specflux-marketing-analytics-chat' ),
				)
			);
			return;
		}

		update_user_meta( get_current_user_id(), self::META_DISMISSED, 1 );

		wp_send_json_success();
	}
}
