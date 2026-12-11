<?php
/**
 * Tile cache
 *
 * Transient cache for tile payloads, keyed by a hash of everything that changes
 * the answer: source, shape, arguments, the resolved date range and the compare
 * flag. Two tiles (on any dashboard) that would ask for the same thing share one
 * entry, and so one ability call.
 *
 * Freshness lifetimes (the "TTL"), by source group, chosen to follow the
 * existing API client lifetimes and what each platform can answer cheaply:
 *
 *   clarity                1 h    Clarity's export API allows 10 requests a day.
 *   ga4                    30 min near real time but quota-limited.
 *   gsc                    24 h   Search Console data lags 2 to 3 days.
 *   woocommerce, edd       15 min orders change during the day; the reader is a local query.
 *   givewp, forms          15 min local database reads.
 *   localstats             15 min local database reads.
 *   wpcontent              1 h    content lists, joined with GA4 and Search Console figures.
 *   cross_platform         30 min bounded by the freshest source (GA4).
 *   matomo                 30 min the Matomo API archives on its own schedule.
 *   bing                   6 h    Bing Webmaster data is daily.
 *   gbp                    6 h    Business Profile figures are daily and Google publishes them a few days late.
 *   pagespeed              6 h    a Lighthouse run is slow and Google rate-limits it.
 *   generic (pinned)       15 min
 *   ga4_realtime_users     60 s   realtime must not share GA4's 30 minute lifetime.
 *
 * Errors are kept for 60 seconds so a broken source is not hit on every page view. "Not
 * connected", a permission refusal and PageSpeed's "queued, check back" answers are never stored. A stored entry
 * is kept for twice its lifetime so the page can show the last numbers (marked stale)
 * while a fresh answer loads; after that it is simply missing.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Read, write and rate-limit cached tile payloads.
 */
class Tile_Cache {

	/**
	 * Transient name prefix for payloads (the plugin-wide cache clear removes it).
	 */
	const PREFIX = 'specflux_mac_tile_';

	/**
	 * Transient name prefix for manual refresh markers.
	 */
	const RATE_PREFIX = 'specflux_mac_tilerl_';

	/**
	 * Seconds between manual refreshes of one tile.
	 */
	const RATE_WINDOW = 60;

	/**
	 * Seconds an error answer is kept.
	 */
	const ERROR_TTL = 60;

	/**
	 * Freshness lifetime by source group, in seconds.
	 */
	const TTL_BY_GROUP = array(
		'clarity'                => HOUR_IN_SECONDS,
		'ga4'                    => 30 * MINUTE_IN_SECONDS,
		'gsc'                    => DAY_IN_SECONDS,
		'woocommerce'            => 15 * MINUTE_IN_SECONDS,
		'easy-digital-downloads' => 15 * MINUTE_IN_SECONDS,
		'surecart'               => 15 * MINUTE_IN_SECONDS,
		'givewp'                 => 15 * MINUTE_IN_SECONDS,
		'forms'                  => 15 * MINUTE_IN_SECONDS,
		'localstats'             => 15 * MINUTE_IN_SECONDS,
		'wpcontent'              => HOUR_IN_SECONDS,
		'cross_platform'         => 30 * MINUTE_IN_SECONDS,
		'matomo'                 => 30 * MINUTE_IN_SECONDS,
		'bing'                   => 6 * HOUR_IN_SECONDS,
		'gbp'                    => 6 * HOUR_IN_SECONDS,
		'pagespeed'              => 6 * HOUR_IN_SECONDS,
	);

	/**
	 * Lifetime by source id, for the sources that must not follow their group.
	 */
	const TTL_BY_SOURCE = array(
		'ga4_realtime_users' => MINUTE_IN_SECONDS,
	);

	/**
	 * Lifetime when nothing else applies.
	 */
	const DEFAULT_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Cache key for a resolved tile definition (see Tile_Loader::definition()).
	 *
	 * @param array $tile Definition with source, shape, args, range{start,end}, compare and ability.
	 * @return string 32 hex characters.
	 */
	public static function key( array $tile ) {
		if ( Formula_Tile::is_formula( $tile ) ) {
			return Formula_Tile::key( $tile );
		}

		$source = Tile_Source_Registry::get( (string) ( $tile['source'] ?? '' ) );
		$rerun  = null !== $source && 'rerun' === $source['compare'];

		$material = array(
			'source'  => (string) ( $tile['source'] ?? '' ),
			'shape'   => (string) ( $tile['shape'] ?? '' ),
			'args'    => Dashboard_Layout::ksort_deep( is_array( $tile['args'] ?? null ) ? $tile['args'] : array() ),
			'ability' => Tile_Service::GENERIC_SOURCE === ( $tile['source'] ?? '' ) ? (string) ( $tile['ability'] ?? '' ) : '',
			// A range only matters when the ability takes start and end dates.
			'range'   => Tile_Loader::range_applied( $tile ) ? array( $tile['range']['start'] ?? '', $tile['range']['end'] ?? '' ) : null,
			// Only sources that need a second ability call for the previous period depend on the flag.
			'compare' => $rerun && ! empty( $tile['compare'] ),
		);

		return substr( hash( 'sha256', (string) wp_json_encode( $material ) ), 0, 32 );
	}

	/**
	 * Freshness lifetime for a tile, in seconds.
	 *
	 * @param array $tile Tile definition.
	 * @return int
	 */
	public static function ttl( array $tile ) {
		$id     = (string) ( $tile['source'] ?? '' );
		$source = Tile_Source_Registry::get( $id );
		$group  = null === $source ? '' : $source['group'];

		$ttl = self::TTL_BY_SOURCE[ $id ] ?? ( self::TTL_BY_GROUP[ $group ] ?? self::DEFAULT_TTL );

		/**
		 * Filter how long a dashboard tile's answer stays fresh.
		 *
		 * @param int    $ttl    Seconds.
		 * @param string $source Source id.
		 * @param array  $tile   Resolved tile definition.
		 */
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'specflux_mac_tile_ttl', $ttl, $id, $tile ) );
	}

	/**
	 * Whether an answer may be stored.
	 *
	 * @param array $payload Tile payload.
	 * @return bool
	 */
	public static function is_cacheable( array $payload ) {
		$state = $payload['state'] ?? '';

		if ( Tile_Payload::STATE_NOT_CONNECTED === $state ) {
			return false;
		}

		// An answer that depends on who asked (a permission refusal) must not be served to the next person.
		if ( Tile_Payload::STATE_ERROR === $state && 'ability_invalid_permissions' === ( $payload['reason'] ?? '' ) ) {
			return false;
		}

		// A queued PageSpeed run answers "check back in a minute": storing it would pin the placeholder.
		return ! ( Tile_Payload::STATE_NO_DATA === $state && 'pending' === ( $payload['reason'] ?? '' ) );
	}

	/**
	 * Stored entry for a key.
	 *
	 * @param string $key Cache key.
	 * @return array|null { payload, stored_at, fresh_until, fresh } or null when missing or expired.
	 */
	public function get( $key ) {
		$entry = get_transient( self::PREFIX . $key );
		if ( ! is_array( $entry ) || ! isset( $entry['payload'], $entry['stored_at'], $entry['fresh_until'] ) ) {
			return null;
		}

		$entry['fresh'] = time() < (int) $entry['fresh_until'];

		return $entry;
	}

	/**
	 * Store an answer (when it is cacheable).
	 *
	 * @param string $key     Cache key.
	 * @param array  $payload Tile payload.
	 * @param array  $tile    Tile definition (decides the lifetime).
	 * @return bool Whether it was stored.
	 */
	public function put( $key, array $payload, array $tile ) {
		if ( ! self::is_cacheable( $payload ) ) {
			return false;
		}

		$now      = time();
		$is_error = Tile_Payload::STATE_ERROR === ( $payload['state'] ?? '' );
		$ttl      = $is_error ? self::ERROR_TTL : self::ttl( $tile );

		return set_transient(
			self::PREFIX . $key,
			array(
				'payload'     => $payload,
				'stored_at'   => $now,
				'fresh_until' => $now + $ttl,
			),
			$is_error ? $ttl : 2 * $ttl
		);
	}

	/**
	 * Drop one entry.
	 *
	 * @param string $key Cache key.
	 * @return void
	 */
	public function forget( $key ) {
		delete_transient( self::PREFIX . $key );
	}

	/**
	 * Seconds until a tile may be refreshed by hand again; 0 means now.
	 *
	 * @param string $key Cache key.
	 * @return int
	 */
	public function retry_after( $key ) {
		$until = (int) get_transient( self::RATE_PREFIX . $key );

		return max( 0, $until - time() );
	}

	/**
	 * Start the one-minute window after a manual refresh.
	 *
	 * @param string $key Cache key.
	 * @return void
	 */
	public function mark_refreshed( $key ) {
		set_transient( self::RATE_PREFIX . $key, time() + self::RATE_WINDOW, self::RATE_WINDOW );
	}
}
