<?php
/**
 * PHPUnit bootstrap for the unit suite.
 *
 * WordPress is replaced by the doubles in tests/stubs. PHP_CodeSniffer and PHPCompatibility are
 * the real, bundled ones, run against files written to a temporary plugins directory. Real nonces,
 * locks, transients and the uninstall routine are covered in tests/integration.
 *
 * Runs on PHP 7.4 like the plugin, so keep the syntax in tests/ to that version.
 *
 * @package BrightLeafDigital\PhpChecker
 */

$gopcs_test_root = sys_get_temp_dir() . '/gopcs-unit-' . getmypid();
mkdir( $gopcs_test_root . '/wp-content/plugins', 0777, true );
mkdir( $gopcs_test_root . '/wp-content/themes' );
register_shutdown_function(
	static function () use ( $gopcs_test_root ) {
		gopcs_test_remove( $gopcs_test_root );
	}
);

/**
 * Deletes a directory this suite created. Links are removed, never followed.
 *
 * @param string $path Path to delete.
 */
function gopcs_test_remove( $path ) {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return;
	}
	foreach ( array_diff( scandir( $path ), [ '.', '..' ] ) as $entry ) {
		gopcs_test_remove( $path . '/' . $entry );
	}
	rmdir( $path );
}

define( 'ABSPATH', $gopcs_test_root . '/' );
define( 'WP_PLUGIN_DIR', $gopcs_test_root . '/wp-content/plugins' );

require_once __DIR__ . '/stubs/wordpress-stubs.php';
require_once dirname( __DIR__ ) . '/class-brightleaf-digital-php-checker-plugin.php';
require_once __DIR__ . '/Unit/ScannerTestCase.php';
