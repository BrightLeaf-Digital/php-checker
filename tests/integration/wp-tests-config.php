<?php
/**
 * WordPress test-library configuration. Every value comes from tests/integration/run.sh;
 * the site's own wp-config.php is never read.
 *
 * @package BrightLeafDigital\PhpChecker
 */

foreach ( [ 'GOPCS_TEST_WP_DIR', 'GOPCS_TEST_CONTENT_DIR', 'GOPCS_TEST_DB_HOST' ] as $gopcs_required ) {
	if ( ! getenv( $gopcs_required ) ) {
		fwrite( STDERR, "$gopcs_required is not set. Run the suite with composer test:integration.\n" );
		exit( 2 );
	}
}

define( 'ABSPATH', rtrim( getenv( 'GOPCS_TEST_WP_DIR' ), '/' ) . '/' );
define( 'WP_CONTENT_DIR', getenv( 'GOPCS_TEST_CONTENT_DIR' ) );

define( 'DB_NAME', getenv( 'GOPCS_TEST_DB_NAME' ) ?: 'gopcs_tests' );
define( 'DB_USER', getenv( 'GOPCS_TEST_DB_USER' ) ?: 'root' );
define( 'DB_PASSWORD', getenv( 'GOPCS_TEST_DB_PASSWORD' ) ?: '' );
define( 'DB_HOST', getenv( 'GOPCS_TEST_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'PHP Compatibility Scanner tests' );
define( 'WP_PHP_BINARY', PHP_BINARY );
define( 'WP_DEBUG', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );

$table_prefix = 'wptests_';
