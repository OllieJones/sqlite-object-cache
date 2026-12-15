<?php
/**
 * Standalone test bootstrap.
 *
 * The PHPUnit process never loads the drop-in and calls no WordPress
 * functions, so it needs no WordPress stubs and no mocking framework.
 * Every leg runs the drop-in in a fresh subprocess worker
 * (tests/Support/SqliteObjectCacheWorker.php), which defines the
 * drop-in's WordPress surface itself, enumerated from the drop-in:
 * apply_filters, is_multisite, get_current_blog_id, wp_is_writable,
 * __, wp_load_translations_early, wp_suspend_cache_addition,
 * _doing_it_wrong, _deprecated_function, get_option, update_option,
 * maybe_serialize, maybe_unserialize, is_serialized and sanitize_key,
 * plus the constants ABSPATH, DAY_IN_SECONDS, DB_HOST, DB_USER,
 * DB_NAME, AUTH_KEY and AUTH_SALT. The wp_cache_* functions are
 * defined by the drop-in itself, not by WordPress.
 */

if ( file_exists( dirname( __DIR__ ) . '/vendor/autoload.php' ) ) {
	require_once dirname( __DIR__ ) . '/vendor/autoload.php';
}
