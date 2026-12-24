<?php
/**
 * Plugin Name: BrightLeaf Digital PHP Compatibility Scanner
 * Author URI: https://brightleafdigital.io/
 * Description: Scan WordPress plugins and themes for PHP compatibility issues between current PHP and newer versions. Shows inline results and stores scan summaries.
 * Version: 1.3.1
 * Author: BrightLeaf Digital
 * License: GPL-2.0+
 * Requires PHP: 7.4
 */

use GravityOps\Core\SuiteCore\BootGuard;
use GravityOps\Core\SuiteCore\SuiteCore;
use PHP_CodeSniffer\Config;
use PHP_CodeSniffer\Runner;
use PHP_CodeSniffer\Util\Writers\StatusWriter;
use PHPCompatibility\Helpers\ScannedCode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	// Nothing below works without the autoloader, the GravityOps core included, so stop here and say why.
	error_log( 'BrightLeaf Digital PHP Compatibility Scanner did not start: vendor/autoload.php is missing. Reinstall the plugin.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A plugin that cannot load must not fail silently.
	add_action(
		is_network_admin() ? 'network_admin_notices' : 'admin_notices',
		static function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p><strong>BrightLeaf Digital PHP Compatibility Scanner</strong> could not start: its vendor/autoload.php file is missing. Reinstall the plugin.</p></div>';
			}
		}
	);
	return;
}
require_once __DIR__ . '/vendor/autoload.php';

if ( file_exists( __DIR__ . '/vendor/GOPCS/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/GOPCS/autoload.php';
}

// Register this plugin with SuiteCore early so the latest provider can be selected.
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( SuiteCore::class ) ) {
			return;
		}
		if ( file_exists( __DIR__ . '/vendor/GOPCS/gravityops/core/assets/' ) ) {
			$assets_base_url = plugins_url( 'vendor/GOPCS/gravityops/core/assets/', __FILE__ );
		} else {
			$assets_base_url = plugins_url( 'vendor/gravityops/core/assets/', __FILE__ );
		}

		SuiteCore::register(
			[
				'assets_base_url' => $assets_base_url,
			]
		);
	},
	1
);

/**
 * Main plugin class for PHP Compatibility Scanner.
 *
 * Provides an admin Tools page to scan installed plugins for new PHPCompatibility
 * issues between the current runtime PHP version and a chosen target PHP version.
 * Also stores a summary next to each plugin on the plugins list page.
 */
class BrightLeaf_Digital_Php_Checker_Plugin {
	const OPT_LAST_SCAN    = 'brightleaf_digital_php_checker_last_scan_results';
	const OPT_SCAN_COUNT   = 'brightleaf_digital_php_checker_scan_count';
	const OPT_SAVED_REPORT = 'brightleaf_digital_php_checker_saved_report';
	const PAGE_SLUG        = 'php-compat-delta';
	const JOB_QUERY_ARG    = 'brightleaf_digital_php_checker_job';
	const TRANSIENT_PREFIX = 'brightleaf_digital_php_checker_job_';
	// Review prompt: shown after this many completed scans or 14 days, whichever comes first.
	const REVIEW_PREFIX    = 'brightleaf_digital_php_checker_';
	const REVIEW_THRESHOLD = 2;
	const REVIEW_URL       = 'https://wordpress.org/support/plugin/brightleaf-digital-php-compatibility-scanner/reviews/#new-post';
	const JOB_TTL          = 21600; // 6 hours
	// Badges auto-expire after 30 days by default.
	const BADGE_TTL            = 2592000; // 30 days
	const PER_PLUGIN_MSG_LIMIT = 300; // cap stored messages per plugin for stability
	const MAX_ITEM_ATTEMPTS    = 3; // scan attempts per item before it is reported as failed
	const LOCK_TTL             = 300; // job lock expiry when PHP has no time limit

	/**
	 * Name of the job lock held by the current request, released on shutdown if a fatal error skips the normal release.
	 *
	 * @var string
	 */
	private static $held_lock = '';

	/**
	 * Job advanced by this page load when the scan runs without JavaScript.
	 *
	 * @var array
	 */
	private static $page_job = [];

	/**
	 * Error from a scan started on this page load without JavaScript.
	 *
	 * @var string
	 */
	private static $page_error = '';

	/**
	 * Notice for an action taken on this page load (e.g. clearing the saved report).
	 *
	 * @var string
	 */
	private static $page_notice = '';

	/**
     * Hook WordPress actions/filters for the plugin lifecycle.
     *
     * - Adds the Tools page.
     * - Boots any dependencies if needed.
     * - Outputs small CSS in admin.
     * - Adds plugin list badges.
     * - Registers AJAX handler for scans.
     */
	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'register_tools_page' ] );
		add_action( 'admin_init', [ __CLASS__, 'maybe_bootstrap' ] );
		add_action( 'admin_init', [ __CLASS__, 'maybe_prompt_review' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
		add_filter( 'plugin_row_meta', [ __CLASS__, 'plugin_row_meta_note' ], 10, 2 );
		// Async job endpoints; the scan advances one item per status poll.
		add_action( 'wp_ajax_brightleaf_digital_php_checker_scan_start', [ __CLASS__, 'ajax_scan_start' ] );
		add_action( 'wp_ajax_brightleaf_digital_php_checker_scan_status', [ __CLASS__, 'ajax_scan_status' ] );
		add_action( 'wp_ajax_brightleaf_digital_php_checker_scan_cancel', [ __CLASS__, 'ajax_scan_cancel' ] );
		add_action( 'wp_ajax_brightleaf_digital_php_checker_scan_toggle_pause', [ __CLASS__, 'ajax_scan_toggle_pause' ] );
	}

	/**
     * Bootstrap hook for future dependency checks.
     *
     * Currently a placeholder.
     */
 	public static function maybe_bootstrap(): void {
		// Clear stale badges when expired or when runtime meets/exceeds stored target.
		$opt = get_option( self::OPT_LAST_SCAN );
		if ( is_array( $opt ) ) {
			$runtime       = self::get_runtime_major_minor();
			$stored_target = isset( $opt['target'] ) ? (string) $opt['target'] : '';
			$created       = isset( $opt['created'] ) ? (int) $opt['created'] : 0;
			$expired       = $created > 0 && ( time() - $created ) > self::BADGE_TTL;
			$upgraded      = '' !== $stored_target && version_compare( $runtime, $stored_target, '>=' );

			if ( $expired || $upgraded ) {
				delete_option( self::OPT_LAST_SCAN );
			}
		}
	}

	/**
	 * Capability needed to use the scanner.
	 *
	 * A scan covers every installed plugin and theme, so on a network it is a network administrator's tool.
	 *
	 * @return string Capability name.
	 */
	private static function required_capability(): string {
		return is_multisite() ? 'manage_network_plugins' : 'manage_options';
	}

	/**
	 * Ask for a wp.org review once enough scans have completed or 14 days have passed.
	 *
	 * @return void
	 */
	public static function maybe_prompt_review(): void {
		if ( ! class_exists( SuiteCore::class ) ) {
			return;
		}

		$review_prompter = SuiteCore::instance()->review_prompter(
			self::REVIEW_PREFIX,
			'PHP Compatibility Scanner',
			self::REVIEW_URL,
			self::required_capability()
		);
		$review_prompter->init();
		$review_prompter->maybe_show_review_request( (int) get_option( self::OPT_SCAN_COUNT, 0 ), self::REVIEW_THRESHOLD );
	}

	/**
	 * Count a completed scan toward the review prompt.
	 *
	 * @return void
	 */
	private static function record_completed_scan(): void {
		update_option( self::OPT_SCAN_COUNT, (int) get_option( self::OPT_SCAN_COUNT, 0 ) + 1, false );
	}

	/**
     * Register the Tools page under Tools > PHP Compatibility Scanner.
     *
     * Checks user capability before registering the page.
     */
 	public static function register_tools_page(): void {
		if ( ! current_user_can( self::required_capability() ) ) {
			return;
		}
		$hook = add_management_page(
			'PHP Compatibility Scanner',
			'PHP Compatibility Scanner',
			self::required_capability(),
			self::PAGE_SLUG,
			[ __CLASS__, 'render_page' ]
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, [ __CLASS__, 'handle_page_load' ] );
		}
	}

	/**
	 * Handle the Tools page's form posts and no-JavaScript scan steps before any output.
	 *
	 * Without JavaScript the scan runs as the same job the AJAX path uses: the form post
	 * creates the job and redirects, and each page load then scans one item and refreshes
	 * itself until the job finishes, so no single request has to scan everything.
	 *
	 * @return void
	 */
	public static function handle_page_load(): void {
		if ( ! current_user_can( self::required_capability() ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- Each branch verifies its own nonce before acting.
		if ( isset( $_POST['brightleaf_digital_php_checker_nonce'] ) ) {
			check_admin_referer( 'brightleaf_digital_php_checker', 'brightleaf_digital_php_checker_nonce' );
			if ( isset( $_POST['brightleaf_digital_php_checker_clear_report'] ) ) {
				delete_option( self::OPT_SAVED_REPORT );
				self::$page_notice = 'Saved report cleared.';
				return;
			}
			if ( isset( $_POST['brightleaf_digital_php_checker_stop'] ) ) {
				$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['job_id'] ) ) : '';
				$job    = '' !== $job_id ? self::get_job( $job_id ) : [];
				if ( ! empty( $job ) ) {
					$job['cancel_requested'] = true;
					$job['status']           = 'cancelling';
					$job['updated']          = time();
					self::save_job( $job );
					wp_safe_redirect( self::job_step_url( $job_id ) );
					exit;
				}
				self::$page_error = 'Job not found or expired.';
				return;
			}
			$created = self::create_job( self::parse_request( $_POST ) );
			if ( isset( $created['error'] ) ) {
				self::$page_error = $created['error'];
				return;
			}
			wp_safe_redirect( self::job_step_url( (string) $created['job']['id'] ) );
			exit;
		}
		if ( isset( $_GET[ self::JOB_QUERY_ARG ] ) ) {
			$job_id = sanitize_text_field( wp_unslash( (string) $_GET[ self::JOB_QUERY_ARG ] ) );
			$nonce  = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'brightleaf_digital_php_checker_job_' . $job_id ) ) {
				self::$page_error = 'This scan link has expired. Run a new scan.';
				return;
			}
			$job = self::process_next_item( $job_id );
			if ( empty( $job ) ) {
				self::$page_error = 'Job not found or expired.';
				return;
			}
			self::$page_job = $job;
		}
		// phpcs:enable WordPress.Security.NonceVerification
	}

	/**
	 * URL of the Tools page.
	 *
	 * @return string Page URL.
	 */
	private static function page_url(): string {
		return admin_url( 'tools.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * URL of the next no-JavaScript scan step for a job, with a job-specific nonce.
	 *
	 * @param string $job_id Job ID.
	 * @return string Step URL.
	 */
	private static function job_step_url( string $job_id ): string {
		return add_query_arg(
			[
				self::JOB_QUERY_ARG => rawurlencode( $job_id ),
				'_wpnonce'          => wp_create_nonce( 'brightleaf_digital_php_checker_job_' . $job_id ),
			],
			self::page_url()
		);
	}

	/**
     * HTML-escape a string with ENT_QUOTES and UTF-8.
     *
     * @param string $s Raw string.
     * @return string Escaped string safe for HTML output.
     */
 	private static function h( string $s ): string {
		return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
	}

	/**
     * Get the current PHP runtime version as major.minor (e.g., 8.3).
     *
     * @return string Runtime PHP version string.
     */
 	private static function get_runtime_major_minor(): string {
		$ver = PHP_VERSION; // e.g., 8.3.6
		if ( preg_match( '/^(\d+)\.(\d+)/', $ver, $m ) ) {
			return $m[1] . '.' . $m[2];
		}
		return $ver;
	}

	/**
     * Get the list of selectable target PHP versions (major.minor).
     *
     * @return array<string> Target versions supported by the scanner.
     */
 	private static function get_available_targets(): array {
		return [ '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6' ];
	}

	/**
	 * Parse and sanitize request input (e.g., from $_POST).
	 *
	 * @param array $src Source array of request variables.
	 * @return array{
	 *   target:string,
	 *   include_warnings:bool,
	 *   scan_all:bool,
	 *   plugins:array,
	 *   extra_excludes:array,
	 *   extra_excludes_raw:string
	 * }
	 */
	private static function parse_request( array $src ): array {
		$selected_target    = isset( $src['brightleaf_digital_php_checker_target'] ) ? preg_replace( '/[^0-9\.]+/', '', (string) wp_unslash( $src['brightleaf_digital_php_checker_target'] ) ) : '';
		$include_warnings   = ! empty( $src['brightleaf_digital_php_checker_include_warnings'] );
		$scan_all_plugins   = ! empty( $src['brightleaf_digital_php_checker_scan_all'] );
		$sel_plugins        = ( isset( $src['brightleaf_digital_php_checker_plugins'] ) && is_array( $src['brightleaf_digital_php_checker_plugins'] ) ) ? array_map( 'sanitize_text_field', wp_unslash( $src['brightleaf_digital_php_checker_plugins'] ) ) : [];
		$themes_all         = ! empty( $src['brightleaf_digital_php_checker_themes_all'] );
		$sel_themes         = ( isset( $src['brightleaf_digital_php_checker_themes'] ) && is_array( $src['brightleaf_digital_php_checker_themes'] ) ) ? array_map( 'sanitize_text_field', wp_unslash( $src['brightleaf_digital_php_checker_themes'] ) ) : [];
		$scan_parent_child  = ! empty( $src['brightleaf_digital_php_checker_scan_parent_child'] );
		$extra_excludes_raw = isset( $src['brightleaf_digital_php_checker_extra_excludes'] ) ? (string) wp_unslash( $src['brightleaf_digital_php_checker_extra_excludes'] ) : '';
		$extra_excludes     = array_filter( array_map( 'trim', explode( ',', $extra_excludes_raw ) ) );

		return [
			'target'             => (string) $selected_target,
			'include_warnings'   => $include_warnings,
			'scan_all'           => $scan_all_plugins,
			'plugins'            => $sel_plugins,
			'themes_all'         => $themes_all,
			'themes'             => $sel_themes,
			'scan_parent_child'  => $scan_parent_child,
			'extra_excludes'     => $extra_excludes,
			'extra_excludes_raw' => $extra_excludes_raw,
		];
	}

	/**
     * List plugin slugs in WP_PLUGIN_DIR.
     *
     * Directory plugins are listed by directory name; single-file plugins (e.g. hello.php)
     * by file name.
     *
     * @return array<string> Plugin directory or file names.
     */
	private static function list_plugins(): array {
		$base = WP_PLUGIN_DIR;
		$dirs = scandir( $base );
		if ( false === $dirs || ! is_array( $dirs ) ) {
			return [];
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		// Only root-level files WordPress recognizes as plugins, so index.php and the like are skipped.
		$single_file = array_filter(
			array_keys( get_plugins() ),
			static function ( $file ) {
				return false === strpos( (string) $file, '/' );
			}
		);
		$plugins     = [];
		foreach ( $dirs as $d ) {
			if ( '.' === $d || '..' === $d ) {
				continue;
			}
			$path = $base . '/' . $d;
			if ( is_dir( $path ) || ( is_file( $path ) && in_array( $d, $single_file, true ) ) ) {
				$plugins[] = $d;
			}
		}
		sort( $plugins );
		return $plugins;
	}

	/**
	 * Run a PHPCompatibility scan via phpcs for arbitrary filesystem paths.
	 * Prefer CLI if available; fall back to embedded runner.
	 *
	 * @param string $php_minor        Target PHP version (major.minor).
	 * @param bool   $include_warnings Whether to include warnings.
	 * @param array  $paths            Absolute paths to scan.
	 * @param array  $extra_excludes   Extra sniff codes to exclude.
	 * @return array{0:int,1:string,2:string,3:string}
	 */
	private static function phpcs_scan_paths( string $php_minor, bool $include_warnings, array $paths, array $extra_excludes ): array {
		return self::run_phpcs_embedded( $php_minor, $include_warnings, $paths, $extra_excludes );
	}

	/**
	 * Load the bundled PHP_CodeSniffer only when a scan starts.
	 *
	 * PHPCS does not register its classes with Composer; it ships its own
	 * autoloader. Loading it lazily keeps it off every other request. When another
	 * plugin (for example Plugin Check) has already declared PHPCS, its copy, standards
	 * and static state are not ours, so the scan is refused instead of mixing them.
	 *
	 * PHPCS 4 writes status output to the STDERR constant, which only exists on the
	 * command line, and reads it as soon as its status writer class loads. Outside the
	 * CLI the constant is defined here as an in-memory stream so that class can load;
	 * each run then redirects the writer to its own buffer (see run_phpcs_embedded()).
	 *
	 * @return string Empty on success, otherwise a message explaining the failure.
	 */
	private static function load_phpcs(): string {
		static $loaded = false;
		if ( $loaded ) {
			return '';
		}
		if ( class_exists( Runner::class, false ) || class_exists( 'PHP_CodeSniffer\\Autoload', false ) ) {
			return 'Another plugin has already loaded PHP_CodeSniffer (for example Plugin Check). Deactivate it while scanning, then try again.';
		}
		$autoloader = __DIR__ . '/vendor/squizlabs/php_codesniffer/autoload.php';
		if ( ! file_exists( $autoloader ) ) {
			return 'The bundled PHP_CodeSniffer is missing. Reinstall the plugin.';
		}
		if ( ! defined( 'STDERR' ) ) {
			define( 'STDERR', fopen( 'php://memory', 'w+b' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream, not a file on disk.
		}
		require_once $autoloader;
		$loaded = true;
		return '';
	}

	/**
	 * Point the PHPCS status writer at another stream.
	 *
	 * @param resource $stream Stream to write PHPCS status output to.
	 * @return resource|null The previous stream, or null when the writer could not be redirected.
	 */
	private static function swap_phpcs_status_stream( $stream ) {
		if ( ! class_exists( StatusWriter::class ) || ! property_exists( StatusWriter::class, 'stream' ) ) {
			return null;
		}
		$reflection = new ReflectionProperty( StatusWriter::class, 'stream' );
		if ( PHP_VERSION_ID < 80100 ) {
			$reflection->setAccessible( true ); // Required before PHP 8.1, deprecated in 8.5.
		}
		$previous = $reflection->getValue();
		$reflection->setValue( null, $stream );
		return $previous;
	}

	/**
	 * Reset the static state PHPCS and PHPCompatibility keep between runs.
	 *
	 * Both assume one run per process. A scan runs PHPCS several times in one request
	 * (baseline and target), so without a reset the second run reuses the first run's
	 * testVersion. Config::$overriddenDefaults was static before PHPCS 4 (and then made
	 * the second run ignore its --report-file, --report and --extensions options); it is
	 * per-instance since PHPCS 4, so it is only reset while it is still static.
	 *
	 * @return void
	 */
	private static function reset_phpcs_state(): void {
		$statics = [
			[ Config::class, 'overriddenDefaults', [] ],
			[ ScannedCode::class, 'testVersion', null ],
			[ ScannedCode::class, 'testVersions', null ],
		];
		foreach ( $statics as [ $class, $property, $value ] ) {
			if ( ! property_exists( $class, $property ) ) {
				continue;
			}
			$reflection = new ReflectionProperty( $class, $property );
			if ( ! $reflection->isStatic() ) {
				continue;
			}
			if ( PHP_VERSION_ID < 80100 ) {
				$reflection->setAccessible( true ); // Required before PHP 8.1, deprecated in 8.5.
			}
			$reflection->setValue( null, $value );
		}
	}

	/**
	 * Embedded PHPCS runner without shell access.
	 *
	 * @param string $php_minor        Target PHP version (major.minor).
	 * @param bool   $include_warnings Include warnings.
	 * @param array  $paths            Paths to scan.
	 * @param array  $extra_excludes   Extra excludes.
	 * @return array{0:int,1:string,2:string,3:string}
	 */
	private static function run_phpcs_embedded( string $php_minor, bool $include_warnings, array $paths, array $extra_excludes ): array {
		$json        = '';
		$err         = '';
		$cmd         = 'embedded-phpcs';
		$report_file = '';
		$load_error  = self::load_phpcs();
		if ( '' !== $load_error ) {
			return [ 1, '', $load_error, $cmd ];
		}
		try {
			$report_file = wp_tempnam( 'phpcs-report' );
			if ( ! $report_file ) {
				return [ 1, '', 'Failed to create temp file for report.', $cmd ];
			}
			$args = [
				'-q',
				'--report=json',
				'--report-file=' . $report_file,
				'--standard=PHPCompatibilityWP',
				'--extensions=php',
				'--runtime-set',
				'testVersion',
				$php_minor . '-' . $php_minor,
			];
			if ( ! $include_warnings ) {
				$args[] = '--warning-severity=0';
			}
			if ( ! empty( $extra_excludes ) ) {
				$args[] = '--exclude=' . implode( ',', array_unique( array_filter( $extra_excludes ) ) );
			}
			foreach ( $paths as $p ) {
				$args[] = $p;
			}
			// Use PHPCS Runner with injected CLI args via $argv to avoid shell.
			$argv_backup     = $GLOBALS['argv'] ?? null;
			$_argv_backup    = $_SERVER['argv'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Put back unchanged after the run, never used.
			$argv            = array_merge( [ 'phpcs' ], $args );
			$GLOBALS['argv'] = $argv; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			$_SERVER['argv'] = $argv;
			self::reset_phpcs_state();
			$runner = new Runner();
			// PHPCS 4 sends status and error messages to its status writer; capture them per run.
			$status_buffer = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream, not a file on disk.
			$status_prev   = self::swap_phpcs_status_stream( $status_buffer );
			// Any other PHPCS output would corrupt the AJAX JSON response.
			ob_start();
			try {
				$runner->runPHPCS();
			} finally {
				ob_end_clean();
				if ( null !== $status_prev ) {
					self::swap_phpcs_status_stream( $status_prev );
				}
				rewind( $status_buffer );
				$status_text = trim( (string) stream_get_contents( $status_buffer ) );
				fclose( $status_buffer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream, not a file on disk.
				// Restore argv globals, also when PHPCS throws.
				if ( null !== $argv_backup ) {
					$GLOBALS['argv'] = $argv_backup; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
				} else {
					unset( $GLOBALS['argv'] );
				}
				if ( null !== $_argv_backup ) {
					$_SERVER['argv'] = $_argv_backup;
				} else {
					unset( $_SERVER['argv'] );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local temp file, not remote URL
			$json = is_readable( $report_file ) ? (string) file_get_contents( $report_file ) : '';
			$code = 0;
			if ( '' === trim( $json ) ) {
				if ( false !== strpos( $status_text, 'No files were checked' ) ) {
					// PHPCS 4 stops with an error when no PHP file is left to scan; PHPCS 3 reported nothing found.
					$json = (string) wp_json_encode(
						[
							'totals' => [
								'errors'   => 0,
								'warnings' => 0,
								'fixable'  => 0,
							],
							'files'  => [],
						]
					);
				} elseif ( '' !== $status_text ) {
					$err  = $status_text;
					$code = 1;
				}
			}
		} catch ( Throwable $e ) {
			$err  = $e->getMessage();
			$code = 1;
		}
		if ( $report_file && file_exists( $report_file ) ) {
			wp_delete_file( $report_file );
		}
		return [ $code, $json, $err, $cmd ];
	}

	/**
     * Flatten the PHPCS JSON report into a list of message arrays.
     *
     * @param array $report Decoded PHPCS JSON report.
     * @return array<int,array<string,mixed>> Messages with file path injected.
     */
 	private static function to_messages( array $report ): array {
		$files = isset( $report['files'] ) && is_array( $report['files'] ) ? $report['files'] : [];
		$out   = [];
		foreach ( $files as $path => $info ) {
			$messages = isset( $info['messages'] ) && is_array( $info['messages'] ) ? $info['messages'] : [];
			foreach ( $messages as $m ) {
				if ( ! isset( $m['type'] ) ) {
					continue; }
				if ( 'ERROR' !== $m['type'] && 'WARNING' !== $m['type'] ) {
					continue; }
				$out[] = $m + [ 'path' => $path ];
			}
		}
		return $out;
	}

	/**
     * Build a unique key for a message combining file path, source, and message.
     *
     * @param array $m Message array from PHPCS.
     * @return string Unique key string.
     */
 	private static function msg_key( array $m ): string {
		$path    = isset( $m['path'] ) ? (string) $m['path'] : '';
		$source  = isset( $m['source'] ) ? (string) $m['source'] : '';
		$message = isset( $m['message'] ) ? (string) $m['message'] : '';
		return $path . '|' . $source . '|' . $message;
	}

	/**
     * Compute messages which are new in the target report compared to the base.
     *
     * @param array $base   Decoded PHPCS report for baseline.
     * @param array $target Decoded PHPCS report for target.
     * @return array<int,array<string,mixed>> New messages in target only.
     */
 	private static function compute_delta( array $base, array $target ): array {
		$base_msgs   = self::to_messages( $base );
		$target_msgs = self::to_messages( $target );
		$base_keys   = [];
		foreach ( $base_msgs as $m ) {
			$base_keys[ self::msg_key( $m ) ] = true; }
		$delta = [];
		foreach ( $target_msgs as $m ) {
			$k = self::msg_key( $m );
			if ( ! isset( $base_keys[ $k ] ) ) {
				$delta[] = $m; }
		}
		return $delta;
	}

	/**
     * Extract the plugin slug from an absolute file path inside wp-content/plugins.
     *
     * @param string $path Absolute file path.
     * @return string Plugin slug or 'unknown'.
     */
 	private static function plugin_slug_from_path( string $path ): string {
		$base = str_replace( '\\', '/', trailingslashit( WP_PLUGIN_DIR ) );
		$norm = str_replace( '\\', '/', $path );
		if ( str_starts_with( $norm, $base ) ) {
			$rel   = substr( $norm, strlen( $base ) );
			$parts = explode( '/', $rel );
			return $parts[0] ?? 'unknown';
		}
		return 'unknown';
	}

	/**
     * Group messages by plugin slug.
     *
     * @param array<int,array<string,mixed>> $messages Messages list.
     * @return array<string,array<int,array<string,mixed>>> Grouped by slug.
     */
 	private static function group_by_plugin( array $messages ): array {
		$groups = [];
		foreach ( $messages as $m ) {
			$slug = self::plugin_slug_from_path( (string) $m['path'] );
			if ( ! isset( $groups[ $slug ] ) ) {
				$groups[ $slug ] = []; }
			$groups[ $slug ][] = $m;
		}
		ksort( $groups );
		return $groups;
	}

    /**
	 * Conditionally enqueue admin scripts and styles for this plugin.
	 *
	 * - Enqueue CSS on the Tools page and Plugins list (for badges).
	 * - Enqueue JS only on the Tools page.
	 */
	public static function enqueue_assets(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$hook   = $screen ? $screen->id : '';

		$assets_base_url  = plugin_dir_url( __FILE__ ) . 'assets/';
		$assets_base_path = plugin_dir_path( __FILE__ ) . 'assets/';

		$css_rel  = 'css/brightleaf-digital-php-checker-admin.css';
		$js_rel   = 'js/brightleaf-digital-php-checker-admin.js';
		$css_file = $assets_base_path . $css_rel;
		$js_file  = $assets_base_path . $js_rel;
		$css_ver  = file_exists( $css_file ) ? (string) filemtime( $css_file ) : '1';
		$js_ver   = file_exists( $js_file ) ? (string) filemtime( $js_file ) : '1';

		// Enqueue CSS on the Tools page and Plugins screens.
		if ( 'tools_page_php-compat-delta' === $hook || 'plugins' === $hook || 'plugins-network' === $hook ) {
			wp_enqueue_style( 'brightleaf-digital-php-checker-admin', $assets_base_url . $css_rel, [], $css_ver );
		}

		// Enqueue JS only on the Tools page.
		if ( 'tools_page_php-compat-delta' === $hook ) {
			wp_enqueue_script( 'brightleaf-digital-php-checker-admin', $assets_base_url . $js_rel, [ 'jquery' ], $js_ver, true );
			// Provide polling configuration.
			wp_localize_script(
                'brightleaf-digital-php-checker-admin',
                'brightleafDigitalPhpCheckerAjax',
                [
					'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
					'pollInterval' => 1000,
				]
                );
		}
	}

	/**
     * Add the latest scan result badge next to each plugin on the Plugins screen.
     *
     * @param array  $meta Existing row meta.
     * @param string $file Plugin file path.
     * @return array Modified row meta with badge (if available).
     */
	public static function plugin_row_meta_note( $meta, $file ) {
		if ( ! is_array( $meta ) || ! is_string( $file ) ) {
			return $meta;
		}
		$opt = get_option( self::OPT_LAST_SCAN );
		if ( ! is_array( $opt ) || empty( $opt['results'] ) ) {
			return $meta; }
		$basename = plugin_basename( $file );
		// Single-file plugins (e.g. hello.php) are keyed by file name, others by directory.
		$slug = ! str_contains( $basename, '/' ) ? $basename : dirname( $basename );
		if ( isset( $opt['results'][ $slug ] ) ) {
			$info    = $opt['results'][ $slug ];
			$runtime = isset( $opt['runtime'] ) ? (string) $opt['runtime'] : '';
			$target  = isset( $opt['target'] ) ? (string) $opt['target'] : '';
			$issues  = isset( $info['issues'] ) ? (int) $info['issues'] : 0;
			$cls     = 0 < $issues ? 'brightleaf-digital-php-checker-badge brightleaf-digital-php-checker-badge--bad' : 'brightleaf-digital-php-checker-badge brightleaf-digital-php-checker-badge--ok';
			$txt     = 0 < $issues
				? ( 'PHP ' . $runtime . '→' . $target . ': ' . $issues . ' new issues' )
				: ( 'PHP ' . $runtime . '→' . $target . ': OK' );
			$meta[]  = '<span class="' . self::h( $cls ) . '">' . self::h( $txt ) . '</span>';
		}
		return $meta;
	}

	/**
     * Render the Tools page with AJAX-enabled form for running scans.
     */
	public static function render_page(): void {
		if ( ! current_user_can( self::required_capability() ) ) {
			wp_die( 'Insufficient permissions.' ); }
		$runtime     = self::get_runtime_major_minor();
		$targets     = self::get_available_targets();
		$all_plugins = self::list_plugins();
		$all_themes  = function_exists( 'wp_get_themes' ) ? wp_get_themes() : [];

		// Verify nonce before processing any input.
      		$nonce_ok = isset( $_POST['brightleaf_digital_php_checker_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['brightleaf_digital_php_checker_nonce'] ) ), 'brightleaf_digital_php_checker' );

		// Defaults.
		$selected_target    = '';
		$include_warnings   = false;
		$scan_all           = false;
		$sel_plugins        = [];
		$themes_all         = false;
		$sel_themes         = [];
		$scan_parent_child  = true; // Option enabled by default.
		$extra_excludes_raw = '';

		// Refill the form only when a no-JavaScript scan could not start, so its choices can be corrected.
		if ( $nonce_ok && isset( $_POST['brightleaf_digital_php_checker_target'] ) ) {
			$parsed = self::parse_request( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce already verified above.
			[
				'target'             => $selected_target,
				'include_warnings'   => $include_warnings,
				'scan_all'           => $scan_all,
				'plugins'            => $sel_plugins,
				'themes_all'         => $themes_all,
				'themes'             => $sel_themes,
				'scan_parent_child'  => $scan_parent_child,
				'extra_excludes_raw' => $extra_excludes_raw,
			]       = $parsed;
		}

		// Filter target dropdown to strictly greater than runtime only.
		$targets_filtered = array_values(
			array_filter(
				$targets,
				static function ( $t ) use ( $runtime ) {
					return version_compare( (string) $t, $runtime, '>' );
				}
			)
		);

		echo '<div class="wrap brightleaf-digital-php-checker-wrap">';
		echo '<h1>PHP Compatibility Scanner</h1>';
		echo '<p class="brightleaf-digital-php-checker-meta">Baseline: <code>' . esc_html( $runtime ) . '</code> (current runtime). Choose one target to compare against.</p>';

		echo '<div class="notice notice-info" style="border-left-color: #00a0d2;">';
		echo '<p>💡 <strong>Need more tools?</strong> Check out our other awesome plugins on <a href="https://brightleafdigital.io/" target="_blank" rel="noopener noreferrer">our website</a>!</p>';
		echo '<p>🧩 Browse our free <a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">code snippet library</a>, and manage snippets with GitHub-based version control using <a href="https://brightleafdigital.io/gravityops-code-snippet-manager/" target="_blank" rel="noopener noreferrer">GravityOps Code Snippet Manager</a>.</p>';
		echo '</div>';

		if ( '' !== self::$page_error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( self::$page_error ) . '</p></div>';
		}
		if ( '' !== self::$page_notice ) {
			echo '<div class="notice notice-success"><p>' . esc_html( self::$page_notice ) . '</p></div>';
		}

		// Post to the bare page URL so a new scan started from a step page does not also advance the old job.
		echo '<form id="brightleaf-digital-php-checker-form" method="post" action="' . esc_url( self::page_url() ) . '">';
		wp_nonce_field( 'brightleaf_digital_php_checker', 'brightleaf_digital_php_checker_nonce' );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th><label for="brightleaf-digital-php-checker-target">Target PHP</label></th><td><select id="brightleaf-digital-php-checker-target" name="brightleaf_digital_php_checker_target">';
		foreach ( $targets_filtered as $t ) {
			echo '<option value="' . esc_attr( (string) $t ) . '"' . selected( (string) $t, $selected_target, false ) . '>' . esc_html( (string) $t ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th><label for="brightleaf-digital-php-checker-include-warnings">Include warnings</label></th><td><label><input type="checkbox" id="brightleaf-digital-php-checker-include-warnings" name="brightleaf_digital_php_checker_include_warnings" value="1"' . checked( $include_warnings, true, false ) . '> Include warnings</label></td></tr>';

		echo '<tr><th>Plugins</th><td>';
		echo '<label><input type="checkbox" name="brightleaf_digital_php_checker_scan_all" value="1"' . checked( $scan_all, true, false ) . '> Scan all plugins</label>';
		echo '<p><em>Or select specific plugins:</em></p>';
		echo '<div class="brightleaf-digital-php-checker-plugin-list">';
		foreach ( $all_plugins as $slug ) {
			$is_checked = in_array( $slug, $sel_plugins, true );
			echo '<label style="display:block"><input type="checkbox" name="brightleaf_digital_php_checker_plugins[]" value="' . esc_attr( $slug ) . '"' . checked( $is_checked, true, false ) . '> ' . esc_html( $slug ) . '</label>';
		}
		echo '</div>';
		echo '</td></tr>';

		// Themes section.
		echo '<tr><th>Themes</th><td>';
		echo '<label><input type="checkbox" name="brightleaf_digital_php_checker_themes_all" value="1"' . checked( $themes_all, true, false ) . '> Scan all themes</label>';
		echo '<p><em>Or select specific themes:</em></p>';
		echo '<div class="brightleaf-digital-php-checker-plugin-list">';
		if ( is_array( $all_themes ) && ! empty( $all_themes ) ) {
			$active_theme      = wp_get_theme();
			$active_stylesheet = $active_theme->get_stylesheet();
			foreach ( $all_themes as $stylesheet => $theme_obj ) {
				$name        = is_object( $theme_obj ) ? (string) $theme_obj->get( 'Name' ) : (string) $stylesheet;
				$parent      = is_object( $theme_obj ) ? (string) $theme_obj->get( 'Template' ) : '';
				$is_active   = ( $stylesheet === $active_stylesheet );
				$label_extra = '';
				if ( $is_active ) {
					$label_extra .= ' <em>(active theme)</em>';
				}
				if ( $parent ) {
					$label_extra .= ' <em>(child of ' . esc_html( $parent ) . ')</em>';
				}
				$is_checked = $themes_all || in_array( $stylesheet, $sel_themes, true );
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $label_extra is already escaped above
				echo '<label style="display:block"><input type="checkbox" name="brightleaf_digital_php_checker_themes[]" value="' . esc_attr( (string) $stylesheet ) . '"' . checked( $is_checked, true, false ) . '> ' . esc_html( $name . ' (' . $stylesheet . ')' ) . $label_extra . '</label>';
			}
		}
		echo '</div>';
		echo '<p><label><input type="checkbox" name="brightleaf_digital_php_checker_scan_parent_child" value="1"' . checked( $scan_parent_child, true, false ) . '> Also scan parent when a child theme is selected</label></p>';
		echo '</td></tr>';

		echo '<tr><th><label for="brightleaf-digital-php-checker-extra-excludes">Extra excludes</label></th><td><input type="text" id="brightleaf-digital-php-checker-extra-excludes" name="brightleaf_digital_php_checker_extra_excludes" value="' . esc_attr( $extra_excludes_raw ) . '" class="regular-text"> <span class="description">Comma-separated sniff codes to exclude if a scan fails.</span></td></tr>';
		echo '</tbody></table>';
		echo '<p><button type="submit" class="button button-primary">Run scan</button></p>';
		echo '</form>';

		// Results container: a running no-JavaScript scan, otherwise the saved report. A new AJAX scan replaces it.
		echo '<div id="brightleaf-digital-php-checker-results">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML already escaped within the builders.
		echo ! empty( self::$page_job ) ? self::page_job_html( self::$page_job ) : self::saved_report_html();
		echo '</div>';

		echo '</div>';
	}
	/**
	 * Generate a UUID-like job ID.
	 *
	 * @return string Job ID.
	 */
	private static function new_job_id(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}
		return substr( md5( wp_rand() . '|' . microtime( true ) ), 0, 12 );
	}

	/**
	 * Load a job array from transient storage.
	 *
	 * @param string $job_id Job ID.
	 * @return array Job data or empty array if not found.
	 */
	private static function get_job( string $job_id ): array {
		$tid = self::TRANSIENT_PREFIX . preg_replace( '/[^a-zA-Z0-9_\-]/', '', $job_id );
		if ( ! wp_using_ext_object_cache() ) {
			// Read the stored row, not this request's cached copy, so a Pause or Stop saved by another request is seen.
			wp_cache_delete( '_transient_' . $tid, 'options' );
			wp_cache_delete( '_transient_timeout_' . $tid, 'options' );
		}
		$data = get_transient( $tid );
		return is_array( $data ) ? $data : [];
	}

	/**
	 * Persist a job array to transient storage.
	 *
	 * @param array $job Job data.
	 * @return void
	 */
	private static function save_job( array $job ): void {
		$job_id = isset( $job['id'] ) ? (string) $job['id'] : '';
		if ( '' === $job_id ) {
			return;
		}
		$tid = self::TRANSIENT_PREFIX . preg_replace( '/[^a-zA-Z0-9_\-]/', '', $job_id );
		set_transient( $tid, $job, self::JOB_TTL );
	}

	/**
	 * AJAX: Start a scan job asynchronously.
	 *
	 * Creates a job and returns the job_id immediately. No cron is used: each status
	 * poll scans the next item.
	 *
	 * @return void
	 */
	public static function ajax_scan_start(): void {
		if ( ! current_user_can( self::required_capability() ) ) {
			wp_send_json_error( [ 'message' => 'Insufficient permissions.' ] );
		}
		check_ajax_referer( 'brightleaf_digital_php_checker', 'brightleaf_digital_php_checker_nonce' );

		$created = self::create_job( self::parse_request( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified via check_ajax_referer.
		if ( isset( $created['error'] ) ) {
			wp_send_json_error( [ 'message' => self::h( $created['error'] ) ] );
		}

		// No cron scheduling. Progress will be driven by AJAX polling ticks.
		wp_send_json_success( [ 'job_id' => (string) $created['job']['id'] ] );
	}

	/**
	 * Validate a parsed scan request and store a new scan job for it.
	 *
	 * Shared by the AJAX scan and the no-JavaScript form post, so both scan the same selection.
	 *
	 * @param array $parsed Output of parse_request().
	 * @return array{job?:array,error?:string} The stored job, or an error message (plain text).
	 */
	private static function create_job( array $parsed ): array {
		$runtime     = self::get_runtime_major_minor();
		$all_plugins = self::list_plugins();
		$all_themes  = function_exists( 'wp_get_themes' ) ? wp_get_themes() : [];

		[
			'target'             => $selected_target,
			'include_warnings'   => $include_warnings,
			'scan_all'           => $scan_all,
			'plugins'            => $sel_plugins,
			'themes_all'         => $themes_all,
			'themes'             => $sel_themes,
			'scan_parent_child'  => $scan_parent_child,
			'extra_excludes'     => $extra_excludes,
		] = $parsed;

		if ( version_compare( $selected_target, $runtime, '<=' ) ) {
			return [ 'error' => 'Target PHP must be greater than runtime PHP ' . $runtime . '.' ];
		}

		$plugins = $scan_all ? $all_plugins : $sel_plugins;
		// Validate requested plugins exist.
		$plugins = array_values( array_intersect( array_map( 'strval', $plugins ), $all_plugins ) );

		// Build theme selection (show all by default if themes_all is true).
		if ( $themes_all ) {
			$themes_selected = array_map( 'strval', array_keys( $all_themes ) );
		} else {
			$themes_selected = array_values( array_intersect( array_map( 'strval', $sel_themes ), array_map( 'strval', array_keys( $all_themes ) ) ) );
		}

		$targets = self::build_targets( $plugins, $themes_selected, $scan_parent_child, $all_themes );
		if ( empty( $targets ) ) {
			return [ 'error' => 'No plugins or themes selected.' ];
		}

		$job_id = self::new_job_id();
		$job    = [
			'id'               => $job_id,
			'created'          => time(),
			'updated'          => time(),
			'status'           => 'queued',
			'message'          => 'Queued',
			'progress'         => 0,
			'runtime'          => $runtime,
			'target'           => $selected_target,
			'include_warnings' => $include_warnings,
			'engine'           => 'embedded',
			'targets'          => $targets,
			'extra_excludes'   => $extra_excludes,
			'current_index'    => 0,
			'per_target'       => [],
			'cancel_requested' => false,
			'paused'           => false,
			'final_html'       => '',
		];
		self::save_job( $job );

		return [ 'job' => $job ];
	}

	/**
	 * AJAX: Get job status for polling.
	 *
	 * @return void
	 */
	public static function ajax_scan_status(): void {
		if ( ! current_user_can( self::required_capability() ) ) {
			wp_send_json_error( [ 'message' => 'Insufficient permissions.' ] );
		}
		check_ajax_referer( 'brightleaf_digital_php_checker', 'brightleaf_digital_php_checker_nonce' );

		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['job_id'] ) ) : '';// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified via check_ajax_referer.
		if ( '' === $job_id ) {
			wp_send_json_error( [ 'message' => 'Missing job_id.' ] );
		}
		$job = self::get_job( $job_id );
		if ( empty( $job ) ) {
			wp_send_json_error( [ 'message' => 'Job not found or expired.' ] );
		}

		// Drive work via AJAX tick when requested.
		$tick = isset( $_POST['tick'] ) ? (int) $_POST['tick'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce already verified.
		if ( 1 === $tick ) {
			$job = self::process_next_item( $job_id );
		}

		$data = [
			'status'   => isset( $job['status'] ) ? (string) $job['status'] : 'unknown',
			'progress' => isset( $job['progress'] ) ? (int) $job['progress'] : 0,
			'message'  => isset( $job['message'] ) ? (string) $job['message'] : '',
		];
		if ( 'done' === $data['status'] || 'cancelled' === $data['status'] ) {
			$data['html'] = isset( $job['final_html'] ) ? (string) $job['final_html'] : '';
		}
		if ( 'error' === $data['status'] && empty( $data['message'] ) ) {
			$data['message'] = 'Scan failed.';
		}
		wp_send_json_success( $data );
	}

	/**
     * Build scan targets from selected plugins and themes.
     *
     * @param array<int,string> $plugins           Plugin slugs.
     * @param array<int,string> $themes_stylesheet Theme stylesheet slugs.
     * @param bool              $include_parent    Include parent theme when child selected.
     * @param array             $all_themes        Array from wp_get_themes().
     * @return array<int,array{type:string,slug:string,path:string,label:string,key:string}>
     */
	private static function build_targets( array $plugins, array $themes_stylesheet, bool $include_parent, array $all_themes ): array {
		$targets = [];
		$added   = [];
		foreach ( $plugins as $slug ) {
			$path  = trailingslashit( WP_PLUGIN_DIR ) . $slug;
			$key   = 'plugin:' . $slug;
			$label = 'Plugin: ' . $slug;
			if ( isset( $added[ $key ] ) ) {
				continue; }
			$targets[]     = [
				'type'  => 'plugin',
				'slug'  => $slug,
				'path'  => $path,
				'label' => $label,
				'key'   => $key,
			];
			$added[ $key ] = true;
		}
		foreach ( $themes_stylesheet as $style ) {
			if ( ! isset( $all_themes[ $style ] ) ) {
				continue; }
			$path  = trailingslashit( get_theme_root( $style ) ) . $style;
			$key   = 'theme:' . $style;
			$name  = is_object( $all_themes[ $style ] ) ? (string) $all_themes[ $style ]->get( 'Name' ) : $style;
			$label = 'Theme: ' . $name . ' (' . $style . ')';
			if ( ! isset( $added[ $key ] ) ) {
				$targets[]     = [
					'type'  => 'theme',
					'slug'  => $style,
					'path'  => $path,
					'label' => $label,
					'key'   => $key,
				];
				$added[ $key ] = true;
			}
			if ( $include_parent ) {
				$parent = is_object( $all_themes[ $style ] ) ? (string) $all_themes[ $style ]->get( 'Template' ) : '';
				if ( $parent && isset( $all_themes[ $parent ] ) ) {
					$pkey = 'theme:' . $parent;
					if ( ! isset( $added[ $pkey ] ) ) {
						$ppath          = trailingslashit( get_theme_root( $parent ) ) . $parent;
						$pname          = is_object( $all_themes[ $parent ] ) ? (string) $all_themes[ $parent ]->get( 'Name' ) : $parent;
						$plabel         = 'Theme: ' . $pname . ' (' . $parent . ')';
						$targets[]      = [
							'type'  => 'theme',
							'slug'  => $parent,
							'path'  => $ppath,
							'label' => $plabel,
							'key'   => $pkey,
						];
						$added[ $pkey ] = true;
					}
				}
			}
		}
		return $targets;
	}

	/**
	 * Process one target step for the given job, unless another request is already doing so.
	 *
	 * A slow item can outlast the poll interval, so a second status request must not scan
	 * the same or the next item concurrently and race on the stored progress. While the
	 * lock is held, the job is returned unchanged so the caller can report progress.
	 *
	 * @param string $job_id Job ID.
	 * @return array Updated job data.
	 */
	private static function process_next_item( string $job_id ): array {
		$job = self::get_job( $job_id );
		if ( empty( $job ) ) {
			return [];
		}
		$lock = self::TRANSIENT_PREFIX . preg_replace( '/[^a-zA-Z0-9_\-]/', '', $job_id );
		if ( ! self::acquire_job_lock( $lock ) ) {
			return $job;
		}
		try {
			return self::process_next_item_locked( $job_id );
		} finally {
			self::release_job_lock();
		}
	}

	/**
	 * Take the per-job lock for the duration of one scan step.
	 *
	 * Uses the core upgrader lock, an atomic INSERT IGNORE on the options table, so two
	 * simultaneous requests cannot both acquire it. The lock expires after the PHP time
	 * limit plus a margin, and is also released when a fatal error (for example the time
	 * limit) ends the request, so the next poll can retry the item without waiting for expiry.
	 * WordPress' fatal error handler exits from its own shutdown function, which skips later
	 * shutdown functions, so its message filter releases the lock too.
	 *
	 * @param string $lock Lock name.
	 * @return bool True when the lock was acquired.
	 */
	private static function acquire_job_lock( string $lock ): bool {
		if ( ! class_exists( WP_Upgrader::class, false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		$time_limit = (int) ini_get( 'max_execution_time' );
		$ttl        = 0 < $time_limit ? $time_limit + 60 : self::LOCK_TTL;
		if ( ! WP_Upgrader::create_lock( $lock, $ttl ) ) {
			return false;
		}
		self::$held_lock = $lock;
		register_shutdown_function( [ __CLASS__, 'release_job_lock' ] );
		add_filter( 'wp_php_error_message', [ __CLASS__, 'release_job_lock_on_fatal' ] );
		return true;
	}

	/**
	 * Release the job lock when WordPress handles a fatal error during a scan step.
	 *
	 * @param string $message Error message HTML.
	 * @return string Unchanged message.
	 */
	public static function release_job_lock_on_fatal( $message ) {
		self::release_job_lock();
		return $message;
	}

	/**
	 * Release the per-job lock held by this request, if any.
	 *
	 * Public only so it can be registered as a shutdown function.
	 *
	 * @return void
	 */
	public static function release_job_lock(): void {
		if ( '' === self::$held_lock ) {
			return;
		}
		WP_Upgrader::release_lock( self::$held_lock );
		self::$held_lock = '';
	}

	/**
	 * Process one target step for the given job. Cooperative cancel/pause.
	 *
	 * Must be called with the job lock held.
	 *
	 * @param string $job_id Job ID.
	 * @return array Updated job data.
	 */
	private static function process_next_item_locked( string $job_id ): array {
		$job = self::get_job( $job_id );
		if ( empty( $job ) ) {
			return [];
		}
		// A finished job stays finished: reloading a no-JavaScript step page must not count or save it again.
		if ( in_array( $job['status'] ?? '', [ 'done', 'cancelled' ], true ) ) {
			return $job;
		}
		if ( ! empty( $job['cancel_requested'] ) ) {
			$job['status']  = 'cancelled';
			$job['message'] = 'Cancelled.';
			$job['updated'] = time();
			// Build partial HTML from what we have.
			$targets           = isset( $job['targets'] ) && is_array( $job['targets'] ) ? $job['targets'] : [];
			$per_target        = isset( $job['per_target'] ) && is_array( $job['per_target'] ) ? $job['per_target'] : [];
			$job['final_html'] = self::build_final_html_from_targets( (string) $job['runtime'], (string) $job['target'], $targets, $per_target );
			self::save_job( $job );
			return $job;
		}
		if ( ! empty( $job['paused'] ) ) {
			$job['status']  = 'paused';
			$job['message'] = 'Paused.';
			$job['updated'] = time();
			self::save_job( $job );
			return $job;
		}
		$targets = isset( $job['targets'] ) && is_array( $job['targets'] ) ? $job['targets'] : [];
		$total   = count( $targets );
		$idx     = isset( $job['current_index'] ) ? (int) $job['current_index'] : 0;
		if ( 0 === $total ) {
			$job['status']  = 'error';
			$job['message'] = 'No scan targets.';
			$job['updated'] = time();
			self::save_job( $job );
			return $job;
		}
		$job['status']  = 'running';
		$job['updated'] = time();
		self::save_job( $job );
		if ( $idx < $total ) {
			$target   = $targets[ $idx ];
			$messages = [];
			$error    = '';
			$attempts = isset( $job['item_attempts'] ) ? (int) $job['item_attempts'] : 0;
			if ( $attempts >= self::MAX_ITEM_ATTEMPTS ) {
				// Earlier attempts never returned (time limit, memory, killed request), so retrying would stall the scan forever.
				$error = 'Could not be scanned: ' . $attempts . ' attempts did not finish. It may have timed out or run out of memory.';
			} else {
				// Count the attempt before scanning: a request killed mid-scan never reaches the save below.
				$job['item_attempts'] = $attempts + 1;
				$job['message']       = 'Scanning ' . $target['label'] . ' (' . ( $idx + 1 ) . ' / ' . $total . ')' . ( 0 < $attempts ? ', attempt ' . ( $attempts + 1 ) . ' of ' . self::MAX_ITEM_ATTEMPTS : '' ) . '…';
				self::save_job( $job );
				$runtime                      = isset( $job['runtime'] ) ? (string) $job['runtime'] : self::get_runtime_major_minor();
				$tver                         = isset( $job['target'] ) ? (string) $job['target'] : '';
				$warn                         = ! empty( $job['include_warnings'] );
				$excl                         = isset( $job['extra_excludes'] ) && is_array( $job['extra_excludes'] ) ? $job['extra_excludes'] : [];
				$paths                        = [ (string) $target['path'] ];
				list( $code1, $json1, $err1 ) = self::phpcs_scan_paths( $runtime, $warn, $paths, $excl );
				list( $code2, $json2, $err2 ) = self::phpcs_scan_paths( $tver, $warn, $paths, $excl );
				$report1                      = is_string( $json1 ) && '' !== $json1 ? json_decode( $json1, true ) : null;
				$report2                      = is_string( $json2 ) && '' !== $json2 ? json_decode( $json2, true ) : null;
				if ( 0 === $code1 && 0 === $code2 && is_array( $report1 ) && is_array( $report2 ) ) {
					$delta = self::compute_delta( $report1, $report2 );
					if ( count( $delta ) > self::PER_PLUGIN_MSG_LIMIT ) {
						$delta = array_slice( $delta, 0, self::PER_PLUGIN_MSG_LIMIT );
					}
					$messages = $delta;
				} elseif ( 0 !== $code1 || ! is_array( $report1 ) ) {
					// A failed run must never be reported as "no issues".
					$error = 'Baseline scan (PHP ' . $runtime . ') failed: ' . ( '' !== $err1 ? $err1 : 'no report produced.' );
				} else {
					$error = 'Target scan (PHP ' . $tver . ') failed: ' . ( '' !== $err2 ? $err2 : 'no report produced.' );
				}
				// Pick up a Pause or Stop requested while the item was being scanned instead of overwriting it.
				$fresh = self::get_job( $job_id );
				if ( ! empty( $fresh ) ) {
					$job = $fresh;
				}
			}
			$key                       = (string) $target['key'];
			$job['per_target'][ $key ] = [
				'issues'   => count( $messages ),
				'messages' => $messages,
				'error'    => $error,
				'type'     => (string) $target['type'],
				'slug'     => (string) $target['slug'],
				'label'    => (string) $target['label'],
			];
			++$idx;
			$job['current_index'] = $idx;
			$job['item_attempts'] = 0;
			$job['progress']      = (int) floor( ( $idx / $total ) * 100 );
			$job['message']       = 'Processed ' . $idx . ' / ' . $total . ' items…';
			$job['updated']       = time();
			self::save_job( $job );
		}
		if ( $idx >= $total ) {
			// All done. Build HTML and store plugin badges.
			$per_target        = isset( $job['per_target'] ) && is_array( $job['per_target'] ) ? $job['per_target'] : [];
			$job['final_html'] = self::build_final_html_from_targets( (string) $job['runtime'], (string) $job['target'], $targets, $per_target );
			$job['status']     = 'done';
			$job['message']    = 'Completed.';
			$job['progress']   = 100;
			$job['updated']    = time();
			self::record_completed_scan();
			// Persist plugin badges.
			$results = [];
			foreach ( $targets as $t ) {
				if ( 'plugin' === $t['type'] ) {
					$entry = $per_target[ $t['key'] ] ?? [];
					// No badge for a failed scan; an "OK" badge would claim compatibility.
					if ( ! empty( $entry['error'] ) ) {
						continue;
					}
					$results[ $t['slug'] ] = [ 'issues' => (int) ( $entry['issues'] ?? 0 ) ];
				}
			}
			update_option(
				self::OPT_LAST_SCAN,
				[
					'runtime' => (string) $job['runtime'],
					'target'  => (string) $job['target'],
					'results' => $results,
					'created' => time(),
				],
				false
				);
			// Keep the full report so it can be shown again after the job expires.
			update_option(
				self::OPT_SAVED_REPORT,
				[
					'runtime'          => (string) $job['runtime'],
					'php_version'      => PHP_VERSION,
					'target'           => (string) $job['target'],
					'include_warnings' => ! empty( $job['include_warnings'] ),
					'targets'          => $targets,
					'per_target'       => $per_target,
					'created'          => time(),
				],
				false
			);
			self::save_job( $job );
		}
		return $job;
	}

	/**
	 * Build final results HTML from per-target data.
	 *
	 * @param string $runtime          Runtime PHP.
	 * @param string $selected_target  Target PHP.
	 * @param array  $targets          Targets list.
	 * @param array  $per_target       Per-target results.
	 * @return string HTML.
	 */
	private static function build_final_html_from_targets( string $runtime, string $selected_target, array $targets, array $per_target ): string {
		$html           = '<hr />';
		$html          .= '<h2>Results: Baseline ' . self::h( $runtime ) . ' → Target ' . self::h( $selected_target ) . '</h2>';
		$groups_plugins = [];
		$groups_themes  = [];
		$failed         = [];
		$not_scanned    = [];
		$compatible     = [];
		foreach ( $targets as $t ) {
			$key = (string) $t['key'];
			// A stopped scan never reached this item, so it has no result at all.
			if ( ! isset( $per_target[ $key ] ) ) {
				$not_scanned[] = (string) $t['label'];
				continue;
			}
			$entry = $per_target[ $key ];
			$cnt   = (int) ( $entry['issues'] ?? 0 );
			if ( ! empty( $entry['error'] ) ) {
				$failed[ (string) $t['label'] ] = (string) $entry['error'];
				continue;
			}
			if ( $cnt > 0 && isset( $entry['messages'] ) && is_array( $entry['messages'] ) ) {
				if ( 'plugin' === $t['type'] ) {
					$groups_plugins[ $t['slug'] ] = $entry['messages'];
				} else {
					$groups_themes[ $t['slug'] ] = $entry['messages'];
				}
			} elseif ( 0 === $cnt ) {
				$compatible[] = (string) $t['label'];
			}
		}
		if ( ! empty( $failed ) ) {
			$html .= '<div class="notice notice-error"><p>These items could not be scanned, so their compatibility is unknown:</p><ul>';
			foreach ( $failed as $label => $reason ) {
				$html .= '<li><strong>' . self::h( (string) $label ) . '</strong>: ' . self::h( $reason ) . '</li>';
			}
			$html .= '</ul></div>';
		}
		if ( ! empty( $not_scanned ) ) {
			$count = count( $not_scanned );
			$html .= '<div class="notice notice-warning"><p>Scan stopped — ' . (int) $count . ' ' . ( 1 === $count ? 'item was' : 'items were' ) . ' not scanned, so their compatibility is unknown:</p><ul>';
			foreach ( $not_scanned as $label ) {
				$html .= '<li><strong>' . self::h( $label ) . '</strong></li>';
			}
			$html .= '</ul></div>';
		}
		if ( empty( $groups_plugins ) && empty( $groups_themes ) ) {
			if ( ! empty( $failed ) || ! empty( $not_scanned ) ) {
				return $html;
			}
			$html .= '<div class="notice notice-success"><p>All selected items show no new issues for PHP ' . self::h( $selected_target ) . ' compared to ' . self::h( $runtime ) . '. Compatible.</p></div>';
			return $html . self::compatible_list_html( $selected_target, $compatible );
		}
		if ( ! empty( $groups_plugins ) ) {
			$html .= '<h2>Plugins</h2>';
			foreach ( $groups_plugins as $slug => $msgs ) {
				$count = is_array( $msgs ) ? count( $msgs ) : 0;
				$html .= '<h3 id="plugin-' . self::h( (string) $slug ) . '">' . self::h( (string) $slug ) . '</h3>';
				$html .= '<p class="brightleaf-digital-php-checker-summary--bad">Not compatible with PHP ' . self::h( $selected_target ) . ' (new issues: ' . (int) $count . '). Consider contacting the developer or finding a replacement.</p>';
				$html .= '<table class="widefat fixed striped"><thead><tr><th>File</th><th>Line</th><th>Col</th><th>Type</th><th>Message</th><th>Source</th></tr></thead><tbody>';
				foreach ( $msgs as $m ) {
					$file  = isset( $m['path'] ) ? (string) $m['path'] : '';
					$line  = isset( $m['line'] ) ? (int) $m['line'] : 0;
					$col   = isset( $m['column'] ) ? (int) $m['column'] : 0;
					$type  = isset( $m['type'] ) ? (string) $m['type'] : '';
					$msg   = isset( $m['message'] ) ? (string) $m['message'] : '';
					$src   = isset( $m['source'] ) ? (string) $m['source'] : '';
					$html .= '<tr class="' . self::h( $type ) . '"><td>' . self::h( preg_replace( '#^.*/wp-content/plugins/#', '', $file ) ) . '</td><td>' . $line . '</td><td>' . $col . '</td><td><strong>' . self::h( $type ) . '</strong></td><td>' . self::h( $msg ) . '</td><td><code>' . self::h( $src ) . '</code></td></tr>';
				}
				$html .= '</tbody></table>';
			}
		}
		if ( ! empty( $groups_themes ) ) {
			$html .= '<h2>Themes</h2>';
			foreach ( $groups_themes as $slug => $msgs ) {
				$count = is_array( $msgs ) ? count( $msgs ) : 0;
				$html .= '<h3 id="theme-' . self::h( (string) $slug ) . '">' . self::h( (string) $slug ) . '</h3>';
				$html .= '<p class="brightleaf-digital-php-checker-summary--bad">Not compatible with PHP ' . self::h( $selected_target ) . ' (new issues: ' . (int) $count . '). Consider contacting the developer or finding a replacement.</p>';
				$html .= '<table class="widefat fixed striped"><thead><tr><th>File</th><th>Line</th><th>Col</th><th>Type</th><th>Message</th><th>Source</th></tr></thead><tbody>';
				foreach ( $msgs as $m ) {
					$file  = isset( $m['path'] ) ? (string) $m['path'] : '';
					$line  = isset( $m['line'] ) ? (int) $m['line'] : 0;
					$col   = isset( $m['column'] ) ? (int) $m['column'] : 0;
					$type  = isset( $m['type'] ) ? (string) $m['type'] : '';
					$msg   = isset( $m['message'] ) ? (string) $m['message'] : '';
					$src   = isset( $m['source'] ) ? (string) $m['source'] : '';
					$html .= '<tr class="' . self::h( $type ) . '"><td>' . self::h( preg_replace( '#^.*/wp-content/themes/#', '', $file ) ) . '</td><td>' . $line . '</td><td>' . $col . '</td><td><strong>' . self::h( $type ) . '</strong></td><td>' . self::h( $msg ) . '</td><td><code>' . self::h( $src ) . '</code></td></tr>';
				}
				$html .= '</tbody></table>';
			}
		}
		return $html . self::compatible_list_html( $selected_target, $compatible );
	}

	/**
	 * Build the list of scanned items that showed no new issues.
	 *
	 * @param string            $selected_target Target PHP.
	 * @param array<int,string> $labels          Item labels (e.g. "Plugin: akismet").
	 * @return string HTML, empty when there are none.
	 */
	private static function compatible_list_html( string $selected_target, array $labels ): string {
		if ( empty( $labels ) ) {
			return '';
		}
		$html = '<h2>Compatible</h2><ul class="ul-disc">';
		foreach ( $labels as $label ) {
			$html .= '<li><strong>' . self::h( $label ) . '</strong>: <span class="brightleaf-digital-php-checker-summary--ok">Compatible with PHP ' . self::h( $selected_target ) . ' (no new issues)</span></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Build the saved report of the last completed scan, with its details and a Clear button.
	 *
	 * @return string HTML, empty when no report is saved.
	 */
	private static function saved_report_html(): string {
		$report = get_option( self::OPT_SAVED_REPORT );
		if ( ! is_array( $report ) || empty( $report['targets'] ) || ! is_array( $report['targets'] ) ) {
			return '';
		}
		$runtime    = (string) ( $report['runtime'] ?? '' );
		$target     = (string) ( $report['target'] ?? '' );
		$per_target = isset( $report['per_target'] ) && is_array( $report['per_target'] ) ? $report['per_target'] : [];
		$created    = (int) ( $report['created'] ?? 0 );
		$date       = $created > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $created ) : '';

		$html  = '<div class="brightleaf-digital-php-checker-saved-report">';
		$html .= '<h2>Saved report</h2>';
		$html .= '<p class="brightleaf-digital-php-checker-meta">Last completed scan' . ( $date ? ', ' . self::h( (string) $date ) : '' ) . '. Target PHP <code>' . self::h( $target ) . '</code>, scanned on PHP <code>' . self::h( (string) ( $report['php_version'] ?? $runtime ) ) . '</code>, warnings ' . ( empty( $report['include_warnings'] ) ? 'not included' : 'included' ) . '. Plugins and themes may have changed since then; run a new scan for current results.</p>';
		if ( '' !== $target && version_compare( self::get_runtime_major_minor(), $target, '>=' ) ) {
			$html .= '<div class="notice notice-warning inline"><p>This site now runs PHP ' . self::h( self::get_runtime_major_minor() ) . ', so this comparison no longer applies.</p></div>';
		}
		$html .= '<form method="post" action="' . esc_url( self::page_url() ) . '">';
		$html .= wp_nonce_field( 'brightleaf_digital_php_checker', 'brightleaf_digital_php_checker_nonce', true, false );
		$html .= '<button type="submit" class="button" name="brightleaf_digital_php_checker_clear_report" value="1">Clear saved report</button>';
		$html .= '</form>';
		$html .= self::build_final_html_from_targets( $runtime, $target, $report['targets'], $per_target );
		return $html . '</div>';
	}

	/**
	 * Build the status of a scan running without JavaScript, refreshing the page until it finishes.
	 *
	 * @param array $job Job data.
	 * @return string HTML.
	 */
	private static function page_job_html( array $job ): string {
		$status = (string) ( $job['status'] ?? 'unknown' );
		if ( 'done' === $status || 'cancelled' === $status ) {
			return (string) ( $job['final_html'] ?? '' );
		}
		if ( 'error' === $status ) {
			return '<div class="notice notice-error"><p>' . self::h( '' !== (string) ( $job['message'] ?? '' ) ? (string) $job['message'] : 'Scan failed.' ) . '</p></div>';
		}
		$job_id   = (string) ( $job['id'] ?? '' );
		$next_url = self::job_step_url( $job_id );
		$html     = '<meta http-equiv="refresh" content="1;url=' . esc_url( $next_url ) . '">';
		$html    .= '<div class="notice notice-info"><p>Scan status: ' . self::h( $status ) . ' (' . (int) ( $job['progress'] ?? 0 ) . '%). ' . self::h( (string) ( $job['message'] ?? '' ) ) . '</p>';
		$html    .= '<p>This page reloads after each item. If it stops, <a href="' . esc_url( $next_url ) . '">continue the scan</a>.</p></div>';
		if ( 'cancelling' !== $status ) {
			$html .= '<form method="post" action="' . esc_url( self::page_url() ) . '">';
			$html .= wp_nonce_field( 'brightleaf_digital_php_checker', 'brightleaf_digital_php_checker_nonce', true, false );
			$html .= '<input type="hidden" name="job_id" value="' . esc_attr( $job_id ) . '">';
			$html .= '<button type="submit" class="button" name="brightleaf_digital_php_checker_stop" value="1">Stop</button>';
			$html .= '</form>';
		}
		return $html;
	}

	/**
	 * AJAX: Cancel a running scan.
	 */
	public static function ajax_scan_cancel(): void {
		if ( ! current_user_can( self::required_capability() ) ) {
			wp_send_json_error( [ 'message' => 'Insufficient permissions.' ] );
		}
		check_ajax_referer( 'brightleaf_digital_php_checker', 'brightleaf_digital_php_checker_nonce' );
		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['job_id'] ) ) : '';// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified via check_ajax_referer.
		if ( '' === $job_id ) {
			wp_send_json_error( [ 'message' => 'Missing job_id.' ] );
		}
		$job = self::get_job( $job_id );
		if ( empty( $job ) ) {
			wp_send_json_error( [ 'message' => 'Job not found.' ] );
		}
		$job['cancel_requested'] = true;
		$job['status']           = 'cancelling';
		$job['updated']          = time();
		self::save_job( $job );
		wp_send_json_success( [ 'status' => 'cancelling' ] );
	}

	/**
	 * AJAX: Toggle pause/resume.
	 */
	public static function ajax_scan_toggle_pause(): void {
		if ( ! current_user_can( self::required_capability() ) ) {
			wp_send_json_error( [ 'message' => 'Insufficient permissions.' ] );
		}
		check_ajax_referer( 'brightleaf_digital_php_checker', 'brightleaf_digital_php_checker_nonce' );
		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['job_id'] ) ) : '';// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified via check_ajax_referer.
		if ( '' === $job_id ) {
			wp_send_json_error( [ 'message' => 'Missing job_id.' ] );
		}
		$job = self::get_job( $job_id );
		if ( empty( $job ) ) {
			wp_send_json_error( [ 'message' => 'Job not found.' ] );
		}
		$paused         = ! empty( $job['paused'] );
		$job['paused']  = ! $paused;
		$job['status']  = $job['paused'] ? 'paused' : 'running';
		$job['message'] = $job['paused'] ? 'Paused.' : 'Resumed.';
		$job['updated'] = time();
		self::save_job( $job );
		wp_send_json_success( [ 'status' => $job['status'] ] );
	}
}

// Run through BootGuard, a failure here costs this plugin only, never the whole site.
$bdpcs_bootstrap = static function () {
	BrightLeaf_Digital_Php_Checker_Plugin::init();
};
if ( class_exists( BootGuard::class ) ) {
	BootGuard::run( 'BrightLeaf Digital PHP Compatibility Scanner', $bdpcs_bootstrap );
} else {
	$bdpcs_bootstrap();
}
unset( $bdpcs_bootstrap );
