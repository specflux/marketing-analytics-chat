<?php
/**
 * Core tile sources
 *
 * One adapter per way a free ability can be shown as a tile. Abilities that do
 * not fit a tile shape (recordings, per-page SEO text, markdown reports, the
 * compare-periods report) have no adapter on purpose; a pinned answer from one
 * of those falls back to Generic_Tile_Normalizer. See
 * `.scratch/dashboard-builder/research/ability-shapes.md` for the output shape
 * each adapter reads and whether it was observed or read from code.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use Specflux_Marketing_Analytics\API_Clients\GBP_Client;
use Specflux_Marketing_Analytics\Commerce\Edd_Sales_Reader;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Definitions of the sources the free plugin ships.
 */
class Core_Tile_Sources {

	/**
	 * Default look-back for sources that take a relative range.
	 */
	const DEFAULT_RANGE = '28daysAgo';

	/**
	 * All core source entries.
	 *
	 * @return array List of source entries (see Tile_Source_Registry for the keys).
	 */
	public static function all() {
		return array_merge(
			self::ga4(),
			self::gsc(),
			self::clarity(),
			self::cross_platform(),
			self::bing(),
			self::gbp(),
			self::matomo(),
			self::pagespeed(),
			self::content(),
			self::forms(),
			self::givewp(),
			self::local_analytics(),
			self::store( 'woo', 'woocommerce', 'woocommerce' ),
			self::store( 'edd', 'easy-digital-downloads', 'easy-digital-downloads' ),
			self::store( 'surecart', 'surecart', 'surecart' )
		);
	}

	/**
	 * Build an entry.
	 *
	 * @param string   $id        Source id.
	 * @param string   $label     Label.
	 * @param string   $group     Group (platform slug).
	 * @param string   $ability   Ability name.
	 * @param string[] $shapes    Allowed shapes.
	 * @param callable $normalize Normalizer.
	 * @param array    $extra     Further entry keys (default_args, shape_args, available, compare).
	 * @return array
	 */
	private static function entry( $id, $label, $group, $ability, array $shapes, $normalize, array $extra = array() ) {
		return array_merge(
			array(
				'id'        => $id,
				'label'     => $label,
				'group'     => $group,
				'ability'   => 'marketing-analytics/' . $ability,
				'shapes'    => $shapes,
				'normalize' => $normalize,
			),
			$extra
		);
	}

	/**
	 * Availability callback: the platform is connected.
	 *
	 * @param string $platform Platform slug.
	 * @return \Closure
	 */
	private static function connected( $platform ) {
		return static function () use ( $platform ) {
			return Tile_Source_Registry::platform_connected( $platform );
		};
	}

	/**
	 * Say how many orders carry a recorded source: all, none or some.
	 *
	 * @param int $tracked Orders with a recorded source.
	 * @param int $total   All paid orders.
	 * @return string Empty when there are no orders.
	 */
	public static function attribution_note( $tracked, $total ) {
		$total   = max( 0, (int) $total );
		$tracked = max( 0, min( $total, (int) $tracked ) );

		if ( 0 === $total ) {
			return '';
		}

		if ( $tracked === $total ) {
			if ( 1 === $total ) {
				return __( 'The only order has a recorded source.', 'specflux-marketing-analytics-chat' );
			}

			return sprintf(
				/* translators: %d: number of orders, all of which have a recorded source. */
				__( 'All %d orders have a recorded source.', 'specflux-marketing-analytics-chat' ),
				$total
			);
		}

		if ( 0 === $tracked ) {
			if ( 1 === $total ) {
				return __( 'The only order has no recorded source and shows as Not tracked.', 'specflux-marketing-analytics-chat' );
			}

			return sprintf(
				/* translators: %d: number of orders, none of which has a recorded source. */
				__( 'None of the %d orders has a recorded source; they all show as Not tracked.', 'specflux-marketing-analytics-chat' ),
				$total
			);
		}

		return sprintf(
			/* translators: 1: orders with a recorded source, 2: all paid orders, 3: orders without one. */
			__( '%1$d of %2$d orders have a recorded source; the other %3$d show as Not tracked.', 'specflux-marketing-analytics-chat' ),
			$tracked,
			$total,
			$total - $tracked
		);
	}

	/**
	 * A table column.
	 *
	 * @param string $key   Row key.
	 * @param string $label Label.
	 * @param string $type  One of Tile_Payload::COLUMN_TYPES.
	 * @return array
	 */
	private static function col( $key, $label, $type = 'text' ) {
		return array(
			'key'   => $key,
			'label' => $label,
			'type'  => $type,
		);
	}

	/**
	 * Rows of `$data[ $key ]`, or an empty list.
	 *
	 * @param array  $data Decoded result.
	 * @param string $key  Key of the list.
	 * @return array
	 */
	private static function list_at( array $data, $key ) {
		return isset( $data[ $key ] ) && is_array( $data[ $key ] ) ? array_values( $data[ $key ] ) : array();
	}

	/**
	 * Sort rows by a numeric key, highest first; rows without a number go last.
	 *
	 * @param array  $rows Rows.
	 * @param string $key  Key.
	 * @return array
	 */
	private static function sort_desc( array $rows, $key ) {
		usort(
			$rows,
			static function ( $a, $b ) use ( $key ) {
				return (float) ( $b[ $key ] ?? -INF ) <=> (float) ( $a[ $key ] ?? -INF );
			}
		);

		return $rows;
	}

	/**
	 * A kpi-only normalizer that reads one figure.
	 *
	 * @param \Closure $extract `function ( array $data ): ?array` returning {value, unit?, previous?, series?}.
	 * @param string   $unit    Default unit.
	 * @return \Closure
	 */
	private static function kpi_only( \Closure $extract, $unit = '' ) {
		return Tile_Normalizers::make(
			array(
				'kpi'  => $extract,
				'unit' => $unit,
			)
		);
	}

	// -------------------------------------------------------------------------
	// Google Analytics 4 (get-ga4-metrics and friends). From code, not observed.
	// -------------------------------------------------------------------------

	/**
	 * GA4 sources.
	 *
	 * @return array
	 */
	private static function ga4() {
		$available = self::connected( 'ga4' );
		$sources   = array();

		// Single-figure metrics: a kpi (no dimension) or a trend (by date).
		$metrics = array(
			array( 'ga4_sessions', __( 'Sessions', 'specflux-marketing-analytics-chat' ), 'sessions', '', false ),
			array( 'ga4_users', __( 'Active users', 'specflux-marketing-analytics-chat' ), 'activeUsers', '', false ),
			array( 'ga4_pageviews', __( 'Page views', 'specflux-marketing-analytics-chat' ), 'screenPageViews', '', false ),
			array( 'ga4_engagement_rate', __( 'Engagement rate', 'specflux-marketing-analytics-chat' ), 'engagementRate', '%', true ),
			array( 'ga4_bounce_rate', __( 'Bounce rate', 'specflux-marketing-analytics-chat' ), 'bounceRate', '%', true ),
			array( 'ga4_key_events', __( 'Key events', 'specflux-marketing-analytics-chat' ), 'keyEvents', '', false ),
			array( 'ga4_revenue', __( 'Revenue (Google Analytics 4)', 'specflux-marketing-analytics-chat' ), 'totalRevenue', '', false ),
		);

		foreach ( $metrics as $m ) {
			list( $id, $label, $metric, $unit, $is_rate ) = $m;
			$scale = static function ( $raw ) use ( $is_rate ) {
				return $is_rate ? Tile_Normalizers::percent( $raw ) : Tile_Normalizers::num( $raw );
			};

			$sources[] = self::entry(
				$id,
				$label,
				'ga4',
				'get-ga4-metrics',
				array( Tile_Payload::SHAPE_KPI, Tile_Payload::SHAPE_TREND ),
				Tile_Normalizers::make(
					array(
						'unit'    => $unit,
						'date'    => 'date',
						'value'   => 'value',
						'date_fn' => static function ( $date ) {
							return Tile_Normalizers::ga4_date( $date );
						},
						'kpi'     => static function ( $data ) use ( $metric, $scale ) {
							$raw = $data['rows'][0][ $metric ] ?? ( $data['totals'][ $metric ] ?? null );

							return array( 'value' => $scale( $raw ) );
						},
						'rows'    => static function ( $data ) use ( $metric, $scale ) {
							$rows = array();
							foreach ( self::list_at( $data, 'rows' ) as $row ) {
								$rows[] = array(
									'date'  => $row['date'] ?? '',
									'value' => $scale( $row[ $metric ] ?? null ),
								);
							}

							return $rows;
						},
					)
				),
				array(
					'default_args' => array(
						'metrics'    => array( $metric ),
						'date_range' => self::DEFAULT_RANGE,
					),
					'shape_args'   => array( Tile_Payload::SHAPE_TREND => array( 'dimensions' => array( 'date' ) ) ),
					'metric'       => $metric,
					'available'    => $available,
					'compare'      => 'rerun',
				)
			);
		}

		// Breakdowns: one dimension against one metric, as a bar or a table.
		$breakdowns = array(
			array( 'ga4_sessions_by_channel', __( 'Sessions by channel', 'specflux-marketing-analytics-chat' ), 'sessionDefaultChannelGroup', 'sessions', __( 'Channel', 'specflux-marketing-analytics-chat' ), __( 'Sessions', 'specflux-marketing-analytics-chat' ) ),
			array( 'ga4_sessions_by_device', __( 'Sessions by device', 'specflux-marketing-analytics-chat' ), 'deviceCategory', 'sessions', __( 'Device', 'specflux-marketing-analytics-chat' ), __( 'Sessions', 'specflux-marketing-analytics-chat' ) ),
			array( 'ga4_sessions_by_country', __( 'Sessions by country', 'specflux-marketing-analytics-chat' ), 'country', 'sessions', __( 'Country', 'specflux-marketing-analytics-chat' ), __( 'Sessions', 'specflux-marketing-analytics-chat' ) ),
			array( 'ga4_top_pages', __( 'Top pages by views', 'specflux-marketing-analytics-chat' ), 'pagePath', 'screenPageViews', __( 'Page', 'specflux-marketing-analytics-chat' ), __( 'Views', 'specflux-marketing-analytics-chat' ) ),
		);

		foreach ( $breakdowns as $b ) {
			list( $id, $label, $dimension, $metric, $dim_label, $metric_label ) = $b;

			$sources[] = self::entry(
				$id,
				$label,
				'ga4',
				'get-ga4-metrics',
				array( Tile_Payload::SHAPE_BAR, Tile_Payload::SHAPE_TABLE ),
				self::pairs_normalizer( 'rows', $dimension, $metric, $dim_label, $metric_label ),
				array(
					// GA4 is not asked for an order, so ask for plenty and sort here before the tile keeps the top rows.
					'default_args' => array(
						'metrics'    => array( $metric ),
						'dimensions' => array( $dimension ),
						'date_range' => self::DEFAULT_RANGE,
						'limit'      => 250,
					),
					'available'    => $available,
				)
			);
		}

		$sources[] = self::entry(
			'ga4_top_events',
			__( 'Top events', 'specflux-marketing-analytics-chat' ),
			'ga4',
			'get-ga4-events',
			array( Tile_Payload::SHAPE_BAR, Tile_Payload::SHAPE_TABLE ),
			self::pairs_normalizer( 'rows', 'eventName', 'eventCount', __( 'Event', 'specflux-marketing-analytics-chat' ), __( 'Count', 'specflux-marketing-analytics-chat' ) ),
			array(
				'default_args' => array(
					'date_range' => self::DEFAULT_RANGE,
					'limit'      => 250,
				),
				'available'    => $available,
			)
		);

		$sources[] = self::entry(
			'ga4_traffic_sources',
			__( 'Traffic sources', 'specflux-marketing-analytics-chat' ),
			'ga4',
			'get-traffic-sources',
			array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
			Tile_Normalizers::make(
				array(
					'label'   => 'label',
					'value'   => 'sessions',
					'columns' => array(
						self::col( 'source', __( 'Source', 'specflux-marketing-analytics-chat' ) ),
						self::col( 'medium', __( 'Medium', 'specflux-marketing-analytics-chat' ) ),
						self::col( 'campaign', __( 'Campaign', 'specflux-marketing-analytics-chat' ) ),
						self::col( 'sessions', __( 'Sessions', 'specflux-marketing-analytics-chat' ), 'number' ),
						self::col( 'users', __( 'Users', 'specflux-marketing-analytics-chat' ), 'number' ),
					),
					'rows'    => static function ( $data ) {
						$rows = array();
						foreach ( self::list_at( $data, 'rows' ) as $row ) {
							$source   = (string) ( $row['sessionSource'] ?? '' );
							$medium   = (string) ( $row['sessionMedium'] ?? '' );
							$rows[] = array(
								'label'    => trim( $source . ' / ' . $medium, ' /' ),
								'source'   => $source,
								'medium'   => $medium,
								'campaign' => (string) ( $row['sessionCampaignName'] ?? '' ),
								'sessions' => Tile_Normalizers::num( $row['sessions'] ?? null ),
								'users'    => Tile_Normalizers::num( $row['activeUsers'] ?? null ),
							);
						}

						return self::sort_desc( $rows, 'sessions' );
					},
				)
			),
			array(
				'default_args' => array(
					'date_range' => self::DEFAULT_RANGE,
					'limit'      => 250,
				),
				'available'    => $available,
			)
		);

		$sources[] = self::entry(
			'ga4_realtime_users',
			__( 'Active users right now', 'specflux-marketing-analytics-chat' ),
			'ga4',
			'get-ga4-realtime',
			array( Tile_Payload::SHAPE_KPI ),
			self::kpi_only(
				static function ( $data ) {
					return array( 'value' => $data['rows'][0]['activeUsers'] ?? ( $data['totals']['activeUsers'] ?? null ) );
				}
			),
			array(
				'default_args' => array( 'metrics' => array( 'activeUsers' ) ),
				'available'    => $available,
			)
		);

		return $sources;
	}

	/**
	 * A bar/table normalizer over a list of {dimension, metric} rows, biggest first.
	 *
	 * @param string $list_key     Key holding the rows.
	 * @param string $dimension    Row key of the label.
	 * @param string $metric       Row key of the figure.
	 * @param string $dim_label    Table heading for the label.
	 * @param string $metric_label Table heading for the figure.
	 * @return \Closure
	 */
	private static function pairs_normalizer( $list_key, $dimension, $metric, $dim_label, $metric_label ) {
		return Tile_Normalizers::make(
			array(
				'label'   => 'label',
				'value'   => 'value',
				'columns' => array(
					self::col( 'label', $dim_label ),
					self::col( 'value', $metric_label, 'number' ),
				),
				'rows'    => static function ( $data ) use ( $list_key, $dimension, $metric ) {
					$rows = array();
					foreach ( self::list_at( $data, $list_key ) as $row ) {
						$rows[] = array(
							'label' => (string) ( $row[ $dimension ] ?? '' ),
							'value' => Tile_Normalizers::num( $row[ $metric ] ?? null ),
						);
					}

					return self::sort_desc( $rows, 'value' );
				},
			)
		);
	}

	// -------------------------------------------------------------------------
	// Google Search Console. From code, not observed.
	// -------------------------------------------------------------------------

	/**
	 * Search Console sources.
	 *
	 * The ability only accepts query, page, country, device and searchAppearance as dimensions, so
	 * there is no daily series and therefore no trend shape.
	 *
	 * @return array
	 */
	private static function gsc() {
		$available = self::connected( 'gsc' );
		$sources   = array();

		$metrics = array(
			array( 'gsc_clicks', __( 'Search clicks', 'specflux-marketing-analytics-chat' ), 'clicks', '', false, 0 ),
			array( 'gsc_impressions', __( 'Search impressions', 'specflux-marketing-analytics-chat' ), 'impressions', '', false, 0 ),
			array( 'gsc_ctr', __( 'Search click-through rate', 'specflux-marketing-analytics-chat' ), 'ctr', '%', true, 0 ),
			array( 'gsc_position', __( 'Average search position', 'specflux-marketing-analytics-chat' ), 'position', '', false, 1 ),
		);

		foreach ( $metrics as $m ) {
			list( $id, $label, $metric, $unit, $is_rate, $decimals ) = $m;

			$sources[] = self::entry(
				$id,
				$label,
				'gsc',
				'get-search-performance',
				array( Tile_Payload::SHAPE_KPI ),
				self::kpi_only(
					static function ( $data ) use ( $metric, $is_rate, $decimals ) {
						$raw = $data['rows'][0][ $metric ] ?? null;
						if ( $is_rate ) {
							return array( 'value' => Tile_Normalizers::percent( $raw ) );
						}
						return array( 'value' => Tile_Normalizers::rounded( $raw, $decimals ) );
					},
					$unit
				),
				array(
					'default_args' => array( 'date_range' => self::DEFAULT_RANGE ),
					'available'    => $available,
					'compare'      => 'rerun',
				)
			);
		}

		$rows_of = static function ( $data ) {
			$rows = array();
			foreach ( self::list_at( $data, 'rows' ) as $row ) {
				$rows[] = array(
					'key'         => (string) ( $row['key'] ?? ( $row['keys'][0] ?? '' ) ),
					'clicks'      => Tile_Normalizers::num( $row['clicks'] ?? null ),
					'impressions' => Tile_Normalizers::num( $row['impressions'] ?? null ),
					'ctr'         => Tile_Normalizers::percent( $row['ctr'] ?? null ),
					'position'    => Tile_Normalizers::rounded( $row['position'] ?? null, 1 ),
				);
			}

			return self::sort_desc( $rows, 'clicks' );
		};

		$lists = array(
			array( 'gsc_top_queries', __( 'Top search queries', 'specflux-marketing-analytics-chat' ), 'get-top-queries', __( 'Query', 'specflux-marketing-analytics-chat' ), array( 'limit' => 25 ) ),
			array(
				'gsc_top_pages',
				__( 'Top search pages', 'specflux-marketing-analytics-chat' ),
				'get-search-performance',
				__( 'Page', 'specflux-marketing-analytics-chat' ),
				array(
					'dimensions' => array( 'page' ),
					'limit'      => 25,
				),
			),
		);

		foreach ( $lists as $l ) {
			list( $id, $label, $ability, $key_label, $args ) = $l;

			$sources[] = self::entry(
				$id,
				$label,
				'gsc',
				$ability,
				array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
				Tile_Normalizers::make(
					array(
						'label'   => 'key',
						'value'   => 'clicks',
						'rows'    => $rows_of,
						'columns' => array(
							self::col( 'key', $key_label ),
							self::col( 'clicks', __( 'Clicks', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'impressions', __( 'Impressions', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'ctr', __( 'CTR', 'specflux-marketing-analytics-chat' ), 'percent' ),
							self::col( 'position', __( 'Position', 'specflux-marketing-analytics-chat' ), 'number' ),
						),
					)
				),
				array(
					'default_args' => array_merge( array( 'date_range' => self::DEFAULT_RANGE ), $args ),
					'available'    => $available,
				)
			);
		}

		$sources[] = self::entry(
			'gsc_sitemaps',
			__( 'Submitted sitemaps', 'specflux-marketing-analytics-chat' ),
			'gsc',
			'get-indexing-status',
			array( Tile_Payload::SHAPE_TABLE ),
			Tile_Normalizers::make(
				array(
					'columns' => array(
						self::col( 'path', __( 'Sitemap', 'specflux-marketing-analytics-chat' ) ),
						self::col( 'last_submitted', __( 'Last submitted', 'specflux-marketing-analytics-chat' ), 'date' ),
						self::col( 'warnings', __( 'Warnings', 'specflux-marketing-analytics-chat' ), 'number' ),
						self::col( 'errors', __( 'Errors', 'specflux-marketing-analytics-chat' ), 'number' ),
					),
					'rows'    => static function ( $data ) {
						$rows = array();
						foreach ( array_values( $data ) as $row ) {
							if ( ! is_array( $row ) ) {
								continue;
							}
							$rows[] = array(
								'path'           => (string) ( $row['path'] ?? '' ),
								'last_submitted' => isset( $row['last_submitted'] ) ? substr( (string) $row['last_submitted'], 0, 10 ) : null,
								'warnings'       => Tile_Normalizers::num( $row['warnings'] ?? null ),
								'errors'         => Tile_Normalizers::num( $row['errors'] ?? null ),
							);
						}

						return $rows;
					},
				)
			),
			array( 'available' => $available )
		);

		return $sources;
	}

	// -------------------------------------------------------------------------
	// Microsoft Clarity (get-clarity-insights, last 1 to 3 days only). From code, not observed.
	// -------------------------------------------------------------------------

	/**
	 * Clarity sources.
	 *
	 * @return array
	 */
	private static function clarity() {
		$available = self::connected( 'clarity' );
		$sources   = array();

		// Look up one metric's first information object in a Clarity response.
		$info = static function ( $data, $metric_name ) {
			foreach ( is_array( $data ) ? $data : array() as $item ) {
				if ( is_array( $item ) && ( $item['metricName'] ?? '' ) === $metric_name ) {
					return is_array( $item['information'][0] ?? null ) ? $item['information'][0] : array();
				}
			}

			return array();
		};

		$kpis = array(
			array( 'clarity_sessions', __( 'Sessions (Clarity)', 'specflux-marketing-analytics-chat' ), 'Traffic', 'totalSessionCount', '' ),
			array( 'clarity_users', __( 'Users (Clarity)', 'specflux-marketing-analytics-chat' ), 'Traffic', 'distinctUserCount', '' ),
			array( 'clarity_pages_per_session', __( 'Pages per session (Clarity)', 'specflux-marketing-analytics-chat' ), 'Traffic', 'pagesPerSessionPercentage', '' ),
			array( 'clarity_scroll_depth', __( 'Average scroll depth', 'specflux-marketing-analytics-chat' ), 'ScrollDepth', 'averageScrollDepth', '%' ),
			array( 'clarity_rage_clicks', __( 'Sessions with rage clicks', 'specflux-marketing-analytics-chat' ), 'RageClickCount', 'sessionsWithMetricPercentage', '%' ),
			array( 'clarity_dead_clicks', __( 'Sessions with dead clicks', 'specflux-marketing-analytics-chat' ), 'DeadClickCount', 'sessionsWithMetricPercentage', '%' ),
			array( 'clarity_quickbacks', __( 'Sessions with quick-backs', 'specflux-marketing-analytics-chat' ), 'QuickbackClick', 'sessionsWithMetricPercentage', '%' ),
		);

		foreach ( $kpis as $k ) {
			list( $id, $label, $metric_name, $field, $unit ) = $k;

			$sources[] = self::entry(
				$id,
				$label,
				'clarity',
				'get-clarity-insights',
				array( Tile_Payload::SHAPE_KPI ),
				self::kpi_only(
					static function ( $data ) use ( $info, $metric_name, $field ) {
						return array( 'value' => Tile_Normalizers::rounded( $info( $data, $metric_name )[ $field ] ?? null, 1 ) );
					},
					$unit
				),
				array(
					'default_args' => array( 'num_of_days' => 3 ),
					'available'    => $available,
				)
			);
		}

		$sources[] = self::entry(
			'clarity_sessions_by_device',
			__( 'Sessions by device (Clarity)', 'specflux-marketing-analytics-chat' ),
			'clarity',
			'get-clarity-insights',
			array( Tile_Payload::SHAPE_BAR, Tile_Payload::SHAPE_TABLE ),
			Tile_Normalizers::make(
				array(
					'label'   => 'device',
					'value'   => 'sessions',
					'columns' => array(
						self::col( 'device', __( 'Device', 'specflux-marketing-analytics-chat' ) ),
						self::col( 'sessions', __( 'Sessions', 'specflux-marketing-analytics-chat' ), 'number' ),
						self::col( 'users', __( 'Users', 'specflux-marketing-analytics-chat' ), 'number' ),
					),
					'rows'    => static function ( $data ) {
						$rows = array();
						foreach ( is_array( $data ) ? $data : array() as $item ) {
							if ( ! is_array( $item ) || 'Traffic' !== ( $item['metricName'] ?? '' ) ) {
								continue;
							}
							foreach ( (array) ( $item['information'] ?? array() ) as $row ) {
								$rows[] = array(
									'device'   => (string) ( $row['Device'] ?? '' ),
									'sessions' => Tile_Normalizers::num( $row['totalSessionCount'] ?? null ),
									'users'    => Tile_Normalizers::num( $row['distinctUserCount'] ?? null ),
								);
							}
						}

						return self::sort_desc( $rows, 'sessions' );
					},
				)
			),
			array(
				'default_args' => array(
					'num_of_days' => 3,
					'dimension1'  => 'Device',
				),
				'available'    => $available,
			)
		);

		return $sources;
	}

	// -------------------------------------------------------------------------
	// Cross-platform. get-top-content answers with a plain array (no envelope). From code, not observed.
	// -------------------------------------------------------------------------

	/**
	 * Cross-platform sources.
	 *
	 * `compare-periods` is deliberately not a source: for GA4 it reads a `totals` block that
	 * `run_report()` never returns for a dimensionless query, so its figures come out as 0.
	 * `generate-summary-report` is markdown or a narrative blob, not a tile.
	 *
	 * @return array
	 */
	private static function cross_platform() {
		return array(
			self::entry(
				'top_content',
				__( 'Top content (analytics and search)', 'specflux-marketing-analytics-chat' ),
				'cross_platform',
				'get-top-content',
				array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
				Tile_Normalizers::make(
					array(
						'label'   => 'title',
						'value'   => 'views',
						'columns' => array(
							self::col( 'title', __( 'Page', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'views', __( 'Views', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'bounce_rate', __( 'Bounce rate', 'specflux-marketing-analytics-chat' ), 'percent' ),
							self::col( 'clicks', __( 'Search clicks', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'impressions', __( 'Search impressions', 'specflux-marketing-analytics-chat' ), 'number' ),
						),
						'rows'    => static function ( $data ) {
							$rows = array();
							foreach ( self::list_at( $data, 'pages' ) as $row ) {
								$title  = trim( (string) ( $row['title'] ?? '' ) );
								$rows[] = array(
									'title'       => '' !== $title ? $title : (string) ( $row['path'] ?? '' ),
									'views'       => Tile_Normalizers::num( $row['screenPageViews'] ?? null ),
									'bounce_rate' => Tile_Normalizers::percent( $row['bounceRate'] ?? null ),
									'clicks'      => Tile_Normalizers::num( $row['clicks'] ?? null ),
									'impressions' => Tile_Normalizers::num( $row['impressions'] ?? null ),
								);
							}

							return self::sort_desc( $rows, 'views' );
						},
					)
				),
				array(
					'default_args' => array(
						'date_range' => self::DEFAULT_RANGE,
						'limit'      => 25,
					),
					'available'    => static function () {
						return Tile_Source_Registry::platform_connected( 'ga4' ) || Tile_Source_Registry::platform_connected( 'gsc' );
					},
				)
			),
		);
	}

	// -------------------------------------------------------------------------
	// Bing Webmaster Tools. From code, not observed.
	// -------------------------------------------------------------------------

	/**
	 * Bing sources.
	 *
	 * @return array
	 */
	private static function bing() {
		$available = self::connected( 'bing' );
		$sources   = array();

		foreach ( array(
			array( 'bing_clicks', __( 'Bing clicks', 'specflux-marketing-analytics-chat' ), 'clicks' ),
			array( 'bing_impressions', __( 'Bing impressions', 'specflux-marketing-analytics-chat' ), 'impressions' ),
		) as $m ) {
			list( $id, $label, $field ) = $m;

			$sources[] = self::entry(
				$id,
				$label,
				'bing',
				'get-bing-search-performance',
				array( Tile_Payload::SHAPE_KPI, Tile_Payload::SHAPE_TREND ),
				Tile_Normalizers::make(
					array(
						'date'  => 'date',
						'value' => 'value',
						'kpi'   => static function ( $data ) use ( $field ) {
							// The ability sums an empty list to 0, so only trust the totals when days were returned.
							return empty( $data['rows'] ) ? null : array( 'value' => Tile_Normalizers::num( $data['totals'][ $field ] ?? null ) );
						},
						'rows'  => static function ( $data ) use ( $field ) {
							$rows = array();
							foreach ( self::list_at( $data, 'rows' ) as $row ) {
								$rows[] = array(
									'date'  => $row['date'] ?? '',
									'value' => Tile_Normalizers::num( $row[ $field ] ?? null ),
								);
							}

							return $rows;
						},
					)
				),
				array(
					'metric'    => $field,
					'available' => $available,
					'compare'   => 'rerun',
				)
			);
		}

		foreach ( array(
			array( 'bing_top_queries', __( 'Top Bing queries', 'specflux-marketing-analytics-chat' ), 'get-bing-top-queries', 'query', __( 'Query', 'specflux-marketing-analytics-chat' ) ),
			array( 'bing_top_pages', __( 'Top Bing pages', 'specflux-marketing-analytics-chat' ), 'get-bing-top-pages', 'page', __( 'Page', 'specflux-marketing-analytics-chat' ) ),
		) as $l ) {
			list( $id, $label, $ability, $key, $key_label ) = $l;

			$sources[] = self::entry(
				$id,
				$label,
				'bing',
				$ability,
				array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
				Tile_Normalizers::make(
					array(
						'label'   => 'key',
						'value'   => 'clicks',
						'columns' => array(
							self::col( 'key', $key_label ),
							self::col( 'clicks', __( 'Clicks', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'impressions', __( 'Impressions', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'ctr', __( 'CTR', 'specflux-marketing-analytics-chat' ), 'percent' ),
						),
						'rows'    => static function ( $data ) use ( $key ) {
							$rows = array();
							foreach ( self::list_at( $data, 'rows' ) as $row ) {
								$rows[] = array(
									'key'         => (string) ( $row[ $key ] ?? '' ),
									'clicks'      => Tile_Normalizers::num( $row['clicks'] ?? null ),
									'impressions' => Tile_Normalizers::num( $row['impressions'] ?? null ),
									'ctr'         => Tile_Normalizers::percent( $row['ctr'] ?? null ),
								);
							}

							return $rows;
						},
					)
				),
				array(
					'default_args' => array( 'limit' => 25 ),
					'available'    => $available,
				)
			);
		}

		foreach ( array(
			array( 'bing_indexed_pages', __( 'Pages in the Bing index', 'specflux-marketing-analytics-chat' ), 'in_index' ),
			array( 'bing_crawl_errors', __( 'Bing crawl errors', 'specflux-marketing-analytics-chat' ), 'crawl_errors' ),
		) as $c ) {
			list( $id, $label, $field ) = $c;

			$sources[] = self::entry(
				$id,
				$label,
				'bing',
				'get-bing-crawl-stats',
				array( Tile_Payload::SHAPE_KPI, Tile_Payload::SHAPE_TREND ),
				Tile_Normalizers::make(
					array(
						'date'  => 'date',
						'value' => 'value',
						'kpi'   => static function ( $data ) use ( $field ) {
							// The latest day Bing reported.
							$rows = self::list_at( $data, 'rows' );
							$last = end( $rows );

							return is_array( $last ) ? array( 'value' => Tile_Normalizers::num( $last[ $field ] ?? null ) ) : null;
						},
						'rows'  => static function ( $data ) use ( $field ) {
							$rows = array();
							foreach ( self::list_at( $data, 'rows' ) as $row ) {
								$rows[] = array(
									'date'  => $row['date'] ?? '',
									'value' => Tile_Normalizers::num( $row[ $field ] ?? null ),
								);
							}

							return $rows;
						},
						'note'  => static function () {
							return __( 'Bing reports crawl figures per day; the headline number is the latest day.', 'specflux-marketing-analytics-chat' );
						},
					)
				),
				array( 'available' => $available )
			);
		}

		return $sources;
	}

	// -------------------------------------------------------------------------
	// Google Business Profile (Beta). From code and Google's documented response shapes, not observed.
	// -------------------------------------------------------------------------

	/**
	 * Google Business Profile sources.
	 *
	 * Available once signed in and at least one location is chosen. The performance
	 * ability is asked without its own previous period (include_previous false)
	 * because the tile service reruns it for the comparison.
	 *
	 * @return array
	 */
	private static function gbp() {
		$available = static function () {
			return Tile_Source_Registry::platform_connected( 'gbp' ) && GBP_Client::has_locations();
		};
		$sources   = array();
		$no_data   = static function ( $data ) {
			// An empty result, or one the ability marked as having nothing for the period, is "no data", never a zero.
			return ( empty( $data ) || ! empty( $data['no_data'] ) ) ? Tile_Payload::state( Tile_Payload::STATE_NO_DATA, (string) ( $data['message'] ?? '' ) ) : null;
		};
		$note      = static function () {
			return __( 'Google reports a few days late.', 'specflux-marketing-analytics-chat' );
		};

		foreach ( array(
			array( 'gbp_impressions', __( 'Business Profile views', 'specflux-marketing-analytics-chat' ), 'impressions' ),
			array( 'gbp_website_clicks', __( 'Business Profile website clicks', 'specflux-marketing-analytics-chat' ), 'website_clicks' ),
			array( 'gbp_call_clicks', __( 'Business Profile calls', 'specflux-marketing-analytics-chat' ), 'call_clicks' ),
			array( 'gbp_direction_requests', __( 'Business Profile direction requests', 'specflux-marketing-analytics-chat' ), 'direction_requests' ),
		) as $m ) {
			list( $id, $label, $field ) = $m;

			$sources[] = self::entry(
				$id,
				$label,
				'gbp',
				'get-gbp-performance',
				array( Tile_Payload::SHAPE_KPI, Tile_Payload::SHAPE_TREND ),
				Tile_Normalizers::make(
					array(
						'gate'  => $no_data,
						'date'  => 'date',
						'value' => 'value',
						'note'  => $note,
						'kpi'   => static function ( $data ) use ( $field ) {
							return array( 'value' => Tile_Normalizers::num( $data['totals'][ $field ] ?? null ) );
						},
						'rows'  => static function ( $data ) use ( $field ) {
							$rows = array();
							foreach ( self::list_at( $data, 'rows' ) as $row ) {
								$rows[] = array(
									'date'  => $row['date'] ?? '',
									'value' => Tile_Normalizers::num( $row[ $field ] ?? null ),
								);
							}

							return $rows;
						},
					)
				),
				array(
					'default_args' => array( 'include_previous' => false ),
					'metric'       => $field,
					'available'    => $available,
					'compare'      => 'rerun',
				)
			);
		}

		$sources[] = self::entry(
			'gbp_views_by_surface',
			__( 'Business Profile views by Search and Maps', 'specflux-marketing-analytics-chat' ),
			'gbp',
			'get-gbp-performance',
			array( Tile_Payload::SHAPE_BAR, Tile_Payload::SHAPE_TABLE ),
			Tile_Normalizers::make(
				array(
					'gate'    => $no_data,
					'label'   => 'surface',
					'value'   => 'views',
					'note'    => $note,
					'columns' => array(
						self::col( 'surface', __( 'Where', 'specflux-marketing-analytics-chat' ) ),
						self::col( 'views', __( 'Views', 'specflux-marketing-analytics-chat' ), 'number' ),
					),
					'rows'    => static function ( $data ) {
						$labels = array(
							'search_mobile'  => __( 'Search on mobile', 'specflux-marketing-analytics-chat' ),
							'search_desktop' => __( 'Search on desktop', 'specflux-marketing-analytics-chat' ),
							'maps_mobile'    => __( 'Maps on mobile', 'specflux-marketing-analytics-chat' ),
							'maps_desktop'   => __( 'Maps on desktop', 'specflux-marketing-analytics-chat' ),
						);
						$rows   = array();
						foreach ( $labels as $key => $label ) {
							$rows[] = array(
								'surface' => $label,
								'views'   => Tile_Normalizers::num( $data['breakdown'][ $key ] ?? null ),
							);
						}

						return $rows;
					},
				)
			),
			array(
				'default_args' => array( 'include_previous' => false ),
				'available'    => $available,
			)
		);

		foreach ( array(
			array( 'gbp_search_keywords', __( 'Google searches that showed your business', 'specflux-marketing-analytics-chat' ) ),
		) as $l ) {
			list( $id, $label ) = $l;

			$sources[] = self::entry(
				$id,
				$label,
				'gbp',
				'get-gbp-search-keywords',
				array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
				Tile_Normalizers::make(
					array(
						'gate'      => $no_data,
						'label'     => 'keyword',
						'value'     => 'impressions',
						'columns'   => array(
							self::col( 'keyword', __( 'Search', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'impressions', __( 'People', 'specflux-marketing-analytics-chat' ), 'number' ),
						),
						'rows'      => static function ( $data ) {
							$rows = array();
							foreach ( self::list_at( $data, 'rows' ) as $row ) {
								$rows[] = array(
									'keyword'     => (string) ( $row['keyword'] ?? '' ),
									'impressions' => Tile_Normalizers::num( $row['impressions'] ?? null ),
								);
							}

							return $rows;
						},
						'bar_rows'  => static function ( $data ) {
							// A keyword Google only reports as "fewer than N people" has no figure to draw.
							$rows = array();
							foreach ( self::list_at( $data, 'rows' ) as $row ) {
								if ( isset( $row['impressions'] ) ) {
									$rows[] = array(
										'keyword'     => (string) ( $row['keyword'] ?? '' ),
										'impressions' => Tile_Normalizers::num( $row['impressions'] ),
									);
								}
							}

							return $rows;
						},
						'note'      => static function () {
							return __( 'Monthly figures: people who searched the term. Google hides small counts, so some terms show no number.', 'specflux-marketing-analytics-chat' );
						},
					)
				),
				array(
					'default_args' => array( 'limit' => 10 ),
					'available'    => $available,
				)
			);
		}

		foreach ( array(
			array( 'gbp_review_count', __( 'Google reviews', 'specflux-marketing-analytics-chat' ), 'total_reviews', '' ),
			array( 'gbp_average_rating', __( 'Google average rating', 'specflux-marketing-analytics-chat' ), 'average_rating', '/5' ),
		) as $r ) {
			list( $id, $label, $field, $unit ) = $r;

			$sources[] = self::entry(
				$id,
				$label,
				'gbp',
				'get-gbp-review-summary',
				array( Tile_Payload::SHAPE_KPI ),
				Tile_Normalizers::make(
					array(
						'gate' => $no_data,
						'unit' => $unit,
						'kpi'  => static function ( $data ) use ( $field ) {
							return array( 'value' => Tile_Normalizers::num( $data[ $field ] ?? null ) );
						},
						'note' => static function () {
							return __( 'Current totals, not a period. Counts only; reviewer names are never read.', 'specflux-marketing-analytics-chat' );
						},
					)
				),
				array( 'available' => $available )
			);
		}

		return $sources;
	}

	// -------------------------------------------------------------------------
	// Matomo. From code, not observed.
	// -------------------------------------------------------------------------

	/**
	 * Matomo sources.
	 *
	 * @return array
	 */
	private static function matomo() {
		$available = self::connected( 'matomo' );
		$sources   = array();

		$kpis = array(
			array( 'matomo_visits', __( 'Visits (Matomo)', 'specflux-marketing-analytics-chat' ), 'visits', '', false ),
			array( 'matomo_unique_visitors', __( 'Unique visitors (Matomo)', 'specflux-marketing-analytics-chat' ), 'unique_visitors', '', false ),
			array( 'matomo_actions', __( 'Actions (Matomo)', 'specflux-marketing-analytics-chat' ), 'actions', '', false ),
			array( 'matomo_bounce_rate', __( 'Bounce rate (Matomo)', 'specflux-marketing-analytics-chat' ), 'bounce_rate', '%', true ),
			array( 'matomo_avg_time_on_site', __( 'Average time on site (Matomo)', 'specflux-marketing-analytics-chat' ), 'avg_time_on_site_sec', 's', false ),
		);

		foreach ( $kpis as $k ) {
			list( $id, $label, $field, $unit, $is_rate ) = $k;

			$sources[] = self::entry(
				$id,
				$label,
				'matomo',
				'get-matomo-traffic',
				array( Tile_Payload::SHAPE_KPI ),
				Tile_Normalizers::make(
					array(
						'unit' => $unit,
						'gate' => static function ( $data ) {
							// Matomo answers 0 for everything when it has no data; a measured week has at least one visit or action.
							$totals = (array) ( $data['totals'] ?? array() );

							return ( empty( $totals['visits'] ) && empty( $totals['actions'] ) ) ? Tile_Payload::state( Tile_Payload::STATE_NO_DATA ) : null;
						},
						'kpi'  => static function ( $data ) use ( $field, $is_rate ) {
							$convert = static function ( $raw ) use ( $is_rate ) {
								return $is_rate ? Tile_Normalizers::percent( $raw ) : Tile_Normalizers::num( $raw );
							};

							return array(
								'value'    => $convert( $data['totals'][ $field ] ?? null ),
								'previous' => $convert( $data['previous'][ $field ] ?? null ),
							);
						},
					)
				),
				array( 'available' => $available )
			);
		}

		$sources[] = self::entry(
			'matomo_top_pages',
			__( 'Top pages (Matomo)', 'specflux-marketing-analytics-chat' ),
			'matomo',
			'get-matomo-top-pages',
			array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
			Tile_Normalizers::make(
				array(
					'label'   => 'page',
					'value'   => 'pageviews',
					'columns' => array(
						self::col( 'page', __( 'Page', 'specflux-marketing-analytics-chat' ) ),
						self::col( 'pageviews', __( 'Page views', 'specflux-marketing-analytics-chat' ), 'number' ),
						self::col( 'visits', __( 'Visits', 'specflux-marketing-analytics-chat' ), 'number' ),
						self::col( 'bounce_rate', __( 'Bounce rate', 'specflux-marketing-analytics-chat' ), 'percent' ),
					),
					'rows'    => static function ( $data ) {
						$rows = array();
						foreach ( self::list_at( $data, 'rows' ) as $row ) {
							$rows[] = array(
								'page'        => (string) ( $row['page'] ?? '' ),
								'pageviews'   => Tile_Normalizers::num( $row['pageviews'] ?? null ),
								'visits'      => Tile_Normalizers::num( $row['visits'] ?? null ),
								'bounce_rate' => Tile_Normalizers::percent( $row['bounce_rate'] ?? null ),
							);
						}

						return $rows;
					},
				)
			),
			array(
				'default_args' => array( 'limit' => 25 ),
				'available'    => $available,
			)
		);

		foreach ( array(
			array( 'matomo_referrer_types', __( 'Traffic by referrer type (Matomo)', 'specflux-marketing-analytics-chat' ), 'referrer_types', __( 'Type', 'specflux-marketing-analytics-chat' ) ),
			array( 'matomo_referring_sites', __( 'Top referring sites (Matomo)', 'specflux-marketing-analytics-chat' ), 'websites', __( 'Website', 'specflux-marketing-analytics-chat' ) ),
		) as $r ) {
			list( $id, $label, $list_key, $name_label ) = $r;

			$sources[] = self::entry(
				$id,
				$label,
				'matomo',
				'get-matomo-sources',
				array( Tile_Payload::SHAPE_BAR, Tile_Payload::SHAPE_TABLE ),
				Tile_Normalizers::make(
					array(
						'label'   => 'name',
						'value'   => 'visits',
						'columns' => array(
							self::col( 'name', $name_label ),
							self::col( 'visits', __( 'Visits', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'actions', __( 'Actions', 'specflux-marketing-analytics-chat' ), 'number' ),
						),
						'rows'    => static function ( $data ) use ( $list_key ) {
							$rows = array();
							foreach ( self::list_at( $data, $list_key ) as $row ) {
								$rows[] = array(
									'name'    => (string) ( $row['name'] ?? '' ),
									'visits'  => Tile_Normalizers::num( $row['visits'] ?? null ),
									'actions' => Tile_Normalizers::num( $row['actions'] ?? null ),
								);
							}

							return self::sort_desc( $rows, 'visits' );
						},
					)
				),
				array(
					'default_args' => array( 'limit' => 25 ),
					'available'    => $available,
				)
			);
		}

		$sources[] = self::entry(
			'matomo_conversions',
			__( 'Goal conversions (Matomo)', 'specflux-marketing-analytics-chat' ),
			'matomo',
			'get-matomo-goals',
			array( Tile_Payload::SHAPE_KPI ),
			self::kpi_only(
				static function ( $data ) {
					return array( 'value' => $data['totals']['conversions'] ?? null );
				}
			),
			array( 'available' => $available )
		);

		$sources[] = self::entry(
			'matomo_goals',
			__( 'Goals (Matomo)', 'specflux-marketing-analytics-chat' ),
			'matomo',
			'get-matomo-goals',
			array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
			Tile_Normalizers::make(
				array(
					'label'   => 'name',
					'value'   => 'conversions',
					'columns' => array(
						self::col( 'name', __( 'Goal', 'specflux-marketing-analytics-chat' ) ),
						self::col( 'conversions', __( 'Conversions', 'specflux-marketing-analytics-chat' ), 'number' ),
						self::col( 'revenue', __( 'Revenue', 'specflux-marketing-analytics-chat' ), 'number' ),
						self::col( 'conversion_rate', __( 'Conversion rate', 'specflux-marketing-analytics-chat' ), 'percent' ),
					),
					'rows'    => static function ( $data ) {
						$rows = array();
						foreach ( self::list_at( $data, 'goals' ) as $row ) {
							$name   = trim( (string) ( $row['name'] ?? '' ) );
							$rows[] = array(
								'name'            => '' !== $name ? $name : 'Goal ' . (string) ( $row['goal_id'] ?? '' ),
								'conversions'     => Tile_Normalizers::num( $row['conversions'] ?? null ),
								'revenue'         => Tile_Normalizers::num( $row['revenue'] ?? null ),
								'conversion_rate' => Tile_Normalizers::percent( $row['conversion_rate'] ?? null ),
							);
						}

						return $rows;
					},
				)
			),
			array( 'available' => $available )
		);

		return $sources;
	}

	// -------------------------------------------------------------------------
	// PageSpeed Insights. Runs can be queued instead of answering. From code, not observed.
	// -------------------------------------------------------------------------

	/**
	 * PageSpeed sources.
	 *
	 * @return array
	 */
	private static function pagespeed() {
		$available = self::connected( 'pagespeed' );

		// A queued run has no figures yet; that is "no data", not a zero score.
		$pending = static function ( $data ) {
			return ( isset( $data['status'] ) && 'queued' === $data['status'] )
				? Tile_Payload::state( Tile_Payload::STATE_NO_DATA, __( 'Measuring this page now. Check back in about a minute.', 'specflux-marketing-analytics-chat' ), 'pending' )
				: null;
		};

		$vital_labels = array(
			'lcp_ms'  => __( 'Largest Contentful Paint', 'specflux-marketing-analytics-chat' ),
			'inp_ms'  => __( 'Interaction to Next Paint', 'specflux-marketing-analytics-chat' ),
			'cls'     => __( 'Cumulative Layout Shift', 'specflux-marketing-analytics-chat' ),
			'fcp_ms'  => __( 'First Contentful Paint', 'specflux-marketing-analytics-chat' ),
			'ttfb_ms' => __( 'Time to First Byte', 'specflux-marketing-analytics-chat' ),
		);

		return array(
			self::entry(
				'pagespeed_score',
				__( 'PageSpeed performance score', 'specflux-marketing-analytics-chat' ),
				'pagespeed',
				'get-page-speed',
				array( Tile_Payload::SHAPE_KPI ),
				Tile_Normalizers::make(
					array(
						'gate' => $pending,
						'unit' => '/100',
						'kpi'  => static function ( $data ) {
							return array( 'value' => $data['score'] ?? null );
						},
						'note' => static function ( $data ) {
							return isset( $data['strategy'] ) ? ucfirst( (string) $data['strategy'] ) : '';
						},
					)
				),
				array(
					'default_args' => array( 'strategy' => 'mobile' ),
					'available'    => $available,
				)
			),
			self::entry(
				'pagespeed_lab_metrics',
				__( 'PageSpeed lab metrics', 'specflux-marketing-analytics-chat' ),
				'pagespeed',
				'get-page-speed',
				array( Tile_Payload::SHAPE_TABLE ),
				Tile_Normalizers::make(
					array(
						'gate'    => $pending,
						'columns' => array(
							self::col( 'metric', __( 'Metric', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'value', __( 'Value', 'specflux-marketing-analytics-chat' ) ),
						),
						'rows'    => static function ( $data ) {
							$rows = array();
							foreach ( (array) ( $data['lab'] ?? array() ) as $name => $metric ) {
								if ( is_array( $metric ) && isset( $metric['display_value'] ) ) {
									$rows[] = array(
										'metric' => strtoupper( str_replace( '_', ' ', (string) $name ) ),
										'value'  => (string) $metric['display_value'],
									);
								}
							}

							return $rows;
						},
					)
				),
				array(
					'default_args' => array( 'strategy' => 'mobile' ),
					'available'    => $available,
				)
			),
			self::entry(
				'pagespeed_top_pages',
				__( 'Speed of your most-visited pages', 'specflux-marketing-analytics-chat' ),
				'pagespeed',
				'audit-top-pages-speed',
				array( Tile_Payload::SHAPE_TABLE ),
				Tile_Normalizers::make(
					array(
						'columns' => array(
							self::col( 'url', __( 'Page', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'score', __( 'Score', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'lcp', __( 'LCP', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'cls', __( 'CLS', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'tbt', __( 'TBT', 'specflux-marketing-analytics-chat' ) ),
						),
						'rows'    => static function ( $data ) {
							$rows = array();
							foreach ( self::list_at( $data, 'rows' ) as $row ) {
								$rows[] = array(
									'url'   => (string) ( $row['url'] ?? '' ),
									'score' => Tile_Normalizers::num( $row['score'] ?? null ),
									'lcp'   => isset( $row['lcp'] ) ? (string) $row['lcp'] : null,
									'cls'   => isset( $row['cls'] ) ? (string) $row['cls'] : null,
									'tbt'   => isset( $row['tbt'] ) ? (string) $row['tbt'] : null,
								);
							}

							return $rows;
						},
						'note'    => static function ( $data ) {
							return ( isset( $data['complete'] ) && false === $data['complete'] )
								? __( 'Some pages are still being measured; ask again in about a minute for the full list.', 'specflux-marketing-analytics-chat' )
								: '';
						},
					)
				),
				array(
					'default_args' => array( 'limit' => 5 ),
					'available'    => $available,
				)
			),
			self::entry(
				'core_web_vitals',
				__( 'Core Web Vitals (real users)', 'specflux-marketing-analytics-chat' ),
				'pagespeed',
				'get-core-web-vitals',
				array( Tile_Payload::SHAPE_TABLE ),
				Tile_Normalizers::make(
					array(
						'gate'    => static function ( $data ) use ( $pending ) {
							$state = $pending( $data );
							if ( null !== $state ) {
								return $state;
							}
							if ( empty( $data['page_field_data']['metrics'] ) && empty( $data['origin_field_data']['metrics'] ) ) {
								return Tile_Payload::state( Tile_Payload::STATE_NOT_TRACKED, __( 'Google has no real-user data for this page or site yet', 'specflux-marketing-analytics-chat' ), 'no_field_data' );
							}

							return null;
						},
						'columns' => array(
							self::col( 'metric', __( 'Metric', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'value', __( 'Value', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'rating', __( 'Rating', 'specflux-marketing-analytics-chat' ) ),
						),
						'rows'    => static function ( $data ) use ( $vital_labels ) {
							// Prefer the page's own field data, otherwise the whole origin's.
							$field = ! empty( $data['page_field_data']['metrics'] ) ? $data['page_field_data'] : (array) ( $data['origin_field_data'] ?? array() );
							$rows  = array();
							foreach ( (array) ( $field['metrics'] ?? array() ) as $name => $metric ) {
								if ( ! isset( $metric['percentile'] ) ) {
									continue;
								}
								$rows[] = array(
									'metric' => $vital_labels[ $name ] ?? (string) $name,
									'value'  => (string) $metric['percentile'] . ( 'cls' === $name ? '' : ' ms' ),
									'rating' => isset( $metric['category'] ) ? ucfirst( strtolower( str_replace( '_', ' ', (string) $metric['category'] ) ) ) : null,
								);
							}

							return $rows;
						},
						'note'    => static function ( $data ) {
							return empty( $data['page_field_data']['metrics'] ) ? __( 'This page has too little traffic for its own data, so the whole site is shown.', 'specflux-marketing-analytics-chat' ) : '';
						},
					)
				),
				array(
					'default_args' => array( 'strategy' => 'mobile' ),
					'available'    => $available,
				)
			),
		);
	}

	// -------------------------------------------------------------------------
	// WordPress content and SEO. Observed.
	// -------------------------------------------------------------------------

	/**
	 * Content and SEO sources.
	 *
	 * `get-seo-metadata` has no adapter: it returns per-post SEO text, which reads better as a chat answer.
	 *
	 * @return array
	 */
	private static function content() {
		$available = self::connected( 'wpcontent' );

		return array(
			self::entry(
				'content_inventory',
				__( 'Latest content', 'specflux-marketing-analytics-chat' ),
				'wpcontent',
				'get-content-inventory',
				array( Tile_Payload::SHAPE_TABLE ),
				Tile_Normalizers::make(
					array(
						'columns' => array(
							self::col( 'title', __( 'Title', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'type', __( 'Type', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'published', __( 'Published', 'specflux-marketing-analytics-chat' ), 'date' ),
							self::col( 'word_count', __( 'Words', 'specflux-marketing-analytics-chat' ), 'number' ),
						),
						'rows'    => static function ( $data ) {
							$rows = array();
							foreach ( self::list_at( $data, 'items' ) as $item ) {
								$rows[] = array(
									'title'      => (string) ( $item['title'] ?? '' ),
									'type'       => (string) ( $item['type'] ?? '' ),
									'published'  => $item['published'] ?? null,
									'word_count' => Tile_Normalizers::num( $item['word_count'] ?? null ),
								);
							}

							return $rows;
						},
					)
				),
				array(
					'default_args' => array( 'limit' => 25 ),
					'available'    => $available,
				)
			),
			self::entry(
				'content_performance',
				__( 'Content performance', 'specflux-marketing-analytics-chat' ),
				'wpcontent',
				'get-content-performance',
				array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
				Tile_Normalizers::make(
					array(
						'gate'    => static function ( $data ) {
							foreach ( self::list_at( $data, 'items' ) as $item ) {
								if ( isset( $item['metrics']['views'] ) || isset( $item['metrics']['clicks'] ) || isset( $item['metrics']['impressions'] ) ) {
									return null;
								}
							}

							$status = (array) ( $data['data_status'] ?? array() );
							if ( 'not_connected' === ( $status['ga4'] ?? 'not_connected' ) && 'not_connected' === ( $status['gsc'] ?? 'not_connected' ) ) {
								return Tile_Payload::state( Tile_Payload::STATE_NOT_CONNECTED, __( 'Connect Google Analytics 4 or Google Search Console to see how your content performs', 'specflux-marketing-analytics-chat' ), 'analytics_not_connected' );
							}

							return Tile_Payload::state( Tile_Payload::STATE_NO_DATA );
						},
						'label'   => 'title',
						'value'   => 'views',
						'columns' => array(
							self::col( 'title', __( 'Title', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'views', __( 'Views', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'clicks', __( 'Search clicks', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'impressions', __( 'Search impressions', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'ctr', __( 'CTR', 'specflux-marketing-analytics-chat' ), 'percent' ),
						),
						'rows'    => static function ( $data ) {
							$rows = array();
							foreach ( self::list_at( $data, 'items' ) as $item ) {
								$m      = (array) ( $item['metrics'] ?? array() );
								$rows[] = array(
									'title'       => (string) ( $item['title'] ?? '' ),
									'views'       => Tile_Normalizers::num( $m['views'] ?? null ),
									'clicks'      => Tile_Normalizers::num( $m['clicks'] ?? null ),
									'impressions' => Tile_Normalizers::num( $m['impressions'] ?? null ),
									'ctr'         => Tile_Normalizers::percent( $m['ctr'] ?? null ),
								);
							}

							return $rows;
						},
					)
				),
				array(
					'default_args' => array(
						'limit'   => 25,
						'sort_by' => 'views',
					),
					'available'    => $available,
				)
			),
			self::entry(
				'seo_issues',
				__( 'SEO issues', 'specflux-marketing-analytics-chat' ),
				'wpcontent',
				'find-seo-issues',
				array( Tile_Payload::SHAPE_KPI, Tile_Payload::SHAPE_BAR, Tile_Payload::SHAPE_TABLE ),
				Tile_Normalizers::make(
					array(
						'gate'    => static function ( $data ) {
							if ( empty( $data['pages_scanned'] ) ) {
								return Tile_Payload::state( Tile_Payload::STATE_NO_DATA );
							}
							// With no SEO plugin and no Search Console, no check could have run, so "0 issues" would be false comfort.
							$gsc = (array) ( $data['data_status'] ?? array() );
							if ( empty( $data['total_issues'] ) && empty( $data['seo_plugin'] ) && 'ok' !== ( $gsc['gsc'] ?? '' ) && 'partial' !== ( $gsc['gsc'] ?? '' ) ) {
								return Tile_Payload::state( Tile_Payload::STATE_NOT_TRACKED, __( 'Install an SEO plugin or connect Google Search Console so issues can be checked', 'specflux-marketing-analytics-chat' ), 'no_checks_ran' );
							}

							return null;
						},
						'kpi'     => static function ( $data ) {
							return array( 'value' => $data['total_issues'] ?? null );
						},
						'label'   => 'label',
						'value'   => 'count',
						'columns' => array(
							self::col( 'label', __( 'Issue', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'count', __( 'Pages', 'specflux-marketing-analytics-chat' ), 'number' ),
						),
						'rows'    => static function ( $data ) {
							$rows = array();
							foreach ( (array) ( $data['counts_by_type'] ?? array() ) as $type => $count ) {
								$rows[] = array(
									'label' => ucfirst( str_replace( '_', ' ', (string) $type ) ),
									'count' => Tile_Normalizers::num( $count ),
								);
							}

							return $rows;
						},
					)
				),
				array(
					'default_args' => array( 'max_issues' => 25 ),
					'available'    => $available,
				)
			),
		);
	}

	// -------------------------------------------------------------------------
	// Form entries. Observed (Contact Form 7 with Flamingo).
	// -------------------------------------------------------------------------

	/**
	 * Form sources. Counts only; the abilities never return names, emails or messages.
	 *
	 * @return array
	 */
	private static function forms() {
		$available = self::connected( 'forms' );

		return array(
			self::entry(
				'forms_entries',
				__( 'Form entries', 'specflux-marketing-analytics-chat' ),
				'forms',
				'get-form-entries',
				array( Tile_Payload::SHAPE_KPI, Tile_Payload::SHAPE_TREND, Tile_Payload::SHAPE_BAR, Tile_Payload::SHAPE_TABLE ),
				Tile_Normalizers::make(
					array(
						'gate'    => static function ( $data ) {
							return empty( $data['total_entries'] ) ? Tile_Payload::state( Tile_Payload::STATE_NO_DATA ) : null;
						},
						'date'        => 'date',
						'trend_value' => 'value',
						'kpi'         => static function ( $data ) {
							return array(
								'value'    => $data['total_entries'] ?? null,
								'previous' => $data['previous_entries'] ?? null,
								'series'   => self::forms_daily_series( $data ),
							);
						},
						'label'       => 'title',
						'value'       => 'entries',
						'columns'     => array(
							self::col( 'title', __( 'Form', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'entries', __( 'Entries', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'previous_entries', __( 'Previous period', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'change_pct', __( 'Change', 'specflux-marketing-analytics-chat' ), 'percent' ),
						),
						'rows'        => static function ( $data ) {
							$rows = array();
							foreach ( self::list_at( $data, 'forms' ) as $form ) {
								$rows[] = array(
									'title'            => (string) ( $form['title'] ?? '' ),
									'entries'          => Tile_Normalizers::num( $form['entries'] ?? null ),
									'previous_entries' => Tile_Normalizers::num( $form['previous_entries'] ?? null ),
									'change_pct'       => Tile_Normalizers::num( $form['change_pct'] ?? null ),
								);
							}

							return self::sort_desc( $rows, 'entries' );
						},
						'trend_rows'  => static function ( $data ) {
							return self::forms_daily_series( $data );
						},
					)
				),
				array(
					'default_args' => array( 'group_by' => 'day' ),
					'available'    => $available,
				)
			),
			self::entry(
				'forms_lead_sources',
				__( 'Lead sources', 'specflux-marketing-analytics-chat' ),
				'forms',
				'get-lead-sources',
				array( Tile_Payload::SHAPE_BAR, Tile_Payload::SHAPE_TABLE ),
				Tile_Normalizers::make(
					array(
						'gate'    => static function ( $data ) {
							return ( empty( $data['entries_with_utm'] ) && empty( $data['entries_without_utm'] ) ) ? Tile_Payload::state( Tile_Payload::STATE_NO_DATA ) : null;
						},
						'label'   => 'label',
						'value'   => 'entries',
						'columns' => array(
							self::col( 'label', __( 'Source', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'channel', __( 'Channel', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'campaign', __( 'Campaign', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'entries', __( 'Entries', 'specflux-marketing-analytics-chat' ), 'number' ),
						),
						'rows'    => static function ( $data ) {
							$rows = array();
							foreach ( self::list_at( $data, 'sources' ) as $row ) {
								$rows[] = array(
									'label'    => trim( (string) ( $row['source'] ?? '' ) . ' / ' . (string) ( $row['medium'] ?? '' ), ' /' ),
									'channel'  => (string) ( $row['channel'] ?? '' ),
									'campaign' => (string) ( $row['campaign'] ?? '' ),
									'entries'  => Tile_Normalizers::num( $row['entries'] ?? null ),
								);
							}

							return $rows;
						},
					)
				),
				array( 'available' => $available )
			),
			self::entry(
				'forms_leads_by_page',
				__( 'Leads by page', 'specflux-marketing-analytics-chat' ),
				'forms',
				'get-leads-by-page',
				array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
				Tile_Normalizers::make(
					array(
						'label'   => 'path',
						'value'   => 'entries',
						'columns' => array(
							self::col( 'path', __( 'Page', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'entries', __( 'Entries', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'ga4_views', __( 'Page views', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'conversion_rate_pct', __( 'Conversion rate', 'specflux-marketing-analytics-chat' ), 'percent' ),
						),
						'rows'    => static function ( $data ) {
							$rows = array();
							foreach ( self::list_at( $data, 'pages' ) as $row ) {
								$rows[] = array(
									'path'                => (string) ( $row['path'] ?? '' ),
									'entries'             => Tile_Normalizers::num( $row['entries'] ?? null ),
									'ga4_views'           => Tile_Normalizers::num( $row['ga4_views'] ?? null ),
									'conversion_rate_pct' => Tile_Normalizers::num( $row['conversion_rate_pct'] ?? null ),
								);
							}

							return $rows;
						},
					)
				),
				array( 'available' => $available )
			),
		);
	}

	/**
	 * Entries per day, summed over every form.
	 *
	 * @param array $data Decoded get-form-entries result.
	 * @return array List of {date,value}.
	 */
	private static function forms_daily_series( array $data ) {
		$by_date = array();
		foreach ( self::list_at( $data, 'forms' ) as $form ) {
			foreach ( self::list_at( (array) $form, 'series' ) as $point ) {
				$entries = Tile_Normalizers::num( $point['entries'] ?? null );
				if ( empty( $point['date'] ) || null === $entries ) {
					continue;
				}
				$by_date[ $point['date'] ] = ( $by_date[ $point['date'] ] ?? 0 ) + $entries;
			}
		}

		$series = array();
		foreach ( $by_date as $date => $value ) {
			$series[] = array(
				'date'  => (string) $date,
				'value' => $value,
			);
		}

		return $series;
	}

	// -------------------------------------------------------------------------
	// GiveWP donations. Observed.
	// -------------------------------------------------------------------------

	/**
	 * GiveWP sources. The ability reports each currency separately; a tile shows the largest one and says so.
	 *
	 * @return array
	 */
	private static function givewp() {
		$available = self::connected( 'givewp' );

		// The largest currency block, or null when there were no donations.
		$primary = static function ( $data ) {
			$block = $data['currencies'][0] ?? null;

			return ( is_array( $block ) && ! empty( $block['donations'] ) ) ? $block : null;
		};

		$gate = static function ( $data ) use ( $primary ) {
			return null === $primary( $data ) ? Tile_Payload::state( Tile_Payload::STATE_NO_DATA ) : null;
		};

		$note = static function ( $data ) {
			return count( (array) ( $data['currencies'] ?? array() ) ) > 1
				? __( 'More than one currency was donated in; the largest is shown and currencies are never added together.', 'specflux-marketing-analytics-chat' )
				: '';
		};

		return array(
			self::entry(
				'give_donations_amount',
				__( 'Donations raised', 'specflux-marketing-analytics-chat' ),
				'givewp',
				'get-donations-by-source',
				array( Tile_Payload::SHAPE_KPI ),
				Tile_Normalizers::make(
					array(
						'gate' => $gate,
						'note' => $note,
						'kpi'  => static function ( $data ) use ( $primary ) {
							$block = $primary( $data );

							return null === $block ? null : array(
								'value'    => $block['amount'] ?? null,
								'previous' => $block['previous_amount'] ?? null,
								'unit'     => (string) ( $block['currency'] ?? '' ),
							);
						},
					)
				),
				array( 'available' => $available )
			),
			self::entry(
				'give_donations_count',
				__( 'Number of donations', 'specflux-marketing-analytics-chat' ),
				'givewp',
				'get-donations-by-source',
				array( Tile_Payload::SHAPE_KPI ),
				Tile_Normalizers::make(
					array(
						'gate' => $gate,
						'note' => $note,
						'kpi'  => static function ( $data ) use ( $primary ) {
							$block = $primary( $data );

							return null === $block ? null : array(
								'value'    => $block['donations'] ?? null,
								'previous' => $block['previous_donations'] ?? null,
							);
						},
					)
				),
				array( 'available' => $available )
			),
			self::entry(
				'give_by_source',
				__( 'Donations by source', 'specflux-marketing-analytics-chat' ),
				'givewp',
				'get-donations-by-source',
				array( Tile_Payload::SHAPE_BAR, Tile_Payload::SHAPE_TABLE ),
				Tile_Normalizers::make(
					array(
						'gate'    => $gate,
						'note'    => $note,
						'unit'    => static function ( $data ) use ( $primary ) {
							return (string) ( $primary( $data )['currency'] ?? '' );
						},
						'label'   => 'label',
						'value'   => 'amount',
						'columns' => array(
							self::col( 'label', __( 'Source', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'donations', __( 'Donations', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'amount', __( 'Amount', 'specflux-marketing-analytics-chat' ), 'currency' ),
							self::col( 'share', __( 'Share', 'specflux-marketing-analytics-chat' ), 'percent' ),
						),
						'rows'    => static function ( $data ) use ( $primary ) {
							$rows = array();
							foreach ( self::list_at( (array) $primary( $data ), 'rows' ) as $row ) {
								$rows[] = array(
									'label'     => (string) ( $row['label'] ?? '' ),
									'donations' => Tile_Normalizers::num( $row['donations'] ?? null ),
									'amount'    => Tile_Normalizers::num( $row['amount'] ?? null ),
									'share'     => Tile_Normalizers::num( $row['share'] ?? null ),
								);
							}

							return $rows;
						},
					)
				),
				array(
					'default_args' => array(
						'group_by' => 'channel',
						'limit'    => 25,
					),
					'available'    => $available,
				)
			),
		);
	}

	// -------------------------------------------------------------------------
	// Site analytics plugins (Burst, Independent Analytics, Koko, Jetpack Stats). Observed with Koko Analytics.
	// -------------------------------------------------------------------------

	/**
	 * Local analytics sources.
	 *
	 * @return array
	 */
	private static function local_analytics() {
		$available = self::connected( 'localstats' );
		$sources   = array();

		foreach ( array(
			array( 'site_visitors', __( 'Visitors (analytics plugin)', 'specflux-marketing-analytics-chat' ), 'visitors' ),
			array( 'site_pageviews', __( 'Page views (analytics plugin)', 'specflux-marketing-analytics-chat' ), 'pageviews' ),
		) as $m ) {
			list( $id, $label, $field ) = $m;

			$sources[] = self::entry(
				$id,
				$label,
				'localstats',
				'get-site-traffic',
				array( Tile_Payload::SHAPE_KPI, Tile_Payload::SHAPE_TREND ),
				Tile_Normalizers::make(
					array(
						'date'  => 'date',
						'value' => 'value',
						'kpi'   => static function ( $data ) use ( $field ) {
							$daily = array();
							foreach ( self::list_at( $data, 'daily' ) as $day ) {
								$daily[] = array(
									'date'  => $day['date'] ?? '',
									'value' => $day[ $field ] ?? null,
								);
							}

							// The reader zero-fills days the plugin recorded nothing for, so a range that is all zeros is "no data", not a measured zero.
							if ( ! self::any_positive( $daily ) ) {
								return null;
							}

							return array(
								'value'    => $data['totals'][ $field ] ?? null,
								'previous' => $data['previous_totals'][ $field ] ?? null,
								'series'   => $daily,
							);
						},
						'rows'  => static function ( $data ) use ( $field ) {
							$rows   = array();
							$points = array();
							foreach ( self::list_at( $data, 'daily' ) as $day ) {
								$points[] = array( 'value' => $day[ $field ] ?? null );
							}
							if ( ! self::any_positive( $points ) ) {
								return $rows;
							}
							foreach ( self::list_at( $data, 'daily' ) as $day ) {
								$rows[] = array(
									'date'  => $day['date'] ?? '',
									'value' => Tile_Normalizers::num( $day[ $field ] ?? null ),
								);
							}

							return $rows;
						},
						'note'  => static function ( $data ) {
							return (string) ( $data['source']['plugin'] ?? '' );
						},
					)
				),
				array(
					'metric'    => $field,
					'available' => $available,
				)
			);
		}

		$sources[] = self::entry(
			'site_top_pages',
			__( 'Top pages (analytics plugin)', 'specflux-marketing-analytics-chat' ),
			'localstats',
			'get-site-top-pages',
			array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
			Tile_Normalizers::make(
				array(
					'label'   => 'path',
					'value'   => 'pageviews',
					'columns' => array(
						self::col( 'path', __( 'Page', 'specflux-marketing-analytics-chat' ) ),
						self::col( 'pageviews', __( 'Page views', 'specflux-marketing-analytics-chat' ), 'number' ),
						self::col( 'visitors', __( 'Visitors', 'specflux-marketing-analytics-chat' ), 'number' ),
					),
					'rows'    => static function ( $data ) {
						$rows = array();
						foreach ( self::list_at( $data, 'items' ) as $row ) {
							$rows[] = array(
								'path'      => (string) ( $row['path'] ?? '' ),
								'pageviews' => Tile_Normalizers::num( $row['pageviews'] ?? null ),
								'visitors'  => Tile_Normalizers::num( $row['visitors'] ?? null ),
							);
						}

						return $rows;
					},
					'note'    => static function ( $data ) {
						return (string) ( $data['source']['plugin'] ?? '' );
					},
				)
			),
			array(
				'default_args' => array( 'limit' => 25 ),
				'available'    => $available,
			)
		);

		$sources[] = self::entry(
			'site_referrers',
			__( 'Top referrers (analytics plugin)', 'specflux-marketing-analytics-chat' ),
			'localstats',
			'get-site-referrers',
			array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
			Tile_Normalizers::make(
				array(
					'label'   => 'source',
					'value'   => 'pageviews',
					'columns' => array(
						self::col( 'source', __( 'Referrer', 'specflux-marketing-analytics-chat' ) ),
						self::col( 'pageviews', __( 'Page views', 'specflux-marketing-analytics-chat' ), 'number' ),
						self::col( 'visitors', __( 'Visitors', 'specflux-marketing-analytics-chat' ), 'number' ),
						self::col( 'sessions', __( 'Sessions', 'specflux-marketing-analytics-chat' ), 'number' ),
					),
					'rows'    => static function ( $data ) {
						$rows = array();
						foreach ( self::list_at( $data, 'items' ) as $row ) {
							$rows[] = array(
								'source'    => (string) ( $row['source'] ?? '' ),
								'pageviews' => Tile_Normalizers::num( $row['pageviews'] ?? null ),
								'visitors'  => Tile_Normalizers::num( $row['visitors'] ?? null ),
								'sessions'  => Tile_Normalizers::num( $row['sessions'] ?? null ),
							);
						}

						return $rows;
					},
					'note'    => static function ( $data ) {
						return (string) ( $data['source']['plugin'] ?? '' );
					},
				)
			),
			array(
				'default_args' => array( 'limit' => 25 ),
				'available'    => $available,
			)
		);

		return $sources;
	}

	// -------------------------------------------------------------------------
	// WooCommerce and Easy Digital Downloads sales. WooCommerce observed; EDD from code.
	// -------------------------------------------------------------------------

	/**
	 * Whether any point of a {value} list is a number above zero.
	 *
	 * @param array $points List of arrays with a `value` key.
	 * @return bool
	 */
	private static function any_positive( array $points ) {
		foreach ( $points as $point ) {
			$value = Tile_Normalizers::num( $point['value'] ?? null );
			if ( null !== $value && $value > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Store sources for one commerce plugin.
	 *
	 * @param string $prefix Id prefix (`woo`, `edd` or `surecart`).
	 * @param string $group  Group slug.
	 * @param string $store  Value of the ability's `store` argument.
	 * @return array
	 */
	private static function store( $prefix, $group, $store ) {
		$is_edd    = 'edd' === $prefix;
		$name      = 'edd' === $prefix ? 'Easy Digital Downloads' : ( 'surecart' === $prefix ? 'SureCart' : 'WooCommerce' );
		$available = $is_edd
			? static function () {
				return ( new Edd_Sales_Reader() )->available();
			}
			: self::connected( 'surecart' === $prefix ? 'surecart' : 'woocommerce' );
		$base      = array( 'store' => $store );

		// No paid orders in the period is "no data", never a revenue of 0.
		$gate = static function ( $data ) {
			return empty( $data['total_orders'] ) ? Tile_Payload::state( Tile_Payload::STATE_NO_DATA ) : null;
		};

		$sources = array(
			self::entry(
				$prefix . '_revenue',
				/* translators: %s: the store plugin, for example WooCommerce. */
				sprintf( __( 'Revenue (%s)', 'specflux-marketing-analytics-chat' ), $name ),
				$group,
				'get-sales-by-source',
				array( Tile_Payload::SHAPE_KPI ),
				Tile_Normalizers::make(
					array(
						'gate' => $gate,
						'kpi'  => static function ( $data ) {
							return array(
								'value' => $data['total_revenue'] ?? null,
								'unit'  => (string) ( $data['currency'] ?? '' ),
							);
						},
						'note' => static function ( $data ) {
							return ! empty( $data['truncated'] ) ? __( 'Very large stores are read up to a safety limit, so this total may be low.', 'specflux-marketing-analytics-chat' ) : '';
						},
					)
				),
				array(
					'default_args' => array_merge(
						$base,
						array(
							'group_by' => 'channel',
							'limit'    => 1,
						)
					),
					'available'    => $available,
					'compare'      => 'rerun',
				)
			),
			self::entry(
				$prefix . '_orders',
				/* translators: %s: the store plugin, for example WooCommerce. */
				sprintf( __( 'Paid orders (%s)', 'specflux-marketing-analytics-chat' ), $name ),
				$group,
				'get-sales-by-source',
				array( Tile_Payload::SHAPE_KPI ),
				Tile_Normalizers::make(
					array(
						'gate' => $gate,
						'kpi'  => static function ( $data ) {
							return array( 'value' => $data['total_orders'] ?? null );
						},
					)
				),
				array(
					'default_args' => array_merge(
						$base,
						array(
							'group_by' => 'channel',
							'limit'    => 1,
						)
					),
					'available'    => $available,
					'compare'      => 'rerun',
				)
			),
			self::entry(
				$prefix . '_sales_by_source',
				/* translators: %s: the store plugin, for example WooCommerce. */
				sprintf( __( 'Sales by source (%s)', 'specflux-marketing-analytics-chat' ), $name ),
				$group,
				'get-sales-by-source',
				array( Tile_Payload::SHAPE_BAR, Tile_Payload::SHAPE_TABLE ),
				Tile_Normalizers::make(
					array(
						'gate'    => $gate,
						'unit'    => static function ( $data ) {
							return (string) ( $data['currency'] ?? '' );
						},
						'label'   => 'label',
						'value'   => 'revenue',
						'columns' => array(
							self::col( 'label', __( 'Source', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'orders', __( 'Orders', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'revenue', __( 'Revenue', 'specflux-marketing-analytics-chat' ), 'currency' ),
							self::col( 'share', __( 'Share', 'specflux-marketing-analytics-chat' ), 'percent' ),
							self::col( 'revenue_change', __( 'Change', 'specflux-marketing-analytics-chat' ), 'percent' ),
						),
						'rows'    => static function ( $data ) {
							$rows = array();
							foreach ( self::list_at( $data, 'rows' ) as $row ) {
								$rows[] = array(
									'label'          => (string) ( $row['label'] ?? '' ),
									'orders'         => Tile_Normalizers::num( $row['orders'] ?? null ),
									'revenue'        => Tile_Normalizers::num( $row['revenue'] ?? null ),
									'share'          => Tile_Normalizers::num( $row['share'] ?? null ),
									'revenue_change' => Tile_Normalizers::num( $row['revenue_change'] ?? null ),
								);
							}

							return $rows;
						},
						'note'    => static function ( $data ) {
							return isset( $data['total_orders'] )
								? self::attribution_note( (int) ( $data['tracked_orders'] ?? 0 ), (int) $data['total_orders'] )
								: '';
						},
					)
				),
				array(
					'default_args' => array_merge(
						$base,
						array(
							'group_by' => 'channel',
							'limit'    => 25,
						)
					),
					'available'    => $available,
				)
			),
		);

		if ( $is_edd ) {
			$sources[] = self::entry(
				'edd_top_downloads',
				__( 'Top downloads (Easy Digital Downloads)', 'specflux-marketing-analytics-chat' ),
				$group,
				'get-sales-by-source',
				array( Tile_Payload::SHAPE_TABLE, Tile_Payload::SHAPE_BAR ),
				Tile_Normalizers::make(
					array(
						'gate'    => $gate,
						'unit'    => static function ( $data ) {
							return (string) ( $data['currency'] ?? '' );
						},
						'label'   => 'name',
						'value'   => 'revenue',
						'columns' => array(
							self::col( 'name', __( 'Download', 'specflux-marketing-analytics-chat' ) ),
							self::col( 'units', __( 'Units', 'specflux-marketing-analytics-chat' ), 'number' ),
							self::col( 'revenue', __( 'Revenue', 'specflux-marketing-analytics-chat' ), 'currency' ),
						),
						'rows'    => static function ( $data ) {
							$rows = array();
							foreach ( self::list_at( $data, 'top_downloads' ) as $row ) {
								$rows[] = array(
									'name'    => (string) ( $row['name'] ?? '' ),
									'units'   => Tile_Normalizers::num( $row['units'] ?? null ),
									'revenue' => Tile_Normalizers::num( $row['revenue'] ?? null ),
								);
							}

							return $rows;
						},
					)
				),
				array(
					'default_args' => array_merge( $base, array( 'group_by' => 'channel' ) ),
					'available'    => $available,
				)
			);

			return $sources;
		}

		if ( 'surecart' === $prefix ) {
			return $sources;
		}

		$sources[] = self::entry(
			'woo_average_order_value',
			__( 'Average order value (WooCommerce)', 'specflux-marketing-analytics-chat' ),
			$group,
			'get-store-funnel',
			array( Tile_Payload::SHAPE_KPI ),
			Tile_Normalizers::make(
				array(
					'kpi' => static function ( $data ) {
						return array(
							'value' => $data['average_order_value'] ?? null,
							'unit'  => (string) ( $data['currency'] ?? '' ),
						);
					},
				)
			),
			array(
				'available' => $available,
				'compare'   => 'rerun',
			)
		);

		$sources[] = self::entry(
			'woo_funnel',
			__( 'Store funnel (WooCommerce)', 'specflux-marketing-analytics-chat' ),
			$group,
			'get-store-funnel',
			array( Tile_Payload::SHAPE_FUNNEL ),
			array( self::class, 'normalize_store_funnel' ),
			array( 'available' => $available )
		);

		return $sources;
	}

	/**
	 * Normalize a get-store-funnel result into a funnel, using the ability's own `basis` field.
	 *
	 * - ga4_ecommerce_events: the product view to purchase stages GA4 reported (stages GA4 did not report are absent, not 0).
	 * - sessions_to_orders:   two stages, GA4 sessions then WooCommerce paid orders.
	 * - orders_only:          there is no funnel to draw (GA4 absent), so the tile is "Not tracked".
	 * - anything else:        no basis, so the funnel is refused as an error.
	 *
	 * @param mixed  $data     Decoded result.
	 * @param string $shape    Requested shape.
	 * @param mixed  $previous Unused.
	 * @return array
	 */
	public static function normalize_store_funnel( $data, $shape, $previous = null ) {
		unset( $shape, $previous );

		if ( ! is_array( $data ) ) {
			return Tile_Normalizers::unexpected();
		}

		$basis = isset( $data['basis'] ) && is_string( $data['basis'] ) ? $data['basis'] : '';
		$note  = isset( $data['note'] ) && is_string( $data['note'] ) ? $data['note'] : '';

		switch ( $basis ) {
			case 'ga4_ecommerce_events':
				$stages = array();
				foreach ( self::list_at( $data, 'stages' ) as $stage ) {
					$stages[] = array(
						'label' => $stage['stage'] ?? '',
						'value' => $stage['events'] ?? null,
					);
				}

				return Tile_Payload::funnel( $stages, $basis, $note );

			case 'sessions_to_orders':
				return Tile_Payload::funnel(
					array(
						array(
							'label' => __( 'Sessions', 'specflux-marketing-analytics-chat' ),
							'value' => $data['sessions'] ?? null,
						),
						array(
							'label' => __( 'Paid orders', 'specflux-marketing-analytics-chat' ),
							'value' => $data['paid_orders'] ?? null,
						),
					),
					$basis,
					$note
				);

			case 'orders_only':
				return Tile_Payload::state( Tile_Payload::STATE_NOT_TRACKED, __( 'Connect Google Analytics 4 to see how shoppers move toward a purchase', 'specflux-marketing-analytics-chat' ), 'no_session_data' );

			default:
				return Tile_Payload::funnel( array(), $basis, $note );
		}
	}
}
