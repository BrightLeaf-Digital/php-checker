<?php
/**
 * WordPress doubles for the unit suite.
 *
 * State lives in $GLOBALS['gopcs_test'] and is reset before each test. Functions that end a
 * request in WordPress throw instead, so a handler that carries on after a rejection is caught.
 *
 * @package BrightLeafDigital\PhpChecker
 */

/**
 * Thrown where WordPress would send JSON and exit.
 */
class GOPCS_Test_Json_Response extends Exception {

	/**
	 * @var bool
	 */
	public $success;

	/**
	 * @var mixed
	 */
	public $data;

	public function __construct( $success, $data ) {
		parent::__construct( 'JSON response: ' . json_encode( $data ) );
		$this->success = $success;
		$this->data    = $data;
	}
}

/**
 * Thrown where a nonce check would die.
 */
class GOPCS_Test_Bad_Nonce extends Exception {}

/**
 * Thrown by wp_die().
 */
class GOPCS_Test_Died extends Exception {}

/**
 * Thrown by wp_safe_redirect(), which every caller follows with exit. The message is the URL.
 */
class GOPCS_Test_Redirect extends Exception {}

/**
 * Core's upgrader lock, reduced to the calls the scanner makes.
 */
class WP_Upgrader {

	public static function create_lock( $name, $ttl = null ) {
		if ( isset( $GLOBALS['gopcs_test']['locks'][ $name ] ) ) {
			return false;
		}
		$GLOBALS['gopcs_test']['locks'][ $name ] = $ttl;
		$GLOBALS['gopcs_test']['locked'][]       = $name;
		return true;
	}

	public static function release_lock( $name ) {
		unset( $GLOBALS['gopcs_test']['locks'][ $name ] );
		return true;
	}
}

/**
 * The parts of WP_Theme the scanner reads.
 */
class GOPCS_Test_Theme {

	/**
	 * @var array
	 */
	private $headers;

	public function __construct( array $headers ) {
		$this->headers = $headers;
	}

	public function get( $header ) {
		return $this->headers[ $header ] ?? '';
	}

	public function get_stylesheet() {
		return $this->headers['stylesheet'] ?? '';
	}
}

/**
 * Clears all recorded state.
 */
function gopcs_test_reset() {
	$GLOBALS['gopcs_test'] = [
		'caps'       => [],
		'options'    => [],
		'transients' => [],
		'on_save'    => null,
		'locks'      => [],
		'locked'     => [],
		'themes'     => [],
		'plugins'    => [],
		'enqueued'   => [],
		'localized'  => [],
		'pages'      => [],
		'screen'     => '',
		'temp_files' => [],
	];
	$_POST    = [];
	$_GET     = [];
	$_REQUEST = [];
}
$GLOBALS['gopcs_test_hooks'] = [];
gopcs_test_reset();

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['gopcs_test_hooks'][ $hook ][] = $callback;
	return true;
}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	return add_action( $hook, $callback, $priority, $args );
}

function do_action( $hook, ...$args ) {
	foreach ( $GLOBALS['gopcs_test_hooks'][ $hook ] ?? [] as $callback ) {
		$callback( ...$args );
	}
}

function apply_filters( $hook, $value ) {
	return $value;
}

function current_user_can( $capability ) {
	return in_array( $capability, $GLOBALS['gopcs_test']['caps'], true );
}

function is_multisite() {
	return $GLOBALS['gopcs_test']['multisite'] ?? false;
}

function is_network_admin() {
	return false;
}

function get_option( $name, $fallback = false ) {
	return $GLOBALS['gopcs_test']['options'][ $name ] ?? $fallback;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['gopcs_test']['options'][ $name ] = $value;
	return true;
}

function delete_option( $name ) {
	unset( $GLOBALS['gopcs_test']['options'][ $name ] );
	return true;
}

function wp_using_ext_object_cache() {
	return false;
}

function wp_cache_delete( $key, $group = '' ) {
	return true;
}

function get_transient( $name ) {
	return $GLOBALS['gopcs_test']['transients'][ $name ] ?? false;
}

/** Runs the test's on_save callback once, to play another request that writes in between. */
function set_transient( $name, $value, $ttl = 0 ) {
	$GLOBALS['gopcs_test']['transients'][ $name ] = $value;
	$callback                                     = $GLOBALS['gopcs_test']['on_save'];
	if ( $callback ) {
		$callback( $name );
	}
	return true;
}

function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}

function sanitize_text_field( $value ) {
	return is_scalar( $value ) ? trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) ) : '';
}

function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function esc_html( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES );
}

function esc_attr( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES );
}

function esc_url( $value ) {
	return str_replace( '&', '&#038;', (string) $value );
}

function checked( $value, $current = true, $display = true ) {
	return $value === $current ? " checked='checked'" : '';
}

function selected( $value, $current = true, $display = true ) {
	return $value === $current ? " selected='selected'" : '';
}

function wp_json_encode( $value ) {
	return json_encode( $value );
}

function wp_date( $format, $timestamp ) {
	return gmdate( $format ? $format : 'Y-m-d', $timestamp );
}

function wp_generate_uuid4() {
	static $count = 0;
	return sprintf( '00000000-0000-4000-8000-%012d', ++$count );
}

function trailingslashit( $path ) {
	return rtrim( $path, '/\\' ) . '/';
}

function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path;
}

function add_query_arg( $args, $url ) {
	return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
}

function plugin_dir_url( $file ) {
	return 'https://example.test/wp-content/plugins/scanner/';
}

function plugin_dir_path( $file ) {
	return dirname( $file ) . '/';
}

function plugin_basename( $file ) {
	return ltrim( str_replace( WP_PLUGIN_DIR, '', $file ), '/' );
}

function plugins_url( $path = '', $file = '' ) {
	return 'https://example.test/wp-content/plugins/scanner/' . $path;
}

/** Plugins WordPress recognizes, by basename. */
function get_plugins() {
	return array_fill_keys( $GLOBALS['gopcs_test']['plugins'], [] );
}

function wp_get_themes() {
	return $GLOBALS['gopcs_test']['themes'];
}

function wp_get_theme() {
	return new GOPCS_Test_Theme( [ 'stylesheet' => 'child' ] );
}

function get_theme_root( $stylesheet = '' ) {
	return dirname( WP_PLUGIN_DIR ) . '/themes';
}

function get_current_screen() {
	return (object) [ 'id' => $GLOBALS['gopcs_test']['screen'] ];
}

function wp_enqueue_style( $handle, $src = '' ) {
	$GLOBALS['gopcs_test']['enqueued'][] = basename( $src );
}

function wp_enqueue_script( $handle, $src = '' ) {
	$GLOBALS['gopcs_test']['enqueued'][] = basename( $src );
}

function wp_localize_script( $handle, $name, $data ) {
	$GLOBALS['gopcs_test']['localized'][ $name ] = $data;
}

function add_management_page( $title, $menu, $capability, $slug, $callback ) {
	$GLOBALS['gopcs_test']['pages'][ $slug ] = $capability;
	return 'tools_page_' . $slug;
}

function wp_tempnam( $name = '' ) {
	$file                                    = tempnam( sys_get_temp_dir(), $name );
	$GLOBALS['gopcs_test']['temp_files'][] = $file;
	return $file;
}

function wp_delete_file( $file ) {
	unlink( $file );
}

function wp_create_nonce( $action ) {
	return 'nonce-for-' . $action;
}

function wp_verify_nonce( $nonce, $action ) {
	return wp_create_nonce( $action ) === $nonce ? 1 : false;
}

function wp_nonce_field( $action, $name, $referer = true, $display = true ) {
	$field = '<input type="hidden" name="' . $name . '" value="' . wp_create_nonce( $action ) . '" />';
	if ( $display ) {
		echo $field;
	}
	return $field;
}

function check_ajax_referer( $action, $query_arg = false ) {
	if ( ! wp_verify_nonce( $_REQUEST[ $query_arg ] ?? '', $action ) ) {
		throw new GOPCS_Test_Bad_Nonce( '-1' );
	}
	return 1;
}

function check_admin_referer( $action, $query_arg = '_wpnonce' ) {
	return check_ajax_referer( $action, $query_arg );
}

function wp_send_json_success( $data = null ) {
	throw new GOPCS_Test_Json_Response( true, $data );
}

function wp_send_json_error( $data = null ) {
	throw new GOPCS_Test_Json_Response( false, $data );
}

function wp_die( $message = '' ) {
	throw new GOPCS_Test_Died( $message );
}

function wp_safe_redirect( $url ) {
	throw new GOPCS_Test_Redirect( $url );
}
