<?php
/**
 * Tile Source Registry
 *
 * Single source of truth for what a dashboard tile can show. Core sources
 * ship in Core_Tile_Sources; Pro, add-ons and other plugins register theirs
 * through the `specflux_mac_tile_sources` filter, exactly as core does.
 *
 * Labels are translated when the list is first built, so call all() on or after `init`, never earlier.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use Specflux_Marketing_Analytics\Credentials\Connection_Tester;
use Specflux_Marketing_Analytics\Credentials\Credential_Manager;
use Specflux_Marketing_Analytics\Credentials\Platform_Registry;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Registry of tile sources.
 *
 * Source entry keys:
 * - id           (string)        Unique, lowercase [a-z0-9_].
 * - label        (string)        What the tile is called in the picker.
 * - group        (string)        The platform slug it belongs to (a Platform_Registry slug, or a free-form slug such as `cross_platform`).
 * - ability      (string)        Ability name to run, for example `marketing-analytics/get-sales-by-source`. It must be annotated readonly.
 * - shapes       (string[])      Shapes the source can produce: any of kpi, trend, table, bar, funnel.
 * - default_args (array)         Arguments for the ability; tile arguments are merged over them.
 * - shape_args   (array)         Optional shape => arguments merged over default_args when that shape is chosen (a trend needs a `date` dimension, a kpi does not).
 * - available    (callable|null) `function (): bool`. False means "Not connected". Omitted: available when the ability is registered.
 * - compare      (string)        `native` (default: the result already carries the previous period) or `rerun` (the service runs the ability again for the previous period and passes that result as `$previous`).
 * - normalize    (callable)      `function ( $data, string $shape, $previous = null ): array`. `$data` is the decoded ability result (envelope removed). Returns a Tile_Payload payload or a typed state; it must never turn missing data into a zero.
 * - description  (string)        Optional one-line help for the picker.
 * - metric       (string)        Optional. The metric a single-figure source reads (for example `sessions` or `visitors`), so an add-on can match anomaly markers to a trend tile.
 */
class Tile_Source_Registry {

	/**
	 * Per-request cache of the filtered source list.
	 *
	 * @var array|null
	 */
	private static $sources = null;

	/**
	 * Get all valid sources
	 *
	 * @return array Map of id => entry.
	 */
	public static function all() {
		if ( null !== self::$sources ) {
			return self::$sources;
		}

		/**
		 * Filter the dashboard tile sources.
		 *
		 * Add an entry (see Tile_Source_Registry for its keys) to offer a new tile. Entries with a missing or
		 * invalid key are skipped. An entry that reuses a core id replaces the core source.
		 *
		 * @param array $sources List (or id-keyed map) of source entries.
		 */
		$filtered = apply_filters( 'specflux_mac_tile_sources', Core_Tile_Sources::all() );
		$filtered = is_array( $filtered ) ? $filtered : array();

		$sources = array();
		foreach ( $filtered as $key => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			if ( ! isset( $entry['id'] ) && is_string( $key ) ) {
				$entry['id'] = $key;
			}

			$clean = self::clean( $entry );
			if ( null !== $clean ) {
				$sources[ $clean['id'] ] = $clean;
			}
		}

		self::$sources = $sources;

		return self::$sources;
	}

	/**
	 * Get one source
	 *
	 * @param string $id Source id.
	 * @return array|null Entry, or null when no such source is registered.
	 */
	public static function get( $id ) {
		$sources = self::all();

		return ( is_string( $id ) && isset( $sources[ $id ] ) ) ? $sources[ $id ] : null;
	}

	/**
	 * Sources that run a given ability (for mapping a pinned chat answer to an adapter).
	 *
	 * @param string $ability Ability name.
	 * @return array List of entries.
	 */
	public static function for_ability( $ability ) {
		return array_values(
			array_filter(
				self::all(),
				static function ( $source ) use ( $ability ) {
					return $source['ability'] === $ability;
				}
			)
		);
	}

	/**
	 * Whether a source can run right now.
	 *
	 * @param array $source Source entry.
	 * @return bool
	 */
	public static function is_available( array $source ) {
		if ( null === $source['available'] ) {
			return null !== self::find_ability( $source['ability'] );
		}

		return (bool) call_user_func( $source['available'] );
	}

	/**
	 * Look an ability up without triggering core's "ability not found" notice.
	 *
	 * Abilities in this plugin are only registered while their platform is connected, so an
	 * unregistered name is the normal case and must not be logged as a mistake.
	 *
	 * @param string $name Ability name.
	 * @return object|null WP_Ability, or null when it is not registered or the Abilities API is missing.
	 */
	public static function find_ability( $name ) {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return null;
		}

		if ( function_exists( 'wp_has_ability' ) && ! wp_has_ability( $name ) ) {
			return null;
		}

		$ability = wp_get_ability( $name );

		return is_object( $ability ) ? $ability : null;
	}

	/**
	 * Human-readable name of a source group.
	 *
	 * Add-ons name their own groups through the `specflux_mac_tile_group_labels` filter, so a group
	 * that is not a Platform_Registry slug does not show its raw slug.
	 *
	 * @param string $group Group slug.
	 * @return string
	 */
	public static function group_label( $group ) {
		$group = (string) $group;

		/**
		 * Filter the display names of tile source groups.
		 *
		 * Used wherever a group is named: the picker and the "Connect X to show this tile" copy.
		 *
		 * @param array<string,string> $labels Map of group slug => label (empty by default).
		 */
		$custom = apply_filters( 'specflux_mac_tile_group_labels', array() );
		if ( is_array( $custom ) && isset( $custom[ $group ] ) && is_string( $custom[ $group ] ) && '' !== trim( $custom[ $group ] ) ) {
			return trim( $custom[ $group ] );
		}

		$platform = Platform_Registry::get( $group );
		if ( null !== $platform ) {
			return (string) $platform['label'];
		}

		switch ( $group ) {
			case 'cross_platform':
				return __( 'Across platforms', 'specflux-marketing-analytics-chat' );
			case 'easy-digital-downloads':
				return __( 'Easy Digital Downloads sales', 'specflux-marketing-analytics-chat' );
			case 'surecart':
				return __( 'SureCart sales (Beta)', 'specflux-marketing-analytics-chat' );
			default:
				return $group;
		}
	}

	/**
	 * Whether a platform has what it needs to answer, without a live API call.
	 *
	 * Mirrors the connection rules the chat's system prompt uses: platforms that need no
	 * credentials are connected when registered (the registry only lists them when their
	 * plugin is active), key and sign-in platforms need stored credentials, and a saved API
	 * key the service last rejected does not count.
	 *
	 * This is the one connection rule for the whole plugin: the Dashboard's Connections card, the
	 * header count, the Connections sidebar and tile availability all read it.
	 *
	 * @param string                  $slug        Platform slug.
	 * @param Credential_Manager|null $credentials Credential manager (defaults to the real one).
	 * @return bool
	 */
	public static function platform_connected( $slug, $credentials = null ) {
		$definition = Platform_Registry::get( $slug );
		if ( null === $definition ) {
			return false;
		}

		if ( 'none' === $definition['auth'] ) {
			return true;
		}

		if ( 'api_key' === $definition['auth'] && array() === array_diff( $definition['fields'], $definition['optional_fields'] ) ) {
			return true;
		}

		$credentials = $credentials ?? new Credential_Manager();
		if ( ! $credentials->has_credentials( $slug ) ) {
			return false;
		}

		$last = 'api_key' === $definition['auth'] ? Connection_Tester::get_last_result( $slug ) : null;

		return null === $last || ! empty( $last['success'] );
	}

	/**
	 * Drop the per-request cache (for tests and late registrations).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$sources = null;
	}

	/**
	 * Validate one entry and fill in defaults.
	 *
	 * @param array $entry Raw entry.
	 * @return array|null Clean entry, or null when it is unusable.
	 */
	private static function clean( array $entry ) {
		$id = $entry['id'] ?? null;
		if ( ! is_string( $id ) || ! preg_match( '/^[a-z0-9_]+$/', $id ) ) {
			return null;
		}

		foreach ( array( 'label', 'group', 'ability' ) as $key ) {
			if ( empty( $entry[ $key ] ) || ! is_string( $entry[ $key ] ) ) {
				return null;
			}
		}

		if ( ! is_callable( $entry['normalize'] ?? null ) ) {
			return null;
		}

		if ( isset( $entry['available'] ) && ! is_callable( $entry['available'] ) ) {
			return null;
		}

		$shapes = array_values( array_intersect( (array) ( $entry['shapes'] ?? array() ), Tile_Payload::SHAPES ) );
		if ( empty( $shapes ) ) {
			return null;
		}

		return array(
			'id'           => $id,
			'label'        => $entry['label'],
			'group'        => $entry['group'],
			'ability'      => $entry['ability'],
			'shapes'       => $shapes,
			'default_args' => is_array( $entry['default_args'] ?? null ) ? $entry['default_args'] : array(),
			'shape_args'   => is_array( $entry['shape_args'] ?? null ) ? $entry['shape_args'] : array(),
			'available'    => $entry['available'] ?? null,
			'compare'      => 'rerun' === ( $entry['compare'] ?? 'native' ) ? 'rerun' : 'native',
			'normalize'    => $entry['normalize'],
			'description'  => isset( $entry['description'] ) ? (string) $entry['description'] : '',
			'metric'       => isset( $entry['metric'] ) && is_string( $entry['metric'] ) ? $entry['metric'] : '',
		);
	}
}
