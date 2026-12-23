<?php
/**
 * Integration test bootstrap: boots WordPress through wp-phpunit with the plugin loaded from the
 * temporary wp-content that tests/integration/run.sh prepares.
 *
 * @package BrightLeafDigital\PhpChecker
 */

$gopcs_plugin_dir = dirname( __DIR__, 2 );
$gopcs_wp_phpunit = $gopcs_plugin_dir . '/vendor/wp-phpunit/wp-phpunit';

require_once $gopcs_plugin_dir . '/vendor/autoload.php';
require_once $gopcs_wp_phpunit . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		$plugin = WP_PLUGIN_DIR . '/scanner/class-brightleaf-digital-php-checker-plugin.php';
		wp_register_plugin_realpath( $plugin );
		require_once $plugin;
	}
);

require_once $gopcs_wp_phpunit . '/includes/bootstrap.php';
