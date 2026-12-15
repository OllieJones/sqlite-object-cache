<?php
/**
 * WPIntegration base test case.
 *
 * Mirrors rhubarbgroup/redis-cache develop `tests/TestCase.php`:
 * extends the Yoast WPIntegration TestCase and, in set_up(), stores
 * a fresh cache object from init_cache() on $this->cache. One
 * adaptation: the fresh instance is flushed in set_up() because
 * this backend persists in a SQLite file across tests within the
 * run, where Redis tests start from the flush their own harness
 * performs. tear_down() flushes again so no test leaks rows into
 * the next test's first assertion.
 *
 * @package SQLiteObjectCacheTests
 */

declare(strict_types=1);

namespace SQLiteObjectCacheTests;

/**
 * @internal
 * @coversNothing
 */
class TestCase extends \Yoast\WPTestUtils\WPIntegration\TestCase
{
	/** @var \WP_Object_Cache Cache object under test. */
	protected $cache;

	public function set_up()
	{
		parent::set_up();

		$this->cache = $this->init_cache();
		$this->assertTrue($this->cache->flush(), 'cache flushes clean before each test');
	}

	public function tear_down()
	{
		if (null !== $this->cache) {
			$this->cache->flush();
		}
		parent::tear_down();
	}

	protected function init_cache()
	{
		global $wp_object_cache;

		$cache_class = get_class($wp_object_cache);
		$cache       = new $cache_class();
		$cache->add_global_groups([
			'global-cache-test',
			'users',
			'userlogins',
			'usermeta',
			'user_meta',
			'useremail',
			'userslugs',
			'site-transient',
			'site-options',
			'blog-lookup',
			'blog-details',
			'rss',
			'global-posts',
			'blog-id-cache',
			'networks',
			'sites',
			'site-details',
		]);

		return $cache;
	}
}
