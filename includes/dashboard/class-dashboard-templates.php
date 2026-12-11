<?php
/**
 * Dashboard templates
 *
 * Ready-made dashboards, written as data: for each tile a list of candidate
 * [ source id, shape ] pairs, a size and whether the tile is core. Nothing here
 * runs an ability. A template is turned into a layout by build(), which only
 * uses sources that exist in Tile_Source_Registry and checks every tile with
 * Tile_Service::validate() before the layout reaches storage.
 *
 * Which candidate a tile uses: the first whose source is available right now
 * (so Overview shows Google Analytics sessions on a site with Google Analytics and
 * the visitors of an on-site stats plugin on a site without it). When none is
 * available, a core tile is still placed with its first candidate, so it shows
 * "Not connected" with a Connect link; that is how people find out what they can
 * connect. An optional tile with no available source is left out. Core tiles are
 * the few that name what a template needs; optional tiles only appear once their
 * data exists, so no template is mostly empty.
 *
 * Other plugins add templates through the `specflux_mac_dashboard_templates` filter.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Registry and builder of dashboard templates.
 *
 * Template entry keys:
 * - id          (string)   Unique, lowercase [a-z0-9_].
 * - title       (string)   Name of the dashboard created from it.
 * - description (string)   One line for the template picker.
 * - needs       (string)   Optional. What the site needs for the template to fill up, shown when it is not ready.
 * - trigger     (string[]) Source ids; the template is "ready" (and made on the first visit) when any is available. Empty: always.
 * - auto        (bool)     Whether the first visit makes it when ready. Default true.
 * - tiles       (array[])  Each: `pick` (list of [ source id, shape ]), `size` (S, M or L), `core` (bool), optional `title`.
 */
class Dashboard_Templates {

	/**
	 * Id of the template every site gets.
	 */
	const OVERVIEW = 'overview';

	/**
	 * Columns each tile size takes on the 12-column grid.
	 */
	const COLUMNS = array(
		'S' => 4,
		'M' => 6,
		'L' => 12,
	);

	/**
	 * Tile validator.
	 *
	 * @var Tile_Service
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param Tile_Service|null $service Validator.
	 */
	public function __construct( ?Tile_Service $service = null ) {
		$this->service = $service ?? new Tile_Service();
	}

	/**
	 * The templates the plugin ships.
	 *
	 * @return array List of template entries.
	 */
	private static function core() {
		return array(
			array(
				'id'          => self::OVERVIEW,
				'title'       => __( 'Overview', 'specflux-marketing-analytics-chat' ),
				'description' => __( 'Traffic, search and your latest content.', 'specflux-marketing-analytics-chat' ),
				'trigger'     => array(),
				'tiles'       => array(
					self::tile( array( array( 'ga4_sessions', 'kpi' ), array( 'site_visitors', 'kpi' ) ), 'S', true ),
					self::tile( array( array( 'gsc_clicks', 'kpi' ) ), 'S', true ),
					self::tile( array( array( 'clarity_sessions', 'kpi' ) ), 'S', true ),
					self::tile( array( array( 'ga4_sessions', 'trend' ), array( 'site_visitors', 'trend' ) ), 'M', false ),
					self::tile( array( array( 'gsc_top_queries', 'table' ) ), 'M', false ),
					self::tile( array( array( 'top_content', 'table' ), array( 'content_inventory', 'table' ) ), 'L', false ),
				),
			),
			array(
				'id'          => 'store',
				'title'       => __( 'Store', 'specflux-marketing-analytics-chat' ),
				'description' => __( 'Revenue, orders, sales by source and the funnel.', 'specflux-marketing-analytics-chat' ),
				'needs'       => __( 'Needs WooCommerce, Easy Digital Downloads or SureCart', 'specflux-marketing-analytics-chat' ),
				'trigger'     => array( 'woo_revenue', 'edd_revenue', 'surecart_revenue' ),
				'tiles'       => array(
					self::tile( array( array( 'woo_revenue', 'kpi' ), array( 'edd_revenue', 'kpi' ), array( 'surecart_revenue', 'kpi' ) ), 'S', true ),
					self::tile( array( array( 'woo_orders', 'kpi' ), array( 'edd_orders', 'kpi' ), array( 'surecart_orders', 'kpi' ) ), 'S', true ),
					self::tile( array( array( 'woo_average_order_value', 'kpi' ) ), 'S', false ),
					self::tile( array( array( 'woo_sales_by_source', 'bar' ), array( 'edd_sales_by_source', 'bar' ), array( 'surecart_sales_by_source', 'bar' ) ), 'M', true ),
					self::tile( array( array( 'woo_funnel', 'funnel' ) ), 'M', false ),
					self::tile( array( array( 'edd_top_downloads', 'table' ) ), 'L', false ),
				),
			),
			array(
				'id'          => 'content_seo',
				'title'       => __( 'Content & SEO', 'specflux-marketing-analytics-chat' ),
				'description' => __( 'Search queries and pages, top content, SEO issues and Core Web Vitals.', 'specflux-marketing-analytics-chat' ),
				'needs'       => __( 'Needs Google Search Console', 'specflux-marketing-analytics-chat' ),
				'trigger'     => array( 'gsc_clicks' ),
				'tiles'       => array(
					self::tile( array( array( 'seo_issues', 'kpi' ) ), 'S', true ),
					self::tile( array( array( 'gsc_clicks', 'kpi' ) ), 'S', true ),
					self::tile( array( array( 'gsc_impressions', 'kpi' ) ), 'S', true ),
					self::tile( array( array( 'gsc_top_queries', 'table' ) ), 'M', true ),
					self::tile( array( array( 'gsc_top_pages', 'table' ) ), 'M', true ),
					self::tile( array( array( 'core_web_vitals', 'table' ) ), 'M', true ),
					self::tile( array( array( 'top_content', 'table' ) ), 'M', false ),
				),
			),
			array(
				'id'          => 'leads',
				'title'       => __( 'Leads', 'specflux-marketing-analytics-chat' ),
				'description' => __( 'Form entries by source and by page.', 'specflux-marketing-analytics-chat' ),
				'needs'       => __( 'Needs a form plugin such as Contact Form 7 or Gravity Forms', 'specflux-marketing-analytics-chat' ),
				'trigger'     => array( 'forms_entries' ),
				'tiles'       => array(
					self::tile( array( array( 'forms_entries', 'kpi' ) ), 'M', true ),
					self::tile( array( array( 'forms_lead_sources', 'bar' ) ), 'M', true ),
					self::tile( array( array( 'forms_leads_by_page', 'table' ) ), 'L', true ),
				),
			),
			array(
				'id'          => 'donations',
				'title'       => __( 'Donations', 'specflux-marketing-analytics-chat' ),
				'description' => __( 'Donations raised and where they came from.', 'specflux-marketing-analytics-chat' ),
				'needs'       => __( 'Needs GiveWP', 'specflux-marketing-analytics-chat' ),
				'trigger'     => array( 'give_donations_amount' ),
				'tiles'       => array(
					self::tile( array( array( 'give_donations_amount', 'kpi' ) ), 'M', true ),
					self::tile( array( array( 'give_donations_count', 'kpi' ) ), 'M', true ),
					self::tile( array( array( 'give_by_source', 'table' ) ), 'L', true ),
				),
			),
		);
	}

	/**
	 * A tile entry.
	 *
	 * @param array  $pick Candidates: list of [ source id, shape ].
	 * @param string $size S, M or L.
	 * @param bool   $core Whether the tile is placed even when none of its sources is available.
	 * @return array
	 */
	private static function tile( array $pick, $size, $core ) {
		return array(
			'pick' => $pick,
			'size' => $size,
			'core' => $core,
		);
	}

	/**
	 * Every valid template, core first, in order.
	 *
	 * @return array Map of id => entry.
	 */
	public static function all() {
		/**
		 * Filter the dashboard templates.
		 *
		 * Add an entry (see Dashboard_Templates for its keys) to offer a new template in "New dashboard". Entries
		 * with a missing or invalid key are skipped.
		 *
		 * @param array $templates List of template entries.
		 */
		$filtered = apply_filters( 'specflux_mac_dashboard_templates', self::core() );
		$filtered = is_array( $filtered ) ? $filtered : array();
		$out      = array();

		foreach ( $filtered as $entry ) {
			$clean = self::clean( $entry );
			if ( null !== $clean ) {
				$out[ $clean['id'] ] = $clean;
			}
		}

		return $out;
	}

	/**
	 * One template.
	 *
	 * @param mixed $id Template id.
	 * @return array|null
	 */
	public static function get( $id ) {
		$all = self::all();

		return ( is_string( $id ) && isset( $all[ $id ] ) ) ? $all[ $id ] : null;
	}

	/**
	 * Whether a template has data to show right now: any of its trigger sources is available, or it has none.
	 *
	 * @param array $template Template entry.
	 * @return bool
	 */
	public static function is_ready( array $template ) {
		if ( empty( $template['trigger'] ) ) {
			return true;
		}

		foreach ( $template['trigger'] as $id ) {
			$source = Tile_Source_Registry::get( $id );
			if ( null !== $source && Tile_Source_Registry::is_available( $source ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Templates the first visit creates: Overview, then every automatic template that is ready.
	 *
	 * @return string[] Template ids, Overview first.
	 */
	public static function for_first_visit() {
		$ids = array();

		foreach ( self::all() as $id => $template ) {
			if ( self::OVERVIEW === $id || ( $template['auto'] && ! empty( $template['trigger'] ) && self::is_ready( $template ) ) ) {
				$ids[] = $id;
			}
		}

		// Overview first, even when another plugin's template came before it.
		usort(
			$ids,
			static function ( $a, $b ) {
				return (int) ( self::OVERVIEW === $b ) <=> (int) ( self::OVERVIEW === $a );
			}
		);

		return $ids;
	}

	/**
	 * What the "New dashboard" dialog lists.
	 *
	 * @return array List of { id, title, description, ready, needs }.
	 */
	public static function for_picker() {
		$out = array();

		foreach ( self::all() as $template ) {
			$ready = self::is_ready( $template );
			$out[] = array(
				'id'          => $template['id'],
				'title'       => $template['title'],
				'description' => $template['description'],
				'ready'       => $ready,
				'needs'       => $ready ? '' : $template['needs'],
			);
		}

		return $out;
	}

	/**
	 * Turn a template into a clean layout.
	 *
	 * Every tile is checked with Tile_Service::validate(); a tile that fails is left out (a source another
	 * plugin changed under us must not stop the whole dashboard from being made). The result goes through
	 * Dashboard_Layout::sanitize(), so it is exactly what a saved layout looks like.
	 *
	 * @param string $id             Template id.
	 * @param bool   $only_available Leave out every tile whose data source is not available right now, core tiles included (the AI's dashboard proposals use this, so nothing it proposes shows "Not connected").
	 * @return array|WP_Error Clean layout, or unknown_template, or template_empty when no tile could be made.
	 */
	public function build( $id, $only_available = false ) {
		$template = self::get( $id );
		if ( null === $template ) {
			return new WP_Error( 'unknown_template', __( 'That template does not exist.', 'specflux-marketing-analytics-chat' ) );
		}

		$tiles = array();
		foreach ( $template['tiles'] as $spec ) {
			$tile = $this->resolve( $spec, $only_available );
			if ( null === $tile ) {
				continue;
			}

			if ( is_wp_error( $this->service->validate( $tile ) ) ) {
				continue;
			}

			$tile['id'] = 't' . $template['id'] . count( $tiles );
			$tiles[]    = $tile;
		}

		if ( empty( $tiles ) ) {
			return new WP_Error( 'template_empty', __( 'That template has nothing to show on this site.', 'specflux-marketing-analytics-chat' ) );
		}

		$tiles = $this->fill_rows( $tiles );

		$layout          = Dashboard_Layout::defaults();
		$layout['tiles'] = $tiles;

		// The tiles were just validated, so hand them over as already known and skip checking them twice.
		return Dashboard_Layout::sanitize( $layout, $tiles, $this->service );
	}

	/**
	 * Pick the candidate a tile uses.
	 *
	 * @param array $spec           Tile entry.
	 * @param bool  $only_available Leave the tile out when none of its sources is available.
	 * @return array|null A raw tile, or null when the tile is left out.
	 */
	private function resolve( array $spec, $only_available = false ) {
		$first = null;
		$chosen = null;

		foreach ( $spec['pick'] as $candidate ) {
			$source = Tile_Source_Registry::get( $candidate[0] );
			if ( null === $source || ! in_array( $candidate[1], $source['shapes'], true ) ) {
				continue;
			}

			if ( null === $first ) {
				$first = $candidate;
			}

			if ( Tile_Source_Registry::is_available( $source ) ) {
				$chosen = $candidate;
				break;
			}
		}

		if ( null === $chosen ) {
			// Nothing available: a core tile still goes in and shows "Not connected"; an optional one is left out.
			if ( $only_available || empty( $spec['core'] ) || null === $first ) {
				return null;
			}
			$chosen = $first;
		}

		return array(
			'source'  => $chosen[0],
			'shape'   => $chosen[1],
			'args'    => array(),
			'ability' => '',
			'title'   => $spec['title'] ?? '',
			'size'    => $spec['size'],
			'range'   => null,
			'compare' => null,
		);
	}

	/**
	 * Widen the tiles of a row that tiles left out have made short, so no half-empty row is left.
	 *
	 * Rows form as the grid places them: left to right, a tile that does not fit starts the next row. A lone
	 * tile becomes large (a lone number becomes medium, a number does not need the whole width); two tiles
	 * that fill 8 or 10 columns become two medium ones.
	 *
	 * @param array $tiles Raw tiles.
	 * @return array
	 */
	private function fill_rows( array $tiles ) {
		$rows = array();
		$row  = array();
		$used = 0;

		foreach ( array_keys( $tiles ) as $i ) {
			$cols = self::COLUMNS[ $tiles[ $i ]['size'] ];
			if ( $used + $cols > 12 ) {
				$rows[] = $row;
				$row    = array();
				$used   = 0;
			}
			$row[] = $i;
			$used += $cols;
		}
		$rows[] = $row;

		foreach ( $rows as $row ) {
			$sizes = array();
			foreach ( $row as $i ) {
				$sizes[] = $tiles[ $i ]['size'];
			}

			if ( 1 === count( $row ) ) {
				$tiles[ $row[0] ]['size'] = 'kpi' === $tiles[ $row[0] ]['shape'] ? 'M' : 'L';
			} elseif ( 2 === count( $row ) && 'L' !== $sizes[0] && 'L' !== $sizes[1] ) {
				$tiles[ $row[0] ]['size'] = 'M';
				$tiles[ $row[1] ]['size'] = 'M';
			}
		}

		return array_values( $tiles );
	}

	/**
	 * Validate one entry and fill in defaults.
	 *
	 * @param mixed $entry Raw entry.
	 * @return array|null
	 */
	private static function clean( $entry ) {
		if ( ! is_array( $entry ) ) {
			return null;
		}

		$id = $entry['id'] ?? null;
		if ( ! is_string( $id ) || ! preg_match( '/^[a-z0-9_]+$/', $id ) ) {
			return null;
		}

		if ( empty( $entry['title'] ) || ! is_string( $entry['title'] ) || empty( $entry['tiles'] ) || ! is_array( $entry['tiles'] ) ) {
			return null;
		}

		$tiles = array();
		foreach ( $entry['tiles'] as $tile ) {
			$pick = array();
			foreach ( (array) ( $tile['pick'] ?? array() ) as $candidate ) {
				if ( is_array( $candidate ) && isset( $candidate[0], $candidate[1] ) && is_string( $candidate[0] ) && is_string( $candidate[1] ) ) {
					$pick[] = array( $candidate[0], $candidate[1] );
				}
			}

			if ( empty( $pick ) ) {
				continue;
			}

			$size = isset( $tile['size'] ) && isset( self::COLUMNS[ $tile['size'] ] ) ? $tile['size'] : 'M';

			$tiles[] = array(
				'pick'  => $pick,
				'size'  => $size,
				'core'  => ! empty( $tile['core'] ),
				'title' => isset( $tile['title'] ) && is_string( $tile['title'] ) ? $tile['title'] : '',
			);
		}

		if ( empty( $tiles ) ) {
			return null;
		}

		return array(
			'id'          => $id,
			'title'       => $entry['title'],
			'description' => isset( $entry['description'] ) ? (string) $entry['description'] : '',
			'needs'       => isset( $entry['needs'] ) ? (string) $entry['needs'] : '',
			'trigger'     => array_values( array_filter( (array) ( $entry['trigger'] ?? array() ), 'is_string' ) ),
			'auto'        => ! array_key_exists( 'auto', $entry ) || ! empty( $entry['auto'] ),
			'tiles'       => $tiles,
		);
	}
}
