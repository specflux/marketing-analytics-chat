<?php
/**
 * Cross-Platform Abilities
 *
 * Registers MCP abilities that combine data from multiple analytics platforms.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Abilities;

use Specflux_Marketing_Analytics\API_Clients\Clarity_Client;
use Specflux_Marketing_Analytics\API_Clients\GA4_Client;
use Specflux_Marketing_Analytics\API_Clients\GSC_Client;
use Specflux_Marketing_Analytics\Cache\Cache_Manager;
use Specflux_Marketing_Analytics\Credentials\Credential_Manager;
use Specflux_Marketing_Analytics\Utils\Logger;
use Specflux_Marketing_Analytics\Utils\Permission_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;
/**
 * Registers cross-platform MCP abilities
 */
class Cross_Platform_Abilities {

	/**
	 * Cache Manager instance
	 *
	 * @var Cache_Manager
	 */
	private $cache_manager;

	/**
	 * Credential Manager instance
	 *
	 * @var Credential_Manager
	 */
	private $credential_manager;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->cache_manager      = new Cache_Manager();
		$this->credential_manager = new Credential_Manager();
	}

	/**
	 * Register cross-platform abilities
	 */
	public function register() {
		$platforms = $this->get_available_platforms();

		if ( empty( $platforms ) ) {
			return;
		}

		if ( function_exists( 'wp_register_ability' ) ) {
			$this->register_compare_periods();
			$this->register_get_top_content();
			$this->register_generate_summary_report();
		}
	}

	/**
	 * Register compare-periods tool
	 */
	private function register_compare_periods() {
		wp_register_ability(
			'marketing-analytics/compare-periods',
			array(
				'label'        => __( 'Compare Periods', 'specflux-marketing-analytics-chat' ),
				'description'  => __( 'Compares two periods side by side across the connected platforms (GA4: sessions, users, page views, bounce rate, session duration; GSC: clicks, impressions, CTR, position) and returns the absolute and percentage change. Use it for questions like "how did this month compare to last month". Pass each period as an explicit start,end pair. For a single period without comparison use get-ga4-metrics or generate-summary-report.', 'specflux-marketing-analytics-chat' ),
				'category'     => 'marketing-analytics',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'period_a'  => array(
							'type'        => 'string',
							'description' => 'First period (usually the earlier one) as an explicit "YYYY-MM-DD,YYYY-MM-DD" start,end pair, e.g. "2026-08-01,2026-08-31". A single value such as "14daysAgo" is read as that start date through today.',
						),
						'period_b'  => array(
							'type'        => 'string',
							'description' => 'Second period (usually the more recent one) as an explicit "YYYY-MM-DD,YYYY-MM-DD" start,end pair, e.g. "2026-09-01,2026-09-30", the same length as the first. A single value such as "7daysAgo" is read as that start date through today.',
						),
						'platforms' => array(
							'type'        => 'array',
							'description' => 'Platforms to compare (defaults to all connected)',
							'items'       => array( 'type' => 'string' ),
						),
						'metrics'   => array(
							'type'        => 'array',
							'description' => 'Specific metrics to compare (optional; defaults to the standard set per platform)',
							'items'       => array( 'type' => 'string' ),
						),
					),
					'required'   => array( 'period_a', 'period_b' ),
				),
				'execute_callback'    => array( $this, 'handle_compare_periods' ),
				'permission_callback' => array( Abilities_Registrar::class, 'can_access' ),
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Register get-top-content tool
	 */
	private function register_get_top_content() {
		wp_register_ability(
			'marketing-analytics/get-top-content',
			array(
				'label'        => __( 'Get Top Content', 'specflux-marketing-analytics-chat' ),
				'description'  => __( 'Returns a ranked list of pages that merges GA4 page views and engagement with Search Console clicks and impressions for the same period. Use it for which content performs best overall. For GA4-only page breakdowns with other metrics use get-ga4-metrics with the pagePath dimension; for search-only use get-search-performance with the page dimension.', 'specflux-marketing-analytics-chat' ),
				'category'     => 'marketing-analytics',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'date_range' => array(
							'type'        => 'string',
							'description' => 'Date range: "7daysAgo" (default), "28daysAgo", "30daysAgo", "yesterday", or "YYYY-MM-DD,YYYY-MM-DD". Clarity only covers the last 1-3 days regardless.',
						),
						'limit'      => array(
							'type'        => 'integer',
							'description' => 'Maximum results to return (default: 20)',
						),
					),
				),
				'execute_callback'    => array( $this, 'handle_get_top_content' ),
				'permission_callback' => array( Abilities_Registrar::class, 'can_access' ),
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Register generate-summary-report tool
	 */
	private function register_generate_summary_report() {
		wp_register_ability(
			'marketing-analytics/generate-summary-report',
			array(
				'label'        => __( 'Generate Summary Report', 'specflux-marketing-analytics-chat' ),
				'description'  => __( 'Returns a ready-made overview combining GA4, Search Console and Clarity (whichever are connected) for one period, with key takeaways, as markdown or JSON. Use it for broad questions such as "how is the site doing" or "give me a weekly report". For a specific metric, breakdown or filter use the individual GA4 or GSC tools, which are more precise.', 'specflux-marketing-analytics-chat' ),
				'category'     => 'marketing-analytics',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'date_range' => array(
							'type'        => 'string',
							'description' => 'Date range: "7daysAgo" (default), "28daysAgo", "30daysAgo", "yesterday", or "YYYY-MM-DD,YYYY-MM-DD". Clarity only covers the last 1-3 days regardless.',
						),
						'format'     => array(
							'type'        => 'string',
							'description' => 'Output format: "markdown" or "json" (default: "markdown")',
							'enum'        => array( 'markdown', 'json' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'handle_generate_summary_report' ),
				'permission_callback' => array( Abilities_Registrar::class, 'can_access' ),
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Handle compare-periods tool call
	 *
	 * @param array $args Tool arguments.
	 * @return array Result data.
	 */
	public function handle_compare_periods( $args ) {
		if ( ! Permission_Manager::can_access_plugin() ) {
			return array( 'error' => __( 'Insufficient permissions.', 'specflux-marketing-analytics-chat' ) );
		}

		$period_a  = $args['period_a'];
		$period_b  = $args['period_b'];
		$platforms = isset( $args['platforms'] ) ? $args['platforms'] : $this->get_available_platforms();

		return $this->cache_manager->remember(
			'cross_platform',
			'compare_periods',
			array(
				'period_a'  => $period_a,
				'period_b'  => $period_b,
				'platforms' => $platforms,
			),
			function () use ( $period_a, $period_b, $platforms ) {
				return $this->build_period_comparison( $period_a, $period_b, $platforms );
			}
		);
	}

	/**
	 * Build the period comparison across platforms
	 *
	 * @param string $period_a  First period identifier.
	 * @param string $period_b  Second period identifier.
	 * @param array  $platforms Platforms to compare.
	 * @return array Comparison data.
	 */
	private function build_period_comparison( $period_a, $period_b, $platforms ) {
		$results = array();

		foreach ( $platforms as $platform ) {
			try {
				$data_a = $this->get_platform_period_data( $platform, $period_a );
				$data_b = $this->get_platform_period_data( $platform, $period_b );

				if ( ! empty( $data_a ) && ! empty( $data_b ) ) {
					$results[ $platform ] = $this->calculate_period_comparison( $data_a, $data_b, $platform );
				}
			} catch ( \Exception $e ) {
				Logger::debug( 'Compare periods error for ' . $platform . ': ' . $e->getMessage() );
				$results[ $platform ] = array( 'error' => $e->getMessage() );
			}
		}

		return array(
			'period_a'    => $period_a,
			'period_b'    => $period_b,
			'platforms'   => $platforms,
			'comparisons' => $results,
		);
	}

	/**
	 * Handle get-top-content tool call
	 *
	 * @param array $args Tool arguments.
	 * @return array Result data.
	 */
	public function handle_get_top_content( $args ) {
		if ( ! Permission_Manager::can_access_plugin() ) {
			return array( 'error' => __( 'Insufficient permissions.', 'specflux-marketing-analytics-chat' ) );
		}

		$date_range = isset( $args['date_range'] ) ? $args['date_range'] : '7daysAgo';
		$limit      = isset( $args['limit'] ) ? absint( $args['limit'] ) : 20;

		return $this->cache_manager->remember(
			'cross_platform',
			'top_content',
			array(
				'date_range' => $date_range,
				'limit'      => $limit,
			),
			function () use ( $date_range, $limit ) {
				return $this->build_top_content( $date_range, $limit );
			}
		);
	}

	/**
	 * Build the merged top-content list across platforms
	 *
	 * @param string $date_range Date range identifier.
	 * @param int    $limit      Maximum number of pages to return.
	 * @return array Top content data.
	 */
	private function build_top_content( $date_range, $limit ) {

		$ga4_data = array();
		$gsc_data = array();

		// Pull GA4 page data.
		$platforms = $this->get_available_platforms();
		if ( in_array( 'ga4', $platforms, true ) ) {
			try {
				$ga4_client = $this->get_ga4_client();
				$ga4_data   = $ga4_client->run_report(
					array( 'screenPageViews', 'bounceRate', 'averageSessionDuration' ),
					array( 'pagePath', 'pageTitle' ),
					$date_range,
					array( 'limit' => $limit * 2 )
				);
			} catch ( \Exception $e ) {
				Logger::debug( 'Top content GA4 error: ' . $e->getMessage() );
			}
		}

		// Pull GSC page data.
		if ( in_array( 'gsc', $platforms, true ) ) {
			try {
				$gsc_client = $this->get_gsc_client();
				$gsc_data   = $gsc_client->query_search_analytics(
					$date_range,
					array( 'page' ),
					array(),
					array( 'row_limit' => $limit * 2 )
				);
			} catch ( \Exception $e ) {
				Logger::debug( 'Top content GSC error: ' . $e->getMessage() );
			}
		}

		// Merge data by URL path.
		$merged = $this->merge_content_data( $ga4_data, $gsc_data );

		// Sort by pageviews descending.
		usort(
			$merged,
			function ( $item_a, $item_b ) {
				$views_a = isset( $item_a['screenPageViews'] ) ? (int) $item_a['screenPageViews'] : 0;
				$views_b = isset( $item_b['screenPageViews'] ) ? (int) $item_b['screenPageViews'] : 0;
				return $views_b - $views_a;
			}
		);

		return array(
			'date_range' => $date_range,
			'pages'      => array_slice( $merged, 0, $limit ),
			'total'      => count( $merged ),
		);
	}

	/**
	 * Handle generate-summary-report tool call
	 *
	 * @param array $args Tool arguments.
	 * @return array|string Result data.
	 */
	public function handle_generate_summary_report( $args ) {
		if ( ! Permission_Manager::can_access_plugin() ) {
			return array( 'error' => __( 'Insufficient permissions.', 'specflux-marketing-analytics-chat' ) );
		}

		$date_range = isset( $args['date_range'] ) ? $args['date_range'] : '7daysAgo';
		$format     = isset( $args['format'] ) ? $args['format'] : 'markdown';

		return $this->cache_manager->remember(
			'cross_platform',
			'summary_report',
			array(
				'date_range' => $date_range,
				'format'     => $format,
			),
			function () use ( $date_range, $format ) {
				return $this->build_summary_report( $date_range, $format );
			}
		);
	}

	/**
	 * Build the cross-platform summary report
	 *
	 * @param string $date_range Date range identifier.
	 * @param string $format     Output format ('markdown' or 'array').
	 * @return array|string Report data.
	 */
	private function build_summary_report( $date_range, $format ) {
		$platforms = $this->get_available_platforms();
		$report    = array(
			'date_range'    => $date_range,
			'generated_at'  => current_time( 'mysql' ),
			'platforms'     => $platforms,
			'platform_data' => array(),
			'key_takeaways' => array(),
		);

		// Collect data from each platform.
		foreach ( $platforms as $platform ) {
			try {
				$report['platform_data'][ $platform ] = $this->get_platform_summary( $platform, $date_range );
			} catch ( \Exception $e ) {
				Logger::debug( 'Summary report error for ' . $platform . ': ' . $e->getMessage() );
				$report['platform_data'][ $platform ] = array( 'error' => $e->getMessage() );
			}
		}

		// Generate key takeaways.
		$report['key_takeaways'] = $this->generate_takeaways( $report['platform_data'] );

		if ( 'markdown' === $format ) {
			return $this->format_report_markdown( $report );
		}

		return $report;
	}

	/**
	 * Get available connected platforms
	 *
	 * @return array List of connected platform identifiers.
	 */
	public function get_available_platforms() {
		$platforms = array();

		if ( $this->credential_manager->has_credentials( 'clarity' ) ) {
			$platforms[] = 'clarity';
		}

		if ( $this->credential_manager->has_credentials( 'ga4' ) ) {
			$platforms[] = 'ga4';
		}

		if ( $this->credential_manager->has_credentials( 'gsc' ) ) {
			$platforms[] = 'gsc';
		}

		return $platforms;
	}

	/**
	 * Get Clarity client instance
	 *
	 * @return Clarity_Client Client instance.
	 * @throws \Exception If credentials not found.
	 */
	private function get_clarity_client() {
		return new Clarity_Client();
	}

	/**
	 * Get GA4 client instance
	 *
	 * @return GA4_Client Client instance.
	 */
	private function get_ga4_client() {
		return new GA4_Client();
	}

	/**
	 * Get GSC client instance
	 *
	 * @return GSC_Client Client instance.
	 */
	private function get_gsc_client() {
		return new GSC_Client();
	}

	/**
	 * Get platform data for a specific period
	 *
	 * @param string $platform Platform identifier.
	 * @param string $period   Date range string.
	 * @return array Platform data.
	 */
	private function get_platform_period_data( $platform, $period ) {
		switch ( $platform ) {
			case 'ga4':
				$client = $this->get_ga4_client();
				return $client->run_report(
					array( 'sessions', 'activeUsers', 'screenPageViews', 'bounceRate', 'averageSessionDuration' ),
					array(),
					$period,
					// The GA4 Data API only returns `totals` when `metricAggregations` asks for them.
					array( 'metric_aggregations' => array( 'TOTAL' ) )
				);

			case 'gsc':
				$client = $this->get_gsc_client();
				return $client->query_search_analytics( $period );

			case 'clarity':
				$client   = $this->get_clarity_client();
				$num_days = $this->parse_clarity_days( $period );
				return $client->get_insights( $num_days );

			default:
				return array();
		}
	}

	/**
	 * Calculate percentage change between two periods
	 *
	 * @param array  $data_a   Period A data.
	 * @param array  $data_b   Period B data.
	 * @param string $platform Platform identifier.
	 * @return array Comparison results.
	 */
	private function calculate_period_comparison( $data_a, $data_b, $platform ) {
		$comparison = array();

		switch ( $platform ) {
			case 'ga4':
				$metrics = array( 'sessions', 'activeUsers', 'screenPageViews', 'bounceRate', 'averageSessionDuration' );
				$totals_a = $this->ga4_metric_values( $data_a );
				$totals_b = $this->ga4_metric_values( $data_b );
				foreach ( $metrics as $metric ) {
					$comparison[ $metric ] = $this->build_metric_comparison( $totals_a[ $metric ] ?? null, $totals_b[ $metric ] ?? null );
				}
				break;

			case 'gsc':
				if ( ! empty( $data_a['rows'] ) && ! empty( $data_b['rows'] ) ) {
					$totals_a = $this->aggregate_gsc_totals( $data_a['rows'] );
					$totals_b = $this->aggregate_gsc_totals( $data_b['rows'] );

					foreach ( array( 'clicks', 'impressions', 'ctr', 'position' ) as $metric ) {
						$val_a = $totals_a[ $metric ] ?? 0;
						$val_b = $totals_b[ $metric ] ?? 0;

						$comparison[ $metric ] = array(
							'period_a'          => $val_a,
							'period_b'          => $val_b,
							'change'            => $val_b - $val_a,
							'percentage_change' => $this->calculate_percentage_change( $val_a, $val_b ),
						);
					}
				}
				break;

			case 'clarity':
				if ( is_array( $data_a ) && is_array( $data_b ) ) {
					foreach ( array( 'totalSessions', 'pagesPerSession', 'scrollDepth' ) as $metric ) {
						$comparison[ $metric ] = $this->build_metric_comparison(
							isset( $data_a[ $metric ] ) && is_numeric( $data_a[ $metric ] ) ? (float) $data_a[ $metric ] : null,
							isset( $data_b[ $metric ] ) && is_numeric( $data_b[ $metric ] ) ? (float) $data_b[ $metric ] : null
						);
					}
				}
				break;
		}

		return $comparison;
	}

	/**
	 * Read the whole-period metric values out of a GA4 report.
	 *
	 * Uses the requested `totals` and, for a report without dimensions (which GA4 answers with a
	 * single row of already-aggregated figures, rates included), that row. Never sums rows.
	 *
	 * @param array $data Parsed GA4 report.
	 * @return array Map of metric name => numeric string, only for metrics GA4 returned.
	 */
	private function ga4_metric_values( $data ) {
		if ( ! empty( $data['totals'] ) && is_array( $data['totals'] ) ) {
			return $data['totals'];
		}

		if ( isset( $data['rows'] ) && is_array( $data['rows'] ) && 1 === count( $data['rows'] ) && is_array( $data['rows'][0] ) ) {
			return $data['rows'][0];
		}

		return array();
	}

	/**
	 * Build one metric's comparison, leaving figures out when a period returned no value.
	 *
	 * @param float|string|null $val_a Period A value, or null when not returned.
	 * @param float|string|null $val_b Period B value, or null when not returned.
	 * @return array Comparison entry.
	 */
	private function build_metric_comparison( $val_a, $val_b ) {
		$val_a = is_numeric( $val_a ) ? (float) $val_a : null;
		$val_b = is_numeric( $val_b ) ? (float) $val_b : null;

		if ( null === $val_a || null === $val_b ) {
			return array(
				'period_a'          => $val_a,
				'period_b'          => $val_b,
				'change'            => null,
				'percentage_change' => null,
				'note'              => __( 'No data returned for this metric in one or both periods.', 'specflux-marketing-analytics-chat' ),
			);
		}

		return array(
			'period_a'          => $val_a,
			'period_b'          => $val_b,
			'change'            => $val_b - $val_a,
			'percentage_change' => $this->calculate_percentage_change( $val_a, $val_b ),
		);
	}

	/**
	 * Calculate percentage change between two values
	 *
	 * @param float $old_value Period A value.
	 * @param float $new_value Period B value.
	 * @return float Percentage change.
	 */
	public function calculate_percentage_change( $old_value, $new_value ) {
		if ( 0 === $old_value ) {
			return 0 === $new_value ? 0 : 100;
		}

		return round( ( ( $new_value - $old_value ) / $old_value ) * 100, 2 );
	}

	/**
	 * Aggregate GSC row totals
	 *
	 * @param array $rows GSC data rows.
	 * @return array Aggregated totals.
	 */
	private function aggregate_gsc_totals( $rows ) {
		$totals = array(
			'clicks'      => 0,
			'impressions' => 0,
			'ctr'         => 0,
			'position'    => 0,
		);

		$count = count( $rows );
		if ( 0 === $count ) {
			return $totals;
		}

		foreach ( $rows as $row ) {
			$totals['clicks']      += isset( $row['clicks'] ) ? (float) $row['clicks'] : 0;
			$totals['impressions'] += isset( $row['impressions'] ) ? (float) $row['impressions'] : 0;
			$totals['ctr']         += isset( $row['ctr'] ) ? (float) $row['ctr'] : 0;
			$totals['position']    += isset( $row['position'] ) ? (float) $row['position'] : 0;
		}

		$totals['ctr']      = $totals['ctr'] / $count;
		$totals['position'] = $totals['position'] / $count;

		return $totals;
	}

	/**
	 * Merge GA4 and GSC content data by URL path
	 *
	 * @param array $ga4_data GA4 report data.
	 * @param array $gsc_data GSC report data.
	 * @return array Merged content data.
	 */
	public function merge_content_data( $ga4_data, $gsc_data ) {
		$merged = array();

		// Index GA4 data by pagePath.
		if ( ! empty( $ga4_data['rows'] ) ) {
			foreach ( $ga4_data['rows'] as $row ) {
				$path = isset( $row['pagePath'] ) ? $row['pagePath'] : '';
				if ( empty( $path ) ) {
					continue;
				}

				$merged[ $path ] = array(
					'path'                   => $path,
					'title'                  => isset( $row['pageTitle'] ) ? $row['pageTitle'] : '',
					'screenPageViews'        => isset( $row['screenPageViews'] ) ? $row['screenPageViews'] : 0,
					'bounceRate'             => isset( $row['bounceRate'] ) ? $row['bounceRate'] : 0,
					'averageSessionDuration' => isset( $row['averageSessionDuration'] ) ? $row['averageSessionDuration'] : 0,
				);
			}
		}

		// Merge GSC data.
		if ( ! empty( $gsc_data['rows'] ) ) {
			foreach ( $gsc_data['rows'] as $row ) {
				$page_url = isset( $row['key'] ) ? $row['key'] : ( isset( $row['keys'][0] ) ? $row['keys'][0] : '' );
				if ( empty( $page_url ) ) {
					continue;
				}

				// Extract path from full URL.
				$path = wp_parse_url( $page_url, PHP_URL_PATH );
				if ( empty( $path ) ) {
					$path = $page_url;
				}

				if ( isset( $merged[ $path ] ) ) {
					$merged[ $path ]['clicks']      = isset( $row['clicks'] ) ? $row['clicks'] : 0;
					$merged[ $path ]['impressions'] = isset( $row['impressions'] ) ? $row['impressions'] : 0;
					$merged[ $path ]['ctr']         = isset( $row['ctr'] ) ? $row['ctr'] : 0;
					$merged[ $path ]['position']    = isset( $row['position'] ) ? $row['position'] : 0;
				} else {
					$merged[ $path ] = array(
						'path'        => $path,
						'title'       => '',
						'clicks'      => isset( $row['clicks'] ) ? $row['clicks'] : 0,
						'impressions' => isset( $row['impressions'] ) ? $row['impressions'] : 0,
						'ctr'         => isset( $row['ctr'] ) ? $row['ctr'] : 0,
						'position'    => isset( $row['position'] ) ? $row['position'] : 0,
					);
				}
			}
		}

		return array_values( $merged );
	}

	/**
	 * Get platform summary data for the report
	 *
	 * @param string $platform   Platform identifier.
	 * @param string $date_range Date range.
	 * @return array Summary data.
	 */
	private function get_platform_summary( $platform, $date_range ) {
		switch ( $platform ) {
			case 'ga4':
				$client = $this->get_ga4_client();
				return $client->run_report(
					array( 'sessions', 'activeUsers', 'screenPageViews', 'bounceRate', 'averageSessionDuration' ),
					array(),
					$date_range
				);

			case 'gsc':
				$client = $this->get_gsc_client();
				return $client->query_search_analytics( $date_range );

			case 'clarity':
				$client   = $this->get_clarity_client();
				$num_days = $this->parse_clarity_days( $date_range );
				return $client->get_insights( $num_days );

			default:
				return array();
		}
	}

	/**
	 * Generate key takeaways from platform data
	 *
	 * @param array $platform_data Data from all platforms.
	 * @return array Key takeaways.
	 */
	private function generate_takeaways( $platform_data ) {
		$takeaways = array();

		if ( isset( $platform_data['ga4']['totals'] ) ) {
			$totals = $platform_data['ga4']['totals'];
			if ( isset( $totals['sessions'] ) ) {
				$takeaways[] = sprintf(
					/* translators: %s: number of sessions */
					__( 'Total sessions: %s', 'specflux-marketing-analytics-chat' ),
					number_format( (float) $totals['sessions'] )
				);
			}
			if ( isset( $totals['activeUsers'] ) ) {
				$takeaways[] = sprintf(
					/* translators: %s: number of active users */
					__( 'Active users: %s', 'specflux-marketing-analytics-chat' ),
					number_format( (float) $totals['activeUsers'] )
				);
			}
		}

		if ( isset( $platform_data['gsc']['rows'] ) ) {
			$gsc_totals  = $this->aggregate_gsc_totals( $platform_data['gsc']['rows'] );
			$takeaways[] = sprintf(
				/* translators: %s: number of search clicks */
				__( 'Search clicks: %s', 'specflux-marketing-analytics-chat' ),
				number_format( $gsc_totals['clicks'] )
			);
			$takeaways[] = sprintf(
				/* translators: %s: number of search impressions */
				__( 'Search impressions: %s', 'specflux-marketing-analytics-chat' ),
				number_format( $gsc_totals['impressions'] )
			);
		}

		return $takeaways;
	}

	/**
	 * Format report as markdown
	 *
	 * @param array $report Report data.
	 * @return string Markdown formatted report.
	 */
	public function format_report_markdown( $report ) {
		$md  = "# Marketing Analytics Summary Report\n\n";
		$md .= sprintf( "**Date Range:** %s\n", $report['date_range'] );
		$md .= sprintf( "**Generated:** %s\n\n", $report['generated_at'] );

		// GA4 section.
		if ( isset( $report['platform_data']['ga4'] ) && ! isset( $report['platform_data']['ga4']['error'] ) ) {
			$md .= "## Google Analytics 4\n\n";
			$ga4 = $report['platform_data']['ga4'];

			if ( isset( $ga4['totals'] ) ) {
				$md .= "| Metric | Value |\n|--------|-------|\n";

				foreach ( $ga4['totals'] as $metric => $value ) {
					$md .= sprintf( "| %s | %s |\n", $metric, number_format( (float) $value, 2 ) );
				}

				$md .= "\n";
			}
		}

		// GSC section.
		if ( isset( $report['platform_data']['gsc'] ) && ! isset( $report['platform_data']['gsc']['error'] ) ) {
			$md .= "## Google Search Console\n\n";
			$gsc = $report['platform_data']['gsc'];

			if ( ! empty( $gsc['rows'] ) ) {
				$totals = $this->aggregate_gsc_totals( $gsc['rows'] );
				$md    .= "| Metric | Value |\n|--------|-------|\n";
				$md    .= sprintf( "| Clicks | %s |\n", number_format( $totals['clicks'] ) );
				$md    .= sprintf( "| Impressions | %s |\n", number_format( $totals['impressions'] ) );
				$md    .= sprintf( "| CTR | %s%% |\n", number_format( $totals['ctr'] * 100, 2 ) );
				$md    .= sprintf( "| Avg Position | %s |\n", number_format( $totals['position'], 1 ) );
				$md    .= "\n";
			}
		}

		// Clarity section.
		if ( isset( $report['platform_data']['clarity'] ) && ! isset( $report['platform_data']['clarity']['error'] ) && is_array( $report['platform_data']['clarity'] ) ) {
			$md     .= "## Microsoft Clarity\n\n";
			$clarity = $report['platform_data']['clarity'];
			$md     .= "| Metric | Value |\n|--------|-------|\n";

			if ( isset( $clarity['totalSessions'] ) ) {
				$md .= sprintf( "| Sessions | %s |\n", number_format( (float) $clarity['totalSessions'] ) );
			}
			if ( isset( $clarity['pagesPerSession'] ) ) {
				$md .= sprintf( "| Pages/Session | %s |\n", number_format( (float) $clarity['pagesPerSession'], 2 ) );
			}
			if ( isset( $clarity['scrollDepth'] ) ) {
				$md .= sprintf( "| Scroll Depth | %s%% |\n", number_format( (float) $clarity['scrollDepth'], 1 ) );
			}

			$md .= "\n";
		}

		// Key takeaways.
		if ( ! empty( $report['key_takeaways'] ) ) {
			$md .= "## Key Takeaways\n\n";
			foreach ( $report['key_takeaways'] as $takeaway ) {
				$md .= sprintf( "- %s\n", $takeaway );
			}
		}

		return $md;
	}

	/**
	 * Parse date range to Clarity-compatible number of days (1, 2, or 3)
	 *
	 * @param string $date_range Date range string.
	 * @return int Number of days (1, 2, or 3).
	 */
	private function parse_clarity_days( $date_range ) {
		if ( preg_match( '/^(\d+)daysAgo$/', $date_range, $matches ) ) {
			$days = absint( $matches[1] );
			if ( $days <= 1 ) {
				return 1;
			} elseif ( $days <= 2 ) {
				return 2;
			}
			return 3;
		}

		return 1;
	}
}
