<?php
/**
 * Agency links (client site side)
 *
 * An administrator can let one agency read the cached totals of chosen dashboards. Each link is
 * a random 32-byte secret that is shown once, when the link is made, and never stored: only its
 * SHA-256 hash is. The secret has 256 bits of entropy, so a fast hash is enough (there is nothing
 * to guess), and the comparison on every request uses hash_equals().
 *
 * A revoked link keeps its hash so that the person who holds the old secret is told "revoked"
 * instead of a bare "unauthorised". Anyone without the secret cannot tell a revoked link from a
 * wrong one.
 *
 * Option `specflux_mac_site_links`: list of { id, label, hash, dashboards[], created_at, last_used_at, revoked_at }.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Rollup;

use Specflux_Marketing_Analytics\Dashboard\Dashboard_Store;
use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Creates, lists, revokes and verifies agency links.
 */
class Site_Links {

	/**
	 * Option name.
	 */
	const OPTION = 'specflux_mac_site_links';

	/**
	 * Prefix that marks a secret as ours (helps secret scanners and typo checks).
	 */
	const SECRET_PREFIX = 'smac_';

	/**
	 * Links one site may hold (revoked ones count until they are removed).
	 */
	const MAX_LINKS = 5;

	/**
	 * Dashboards one link may expose.
	 */
	const MAX_DASHBOARDS = 10;

	/**
	 * Longest label.
	 */
	const MAX_LABEL = 60;

	/**
	 * Dashboard store.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param Dashboard_Store|null $store Store.
	 */
	public function __construct( ?Dashboard_Store $store = null ) {
		$this->store = $store ?? new Dashboard_Store();
	}

	/**
	 * Whether a string looks like one of our secrets.
	 *
	 * @param mixed $secret Candidate.
	 * @return bool
	 */
	public static function is_secret_format( $secret ) {
		return is_string( $secret ) && 1 === preg_match( '/^' . self::SECRET_PREFIX . '[0-9a-f]{64}$/', $secret );
	}

	/**
	 * Hash stored for a secret.
	 *
	 * @param string $secret Secret.
	 * @return string 64 hex characters.
	 */
	public static function hash_secret( $secret ) {
		return hash( 'sha256', (string) $secret );
	}

	/**
	 * Every link, newest first. The hash is included (it is not a secret) but the secret never is.
	 *
	 * @return array[]
	 */
	public function all() {
		$stored = get_option( self::OPTION, array() );
		$links  = array();

		foreach ( is_array( $stored ) ? $stored : array() as $link ) {
			if ( ! is_array( $link ) || empty( $link['id'] ) || empty( $link['hash'] ) ) {
				continue;
			}

			$links[] = array(
				'id'           => (string) $link['id'],
				'label'        => (string) ( $link['label'] ?? '' ),
				'hash'         => (string) $link['hash'],
				'dashboards'   => array_values( array_unique( array_map( 'absint', (array) ( $link['dashboards'] ?? array() ) ) ) ),
				'created_at'   => (int) ( $link['created_at'] ?? 0 ),
				'last_used_at' => (int) ( $link['last_used_at'] ?? 0 ),
				'revoked_at'   => (int) ( $link['revoked_at'] ?? 0 ),
			);
		}

		usort(
			$links,
			static function ( $a, $b ) {
				return $b['created_at'] <=> $a['created_at'];
			}
		);

		return $links;
	}

	/**
	 * Links that are still active.
	 *
	 * @return array[]
	 */
	public function active() {
		return array_values(
			array_filter(
				$this->all(),
				static function ( $link ) {
					return 0 === $link['revoked_at'];
				}
			)
		);
	}

	/**
	 * Make a link.
	 *
	 * @param string $label      A name for the agency.
	 * @param array  $dashboards Dashboard post IDs to expose.
	 * @return array|WP_Error { link: array, secret: string }. The secret exists only in this return value.
	 */
	public function create( $label, array $dashboards ) {
		if ( count( $this->all() ) >= self::MAX_LINKS ) {
			return new WP_Error( 'too_many_links', __( 'Remove a link you no longer need before making another.', 'specflux-marketing-analytics-chat' ) );
		}

		$ids = $this->clean_dashboards( $dashboards );
		if ( empty( $ids ) ) {
			return new WP_Error( 'no_dashboards', __( 'Choose at least one dashboard to share.', 'specflux-marketing-analytics-chat' ) );
		}

		$label = $this->clean_label( $label );
		$token = self::SECRET_PREFIX . bin2hex( random_bytes( 32 ) );
		$link  = array(
			'id'           => 'l' . bin2hex( random_bytes( 4 ) ),
			'label'        => $label,
			'hash'         => self::hash_secret( $token ),
			'dashboards'   => $ids,
			'created_at'   => time(),
			'last_used_at' => 0,
			'revoked_at'   => 0,
		);

		$links   = $this->all();
		$links[] = $link;
		$this->save( $links );

		return array(
			'link'   => $link,
			'secret' => $token,
		);
	}

	/**
	 * Revoke a link. The agency's secret stops working at once.
	 *
	 * @param string $id Link ID.
	 * @return bool False when there is no such active link.
	 */
	public function revoke( $id ) {
		$links = $this->all();
		$found = false;

		foreach ( $links as $i => $link ) {
			if ( $link['id'] === (string) $id && 0 === $link['revoked_at'] ) {
				$links[ $i ]['revoked_at'] = time();
				$found                     = true;
			}
		}

		if ( $found ) {
			$this->save( $links );
		}

		return $found;
	}

	/**
	 * Delete a link record altogether.
	 *
	 * @param string $id Link ID.
	 * @return bool
	 */
	public function remove( $id ) {
		$links = $this->all();
		$kept  = array_values(
			array_filter(
				$links,
				static function ( $link ) use ( $id ) {
					return $link['id'] !== (string) $id;
				}
			)
		);

		if ( count( $kept ) === count( $links ) ) {
			return false;
		}

		$this->save( $kept );

		return true;
	}

	/**
	 * Change the dashboards an active link exposes.
	 *
	 * @param string $id         Link ID.
	 * @param array  $dashboards Dashboard post IDs.
	 * @return true|WP_Error
	 */
	public function set_dashboards( $id, array $dashboards ) {
		$ids = $this->clean_dashboards( $dashboards );
		if ( empty( $ids ) ) {
			return new WP_Error( 'no_dashboards', __( 'Choose at least one dashboard to share.', 'specflux-marketing-analytics-chat' ) );
		}

		$links = $this->all();
		foreach ( $links as $i => $link ) {
			if ( $link['id'] === (string) $id && 0 === $link['revoked_at'] ) {
				$links[ $i ]['dashboards'] = $ids;
				$this->save( $links );

				return true;
			}
		}

		return new WP_Error( 'no_such_link', __( 'That link no longer exists.', 'specflux-marketing-analytics-chat' ) );
	}

	/**
	 * The link a presented secret belongs to.
	 *
	 * Compares against every stored hash with hash_equals() and does not stop at the first match, so the
	 * time taken does not reveal which link (or how many) exist.
	 *
	 * @param string $secret Secret from the Authorization header.
	 * @return array|null The link (revoked ones too, check revoked_at), or null.
	 */
	public function find_by_secret( $secret ) {
		if ( ! self::is_secret_format( $secret ) ) {
			// Still do one comparison so a malformed token costs about the same as a wrong one.
			hash_equals( str_repeat( '0', 64 ), self::hash_secret( (string) $secret ) );

			return null;
		}

		$hash  = self::hash_secret( $secret );
		$match = null;

		foreach ( $this->all() as $link ) {
			if ( hash_equals( $link['hash'], $hash ) ) {
				$match = $link;
			}
		}

		return $match;
	}

	/**
	 * Note that a link was used (written at most every five minutes).
	 *
	 * @param string $id Link ID.
	 * @return void
	 */
	public function touch_used( $id ) {
		$links = $this->all();

		foreach ( $links as $i => $link ) {
			if ( $link['id'] === (string) $id && time() - $link['last_used_at'] >= 5 * MINUTE_IN_SECONDS ) {
				$links[ $i ]['last_used_at'] = time();
				$this->save( $links );

				return;
			}
		}
	}

	/**
	 * Dashboard IDs that active links expose, for the warm job.
	 *
	 * @return int[]
	 */
	public function shared_dashboard_ids() {
		$ids = array();

		foreach ( $this->active() as $link ) {
			$ids = array_merge( $ids, $link['dashboards'] );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Keep only IDs of dashboards that exist, up to the limit.
	 *
	 * @param array $ids Raw IDs.
	 * @return int[]
	 */
	private function clean_dashboards( array $ids ) {
		$clean = array();

		foreach ( $ids as $id ) {
			$id = absint( $id );
			if ( $id > 0 && ! in_array( $id, $clean, true ) && null !== $this->store->get( $id ) ) {
				$clean[] = $id;
			}
		}

		return array_slice( $clean, 0, self::MAX_DASHBOARDS );
	}

	/**
	 * A tidy label.
	 *
	 * @param string $label Raw label.
	 * @return string
	 */
	private function clean_label( $label ) {
		$label = sanitize_text_field( (string) $label );
		$label = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, self::MAX_LABEL ) : substr( $label, 0, self::MAX_LABEL );

		return '' === $label ? __( 'Agency', 'specflux-marketing-analytics-chat' ) : $label;
	}

	/**
	 * Store the list (never autoloaded).
	 *
	 * @param array[] $links Links.
	 * @return void
	 */
	private function save( array $links ) {
		update_option( self::OPTION, array_values( $links ), false );
	}
}
