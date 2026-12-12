<?php
/**
 * Free vs Pro comparison panel
 *
 * One informational card on the plugin's own Connections screen. It prints
 * nothing anywhere else, has no admin notice, and locks nothing in the free
 * plugin (WordPress.org guidelines 5 and 11).
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Admin;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Renders the "what Pro adds" card.
 */
class Pro_Comparison {

	/**
	 * Product page the card links to.
	 *
	 * @var string
	 */
	public const PRO_URL = 'https://specflux.com/pro/';

	/**
	 * Whether the card should be shown.
	 *
	 * Free does not inspect the add-on. A licensed add-on turns the
	 * `specflux_mac_show_pro_promos` filter off, and so can any site.
	 *
	 * @return bool
	 */
	public static function should_show() {
		/**
		 * Filters whether upgrade information is shown on the Connections screen.
		 *
		 * @param bool $show True to show the card (default).
		 */
		return (bool) apply_filters( 'specflux_mac_show_pro_promos', true );
	}

	/**
	 * The short list of what the add-on adds.
	 *
	 * @return string[]
	 */
	public static function items() {
		return array(
			__( 'Google Ads, Microsoft Advertising, Meta Ads, TikTok Ads (Beta), Pinterest Ads (Beta) and LinkedIn Ads (Beta) results, with return on ad spend.', 'specflux-marketing-analytics-chat' ),
			__( 'YouTube Analytics (Beta) and HubSpot CRM deals (Beta).', 'specflux-marketing-analytics-chat' ),
			__( 'Facebook and Instagram insights.', 'specflux-marketing-analytics-chat' ),
			__( 'Keyword, backlink and competitor data from DataForSEO and Ahrefs.', 'specflux-marketing-analytics-chat' ),
			__( 'Results from Mailchimp, Klaviyo, Stripe, AffiliateWP, CallRail and other revenue and lead tools.', 'specflux-marketing-analytics-chat' ),
			__( 'Traffic forecasts, alerts for unusual changes and a list of SEO quick wins.', 'specflux-marketing-analytics-chat' ),
		);
	}

	/**
	 * Print the card, or nothing when it should be hidden.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! self::should_show() ) {
			return;
		}
		?>
		<section class="aui-card smac-pro-compare" aria-labelledby="smac-pro-compare-title">
			<div class="aui-card-h">
				<span class="aui-tile" aria-hidden="true"><?php echo Ui_Kit::icon( 'chart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?></span>
				<div>
					<h2 class="aui-card-t" id="smac-pro-compare-title"><?php esc_html_e( 'What Specflux Marketing Analytics Chat Pro adds', 'specflux-marketing-analytics-chat' ); ?></h2>
					<p class="aui-card-d"><?php esc_html_e( 'Everything on this screen stays free. The add-on connects more tools.', 'specflux-marketing-analytics-chat' ); ?></p>
				</div>
			</div>
			<div class="aui-card-b">
				<ul class="smac-pro-compare-list">
					<?php foreach ( self::items() as $item ) : ?>
						<li><?php echo esc_html( $item ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<div class="aui-card-f">
				<a class="aui-btn aui-btn--secondary" href="<?php echo esc_url( self::PRO_URL ); ?>" target="_blank" rel="noopener">
					<?php esc_html_e( 'See the full list', 'specflux-marketing-analytics-chat' ); ?>
					<?php echo Ui_Kit::icon( 'arrow-square-out' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?>
				</a>
			</div>
		</section>
		<?php
	}
}
