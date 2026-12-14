<?php
/**
 * PHPUnit bootstrap file for Specflux Marketing Analytics Chat plugin tests.
 *
 * @package Specflux_Marketing_Analytics
 */

// Define WordPress constants for testing.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/wordpress/' );
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}

if ( ! defined( 'WP_DEBUG' ) ) {
	define( 'WP_DEBUG', true );
}

// WordPress database constants
if ( ! defined( 'DB_NAME' ) ) {
	define( 'DB_NAME', 'wordpress_test' );
}

if ( ! defined( 'DB_USER' ) ) {
	define( 'DB_USER', 'root' );
}

if ( ! defined( 'DB_PASSWORD' ) ) {
	define( 'DB_PASSWORD', '' );
}

if ( ! defined( 'DB_HOST' ) ) {
	define( 'DB_HOST', 'localhost' );
}

if ( ! defined( 'DB_CHARSET' ) ) {
	define( 'DB_CHARSET', 'utf8mb4' );
}

if ( ! defined( 'DB_COLLATE' ) ) {
	define( 'DB_COLLATE', '' );
}

// WordPress time constants
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
	define( 'WEEK_IN_SECONDS', 604800 );
}

if ( ! defined( 'MONTH_IN_SECONDS' ) ) {
	define( 'MONTH_IN_SECONDS', 2592000 );
}

if ( ! defined( 'YEAR_IN_SECONDS' ) ) {
	define( 'YEAR_IN_SECONDS', 31536000 );
}

// Define plugin constants.
define( 'SPECFLUX_MAC_VERSION', '1.0.0' );
define( 'SPECFLUX_MAC_PATH', dirname( __DIR__ ) . '/' );
define( 'SPECFLUX_MAC_URL', 'http://localhost/wp-content/plugins/specflux-marketing-analytics-chat/' );
define( 'SPECFLUX_MAC_BASENAME', 'specflux-marketing-analytics-chat/specflux-marketing-analytics-chat.php' );

// Load Composer autoloader.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Mock WP_Error class
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $errors    = array();
		public $error_data = array();

		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( empty( $code ) ) {
				return;
			}
			$this->errors[ $code ][] = $message;
			if ( ! empty( $data ) ) {
				$this->error_data[ $code ] = $data;
			}
		}

		public function get_error_codes() {
			return array_keys( $this->errors );
		}

		public function get_error_code() {
			$codes = $this->get_error_codes();
			return ! empty( $codes ) ? $codes[0] : '';
		}

		public function get_error_messages( $code = '' ) {
			if ( empty( $code ) ) {
				$all = array();
				foreach ( $this->errors as $messages ) {
					$all = array_merge( $all, $messages );
				}
				return $all;
			}
			return isset( $this->errors[ $code ] ) ? $this->errors[ $code ] : array();
		}

		public function get_error_message( $code = '' ) {
			if ( empty( $code ) ) {
				$code = $this->get_error_code();
			}
			$messages = $this->get_error_messages( $code );
			return ! empty( $messages ) ? $messages[0] : '';
		}

		public function get_error_data( $code = '' ) {
			if ( empty( $code ) ) {
				$code = $this->get_error_code();
			}
			return isset( $this->error_data[ $code ] ) ? $this->error_data[ $code ] : null;
		}

		public function add( $code, $message, $data = '' ) {
			$this->errors[ $code ][] = $message;
			if ( ! empty( $data ) ) {
				$this->error_data[ $code ] = $data;
			}
		}

		public function has_errors() {
			return ! empty( $this->errors );
		}
	}
}

// Mock WP_Http_Cookie class
if ( ! class_exists( 'WP_Http_Cookie' ) ) {
	class WP_Http_Cookie {
		public $name;
		public $value;

		public function __construct( $data = array() ) {
			$this->name  = $data['name'] ?? '';
			$this->value = $data['value'] ?? '';
		}
	}
}

// Mock WordPress role classes
if ( ! class_exists( 'WP_Role' ) ) {
	/**
	 * Mock WP_Role class.
	 */
	class WP_Role {
		/**
		 * Role name.
		 *
		 * @var string
		 */
		public $name;

		/**
		 * Role capabilities.
		 *
		 * @var array
		 */
		public $capabilities = array();

		/**
		 * Constructor.
		 *
		 * @param string $role Role name.
		 * @param array  $capabilities Role capabilities.
		 */
		public function __construct( $role, $capabilities = array() ) {
			$this->name         = $role;
			$this->capabilities = $capabilities;
		}

		/**
		 * Check if role has capability.
		 *
		 * @param string $cap Capability name.
		 * @return bool
		 */
		public function has_cap( $cap ) {
			return isset( $this->capabilities[ $cap ] ) && $this->capabilities[ $cap ];
		}

		/**
		 * Add capability to role.
		 *
		 * @param string $cap Capability name.
		 * @param bool   $grant Grant capability.
		 */
		public function add_cap( $cap, $grant = true ) {
			$this->capabilities[ $cap ] = $grant;
		}

		/**
		 * Remove capability from role.
		 *
		 * @param string $cap Capability name.
		 */
		public function remove_cap( $cap ) {
			unset( $this->capabilities[ $cap ] );
		}
	}
}

if ( ! class_exists( 'WP_Roles' ) ) {
	/**
	 * Mock WP_Roles class.
	 */
	class WP_Roles {
		/**
		 * List of roles.
		 *
		 * @var array
		 */
		public $roles = array();

		/**
		 * Role objects.
		 *
		 * @var array
		 */
		public $role_objects = array();

		/**
		 * Constructor.
		 */
		public function __construct() {
			// Initialize default WordPress roles
			$this->roles = array(
				'administrator' => array(
					'name'         => 'Administrator',
					'capabilities' => array(
						'manage_options' => true,
					),
				),
				'editor'        => array(
					'name'         => 'Editor',
					'capabilities' => array(
						'edit_posts' => true,
					),
				),
				'author'        => array(
					'name'         => 'Author',
					'capabilities' => array(
						'edit_posts' => true,
					),
				),
				'contributor'   => array(
					'name'         => 'Contributor',
					'capabilities' => array(
						'edit_posts' => true,
					),
				),
				'subscriber'    => array(
					'name'         => 'Subscriber',
					'capabilities' => array(
						'read' => true,
					),
				),
			);

			// Create role objects
			foreach ( $this->roles as $role_slug => $role_data ) {
				$this->role_objects[ $role_slug ] = new WP_Role( $role_slug, $role_data['capabilities'] );
			}
		}
	}
}

// Mock WordPress functions for unit tests.
if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Mock get_option function.
	 *
	 * @param string $option  Option name.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	function get_option( $option, $default = false ) {
		global $mock_options;
		return isset( $mock_options[ $option ] ) ? $mock_options[ $option ] : $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * Mock update_option function.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Option value.
	 * @param bool   $autoload Whether to autoload.
	 * @return bool
	 */
	function update_option( $option, $value, $autoload = null ) {
		global $mock_options;
		$mock_options[ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	/**
	 * Mock add_option function.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Option value.
	 * @param string $deprecated Deprecated.
	 * @param bool   $autoload Whether to autoload.
	 * @return bool
	 */
	function add_option( $option, $value = '', $deprecated = '', $autoload = 'yes' ) {
		global $mock_options;
		if ( isset( $mock_options[ $option ] ) ) {
			return false;
		}
		$mock_options[ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	/**
	 * Mock delete_option function.
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	function delete_option( $option ) {
		global $mock_options;
		if ( isset( $mock_options[ $option ] ) ) {
			unset( $mock_options[ $option ] );
			return true;
		}
		return false;
	}
}

if ( ! function_exists( 'maybe_unserialize' ) ) {
	/**
	 * Mock maybe_unserialize function.
	 *
	 * @param mixed $data Possibly serialized data.
	 * @return mixed
	 */
	function maybe_unserialize( $data ) {
		if ( is_string( $data ) && preg_match( '/^[aOsibd]:/', $data ) ) {
			$value = @unserialize( $data, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			return false === $value && 'b:0;' !== $data ? $data : $value;
		}
		return $data;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Mock wp_json_encode function.
	 *
	 * @param mixed $data Data to encode.
	 * @param int   $options JSON options.
	 * @param int   $depth Max depth.
	 * @return string|false
	 */
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Mock sanitize_text_field function.
	 *
	 * @param string $str String to sanitize.
	 * @return string
	 */
	function sanitize_text_field( $str ) {
		return trim( strip_tags( $str ) );
	}
}

if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $transient, $value, $expiration = 0 ) {
        global $mock_transients;
        $mock_transients[ $transient ] = array(
            'value'      => $value,
            'expiration' => time() + $expiration,
        );
        return true;
    }
}

if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $transient ) {
        global $mock_transients;
        if ( isset( $mock_transients[ $transient ] ) ) {
            $data = $mock_transients[ $transient ];
            if ( $data['expiration'] > time() ) {
                return $data['value'];
            }
        }
        return false;
    }
}

if ( ! function_exists( 'delete_transient' ) ) {
    function delete_transient( $transient ) {
        global $mock_transients;
        unset( $mock_transients[ $transient ] );
        return true;
    }
}

if ( ! function_exists( 'get_bloginfo' ) ) {
    function get_bloginfo( $show = '', $filter = 'raw' ) {
        $info = array(
            'version' => '7.0',
            'name'    => 'Test Blog',
            'admin_email' => 'admin@example.com',
            'url'     => 'https://example.com',
            'charset' => 'UTF-8',
        );
        return isset( $info[ $show ] ) ? $info[ $show ] : '';
    }
}

if ( ! function_exists( 'has_action' ) ) {
    function has_action( $hook_name, $callback = false ) {
        return false;
    }
}

if ( ! function_exists( 'has_filter' ) ) {
    function has_filter( $hook_name, $callback = false ) {
        return false;
    }
}

// Capability toggle for tests. Default true keeps the historic "always admin"
// behaviour; set to false to exercise insufficient-permission paths.
$mock_user_can = true;

if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $capability, ...$args ) {
        global $mock_user_can;
        $GLOBALS['mock_user_can_calls'][] = array_merge( array( $capability ), $args );
        // Tests can deny single capabilities via $GLOBALS['mock_denied_caps'].
        if ( in_array( $capability, (array) ( $GLOBALS['mock_denied_caps'] ?? array() ), true ) ) {
            return false;
        }
        return ( null === $mock_user_can ) ? true : (bool) $mock_user_can;
    }
}

if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $capability ) {
        global $mock_user_can;
        return ( null === $mock_user_can ) ? true : (bool) $mock_user_can;
    }
}

if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() {
        $GLOBALS['specflux_mac_test_current_user_calls'] = ( $GLOBALS['specflux_mac_test_current_user_calls'] ?? 0 ) + 1;
        return $GLOBALS['specflux_mac_test_user_id'] ?? 1; // Mock admin user unless a test switches user.
    }
}

// Nonce toggle for tests. Default true keeps the historic "always valid"
// behaviour; set to false to exercise failed-nonce paths.
$mock_nonce_valid = true;

if ( ! function_exists( 'wp_verify_nonce' ) ) {
    function wp_verify_nonce( $nonce, $action = -1 ) {
        global $mock_nonce_valid;
        return ( null === $mock_nonce_valid ) ? true : (bool) $mock_nonce_valid;
    }
}

if ( ! function_exists( 'sanitize_email' ) ) {
    function sanitize_email( $email ) {
        return filter_var( $email, FILTER_SANITIZE_EMAIL );
    }
}

if ( ! function_exists( 'wp_die' ) ) {
	/**
	 * Mock wp_die function.
	 *
	 * @param string $message Error message.
	 * @param string $title   Error title.
	 * @param array  $args    Additional arguments.
	 */
	function wp_die( $message = '', $title = '', $args = array() ) {
		if ( is_wp_error( $message ) ) {
			$message = $message->get_error_message();
		}
		throw new \Exception( $message );
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * Check if variable is a WordPress Error.
	 *
	 * @param mixed $thing Variable to check.
	 * @return bool
	 */
	function is_wp_error( $thing ) {
		return ( $thing instanceof \WP_Error );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	/**
	 * Mock esc_html function.
	 *
	 * @param string $text Text to escape.
	 * @return string
	 */
	function esc_html( $text ) {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	/**
	 * Mock esc_attr function.
	 *
	 * @param string $text Text to escape.
	 * @return string
	 */
	function esc_attr( $text ) {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	/**
	 * Mock esc_url function.
	 *
	 * @param string $url URL to escape.
	 * @return string
	 */
	function esc_url( $url ) {
		return filter_var( $url, FILTER_SANITIZE_URL );
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Mock __ function (translation).
	 *
	 * @param string $text   Text to translate.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( '_e' ) ) {
	/**
	 * Mock _e function (translation echo).
	 *
	 * @param string $text   Text to translate.
	 * @param string $domain Text domain.
	 */
	function _e( $text, $domain = 'default' ) {
		echo $text;
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	/**
	 * Mock esc_html__ function (translation with escaping).
	 *
	 * @param string $text   Text to translate.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function esc_html__( $text, $domain = 'default' ) {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	/**
	 * Mock esc_html_e function (translation with escaping, echo).
	 *
	 * @param string $text   Text to translate.
	 * @param string $domain Text domain.
	 */
	function esc_html_e( $text, $domain = 'default' ) {
		echo htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'wp_kses_post' ) ) {
	/**
	 * Mock wp_kses_post: drops script and style blocks, keeps the rest (enough to prove the call happens).
	 *
	 * @param string $data Content.
	 * @return string
	 */
	function wp_kses_post( $data ) {
		return preg_replace( '#<(script|style)\b.*?</\1>#is', '', (string) $data );
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	/**
	 * Mock esc_attr__ function.
	 *
	 * @param string $text   Text to translate.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function esc_attr__( $text, $domain = 'default' ) {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	/**
	 * Mock sanitize_title function.
	 *
	 * @param string $title The title to sanitize.
	 * @return string
	 */
	function sanitize_title( $title ) {
		$title = strtolower( $title );
		$title = preg_replace( '/[^a-z0-9\-]/', '-', $title );
		$title = preg_replace( '/-+/', '-', $title );
		return trim( $title, '-' );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	/**
	 * Mock sanitize_key function.
	 *
	 * @param string $key Key to sanitize.
	 * @return string
	 */
	function sanitize_key( $key ) {
		$key = strtolower( $key );
		$key = preg_replace( '/[^a-z0-9_\-]/', '', $key );
		return $key;
	}
}

if ( ! function_exists( 'absint' ) ) {
	/**
	 * Mock absint function (absolute integer).
	 *
	 * @param mixed $maybeint Value to convert.
	 * @return int
	 */
	function absint( $maybeint ) {
		return abs( (int) $maybeint );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Mock apply_filters function.
	 *
	 * @param string $hook_name Hook name.
	 * @param mixed  $value     Value to filter.
	 * @param mixed  ...$args   Additional arguments.
	 * @return mixed
	 */
	function apply_filters( $hook_name, $value, ...$args ) {
		// Unfiltered unless a test registers a callback in $GLOBALS['specflux_mac_test_filters'][ $hook_name ].
		if ( isset( $GLOBALS['specflux_mac_test_filters'][ $hook_name ] ) ) {
			return call_user_func( $GLOBALS['specflux_mac_test_filters'][ $hook_name ], $value, ...$args );
		}
		return $value;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	/**
	 * Mock do_action function.
	 *
	 * @param string $hook_name Hook name.
	 * @param mixed  ...$args   Additional arguments.
	 */
	function do_action( $hook_name, ...$args ) {
		// Record only; tests read $GLOBALS['specflux_mac_test_actions'] to see what fired.
		$GLOBALS['specflux_mac_test_actions'][] = array( $hook_name, $args );
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	/**
	 * Mock wp_next_scheduled function.
	 *
	 * @param string $hook Hook name.
	 * @param array  $args Hook arguments.
	 * @return false|int
	 */
	function wp_next_scheduled( $hook, $args = array() ) {
		// Tests can seed or inspect $GLOBALS['specflux_mac_test_cron'] (hook => timestamp).
		$by_args = $GLOBALS['specflux_mac_test_cron_args'][ $hook . '|' . serialize( $args ) ] ?? false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		if ( false !== $by_args ) {
			return $by_args;
		}
		return $GLOBALS['specflux_mac_test_cron'][ $hook ] ?? false;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	/**
	 * Mock wp_schedule_single_event function.
	 *
	 * @param int    $timestamp Timestamp.
	 * @param string $hook      Hook name.
	 * @param array  $args      Hook arguments.
	 * @return bool
	 */
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
		$GLOBALS['specflux_mac_test_cron_args'][ $hook . '|' . serialize( $args ) ] = $timestamp; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$GLOBALS['specflux_mac_test_single'][] = array( $hook, $args );
		return true;
	}
}

if ( ! function_exists( 'spawn_cron' ) ) {
	/**
	 * Mock spawn_cron function (counts calls).
	 *
	 * @return bool
	 */
	function spawn_cron() {
		$GLOBALS['specflux_mac_test_spawn_cron'] = ( $GLOBALS['specflux_mac_test_spawn_cron'] ?? 0 ) + 1;
		return true;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	/**
	 * Mock wp_schedule_event function.
	 *
	 * @param int    $timestamp Timestamp.
	 * @param string $recurrence Recurrence.
	 * @param string $hook Hook name.
	 * @param array  $args Hook arguments.
	 * @return bool
	 */
	function wp_schedule_event( $timestamp, $recurrence, $hook, $args = array() ) {
		$GLOBALS['specflux_mac_test_cron'][ $hook ] = $timestamp;
		$GLOBALS['specflux_mac_test_cron_log'][]    = array( $timestamp, $recurrence, $hook );
		return true;
	}
}

if ( ! function_exists( 'wp_roles' ) ) {
	/**
	 * Mock wp_roles function.
	 *
	 * @return WP_Roles
	 */
	function wp_roles() {
		static $wp_roles = null;
		if ( null === $wp_roles ) {
			$wp_roles = new WP_Roles();
		}
		return $wp_roles;
	}
}

if ( ! function_exists( 'get_role' ) ) {
	/**
	 * Mock get_role function.
	 *
	 * @param string $role Role name.
	 * @return WP_Role|null
	 */
	function get_role( $role ) {
		$wp_roles = wp_roles();
		if ( isset( $wp_roles->role_objects[ $role ] ) ) {
			return $wp_roles->role_objects[ $role ];
		}
		return null;
	}
}

if ( ! function_exists( 'flush_rewrite_rules' ) ) {
	/**
	 * Mock flush_rewrite_rules function.
	 *
	 * @param bool $hard Whether to flush hard.
	 */
	function flush_rewrite_rules( $hard = true ) {
		// In tests, do nothing
	}
}

if ( ! function_exists( 'dbDelta' ) ) {
	/**
	 * Mock dbDelta function.
	 *
	 * @param string|array $queries SQL queries.
	 * @return array
	 */
	function dbDelta( $queries ) {
		// Record the SQL (and the table prefix active at the time) for assertions.
		global $wpdb;
		$GLOBALS['specflux_mac_test_dbdelta'][] = array(
			'prefix' => $wpdb->prefix,
			'sql'    => $queries,
		);
		return array();
	}
}

// Mock global $wpdb
global $wpdb;
if ( ! isset( $wpdb ) ) {
    $wpdb = new class {
        public $prefix = 'wp_';
        public $options = 'wp_options';
        public $insert_id = 0;

        /**
         * Every SQL string passed to query(), so tests can assert side effects.
         *
         * @var array
         */
        public $queries = array();

        public function query( $query ) {
            $this->queries[] = $query;
            return true;
        }

        public function get_results( $query, $output = OBJECT ) {
            return array();
        }

        public function get_var( $query, $x = 0, $y = 0 ) {
            return null;
        }

        public function prepare( $query, ...$args ) {
            return $query;
        }

        public function get_row( $query, $output = OBJECT, $y = 0 ) {
            return null;
        }

        public function insert( $table, $data, $format = null ) {
            return true;
        }

        public function update( $table, $data, $where, $format = null, $where_format = null ) {
            return true;
        }

        public function delete( $table, $where, $where_format = null ) {
            return true;
        }

        public function esc_like( $text ) {
            return addcslashes( $text, '_%\\' );
        }

        public function get_blog_prefix( $blog_id = null ) {
            return ( 1 === (int) $blog_id ) ? 'wp_' : 'wp_' . (int) $blog_id . '_';
        }

        public function get_charset_collate() {
            return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        }
    };
}

// Initialize mock transients array
$mock_transients = array();

// Mock WordPress object cache functions
if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
		global $mock_cache;
		$cache_key = $group . ':' . $key;
		if ( isset( $mock_cache[ $cache_key ] ) ) {
			$found = true;
			return $mock_cache[ $cache_key ];
		}
		$found = false;
		return false;
	}
}

if ( ! function_exists( 'wp_cache_set' ) ) {
	function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
		global $mock_cache;
		$mock_cache[ $group . ':' . $key ] = $data;
		return true;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		global $mock_cache;
		unset( $mock_cache[ $group . ':' . $key ] );
		return true;
	}
}

$mock_cache = array();

if ( ! function_exists( 'admin_url' ) ) {
	/**
	 * Mock admin_url function.
	 *
	 * @param string $path Path relative to admin URL.
	 * @param string $scheme URL scheme.
	 * @return string
	 */
	function admin_url( $path = '', $scheme = 'admin' ) {
		$url = 'http://localhost/wp-admin/';
		if ( ! empty( $path ) ) {
			$url .= ltrim( $path, '/' );
		}
		return $url;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Mock wp_parse_url function.
	 *
	 * @param string $url       URL to parse.
	 * @param int    $component Component to retrieve.
	 * @return mixed
	 */
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( 'current_time' ) ) {
	/**
	 * Mock current_time function.
	 *
	 * @param string $type    Type of time to retrieve.
	 * @param bool   $gmt     Whether to use GMT.
	 * @return string|int
	 */
	function current_time( $type, $gmt = false ) {
		if ( 'timestamp' === $type || 'U' === $type ) {
			return time();
		}
		return gmdate( $type );
	}
}

if ( ! function_exists( 'esc_sql' ) ) {
	function esc_sql( $data ) {
		if ( is_array( $data ) ) {
			return array_map( 'esc_sql', $data );
		}
		return addslashes( $data );
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
		// In tests, track registered hooks but don't execute them.
		global $mock_actions;
		if ( ! isset( $mock_actions ) ) {
			$mock_actions = array();
		}
		$mock_actions[] = array(
			'hook'     => $hook_name,
			'callback' => $callback,
			'priority' => $priority,
		);
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
		global $mock_filters;
		if ( ! isset( $mock_filters ) ) {
			$mock_filters = array();
		}
		$mock_filters[] = array(
			'hook'     => $hook_name,
			'callback' => $callback,
			'priority' => $priority,
		);
		return true;
	}
}

if ( ! function_exists( 'add_menu_page' ) ) {
	function add_menu_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon_url = '', $position = null ) {
		return $menu_slug;
	}
}

if ( ! function_exists( 'add_submenu_page' ) ) {
	function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ) {
		return $menu_slug;
	}
}

if ( ! function_exists( 'register_activation_hook' ) ) {
	function register_activation_hook( $file, $callback ) {
		// In tests, do nothing.
	}
}

if ( ! function_exists( 'register_deactivation_hook' ) ) {
	function register_deactivation_hook( $file, $callback ) {
		// In tests, do nothing.
	}
}

if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return true;
	}
}

if ( ! function_exists( 'get_current_screen' ) ) {
	/**
	 * Mock get_current_screen function.
	 *
	 * Tests set $GLOBALS['mock_current_screen'] to an object with an `id`
	 * property (or leave it null to simulate "no screen").
	 *
	 * @return object|null
	 */
	function get_current_screen() {
		return isset( $GLOBALS['mock_current_screen'] ) ? $GLOBALS['mock_current_screen'] : null;
	}
}

if ( ! function_exists( 'is_plugin_active' ) ) {
	function is_plugin_active( $plugin ) {
		return true;
	}
}

if ( ! function_exists( 'wp_trim_words' ) ) {
	function wp_trim_words( $text, $num_words = 55, $more = '&hellip;' ) {
		$words = explode( ' ', $text );
		if ( count( $words ) > $num_words ) {
			$words = array_slice( $words, 0, $num_words );
			$text  = implode( ' ', $words ) . $more;
		}
		return $text;
	}
}

if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $number, $domain = 'default' ) {
		return ( 1 === (int) $number ) ? $single : $plural;
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'map_deep' ) ) {
	function map_deep( $value, $callback ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $index => $item ) {
				$value[ $index ] = map_deep( $item, $callback );
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $property => $item ) {
				$value->$property = map_deep( $item, $callback );
			}
			return $value;
		}
		return call_user_func( $callback, $value );
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, (int) $decimals );
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) {
		return 'mock_nonce_' . $action;
	}
}

if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'http://localhost/wp-json/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand( $min = 0, $max = 0 ) {
		return random_int( $min, $max );
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	/**
	 * Mock wp_remote_post. Tests may set $GLOBALS['mock_http_handler'] to a
	 * callable( $url, $args ) returning array( 'response' => array( 'code' => int ), 'body' => string )
	 * or a WP_Error; every call is appended to $GLOBALS['mock_http_requests'].
	 */
	function wp_remote_post( $url, $args = array() ) {
		$GLOBALS['mock_http_requests'][] = array(
			'url'  => $url,
			'args' => $args,
		);
		if ( ! empty( $GLOBALS['mock_http_handler'] ) && is_callable( $GLOBALS['mock_http_handler'] ) ) {
			return call_user_func( $GLOBALS['mock_http_handler'], $url, $args );
		}
		return new \WP_Error( 'http_request_not_executed', 'Mock: HTTP requests not available in tests' );
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	/**
	 * Mock wp_remote_get. Shares $GLOBALS['mock_http_handler'] and
	 * $GLOBALS['mock_http_requests'] with wp_remote_post.
	 */
	function wp_remote_get( $url, $args = array() ) {
		return wp_remote_post( $url, $args );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		if ( is_wp_error( $response ) ) {
			return '';
		}
		return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 200;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		if ( is_wp_error( $response ) ) {
			return '';
		}
		return isset( $response['body'] ) ? (string) $response['body'] : '';
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
		$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
		$out   = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
		}
		return $out;
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url, $protocols = null ) {
		return $url;
	}
}

if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $value ) {
		return rtrim( $value, '/\\' );
	}
}

if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success( $data = null, $status_code = null ) {
		// Would normally exit; record the payload so tests can inspect it.
		global $mock_json_responses;
		if ( ! is_array( $mock_json_responses ) ) {
			$mock_json_responses = array();
		}
		$mock_json_responses[] = array(
			'success' => true,
			'data'    => $data,
			'status'  => $status_code,
		);
	}
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error( $data = null, $status_code = null ) {
		// Would normally exit; record the payload so tests can inspect it.
		global $mock_json_responses;
		if ( ! is_array( $mock_json_responses ) ) {
			$mock_json_responses = array();
		}
		$mock_json_responses[] = array(
			'success' => false,
			'data'    => $data,
			'status'  => $status_code,
		);
	}
}

if ( ! function_exists( 'check_ajax_referer' ) ) {
	function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
		global $mock_nonce_valid;
		if ( false === $mock_nonce_valid ) {
			// The real function dies with a -1 response; tests catch this instead.
			throw new \RuntimeException( 'check_ajax_referer failed' );
		}
		return 1; // Mock as a valid, freshly generated nonce.
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $str ) {
		return trim( strip_tags( (string) $str ) );
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
		$GLOBALS['mock_enqueued_scripts'][ $handle ] = $deps;
	}
}

if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
		$GLOBALS['mock_enqueued_styles'][ $handle ] = $deps;
	}
}

if ( ! function_exists( 'wp_register_script' ) ) {
	function wp_register_script( $handle, $src, $deps = array(), $ver = false, $args = array() ) {
		// In tests, do nothing.
	}
}

if ( ! function_exists( 'wp_register_style' ) ) {
	function wp_register_style( $handle, $src, $deps = array(), $ver = false, $media = 'all' ) {
		// In tests, do nothing.
	}
}

if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( $handle, $object_name, $l10n ) {
		return true;
	}
}

if ( ! function_exists( 'plugin_dir_path' ) ) {
	function plugin_dir_path( $file ) {
		return trailingslashit( dirname( $file ) );
	}
}

if ( ! function_exists( 'plugin_dir_url' ) ) {
	function plugin_dir_url( $file ) {
		return 'http://localhost/wp-content/plugins/' . basename( dirname( $file ) ) . '/';
	}
}

if ( ! function_exists( 'plugin_basename' ) ) {
	function plugin_basename( $file ) {
		$dir = basename( dirname( $file ) );
		return $dir . '/' . basename( $file );
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $string ) {
		return rtrim( $string, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'wp_register_ability' ) ) {
	/**
	 * Mock wp_register_ability function.
	 *
	 * Tracks registered abilities via the Abilities_Registrar for introspection.
	 *
	 * @param string $name   Ability name.
	 * @param array  $config Ability configuration.
	 * @return bool
	 */
	function wp_register_ability( $name, $config = array() ) {
		\Specflux_Marketing_Analytics\Abilities\Abilities_Registrar::track_ability( $name, $config );
		return true;
	}
}

if ( ! function_exists( 'wp_register_ability_category' ) ) {
	/**
	 * Mock wp_register_ability_category function.
	 *
	 * @param string $name   Category name.
	 * @param array  $config Category configuration.
	 * @return bool
	 */
	function wp_register_ability_category( $name, $config = array() ) {
		return true;
	}
}

if ( ! function_exists( 'wp_add_dashboard_widget' ) ) {
	/**
	 * Mock wp_add_dashboard_widget function.
	 *
	 * @param string   $widget_id Widget ID.
	 * @param string   $widget_name Widget name.
	 * @param callable $callback Render callback.
	 * @param callable $control_callback Optional control callback.
	 * @param array    $callback_args Optional callback args.
	 * @param string   $context Dashboard context.
	 * @param string   $priority Widget priority.
	 * @return void
	 */
	function wp_add_dashboard_widget( $widget_id, $widget_name, $callback, $control_callback = null, $callback_args = null, $context = 'normal', $priority = 'core' ) {
		// In tests, do nothing
	}
}

// Post helpers used by the post stats column. Tests populate
// $mock_posts[ $id ] = array( 'status' => 'publish', 'url' => '...', 'title' => '...' ).
$mock_posts = array();

if ( ! function_exists( 'get_post_types' ) ) {
	function get_post_types( $args = array() ) {
		return array( 'post' => 'post', 'page' => 'page', 'attachment' => 'attachment' );
	}
}

if ( ! function_exists( 'get_the_ID' ) ) {
	function get_the_ID() {
		return $GLOBALS['mock_current_post_id'] ?? false;
	}
}

if ( ! function_exists( 'wp_set_script_translations' ) ) {
	function wp_set_script_translations( $handle, $domain = 'default', $path = '' ) {
		$GLOBALS['mock_script_translations'][ $handle ] = $domain;
		return true;
	}
}

if ( ! function_exists( 'wp_add_inline_script' ) ) {
	function wp_add_inline_script( $handle, $data, $position = 'after' ) {
		$GLOBALS['mock_inline_scripts'][ $handle ] = $data;
		return true;
	}
}

if ( ! function_exists( 'get_post_status' ) ) {
	function get_post_status( $post_id ) {
		global $mock_posts;
		return $mock_posts[ $post_id ]['status'] ?? false;
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post_id ) {
		global $mock_posts;
		return $mock_posts[ $post_id ]['url'] ?? false;
	}
}

if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( $post_id ) {
		global $mock_posts;
		return $mock_posts[ $post_id ]['title'] ?? '';
	}
}

if ( ! function_exists( 'wp_make_link_relative' ) ) {
	function wp_make_link_relative( $link ) {
		return preg_replace( '|^(https?:)?//[^/]+(/?.*)|i', '$2', $link );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}

// Post meta and post type helpers used by the SEO plugin reader. Tests populate
// $mock_post_meta[ $post_id ][ $meta_key ] = value and $mock_posts[ $id ]['type'].
$mock_post_meta = array();

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		global $mock_post_meta;
		$value = $mock_post_meta[ $post_id ][ $key ] ?? '';
		return $single ? $value : array( $value );
	}
}

if ( ! function_exists( 'is_serialized' ) ) {
	function is_serialized( $data, $strict = true ) {
		if ( ! is_string( $data ) ) {
			return false;
		}
		$data = trim( $data );
		return 'N;' === $data || (bool) preg_match( '/^[aOsbidCE]:[0-9]*[:;{"]/', $data );
	}
}

if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( $post_id ) {
		global $mock_posts;
		return $mock_posts[ $post_id ]['type'] ?? false;
	}
}

// Mocks used by the weekly summary tests.
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	/**
	 * Mock wp_clear_scheduled_hook function.
	 *
	 * @param string $hook Hook name.
	 * @return int
	 */
	function wp_clear_scheduled_hook( $hook ) {
		unset( $GLOBALS['specflux_mac_test_cron'][ $hook ] );
		return 1;
	}
}

if ( ! function_exists( 'wp_timezone' ) ) {
	/**
	 * Mock wp_timezone function. Tests set $GLOBALS['specflux_mac_test_timezone'].
	 *
	 * @return DateTimeZone
	 */
	function wp_timezone() {
		return new DateTimeZone( $GLOBALS['specflux_mac_test_timezone'] ?? 'UTC' );
	}
}

if ( ! function_exists( 'is_email' ) ) {
	/**
	 * Mock is_email function.
	 *
	 * @param string $email Email address.
	 * @return string|false
	 */
	function is_email( $email ) {
		return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}
}

if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	/**
	 * Mock wp_specialchars_decode function.
	 *
	 * @param string $text          Text.
	 * @param int    $quote_style   Quote style.
	 * @return string
	 */
	function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ) {
		return htmlspecialchars_decode( $text, $quote_style );
	}
}

if ( ! function_exists( 'wp_mail' ) ) {
	/**
	 * Mock wp_mail function: records the message in $GLOBALS['specflux_mac_test_mail'].
	 *
	 * @param string|string[] $to      Recipients.
	 * @param string          $subject Subject.
	 * @param string          $message Body.
	 * @param string|string[] $headers Headers.
	 * @return bool
	 */
	function wp_mail( $to, $subject, $message, $headers = '' ) {
		$GLOBALS['specflux_mac_test_mail'][] = compact( 'to', 'subject', 'message', 'headers' );
		return $GLOBALS['specflux_mac_test_mail_result'] ?? true;
	}
}

// Define the plugin namespace functions that live in the main plugin file.
// We can't require the main file because it re-defines constants without
// if-defined guards. Instead, we define the namespaced functions here.
require_once __DIR__ . '/bootstrap-functions.php';
if ( ! function_exists( 'add_query_arg' ) ) {
	/**
	 * Minimal add_query_arg(): single key/value, URL-encodes the value like core.
	 */
	function add_query_arg( $key, $value, $url = '' ) {
		$sep = ( false === strpos( $url, '?' ) ) ? '?' : '&';
		// Like core: values are appended as given, without encoding.
		return $url . $sep . $key . '=' . $value;
	}
}

if ( ! function_exists( 'wp_nonce_url' ) ) {
	function wp_nonce_url( $actionurl, $action = -1, $name = '_wpnonce' ) {
		return $actionurl . '&' . $name . '=' . wp_create_nonce( $action );
	}
}

// Minimal Abilities API stand-ins so MCP_Client::call_tool() and the dashboard Tile_Service can be exercised.
// Tests register fakes in $GLOBALS['specflux_mac_test_abilities'] (name => callable), or for a fake that needs
// metadata (name => array( 'callback' => callable, 'meta' => array, 'input_schema' => array )).
// A fake registered as a bare callable is read-only with no input schema, like an argument-less tool.
if ( ! class_exists( 'WP_Ability' ) ) {
	class WP_Ability {
		private $name;
		private $callback;
		private $meta;
		private $input_schema;

		public function __construct( $callback, $meta = null, $input_schema = null, $name = '' ) {
			$this->callback     = $callback;
			$this->meta         = null === $meta ? array( 'annotations' => array( 'readonly' => true ) ) : $meta;
			$this->input_schema = null === $input_schema ? array() : $input_schema;
			$this->name         = $name;
		}

		public function get_meta() {
			return $this->meta;
		}

		public function get_input_schema() {
			return $this->input_schema;
		}

		/**
		 * A small subset of core's input validation: required keys and scalar/array types.
		 *
		 * @param mixed $input Input.
		 * @return true|WP_Error
		 */
		public function validate_input( $input = null ) {
			$properties = $this->input_schema['properties'] ?? array();
			$input      = is_array( $input ) ? $input : array();

			foreach ( (array) ( $this->input_schema['required'] ?? array() ) as $key ) {
				if ( ! array_key_exists( $key, $input ) ) {
					return new WP_Error( 'ability_invalid_input', 'Ability "' . $this->name . '" has invalid input. Reason: ' . $key . ' is a required property of input.' );
				}
			}

			$types = array(
				'string'  => 'is_string',
				'integer' => 'is_int',
				'boolean' => 'is_bool',
				'array'   => 'is_array',
				'number'  => 'is_numeric',
			);
			foreach ( $input as $key => $value ) {
				$type = $properties[ $key ]['type'] ?? null;
				if ( null !== $type && isset( $types[ $type ] ) && ! call_user_func( $types[ $type ], $value ) ) {
					return new WP_Error( 'ability_invalid_input', 'Ability "' . $this->name . '" has invalid input. Reason: input[' . $key . '] is not of type ' . $type . '.' );
				}
				if ( isset( $properties[ $key ]['enum'] ) && ! in_array( $value, $properties[ $key ]['enum'], true ) ) {
					return new WP_Error( 'ability_invalid_input', 'Ability "' . $this->name . '" has invalid input. Reason: input[' . $key . '] is not one of the allowed values.' );
				}
			}

			return true;
		}

		public function execute( $input = null ) {
			$GLOBALS['specflux_mac_test_ability_calls'][] = array( $this->name, $input );
			return call_user_func( $this->callback, $input );
		}
	}
}

if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( $name ) {
		$fake = $GLOBALS['specflux_mac_test_abilities'][ $name ] ?? null;
		if ( ! $fake ) {
			return null;
		}
		if ( is_array( $fake ) ) {
			return new WP_Ability( $fake['callback'], $fake['meta'] ?? null, $fake['input_schema'] ?? null, $name );
		}
		return new WP_Ability( $fake, null, null, $name );
	}
}

if ( ! function_exists( 'wp_has_ability' ) ) {
	function wp_has_ability( $name ) {
		return isset( $GLOBALS['specflux_mac_test_abilities'][ $name ] );
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://example.com' . $path;
	}
}

// WooCommerce helpers used by the sales reader. wc_get_orders() is deliberately NOT
// defined here: its presence is how the plugin detects WooCommerce, so tests inject orders
// through a reader double instead.
if ( ! function_exists( 'wc_get_is_paid_statuses' ) ) {
	/**
	 * Mock wc_get_is_paid_statuses function.
	 *
	 * @return string[]
	 */
	function wc_get_is_paid_statuses() {
		return array( 'processing', 'completed' );
	}
}

if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	/**
	 * Mock get_woocommerce_currency function.
	 *
	 * @return string
	 */
	function get_woocommerce_currency() {
		return 'USD';
	}
}


// Posts, post meta and users, enough for the dashboard store. Tests inspect
// $GLOBALS['specflux_mac_test_posts'] (id => object) and $mock_post_meta.
if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( $id ) {
		$GLOBALS['specflux_mac_test_user_id'] = (int) $id;
		return null;
	}
}

// User meta, kept in $GLOBALS['specflux_mac_test_user_meta'] (user id => key => value).
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key = '', $single = false ) {
		return $GLOBALS['specflux_mac_test_user_meta'][ (int) $user_id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['specflux_mac_test_user_meta'][ (int) $user_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( $value ) {
		if ( is_array( $value ) ) {
			return array_map( 'wp_slash', $value );
		}
		return is_string( $value ) ? addslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'register_post_type' ) ) {
	function register_post_type( $type, $args = array() ) {
		$GLOBALS['specflux_mac_test_post_types'][ $type ] = $args;
		return (object) array( 'name' => $type );
	}
}

if ( ! function_exists( 'wp_insert_post' ) ) {
	function wp_insert_post( $data, $wp_error = false ) {
		$id                                          = count( $GLOBALS['specflux_mac_test_posts'] ?? array() ) + 100;
		$GLOBALS['specflux_mac_test_posts'][ $id ] = (object) array(
			'ID'          => $id,
			'post_type'   => $data['post_type'] ?? 'post',
			'post_status' => $data['post_status'] ?? 'draft',
			'post_title'  => wp_unslash( $data['post_title'] ?? '' ),
		);
		return $id;
	}
}

if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( $data, $wp_error = false ) {
		$id = (int) ( $data['ID'] ?? 0 );
		if ( ! isset( $GLOBALS['specflux_mac_test_posts'][ $id ] ) ) {
			return $wp_error ? new WP_Error( 'invalid_post', 'Invalid post ID.' ) : 0;
		}
		if ( isset( $data['post_title'] ) ) {
			$GLOBALS['specflux_mac_test_posts'][ $id ]->post_title = wp_unslash( $data['post_title'] );
		}
		return $id;
	}
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id = null ) {
		return $GLOBALS['specflux_mac_test_posts'][ (int) $id ] ?? null;
	}
}



/*
 * Multisite mocks. Tests flip $GLOBALS['specflux_mac_test_multisite'] and list
 * sites in $GLOBALS['specflux_mac_test_sites'] (ids). switch_to_blog() swaps
 * $mock_options and $wpdb->prefix so per-site state stays separate.
 */
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['specflux_mac_test_multisite'] );
	}
}

if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
	function is_plugin_active_for_network( $plugin ) {
		return ! empty( $GLOBALS['specflux_mac_test_network_active'] );
	}
}

if ( ! function_exists( 'get_sites' ) ) {
	function get_sites( $args = array() ) {
		$ids = $GLOBALS['specflux_mac_test_sites'] ?? array( 1 );
		return array_slice( $ids, (int) ( $args['offset'] ?? 0 ), (int) ( $args['number'] ?? 100 ) );
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args = array() ) {
		$out = array();
		foreach ( $GLOBALS['specflux_mac_test_posts'] ?? array() as $post ) {
			if ( ( $args['post_type'] ?? $post->post_type ) === $post->post_type && ( $args['post_status'] ?? $post->post_status ) === $post->post_status ) {
				$out[] = $post;
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $a->post_title, $b->post_title );
			}
		);
		return $out;
	}
}

if ( ! function_exists( 'wp_delete_post' ) ) {
	function wp_delete_post( $id, $force = false ) {
		global $mock_post_meta;
		if ( ! isset( $GLOBALS['specflux_mac_test_posts'][ (int) $id ] ) ) {
			return false;
		}
		$post = $GLOBALS['specflux_mac_test_posts'][ (int) $id ];
		unset( $GLOBALS['specflux_mac_test_posts'][ (int) $id ], $mock_post_meta[ (int) $id ] );
		return $post;
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $id, $key, $value ) {
		global $mock_post_meta;
		// WordPress unslashes meta values on the way in, which is why callers wp_slash() them first.
		$mock_post_meta[ $id ][ $key ] = wp_unslash( $value );
		// SourceCaptureTest used to define its own recorder; keep feeding the log it reads.
		$GLOBALS['a0_writes'][] = array( 'post', $id, $key, $value );
		return true;
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( $id, $key ) {
		global $mock_post_meta;
		unset( $mock_post_meta[ $id ][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'switch_to_blog' ) ) {
	function switch_to_blog( $blog_id ) {
		global $mock_options, $wpdb;
		$current = $GLOBALS['specflux_mac_test_blog_id'] ?? 1;
		$GLOBALS['specflux_mac_test_blog_stack'][]          = array( $current, $mock_options, $wpdb->prefix );
		$GLOBALS['specflux_mac_test_blog_options'][ $current ] = $mock_options;
		$GLOBALS['specflux_mac_test_blog_id']               = (int) $blog_id;
		$mock_options = $GLOBALS['specflux_mac_test_blog_options'][ (int) $blog_id ] ?? array();
		$wpdb->prefix = $wpdb->get_blog_prefix( (int) $blog_id );
		$GLOBALS['specflux_mac_test_switched'][] = (int) $blog_id;
		return true;
	}
}

if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog() {
		global $mock_options, $wpdb;
		$GLOBALS['specflux_mac_test_blog_options'][ $GLOBALS['specflux_mac_test_blog_id'] ] = $mock_options;
		$previous = array_pop( $GLOBALS['specflux_mac_test_blog_stack'] );
		$GLOBALS['specflux_mac_test_blog_id'] = $previous[0];
		$mock_options = $GLOBALS['specflux_mac_test_blog_options'][ $previous[0] ] ?? $previous[1];
		$wpdb->prefix = $previous[2];
		return true;
	}
}

if ( ! function_exists( 'delete_metadata' ) ) {
	function delete_metadata( $meta_type, $object_id, $meta_key, $meta_value = '', $delete_all = false ) {
		$GLOBALS['specflux_mac_test_deleted_metadata'][] = array( $meta_type, (int) $object_id, $meta_key, (bool) $delete_all );
		return true;
	}
}

// Agency link (P5): environment, transport, REST and form mocks.
if ( ! function_exists( 'wp_get_environment_type' ) ) {
	/**
	 * Mock wp_get_environment_type. A test sets $GLOBALS['mock_env_type'].
	 *
	 * @return string
	 */
	function wp_get_environment_type() {
		return isset( $GLOBALS['mock_env_type'] ) ? (string) $GLOBALS['mock_env_type'] : 'production';
	}
}

if ( ! function_exists( 'is_ssl' ) ) {
	/**
	 * Mock is_ssl. A test sets $GLOBALS['mock_is_ssl'].
	 *
	 * @return bool
	 */
	function is_ssl() {
		return ! isset( $GLOBALS['mock_is_ssl'] ) || (bool) $GLOBALS['mock_is_ssl'];
	}
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	/**
	 * Mock rest_ensure_response: the data itself.
	 *
	 * @param mixed $response Data.
	 * @return mixed
	 */
	function rest_ensure_response( $response ) {
		return $response;
	}
}

if ( ! function_exists( 'check_admin_referer' ) ) {
	/**
	 * Mock check_admin_referer (honours $mock_nonce_valid like the other nonce mocks).
	 *
	 * @param string $action    Action.
	 * @param string $query_arg Field.
	 * @return int|false
	 */
	function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
		global $mock_nonce_valid;
		if ( false === $mock_nonce_valid ) {
			throw new \RuntimeException( 'nonce_failed' );
		}
		return 1;
	}
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
	/**
	 * Mock wp_nonce_field.
	 *
	 * @param string $action Action.
	 * @param string $name   Field.
	 * @return void
	 */
	function wp_nonce_field( $action = -1, $name = '_wpnonce' ) {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="nonce" />';
	}
}

if ( ! function_exists( 'human_time_diff' ) ) {
	/**
	 * Mock human_time_diff.
	 *
	 * @param int $from From.
	 * @param int $to   To.
	 * @return string
	 */
	function human_time_diff( $from, $to = 0 ) {
		return '1 hour';
	}
}

if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	/**
	 * Mock wp_safe_remote_get: shares the recorder and handler of wp_remote_get.
	 *
	 * @param string $url  URL.
	 * @param array  $args Arguments.
	 * @return mixed
	 */
	function wp_safe_remote_get( $url, $args = array() ) {
		return wp_remote_get( $url, $args );
	}
}

if ( ! function_exists( 'get_users' ) ) {
	/**
	 * Mock get_users: the IDs in $GLOBALS['mock_admin_ids'].
	 *
	 * @param array $args Arguments.
	 * @return array
	 */
	function get_users( $args = array() ) {
		return $GLOBALS['mock_admin_ids'] ?? array();
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	/**
	 * Mock esc_attr_e.
	 *
	 * @param string $text   Text.
	 * @param string $domain Domain.
	 * @return void
	 */
	function esc_attr_e( $text, $domain = 'default' ) {
		echo esc_attr( $text );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	/**
	 * Mock wp_remote_retrieve_header (case-insensitive, like the real one).
	 *
	 * @param mixed  $response Response.
	 * @param string $header   Header name.
	 * @return string
	 */
	function wp_remote_retrieve_header( $response, $header ) {
		if ( is_wp_error( $response ) || empty( $response['headers'] ) ) {
			return '';
		}
		foreach ( (array) $response['headers'] as $name => $value ) {
			if ( strtolower( (string) $name ) === strtolower( (string) $header ) ) {
				return is_array( $value ) ? (string) reset( $value ) : (string) $value;
			}
		}
		return '';
	}
}

if ( ! function_exists( 'remove_action' ) ) {
	/**
	 * Mock remove_action: forgets a callback recorded by add_action().
	 *
	 * @param string   $hook_name Hook.
	 * @param callable $callback  Callback.
	 * @param int      $priority  Priority.
	 * @return bool
	 */
	function remove_action( $hook_name, $callback, $priority = 10 ) {
		global $mock_actions;
		foreach ( (array) $mock_actions as $i => $action ) {
			if ( $action['hook'] === $hook_name && $action['callback'] === $callback ) {
				unset( $mock_actions[ $i ] );
			}
		}
		return true;
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	/**
	 * Mock remove_filter: forgets a callback recorded by add_filter().
	 *
	 * @param string   $hook_name Hook.
	 * @param callable $callback  Callback.
	 * @param int      $priority  Priority.
	 * @return bool
	 */
	function remove_filter( $hook_name, $callback, $priority = 10 ) {
		global $mock_filters;
		foreach ( (array) $mock_filters as $i => $filter ) {
			if ( $filter['hook'] === $hook_name && $filter['callback'] === $callback ) {
				unset( $mock_filters[ $i ] );
			}
		}
		return true;
	}
}

if ( ! function_exists( 'is_super_admin' ) ) {
	/**
	 * Mock is_super_admin: $GLOBALS['mock_super_admin'] (default false).
	 *
	 * @return bool
	 */
	function is_super_admin() {
		return ! empty( $GLOBALS['mock_super_admin'] );
	}
}
