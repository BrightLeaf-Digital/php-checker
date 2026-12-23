<?php
/**
 * @package BrightLeafDigital\PhpChecker
 */

namespace BrightLeafDigital\PhpChecker\Tests\Unit;

use BrightLeaf_Digital_Php_Checker_Plugin as Scanner;
use Exception;
use GOPCS_Test_Theme;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Fixtures shared by the unit tests.
 */
abstract class ScannerTestCase extends TestCase {

	protected const NONCE_ACTION = 'brightleaf_digital_php_checker';
	protected const NONCE_FIELD  = 'brightleaf_digital_php_checker_nonce';

	/** Fine on PHP 7.4, an error from 8.0 on. */
	protected const REMOVED_IN_8 = "<?php\n\$secret = 'hunter2-not-for-reports';\n\$f = create_function( '', 'return 1;' );\n";
	protected const CLEAN        = "<?php\necho 'fine';\n";

	protected function setUp(): void {
		parent::setUp();
		gopcs_test_reset();
		foreach ( [ 'page_job' => [], 'page_error' => '', 'page_notice' => '', 'held_lock' => '' ] as $name => $value ) {
			$property = new ReflectionProperty( Scanner::class, $name );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, $value );
		}
	}

	protected function tearDown(): void {
		foreach ( [ WP_PLUGIN_DIR, dirname( WP_PLUGIN_DIR ) . '/themes' ] as $directory ) {
			foreach ( array_diff( scandir( $directory ), [ '.', '..' ] ) as $entry ) {
				gopcs_test_remove( $directory . '/' . $entry );
			}
		}
		parent::tearDown();
	}

	/**
	 * Calls a private static method of the scanner.
	 *
	 * @param string $method  Method name.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	protected function call( string $method, ...$args ) {
		$reflection = new ReflectionMethod( Scanner::class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$reflection->setAccessible( true );
		}
		return $reflection->invoke( null, ...$args );
	}

	protected function add_plugin( string $slug, string $code = self::CLEAN ): void {
		if ( '.php' === substr( $slug, -4 ) ) {
			file_put_contents( WP_PLUGIN_DIR . '/' . $slug, $code );
			$GLOBALS['gopcs_test']['plugins'][] = $slug;
			return;
		}
		mkdir( WP_PLUGIN_DIR . '/' . $slug );
		file_put_contents( WP_PLUGIN_DIR . '/' . $slug . '/main.php', $code );
		$GLOBALS['gopcs_test']['plugins'][] = $slug . '/main.php';
	}

	protected function add_theme( string $stylesheet, string $parent = '', string $code = self::CLEAN ): void {
		$directory = dirname( WP_PLUGIN_DIR ) . '/themes/' . $stylesheet;
		mkdir( $directory );
		file_put_contents( $directory . '/functions.php', $code );
		$GLOBALS['gopcs_test']['themes'][ $stylesheet ] = new GOPCS_Test_Theme(
			[
				'Name'     => ucfirst( $stylesheet ),
				'Template' => $parent,
			]
		);
	}

	/**
	 * The form's fields without the plugin prefix.
	 */
	protected function request( array $fields ): array {
		$request = [];
		foreach ( $fields + [ 'target' => '99.0' ] as $name => $value ) {
			$request[ 'brightleaf_digital_php_checker_' . $name ] = $value;
		}
		return $request;
	}

	/**
	 * Creates a job from form fields.
	 */
	protected function create_job( array $fields ): array {
		return $this->call( 'create_job', $this->call( 'parse_request', $this->request( $fields ) ) );
	}

	/**
	 * Stores a job comparing PHP 7.4 with 8.4, whatever PHP runs the tests.
	 */
	protected function store_job( array $plugins, array $changes = [] ): string {
		$job = $this->create_job( [ 'plugins' => $plugins ] )['job'];
		$job = array_merge(
			$job,
			[
				'runtime' => '7.4',
				'target'  => '8.4',
			],
			$changes
		);
		$this->call( 'save_job', $job );
		return $job['id'];
	}

	protected function stored_job( string $id ): array {
		return $GLOBALS['gopcs_test']['transients'][ Scanner::TRANSIENT_PREFIX . $id ];
	}

	protected function step( string $id ): array {
		return $this->call( 'process_next_item', $id );
	}

	protected function sign( string $nonce_action = self::NONCE_ACTION ): void {
		$_POST[ self::NONCE_FIELD ]    = wp_create_nonce( $nonce_action );
		$_REQUEST[ self::NONCE_FIELD ] = $_POST[ self::NONCE_FIELD ];
	}

	/**
	 * Runs a callback that should end the request.
	 */
	protected function ended_by( callable $callback ): Exception {
		try {
			$callback();
		} catch ( \GOPCS_Test_Json_Response | \GOPCS_Test_Bad_Nonce | \GOPCS_Test_Redirect | \GOPCS_Test_Died $end ) {
			return $end;
		}
		$this->fail( 'The request went on.' );
	}

	/**
	 * What the Tools page prints.
	 */
	protected function page(): string {
		ob_start();
		try {
			Scanner::render_page();
		} finally {
			$html = ob_get_clean();
		}
		return $html;
	}
}
