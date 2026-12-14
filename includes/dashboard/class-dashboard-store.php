<?php
/**
 * Dashboard storage
 *
 * Dashboards are posts of the private `specflux_mac_dash` type (no UI, no
 * menu, never public, no REST). The layout is a JSON string in post meta, so a
 * share link (Pro) or a schedule can point at a post ID, and deleting the post
 * deletes the layout with it. Capability checks belong to the callers (the
 * AJAX handlers and the page): this class only stores.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Custom post type registration and dashboard CRUD.
 */
class Dashboard_Store {

	/**
	 * Post type.
	 */
	const POST_TYPE = 'specflux_mac_dash';

	/**
	 * Post meta holding the layout JSON.
	 */
	const META_LAYOUT = '_specflux_mac_layout';

	/**
	 * Post meta holding the Unix time the dashboard was last opened (drives the warm job).
	 */
	const META_VIEWED = '_specflux_mac_viewed_at';

	/**
	 * Post meta holding the ID of the user who last opened the dashboard (the warm job runs as that user).
	 */
	const META_VIEWED_BY = '_specflux_mac_viewed_by';

	/**
	 * Longest dashboard name.
	 */
	const MAX_TITLE = 80;

	/**
	 * Register the post type.
	 *
	 * @return void
	 */
	public function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Dashboards', 'specflux-marketing-analytics-chat' ),
					'singular_name' => __( 'Dashboard', 'specflux-marketing-analytics-chat' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => true,
				'supports'            => array( 'title' ),
			)
		);
	}

	/**
	 * Every saved dashboard, newest layout names first by title. There is no limit.
	 *
	 * @return array List of { id, title }.
	 */
	public function all() {
		$posts = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		$list = array();
		foreach ( $posts as $post ) {
			$list[] = array(
				'id'    => (int) $post->ID,
				'title' => $this->title_of( $post ),
			);
		}

		return $list;
	}

	/**
	 * One dashboard.
	 *
	 * @param int $id Post ID.
	 * @return array|null { id, title, layout } or null when the ID is not a dashboard.
	 */
	public function get( $id ) {
		$post = $this->post( $id );
		if ( null === $post ) {
			return null;
		}

		return array(
			'id'     => (int) $post->ID,
			'title'  => $this->title_of( $post ),
			'layout' => $this->read_layout( (int) $post->ID ),
		);
	}

	/**
	 * Create a dashboard.
	 *
	 * @param string     $title  Name.
	 * @param array|null $layout Clean layout (see Dashboard_Layout::sanitize()), or null for an empty one.
	 * @return int|WP_Error New post ID.
	 */
	public function create( $title, ?array $layout = null ) {
		$title = $this->clean_title( $title );
		if ( '' === $title ) {
			return new WP_Error( 'invalid_title', __( 'Give the dashboard a name.', 'specflux-marketing-analytics-chat' ) );
		}

		$id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => wp_slash( $title ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$this->write_layout( (int) $id, $layout ?? Dashboard_Layout::defaults() );

		return (int) $id;
	}

	/**
	 * Rename a dashboard.
	 *
	 * @param int    $id    Post ID.
	 * @param string $title New name.
	 * @return true|WP_Error
	 */
	public function rename( $id, $title ) {
		if ( null === $this->post( $id ) ) {
			return new WP_Error( 'not_found', __( 'That dashboard no longer exists.', 'specflux-marketing-analytics-chat' ) );
		}

		$title = $this->clean_title( $title );
		if ( '' === $title ) {
			return new WP_Error( 'invalid_title', __( 'Give the dashboard a name.', 'specflux-marketing-analytics-chat' ) );
		}

		$result = wp_update_post(
			array(
				'ID'         => (int) $id,
				'post_title' => wp_slash( $title ),
			),
			true
		);

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Copy a dashboard with its layout.
	 *
	 * @param int $id Post ID to copy.
	 * @return int|WP_Error New post ID.
	 */
	public function duplicate( $id ) {
		$source = $this->get( $id );
		if ( null === $source ) {
			return new WP_Error( 'not_found', __( 'That dashboard no longer exists.', 'specflux-marketing-analytics-chat' ) );
		}

		/* translators: %s: the name of the dashboard being copied. */
		$title = sprintf( __( '%s (copy)', 'specflux-marketing-analytics-chat' ), $source['title'] );

		return $this->create( $title, $source['layout'] );
	}

	/**
	 * The dashboard to open after this one is deleted: the next in the switcher's order, else the one before it.
	 *
	 * @param int $id Post ID of the dashboard being removed.
	 * @return int The other dashboard's ID, or 0 when none would be left.
	 */
	public function neighbour_of( $id ) {
		$ids   = array_column( $this->all(), 'id' );
		$index = array_search( (int) $id, $ids, true );
		if ( false === $index ) {
			return 0;
		}

		return (int) ( $ids[ $index + 1 ] ?? ( $ids[ $index - 1 ] ?? 0 ) );
	}

	/**
	 * Delete a dashboard for good. WordPress removes its post meta with the post.
	 *
	 * @param int $id Post ID.
	 * @return true|WP_Error
	 */
	public function delete( $id ) {
		if ( null === $this->post( $id ) ) {
			return new WP_Error( 'not_found', __( 'That dashboard no longer exists.', 'specflux-marketing-analytics-chat' ) );
		}

		return false === wp_delete_post( (int) $id, true )
			? new WP_Error( 'delete_failed', __( 'The dashboard could not be deleted.', 'specflux-marketing-analytics-chat' ) )
			: true;
	}

	/**
	 * Validate and store a layout sent by the browser.
	 *
	 * @param int   $id     Post ID.
	 * @param mixed $layout Decoded layout.
	 * @return array|WP_Error The clean layout that was stored.
	 */
	public function save_layout( $id, $layout ) {
		$dashboard = $this->get( $id );
		if ( null === $dashboard ) {
			return new WP_Error( 'not_found', __( 'That dashboard no longer exists.', 'specflux-marketing-analytics-chat' ) );
		}

		$clean = Dashboard_Layout::sanitize( $layout, $dashboard['layout']['tiles'] );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$this->write_layout( (int) $id, $clean );

		return $clean;
	}

	/**
	 * Note that a dashboard was opened. Written at most every ten minutes.
	 *
	 * @param int $id Post ID.
	 * @return void
	 */
	public function touch_viewed( $id ) {
		if ( null === $this->post( $id ) ) {
			return;
		}

		$last = (int) get_post_meta( (int) $id, self::META_VIEWED, true );
		$user = (int) get_current_user_id();
		if ( time() - $last >= 10 * MINUTE_IN_SECONDS || (int) get_post_meta( (int) $id, self::META_VIEWED_BY, true ) !== $user ) {
			update_post_meta( (int) $id, self::META_VIEWED, time() );
			update_post_meta( (int) $id, self::META_VIEWED_BY, $user );
		}
	}

	/**
	 * Dashboards opened within a window, most recently opened first.
	 *
	 * @param int $seconds Window length; a week by default.
	 * @return array List of { id, title, layout, viewed_at, viewed_by }.
	 */
	public function recently_viewed( $seconds = WEEK_IN_SECONDS ) {
		$cutoff = time() - (int) $seconds;
		$out    = array();

		foreach ( $this->all() as $row ) {
			$viewed = (int) get_post_meta( $row['id'], self::META_VIEWED, true );
			if ( $viewed >= $cutoff ) {
				$out[] = array(
					'id'        => $row['id'],
					'title'     => $row['title'],
					'layout'    => $this->read_layout( $row['id'] ),
					'viewed_at' => $viewed,
					'viewed_by' => (int) get_post_meta( $row['id'], self::META_VIEWED_BY, true ),
				);
			}
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return $b['viewed_at'] <=> $a['viewed_at'];
			}
		);

		return $out;
	}

	/**
	 * The post, when the ID is one of ours.
	 *
	 * @param mixed $id Post ID.
	 * @return \WP_Post|null
	 */
	private function post( $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}

		$post = get_post( $id );

		return ( $post && self::POST_TYPE === $post->post_type && 'publish' === $post->post_status ) ? $post : null;
	}

	/**
	 * A dashboard's name as plain text.
	 *
	 * WordPress runs post titles through kses when the saving user lacks unfiltered_html (multisite admins,
	 * DISALLOW_UNFILTERED_HTML), which stores "&" as "&amp;". Names are plain text and are escaped where they
	 * are printed, so decode here: a name then reads the same whoever saved it, and JavaScript and JSON
	 * consumers (the Pin panel, the agency link) get "Content & SEO" rather than "Content &amp; SEO".
	 *
	 * @param \WP_Post $post Dashboard post.
	 * @return string
	 */
	private function title_of( $post ) {
		return wp_specialchars_decode( (string) $post->post_title, ENT_QUOTES );
	}

	/**
	 * Stored layout, or the defaults when it is missing or unreadable.
	 *
	 * @param int $id Post ID.
	 * @return array
	 */
	private function read_layout( $id ) {
		$raw     = get_post_meta( $id, self::META_LAYOUT, true );
		$decoded = Dashboard_Layout::decode( $raw );
		if ( is_wp_error( $decoded ) ) {
			return Dashboard_Layout::defaults();
		}

		$tiles = array();
		foreach ( (array) ( $decoded['tiles'] ?? array() ) as $tile ) {
			if ( is_array( $tile ) && ! empty( $tile['id'] ) && ! empty( $tile['source'] ) && ! empty( $tile['shape'] ) ) {
				$tiles[] = array_merge(
					array(
						'args'    => array(),
						'ability' => '',
						'title'   => '',
						'size'    => Dashboard_Layout::default_size( $tile['shape'] ),
						'range'   => null,
						'compare' => null,
					),
					$tile
				);
			}
		}

		return array(
			'version' => Dashboard_Layout::VERSION,
			'range'   => Dashboard_Range::sanitize( $decoded['range'] ?? null ) ?? Dashboard_Range::default_spec(),
			'compare' => array_key_exists( 'compare', $decoded ) ? (bool) $decoded['compare'] : true,
			'tiles'   => $tiles,
		);
	}

	/**
	 * Store a clean layout as JSON.
	 *
	 * @param int   $id     Post ID.
	 * @param array $layout Clean layout.
	 * @return void
	 */
	private function write_layout( $id, array $layout ) {
		update_post_meta( $id, self::META_LAYOUT, wp_slash( wp_json_encode( Dashboard_Layout::for_json( $layout ) ) ) );
	}

	/**
	 * A dashboard name: plain text, trimmed, not too long.
	 *
	 * @param mixed $title Raw name.
	 * @return string
	 */
	private function clean_title( $title ) {
		$title = is_string( $title ) ? trim( sanitize_text_field( $title ) ) : '';

		if ( strlen( $title ) > self::MAX_TITLE ) {
			$title = function_exists( 'mb_substr' ) ? mb_substr( $title, 0, self::MAX_TITLE ) : substr( $title, 0, self::MAX_TITLE );
		}

		return $title;
	}
}
