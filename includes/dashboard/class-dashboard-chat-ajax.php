<?php
/**
 * Dashboard and chat meet here
 *
 * Three AJAX endpoints that connect the AI Assistant and the dashboards. All of them check the
 * nonce `specflux_mac_dashboard` and the plugin capability (`access_specflux_mac`) first.
 *
 * - specflux_mac_dashboard_pin_preview: what pinning a tool call would make (source, shapes, period) and the dashboards to choose from.
 * - specflux_mac_dashboard_pin: pin it. The tool call is mapped again from scratch; nothing from the preview is trusted.
 * - specflux_mac_dashboard_ask: the chat URL (and prompt) for "Ask about this tile". Reads the cache only.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use Specflux_Marketing_Analytics\Utils\Permission_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Handlers for pinning chat answers and asking about tiles.
 */
class Dashboard_Chat_Ajax {

	/**
	 * Chat page slug.
	 */
	const CHAT_PAGE = 'specflux-mac-ai-assistant';

	/**
	 * Store.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Pinner.
	 *
	 * @var Tile_Pinner
	 */
	private $pinner;

	/**
	 * Loader.
	 *
	 * @var Tile_Loader
	 */
	private $loader;

	/**
	 * Constructor.
	 *
	 * @param Dashboard_Store|null $store  Store.
	 * @param Tile_Pinner|null     $pinner Pinner.
	 * @param Tile_Loader|null     $loader Loader.
	 */
	public function __construct( ?Dashboard_Store $store = null, ?Tile_Pinner $pinner = null, ?Tile_Loader $loader = null ) {
		$this->store  = $store ?? new Dashboard_Store();
		$this->pinner = $pinner ?? new Tile_Pinner( null, $this->store );
		$this->loader = $loader ?? new Tile_Loader();
	}

	/**
	 * Register the handlers.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'wp_ajax_specflux_mac_dashboard_pin_preview', array( $this, 'handle_preview' ) );
		add_action( 'wp_ajax_specflux_mac_dashboard_pin', array( $this, 'handle_pin' ) );
		add_action( 'wp_ajax_specflux_mac_dashboard_ask', array( $this, 'handle_ask' ) );
	}

	/**
	 * Say what pinning a tool call would make.
	 *
	 * @return void
	 */
	public function handle_preview() {
		if ( ! $this->authorize() ) {
			return;
		}

		$arguments = $this->arguments();
		if ( is_wp_error( $arguments ) ) {
			$this->fail( $arguments );
			return;
		}

		$plan = $this->pinner->plan( $this->post_text( 'tool' ), $arguments, true );
		if ( is_wp_error( $plan ) ) {
			$this->fail( $plan );
			return;
		}

		wp_send_json_success(
			array(
				'source'       => $plan['source'],
				'source_label' => $plan['source_label'],
				'title'        => $plan['title'],
				'shapes'       => $plan['shapes'],
				'range_note'   => $plan['range_note'],
				'dashboards'   => $this->store->all(),
			)
		);
	}

	/**
	 * Pin a tool call to a dashboard.
	 *
	 * @return void
	 */
	public function handle_pin() {
		if ( ! $this->authorize() ) {
			return;
		}

		$arguments = $this->arguments();
		if ( is_wp_error( $arguments ) ) {
			$this->fail( $arguments );
			return;
		}

		$pinned = $this->pinner->pin(
			$this->post_text( 'tool' ),
			$arguments,
			$this->post_text( 'shape' ),
			isset( $_POST['dashboard'] ) ? absint( wp_unslash( $_POST['dashboard'] ) ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
			$this->post_text( 'new_title' ),
			$this->post_text( 'tile_title' )
		);
		if ( is_wp_error( $pinned ) ) {
			$this->fail( $pinned );
			return;
		}

		$pinned['url'] = admin_url( 'admin.php?page=specflux-mac&dashboard=' . $pinned['dashboard_id'] );

		wp_send_json_success( $pinned );
	}

	/**
	 * The chat address that opens with a question about one tile.
	 *
	 * @return void
	 */
	public function handle_ask() {
		if ( ! $this->authorize() ) {
			return;
		}

		$dashboard = $this->store->get( isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
		if ( null === $dashboard ) {
			$this->fail( new \WP_Error( 'not_found', __( 'That dashboard no longer exists.', 'specflux-marketing-analytics-chat' ) ), 404 );
			return;
		}

		$tile_id = sanitize_key( $this->post_text( 'tile' ) );
		$found   = null;
		foreach ( $dashboard['layout']['tiles'] as $tile ) {
			if ( $tile['id'] === $tile_id ) {
				$found = $tile;
				break;
			}
		}

		if ( null === $found ) {
			$this->fail( new \WP_Error( 'tile_not_found', __( 'That tile is no longer on this dashboard.', 'specflux-marketing-analytics-chat' ) ), 404 );
			return;
		}

		$label = $found['title'];
		foreach ( ( new Dashboard_Page( $this->store, $this->loader ) )->tiles( $dashboard['layout'] ) as $named ) {
			if ( $named['id'] === $tile_id ) {
				$label = $named['label'];
			}
		}

		$definition = $this->loader->definition( $dashboard['layout'], $found );
		$prompt     = Tile_Prompt::build( $found, (string) $label, $definition, $this->loader->peek( $definition ) );

		wp_send_json_success(
			array(
				'prompt' => $prompt,
				'url'    => add_query_arg( 'prompt', rawurlencode( $prompt ), admin_url( 'admin.php?page=' . self::CHAT_PAGE ) ),
			)
		);
	}

	/**
	 * The tool call's arguments from the JSON field.
	 *
	 * @return array|\WP_Error
	 */
	private function arguments() {
		$json = isset( $_POST['arguments'] ) ? wp_unslash( $_POST['arguments'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified in authorize(); decoded here and sanitized in Tile_Pinner::plan().
		if ( '' === $json ) {
			return array();
		}

		$decoded = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $decoded ) ) {
			return new \WP_Error( 'tile_invalid_args', __( 'Tile arguments must be an object.', 'specflux-marketing-analytics-chat' ) );
		}

		return $decoded;
	}

	/**
	 * Check the nonce and the capability; on failure the JSON error has been sent.
	 *
	 * @return bool
	 */
	private function authorize() {
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), Dashboard_Ajax::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Refresh the page and try again.', 'specflux-marketing-analytics-chat' ) ), 403 );
			return false;
		}

		if ( ! Permission_Manager::can_access_plugin() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to change dashboards.', 'specflux-marketing-analytics-chat' ) ), 403 );
			return false;
		}

		return true;
	}

	/**
	 * Send a WP_Error as the JSON error response.
	 *
	 * @param \WP_Error $error  Error.
	 * @param int       $status HTTP status.
	 * @return void
	 */
	private function fail( \WP_Error $error, $status = 400 ) {
		wp_send_json_error(
			array(
				'message' => $error->get_error_message(),
				'code'    => $error->get_error_code(),
			),
			$status
		);
	}

	/**
	 * A text field from the request.
	 *
	 * @param string $name Field name.
	 * @return string
	 */
	private function post_text( $name ) {
		return isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
	}
}
