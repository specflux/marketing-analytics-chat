<?php
/**
 * "Share totals with an agency" settings tab
 *
 * Handles the three actions (make, revoke, remove) and prints the tab. The secret of a new link
 * is printed in the response to the same form post and nowhere else: it is not redirected, not
 * kept in a transient, not written to a log and not stored.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Rollup;

use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Settings tab for agency links.
 */
class Site_Link_Settings {

	/**
	 * Tab slug.
	 */
	const TAB = 'agency-link';

	/**
	 * Nonce action.
	 */
	const NONCE = 'specflux_mac_site_link';

	/**
	 * Links.
	 *
	 * @var Site_Links
	 */
	private $links;

	/**
	 * Constructor.
	 *
	 * @param Site_Links|null $links Links.
	 */
	public function __construct( ?Site_Links $links = null ) {
		$this->links = $links ?? new Site_Links();
	}

	/**
	 * Handle a form post (when there is one) and print the tab.
	 *
	 * @return void
	 */
	public function render() {
		$result = $this->handle_post();

		// Variables the view reads.
		$links      = $this->links->all();
		$dashboards = ( new Dashboard_Store() )->all();
		$notice     = $result['notice'];
		$secret     = $result['secret'];
		$insecure   = ! is_ssl() && ! Rollup_Environment::is_dev();
		$site_url   = home_url();
		$nonce      = self::NONCE;

		require SPECFLUX_MAC_PATH . 'admin/views/settings-agency-link.php';
	}

	/**
	 * Act on a posted form.
	 *
	 * @return array { notice: array|null { type, text }, secret: string } The secret is only ever set right after a link was made.
	 */
	public function handle_post() {
		$out = array(
			'notice' => null,
			'secret' => '',
		);

		if ( ! isset( $_POST['specflux_mac_site_link_action'] ) ) {
			return $out;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			$out['notice'] = array(
				'type' => 'error',
				'text' => __( 'You do not have permission to change this.', 'specflux-marketing-analytics-chat' ),
			);

			return $out;
		}

		check_admin_referer( self::NONCE, 'specflux_mac_site_link_nonce' );

		$action = sanitize_key( wp_unslash( $_POST['specflux_mac_site_link_action'] ) );
		$id     = isset( $_POST['link_id'] ) ? sanitize_key( wp_unslash( $_POST['link_id'] ) ) : '';

		if ( 'create' === $action ) {
			$dashboards = isset( $_POST['dashboards'] ) && is_array( $_POST['dashboards'] ) ? array_map( 'absint', wp_unslash( $_POST['dashboards'] ) ) : array();
			$label      = isset( $_POST['link_label'] ) ? sanitize_text_field( wp_unslash( $_POST['link_label'] ) ) : '';
			$made       = $this->links->create( $label, $dashboards );

			if ( $made instanceof WP_Error ) {
				$out['notice'] = array(
					'type' => 'error',
					'text' => $made->get_error_message(),
				);
			} else {
				$out['secret'] = $made['secret'];
				$out['notice'] = array(
					'type' => 'success',
					'text' => __( 'Link created.', 'specflux-marketing-analytics-chat' ),
				);
			}
		} elseif ( 'revoke' === $action ) {
			$out['notice'] = $this->links->revoke( $id )
				? array(
					'type' => 'success',
					'text' => __( 'Link revoked. The agency can no longer read your totals.', 'specflux-marketing-analytics-chat' ),
				)
				: array(
					'type' => 'error',
					'text' => __( 'That link no longer exists.', 'specflux-marketing-analytics-chat' ),
				);
		} elseif ( 'remove' === $action ) {
			$this->links->remove( $id );
			$out['notice'] = array(
				'type' => 'success',
				'text' => __( 'Link removed.', 'specflux-marketing-analytics-chat' ),
			);
		}

		return $out;
	}
}
