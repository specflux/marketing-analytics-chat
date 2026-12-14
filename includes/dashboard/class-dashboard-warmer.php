<?php
/**
 * Hourly dashboard warm-up
 *
 * Once an hour, runs the tiles of dashboards opened in the last seven days whose cached
 * answer is no longer fresh, so the next visit finds numbers waiting. It shares the
 * AJAX loader's cache, so a tile warmed here is not run again on the page.
 *
 * Quota sizing (Google Analytics Data API v1, standard property). Source:
 * https://developers.google.com/analytics/devguides/reporting/data/v1/quotas (read 2026-12-12).
 *
 *   Tokens per property per day                 200,000
 *   Tokens per property per hour                 40,000
 *   Tokens per project per property per hour     14,000   (each request counts against this and the hourly property bucket)
 *   Concurrent requests per property                 10
 *   "most requests will charge 10 or fewer tokens"; the cost grows with rows, dimensions, metrics,
 *   filters, date range length and high-cardinality dimensions. Core, Realtime and Funnel each have their own buckets.
 *
 * The binding limit is the 14,000-token hourly bucket per project and property. The warm job is
 * capped at GA4_CALLS_PER_RUN (60) GA4 calls per run, counting a compared tile whose source needs
 * a second call for the previous period (compare = rerun) as two. A 20-tile dashboard is at most
 * 40 calls, so one full dashboard always fits. Assuming a pessimistic 25 tokens per call (2.5 times
 * the documented "10 or fewer"), a full run costs at most 1,500 tokens an hour: 10.7% of the 14,000
 * bucket, 3.75% of the 40,000 hourly property bucket and, run every hour, at most 36,000 tokens or
 * 18% of the 200,000 daily bucket. Calls run one at a time (1 concurrent request against a limit of 10),
 * and the run stops using GA4 for the rest of the hour the moment a call comes back with a quota error.
 * Tiles over the budget are skipped and picked up by the next run or when someone opens the dashboard.
 * Dashboards viewed most recently are warmed first.
 *
 * Other platforms: Clarity (10 requests a day) and PageSpeed (slow, rate-limited) are never warmed;
 * Search Console is capped at GSC_CALLS_PER_RUN and its 24 hour freshness means a tile runs about
 * once a day; everything else is a local read, limited only by MAX_TILES_PER_RUN and MAX_SECONDS.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use Specflux_Marketing_Analytics\Utils\Logger;
use Specflux_Marketing_Analytics\Utils\Permission_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Cron job that keeps recently viewed dashboards warm.
 */
class Dashboard_Warmer {

	/**
	 * Cron hook.
	 */
	const HOOK = 'specflux_mac_warm_dashboards';

	/**
	 * Dashboards viewed within this many seconds are warmed.
	 */
	const VIEW_WINDOW = WEEK_IN_SECONDS;

	/**
	 * GA4 ability calls one run may make.
	 */
	const GA4_CALLS_PER_RUN = 60;

	/**
	 * Search Console ability calls one run may make.
	 */
	const GSC_CALLS_PER_RUN = 40;

	/**
	 * Tiles one run may execute.
	 */
	const MAX_TILES_PER_RUN = 200;

	/**
	 * Seconds one run may take before it stops.
	 */
	const MAX_SECONDS = 45;

	/**
	 * Groups that are never warmed (the built-in list; add-ons extend it with the specflux_mac_warm_skip_groups filter).
	 */
	const SKIP_GROUPS = array( 'clarity', 'pagespeed' );

	/**
	 * Sources that spend GA4 and Search Console quota although their group says otherwise.
	 */
	const EXTRA_QUOTA = array(
		'content_performance'  => array( 'ga4', 'gsc' ),
		'top_content'          => array( 'ga4', 'gsc' ),
		'forms_leads_by_page'  => array( 'ga4', 'gsc' ),
	);

	/**
	 * Loader.
	 *
	 * @var Tile_Loader
	 */
	private $loader;

	/**
	 * Cache.
	 *
	 * @var Tile_Cache
	 */
	private $cache;

	/**
	 * Store.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param Dashboard_Store|null $store  Store.
	 * @param Tile_Loader|null     $loader Loader.
	 * @param Tile_Cache|null      $cache  Cache.
	 */
	public function __construct( ?Dashboard_Store $store = null, ?Tile_Loader $loader = null, ?Tile_Cache $cache = null ) {
		$this->store  = $store ?? new Dashboard_Store();
		$this->cache  = $cache ?? new Tile_Cache();
		$this->loader = $loader ?? new Tile_Loader( null, $this->cache );
	}

	/**
	 * Schedule the hourly event when it is missing.
	 *
	 * @return void
	 */
	public function sync_schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/**
	 * How many ability calls running a tile costs, per quota it spends.
	 *
	 * A compared tile whose source needs a second call for the previous period counts twice.
	 *
	 * @param array $definition Tile definition.
	 * @return array<string,int> Quota group => calls.
	 */
	public static function cost( array $definition ) {
		$source = Tile_Source_Registry::get( (string) ( $definition['source'] ?? '' ) );
		$id     = (string) ( $definition['source'] ?? '' );
		$group  = null === $source ? Tile_Service::GENERIC_SOURCE : $source['group'];
		$calls  = 1 + ( ( null !== $source && 'rerun' === $source['compare'] && ! empty( $definition['compare'] ) ) ? 1 : 0 );

		$groups = self::EXTRA_QUOTA[ $id ] ?? array( $group );
		$cost   = array();
		foreach ( $groups as $quota ) {
			$cost[ $quota ] = $calls;
		}

		return $cost;
	}

	/**
	 * Groups the hourly job never re-runs.
	 *
	 * Skipped groups are only left out of the background job: a tile still loads when someone opens the dashboard.
	 *
	 * @return string[]
	 */
	public static function skip_groups() {
		/**
		 * Filters the tile source groups the hourly warm-up job skips.
		 *
		 * Add the group of any tile source that costs the customer money per call, so a stale tile is
		 * refreshed only when someone opens the dashboard, never by the background job.
		 *
		 * @param string[] $groups Group slugs, `clarity` and `pagespeed` by default.
		 */
		$groups = apply_filters( 'specflux_mac_warm_skip_groups', self::SKIP_GROUPS );

		return is_array( $groups ) ? array_values( array_filter( array_map( 'strval', $groups ) ) ) : self::SKIP_GROUPS;
	}

	/**
	 * Warm the stale tiles of recently viewed dashboards.
	 *
	 * @return array Summary: warmed, fresh, skipped_group, skipped_budget, skipped_user, stopped.
	 */
	public function run() {
		$summary = array(
			'warmed'         => 0,
			'fresh'          => 0,
			'skipped_group'  => 0,
			'skipped_budget' => 0,
			'skipped_user'   => 0,
			'stopped'        => '',
		);

		$budget  = array(
			'ga4' => self::GA4_CALLS_PER_RUN,
			'gsc' => self::GSC_CALLS_PER_RUN,
		);
		$started = microtime( true );
		$done    = array();
		$skip    = self::skip_groups();

		// Cron has no signed-in user, and every ability checks the plugin capability: run as the person who opened the dashboard.
		$previous_user = get_current_user_id();

		foreach ( $this->store->recently_viewed( self::VIEW_WINDOW ) as $dashboard ) {
			if ( $dashboard['viewed_by'] <= 0 || ! Permission_Manager::can_access_plugin( $dashboard['viewed_by'] ) ) {
				++$summary['skipped_user'];
				continue;
			}
			wp_set_current_user( $dashboard['viewed_by'] );

			foreach ( $dashboard['layout']['tiles'] as $tile ) {
				// A formula is worked out from its inputs' cached answers; there is nothing to warm.
				if ( Formula_Tile::is_formula( $tile ) ) {
					continue;
				}

				$definition = $this->loader->definition( $dashboard['layout'], $tile );
				$key        = Tile_Cache::key( $definition );

				// Identical tiles (here or on another dashboard) are one run.
				if ( isset( $done[ $key ] ) ) {
					continue;
				}
				$done[ $key ] = true;

				$source = Tile_Source_Registry::get( $definition['source'] );
				if ( null !== $source && in_array( $source['group'], $skip, true ) ) {
					++$summary['skipped_group'];
					continue;
				}

				$entry = $this->cache->get( $key );
				if ( null !== $entry && $entry['fresh'] ) {
					++$summary['fresh'];
					continue;
				}

				if ( $summary['warmed'] >= self::MAX_TILES_PER_RUN || ( microtime( true ) - $started ) > self::MAX_SECONDS ) {
					$summary['stopped'] = 'limit';
					break 2;
				}

				$cost = self::cost( $definition );
				if ( ! $this->afford( $budget, $cost ) ) {
					++$summary['skipped_budget'];
					continue;
				}

				foreach ( $cost as $quota => $calls ) {
					if ( isset( $budget[ $quota ] ) ) {
						$budget[ $quota ] -= $calls;
					}
				}

				$result = $this->loader->load( $definition, false );
				++$summary['warmed'];

				// A quota error ends GA4 (or Search Console) use for the rest of this run.
				if ( $this->is_quota_error( $result['payload'] ?? null ) ) {
					foreach ( array_keys( $cost ) as $quota ) {
						if ( isset( $budget[ $quota ] ) ) {
							$budget[ $quota ]   = 0;
							$summary['stopped'] = $quota . '_quota';
						}
					}
					Logger::error( 'Dashboard warm-up stopped: a source reported that its quota is used up.' );
				}
			}
		}

		wp_set_current_user( $previous_user );

		return $summary;
	}

	/**
	 * Whether the remaining budgets cover a cost.
	 *
	 * @param array $budget Remaining calls per quota group (groups without a budget are unlimited).
	 * @param array $cost   Calls per quota group.
	 * @return bool
	 */
	private function afford( array $budget, array $cost ) {
		foreach ( $cost as $quota => $calls ) {
			if ( isset( $budget[ $quota ] ) && $budget[ $quota ] < $calls ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether an answer is an error about quota or rate limits (HTTP 429, RESOURCE_EXHAUSTED).
	 *
	 * @param mixed $payload Tile payload.
	 * @return bool
	 */
	private function is_quota_error( $payload ) {
		if ( ! is_array( $payload ) || Tile_Payload::STATE_ERROR !== ( $payload['state'] ?? '' ) ) {
			return false;
		}

		return (bool) preg_match( '/quota|429|rate.?limit|resource.?exhausted|too many requests/i', (string) ( $payload['message'] ?? '' ) . ' ' . (string) ( $payload['reason'] ?? '' ) );
	}
}
