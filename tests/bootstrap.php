<?php
/**
 * Bootstrap file for plugin unit tests (no WordPress dependency).
 *
 * Defines minimal WordPress stubs so the plugin classes can be loaded
 * and unit-tested without a full WordPress installation.
 *
 * @package Arriendo_Facil
 */

define( 'ABSPATH', __DIR__ . '/../' );
define( 'ARRIENDO_FACIL_VERSION', '1.0.0' );
define( 'ARRIENDO_FACIL_PLUGIN_DIR', __DIR__ . '/../' );
define( 'ARRIENDO_FACIL_PLUGIN_URL', 'http://example.com/wp-content/plugins/arriendo-facil/' );
defined( 'ARRIENDO_FACIL_PLUGIN_FILE' ) || define( 'ARRIENDO_FACIL_PLUGIN_FILE', ARRIENDO_FACIL_PLUGIN_DIR . 'arriendo-facil.php' );

// Time constants WordPress defines and the plugin relies on for date maths.
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 60 * MINUTE_IN_SECONDS );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 24 * HOUR_IN_SECONDS );
defined( 'WEEK_IN_SECONDS' ) || define( 'WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS );
defined( 'MONTH_IN_SECONDS' ) || define( 'MONTH_IN_SECONDS', 30 * DAY_IN_SECONDS );
defined( 'YEAR_IN_SECONDS' ) || define( 'YEAR_IN_SECONDS', 365 * DAY_IN_SECONDS );

// The acting user is shared by every test file. Stubs like this have to live
// here rather than in an individual test file: whichever test file PHPUnit
// happens to load first would otherwise win the function_exists() race and
// silently change the behaviour of the others.
if ( ! function_exists( 'get_current_user_id' ) ) {
	/**
	 * @return int
	 */
	function get_current_user_id() {
		return isset( $GLOBALS['af_test_user_id'] ) ? (int) $GLOBALS['af_test_user_id'] : 5;
	}
}

// ── Minimal WordPress function stubs ────────────────────────────────────────

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return filter_var( $url, FILTER_SANITIZE_URL );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		return trim( strip_tags( $str ) );
	}
}

if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $email ) {
		return filter_var( trim( $email ), FILTER_SANITIZE_EMAIL );
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $str ) {
		return trim( $str );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) );
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( $val ) {
		return abs( (int) $val );
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'wp_parse_args' ) ) {
	/**
	 * Merges user arguments over defaults, filling missing keys.
	 *
	 * @param array|object $args     Provided arguments.
	 * @param array        $defaults Default arguments.
	 * @return array
	 */
	function wp_parse_args( $args, $defaults = array() ) {
		if ( is_object( $args ) ) {
			$args = get_object_vars( $args );
		} elseif ( ! is_array( $args ) ) {
			parse_str( (string) $args, $args );
		}

		return array_merge( (array) $defaults, (array) $args );
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default = false ) {
		if ( ! isset( $GLOBALS['af_test_options'] ) || ! is_array( $GLOBALS['af_test_options'] ) ) {
			$GLOBALS['af_test_options'] = array();
		}
		return array_key_exists( $option, $GLOBALS['af_test_options'] )
			? $GLOBALS['af_test_options'][ $option ]
			: $default;
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) {
		return new WP_Error( 'no_http', 'HTTP requests disabled in tests.' );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return '';
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $code;
		private $message;
		private $data;

		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_data( $code = '' ) {
			return $this->data;
		}
	}
}

// ── Minimal $wpdb stub ───────────────────────────────────────────────────────

if ( ! class_exists( 'WPDB_Stub' ) ) {
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	class WPDB_Stub {
		/** @var string Table prefix. */
		public $prefix = 'wp_';

		/** @var string Options table name. */
		public $options = 'wp_options';

		/** Shorthand table name properties used by Plans. */
		public string $posts    = 'wp_posts';
		public string $postmeta = 'wp_postmeta';

		/** Last insert ID — populated only for tracked tables. */
		public int $insert_id = 0;

		/**
		 * In-memory row store for tracked tables.
		 * Keyed by bare table name (without prefix), then by auto-increment ID.
		 *
		 * @var array<string, array<int, object>>
		 */
		private static array $_mem = array();
		private static int   $_seq = 0;

		/**
		 * Tables whose data is tracked in memory so unit tests can query them
		 * without a real database.  Only these tables are written to / read from
		 * the in-memory store; every other table uses the original null/[] defaults
		 * so that existing tests are not affected.
		 */
		private const TRACKED = array( 'af_organizations', 'af_organization_members', 'af_guests', 'af_org_invites' );

		/** Resets in-memory state between tests. */
		public static function flush_mem(): void {
			self::$_mem = array();
			self::$_seq = 0;
		}

		private static function strip_prefix( string $table ): string {
			return preg_replace( '/^wp_/', '', $table );
		}

		/** Accepts inserts for all tables; tracks rows for TRACKED tables. */
		public function insert( $table, $data, $format = null ) {
			$bare = self::strip_prefix( $table );
			if ( in_array( $bare, self::TRACKED, true ) ) {
				// Use caller-supplied id when present (e.g. seeding test data);
				// otherwise generate one.
				if ( isset( $data['id'] ) && (int) $data['id'] > 0 ) {
					$id = (int) $data['id'];
					if ( $id >= self::$_seq ) {
						self::$_seq = $id; // keep sequence above any seeded value
					}
				} else {
					$id         = ++self::$_seq;
					$data['id'] = $id;
				}
				self::$_mem[ $bare ][ $id ] = (object) $data;
				$this->insert_id            = $id;
			}
			return 1;
		}

		/** Minimal prepare stub – substitutes placeholders with actual values. */
		public function prepare( $query, ...$args ) {
			return vsprintf( str_replace( array( '%d', '%f' ), '%s', $query ), $args );
		}

		/** Returns the first matching row from the in-memory store, or null. */
		public function get_row( $query ) {
			$rows = $this->_query_mem( (string) $query );
			return $rows ? $rows[0] : null;
		}

		/** Returns all matching rows from the in-memory store, or []. */
		public function get_results( $query ) {
			return $this->_query_mem( (string) $query );
		}

		/** Updates matching rows in TRACKED tables; returns 1 for untracked, 0 for tracked-but-empty. */
		public function update( $table, $data, $where, $format = null, $where_format = null ) {
			$bare = self::strip_prefix( $table );
			if ( ! in_array( $bare, self::TRACKED, true ) ) {
				return 1;
			}
			if ( ! isset( self::$_mem[ $bare ] ) ) {
				return 0;
			}
			$count = 0;
			foreach ( self::$_mem[ $bare ] as $id => &$row ) {
				if ( $this->_matches_array( $row, $where ) ) {
					foreach ( $data as $k => $v ) {
						$row->$k = $v;
					}
					++$count;
				}
			}
			unset( $row );
			return $count;
		}

		/** Deletes matching rows from TRACKED tables; returns 0 for untracked tables. */
		public function delete( $table, $where, $format = null ) {
			$bare = self::strip_prefix( $table );
			if ( ! in_array( $bare, self::TRACKED, true ) || ! isset( self::$_mem[ $bare ] ) ) {
				return 0;
			}
			$count = 0;
			foreach ( self::$_mem[ $bare ] as $id => $row ) {
				if ( $this->_matches_array( $row, $where ) ) {
					unset( self::$_mem[ $bare ][ $id ] );
					++$count;
				}
			}
			return $count;
		}

		public function get_var( $query ) {
			// Advisory lock acquisition always succeeds in tests.
			if ( str_contains( (string) $query, 'GET_LOCK' ) ) {
				return 1;
			}
			return 0;
		}

		public function get_col( $query ) {
			// Serve wp_postmeta SELECT post_id queries from the in-memory af_meta global.
			if ( str_contains( (string) $query, $this->postmeta ) ) {
				return $this->_query_postmeta_col( (string) $query );
			}
			return array();
		}

		/**
		 * Resolves a "SELECT post_id FROM wp_postmeta WHERE meta_key = X AND meta_value = Y"
		 * query against $GLOBALS['af_meta'] so Sprint-7+ tests do not need a real DB.
		 *
		 * Handles both quoted ('value') and unquoted (value) forms produced by the
		 * prepare() stub.
		 */
		private function _query_postmeta_col( string $sql ): array {
			$meta_key   = null;
			$meta_value = null;

			// meta_key — quoted form first, then unquoted
			if ( preg_match( "/meta_key\s*=\s*'([^']+)'/", $sql, $m ) ) {
				$meta_key = $m[1];
			} elseif ( preg_match( '/meta_key\s*=\s*(\S+)/', $sql, $m ) ) {
				$meta_key = $m[1];
			}

			if ( null === $meta_key ) {
				return array();
			}

			// meta_value — quoted form first, then unquoted
			if ( preg_match( "/meta_value\s*=\s*'([^']*)'/", $sql, $m ) ) {
				$meta_value = $m[1];
			} elseif ( preg_match( '/meta_value\s*=\s*(\S+)/', $sql, $m ) ) {
				$meta_value = $m[1];
			}

			$af_meta = $GLOBALS['af_meta'] ?? array();
			$result  = array();
			foreach ( $af_meta as $post_id => $meta_map ) {
				if ( ! array_key_exists( $meta_key, (array) $meta_map ) ) {
					continue;
				}
				$stored = (string) $meta_map[ $meta_key ];
				if ( null === $meta_value || $stored === $meta_value ) {
					$result[] = (string) $post_id;
				}
			}
			return $result;
		}

		public function query( $query ) {
			return 1;
		}

		// ── Private helpers ────────────────────────────────────────────────────

		/**
		 * Parses a prepared SELECT query and returns matching rows from the
		 * in-memory store.  Only works for TRACKED tables and simple
		 * "col = val [AND col != val]" WHERE clauses — sufficient for all org
		 * helper queries.
		 */
		private function _query_mem( string $sql ): array {
			// Extract: FROM <table> WHERE <conditions> [ORDER|LIMIT|end]
			if ( ! preg_match(
				'/\bFROM\s+`?(\w+)`?\s+WHERE\s+(.+?)(?:\s+ORDER\s+BY|\s+LIMIT|\s*;?\s*$)/is',
				$sql,
				$m
			) ) {
				return array();
			}

			$bare = self::strip_prefix( $m[1] );
			if ( ! in_array( $bare, self::TRACKED, true ) || ! isset( self::$_mem[ $bare ] ) ) {
				return array();
			}

			// Determine which columns to return.
			$select_col = null;
			if ( preg_match( '/^SELECT\s+(\w+)\s+FROM/i', $sql, $sm ) && '*' !== $sm[1] ) {
				$select_col = $sm[1];
			}

			$results = array();
			foreach ( self::$_mem[ $bare ] as $row ) {
				if ( $this->_eval_where( $row, trim( $m[2] ) ) ) {
					if ( null !== $select_col ) {
						$r                = new \stdClass();
						$r->$select_col   = $row->$select_col ?? null;
						$results[]        = $r;
					} else {
						$results[] = $row;
					}
				}
			}
			return $results;
		}

		/** Checks all key=val pairs in an array against a row object. */
		private function _matches_array( object $row, array $where ): bool {
			foreach ( $where as $col => $val ) {
				if ( ! property_exists( $row, $col ) || (string) $row->$col !== (string) $val ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Evaluates a simple WHERE clause string against a row object.
		 * Supports: col = val, col = 'val', col != val, col != 'val',
		 * joined by AND.
		 */
		private function _eval_where( object $row, string $where ): bool {
			$parts = preg_split( '/\s+AND\s+/i', $where );
			foreach ( $parts as $part ) {
				$part = trim( $part );
				// col != 'val'
				if ( preg_match( "/(\w+)\s*!=\s*'([^']*)'/", $part, $c ) ) {
					if ( property_exists( $row, $c[1] ) && (string) $row->{$c[1]} === $c[2] ) {
						return false;
					}
				// col != val (no quotes)
				} elseif ( preg_match( '/(\w+)\s*!=\s*(\S+)/', $part, $c ) ) {
					if ( property_exists( $row, $c[1] ) && (string) $row->{$c[1]} === $c[2] ) {
						return false;
					}
				// col = 'val'
				} elseif ( preg_match( "/(\w+)\s*=\s*'([^']*)'/", $part, $c ) ) {
					if ( ! property_exists( $row, $c[1] ) || (string) $row->{$c[1]} !== $c[2] ) {
						return false;
					}
				// col = val (no quotes)
				} elseif ( preg_match( '/(\w+)\s*=\s*(\S+)/', $part, $c ) ) {
					if ( ! property_exists( $row, $c[1] ) || (string) $row->{$c[1]} !== $c[2] ) {
						return false;
					}
				}
			}
			return true;
		}
	}
}

if ( ! isset( $GLOBALS['wpdb'] ) ) {
	$GLOBALS['wpdb'] = new WPDB_Stub();
}

// ── Constants required by billing classes ──────────────────────────────────

if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'test-auth-key-arriendo-facil-billing' );
}
if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
	define( 'SECURE_AUTH_KEY', 'test-secure-auth-key-arriendo-facil-billing' );
}
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/af-test-wp-content' );
}

// ── Additional WP function stubs ─────────────────────────────────────────────

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $option, $value, $autoload = null ) {
		if ( ! isset( $GLOBALS['af_test_options'] ) || ! is_array( $GLOBALS['af_test_options'] ) ) {
			$GLOBALS['af_test_options'] = array();
		}
		$GLOBALS['af_test_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['af_test_user_meta'][ (int) $user_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key = '', $single = false ) {
		return $GLOBALS['af_test_user_meta'][ (int) $user_id ][ $key ] ?? '';
	}
}


if ( ! function_exists( 'wp_delete_attachment' ) ) {
	function wp_delete_attachment( $id, $force = false ) {
		return true;
	}
}

if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( $dir ) {
		return is_dir( $dir ) || mkdir( $dir, 0755, true );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		return $value;
	}
}

if ( ! function_exists( 'is_email' ) ) {
	function is_email( $value ) {
		return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL );
	}
}

if ( ! function_exists( 'email_exists' ) ) {
	/**
	 * Returns the user ID if the email is registered, false otherwise.
	 *
	 * Accepts two forms from tests:
	 *  - array map (email → id): Sprint5 and new tests use $GLOBALS['af_test_email_exists'][$email] = id.
	 *  - boolean flag: RegistrationFormTest sets it to true/false for any email.
	 */
	function email_exists( string $email ) {
		$store = $GLOBALS['af_test_email_exists'] ?? false;
		if ( is_array( $store ) ) {
			return $store[ $email ] ?? false;
		}
		return ! empty( $store ) ? 1 : false;
	}
}

if ( ! function_exists( 'wp_create_user' ) ) {
	/** Creates a WP user stub and stores it in globals. Returns user ID. */
	function wp_create_user( string $username, string $password, string $email ) {
		static $counter = 2000;
		$uid = ++$counter;
		$GLOBALS['af_test_users'][ $uid ] = new \WP_User(
			array(
				'ID'         => $uid,
				'user_email' => $email,
				'roles'      => array(),
			)
		);
		$GLOBALS['af_test_email_exists'][ $email ] = $uid;
		return $uid;
	}
}

if ( ! function_exists( 'wp_update_user' ) ) {
	/** Updates display_name, first_name, last_name, user_pass on the in-memory WP_User stub. */
	function wp_update_user( $userdata ): int {
		$userdata = (array) $userdata;
		$uid      = (int) ( $userdata['ID'] ?? 0 );
		if ( $uid <= 0 || ! isset( $GLOBALS['af_test_users'][ $uid ] ) ) {
			return $uid;
		}
		$u = $GLOBALS['af_test_users'][ $uid ];
		foreach ( array( 'display_name', 'first_name', 'last_name', 'user_pass' ) as $field ) {
			if ( isset( $userdata[ $field ] ) ) {
				$u->$field = $userdata[ $field ];
			}
		}
		return $uid;
	}
}

if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( int $id ): void {
		$GLOBALS['af_test_user_id'] = $id;
	}
}

if ( ! function_exists( 'wp_set_auth_cookie' ) ) {
	function wp_set_auth_cookie( int $user_id, bool $remember = false ): void {
		$GLOBALS['af_test_auth_cookie_set'] = $user_id;
	}
}

if ( ! function_exists( 'sanitize_user' ) ) {
	function sanitize_user( string $user, bool $strict = false ): string {
		return preg_replace( '/[^a-zA-Z0-9_\-]/', '', $user );
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		if ( ! isset( $GLOBALS['af_meta'][ $post_id ][ $key ] ) ) {
			return '';
		}
		return $GLOBALS['af_meta'][ $post_id ][ $key ];
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( int $post_id, string $key, $value ): bool {
		$GLOBALS['af_meta'][ $post_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( int $post_id, string $key ): bool {
		unset( $GLOBALS['af_meta'][ $post_id ][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null ) {
		return gmdate( $format, $timestamp ?? time() );
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
		return bin2hex( random_bytes( (int) ceil( $length / 2 ) ) );
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $string ) {
		return rtrim( (string) $string, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() {
		$base = WP_CONTENT_DIR . '/uploads';
		if ( ! is_dir( $base ) ) {
			mkdir( $base, 0755, true );
		}
		return array(
			'basedir' => $base,
			'baseurl' => 'http://example.com/wp-content/uploads',
			'error'   => false,
		);
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) ? ( $response['response']['code'] ?? 200 ) : 0;
	}
}

// ── Shared exception for wp_send_json_error/success stubs ───────────────────
//
// All test files that call wp_send_json_error/success expect to catch a
// specific exception type: AF_JsonError (RegistrationFormTest), AF_T_Json
// (security tests), or \Throwable with $success/$payload checks
// (ServiceDueDatesTest). Defining one class with all required properties and
// aliasing it to every name prevents the "wrong exception type" problem that
// occurs when different test files win the function_exists() race.
//
if ( ! class_exists( 'AF_Json_Response' ) ) {
	class AF_Json_Response extends \RuntimeException {
		/** @var bool  True for json_success, false for json_error. */
		public $ok;
		/** @var bool  Alias of $ok, for callers that check ->success. */
		public $success;
		/** @var mixed Data payload passed to the WP function. */
		public $data;
		/** @var int|null HTTP status code. */
		public $status;
		/** @var array  ['success' => bool, 'data' => mixed] */
		public $payload;

		public function __construct( $ok, $data = null, $status_code = null ) {
			$this->ok      = (bool) $ok;
			$this->success = (bool) $ok;
			$this->data    = $data;
			$this->status  = $status_code;
			$this->payload = array( 'success' => (bool) $ok, 'data' => $data );
			parent::__construct( $ok ? 'wp_send_json_success' : 'wp_send_json_error' );
		}
	}
}

// Aliases so every test file's catch clause works regardless of load order.
if ( ! class_exists( 'AF_JsonError' ) ) {
	class_alias( 'AF_Json_Response', 'AF_JsonError' );
}
if ( ! class_exists( 'AF_JsonSuccess' ) ) {
	class_alias( 'AF_Json_Response', 'AF_JsonSuccess' );
}
if ( ! class_exists( 'AF_T_Json' ) ) {
	class_alias( 'AF_Json_Response', 'AF_T_Json' );
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error( $data = null, $status_code = null ) {
		throw new \AF_Json_Response( false, $data, $status_code );
	}
}

if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success( $data = null, $status_code = null ) {
		throw new \AF_Json_Response( true, $data, $status_code );
	}
}

// ── Additional stubs needed by plan billing & Plans classes ──────────────────

if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( $user_id, $key ) {
		unset( $GLOBALS['af_test_user_meta'][ (int) $user_id ][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		return true;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		unset( $GLOBALS['af_test_transients'][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['af_test_actions'][ $hook ][] = array(
			'cb'   => $callback,
			'args' => $accepted_args,
		);
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		add_action( $hook, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		foreach ( $GLOBALS['af_test_actions'][ $hook ] ?? array() as $entry ) {
			call_user_func_array( $entry['cb'], $args );
		}
	}
}

// AF_Redirect — intercepted when $GLOBALS['af_test_redirect_throw'] is true.
if ( ! class_exists( 'AF_Redirect' ) ) {
	class AF_Redirect extends \RuntimeException {
		public string $location;
		public function __construct( $location ) {
			$this->location = $location;
			parent::__construct( $location );
		}
	}
}

if ( ! function_exists( 'wp_safe_redirect' ) ) {
	function wp_safe_redirect( $location, $status = 302 ) {
		$GLOBALS['af_test_redirect'] = $location;
		if ( ! empty( $GLOBALS['af_test_redirect_throw'] ) ) {
			throw new AF_Redirect( $location );
		}
	}
}

// WP_User stub (needed for real Arriendo_Facil_Tenancy::is_property_manager).
if ( ! class_exists( 'WP_User' ) ) {
	class WP_User {
		public int    $ID           = 0;
		public string $user_email   = '';
		public string $display_name = '';
		public array  $roles        = array();
		public bool   $is_admin     = false;

		public function __construct( $data = null ) {
			if ( is_array( $data ) ) {
				foreach ( $data as $k => $v ) {
					$this->$k = $v;
				}
			}
		}

		public function add_role( string $role ): void {
			if ( ! in_array( $role, $this->roles, true ) ) {
				$this->roles[] = $role;
			}
		}

		public function remove_role( string $role ): void {
			$this->roles = array_values( array_filter( $this->roles, fn( $r ) => $r !== $role ) );
		}
	}
}

if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		return $GLOBALS['af_test_users'][ (int) $user_id ] ?? false;
	}
}

// Minimal dependency class stubs for Plans (only used in method bodies — lazy binding).
if ( ! class_exists( 'Arriendo_Facil_Property_Trash_Relations' ) ) {
	class Arriendo_Facil_Property_Trash_Relations {
		const LOCK_SNAPSHOT = 'lock_snapshot';
		public static function detach( $id, $snapshot, $event ) {}
		public static function reattach( $id, $snapshot, $event ) {}
	}
}

if ( ! class_exists( 'Arriendo_Facil_Accommodation_Wizard' ) ) {
	class Arriendo_Facil_Accommodation_Wizard {
		const PAGE_SLUG = 'af-accommodation-wizard';
	}
}

if ( ! class_exists( 'Arriendo_Facil_Properties_Page' ) ) {
	class Arriendo_Facil_Properties_Page {
		public static function url( $args = array() ) {
			return 'http://example.com/wp-admin/admin.php?page=af-properties';
		}
	}
}

// ── Escape / i18n helpers ────────────────────────────────────────────────────

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) { echo htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $text, $domain = 'default' ) { echo htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) { return filter_var( (string) $url, FILTER_SANITIZE_URL ); }
}
if ( ! function_exists( '_e' ) ) {
	function _e( $text, $domain = 'default' ) { echo $text; }
}
if ( ! function_exists( '_x' ) ) {
	function _x( $text, $context, $domain = 'default' ) { return $text; }
}
if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $number, $domain = 'default' ) { return abs( (int) $number ) === 1 ? $single : $plural; }
}
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ) { return number_format( (float) $number, (int) $decimals ); }
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value ); }
}

// ── WordPress URL / request helpers ─────────────────────────────────────────

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'http://example.com/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'plugins_url' ) ) {
	function plugins_url( string $path = '', string $plugin = '' ): string {
		return ARRIENDO_FACIL_PLUGIN_URL . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $args, $url = '' ) {
		if ( is_array( $args ) ) {
			$query = http_build_query( $args );
			return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $query;
		}
		return $url;
	}
}

if ( ! function_exists( 'wp_doing_ajax' ) ) {
	function wp_doing_ajax() {
		return ! empty( $GLOBALS['af_test_doing_ajax'] );
	}
}

if ( ! function_exists( 'wp_doing_cron' ) ) {
	function wp_doing_cron() {
		return ! empty( $GLOBALS['af_test_doing_cron'] );
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return ! empty( $GLOBALS['af_test_user_logged_in'] );
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap ) {
		return ! empty( $GLOBALS['af_test_can_manage'] );
	}
}

if ( ! function_exists( 'user_can' ) ) {
	/** Per-user capability check: accepts a user object or a numeric ID. */
	function user_can( $user_or_id, string $cap ): bool {
		if ( is_object( $user_or_id ) ) {
			// Use the object directly — avoids needing an ID property.
			$user = $user_or_id;
		} else {
			$user = $GLOBALS['af_test_users'][ (int) $user_or_id ] ?? null;
		}
		if ( ! $user ) {
			return false;
		}
		if ( 'manage_options' === $cap ) {
			return ! empty( $user->is_admin ) || in_array( 'administrator', (array) $user->roles, true );
		}
		return in_array( $cap, (array) $user->roles, true );
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return 1;
	}
}

if ( ! function_exists( 'get_users' ) ) {
	function get_users( $args = array() ) {
		return $GLOBALS['af_test_get_users_result'] ?? array();
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action ) {
		return 'test-nonce-' . sanitize_key( (string) $action );
	}
}

if ( ! function_exists( 'check_ajax_referer' ) ) {
	// Throws when $GLOBALS['af_test_invalid_nonce'] is set (matches GuestUpdateTest convention).
	// Otherwise passes, so capability checks can be tested independently of nonce checks.
	function check_ajax_referer( $action, $query_arg = false, $die = true ) {
		if ( ! empty( $GLOBALS['af_test_invalid_nonce'] ) ) {
			throw new AF_Json_Response( false, array( 'message' => 'Nonce inválido.' ), 403 );
		}
		return 1;
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	// Returns false by default so tests that check for invalid nonces work correctly.
	// Tests that need a valid nonce set $GLOBALS['af_test_nonce_valid'] = true.
	function wp_verify_nonce( $nonce, $action = -1 ) {
		if ( ! empty( $GLOBALS['af_test_nonce_valid'] ) ) {
			return 1;
		}
		// Mimic ContactFormTest convention: 'valid-nonce' always passes.
		return ( 'valid-nonce' === $nonce ) ? 1 : false;
	}
}

if ( ! function_exists( 'af_lucide' ) ) {
	function af_lucide( $icon, $size = 16 ) {
		return '<svg data-icon="' . htmlspecialchars( $icon, ENT_QUOTES, 'UTF-8' ) . '" width="' . (int) $size . '"></svg>';
	}
}

if ( ! function_exists( 'wp_timezone' ) ) {
	function wp_timezone() {
		return new \DateTimeZone( 'UTC' );
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook ) { return false; }
}

if ( ! class_exists( 'AF_WP_Die' ) ) {
	class AF_WP_Die extends \RuntimeException {
		public int $status_code = 0;
		public function __construct( $message = '', $status_code = 0 ) {
			$this->status_code = (int) $status_code;
			parent::__construct( (string) $message );
		}
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	function wp_die( $message = '', $title = '', $args = array() ) {
		$status = 0;
		if ( is_int( $title ) ) {
			$status = $title;
		} elseif ( is_array( $args ) && isset( $args['response'] ) ) {
			$status = (int) $args['response'];
		}
		throw new \AF_WP_Die( (string) $message, $status );
	}
}

if ( ! function_exists( 'nocache_headers' ) ) {
	function nocache_headers() {}
}

if ( ! function_exists( 'wp_redirect' ) ) {
	function wp_redirect( $location, $status = 302 ) {
		$GLOBALS['af_test_redirect'] = $location;
		if ( ! empty( $GLOBALS['af_test_redirect_throw'] ) ) {
			throw new AF_Redirect( $location );
		}
	}
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		$uid = (int) ( $GLOBALS['af_test_user_id'] ?? 0 );
		return $GLOBALS['af_test_users'][ $uid ] ?? new \WP_User( array( 'ID' => $uid ) );
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return $GLOBALS['af_test_transients'][ $key ] ?? false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['af_test_transients'][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook ) { return true; }
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook ) { return 0; }
}
if ( ! function_exists( 'wp_unschedule_event' ) ) {
	function wp_unschedule_event( $timestamp, $hook ) { return true; }
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'http://example.com' . ( $path ? '/' . ltrim( (string) $path, '/' ) : '' );
	}
}

if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$GLOBALS['af_test_mail_sent'][] = compact( 'to', 'subject', 'message' );
		return true;
	}
}

if ( ! function_exists( 'esc_html_x' ) ) {
	function esc_html_x( $text, $context, $domain = 'default' ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_js' ) ) {
	function esc_js( $text ) {
		return addslashes( (string) $text );
	}
}

// Plan classes — loaded centrally so every test file sees the real implementation.
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-plan-billing.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-tenancy.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-plans.php';

// Organization helper (Sprint 3).
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-organization.php';

// Plan activation (Sprint 4).
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-plan-activation.php';

// Org invite system (Sprint 5).
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-invite.php';

// Per-member module permissions (Sprint 6).
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-permissions.php';

// Org dashboard data aggregator (Sprint 7).
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-dashboard.php';

// Cancellation and suspension flow (Sprint 8).
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-cancellation.php';

// Sprint 10 — Org AJAX handlers.
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-ajax.php';

// Sprint 10, Fase 5 — Public invite-acceptance page.
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-invite-page.php';

// Sprint 10, Fase 6 — Admin access guard for suspended/cancelled orgs.
if ( ! function_exists( 'wp_logout_url' ) ) {
	function wp_logout_url( string $redirect = '' ): string {
		return 'http://example.com/wp-login.php?action=logout';
	}
}

require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-org-access-guard.php';

// Load classes under test.
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-ai-service.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-config.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-clave-acceso.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-xml-factura.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-signer.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-soap-client.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-sri-ride.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/billing/class-billing-manager.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-catalog-groups.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-catalogs.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-catalog-share.php';
require_once ARRIENDO_FACIL_PLUGIN_DIR . 'includes/class-security-hardening.php';
