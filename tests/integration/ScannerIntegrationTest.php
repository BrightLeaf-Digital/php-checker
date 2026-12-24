<?php
/**
 * @package BrightLeafDigital\PhpChecker
 */

use BrightLeaf_Digital_Php_Checker_Plugin as Scanner;

/**
 * The scanner through admin-ajax with real nonces, roles, transients and locks.
 */
class ScannerIntegrationTest extends WP_Ajax_UnitTestCase {

	private const PREFIX  = 'brightleaf_digital_php_checker_';
	private const ACTIONS = [ 'scan_start', 'scan_status', 'scan_cancel', 'scan_toggle_pause' ];

	/**
	 * @var string
	 */
	private $plugin;

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$this->plugin = WP_PLUGIN_DIR . '/sample';
		mkdir( $this->plugin );
		file_put_contents( $this->plugin . '/sample.php', "<?php\n/* Plugin Name: Sample */\n\$f = create_function( '', '' );\n" );
	}

	public function tear_down() {
		unlink( $this->plugin . '/sample.php' );
		rmdir( $this->plugin );
		$_REQUEST = [];
		parent::tear_down();
	}

	public function test_visitors_have_no_handler() {
		foreach ( self::ACTIONS as $action ) {
			$this->assertNotFalse( has_action( 'wp_ajax_' . self::PREFIX . $action ), $action );
			$this->assertFalse( has_action( 'wp_ajax_nopriv_' . self::PREFIX . $action ), $action );
		}
	}

	/**
	 * Logs in an administrator, on a network a network administrator.
	 */
	private function log_in_administrator() {
		$this->_setRole( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
	}

	public function test_requests_without_a_valid_nonce_die() {
		$this->log_in_administrator();
		foreach ( self::ACTIONS as $action ) {
			foreach ( [ '', 'wrong', wp_create_nonce( 'other' ) ] as $nonce ) {
				try {
					$this->request( $action, [ 'job_id' => 'x' ], $nonce );
					$this->fail( $action . ' accepted a bad nonce.' );
				} catch ( WPAjaxDieStopException $stopped ) {
					$this->assertSame( '-1', $stopped->getMessage() );
				}
			}
		}
		$this->assertSame( [], $this->rows( 'job' ) );
	}

	/**
	 * On a network every action needs a network administrator.
	 */
	public function test_others_are_refused_even_with_a_valid_nonce() {
		foreach ( is_multisite() ? [ 'editor', 'administrator' ] : [ 'editor' ] as $role ) {
			$this->_setRole( $role );
			foreach ( self::ACTIONS as $action ) {
				$response = $this->request( $action, [ 'job_id' => 'x' ] );
				$this->assertFalse( $response['success'], "$role $action" );
				$this->assertSame( 'Insufficient permissions.', $response['data']['message'], "$role $action" );
			}
		}
		$this->assertSame( [], $this->rows( 'job' ) );
	}

	public function test_a_scan_runs_from_start_to_report() {
		$this->log_in_administrator();
		$start = $this->request( 'scan_start' );
		$this->assertTrue( $start['success'], wp_json_encode( $start ) );
		$id  = $start['data']['job_id'];
		$key = Scanner::TRANSIENT_PREFIX . $id;

		// Compare with 7.4, so the result does not depend on the PHP running the tests.
		$job            = get_transient( $key );
		$job['runtime'] = '7.4';
		$job['target']  = '8.4';
		set_transient( $key, $job, HOUR_IN_SECONDS );

		$poll = [
			'job_id' => $id,
			'tick'   => 1,
		];

		// Another request holds core's lock: nothing is scanned.
		$this->assertTrue( WP_Upgrader::create_lock( $key, 60 ) );
		$this->assertSame( 'queued', $this->request( 'scan_status', $poll )['data']['status'] );
		WP_Upgrader::release_lock( $key );

		$done = $this->request( 'scan_status', $poll );
		$this->assertSame( 'done', $done['data']['status'] );
		$this->assertStringContainsString( 'create_function', $done['data']['html'] );
		$this->assertFalse( get_option( $key . '.lock' ) );
		$this->assertSame( [ 'sample' => [ 'issues' => 1 ] ], get_option( Scanner::OPT_LAST_SCAN )['results'] );

		set_current_screen( 'tools_page_' . Scanner::PAGE_SLUG );
		ob_start();
		Scanner::render_page();
		$page = ob_get_clean();
		$this->assertStringContainsString( 'Saved report', $page );
		$this->assertStringContainsString( 'create_function', $page );
	}

	/**
	 * The only test that loads uninstall.php: it declares a function, so it can be loaded once.
	 */
	public function test_uninstall_removes_everything_the_scanner_stored() {
		$this->_setRole( 'administrator' );
		$sites = [ get_current_blog_id() ];
		if ( is_multisite() ) {
			$sites[] = self::factory()->blog->create();
		}
		foreach ( $sites as $site ) {
			if ( is_multisite() ) {
				switch_to_blog( $site );
			}
			foreach ( [ 'last_scan_results', 'saved_report', 'scan_count', 'rating_asked', 'review_started_at' ] as $name ) {
				update_option( self::PREFIX . $name, 'x' );
			}
			set_transient( Scanner::TRANSIENT_PREFIX . 'abc', [ 'id' => 'abc' ], HOUR_IN_SECONDS );
			WP_Upgrader::create_lock( Scanner::TRANSIENT_PREFIX . 'abc', 60 );
			update_option( 'brightleafXdigital_php_checker_job_other', 'kept' );
			$this->assertCount( 8, $this->rows() );
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}

		define( 'WP_UNINSTALL_PLUGIN', 'scanner/class-brightleaf-digital-php-checker-plugin.php' );
		require dirname( __DIR__, 2 ) . '/uninstall.php';

		foreach ( $sites as $site ) {
			if ( is_multisite() ) {
				switch_to_blog( $site );
			}
			$this->assertSame( [], $this->rows() );
			$this->assertSame( 'kept', get_option( 'brightleafXdigital_php_checker_job_other' ) );
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Option rows holding scanner data on the current site.
	 */
	private function rows( string $name = '' ): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( self::PREFIX . $name ) . '%';
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s", $like ) );
	}

	/**
	 * Sends a request as the current user. A null nonce means a valid one.
	 */
	private function request( string $action, array $fields = [], ?string $nonce = null ): ?array {
		$this->_last_response = '';
		$_POST                = [
			self::PREFIX . 'target'  => '99.0',
			self::PREFIX . 'plugins' => [ 'sample' ],
			self::PREFIX . 'nonce'   => null === $nonce ? wp_create_nonce( 'brightleaf_digital_php_checker' ) : $nonce,
		] + $fields;
		$_POST                = wp_slash( $_POST );
		$_REQUEST             = $_POST;
		try {
			$this->_handleAjax( self::PREFIX . $action );
		} catch ( WPAjaxDieContinueException $sent ) {
			unset( $sent );
		}
		return json_decode( $this->_last_response, true );
	}
}
