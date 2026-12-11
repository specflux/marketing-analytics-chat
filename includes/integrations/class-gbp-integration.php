<?php
/**
 * Google Business Profile platform registration and connection AJAX
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Integrations;

use Specflux_Marketing_Analytics\API_Clients\GBP_Client;
use Specflux_Marketing_Analytics\Credentials\OAuth_Handler;
use Specflux_Marketing_Analytics\Utils\Permission_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Registers Google Business Profile (Beta) with the platform registry and handles
 * the account and location pickers on its Connections panel.
 *
 * It signs in through the site's own Google Cloud OAuth client only. The Specflux
 * hosted client's consent screen is verified for Google Analytics and Search
 * Console, and adding the Business Profile scope to it would need a new Google
 * verification. The `specflux_mac_gbp_hosted_enabled` filter (default false) is
 * the switch for turning the hosted path on once Google has approved it.
 */
class GBP_Integration {

	/**
	 * Hook into the platform registry and register the picker handlers
	 */
	public function register_hooks() {
		add_filter( 'specflux_mac_platforms', array( $this, 'register_platform' ) );
		add_action( 'wp_ajax_specflux_mac_list_gbp', array( $this, 'ajax_list' ) );
		add_action( 'wp_ajax_specflux_mac_save_gbp_locations', array( $this, 'ajax_save' ) );
	}

	/**
	 * Whether the Specflux hosted Google client may sign in to Business Profile
	 *
	 * @return bool
	 */
	public static function hosted_enabled() {
		/**
		 * Filters whether Google Business Profile may use the Specflux-hosted Google client.
		 *
		 * Leave false until Google has granted the hosted project Business Profile API
		 * access and verified the business.manage scope on its consent screen.
		 *
		 * @param bool $enabled Default false.
		 */
		return (bool) apply_filters( 'specflux_mac_gbp_hosted_enabled', false );
	}

	/**
	 * Add the platform definition
	 *
	 * @param array $platforms Registered platforms.
	 * @return array
	 */
	public function register_platform( $platforms ) {
		$platforms = is_array( $platforms ) ? $platforms : array();

		$platforms['gbp'] = array(
			'slug'            => 'gbp',
			'label'           => __( 'Google Business Profile (Beta)', 'specflux-marketing-analytics-chat' ),
			'auth'            => 'google_oauth',
			'fields'          => array(),
			'cache_ttl'       => 6 * HOUR_IN_SECONDS, // Daily figures that Google publishes a few days late; keywords are monthly.
			'scopes'          => OAuth_Handler::SCOPES_GBP,
			'hosted'          => self::hosted_enabled(),
			'incremental'     => true,
			'cleanup_options' => array( GBP_Client::OPTION_SELECTION ),
			'description'     => __( 'Beta. See how people find and contact your business on Google Search and Maps: views, website clicks, calls and direction requests, plus the searches that showed you. Needs your own Google Cloud OAuth client and Google\'s approval for the Business Profile APIs.', 'specflux-marketing-analytics-chat' ),
			'help_url'        => 'https://developers.google.com/my-business/content/prereqs',
			'prompt_hint'     => 'Google Business Profile (local listing), Beta: how many times the business was seen on Google Search and Maps (mobile and desktop), website clicks, calls, direction requests and bookings, the search terms that showed it, and review count and average rating. Say it is in Beta. Figures are only about the Business Profile, not the website, and Google publishes them a few days late.',
			'connection_test' => array( __CLASS__, 'test_connection' ),
		);

		return $platforms;
	}

	/**
	 * Run the connection test with the stored sign-in
	 *
	 * @return array Array with 'success' and 'message'.
	 */
	public static function test_connection() {
		return ( new GBP_Client() )->test_connection();
	}

	/**
	 * AJAX: list the accounts and the locations of one account
	 *
	 * @return void
	 */
	public function ajax_list() {
		if ( ! $this->authorised() ) {
			return;
		}

		try {
			$client   = new GBP_Client();
			$accounts = $client->list_accounts();
			if ( array() === $accounts ) {
				throw new \RuntimeException( esc_html__( 'Google lists no Business Profile accounts for the Google user you signed in with. Sign in with the account that owns or manages your Business Profile.', 'specflux-marketing-analytics-chat' ) );
			}

			$selection = GBP_Client::get_selection();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in authorised().
			$account = isset( $_POST['account'] ) ? sanitize_text_field( wp_unslash( $_POST['account'] ) ) : '';
			$names   = array_column( $accounts, 'name' );

			if ( '' === $account || ! in_array( $account, $names, true ) ) {
				$account = in_array( $selection['account'], $names, true ) ? $selection['account'] : $names[0];
			}

			wp_send_json_success(
				array(
					'accounts'  => $accounts,
					'account'   => $account,
					'locations' => $client->list_locations( $account ),
					'selected'  => array_column( $selection['locations'], 'name' ),
					'max'       => GBP_Client::MAX_LOCATIONS,
				)
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: save the chosen account and locations
	 *
	 * @return void
	 */
	public function ajax_save() {
		if ( ! $this->authorised() ) {
			return;
		}

		try {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in authorised().
			$account = isset( $_POST['account'] ) ? sanitize_text_field( wp_unslash( $_POST['account'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in authorised().
			$chosen = isset( $_POST['locations'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['locations'] ) ) : array();

			$client = new GBP_Client();
			// Titles come from Google, not from the browser, and a name Google did not list is dropped.
			$listed  = array();
			foreach ( $client->list_locations( $account ) as $location ) {
				$listed[ $location['name'] ] = $location;
			}
			$picked = array_values( array_intersect_key( $listed, array_flip( $chosen ) ) );

			$client->save_selection( $account, $picked );

			/** This action is documented in includes/admin/class-ajax-handler.php */
			do_action( 'specflux_mac_platform_connected', 'gbp' );

			wp_send_json_success(
				array(
					'message' => __( 'Locations saved.', 'specflux-marketing-analytics-chat' ),
					'count'   => count( $picked ),
				)
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * Nonce and capability check shared by the handlers
	 *
	 * @return bool False after sending a JSON error.
	 */
	private function authorised() {
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'specflux_mac_admin' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh the page and try again.', 'specflux-marketing-analytics-chat' ) ) );
			return false;
		}

		if ( ! Permission_Manager::can_access_plugin() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'specflux-marketing-analytics-chat' ) ) );
			return false;
		}

		return true;
	}
}
