<?php
/**
 * WPIntegration test bootstrap.
 *
 * Mirrors rhubarbgroup/redis-cache develop `tests/bootstrap.php`:
 * load the Composer autoloader, hand the WordPress native test
 * bootstrap to Yoast\WPTestUtils\WPIntegration\bootstrap_it(), then
 * verify the piece under test is installed. Three adaptations for
 * this drop-in, which is not a plugin:
 *
 * 1. Install step. Redis points WP_PLUGIN_DIR at its plugin and
 *    requires redis-cache.php after bootstrap. This cache is the
 *    object-cache drop-in, so before bootstrap_it() loads WordPress
 *    we copy the tracked asset `assets/drop-in/object-cache.php`
 *    into the test WordPress content dir as `object-cache.php`.
 *    WordPress then loads it itself via wp_start_object_cache()
 *    during bootstrap. The content dir is
 *    $SQLITE_OBJECT_CACHE_TEST_CONTENT_DIR if set, else
 *    $WP_CONTENT_DIR if set, else `<WP_TESTS_DIR>/../../src/wp-content`
 *    (the wordpress-develop clone layout created by
 *    tests/setup-test.sh), else `./.wp-test/src/wp-content`.
 *    The {@see sqlite-object-cache.php} plugin file is deliberately
 *    not loaded or activated: it is settings/admin glue around the
 *    drop-in and is not part of the cache contract under test.
 *
 * 2. SQLite path constants, defined before bootstrap_it() so the
 *    drop-in sees them on its first construction:
 *    WP_SQLITE_OBJECT_CACHE_DB_FILE under a per-process temp dir
 *    (sys_get_temp_dir()/sqlite-object-cache-integration-<pid>/),
 *    so no test writes a cache file into the checkout or the test
 *    WordPress tree, plus a fixed WP_CACHE_KEY_SALT so the cache
 *    filename token is deterministic. Set
 *    SQLITE_OBJECT_CACHE_SERIALIZE=1 in the environment to define
 *    WP_SQLITE_OBJECT_CACHE_SERIALIZE and force php serialize
 *    instead of igbinary for the run.
 *
 * 3. Post-bootstrap check: fail unless WordPress reports an
 *    external object cache in use, which proves the copied drop-in
 *    was the one loaded.
 *
 * The standalone subprocess suite does not use this file: it stays
 * on the default phpunit.xml.dist with tests/bootstrap.php, and
 * this tier runs via phpunit.integration.xml.dist.
 */

error_reporting( E_ALL );

ini_set( 'display_errors', 'on' );
ini_set( 'display_startup_errors', 'on' );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Yoast\WPTestUtils\WPIntegration;

// Resolve the test WordPress content dir before WP loads.
$sqlite_object_cache_content_dir = getenv( 'SQLITE_OBJECT_CACHE_TEST_CONTENT_DIR' );
if ( false === $sqlite_object_cache_content_dir || '' === $sqlite_object_cache_content_dir ) {
	$sqlite_object_cache_content_dir = getenv( 'WP_CONTENT_DIR' );
}
if ( false === $sqlite_object_cache_content_dir || '' === $sqlite_object_cache_content_dir ) {
	$wp_tests_dir = getenv( 'WP_TESTS_DIR' );
	if ( false !== $wp_tests_dir && '' !== $wp_tests_dir ) {
		$sqlite_object_cache_content_dir = $wp_tests_dir . '/../../src/wp-content';
	} else {
		$sqlite_object_cache_content_dir = dirname( __DIR__ ) . '/.wp-test/src/wp-content';
	}
}
$sqlite_object_cache_content_dir = (string) realpath( $sqlite_object_cache_content_dir );
if ( '' === $sqlite_object_cache_content_dir || ! is_dir( $sqlite_object_cache_content_dir ) ) {
	echo PHP_EOL, 'ERROR: Test WordPress content dir not found. Run `sh tests/setup-test.sh` first (or set SQLITE_OBJECT_CACHE_TEST_CONTENT_DIR).', PHP_EOL; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Bootstrap must print before WP exists.
	exit( 1 );
}

// Install the tracked drop-in asset as the test site\'s object cache.
$sqlite_object_cache_dropin_source = dirname( __DIR__ ) . '/assets/drop-in/object-cache.php';
$sqlite_object_cache_dropin_dest   = $sqlite_object_cache_content_dir . '/object-cache.php';
if ( ! copy( $sqlite_object_cache_dropin_source, $sqlite_object_cache_dropin_dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Test install step.
	echo PHP_EOL, 'ERROR: Could not copy ' . $sqlite_object_cache_dropin_source . ' to ' . $sqlite_object_cache_dropin_dest . '.', PHP_EOL; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Bootstrap must print before WP exists.
	exit( 1 );
}

// Point the drop-in at a per-process temp SQLite file.
$sqlite_object_cache_temp_dir = sys_get_temp_dir() . '/sqlite-object-cache-integration-' . getmypid();
if ( ! is_dir( $sqlite_object_cache_temp_dir ) ) {
	mkdir( $sqlite_object_cache_temp_dir, 0700, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test temp dir.
}
if ( ! defined( 'WP_SQLITE_OBJECT_CACHE_DB_FILE' ) ) {
	define( 'WP_SQLITE_OBJECT_CACHE_DB_FILE', $sqlite_object_cache_temp_dir . '/cache.sqlite' );
}
if ( ! defined( 'WP_CACHE_KEY_SALT' ) ) {
	define( 'WP_CACHE_KEY_SALT', 'sqlite-object-cache-integration-tests' );
}
if ( getenv( 'SQLITE_OBJECT_CACHE_SERIALIZE' ) && ! defined( 'WP_SQLITE_OBJECT_CACHE_SERIALIZE' ) ) {
	define( 'WP_SQLITE_OBJECT_CACHE_SERIALIZE', true );
}
register_shutdown_function(
	static function () use ( $sqlite_object_cache_temp_dir ) {
		foreach ( (array) glob( $sqlite_object_cache_temp_dir . '/*' ) as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temp cleanup.
			}
		}
		if ( is_dir( $sqlite_object_cache_temp_dir ) ) {
			rmdir( $sqlite_object_cache_temp_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test temp cleanup.
		}
	}
);

if ( false !== getenv( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', getenv( 'WP_PLUGIN_DIR' ) );
}

$GLOBALS['wp_tests_options'] = array(
	// No active plugin: the drop-in above is the piece under test.
	'active_plugins' => array(),
);

require_once dirname( __DIR__ ) . '/vendor/yoast/wp-test-utils/src/WPIntegration/bootstrap-functions.php';

/*
 * Bootstrap WordPress. This will also load the Composer autoload file, the PHPUnit Polyfills
 * and the custom autoloader for the TestCase and the mock object classes.
 */
WPIntegration\bootstrap_it();

if ( ! wp_using_ext_object_cache() ) {
	echo PHP_EOL, 'ERROR: WordPress did not load the copied drop-in as an external object cache. Check the test content dir above contains object-cache.php.', PHP_EOL; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Bootstrap failure must be visible.
	exit( 1 );
}
