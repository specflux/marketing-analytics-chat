<?php
/**
 * Keeps shared dashboards warm
 *
 * The agency endpoint serves saved answers only, so the dashboards a link exposes must be filled
 * by the hourly warm job (which fills dashboards opened in the last seven days). This runs just
 * before that job and notes each shared dashboard as opened by someone allowed to run its tiles.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Rollup;

use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use Specflux_Marketing_Analytics\Utils\Permission_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Marks shared dashboards as opened before each warm run.
 */
class Rollup_Warm {

	/**
	 * Runs before the warm job itself (priority 10).
	 */
	const PRIORITY = 5;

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
	 * Hook the preparation.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'specflux_mac_warm_dashboards', array( $this, 'prepare' ), self::PRIORITY );
	}

	/**
	 * Note every shared dashboard as opened now.
	 *
	 * @return int How many dashboards were marked.
	 */
	public function prepare() {
		$marked = 0;
		$store  = new Dashboard_Store();

		foreach ( $this->links->shared_dashboard_ids() as $id ) {
			if ( null === $store->get( $id ) ) {
				continue;
			}

			$runner = $this->runner( $id );
			if ( $runner < 1 ) {
				continue;
			}

			update_post_meta( $id, Dashboard_Store::META_VIEWED, time() );
			update_post_meta( $id, Dashboard_Store::META_VIEWED_BY, $runner );
			++$marked;
		}

		return $marked;
	}

	/**
	 * The user the warm job runs the tiles as: whoever opened the dashboard last, or an administrator.
	 *
	 * @param int $dashboard_id Dashboard post ID.
	 * @return int User ID, or 0 when nobody may run tiles.
	 */
	private function runner( $dashboard_id ) {
		$last = (int) get_post_meta( $dashboard_id, Dashboard_Store::META_VIEWED_BY, true );
		if ( $last > 0 && Permission_Manager::can_access_plugin( $last ) ) {
			return $last;
		}

		foreach ( (array) get_users(
			array(
				'role'   => 'administrator',
				'number' => 5,
				'fields' => 'ID',
			)
		) as $admin ) {
			$admin_id = is_object( $admin ) ? (int) $admin->ID : (int) $admin;
			if ( $admin_id > 0 && Permission_Manager::can_access_plugin( $admin_id ) ) {
				return $admin_id;
			}
		}

		return 0;
	}
}
