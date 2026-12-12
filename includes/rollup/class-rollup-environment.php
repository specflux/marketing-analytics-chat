<?php
/**
 * Environment check for the agency link
 *
 * The link endpoint insists on HTTPS, and the agency side refuses private addresses, except on a
 * development machine. "Development machine" means WordPress says so itself through
 * wp_get_environment_type() (the WP_ENVIRONMENT_TYPE constant or variable): `local` or `development`.
 * There is deliberately no filter here, so a plugin cannot switch the protection off.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Rollup;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Whether this site is a local or development site.
 */
class Rollup_Environment {

	/**
	 * Environment types that count as a development machine.
	 */
	const DEV_TYPES = array( 'local', 'development' );

	/**
	 * Whether WordPress reports a local or development environment.
	 *
	 * @return bool
	 */
	public static function is_dev() {
		$type = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';

		return in_array( $type, self::DEV_TYPES, true );
	}
}
