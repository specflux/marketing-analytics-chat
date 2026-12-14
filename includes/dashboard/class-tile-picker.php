<?php
/**
 * Tile picker data
 *
 * What the "Add tile" dialog shows: every registered tile source grouped by
 * platform, with the groups that can run right now first and, for each group that
 * cannot, the reason why and where to fix it.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use Specflux_Marketing_Analytics\Admin\Dashboard_Data;
use Specflux_Marketing_Analytics\Credentials\Platform_Registry;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Builds the picker's group list.
 */
class Tile_Picker {

	/**
	 * Names for groups that are not in the platform registry while their plugin is inactive.
	 *
	 * @return array<string,string>
	 */
	private static function fallback_labels() {
		return array(
			'woocommerce' => 'WooCommerce',
			'forms'       => __( 'Form entries', 'specflux-marketing-analytics-chat' ),
			'givewp'      => 'GiveWP',
			'localstats'  => __( 'Site analytics', 'specflux-marketing-analytics-chat' ),
			'wpcontent'   => __( 'Site content', 'specflux-marketing-analytics-chat' ),
			'pagespeed'   => 'PageSpeed Insights',
			'bing'        => 'Bing Webmaster Tools',
			'matomo'      => 'Matomo',
			'gbp'         => 'Google Business Profile (Beta)',
		);
	}

	/**
	 * Grouped sources for the picker.
	 *
	 * @return array List of { id, label, available, reason, connect_url, sources: [ { id, label, description, shapes, available } ] }.
	 */
	public static function groups() {
		$groups = array();

		foreach ( Tile_Source_Registry::all() as $source ) {
			$id = $source['group'];
			if ( ! isset( $groups[ $id ] ) ) {
				$groups[ $id ] = array(
					'id'          => $id,
					'label'       => self::label( $id ),
					'available'   => false,
					'reason'      => '',
					'connect_url' => '',
					'sources'     => array(),
				);
			}

			$available = Tile_Source_Registry::is_available( $source );

			$groups[ $id ]['available']   = $groups[ $id ]['available'] || $available;
			$groups[ $id ]['sources'][] = array(
				'id'          => $source['id'],
				'label'       => $source['label'],
				'description' => $source['description'],
				'shapes'      => $source['shapes'],
				'available'   => $available,
			);
		}

		foreach ( $groups as $id => $group ) {
			if ( ! $group['available'] ) {
				$groups[ $id ] = array_merge( $group, self::why_missing( $id, $group['label'] ) );
			}
		}

		$groups = array_values( $groups );
		usort(
			$groups,
			static function ( $a, $b ) {
				return array( ! $a['available'], $a['label'] ) <=> array( ! $b['available'], $b['label'] );
			}
		);

		return $groups;
	}

	/**
	 * Display name of a group.
	 *
	 * @param string $group Group slug.
	 * @return string
	 */
	private static function label( $group ) {
		$label    = Tile_Source_Registry::group_label( $group );
		$fallback = self::fallback_labels();

		return ( $label === $group && isset( $fallback[ $group ] ) ) ? $fallback[ $group ] : $label;
	}

	/**
	 * Why a group has no tiles to offer, and where to fix it.
	 *
	 * @param string $group Group slug.
	 * @param string $label Group display name.
	 * @return array { reason, connect_url }
	 */
	private static function why_missing( $group, $label ) {
		if ( Platform_Registry::is_registered( $group ) ) {
			return array(
				/* translators: %s: a data source such as Google Analytics 4. */
				'reason'      => sprintf( __( 'Connect %s to add these tiles.', 'specflux-marketing-analytics-chat' ), $label ),
				'connect_url' => Dashboard_Data::connections_url( $group ),
			);
		}

		if ( 'cross_platform' === $group ) {
			return array(
				'reason'      => __( 'Connect at least one analytics source to add these tiles.', 'specflux-marketing-analytics-chat' ),
				'connect_url' => Dashboard_Data::connections_url(),
			);
		}

		return array(
			/* translators: %s: a plugin or data source such as WooCommerce. */
			'reason'      => sprintf( __( 'Needs %s, which is not active on this site.', 'specflux-marketing-analytics-chat' ), $label ),
			'connect_url' => '',
		);
	}
}
