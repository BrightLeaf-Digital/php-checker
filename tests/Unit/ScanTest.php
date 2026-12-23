<?php
/**
 * @package BrightLeafDigital\PhpChecker
 */

namespace BrightLeafDigital\PhpChecker\Tests\Unit;

use BrightLeaf_Digital_Php_Checker_Plugin as Scanner;

/**
 * Scan steps with the bundled PHP_CodeSniffer and PHPCompatibility.
 */
final class ScanTest extends ScannerTestCase {

	public function test_only_issues_new_in_the_target_are_reported(): void {
		// The mysql_ functions went away in 7.0, so 7.4 already has that problem.
		$this->add_plugin( 'old', self::REMOVED_IN_8 . "mysql_connect( 'x' );\n" );
		$id  = $this->store_job( [ 'old' ] );
		$job = $this->step( $id );

		$this->assertSame( 'done', $job['status'] );
		$result = $job['per_target']['plugin:old'];
		$this->assertSame( '', $result['error'] );
		$this->assertSame( 1, $result['issues'] );
		$this->assertSame( 3, $result['messages'][0]['line'] );
		$this->assertStringContainsString( 'create_function', $result['messages'][0]['message'] );
		$this->assertStringNotContainsString( 'mysql_connect', $job['final_html'] );
	}

	public function test_the_report_shows_the_place_and_not_the_code(): void {
		$this->add_plugin( 'old', self::REMOVED_IN_8 );
		$html = $this->step( $this->store_job( [ 'old' ] ) )['final_html'];
		$this->assertStringContainsString( '<td>old/main.php</td><td>3</td>', $html );
		$this->assertStringNotContainsString( 'hunter2', $html );
		$this->assertStringNotContainsString( 'hunter2', serialize( $GLOBALS['gopcs_test']['options'] ) );
		$this->assertStringNotContainsString( WP_PLUGIN_DIR, $html );
	}

	public function test_warnings_are_reported_only_on_request(): void {
		// Optional before required: deprecated, so a warning, from 8.0.
		$this->add_plugin( 'soft', "<?php\nfunction soft( \$a = 1, \$b ) { return \$b; }\n" );
		$this->assertSame( 0, $this->step( $this->store_job( [ 'soft' ] ) )['per_target']['plugin:soft']['issues'] );
		$job = $this->step( $this->store_job( [ 'soft' ], [ 'include_warnings' => true ] ) );
		$this->assertGreaterThan( 0, $job['per_target']['plugin:soft']['issues'] );
		$this->assertSame( 'WARNING', $job['per_target']['plugin:soft']['messages'][0]['type'] );
	}

	public function test_each_step_scans_one_item(): void {
		$this->add_plugin( 'a' );
		$this->add_plugin( 'b', self::REMOVED_IN_8 );
		$id  = $this->store_job( [ 'a', 'b' ] );
		$job = $this->step( $id );
		$this->assertSame( 'running', $job['status'] );
		$this->assertSame( 50, $job['progress'] );
		$this->assertSame( [ 'plugin:a' ], array_keys( $job['per_target'] ) );
		$this->assertArrayNotHasKey( Scanner::OPT_LAST_SCAN, $GLOBALS['gopcs_test']['options'] );

		$this->assertSame( 'done', $this->step( $id )['status'] );
		$options = $GLOBALS['gopcs_test']['options'];
		$this->assertSame(
			[
				'a' => [ 'issues' => 0 ],
				'b' => [ 'issues' => 1 ],
			],
			$options[ Scanner::OPT_LAST_SCAN ]['results']
		);
		$this->assertSame( [ 'plugin:a', 'plugin:b' ], array_keys( $options[ Scanner::OPT_SAVED_REPORT ]['per_target'] ) );
		$this->assertSame( 1, $options[ Scanner::OPT_SCAN_COUNT ] );
	}

	public function test_a_finished_job_is_not_counted_or_saved_again(): void {
		$this->add_plugin( 'a' );
		$id = $this->store_job( [ 'a' ] );
		$this->step( $id );
		unset( $GLOBALS['gopcs_test']['options'][ Scanner::OPT_SAVED_REPORT ] );
		$this->assertSame( 'done', $this->step( $id )['status'] );
		$this->assertSame( 1, $GLOBALS['gopcs_test']['options'][ Scanner::OPT_SCAN_COUNT ] );
		$this->assertArrayNotHasKey( Scanner::OPT_SAVED_REPORT, $GLOBALS['gopcs_test']['options'] );
	}

	public function test_a_failed_scan_is_never_reported_as_compatible(): void {
		$this->add_plugin( 'a' );
		$job = $this->step( $this->store_job( [ 'a' ], [ 'extra_excludes' => [ 'Not.A' ] ] ) );
		$this->assertStringStartsWith( 'Baseline scan (PHP 7.4) failed: ', $job['per_target']['plugin:a']['error'] );
		$this->assertStringContainsString( 'could not be scanned', $job['final_html'] );
		$this->assertStringNotContainsString( 'Compatible', $job['final_html'] );
		$this->assertSame( [], $GLOBALS['gopcs_test']['options'][ Scanner::OPT_LAST_SCAN ]['results'] );
	}

	public function test_an_excluded_sniff_is_left_out(): void {
		$this->add_plugin( 'old', self::REMOVED_IN_8 );
		$job = $this->step( $this->store_job( [ 'old' ], [ 'extra_excludes' => [ 'PHPCompatibility.FunctionUse.RemovedFunctions' ] ] ) );
		$this->assertSame( 0, $job['per_target']['plugin:old']['issues'] );
		$this->assertSame( '', $job['per_target']['plugin:old']['error'] );
	}

	public function test_a_plugin_without_php_files_is_compatible(): void {
		mkdir( WP_PLUGIN_DIR . '/assets-only' );
		file_put_contents( WP_PLUGIN_DIR . '/assets-only/style.css', 'a{}' );
		$job = $this->step( $this->store_job( [ 'assets-only' ] ) );
		$this->assertSame( '', $job['per_target']['plugin:assets-only']['error'] );
		$this->assertStringContainsString( 'Compatible.', $job['final_html'] );
	}

	public function test_an_item_that_keeps_killing_the_request_is_given_up(): void {
		$this->add_plugin( 'a' );
		$this->add_plugin( 'b' );
		$id  = $this->store_job( [ 'a', 'b' ], [ 'item_attempts' => Scanner::MAX_ITEM_ATTEMPTS ] );
		$job = $this->step( $id );
		$this->assertStringContainsString( '3 attempts did not finish', $job['per_target']['plugin:a']['error'] );
		$this->assertSame( 0, $job['item_attempts'] );
		$this->assertSame( '', $this->step( $id )['per_target']['plugin:b']['error'] );
	}

	public function test_the_attempt_is_counted_before_the_scan(): void {
		$this->add_plugin( 'a' );
		$id    = $this->store_job( [ 'a' ] );
		$saved = [];
		$GLOBALS['gopcs_test']['on_save'] = function () use ( $id, &$saved ) {
			$saved[] = $this->stored_job( $id )['item_attempts'] ?? null;
		};
		$this->step( $id );
		$this->assertContains( 1, $saved );
	}

	public function test_a_stop_requested_during_a_scan_is_kept(): void {
		$this->add_plugin( 'a' );
		$this->add_plugin( 'b' );
		$id = $this->store_job( [ 'a', 'b' ] );
		$GLOBALS['gopcs_test']['on_save'] = function ( $name ) use ( $id ) {
			if ( 1 === ( $this->stored_job( $id )['item_attempts'] ?? 0 ) ) {
				$GLOBALS['gopcs_test']['transients'][ $name ]['cancel_requested'] = true;
			}
		};
		$this->step( $id );
		$job = $this->step( $id );
		$this->assertSame( 'cancelled', $job['status'] );
		$this->assertSame( [ 'plugin:a' ], array_keys( $job['per_target'] ) );
		$this->assertStringContainsString( '<strong>Plugin: b</strong>', $job['final_html'] );
		$this->assertArrayNotHasKey( Scanner::OPT_LAST_SCAN, $GLOBALS['gopcs_test']['options'] );
	}

	public function test_a_second_request_does_not_scan_while_one_is_running(): void {
		$this->add_plugin( 'a' );
		$id   = $this->store_job( [ 'a' ] );
		$lock = Scanner::TRANSIENT_PREFIX . $id;
		$GLOBALS['gopcs_test']['locks'][ $lock ] = 60;
		$this->assertSame( 'queued', $this->step( $id )['status'] );
		$this->assertArrayHasKey( $lock, $GLOBALS['gopcs_test']['locks'] );

		unset( $GLOBALS['gopcs_test']['locks'][ $lock ] );
		$this->assertSame( 'done', $this->step( $id )['status'] );
		$this->assertSame( [ $lock ], $GLOBALS['gopcs_test']['locked'] );
		$this->assertSame( [], $GLOBALS['gopcs_test']['locks'] );
	}

	public function test_a_fatal_error_gives_the_lock_back(): void {
		$this->call( 'acquire_job_lock', 'some-lock' );
		$this->assertSame( 'the message', Scanner::release_job_lock_on_fatal( 'the message' ) );
		$this->assertSame( [], $GLOBALS['gopcs_test']['locks'] );
	}

	public function test_stored_messages_are_capped(): void {
		$this->add_plugin( 'many', "<?php\n" . str_repeat( "create_function( '', '' );\n", Scanner::PER_PLUGIN_MSG_LIMIT + 5 ) );
		$job = $this->step( $this->store_job( [ 'many' ] ) );
		$this->assertCount( Scanner::PER_PLUGIN_MSG_LIMIT, $job['per_target']['plugin:many']['messages'] );
	}

	public function test_a_scan_leaves_nothing_behind(): void {
		$this->add_plugin( 'a' );
		$argv = [ 'some', 'arguments' ];
		$old  = [ $_SERVER['argv'], $GLOBALS['argv'] ?? null ];

		$_SERVER['argv'] = $argv;
		$GLOBALS['argv'] = $argv;
		$this->step( $this->store_job( [ 'a' ] ) );
		$after = [ $_SERVER['argv'] ?? null, $GLOBALS['argv'] ?? null ];
		list( $_SERVER['argv'], $GLOBALS['argv'] ) = $old;

		$this->assertSame( [ $argv, $argv ], $after );
		$this->assertCount( 2, $GLOBALS['gopcs_test']['temp_files'] );
		foreach ( $GLOBALS['gopcs_test']['temp_files'] as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
	}

	public function test_text_from_scanned_files_is_escaped(): void {
		$html = $this->call(
			'build_final_html_from_targets',
			'7.4',
			'8.4',
			[
				[
					'type'  => 'plugin',
					'slug'  => '<i>slug',
					'label' => 'x',
					'key'   => 'p',
				],
				[
					'type'  => 'theme',
					'slug'  => 'theme',
					'label' => 'Theme: <img src=x onerror=1>',
					'key'   => 't',
				],
				[
					'type'  => 'theme',
					'slug'  => 'left',
					'label' => '<script>left',
					'key'   => 'missing',
				],
				[
					'type'  => 'theme',
					'slug'  => 'fine',
					'label' => '<script>fine',
					'key'   => 'ok',
				],
			],
			[
				'p'  => [
					'issues'   => 1,
					'messages' => [
						[
							'path'    => WP_PLUGIN_DIR . '/x/<b>.php',
							'line'    => 1,
							'column'  => 1,
							'type'    => '<u>',
							'message' => '<script>alert(1)</script>',
							'source'  => '"><script>',
						],
					],
				],
				't'  => [
					'issues' => 0,
					'error'  => '<script>failed',
				],
				'ok' => [ 'issues' => 0 ],
			]
		);
		$this->assertDoesNotMatchRegularExpression( '/<(script|img|i|b|u)\b/', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)', $html );
	}
}
