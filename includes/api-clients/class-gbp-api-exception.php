<?php
/**
 * Google Business Profile API exception
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\API_Clients;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * An error from the Business Profile APIs, with a plain-language message that says what to fix.
 *
 * The `kind` tells callers whether the whole connection is the problem (every
 * location would fail the same way) or only one location.
 */
class GBP_Api_Exception extends \Exception {

	const KIND_NOT_CONNECTED = 'not_connected';
	const KIND_AUTH          = 'auth';
	const KIND_API_DISABLED  = 'api_disabled';
	const KIND_NOT_APPROVED  = 'not_approved';
	const KIND_RATE_LIMITED  = 'rate_limited';
	const KIND_FORBIDDEN     = 'forbidden';
	const KIND_NOT_FOUND     = 'not_found';
	const KIND_BAD_REQUEST   = 'bad_request';
	const KIND_TRANSPORT     = 'transport';
	const KIND_OTHER         = 'other';

	/**
	 * Error kind
	 *
	 * @var string
	 */
	private $kind;

	/**
	 * Constructor
	 *
	 * @param string $kind    One of the KIND_ constants.
	 * @param string $message Message for the person using the plugin.
	 */
	public function __construct( $kind, $message ) {
		parent::__construct( $message );
		$this->kind = $kind;
	}

	/**
	 * Error kind
	 *
	 * @return string
	 */
	public function get_kind() {
		return $this->kind;
	}

	/**
	 * Whether every location would fail the same way (so there is no point asking for the rest).
	 *
	 * @return bool
	 */
	public function is_connection_wide() {
		return in_array(
			$this->kind,
			array( self::KIND_NOT_CONNECTED, self::KIND_AUTH, self::KIND_API_DISABLED, self::KIND_NOT_APPROVED, self::KIND_RATE_LIMITED, self::KIND_TRANSPORT ),
			true
		);
	}

	/**
	 * Friendly names for the Business Profile services, by service domain.
	 *
	 * @return array<string,string>
	 */
	private static function api_names() {
		return array(
			'mybusinessaccountmanagement.googleapis.com'  => 'My Business Account Management API',
			'mybusinessbusinessinformation.googleapis.com' => 'My Business Business Information API',
			'businessprofileperformance.googleapis.com'   => 'Business Profile Performance API',
			'mybusiness.googleapis.com'                   => 'Google My Business API',
		);
	}

	/**
	 * Map a Google error response to an exception.
	 *
	 * Google errors look like {"error":{"code":403,"message":"...","status":"PERMISSION_DENIED","details":[{"reason":"SERVICE_DISABLED","metadata":{"service":"..."}}]}}.
	 *
	 * @param int        $code HTTP status.
	 * @param array|null $body Decoded JSON body.
	 * @return GBP_Api_Exception
	 */
	public static function from_response( $code, $body ) {
		$error   = is_array( $body ) && isset( $body['error'] ) && is_array( $body['error'] ) ? $body['error'] : array();
		$status  = isset( $error['status'] ) ? (string) $error['status'] : '';
		$message = isset( $error['message'] ) ? (string) $error['message'] : '';
		$reason  = '';
		$service = '';
		$limit   = null;

		foreach ( isset( $error['details'] ) && is_array( $error['details'] ) ? $error['details'] : array() as $detail ) {
			if ( ! is_array( $detail ) ) {
				continue;
			}
			if ( isset( $detail['reason'] ) && '' === $reason ) {
				$reason = (string) $detail['reason'];
			}
			if ( isset( $detail['metadata']['service'] ) && '' === $service ) {
				$service = (string) $detail['metadata']['service'];
			}
			if ( isset( $detail['metadata']['quota_limit_value'] ) && null === $limit ) {
				$limit = (string) $detail['metadata']['quota_limit_value'];
			}
		}

		if ( '' === $service && preg_match( '#/apis/api/([a-z0-9.]+\.googleapis\.com)/#i', $message, $m ) ) {
			$service = strtolower( $m[1] );
		}

		$disabled = 'SERVICE_DISABLED' === $reason || false !== stripos( $message, 'has not been used in project' ) || false !== stripos( $message, 'is disabled' );

		if ( 403 === $code && $disabled ) {
			$names = self::api_names();
			$name  = isset( $names[ $service ] ) ? $names[ $service ] : __( 'Business Profile API', 'specflux-marketing-analytics-chat' );

			return new self(
				self::KIND_API_DISABLED,
				sprintf(
					/* translators: %s: Google API name, for example "My Business Account Management API". */
					__( 'The %1$s is not turned on in your Google Cloud project. In Google Cloud Console open APIs & Services > Library, search for "%1$s", click Enable, wait a minute, then try again.', 'specflux-marketing-analytics-chat' ),
					$name
				)
			);
		}

		if ( 429 === $code || 'RESOURCE_EXHAUSTED' === $status ) {
			// Quota 0 means Google has not approved the project for the Business Profile APIs yet.
			if ( '0' === $limit || false !== stripos( $message, 'limit: 0' ) || false !== stripos( $message, 'limit_value: 0' ) ) {
				return new self(
					self::KIND_NOT_APPROVED,
					__( 'Google has not approved your Google Cloud project for the Business Profile APIs yet (its quota is 0). Request API access with the form linked on the Connections screen, wait for Google\'s email, then try again.', 'specflux-marketing-analytics-chat' )
				);
			}

			return new self(
				self::KIND_RATE_LIMITED,
				__( 'Google is limiting requests to the Business Profile APIs right now. Wait a minute and try again.', 'specflux-marketing-analytics-chat' )
			);
		}

		if ( 403 === $code ) {
			return new self(
				self::KIND_FORBIDDEN,
				__( 'Google refused access. Either the Google account you signed in with is not an owner or manager of this Business Profile, or your Google Cloud project has not been approved for the Business Profile APIs. Check both, then try again.', 'specflux-marketing-analytics-chat' )
			);
		}

		if ( 401 === $code ) {
			return new self(
				self::KIND_AUTH,
				__( 'Google rejected the sign-in for Google Business Profile. Disconnect it and connect again.', 'specflux-marketing-analytics-chat' )
			);
		}

		if ( 404 === $code ) {
			return new self(
				self::KIND_NOT_FOUND,
				__( 'Google could not find that location. It may have been removed or you may have lost access to it.', 'specflux-marketing-analytics-chat' )
			);
		}

		if ( 400 === $code ) {
			return new self(
				self::KIND_BAD_REQUEST,
				sprintf(
					/* translators: %s: error text from Google. */
					__( 'Google did not accept the request: %s', 'specflux-marketing-analytics-chat' ),
					'' !== $message ? $message : 'HTTP 400'
				)
			);
		}

		return new self(
			self::KIND_OTHER,
			sprintf(
				/* translators: %s: error text from Google, or an HTTP status. */
				__( 'Google Business Profile returned an error: %s', 'specflux-marketing-analytics-chat' ),
				'' !== $message ? $message : 'HTTP ' . (int) $code
			)
		);
	}
}
