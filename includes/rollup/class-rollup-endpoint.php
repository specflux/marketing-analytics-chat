<?php
/**
 * Agency link endpoint
 *
 * GET /wp-json/specflux-mac/v1/rollup
 *
 * Returns the saved totals (see Rollup_Aggregates) of the dashboards an administrator chose to share.
 * Nothing else: it never runs an ability, never reads a credential and never returns a table row.
 *
 * Checks, in this order, each answering before the next one runs:
 *  1. HTTPS (403), except on a local or development site.
 *  2. Too many failed attempts from this address (429).
 *  3. A `Authorization: Bearer <secret>` header whose SHA-256 matches a stored link, compared with
 *     hash_equals() (401). A revoked link answers 401 with the code `specflux_mac_link_revoked`, which
 *     only the holder of the old secret can trigger.
 *  4. The link's own request limit (429, with Retry-After).
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Rollup;

use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * REST route for linked agencies.
 */
class Rollup_Endpoint {

	/**
	 * REST namespace.
	 */
	const REST_NAMESPACE = 'specflux-mac/v1';

	/**
	 * Route.
	 */
	const ROUTE = '/rollup';

	/**
	 * Transient prefix for the counters.
	 */
	const LIMIT_PREFIX = 'specflux_mac_rollup_rl_';

	/**
	 * Failed attempts one address may make per window.
	 */
	const FAIL_LIMIT = 10;

	/**
	 * Seconds in the failed-attempt window.
	 */
	const FAIL_WINDOW = 900;

	/**
	 * Requests one link may make per window.
	 */
	const LINK_LIMIT = 30;

	/**
	 * Seconds in the per-link window.
	 */
	const LINK_WINDOW = 600;

	/**
	 * Links.
	 *
	 * @var Site_Links
	 */
	private $links;

	/**
	 * Aggregates builder.
	 *
	 * @var Rollup_Aggregates|null
	 */
	private $aggregates;

	/**
	 * The link the current request authenticated as.
	 *
	 * @var array|null
	 */
	private $link = null;

	/**
	 * Constructor.
	 *
	 * @param Site_Links|null        $links      Links.
	 * @param Rollup_Aggregates|null $aggregates Aggregates builder.
	 */
	public function __construct( ?Site_Links $links = null, ?Rollup_Aggregates $aggregates = null ) {
		$this->links      = $links ?? new Site_Links();
		$this->aggregates = $aggregates;
	}

	/**
	 * Hook the route.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'decorate' ), 10, 3 );
	}

	/**
	 * Headers for every answer of this route: never cached, not indexed, and the standard hints for 401 and 429.
	 *
	 * @param mixed  $response Response (WP_REST_Response).
	 * @param mixed  $server   Server.
	 * @param object $request  Request.
	 * @return mixed
	 */
	public function decorate( $response, $server, $request ) {
		unset( $server );

		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || '/' . self::REST_NAMESPACE . self::ROUTE !== $request->get_route() || ! is_object( $response ) || ! method_exists( $response, 'header' ) ) {
			return $response;
		}

		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'X-Robots-Tag', 'noindex' );

		$status = method_exists( $response, 'get_status' ) ? (int) $response->get_status() : 200;
		$data   = method_exists( $response, 'get_data' ) ? $response->get_data() : array();

		if ( 401 === $status ) {
			$response->header( 'WWW-Authenticate', 'Bearer' );
		} elseif ( 429 === $status && is_array( $data ) && isset( $data['data']['retry_after'] ) ) {
			$response->header( 'Retry-After', (string) (int) $data['data']['retry_after'] );
		}

		return $response;
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function register_route() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
	}

	/**
	 * Permission callback: the whole authentication.
	 *
	 * @param object $request Request (WP_REST_Request).
	 * @return true|WP_Error
	 */
	public function permission( $request ) {
		$result = $this->authenticate(
			$this->bearer_from( $request ),
			self::remote_address(),
			is_ssl() || Rollup_Environment::is_dev()
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->link = $result;

		return true;
	}

	/**
	 * Route callback.
	 *
	 * @param object $request Request (WP_REST_Request).
	 * @return mixed WP_REST_Response.
	 */
	public function handle( $request ) {
		unset( $request );

		$link = $this->link;
		if ( null === $link ) {
			return new WP_Error( 'specflux_mac_unauthorized', __( 'Not authorised.', 'specflux-marketing-analytics-chat' ), array( 'status' => 401 ) );
		}

		$this->links->touch_used( $link['id'] );

		return rest_ensure_response( $this->data_for( $link ) );
	}

	/**
	 * Decide whether a request may have the totals.
	 *
	 * @param string|null $secret Secret taken from the Authorization header.
	 * @param string      $ip     Remote address (REMOTE_ADDR only; forwarding headers can be forged).
	 * @param bool        $secure Whether the request came over HTTPS (or this is a development site).
	 * @return array|WP_Error The link, or an error whose data carries the HTTP status.
	 */
	public function authenticate( $secret, $ip, $secure ) {
		if ( ! $secure ) {
			return new WP_Error(
				'specflux_mac_https_required',
				__( 'This address only answers over HTTPS.', 'specflux-marketing-analytics-chat' ),
				array( 'status' => 403 )
			);
		}

		$wait = $this->blocked_for( 'fail:' . $ip, self::FAIL_LIMIT, self::FAIL_WINDOW );
		if ( $wait > 0 ) {
			return $this->too_many( $wait );
		}

		$link = null === $secret ? null : $this->links->find_by_secret( $secret );

		if ( null === $link ) {
			$this->hit( 'fail:' . $ip, self::FAIL_WINDOW );

			return $this->unauthorized( 'specflux_mac_unauthorized' );
		}

		if ( $link['revoked_at'] > 0 ) {
			$this->hit( 'fail:' . $ip, self::FAIL_WINDOW );

			return $this->unauthorized( 'specflux_mac_link_revoked' );
		}

		/**
		 * Filter how many requests one agency link may make, and over how many seconds.
		 *
		 * @param int[] $limit { limit, window }.
		 * @param array $link  The link.
		 */
		$limit = (array) apply_filters( 'specflux_mac_rollup_link_rate_limit', array( self::LINK_LIMIT, self::LINK_WINDOW ), $link );
		$max   = max( 1, (int) ( $limit[0] ?? self::LINK_LIMIT ) );
		$span  = max( 60, (int) ( $limit[1] ?? self::LINK_WINDOW ) );

		$wait = $this->blocked_for( 'link:' . $link['id'], $max, $span );
		if ( $wait > 0 ) {
			return $this->too_many( $wait );
		}

		$this->hit( 'link:' . $link['id'], $span );

		return $link;
	}

	/**
	 * The totals for a link.
	 *
	 * @param array $link A link from Site_Links.
	 * @return array
	 */
	public function data_for( array $link ) {
		$aggregates = $this->aggregates ?? new Rollup_Aggregates();

		return $aggregates->build( $link['dashboards'] );
	}

	/**
	 * The secret from the Authorization header.
	 *
	 * @param object $request Request.
	 * @return string|null
	 */
	private function bearer_from( $request ) {
		$header = is_object( $request ) && method_exists( $request, 'get_header' ) ? $request->get_header( 'authorization' ) : null;

		if ( ! is_string( $header ) || '' === $header ) {
			// Some servers pass the header on under another name.
			$header = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) ) : '';
			if ( '' === $header && isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
				$header = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
			}
		}

		return self::parse_bearer( $header );
	}

	/**
	 * Pull the secret out of "Bearer <secret>".
	 *
	 * @param string $header Header value.
	 * @return string|null
	 */
	public static function parse_bearer( $header ) {
		if ( ! is_string( $header ) || 1 !== preg_match( '/^Bearer\s+(\S+)$/i', trim( $header ), $m ) ) {
			return null;
		}

		return strlen( $m[1] ) <= 200 ? $m[1] : null;
	}

	/**
	 * The caller's address. REMOTE_ADDR only: forwarding headers are chosen by the caller.
	 *
	 * @return string
	 */
	private static function remote_address() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return false === filter_var( $ip, FILTER_VALIDATE_IP ) ? 'unknown' : $ip;
	}

	/**
	 * Seconds until a counter allows another attempt; 0 means it is not over its limit.
	 *
	 * @param string $bucket Counter name.
	 * @param int    $limit  Attempts allowed per window.
	 * @param int    $window Window in seconds.
	 * @return int
	 */
	private function blocked_for( $bucket, $limit, $window ) {
		$entry = get_transient( $this->limit_key( $bucket ) );

		if ( is_array( $entry ) && (int) ( $entry['count'] ?? 0 ) >= $limit ) {
			return max( 1, (int) ( $entry['reset'] ?? time() + $window ) - time() );
		}

		return 0;
	}

	/**
	 * Count one attempt in a fixed window.
	 *
	 * @param string $bucket Counter name.
	 * @param int    $window Window in seconds.
	 * @return void
	 */
	private function hit( $bucket, $window ) {
		$key   = $this->limit_key( $bucket );
		$entry = get_transient( $key );
		$now   = time();

		if ( ! is_array( $entry ) || (int) ( $entry['reset'] ?? 0 ) <= $now ) {
			$entry = array(
				'count' => 0,
				'reset' => $now + $window,
			);
		}

		++$entry['count'];
		set_transient( $key, $entry, max( 1, (int) $entry['reset'] - $now ) );
	}

	/**
	 * Transient name for a counter (hashed, so addresses are not stored in clear).
	 *
	 * @param string $bucket Counter name.
	 * @return string
	 */
	private function limit_key( $bucket ) {
		return self::LIMIT_PREFIX . substr( hash( 'sha256', $bucket ), 0, 32 );
	}

	/**
	 * A 401.
	 *
	 * @param string $code Error code.
	 * @return WP_Error
	 */
	private function unauthorized( $code ) {
		return new WP_Error(
			$code,
			'specflux_mac_link_revoked' === $code
				? __( 'This link was revoked by the site owner.', 'specflux-marketing-analytics-chat' )
				: __( 'Not authorised.', 'specflux-marketing-analytics-chat' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * A 429.
	 *
	 * @param int $wait Seconds to wait.
	 * @return WP_Error
	 */
	private function too_many( $wait ) {
		return new WP_Error(
			'specflux_mac_rate_limited',
			__( 'Too many requests. Try again later.', 'specflux-marketing-analytics-chat' ),
			array(
				'status'      => 429,
				'retry_after' => (int) $wait,
			)
		);
	}
}
