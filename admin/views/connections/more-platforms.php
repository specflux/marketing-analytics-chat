<?php
/**
 * Connections page panel: More platforms (Pro promo)
 *
 * Included by connections.php only when Pro_Promo::should_show_promos() is true.
 *
 * @package Specflux_Marketing_Analytics
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Specflux_Marketing_Analytics\Admin\Pro_Promo;
?>
	<div class="connection-panel smac-more-platforms">
		<h3><?php esc_html_e( 'More platforms', 'specflux-marketing-analytics-chat' ); ?></h3>
		<div class="smac-pro-cards">
			<?php foreach ( Pro_Promo::get_platform_cards() as $mac_card ) : ?>
				<div class="smac-pro-card">
					<h4><?php echo esc_html( $mac_card['title'] ); ?></h4>
					<p><?php echo esc_html( $mac_card['description'] ); ?></p>
					<p class="smac-pro-card-meta">
						<span class="smac-pro-label"><?php esc_html_e( 'Available in Pro', 'specflux-marketing-analytics-chat' ); ?></span>
						<a href="<?php echo esc_url( Pro_Promo::get_url( 'connections-tab' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'specflux-marketing-analytics-chat' ); ?></a>
					</p>
				</div>
			<?php endforeach; ?>
		</div>
	</div>
