<?php
/**
 * @package BrightLeafDigital\PhpChecker
 */

namespace BrightLeafDigital\PhpChecker\Tests\Unit;

/**
 * What ships, and what happens when the package is broken.
 */
final class PackageTest extends ScannerTestCase {

	public function test_every_development_path_is_kept_out_of_the_release(): void {
		$root     = dirname( __DIR__, 2 );
		$manifest = json_decode( file_get_contents( $root . '/release.json' ), true );
		foreach ( [ 'tests', 'phpunit.xml', 'phpunit-integration.xml', 'tools', 'composer.json' ] as $path ) {
			$this->assertFileExists( $root . '/' . $path );
			$this->assertContains( $path, $manifest['dev'] );
			foreach ( $manifest['ship'] as $pattern ) {
				$this->assertFalse( fnmatch( $pattern, $path ), "$path would ship through $pattern" );
			}
		}
	}

	public function test_a_missing_autoloader_is_reported_instead_of_fatal(): void {
		$this->add_plugin( 'broken' );
		$main = WP_PLUGIN_DIR . '/broken/scanner.php';
		copy( dirname( __DIR__, 2 ) . '/class-brightleaf-digital-php-checker-plugin.php', $main );
		$code   = 'define( "ABSPATH", __DIR__ . "/" );'
			. 'define( "WP_PLUGIN_DIR", __DIR__ );'
			. 'require ' . var_export( dirname( __DIR__ ) . '/stubs/wordpress-stubs.php', true ) . ';'
			. '$GLOBALS["gopcs_test"]["caps"] = [ "activate_plugins" ];'
			. 'require ' . var_export( $main, true ) . ';'
			. 'do_action( "admin_notices" );';
		$output = [];
		$status = 1;
		exec( escapeshellarg( PHP_BINARY ) . ' -d log_errors=0 -r ' . escapeshellarg( $code ) . ' 2>&1', $output, $status );
		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$this->assertStringContainsString( 'vendor/autoload.php file is missing', implode( "\n", $output ) );
	}
}
