<?php
/**
 * Dashboard page view model
 *
 * Decides which dashboard the Dashboard screen shows and what the browser needs to
 * draw it. Building this never runs an ability: tile answers come from the cache
 * (Tile_Loader::peek()) and the browser fetches the missing ones afterwards.
 *
 * Until templates land, "Classic overview" is a built-in entry that always exists
 * and shows the fixed dashboard this plugin has always had, so nobody loses it when
 * they create their first dashboard.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Resolves the active dashboard and its tile state for the page.
 */
class Dashboard_Page {

	/**
	 * The built-in fixed dashboard's id in the switcher and the URL.
	 */
	const CLASSIC = 'classic';

	/**
	 * User meta remembering the dashboard a user last opened.
	 */
	const USER_META = 'specflux_mac_active_dashboard';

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
	 * Constructor.
	 *
	 * @param Dashboard_Store|null $store  Store.
	 * @param Tile_Loader|null     $loader Loader.
	 */
	public function __construct( ?Dashboard_Store $store = null, ?Tile_Loader $loader = null ) {
		$this->store  = $store ?? new Dashboard_Store();
		$this->loader = $loader ?? new Tile_Loader();
	}

	/**
	 * What to show.
	 *
	 * @param mixed $requested Dashboard id or `classic` from the URL, or null.
	 * @param int   $user_id   Current user.
	 * @return array { dashboards, active (int id, 0 for classic), classic (bool), title, layout, tiles, state }
	 */
	public function context( $requested, $user_id ) {
		$dashboards = $this->store->all();
		$ids        = array_column( $dashboards, 'id' );
		$active     = null;

		if ( self::CLASSIC === $requested ) {
			$active = 0;
		} elseif ( null !== $requested && in_array( (int) $requested, $ids, true ) ) {
			$active = (int) $requested;
		}

		if ( null !== $active ) {
			update_user_meta( $user_id, self::USER_META, 0 === $active ? self::CLASSIC : $active );
		} else {
			$remembered = get_user_meta( $user_id, self::USER_META, true );
			if ( self::CLASSIC === $remembered ) {
				$active = 0;
			} elseif ( in_array( (int) $remembered, $ids, true ) ) {
				$active = (int) $remembered;
			} else {
				$active = empty( $ids ) ? 0 : $ids[0];
			}
		}

		$context = array(
			'dashboards' => $dashboards,
			'active'     => $active,
			'classic'    => 0 === $active,
			'title'      => '',
			'layout'     => Dashboard_Layout::defaults(),
			'tiles'      => array(),
			'state'      => array(),
		);

		if ( 0 === $active ) {
			return $context;
		}

		$dashboard = $this->store->get( $active );
		if ( null === $dashboard ) {
			$context['active']  = 0;
			$context['classic'] = true;

			return $context;
		}

		$this->store->touch_viewed( $active );

		$context['title']  = $dashboard['title'];
		$context['layout'] = $dashboard['layout'];
		$context['tiles']  = $this->tiles( $dashboard['layout'] );
		$context['state']  = $this->state( $dashboard['layout'] );

		return $context;
	}

	/**
	 * Tiles for the browser: the stored fields plus the label to show.
	 *
	 * @param array $layout Layout.
	 * @return array
	 */
	public function tiles( array $layout ) {
		$out = array();

		foreach ( $layout['tiles'] as $tile ) {
			$source = Tile_Source_Registry::get( (string) $tile['source'] );
			$label  = '' !== (string) ( $tile['title'] ?? '' ) ? $tile['title'] : ( null === $source ? ( Tile_Service::GENERIC_SOURCE === $tile['source'] ? __( 'Pinned answer', 'specflux-marketing-analytics-chat' ) : $tile['source'] ) : $source['label'] );

			if ( empty( $tile['args'] ) ) {
				$tile['args'] = new \stdClass();
			}

			$out[] = array_merge(
				$tile,
				array(
					'label' => $label,
					'group' => null === $source ? '' : $source['group'],
				)
			);
		}

		return $out;
	}

	/**
	 * Cache state of every tile of a layout: tile id => { key, status, payload?, age?, range_label, range_applied }.
	 *
	 * @param array $layout Layout.
	 * @return array
	 */
	public function state( array $layout ) {
		$state = array();

		foreach ( $layout['tiles'] as $tile ) {
			$state[ $tile['id'] ] = $this->loader->peek( $this->loader->definition( $layout, $tile ) );
		}

		return $state;
	}
}
