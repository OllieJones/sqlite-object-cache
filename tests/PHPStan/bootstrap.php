<?php
/**
 * PHPStan bootstrap for the sqlite-object-cache plugin files.
 *
 * Mirrors rhubarbgroup/redis-cache `tests/PHPStan/bootstrap.php`
 * in role only: constants the analysed plugin files reference
 * are defined here so PHPStan does not report them as undefined.
 * Redis defines its WP_REDIS_* server constants because its
 * drop-in reads them; the constants here are the ones
 * sqlite-object-cache.php and includes/ actually reference.
 *
 * @package SQLiteObjectCacheTests
 */

declare(strict_types=1);

const WPINC = 'wp-includes';
