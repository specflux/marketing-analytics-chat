<?php
/**
 * Ability result decoder
 *
 * Abilities in this plugin answer in three different envelopes, so a tile
 * source never reads a raw result: it is decoded here first.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Turns whatever `WP_Ability::execute()` returned into plain data or an error.
 *
 * Observed envelopes:
 * - Tool abilities built with Ability_Response::tool(): `{ content: [ { type: text, text: <JSON> } ], isError?: true }`.
 * - Resource abilities (ga4-overview, clarity-dashboard, gsc-overview): `{ contents: [ { uri, mimeType, text } ] }`.
 * - Cross-platform abilities: the data array itself, or `{ error: <message> }`.
 * - Core: a WP_Error (invalid input, no permission).
 */
class Ability_Result {

	/**
	 * Decode a raw ability result.
	 *
	 * @param mixed $raw Value returned by WP_Ability::execute().
	 * @return array{ok: bool, data: mixed, message: string, code: string} `data` is the decoded payload when `ok`; otherwise `message` and `code` say what went wrong.
	 */
	public static function decode( $raw ) {
		if ( is_wp_error( $raw ) ) {
			return self::failure( $raw->get_error_message(), (string) $raw->get_error_code() );
		}

		if ( is_array( $raw ) && isset( $raw['content'][0]['text'] ) && is_string( $raw['content'][0]['text'] ) ) {
			if ( ! empty( $raw['isError'] ) ) {
				return self::failure( self::strip_error_prefix( $raw['content'][0]['text'] ), 'ability_error' );
			}
			return self::from_json( $raw['content'][0]['text'] );
		}

		if ( is_array( $raw ) && isset( $raw['contents'][0]['text'] ) && is_string( $raw['contents'][0]['text'] ) ) {
			$entry = $raw['contents'][0];
			if ( isset( $entry['mimeType'] ) && 'application/json' !== $entry['mimeType'] ) {
				return self::failure( self::strip_error_prefix( $entry['text'] ), 'ability_error' );
			}
			return self::from_json( $entry['text'] );
		}

		if ( is_array( $raw ) && 1 === count( $raw ) && isset( $raw['error'] ) && is_string( $raw['error'] ) ) {
			return self::failure( $raw['error'], 'ability_error' );
		}

		return array(
			'ok'      => true,
			'data'    => $raw,
			'message' => '',
			'code'    => '',
		);
	}

	/**
	 * Decode the JSON text of an envelope.
	 *
	 * @param string $text JSON text.
	 * @return array
	 */
	private static function from_json( $text ) {
		$data = json_decode( $text, true );

		if ( null === $data && 'null' !== trim( $text ) ) {
			return self::failure( self::strip_error_prefix( $text ), 'not_json' );
		}

		return array(
			'ok'      => true,
			'data'    => $data,
			'message' => '',
			'code'    => '',
		);
	}

	/**
	 * Build a failed result.
	 *
	 * @param string $message Message.
	 * @param string $code    Code.
	 * @return array
	 */
	private static function failure( $message, $code ) {
		return array(
			'ok'      => false,
			'data'    => null,
			'message' => $message,
			'code'    => $code,
		);
	}

	/**
	 * Drop the "Error: " prefix Ability_Response::tool() puts on failures.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function strip_error_prefix( $text ) {
		return preg_replace( '/^Error:\s*/', '', trim( $text ) );
	}
}
