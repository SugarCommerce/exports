<?php
/**
 * WordPress stubs.
 *
 * This is a library, not a plugin: there is no WordPress to load. The
 * functions it touches are stubbed here, as close to core's behaviour as
 * the tests depend on and no closer. Hooks run what was added to them, so a
 * test can listen to `sugarcommerce_exports_ready` the way a plugin does;
 * uploads are a folder under the system's temporary directory, made fresh
 * for each test.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
}

if ( ! defined( 'MB_IN_BYTES' ) ) {
	define( 'KB_IN_BYTES', 1024 );
	define( 'MB_IN_BYTES', 1048576 );
}

/**
 * Forget everything a previous test set up, and give it an empty uploads
 * folder of its own.
 *
 * @return void
 */
function ex_reset(): void {
	if ( isset( $GLOBALS['ex_uploads'] ) && is_dir( $GLOBALS['ex_uploads'] ) ) {
		ex_remove( $GLOBALS['ex_uploads'] );
	}

	$GLOBALS['ex_uploads']   = sys_get_temp_dir() . '/sugarcommerce-exports-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
	$GLOBALS['ex_options']   = [];
	$GLOBALS['ex_autoload']  = [];
	$GLOBALS['ex_user_meta'] = [];
	$GLOBALS['ex_hooks']     = [];
	$GLOBALS['ex_fired']     = [];
	$GLOBALS['ex_caps']      = [ 'manage_options' ];
	$GLOBALS['ex_user']      = 1;
	$GLOBALS['ex_routes']    = [];
	$GLOBALS['ex_cron']      = [];
	$GLOBALS['ex_headers']   = [];

	mkdir( $GLOBALS['ex_uploads'], 0777, true );

	foreach ( [ 'exports' => [], 'sources' => [], 'queue' => null, 'hooked' => false ] as $property => $value ) {
		( new ReflectionProperty( SugarCommerce\Exports\Exports::class, $property ) )->setValue( null, $value );
	}

	( new ReflectionProperty( SugarCommerce\Exports\Rest\Controller::class, 'booted' ) )->setValue( null, false );

	( new ReflectionProperty( SugarCommerce\Exports\Files::class, 'place' ) )->setValue( null, [] );
	SugarCommerce\Storage\Folders\Folders::forget();

	$_GET = [];
}

/**
 * Remove a folder and everything in it.
 *
 * @param string $directory The folder.
 *
 * @return void
 */
function ex_remove( string $directory ): void {
	foreach ( (array) scandir( $directory ) as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}

		$path = $directory . '/' . $name;

		is_dir( $path ) ? ex_remove( $path ) : unlink( $path );
	}

	rmdir( $directory );
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $number, $domain = 'default' ) {
		return 1 === (int) $number ? $single : $plural;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return esc_html( $text );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return (string) $url;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ?? '' );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text, $remove_breaks = false ) {
		$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text ) ?? '';

		return trim( strip_tags( $text ) );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $text ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( (string) $text ) ) ?? '' );
	}
}

if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $name ) {
		$name = preg_replace( '/[^A-Za-z0-9._\-]+/', '-', (string) $name ) ?? '';

		return trim( $name, '.-_' );
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, (int) $decimals );
	}
}

if ( ! function_exists( 'size_format' ) ) {
	function size_format( $bytes, $decimals = 0 ) {
		if ( $bytes >= MB_IN_BYTES ) {
			return number_format( $bytes / MB_IN_BYTES, (int) $decimals ) . ' MB';
		}

		return number_format( $bytes / KB_IN_BYTES, (int) $decimals ) . ' KB';
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null ) {
		return gmdate( (string) $format, (int) ( $timestamp ?? time() ) );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0, $depth = 512 ) {
		return json_encode( $data, $flags, $depth );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default_value = false ) {
		return array_key_exists( $name, $GLOBALS['ex_options'] ) ? $GLOBALS['ex_options'][ $name ] : $default_value;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['ex_options'][ $name ]  = $value;
		$GLOBALS['ex_autoload'][ $name ] = $autoload;

		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $name ) {
		$found = array_key_exists( $name, $GLOBALS['ex_options'] );

		unset( $GLOBALS['ex_options'][ $name ], $GLOBALS['ex_autoload'][ $name ] );

		return $found;
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user, $key = '', $single = false ) {
		return $GLOBALS['ex_user_meta'][ (int) $user ][ $key ] ?? ( $single ? '' : [] );
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( $user, $key, $value, $previous = '' ) {
		$GLOBALS['ex_user_meta'][ (int) $user ][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( $user, $key, $value = '' ) {
		unset( $GLOBALS['ex_user_meta'][ (int) $user ][ $key ] );

		return true;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['ex_hooks'][ $hook ][] = [ $callback, (int) $args ];

		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		return add_action( $hook, $callback, $priority, $args );
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		$GLOBALS['ex_fired'][] = [ $hook, $args ];

		foreach ( $GLOBALS['ex_hooks'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
			call_user_func_array( $callback, array_slice( $args, 0, $accepted ) );
		}
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		foreach ( $GLOBALS['ex_hooks'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
			$value = call_user_func_array( $callback, array_slice( array_merge( [ $value ], $args ), 0, $accepted ) );
		}

		return $value;
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return (int) $GLOBALS['ex_user'] > 0;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability, ...$args ) {
		return in_array( $capability, (array) $GLOBALS['ex_caps'], true );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) $GLOBALS['ex_user'];
	}
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir( $time = null, $create_dir = true, $refresh_cache = false ) {
		return [
			'basedir' => $GLOBALS['ex_uploads'],
			'baseurl' => 'https://example.test/wp-content/uploads',
		];
	}
}

if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( $path ) {
		return is_dir( $path ) || mkdir( $path, 0777, true );
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $value ) {
		return rtrim( (string) $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( $path ) {
		if ( is_file( $path ) ) {
			unlink( $path );
		}
	}
}

if ( ! function_exists( 'wp_basename' ) ) {
	function wp_basename( $path, $suffix = '' ) {
		return urldecode( basename( str_replace( [ '%2F', '%5C' ], '/', urlencode( (string) $path ) ), $suffix ) );
	}
}

if ( ! function_exists( 'wp_normalize_path' ) ) {
	function wp_normalize_path( $path ) {
		return (string) preg_replace( '#/+#', '/', str_replace( '\\', '/', (string) $path ) );
	}
}

if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand( $min = 0, $max = 0 ) {
		return random_int( $min, $max );
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4() {
		return sprintf(
			'%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
			wp_rand( 0, 0xffff ),
			wp_rand( 0, 0xffff ),
			wp_rand( 0, 0xffff ),
			wp_rand( 0, 0x0fff ) | 0x4000,
			wp_rand( 0, 0x3fff ) | 0x8000,
			wp_rand( 0, 0xffff ),
			wp_rand( 0, 0xffff ),
			wp_rand( 0, 0xffff )
		);
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
		$chars    = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
		$password = '';

		for ( $i = 0; $i < $length; $i++ ) {
			$password .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
		}

		return $password;
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'test-salt-' . $scheme;
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $args, $url = '' ) {
		$parts = explode( '?', (string) $url, 2 );
		$query = [];

		if ( isset( $parts[1] ) ) {
			parse_str( $parts[1], $query );
		}

		return $parts[0] . '?' . http_build_query( array_merge( $query, (array) $args ) );
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) {
		return 'nonce';
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( $namespace, $route, $args = [], $override = false ) {
		$GLOBALS['ex_routes'][ $namespace . $route ] = $args;

		return true;
	}
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $response ) {
		return $response instanceof WP_Error ? $response : new WP_REST_Response( $response );
	}
}

if ( ! function_exists( 'rest_authorization_required_code' ) ) {
	function rest_authorization_required_code() {
		return 403;
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = [] ) {
		return $GLOBALS['ex_cron'][ $hook ] ?? false;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook, $args = [] ) {
		$GLOBALS['ex_cron'][ $hook ] = $timestamp;

		return true;
	}
}

if ( ! function_exists( 'wp_unschedule_hook' ) ) {
	function wp_unschedule_hook( $hook ) {
		$there = isset( $GLOBALS['ex_cron'][ $hook ] );

		unset( $GLOBALS['ex_cron'][ $hook ] );

		return (int) $there;
	}
}

if ( ! function_exists( 'nocache_headers' ) ) {
	function nocache_headers() {}
}

if ( ! function_exists( 'wp_die' ) ) {
	function wp_die( $message = '', $title = '', $args = [] ) {
		throw new RuntimeException( (string) $message, (int) ( $args['response'] ?? 500 ) );
	}
}

if ( ! function_exists( 'auth_redirect' ) ) {
	function auth_redirect() {
		throw new RuntimeException( 'sign in', 302 );
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * The parts of WP_Error this library uses.
	 */
	class WP_Error {

		/**
		 * The messages, by code.
		 *
		 * @var array<string, string>
		 */
		private array $errors = [];

		/**
		 * The data, by code.
		 *
		 * @var array<string, mixed>
		 */
		private array $data = [];

		/**
		 * Build one.
		 *
		 * @param string $code    Its code.
		 * @param string $message Its message.
		 * @param mixed  $data    Anything else worth carrying.
		 */
		public function __construct( string $code = '', string $message = '', mixed $data = null ) {
			if ( '' !== $code ) {
				$this->errors[ $code ] = $message;
				$this->data[ $code ]   = $data;
			}
		}

		/**
		 * The first code.
		 *
		 * @return string
		 */
		public function get_error_code(): string {
			return (string) array_key_first( $this->errors );
		}

		/**
		 * The first message.
		 *
		 * @param string $code Which one.
		 *
		 * @return string
		 */
		public function get_error_message( string $code = '' ): string {
			$code = '' === $code ? $this->get_error_code() : $code;

			return (string) ( $this->errors[ $code ] ?? '' );
		}

		/**
		 * What was carried with it.
		 *
		 * @param string $code Which one.
		 *
		 * @return mixed
		 */
		public function get_error_data( string $code = '' ) {
			$code = '' === $code ? $this->get_error_code() : $code;

			return $this->data[ $code ] ?? null;
		}

		/**
		 * Carry something with it.
		 *
		 * @param mixed  $data The data.
		 * @param string $code Which one.
		 *
		 * @return void
		 */
		public function add_data( $data, $code = '' ): void {
			$code = '' === $code ? $this->get_error_code() : $code;

			$this->data[ $code ] = $data;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/**
	 * The parts of a REST response these tests read.
	 */
	class WP_REST_Response {

		/**
		 * Build one.
		 *
		 * @param mixed $data   The body.
		 * @param int   $status Its status.
		 */
		public function __construct( private mixed $data = null, private int $status = 200 ) {}

		/**
		 * The body.
		 *
		 * @return mixed
		 */
		public function get_data(): mixed {
			return $this->data;
		}

		/**
		 * The status.
		 *
		 * @return int
		 */
		public function get_status(): int {
			return $this->status;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	/**
	 * Enough of a request to carry parameters.
	 */
	class WP_REST_Request {

		/**
		 * Build one.
		 *
		 * @param array<string, mixed> $params Its parameters.
		 */
		public function __construct( private array $params = [] ) {}

		/**
		 * One parameter.
		 *
		 * @param string $key Its name.
		 *
		 * @return mixed
		 */
		public function get_param( string $key ): mixed {
			return $this->params[ $key ] ?? null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Server' ) ) {
	/**
	 * The method constants.
	 */
	class WP_REST_Server {
		public const READABLE  = 'GET';
		public const CREATABLE = 'POST';
		public const DELETABLE = 'DELETE';
	}
}

/**
 * The query string of a URL. A test helper, not a core function.
 *
 * @param string $url The URL.
 *
 * @return string
 */
function wp_parse_url_query( string $url ): string {
	return (string) parse_url( $url, PHP_URL_QUERY );
}
