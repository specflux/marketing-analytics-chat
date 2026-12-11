<?php
/**
 * Dashboard AJAX endpoints
 *
 * Every action checks the nonce `specflux_mac_dashboard` and the plugin capability
 * (`access_specflux_mac`) before it does anything. Dashboards are only ever changed
 * through Dashboard_Store, and a tile is only ever run from the definition stored in
 * its dashboard (the browser names a dashboard and a tile id, never a source or
 * arguments), so a request cannot make the plugin run an ability the layout does
 * not already hold.
 *
 * Actions: specflux_mac_dashboard_create (blank or from a template) | _rename | _duplicate | _delete | _save | _tile | _formula_check
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use Specflux_Marketing_Analytics\Utils\Permission_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Handlers for the dashboard builder.
 */
class Dashboard_Ajax {

	/**
	 * Nonce action for every dashboard request.
	 */
	const NONCE_ACTION = 'specflux_mac_dashboard';

	/**
	 * Store.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Loader.
	 *
	 * @var Tile_Loader
	 */
	private $loader;

	/**
	 * Templates.
	 *
	 * @var Dashboard_Templates
	 */
	private $templates;

	/**
	 * Constructor.
	 *
	 * @param Dashboard_Store|null     $store     Store.
	 * @param Tile_Loader|null         $loader    Loader.
	 * @param Dashboard_Templates|null $templates Templates.
	 */
	public function __construct( ?Dashboard_Store $store = null, ?Tile_Loader $loader = null, ?Dashboard_Templates $templates = null ) {
		$this->store     = $store ?? new Dashboard_Store();
		$this->loader    = $loader ?? new Tile_Loader();
		$this->templates = $templates ?? new Dashboard_Templates();
	}

	/**
	 * Register the handlers.
	 *
	 * @return void
	 */
	public function register_hooks() {
		foreach ( array( 'create', 'rename', 'duplicate', 'delete', 'save', 'tile', 'formula_check' ) as $action ) {
			add_action( 'wp_ajax_specflux_mac_dashboard_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Create a dashboard: blank, or from a template (`template` names one; the name defaults to the template's).
	 *
	 * @return void
	 */
	public function handle_create() {
		if ( ! $this->authorize() ) {
			return;
		}

		$title    = $this->post_text( 'title' );
		$template = isset( $_POST['template'] ) ? sanitize_key( wp_unslash( $_POST['template'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
		$layout   = null;

		if ( '' !== $template ) {
			// Every tile of the template is validated by Tile_Service inside build().
			$layout = $this->templates->build( $template );
			if ( is_wp_error( $layout ) ) {
				$this->fail( $layout );
				return;
			}

			if ( '' === $title ) {
				$entry = Dashboard_Templates::get( $template );
				$title = null === $entry ? '' : $entry['title'];
			}
		}

		$id = $this->store->create( $title, $layout );
		if ( is_wp_error( $id ) ) {
			$this->fail( $id );
			return;
		}

		wp_send_json_success( array( 'id' => $id ) );
	}

	/**
	 * Rename a dashboard.
	 *
	 * @return void
	 */
	public function handle_rename() {
		if ( ! $this->authorize() ) {
			return;
		}

		$id     = $this->post_id();
		$result = $this->store->rename( $id, $this->post_text( 'title' ) );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
			return;
		}

		wp_send_json_success( array( 'id' => $id ) );
	}

	/**
	 * Duplicate a dashboard.
	 *
	 * @return void
	 */
	public function handle_duplicate() {
		if ( ! $this->authorize() ) {
			return;
		}

		$id = $this->store->duplicate( $this->post_id() );
		if ( is_wp_error( $id ) ) {
			$this->fail( $id );
			return;
		}

		wp_send_json_success( array( 'id' => $id ) );
	}

	/**
	 * Delete a dashboard and its layout.
	 *
	 * @return void
	 */
	public function handle_delete() {
		if ( ! $this->authorize() ) {
			return;
		}

		$id   = $this->post_id();
		$next = $this->store->neighbour_of( $id );

		$result = $this->store->delete( $id );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
			return;
		}

		// The page opens this one next (0: none left, so the page shows its empty state).
		wp_send_json_success(
			array(
				'deleted' => true,
				'next'    => $next,
			)
		);
	}

	/**
	 * Save a layout (tiles, order, sizes, range, compare) and return what the page needs to redraw.
	 *
	 * @return void
	 */
	public function handle_save() {
		if ( ! $this->authorize() ) {
			return;
		}

		// The JSON is decoded and every field sanitized and validated in Dashboard_Layout::sanitize().
		$json   = isset( $_POST['layout'] ) ? wp_unslash( $_POST['layout'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified in authorize().
		$layout = Dashboard_Layout::decode( $json );
		if ( is_wp_error( $layout ) ) {
			$this->fail( $layout );
			return;
		}

		$id    = $this->post_id();
		$saved = $this->store->save_layout( $id, $layout );
		if ( is_wp_error( $saved ) ) {
			$this->fail( $saved );
			return;
		}

		$page = new Dashboard_Page( $this->store, $this->loader );

		wp_send_json_success(
			array(
				'layout' => Dashboard_Layout::for_json( $saved ),
				'tiles'  => $page->tiles( $saved ),
				'state'  => $page->state( $saved ),
			)
		);
	}

	/**
	 * Load one tile: the cached answer when it is fresh, otherwise run it. `refresh=1` is a manual refresh.
	 *
	 * @return void
	 */
	public function handle_tile() {
		if ( ! $this->authorize() ) {
			return;
		}

		$dashboard = $this->store->get( $this->post_id() );
		if ( null === $dashboard ) {
			$this->fail( new \WP_Error( 'not_found', __( 'That dashboard no longer exists.', 'specflux-marketing-analytics-chat' ) ), 404 );
			return;
		}

		$tile_id = isset( $_POST['tile'] ) ? sanitize_key( wp_unslash( $_POST['tile'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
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

		$refresh = ! empty( $_POST['refresh'] ) && '0' !== $_POST['refresh']; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified in authorize(); only compared.

		$result         = $this->loader->load( $this->loader->definition( $dashboard['layout'], $found ), $refresh );
		$result['tile'] = $tile_id;

		wp_send_json_success( $result );
	}

	/**
	 * Check a formula as it is typed (the builder's live message). Nothing is saved and nothing is run.
	 *
	 * Takes `id` (the dashboard), `expression`, `unit`, `inputs` (JSON: letter => tile id) and optionally `tile` (the formula being edited).
	 *
	 * @return void
	 */
	public function handle_formula_check() {
		if ( ! $this->authorize() ) {
			return;
		}

		$dashboard = $this->store->get( $this->post_id() );
		if ( null === $dashboard ) {
			$this->fail( new \WP_Error( 'not_found', __( 'That dashboard no longer exists.', 'specflux-marketing-analytics-chat' ) ), 404 );
			return;
		}

		$inputs = isset( $_POST['inputs'] ) ? json_decode( wp_unslash( $_POST['inputs'] ), true ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified in authorize(); decoded, then cleaned by Formula_Tile::clean_args().
		$args   = Formula_Tile::clean_args(
			array(
				'expression' => isset( $_POST['expression'] ) ? wp_unslash( $_POST['expression'] ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified in authorize(); cleaned by Formula_Tile::clean_args().
				'unit'       => isset( $_POST['unit'] ) ? sanitize_key( wp_unslash( $_POST['unit'] ) ) : 'auto', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
				'inputs'     => is_array( $inputs ) ? $inputs : array(),
			)
		);

		$tile_id = isset( $_POST['tile'] ) ? sanitize_key( wp_unslash( $_POST['tile'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
		$tile_id = '' === $tile_id ? 'new_formula' : $tile_id;
		$tiles   = array();
		foreach ( $dashboard['layout']['tiles'] as $tile ) {
			$tiles[ $tile['id'] ] = $tile;
		}

		$tiles[ $tile_id ] = array(
			'id'     => $tile_id,
			'source' => Formula_Tile::SOURCE,
			'shape'  => 'kpi',
			'args'   => $args,
		);

		$valid = Formula_Tile::validate( $tiles[ $tile_id ], $tiles );
		if ( is_wp_error( $valid ) ) {
			$this->fail( $valid );
			return;
		}

		wp_send_json_success( array( 'message' => __( 'This formula works.', 'specflux-marketing-analytics-chat' ) ) );
	}

	/**
	 * Check the nonce and the capability; on failure the JSON error has been sent.
	 *
	 * @return bool
	 */
	private function authorize() {
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), self::NONCE_ACTION ) ) {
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
				'data'    => $error->get_error_data(),
			),
			$status
		);
	}

	/**
	 * The `id` field as a positive integer.
	 *
	 * @return int
	 */
	private function post_id() {
		return isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in authorize().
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
