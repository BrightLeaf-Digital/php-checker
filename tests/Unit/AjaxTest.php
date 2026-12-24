<?php
/**
 * @package BrightLeafDigital\PhpChecker
 */

namespace BrightLeafDigital\PhpChecker\Tests\Unit;

use BrightLeaf_Digital_Php_Checker_Plugin as Scanner;
use GOPCS_Test_Bad_Nonce;
use GOPCS_Test_Json_Response;
use ReflectionClass;

/**
 * The four AJAX handlers: who may call them, and what each does to the job.
 */
final class AjaxTest extends ScannerTestCase {

	private const PREFIX  = 'wp_ajax_brightleaf_digital_php_checker_';
	private const ACTIONS = [
		'scan_start'        => 'ajax_scan_start',
		'scan_status'       => 'ajax_scan_status',
		'scan_cancel'       => 'ajax_scan_cancel',
		'scan_toggle_pause' => 'ajax_scan_toggle_pause',
	];

	/**
	 * @var string
	 */
	private $job_id;

	protected function setUp(): void {
		parent::setUp();
		$this->add_plugin( 'sample' );
		$this->job_id                 = $this->store_job( [ 'sample' ] );
		$GLOBALS['gopcs_test']['caps'] = [ 'manage_options' ];
		$_POST                        = $this->request( [ 'plugins' => [ 'sample' ] ] ) + [
			'job_id' => $this->job_id,
			'tick'   => '1',
		];
	}

	public function test_the_handlers_tested_here_are_all_there_are_and_none_is_public(): void {
		$hooks = array_filter(
			$GLOBALS['gopcs_test_hooks'],
			static function ( $hook ) {
				return 0 === strpos( $hook, 'wp_ajax' ) || 0 === strpos( $hook, 'admin_post' );
			},
			ARRAY_FILTER_USE_KEY
		);
		$expected = [];
		foreach ( self::ACTIONS as $action => $method ) {
			$expected[ self::PREFIX . $action ] = [ [ Scanner::class, $method ] ];
		}
		$this->assertSame( $expected, $hooks );

		$methods = [];
		foreach ( ( new ReflectionClass( Scanner::class ) )->getMethods() as $method ) {
			if ( 0 === strpos( $method->getName(), 'ajax_' ) ) {
				$methods[] = $method->getName();
			}
		}
		$this->assertEqualsCanonicalizing( array_values( self::ACTIONS ), $methods );
	}

	public function actions(): array {
		$rows = [];
		foreach ( array_keys( self::ACTIONS ) as $action ) {
			$rows[ $action ] = [ $action ];
		}
		return $rows;
	}

	/**
	 * @dataProvider actions
	 */
	public function test_a_request_without_a_valid_nonce_changes_nothing( string $action ): void {
		$this->assert_refused( $action, GOPCS_Test_Bad_Nonce::class );
		$this->sign( 'another_action' );
		$this->assert_refused( $action, GOPCS_Test_Bad_Nonce::class );
	}

	/**
	 * @dataProvider actions
	 */
	public function test_a_user_without_manage_options_changes_nothing( string $action ): void {
		$GLOBALS['gopcs_test']['caps'] = [ 'read', 'edit_posts', 'edit_theme_options' ];
		$this->sign();
		$response = $this->assert_refused( $action, GOPCS_Test_Json_Response::class );
		$this->assertFalse( $response->success );
		$this->assertSame( 'Insufficient permissions.', $response->data['message'] );
	}

	/**
	 * @dataProvider actions
	 */
	public function test_on_a_network_every_action_needs_a_network_administrator( string $action ): void {
		$GLOBALS['gopcs_test']['multisite'] = true;
		$this->sign();
		$response = $this->assert_refused( $action, GOPCS_Test_Json_Response::class );
		$this->assertSame( 'Insufficient permissions.', $response->data['message'] );

		$GLOBALS['gopcs_test']['caps'][] = 'manage_network_plugins';
		$this->assertTrue( $this->send( $action )->success );
	}

	/**
	 * @dataProvider actions
	 */
	public function test_an_administrator_with_a_nonce_is_let_in( string $action ): void {
		$this->sign();
		$this->assertTrue( $this->send( $action )->success );
	}

	public function test_start_stores_a_job_and_returns_its_id(): void {
		$this->sign();
		$response = $this->send( 'scan_start' );
		$job      = $this->stored_job( $response->data['job_id'] );
		$this->assertNotSame( $this->job_id, $job['id'] );
		$this->assertSame( 'queued', $job['status'] );
		$this->assertSame( [ 'plugin:sample' ], array_column( $job['targets'], 'key' ) );
	}

	public function test_start_reports_why_no_job_was_made(): void {
		$_POST = $this->request( [ 'plugins' => [ 'missing' ] ] );
		$this->sign();
		$before   = $GLOBALS['gopcs_test']['transients'];
		$response = $this->send( 'scan_start' );
		$this->assertFalse( $response->success );
		$this->assertSame( 'No plugins or themes selected.', $response->data['message'] );
		$this->assertSame( $before, $GLOBALS['gopcs_test']['transients'] );
	}

	public function test_status_scans_only_when_asked_to(): void {
		$this->sign();
		unset( $_POST['tick'] );
		$this->assertSame(
			[
				'status'   => 'queued',
				'progress' => 0,
				'message'  => 'Queued',
			],
			$this->send( 'scan_status' )->data
		);

		$_POST['tick'] = '1';
		$data          = $this->send( 'scan_status' )->data;
		$this->assertSame( 'done', $data['status'] );
		$this->assertSame( 100, $data['progress'] );
		$this->assertStringContainsString( 'Plugin: sample', $data['html'] );
	}

	public function test_cancel_is_carried_out_by_the_next_poll(): void {
		$this->sign();
		$this->assertSame( 'cancelling', $this->send( 'scan_cancel' )->data['status'] );
		$data = $this->send( 'scan_status' )->data;
		$this->assertSame( 'cancelled', $data['status'] );
		$this->assertStringContainsString( '1 item was not scanned', $data['html'] );
	}

	public function test_pause_holds_the_scan_until_resumed(): void {
		$this->sign();
		$this->assertSame( 'paused', $this->send( 'scan_toggle_pause' )->data['status'] );
		$this->assertSame( 'paused', $this->send( 'scan_status' )->data['status'] );
		$this->assertSame( [], $this->stored_job( $this->job_id )['per_target'] );
		$this->assertSame( 'running', $this->send( 'scan_toggle_pause' )->data['status'] );
		$this->assertSame( 'done', $this->send( 'scan_status' )->data['status'] );
	}

	/**
	 * @dataProvider job_actions
	 */
	public function test_an_unknown_or_missing_job_is_an_error( string $action ): void {
		$this->sign();
		$_POST['job_id'] = '';
		$response        = $this->send( $action );
		$this->assertFalse( $response->success );
		$this->assertSame( 'Missing job_id.', $response->data['message'] );

		$_POST['job_id'] = 'nope';
		$response        = $this->send( $action );
		$this->assertFalse( $response->success );
		$this->assertStringStartsWith( 'Job not found', $response->data['message'] );
	}

	public function job_actions(): array {
		return array_diff_key( $this->actions(), [ 'scan_start' => true ] );
	}

	/**
	 * A job ID can only name one of the scanner's own transients.
	 */
	public function test_a_job_id_cannot_leave_the_scanner_transients(): void {
		$this->sign();
		$GLOBALS['gopcs_test']['transients']['other'] = [ 'status' => 'done' ];
		$_POST['job_id']                              = '../../other';
		unset( $_POST['tick'] );
		$this->assertFalse( $this->send( 'scan_status' )->success );

		$_POST['job_id'] = '%' . $this->job_id . "';--/";
		$this->assertFalse( $this->send( 'scan_status' )->success );
		$_POST['job_id'] = $this->job_id . "';/";
		$this->assertTrue( $this->send( 'scan_status' )->success );
	}

	private function send( string $action ): \Exception {
		return $this->ended_by(
			static function () use ( $action ) {
				do_action( self::PREFIX . $action );
			}
		);
	}

	private function assert_refused( string $action, string $expected ): \Exception {
		$before   = $GLOBALS['gopcs_test'];
		$response = $this->send( $action );
		$this->assertInstanceOf( $expected, $response );
		$this->assertSame( $before, $GLOBALS['gopcs_test'] );
		return $response;
	}
}
