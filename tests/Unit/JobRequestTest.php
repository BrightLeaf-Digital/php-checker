<?php
/**
 * @package BrightLeafDigital\PhpChecker
 */

namespace BrightLeafDigital\PhpChecker\Tests\Unit;

/**
 * What a scan request may select. Only installed plugins and themes can become scan paths.
 */
final class JobRequestTest extends ScannerTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->add_plugin( 'alpha' );
		$this->add_plugin( 'beta' );
		$this->add_plugin( 'hello.php' );
		file_put_contents( WP_PLUGIN_DIR . '/index.php', '<?php // Silence.' );
		file_put_contents( WP_PLUGIN_DIR . '/notes.txt', 'not a plugin' );
		$this->add_theme( 'parent' );
		$this->add_theme( 'child', 'parent' );
	}

	/**
	 * @dataProvider outside_paths
	 */
	public function test_nothing_outside_the_installed_plugins_and_themes_is_scanned( string $path ): void {
		foreach ( [ 'plugins', 'themes' ] as $field ) {
			$this->assertSame( [ 'error' => 'No plugins or themes selected.' ], $this->create_job( [ $field => [ $path ] ] ), $field );
		}
		$job = $this->create_job( [ 'plugins' => [ $path, 'alpha' ] ] )['job'];
		$this->assertSame( [ WP_PLUGIN_DIR . '/alpha' ], array_column( $job['targets'], 'path' ) );
		$this->assertSame( [], $GLOBALS['gopcs_test']['locked'] );
	}

	public function outside_paths(): array {
		return [
			'parent directory'         => [ '..' ],
			'this directory'           => [ '.' ],
			'empty'                    => [ '' ],
			'traversal'                => [ '../../../wp-config.php' ],
			'through a real plugin'    => [ 'alpha/../../themes' ],
			'inside a real plugin'     => [ 'alpha/main.php' ],
			'absolute'                 => [ '/etc/passwd' ],
			'a file that is no plugin' => [ 'notes.txt' ],
			'the index file'           => [ 'index.php' ],
			'a phpcs option'           => [ '--report-file=/tmp/x' ],
			'a stream'                 => [ 'php://filter/resource=x' ],
			'encoded traversal'        => [ '..%2F..%2Fwp-config.php' ],
		];
	}

	public function test_selected_items_are_scanned_once_each(): void {
		$job = $this->create_job(
			[
				'plugins' => [ 'hello.php', 'alpha', 'alpha' ],
				'themes'  => [ 'parent', 'parent' ],
			]
		)['job'];
		$this->assertSame( [ 'plugin:hello.php', 'plugin:alpha', 'theme:parent' ], array_column( $job['targets'], 'key' ) );
		$this->assertSame( dirname( WP_PLUGIN_DIR ) . '/themes/parent', $job['targets'][2]['path'] );
		$this->assertSame( 'Theme: Parent (parent)', $job['targets'][2]['label'] );
	}

	public function test_scan_all_takes_every_plugin_and_theme(): void {
		$job = $this->create_job(
			[
				'scan_all'   => '1',
				'themes_all' => '1',
			]
		)['job'];
		$this->assertSame(
			[ 'plugin:alpha', 'plugin:beta', 'plugin:hello.php', 'theme:parent', 'theme:child' ],
			array_column( $job['targets'], 'key' )
		);
	}

	public function test_a_child_theme_brings_its_parent_only_when_asked(): void {
		$with = $this->create_job(
			[
				'themes'            => [ 'child' ],
				'scan_parent_child' => '1',
			]
		)['job'];
		$this->assertSame( [ 'theme:child', 'theme:parent' ], array_column( $with['targets'], 'key' ) );

		$without = $this->create_job( [ 'themes' => [ 'child' ] ] )['job'];
		$this->assertSame( [ 'theme:child' ], array_column( $without['targets'], 'key' ) );
	}

	/**
	 * @dataProvider unusable_targets
	 *
	 * @param mixed $target Posted target.
	 */
	public function test_the_target_must_be_newer_than_this_php( $target ): void {
		// Core only notices the array; the scan must still be refused.
		$result = @$this->create_job(
			[
				'plugins' => [ 'alpha' ],
				'target'  => $target,
			]
		);
		$this->assertStringStartsWith( 'Target PHP must be greater than runtime PHP ', $result['error'] );
		$this->assertSame( [], $GLOBALS['gopcs_test']['transients'] );
	}

	public function unusable_targets(): array {
		return [
			'current' => [ PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION ],
			'older'   => [ '5.6' ],
			'empty'   => [ '' ],
			'words'   => [ 'latest' ],
			'array'   => [ [ '99.0' ] ],
		];
	}

	public function test_options_are_read_from_the_form(): void {
		$job = $this->create_job(
			[
				'plugins'          => [ 'alpha' ],
				'include_warnings' => '1',
				'extra_excludes'   => ' A.B.C , ,D.E.F',
			]
		)['job'];
		$this->assertTrue( $job['include_warnings'] );
		$this->assertSame( [ 'A.B.C', 'D.E.F' ], array_values( $job['extra_excludes'] ) );
		$this->assertFalse( $this->create_job( [ 'plugins' => [ 'alpha' ] ] )['job']['include_warnings'] );
	}

	public function test_a_selection_that_is_not_a_list_is_ignored(): void {
		$this->assertSame(
			[ 'error' => 'No plugins or themes selected.' ],
			$this->create_job(
				[
					'plugins' => 'alpha',
					'themes'  => 'parent',
				]
			)
		);
	}
}
