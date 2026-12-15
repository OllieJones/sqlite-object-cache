<?php
/**
 * Feature tests for the SQLite object-cache drop-in contract.
 *
 * Adapted subset of rhubarbgroup/redis-cache develop
 * `tests/Feature/CacheTest.php` (same TestCase base, same
 * set/get/add/incr/decr/delete shapes), narrowed to this drop-in's
 * contracts and extended where this drop-in goes beyond the Redis
 * subset: delete_multiple and the *_multiple batch shapes,
 * flush_group behind wp_cache_supports(), and TTL expiry. The
 * honest-false flush (a flush refused by a locked cache file
 * returns false and leaves rows readable) is not forced here: it
 * needs a second process holding the SQLite lock, which is what
 * the standalone subprocess suite covers. This file asserts the
 * success-side bool shapes only.
 *
 * @package SQLiteObjectCacheTests
 */

declare(strict_types=1);

namespace SQLiteObjectCacheTests\Feature;

use SQLiteObjectCacheTests\TestCase;

/**
 * @internal
 * @coversNothing
 */
class CacheTest extends TestCase
{
	public function testMiss(): void
	{
		$this->assertFalse($this->cache->get('test_miss'));
		$found = null;
		$this->assertFalse($this->cache->get('test_miss', 'default', false, $found));
		$this->assertFalse($found);
	}

	public function testAddGet(): void
	{
		$key = __FUNCTION__;
		$val = 'val';

		$this->assertTrue($this->cache->add($key, $val));
		$this->assertSame($val, $this->cache->get($key));
	}

	public function testAddGetZeroNullFalse(): void
	{
		// Zero, null and false are storable; $found disambiguates them from a miss.
		foreach ([0, null, false] as $val) {
			$key   = __FUNCTION__ . '_' . var_export($val, true);
			$found = null;
			$this->assertTrue($this->cache->add($key, $val), 'add stores ' . var_export($val, true));
			$this->assertSame($val, $this->cache->get($key, 'default', false, $found));
			$this->assertTrue($found);
		}
	}

	public function testAddRejectsExisting(): void
	{
		$key = __FUNCTION__;

		$this->assertTrue($this->cache->add($key, 'val1'));
		$this->assertFalse($this->cache->add($key, 'val2'));
		$this->assertSame('val1', $this->cache->get($key));
	}

	public function testSetAndReplace(): void
	{
		$key = __FUNCTION__;

		// set() creates, then overwrites.
		$this->assertTrue($this->cache->set($key, 'val1'));
		$this->assertSame('val1', $this->cache->get($key));
		$this->assertTrue($this->cache->set($key, 'val2'));
		$this->assertSame('val2', $this->cache->get($key));

		// replace() overwrites only an existing key.
		$this->assertTrue($this->cache->replace($key, 'val3'));
		$this->assertSame('val3', $this->cache->get($key));
		$this->assertFalse($this->cache->replace('missing_' . $key, 'val'));
		$this->assertFalse($this->cache->get('missing_' . $key));
	}

	public function testObjectRefsAreCloned(): void
	{
		$key       = __FUNCTION__;
		$object_a  = new \stdClass();
		$object_a->foo = 'alpha';

		$this->cache->set($key, $object_a);
		$object_a->foo = 'bravo';
		$object_b = $this->cache->get($key);
		$this->assertSame('alpha', $object_b->foo);

		$object_b->foo = 'charlie';
		$this->assertSame('alpha', $this->cache->get($key)->foo);
	}

	public function testIncrDecrWithFloor(): void
	{
		$key = __FUNCTION__;

		$this->assertFalse($this->cache->incr($key));
		$this->assertFalse($this->cache->decr($key));

		$this->assertTrue($this->cache->set($key, 0));
		$this->assertSame(1, $this->cache->incr($key));
		$this->assertSame(3, $this->cache->incr($key, 2));
		$this->assertSame(3, $this->cache->get($key));

		// decr() floors at 0 and never goes negative.
		$this->assertSame(2, $this->cache->decr($key));
		$this->assertSame(0, $this->cache->decr($key, 5));
		$this->assertSame(0, $this->cache->get($key));
	}

	public function testDelete(): void
	{
		$key = __FUNCTION__;

		$this->assertTrue($this->cache->set($key, 'val'));
		$this->assertTrue($this->cache->delete($key));
		$this->assertFalse($this->cache->get($key));
		// This drop-in's delete is idempotent: the DELETE executes
		// successfully against zero rows and still returns true,
		// unlike redis-cache, whose second delete returns false.
		$this->assertTrue($this->cache->delete($key, 'default'));
	}

	public function testDeleteMultipleShape(): void
	{
		$this->cache->set('dm1', 'one');
		$this->cache->set('dm2', 'two');

		// Per-key bool map. The missing key also reports true here:
		// delete is idempotent in this drop-in (see testDelete).
		$this->assertSame(
			['dm1' => true, 'dm2' => true, 'dm-missing' => true],
			$this->cache->delete_multiple(['dm1', 'dm2', 'dm-missing'])
		);
		$this->assertFalse($this->cache->get('dm1'));
		$this->assertFalse($this->cache->get('dm2'));
		$this->assertSame([], $this->cache->delete_multiple([]));
	}

	public function testAddSetGetMultipleShapes(): void
	{
		$data = ['am1' => 'one', 'am2' => 'two'];
		$this->assertSame(['am1' => true, 'am2' => true], $this->cache->add_multiple($data));
		// Second add_multiple over existing keys reports false per key.
		$this->assertSame(['am1' => false, 'am2' => false], $this->cache->add_multiple($data));

		$data2 = ['am1' => 'uno', 'am3' => 'tres'];
		$this->assertSame(['am1' => true, 'am3' => true], $this->cache->set_multiple($data2));

		$this->assertSame(
			['am1' => 'uno', 'am2' => 'two', 'am-missing' => false],
			$this->cache->get_multiple(['am1', 'am2', 'am-missing'])
		);
		// add_multiple/set_multiple take their array by reference,
		// so the empty case needs a variable, not a literal.
		$empty = [];
		$this->assertSame([], $this->cache->add_multiple($empty));
		$this->assertSame([], $this->cache->set_multiple($empty));
		$this->assertSame([], $this->cache->get_multiple($empty));
	}

	public function testFlush(): void
	{
		$this->cache->set(__FUNCTION__, 'val');
		$this->assertSame('val', $this->cache->get(__FUNCTION__));

		// Success-side shape: a landed flush returns true and clears rows.
		$this->assertTrue($this->cache->flush());
		$this->assertFalse($this->cache->get(__FUNCTION__));
	}

	public function testFlushGroup(): void
	{
		$this->assertTrue(wp_cache_supports('flush_group'));
		$this->assertTrue(wp_cache_supports('delete_multiple'));
		$this->assertTrue(wp_cache_supports('flush_runtime'));
		$this->assertFalse(wp_cache_supports('no-such-feature'));

		$this->cache->set('fg1', 'one', 'flush-group-a');
		$this->cache->set('fg2', 'two', 'flush-group-b');

		$this->assertTrue($this->cache->flush_group('flush-group-a'));
		$this->assertFalse($this->cache->get('fg1', 'flush-group-a'));
		$this->assertSame('two', $this->cache->get('fg2', 'flush-group-b'));
	}

	public function testGroupsAndSwitchToBlog(): void
	{
		$key   = __FUNCTION__;
		$found = null;

		// Non-global groups isolate keys.
		$this->cache->set($key, 'val', 'group1');
		$this->assertSame('val', $this->cache->get($key, 'group1'));
		$this->assertFalse($this->cache->get($key, 'group2', false, $found));
		$this->assertFalse($found);

		if (! is_multisite()) {
			// Single site ignores switch_to_blog() for per-blog groups.
			$this->cache->switch_to_blog(999);
			$this->assertSame('val', $this->cache->get($key, 'group1'));
			$this->cache->switch_to_blog(get_current_blog_id());
		}

		// Global groups (registered in TestCase::init_cache) span blogs.
		$this->cache->set($key, 'global-val', 'global-cache-test');
		$this->cache->switch_to_blog(999);
		$this->assertSame('global-val', $this->cache->get($key, 'global-cache-test'));
		$this->cache->switch_to_blog(get_current_blog_id());
		$this->assertSame('global-val', $this->cache->get($key, 'global-cache-test'));
	}

	public function testNonPersistentGroupStaysInRequest(): void
	{
		$this->cache->add_non_persistent_groups(['request-only-group']);

		$this->assertTrue($this->cache->set('np1', 'val', 'request-only-group'));
		$this->assertSame('val', $this->cache->get('np1', 'request-only-group'));

		// A fresh instance is a later request: registered the same
		// way, it starts empty because nothing was persisted.
		$fresh = $this->init_cache();
		$fresh->add_non_persistent_groups(['request-only-group']);
		$this->assertFalse($fresh->get('np1', 'request-only-group'));
	}

	public function testExpire(): void
	{
		$key = __FUNCTION__;

		$this->assertTrue($this->cache->set($key, 'val', 'default', 1));
		$found = null;
		$this->assertSame('val', $this->cache->get($key, 'default', false, $found));
		$this->assertTrue($found);

		sleep(2);

		// Expiry is judged against a request's start time, so the
		// in-request copy above stays readable for this pageview,
		// as documented on set(). A fresh instance is the next
		// pageview: by its start time the item has expired.
		$fresh = $this->init_cache();
		$found = null;
		$this->assertFalse($fresh->get($key, 'default', false, $found));
		$this->assertFalse($found);
	}

	public function testWpCacheFunctions(): void
	{
		$this->assertTrue(wp_cache_add('wpc1', 'one'));
		$this->assertSame('one', wp_cache_get('wpc1'));
		$this->assertTrue(wp_cache_set('wpc2', 0));
		$this->assertSame(1, wp_cache_incr('wpc2'));
		$this->assertSame(0, wp_cache_decr('wpc2'));
		$this->assertTrue(wp_cache_delete('wpc1'));
		$this->assertFalse(wp_cache_get('wpc1'));
		$this->assertTrue(wp_cache_set('wpc3', 'three'));
		$this->assertSame(
			['wpc3' => 'three', 'wpc-missing' => false],
			wp_cache_get_multiple(['wpc3', 'wpc-missing'])
		);
	}
}
