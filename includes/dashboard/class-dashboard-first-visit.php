<?php
/**
 * First visit
 *
 * The first time anyone opens the Dashboard page on a site that has no saved
 * dashboards, this makes "Overview" plus the template that matches each source
 * the site has (a shop plugin: Store; a forms plugin: Leads; GiveWP: Donations;
 * Search Console connected: Content & SEO).
 *
 * It happens once per site, ever. The first request to claim the site wins by
 * inserting a marker option with INSERT IGNORE (the pattern WordPress core's own
 * upgrade lock uses), which the database lets exactly one of two simultaneous
 * requests do. The marker is never removed, so deleting every dashboard later
 * leaves the page empty instead of bringing them back. Options live in the
 * current site's table, so on multisite every site has its own first visit.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Creates the starter dashboards once per site.
 */
class Dashboard_First_Visit {

	/**
	 * Marker option: present once the first visit has been claimed.
	 */
	const OPTION = 'specflux_mac_dashboards_started';

	/**
	 * Option holding the dashboard a user with no choice of their own sees first.
	 */
	const DEFAULT_OPTION = 'specflux_mac_default_dashboard';

	/**
	 * Store.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Templates.
	 *
	 * @var Dashboard_Templates
	 */
	private $templates;

	/**
	 * Claims the site: returns true for exactly one caller.
	 *
	 * @var callable
	 */
	private $claimer;

	/**
	 * Constructor.
	 *
	 * @param Dashboard_Store|null     $store     Store.
	 * @param Dashboard_Templates|null $templates Templates.
	 * @param callable|null            $claimer   `function (): bool`. Defaults to the database claim; tests pass their own.
	 */
	public function __construct( ?Dashboard_Store $store = null, ?Dashboard_Templates $templates = null, $claimer = null ) {
		$this->store     = $store ?? new Dashboard_Store();
		$this->templates = $templates ?? new Dashboard_Templates();
		$this->claimer   = is_callable( $claimer ) ? $claimer : array( $this, 'claim' );
	}

	/**
	 * Make the starter dashboards if this is the site's first visit.
	 *
	 * @param int $user_id User who opened the page; they land on Overview.
	 * @return int[] IDs of the dashboards made, Overview first; empty when nothing was made.
	 */
	public function maybe_run( $user_id = 0 ) {
		if ( false !== get_option( self::OPTION, false ) ) {
			return array();
		}

		if ( ! call_user_func( $this->claimer ) ) {
			return array();
		}

		// A site that already has dashboards (made before templates existed) keeps them untouched.
		if ( ! empty( $this->store->all() ) ) {
			return array();
		}

		$made = array();
		foreach ( Dashboard_Templates::for_first_visit() as $template_id ) {
			$layout = $this->templates->build( $template_id );
			if ( is_wp_error( $layout ) ) {
				continue;
			}

			$template = Dashboard_Templates::get( $template_id );
			$id       = $this->store->create( $template['title'], $layout );
			if ( ! is_wp_error( $id ) ) {
				$made[ $template_id ] = $id;
			}
		}

		if ( isset( $made[ Dashboard_Templates::OVERVIEW ] ) ) {
			update_option( self::DEFAULT_OPTION, $made[ Dashboard_Templates::OVERVIEW ], false );

			if ( (int) $user_id > 0 ) {
				update_user_meta( (int) $user_id, Dashboard_Page::USER_META, $made[ Dashboard_Templates::OVERVIEW ] );
			}
		}

		return array_values( $made );
	}

	/**
	 * Claim this site's first visit in the database.
	 *
	 * INSERT IGNORE adds the marker row only when none exists, so of two requests arriving together
	 * one gets a row affected and the other does not.
	 *
	 * @return bool Whether this request made the claim.
	 */
	public function claim() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- An atomic claim cannot go through the options API, whose add_option() overwrites a differing value; the table name is core's own.
		$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' )", self::OPTION, (string) time() ) );

		if ( 1 !== (int) $rows ) {
			return false;
		}

		// The row bypassed the options cache; drop what the cache believes about it.
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return true;
	}
}
