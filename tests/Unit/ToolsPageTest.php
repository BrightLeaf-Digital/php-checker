<?php
/**
 * @package BrightLeafDigital\PhpChecker
 */

namespace BrightLeafDigital\PhpChecker\Tests\Unit;

use BrightLeaf_Digital_Php_Checker_Plugin as Scanner;
use GOPCS_Test_Bad_Nonce;
use GOPCS_Test_Died;
use GOPCS_Test_Redirect;

/**
 * The Tools page, its form posts and the scan that runs without JavaScript.
 */
final class ToolsPageTest extends ScannerTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->add_plugin( 'sample' );
		$GLOBALS['gopcs_test']['caps'] = [ 'manage_options' ];
	}

	public function test_only_administrators_get_the_page(): void {
		Scanner::register_tools_page();
		$this->assertSame( [ Scanner::PAGE_SLUG => 'manage_options' ], $GLOBALS['gopcs_test']['pages'] );
		$this->assertStringContainsString( 'Run scan', $this->page() );

		$GLOBALS['gopcs_test']['caps']  = [ 'read' ];
		$GLOBALS['gopcs_test']['pages'] = [];
		Scanner::register_tools_page();
		$this->assertSame( [], $GLOBALS['gopcs_test']['pages'] );
		$this->assertInstanceOf( GOPCS_Test_Died::class, $this->ended_by( [ $this, 'page' ] ) );
	}

	public function test_on_a_network_only_network_administrators_get_the_page(): void {
		$GLOBALS['gopcs_test']['multisite'] = true;
		Scanner::register_tools_page();
		$this->assertSame( [], $GLOBALS['gopcs_test']['pages'] );
		$this->assertInstanceOf( GOPCS_Test_Died::class, $this->ended_by( [ $this, 'page' ] ) );

		$GLOBALS['gopcs_test']['caps'] = [ 'manage_options', 'manage_network_plugins' ];
		Scanner::register_tools_page();
		$this->assertSame( [ Scanner::PAGE_SLUG => 'manage_network_plugins' ], $GLOBALS['gopcs_test']['pages'] );
		$this->assertStringContainsString( 'Run scan', $this->page() );
	}

	/**
	 * @dataProvider posts
	 */
	public function test_a_post_needs_the_nonce_and_the_capability( array $post ): void {
		$id    = $this->store_job( [ 'sample' ] );
		$_POST = $post + [ 'job_id' => $id ] + $this->request( [ 'plugins' => [ 'sample' ] ] );
		$GLOBALS['gopcs_test']['options'][ Scanner::OPT_SAVED_REPORT ] = [ 'kept' ];
		$before = $GLOBALS['gopcs_test'];

		$this->sign( 'another_action' );
		$this->assertInstanceOf( GOPCS_Test_Bad_Nonce::class, $this->ended_by( [ Scanner::class, 'handle_page_load' ] ) );
		$this->assertSame( $before, $GLOBALS['gopcs_test'] );

		$this->sign();
		$GLOBALS['gopcs_test']['caps'] = [ 'read' ];
		$before                        = $GLOBALS['gopcs_test'];
		Scanner::handle_page_load();
		$this->assertSame( $before, $GLOBALS['gopcs_test'] );
	}

	public function posts(): array {
		return [
			'start' => [ [] ],
			'stop'  => [ [ 'brightleaf_digital_php_checker_stop' => '1' ] ],
			'clear' => [ [ 'brightleaf_digital_php_checker_clear_report' => '1' ] ],
		];
	}

	public function test_the_whole_scan_works_without_javascript(): void {
		$_POST = $this->request( [ 'plugins' => [ 'sample' ] ] );
		$this->sign();
		$redirect = $this->ended_by( [ Scanner::class, 'handle_page_load' ] );
		$this->assertInstanceOf( GOPCS_Test_Redirect::class, $redirect );

		$_POST = [];
		parse_str( parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $_GET );
		$id  = $_GET[ Scanner::JOB_QUERY_ARG ];
		$job = $this->stored_job( $id );
		$this->call( 'save_job', array_merge( $job, [ 'runtime' => '7.4', 'target' => '8.4' ] ) );
		Scanner::handle_page_load();
		$this->assertSame( 'done', $this->stored_job( $id )['status'] );
		$this->assertStringContainsString( 'Plugin: sample', $this->page() );
	}

	public function test_a_scan_step_needs_the_nonce_of_its_own_job(): void {
		$first  = $this->store_job( [ 'sample' ] );
		$second = $this->store_job( [ 'sample' ] );
		foreach ( [ '', wp_create_nonce( self::NONCE_ACTION ), wp_create_nonce( 'brightleaf_digital_php_checker_job_' . $second ) ] as $nonce ) {
			$_GET = [
				Scanner::JOB_QUERY_ARG => $first,
				'_wpnonce'             => $nonce,
			];
			Scanner::handle_page_load();
			$this->assertSame( 'queued', $this->stored_job( $first )['status'] );
			$this->assertStringContainsString( 'This scan link has expired.', $this->page() );
		}
	}

	public function test_stop_marks_the_job_and_returns_to_it(): void {
		$id    = $this->store_job( [ 'sample' ] );
		$_POST = [
			'brightleaf_digital_php_checker_stop' => '1',
			'job_id'                              => $id,
		];
		$this->sign();
		$redirect = $this->ended_by( [ Scanner::class, 'handle_page_load' ] );
		$this->assertStringContainsString( $id, $redirect->getMessage() );
		$this->assertTrue( $this->stored_job( $id )['cancel_requested'] );

		$_POST['job_id'] = 'gone';
		Scanner::handle_page_load();
		$this->assertStringContainsString( 'Job not found or expired.', $this->page() );
	}

	public function test_the_saved_report_is_shown_until_it_is_cleared(): void {
		$this->step( $this->store_job( [ 'sample' ] ) );
		$page = $this->page();
		$this->assertStringContainsString( 'Saved report', $page );
		$this->assertStringContainsString( 'Plugin: sample', $page );

		$_POST = [ 'brightleaf_digital_php_checker_clear_report' => '1' ];
		$this->sign();
		Scanner::handle_page_load();
		$page = $this->page();
		$this->assertStringContainsString( 'Saved report cleared.', $page );
		$this->assertStringNotContainsString( 'Last completed scan', $page );
	}

	public function test_a_refused_scan_keeps_the_choices(): void {
		$_POST = $this->request(
			[
				'target'         => '5.6',
				'plugins'        => [ 'sample' ],
				'extra_excludes' => '"><script>x',
			]
		);
		$this->sign();
		Scanner::handle_page_load();
		$page = $this->page();
		$this->assertStringContainsString( 'Target PHP must be greater', $page );
		$this->assertMatchesRegularExpression( '/value="sample" checked/', $page );
		$this->assertStringContainsString( '&quot;&gt;&lt;script&gt;x', $page );
		$this->assertStringNotContainsString( '<script>', $page );

		$this->sign( 'another_action' );
		$this->assertDoesNotMatchRegularExpression( '/value="sample" checked/', $this->page() );
	}

	public function test_the_progress_page_reloads_itself_until_stopped(): void {
		$job  = $this->create_job( [ 'plugins' => [ 'sample' ] ] )['job'];
		$html = $this->call( 'page_job_html', $job );
		$this->assertStringContainsString( 'http-equiv="refresh"', $html );
		$this->assertStringContainsString( 'brightleaf_digital_php_checker_stop', $html );

		$job['status'] = 'cancelling';
		$this->assertStringNotContainsString( 'brightleaf_digital_php_checker_stop', $this->call( 'page_job_html', $job ) );

		$job['status']  = 'error';
		$job['message'] = '<b>bad';
		$this->assertStringContainsString( '&lt;b&gt;bad', $this->call( 'page_job_html', $job ) );
	}

	public function test_scripts_load_on_the_tools_page_only(): void {
		$expected = [
			'dashboard'                  => [],
			'plugins'                    => [ 'brightleaf-digital-php-checker-admin.css' ],
			'tools_page_php-compat-delta' => [ 'brightleaf-digital-php-checker-admin.css', 'brightleaf-digital-php-checker-admin.js' ],
		];
		foreach ( $expected as $screen => $files ) {
			$GLOBALS['gopcs_test']['enqueued'] = [];
			$GLOBALS['gopcs_test']['screen']   = $screen;
			Scanner::enqueue_assets();
			$this->assertSame( $files, $GLOBALS['gopcs_test']['enqueued'], $screen );
		}
		$this->assertSame( 'https://example.test/wp-admin/admin-ajax.php', $GLOBALS['gopcs_test']['localized']['brightleafDigitalPhpCheckerAjax']['ajaxUrl'] );
	}

	public function test_badges_follow_the_last_scan(): void {
		$this->assertSame( [ 'x' ], Scanner::plugin_row_meta_note( [ 'x' ], 'bad/main.php' ) );
		$GLOBALS['gopcs_test']['options'][ Scanner::OPT_LAST_SCAN ] = [
			'runtime' => '7.4',
			'target'  => '<8.4',
			'results' => [
				'bad'       => [ 'issues' => 2 ],
				'hello.php' => [ 'issues' => 0 ],
			],
		];
		$this->assertStringContainsString( '&lt;8.4: 2 new issues', Scanner::plugin_row_meta_note( [], 'bad/main.php' )[0] );
		$this->assertStringContainsString( ': OK', Scanner::plugin_row_meta_note( [], 'hello.php' )[0] );
		$this->assertSame( [], Scanner::plugin_row_meta_note( [], 'other/main.php' ) );
		$this->assertNull( Scanner::plugin_row_meta_note( null, 'bad/main.php' ) );
	}

	/**
	 * @dataProvider stored_scans
	 */
	public function test_outdated_badges_are_dropped( array $stored, bool $kept ): void {
		$GLOBALS['gopcs_test']['options'][ Scanner::OPT_LAST_SCAN ] = $stored;
		Scanner::maybe_bootstrap();
		$this->assertSame( $kept, isset( $GLOBALS['gopcs_test']['options'][ Scanner::OPT_LAST_SCAN ] ) );
	}

	public function stored_scans(): array {
		return [
			'current'                  => [ [ 'target' => '99.0', 'created' => time() ], true ],
			'older than 30 days'       => [ [ 'target' => '99.0', 'created' => time() - 2592001 ], false ],
			'the site reached the PHP' => [ [ 'target' => '7.4', 'created' => time() ], false ],
		];
	}
}
