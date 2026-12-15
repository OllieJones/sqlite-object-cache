<?php

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * SQLite object-cache drop-in busy/lock behaviour.
 *
 * Every leg runs the tracked drop-in asset
 * (assets/drop-in/object-cache.php)
 * in fresh subprocess workers
 * (tests/Support/SqliteObjectCacheWorker.php), so barrier and
 * lock-held shapes are real cross-process contention and the
 * PHPUnit process never loads the drop-in class. Fresh-process
 * read-backs compare numerically and the worker prints the raw
 * value with its type, so a serialize-mode numeric string and a
 * truncated igbinary read are both visible in evidence instead
 * of being masked by a strict identity assertion.
 */
final class SqliteObjectCacheDropinTest extends TestCase {

	/** @var string[] Temp paths to remove in tear_down. */
	private array $temp_paths = array();

	protected function tear_down(): void {
		foreach ( $this->temp_paths as $path ) {
			$this->removePath( $path );
		}
		$this->temp_paths = array();
		parent::tear_down();
	}

	private function removePath( string $path ): void {
		if ( is_dir( $path ) ) {
			foreach ( (array) glob( $path . '/*' ) as $child ) {
				$this->removePath( (string) $child );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test temp cleanup.
			rmdir( $path );
			return;
		}
		if ( file_exists( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temp cleanup.
			unlink( $path );
		}
	}

	private function tempDir( string $prefix ): string {
		$dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test temp directory for subprocess workers.
		mkdir( $dir, 0700, true );
		$this->temp_paths[] = $dir;
		return $dir;
	}

	private function dropinPath(): string {
		return dirname( __DIR__ ) . '/assets/drop-in/object-cache.php';
	}

	private function workerPath(): string {
		return dirname( __DIR__ ) . '/tests/Support/SqliteObjectCacheWorker.php';
	}

	/**
	 * The cache file path the worker computes for a DB-file
	 * argument, replicating the drop-in filename token from the
	 * worker constants (empty table prefix, localhost/worker/worker,
	 * worker-key/worker-salt) and the serialize-mode -a suffix.
	 */
	private function workerCachePath( string $db_file, string $encoding ): string {
		$filesafe = static function ( string $source, int $length ): string {
			return substr( (string) preg_replace( '/[^-_A-Za-z0-9]/', '_', base64_encode( md5( $source ) ) ), 0, $length );
		};
		$salt     = $filesafe( 'localhostworkerworkerworker-keyworker-salt', 12 );
		$filesalt = $salt . '-' . $filesafe( 'localhostworkerworker', 8 );
		if ( 'serialize' === $encoding ) {
			$filesalt .= '-a';
		}
		return substr( $db_file, 0, -7 ) . '.' . $filesalt . '.sqlite';
	}

	/**
	 * Spawn a worker without waiting.
	 *
	 * @param array<string,mixed> $params Worker params.
	 * @return array{proc: resource, pipes: array<int,resource>}
	 */
	private function spawnWorker( string $mode, string $db_file, string $encoding, array $params ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Drop-in legs must run in fresh subprocesses.
		$proc = proc_open(
			array( PHP_BINARY, $this->workerPath(), $mode, $this->dropinPath(), $db_file, $encoding, (string) json_encode( $params ) ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $proc, 'worker process starts' );
		fclose( $pipes[0] );
		return array(
			'proc'  => $proc,
			'pipes' => $pipes,
		);
	}

	/**
	 * Collect a spawned worker's output and exit code.
	 *
	 * @param array{proc: resource, pipes: array<int,resource>} $handle Worker handle.
	 * @return array{exit: int, lines: array<int,array<string,mixed>>, stderr: string}
	 */
	private function finishWorker( array $handle ): array {
		$stdout = (string) stream_get_contents( $handle['pipes'][1] );
		$stderr = (string) stream_get_contents( $handle['pipes'][2] );
		fclose( $handle['pipes'][1] );
		fclose( $handle['pipes'][2] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_close -- Collecting the spawned worker.
		$exit  = proc_close( $handle['proc'] );
		$lines = array();
		foreach ( explode( "\n", trim( $stdout ) ) as $line ) {
			if ( '' === $line ) {
				continue;
			}
			$decoded = json_decode( $line, true );
			if ( is_array( $decoded ) ) {
				$lines[] = $decoded;
			} else {
				$lines[] = array( 'raw_line' => $line );
			}
		}
		return array(
			'exit'   => is_int( $exit ) ? $exit : -1,
			'lines'  => $lines,
			'stderr' => $stderr,
		);
	}

	/**
	 * Run one worker to completion.
	 *
	 * @param array<string,mixed> $params Worker params.
	 * @return array{exit: int, lines: array<int,array<string,mixed>>, stderr: string}
	 */
	private function runWorker( string $mode, string $db_file, string $encoding, array $params ): array {
		return $this->finishWorker( $this->spawnWorker( $mode, $db_file, $encoding, $params ) );
	}

	/**
	 * Find the first decoded line carrying an event name.
	 *
	 * @param array<int,array<string,mixed>> $lines Worker lines.
	 * @return array<string,mixed>|null
	 */
	private function findEvent( array $lines, string $event ): ?array {
		foreach ( $lines as $line ) {
			if ( ( $line['event'] ?? null ) === $event ) {
				return $line;
			}
		}
		return null;
	}

	/**
	 * Create a fresh cache file seeded through a worker.
	 *
	 * @param array<int,array<string,mixed>> $seed Seed rows.
	 * @return array{db_file: string, sqlite_path: string}
	 */
	private function initCache( string $encoding, array $seed, array $extra_params = array() ): array {
		$dir     = $this->tempDir( 'sqlite-dropin-init' );
		$db_file = $dir . '/cache.sqlite';
		$result  = $this->runWorker( 'init', $db_file, $encoding, array_merge( array( 'seed' => $seed ), $extra_params ) );
		$init    = $this->findEvent( $result['lines'], 'init' );
		$this->assertNotNull( $init, 'init worker reports its sqlite path; stderr: ' . $result['stderr'] );
		$this->assertSame( 0, $result['exit'], 'init worker exits cleanly' );
		return array(
			'db_file'     => $db_file,
			'sqlite_path' => (string) $init['sqlite_path'],
		);
	}

	/**
	 * The encodings every dual-mode leg runs: igbinary first
	 * when the extension is loaded, then forced serialize.
	 *
	 * @return string[]
	 */
	private function encodings(): array {
		$encodings = array( 'serialize' );
		if ( function_exists( 'igbinary_serialize' ) ) {
			array_unshift( $encodings, 'igbinary' );
		}
		return $encodings;
	}

	/**
	 * Spawn a lock holder on a cache file and wait until it holds.
	 *
	 * @return array{handle: array{proc: resource, pipes: array<int,resource>}, release_file: string}
	 */
	private function spawnHolder( string $sqlite_path, string $lock = 'immediate' ): array {
		$dir          = $this->tempDir( 'sqlite-dropin-holder' );
		$ready_file   = $dir . '/ready';
		$release_file = $dir . '/release';
		$handle       = $this->spawnWorker(
			'hold_lock',
			$sqlite_path,
			'igbinary',
			array(
				'ready_file'   => $ready_file,
				'release_file' => $release_file,
				'lock'         => $lock,
			)
		);
		$deadline     = microtime( true ) + 10;
		while ( ! file_exists( $ready_file ) && microtime( true ) < $deadline ) {
			usleep( 20000 );
		}
		$this->assertFileExists( $ready_file, 'the holder process acquired the cache lock' );
		return array(
			'handle'       => $handle,
			'release_file' => $release_file,
		);
	}

	/**
	 * Release a holder and collect its exit.
	 *
	 * @param array{handle: array{proc: resource, pipes: array<int,resource>}, release_file: string} $holder Holder handle.
	 * @return array{exit: int, lines: array<int,array<string,mixed>>, stderr: string}
	 */
	private function releaseHolder( array $holder ): array {
		file_put_contents( $holder['release_file'], '1' );
		return $this->finishWorker( $holder['handle'] );
	}

	/**
	 * Run a sequence of ops in one fresh worker process.
	 *
	 * @param array<int,array<string,mixed>> $ops              Ops for the worker.
	 * @param array<string,mixed>            $extra_params     Extra worker params (timeouts, retry budget).
	 * @return array{exit: int, lines: array<int,array<string,mixed>>, stderr: string}
	 */
	private function runOps( string $encoding, string $db_file, array $ops, array $extra_params = array() ): array {
		return $this->runWorker(
			'run_ops',
			$db_file,
			$encoding,
			array_merge( array( 'ops' => $ops ), $extra_params )
		);
	}

	/**
	 * The result line for one op index, or null when the worker
	 * died before printing it (the drop-dead shape).
	 *
	 * @param array<int,array<string,mixed>> $lines Worker lines.
	 * @return array<string,mixed>|null
	 */
	private function opLine( array $lines, int $index ): ?array {
		foreach ( $lines as $line ) {
			if ( isset( $line['index'] ) && (int) $line['index'] === $index ) {
				return $line;
			}
		}
		return null;
	}

	/**
	 * Run ops in one worker while a holder locks mid-run: the
	 * worker primes and signals, the holder locks, then the
	 * worker's remaining ops run under the lock.
	 *
	 * @param array<int,array<string,mixed>> $ops          Ops; index 1 must be the signal op naming {signal} and index 2 the wait op naming {go} (substituted here).
	 * @param array<string,mixed>            $extra_params Extra worker params.
	 * @return array{exit: int, lines: array<int,array<string,mixed>>, stderr: string}
	 */
	private function runOpsWithHolder( string $encoding, string $db_file, string $sqlite_path, array $ops, array $extra_params = array(), string $lock = 'exclusive' ): array {
		$dir         = $this->tempDir( 'sqlite-dropin-coord' );
		$signal_file = $dir . '/worker-ready';
		$go_file     = $dir . '/go';
		foreach ( $ops as $index => $op ) {
			if ( isset( $op['path'] ) && '{signal}' === $op['path'] ) {
				$ops[ $index ]['path'] = $signal_file;
			}
			if ( isset( $op['path'] ) && '{go}' === $op['path'] ) {
				$ops[ $index ]['path'] = $go_file;
			}
		}
		$handle   = $this->spawnWorker( 'run_ops', $db_file, $encoding, array_merge( array( 'ops' => $ops ), $extra_params ) );
		$deadline = microtime( true ) + 15;
		while ( ! file_exists( $signal_file ) && microtime( true ) < $deadline ) {
			usleep( 20000 );
		}
		$this->assertFileExists( $signal_file, 'the ops worker primed and signalled before the holder locks' );
		$holder = $this->spawnHolder( $sqlite_path, $lock );
		try {
			file_put_contents( $go_file, '1' );
			$result = $this->finishWorker( $handle );
		} finally {
			$holder_result = $this->releaseHolder( $holder );
		}
		$this->assertSame( 0, $holder_result['exit'], 'holder exits cleanly on release' );
		return $result;
	}

	/**
	 * Smoke: the worker loads the drop-in, set() through the
	 * init worker stores a value, and a fresh worker process
	 * reads it back.
	 */
	public function testWorkerLoadsDropinAndSetGetRoundtrip(): void {
		foreach ( $this->encodings() as $encoding ) {
			$cache = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'smoke',
						'value' => 'roundtrip',
						'group' => 'default',
					),
				)
			);
			$read  = $this->runWorker(
				'get_value',
				$cache['db_file'],
				$encoding,
				array(
					'key'   => 'smoke',
					'force' => true,
				)
			);
			$this->assertSame( 0, $read['exit'], $encoding . ' smoke read worker exits cleanly; stderr: ' . $read['stderr'] );
			$get = $this->findEvent( $read['lines'], 'get' );
			$this->assertNotNull( $get, $encoding . ' smoke worker prints its get line' );
			$this->assertSame( 'roundtrip', $get['value'], $encoding . ' fresh process reads the seeded value back' );
		}
	}
	/**
	 * Pin: concurrent increments must not lose
	 * bumps. Four workers load the counter into memory, wait at
	 * a barrier, then increment 25 times each; the fresh-process
	 * read-back must be numeric 100 with zero failed increments,
	 * in both igbinary and forced-serialize modes. The lost-bump
	 * count under the stock read-modify-write incr is race-shaped
	 * (the stock code saw 25 of 100); the verdict pinned here is the exact
	 * total, never a pinned intermediate count.
	 */
	public function testConcurrentIncrementsLoseNoBumps(): void {
		$encodings = $this->encodings();
		foreach ( $encodings as $encoding ) {
			$cache = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 0,
						'group' => 'default',
					),
				)
			);
			$dir   = $this->tempDir( 'sqlite-dropin-barrier' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Barrier directory for workers.
			mkdir( $dir . '/ready', 0700, true );
			$handles = array();
			for ( $i = 0; $i < 4; ++$i ) {
				$handles[] = $this->spawnWorker(
					'barrier_incr',
					$cache['db_file'],
					$encoding,
					array(
						'key'        => 'counter',
						'group'      => 'default',
						'increments' => 25,
						'ready_dir'  => $dir . '/ready',
						'index'      => $i,
						'parties'    => 4,
					)
				);
			}
			$failed_total = 0;
			$ok_total     = 0;
			foreach ( $handles as $handle ) {
				$result = $this->finishWorker( $handle );
				$done   = $this->findEvent( $result['lines'], 'barrier_done' );
				$this->assertSame( 0, $result['exit'], $encoding . ' barrier worker exits cleanly; stderr: ' . $result['stderr'] );
				$this->assertNotNull( $done, $encoding . ' barrier worker prints its done line' );
				$ok_total     += (int) $done['ok'];
				$failed_total += (int) $done['failed'];
			}
			$this->assertSame( 0, $failed_total, $encoding . ': no increment may return false' );
			$this->assertSame( 100, $ok_total, $encoding . ': every increment reports success' );

			$read = $this->runWorker(
				'get_value',
				$cache['db_file'],
				$encoding,
				array(
					'key'   => 'counter',
					'group' => 'default',
					'force' => true,
				)
			);
			$get  = $this->findEvent( $read['lines'], 'get' );
			$this->assertNotNull( $get, $encoding . ' fresh read-back prints its line; stderr: ' . $read['stderr'] );
			$this->assertSame(
				100,
				(int) $get['value'],
				$encoding . ': fresh read-back is numeric 100 (raw type ' . (string) $get['type'] . ', raw value ' . (string) $get['value'] . ')'
			);
		}
	}

	/**
	 * the earlier pin  characterization: the
	 * transactional incr fallback, forced through the
	 * incr_stmt seam (no production path in this build can
	 * select it, because createFunction always exists).
	 * Characterized semantics per encoding: a stale local copy
	 * is discarded and the stored value incremented, the zero
	 * floor holds, a missing key returns false, a TTL item
	 * keeps a near-term expiry instead of being reset to the
	 * no-expire sentinel, and a fresh process reads the
	 * fallback-written value back as a BLOB-stored numeric.
	 */
	public function testTransactionalIncrFallbackCharacterization(): void {
		foreach ( $this->encodings() as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 5,
						'group' => 'default',
					),
					array(
						'key'    => 'ttlkey',
						'value'  => 10,
						'group'  => 'default',
						'expire' => 3600,
					),
				)
			);
			$result = $this->runOps(
				$encoding,
				$cache['db_file'],
				array(
					array(
						'op'    => 'get',
						'key'   => 'counter',
						'force' => true,
					),
					array(
						'op'    => 'set_prop',
						'name'  => 'incr_stmt',
						'value' => null,
					),
					array(
						'op'  => 'incr',
						'key' => 'counter',
					),
					array(
						'op'     => 'decr',
						'key'    => 'counter',
						'offset' => 10,
					),
					array(
						'op'  => 'incr',
						'key' => 'missing-key',
					),
					array(
						'op'  => 'incr',
						'key' => 'ttlkey',
					),
					array(
						'op'    => 'expires_value',
						'key'   => 'ttlkey',
						'group' => 'default',
					),
					array(
						'op'    => 'typeof_value',
						'key'   => 'ttlkey',
						'group' => 'default',
					),
				)
			);
			$this->assertSame( 0, $result['exit'], $encoding . ' fallback worker exits cleanly; stderr: ' . $result['stderr'] );
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' fallback worker prints its done line' );

			$incr = $this->opLine( $result['lines'], 2 );
			$this->assertNotNull( $incr, $encoding . ' fallback incr prints its line' );
			$this->assertSame( 6, $incr['value'], $encoding . ' fallback increments the stored value 5 to 6 (raw value ' . (string) $incr['value'] . ')' );
			$decr = $this->opLine( $result['lines'], 3 );
			$this->assertNotNull( $decr, $encoding . ' fallback decr prints its line' );
			$this->assertSame( 0, $decr['value'], $encoding . ' fallback floors decrement at zero (raw value ' . (string) $decr['value'] . ')' );
			$missing = $this->opLine( $result['lines'], 4 );
			$this->assertNotNull( $missing, $encoding . ' fallback missing incr prints its line' );
			$this->assertFalse( $missing['value'], $encoding . ' fallback incr on a missing key returns false' );
			$ttl_incr = $this->opLine( $result['lines'], 5 );
			$this->assertNotNull( $ttl_incr, $encoding . ' fallback ttl incr prints its line' );
			$this->assertSame( 11, $ttl_incr['value'], $encoding . ' fallback increments the TTL item 10 to 11' );
			$expires = $this->opLine( $result['lines'], 6 );
			$this->assertNotNull( $expires, $encoding . ' fallback expires probe prints its line' );
			$this->assertGreaterThan( time(), (int) $expires['value'], $encoding . ' fallback keeps the TTL item expiring in the future (raw expires ' . (string) $expires['value'] . ')' );
			$this->assertLessThan(
				2000000000,
				(int) $expires['value'],
				$encoding . ' fallback preserves the near-term TTL instead of resetting to the no-expire sentinel (raw expires ' . (string) $expires['value'] . ')'
			);
			$typeof_line = $this->opLine( $result['lines'], 7 );
			$this->assertNotNull( $typeof_line, $encoding . ' fallback typeof probe prints its line' );
			$this->assertSame( 'blob', $typeof_line['value'], $encoding . ' fallback writes the incremented value as BLOB (raw value ' . (string) $typeof_line['value'] . ')' );

			$read = $this->runWorker(
				'get_value',
				$cache['db_file'],
				$encoding,
				array(
					'key'   => 'ttlkey',
					'force' => true,
				)
			);
			$get  = $this->findEvent( $read['lines'], 'get' );
			$this->assertNotNull( $get, $encoding . ' fresh read-back of the fallback write prints its line' );
			$this->assertSame(
				11,
				(int) $get['value'],
				$encoding . ' fresh process reads the fallback-written value back numerically (raw type ' . (string) $get['type'] . ', raw value ' . (string) $get['value'] . ')'
			);
		}
	}

	/**
	 * Pin: a locked write is never fatal. With
	 * BEGIN IMMEDIATE held by another process past every bounded
	 * retry budget and a 50 millisecond writer timeout, incr,
	 * set, delete, set_multiple and add each return false, the
	 * writer prints every op line plus its done line, and the
	 * cache file is still present afterwards. Backoff start is
	 * accelerated to 10 milliseconds (production start 64 milliseconds,
	 * doubling, six attempts, plus 50 millisecond busy waits:
	 * about 4.3 seconds worst case in the original shape);
	 * the holder releases only after the writer finishes, so
	 * the budget assertion is attempt count, not wall time.
	 */
	public function testLockHeldWritesReturnFalseWithoutDying(): void {
		$encodings = $this->encodings();
		foreach ( $encodings as $encoding ) {
			$cache        = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 5,
						'group' => 'default',
					),
					array(
						'key'   => 'other',
						'value' => 'old',
						'group' => 'default',
					),
				)
			);
			$holder       = $this->spawnHolder( $cache['sqlite_path'] );
			$ops          = array(
				array(
					'op'  => 'incr',
					'key' => 'counter',
				),
				array(
					'op'    => 'set',
					'key'   => 'other',
					'value' => 'new',
				),
				array(
					'op'  => 'delete',
					'key' => 'other',
				),
				array(
					'op'   => 'set_multiple',
					'data' => array(
						'a' => 1,
						'b' => 2,
					),
				),
				array(
					'op'    => 'add',
					'key'   => 'added',
					'value' => 'x',
				),
			);
			$write_params = array(
				'timeout_ms'    => 50,
				'retries'       => 6,
				'retry_time_ms' => 10,
			);
			try {
				$result = $this->runOps( $encoding, $cache['db_file'], $ops, $write_params );
			} finally {
				$holder_result = $this->releaseHolder( $holder );
			}
			$this->assertSame( 0, $holder_result['exit'], $encoding . ' holder exits cleanly on release' );
			$this->assertSame( 0, $result['exit'], $encoding . ' writer worker exits cleanly (no drop-dead); stderr: ' . $result['stderr'] );
			$this->assertNotNull(
				$this->findEvent( $result['lines'], 'done' ),
				$encoding . ' writer prints its done line (the worker stayed alive through every locked write)'
			);
			$this->assertFileExists( $cache['sqlite_path'], $encoding . ' cache file still exists after the locked writes' );

			$names = array( 'incr', 'set', 'delete', 'set_multiple', 'add' );
			foreach ( $names as $index => $name ) {
				$line = $this->opLine( $result['lines'], $index );
				$this->assertNotNull( $line, $encoding . ' ' . $name . ' prints an op line' );
				$this->assertTrue( $line['ok'], $encoding . ' ' . $name . ' does not throw under the held lock' );
				if ( 'set_multiple' === $name ) {
					$this->assertSame(
						array(
							'a' => false,
							'b' => false,
						),
						$line['value'],
						$encoding . ' set_multiple reports false per key under the held lock'
					);
				} else {
					$this->assertFalse( $line['value'], $encoding . ' ' . $name . ' returns false under the held lock (raw type ' . (string) $line['type'] . ')' );
				}
			}

			$read = $this->runWorker(
				'get_value',
				$cache['db_file'],
				$encoding,
				array(
					'key'   => 'counter',
					'force' => true,
				)
			);
			$get  = $this->findEvent( $read['lines'], 'get' );
			$this->assertNotNull( $get, $encoding . ' fresh read-back after release prints its line' );
			$this->assertSame( 5, (int) $get['value'], $encoding . ' the refused writes left the seeded counter untouched (raw type ' . (string) $get['type'] . ')' );
		}
	}

	public function testLockHeldBatchMultiplesReturnFalse(): void {
		foreach ( $this->encodings() as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'dk1',
						'value' => 'dv1',
						'group' => 'default',
					),
					array(
						'key'   => 'dk2',
						'value' => 'dv2',
						'group' => 'default',
					),
				)
			);
			$holder = $this->spawnHolder( $cache['sqlite_path'] );
			try {
				$result = $this->runOps(
					$encoding,
					$cache['db_file'],
					array(
						array(
							'op'   => 'add_multiple',
							'data' => array(
								'a' => 1,
								'b' => 2,
							),
						),
						array(
							'op'   => 'delete_multiple',
							'keys' => array( 'dk1', 'dk2' ),
						),
					),
					array(
						'timeout_ms'    => 50,
						'retries'       => 6,
						'retry_time_ms' => 10,
					)
				);
			} finally {
				$holder_result = $this->releaseHolder( $holder );
			}
			$this->assertSame( 0, $holder_result['exit'], $encoding . ' holder exits cleanly on release' );
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' batch worker stays alive through the locked multiples' );
			$this->assertFileExists( $cache['sqlite_path'], $encoding . ' cache file still exists after the refused batch multiples' );

			$add = $this->opLine( $result['lines'], 0 );
			$this->assertNotNull( $add, $encoding . ' add_multiple prints its line' );
			$this->assertTrue( $add['ok'], $encoding . ' add_multiple does not throw under the held lock' );
			$this->assertSame(
				array(
					'a' => false,
					'b' => false,
				),
				$add['value'],
				$encoding . ' add_multiple reports false per key under the held lock'
			);
			$delete = $this->opLine( $result['lines'], 1 );
			$this->assertNotNull( $delete, $encoding . ' delete_multiple prints its line' );
			$this->assertTrue( $delete['ok'], $encoding . ' delete_multiple does not throw under the held lock' );
			$this->assertSame(
				array(
					'dk1' => false,
					'dk2' => false,
				),
				$delete['value'],
				$encoding . ' delete_multiple reports false per key under the held lock'
			);

			$read = $this->runOps(
				$encoding,
				$cache['db_file'],
				array(
					array(
						'op'    => 'get',
						'key'   => 'dk1',
						'force' => true,
					),
					array(
						'op'    => 'get',
						'key'   => 'a',
						'force' => true,
					),
				)
			);
			$dk1  = $this->opLine( $read['lines'], 0 );
			$this->assertNotNull( $dk1, $encoding . ' post-release dk1 read prints its line' );
			$this->assertSame( 'dv1', $dk1['value'], $encoding . ' refused delete_multiple left dk1 untouched' );
			$a = $this->opLine( $read['lines'], 1 );
			$this->assertNotNull( $a, $encoding . ' post-release a read prints its line' );
			$this->assertFalse( $a['value'], $encoding . ' refused add_multiple stored nothing' );
		}
	}

	/**
	 * Pin: an incremented value is stored as a
	 * BLOB, like every put_by_name write. The atomic UPDATE sets
	 * the column from the SQL function result; without an
	 * explicit cast that result is TEXT, and igbinary payloads
	 * (which contain NUL bytes) truncate at the first NUL under
	 * TEXT length and fetch semantics - typeof text and length
	 * 0 on the host reproduction, fresh read false - even where
	 * a given PHP build fetches the bytes back intact. The pin
	 * is the storage class itself plus the fresh-process
	 * numeric read-back, in both encodings.
	 */
	public function testIncrementStoresValueAsBlob(): void {
		$encodings = $this->encodings();
		foreach ( $encodings as $encoding ) {
			$cache = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 0,
						'group' => 'default',
					),
				)
			);
			$write = $this->runOps(
				$encoding,
				$cache['db_file'],
				array(
					array(
						'op'  => 'incr',
						'key' => 'counter',
					),
					array(
						'op'  => 'incr',
						'key' => 'counter',
					),
					array(
						'op'  => 'incr',
						'key' => 'counter',
					),
					array(
						'op'  => 'typeof_value',
						'key' => 'counter',
					),
				)
			);
			$this->assertSame( 0, $write['exit'], $encoding . ' increment worker exits cleanly; stderr: ' . $write['stderr'] );
			$typeof_line = $this->opLine( $write['lines'], 3 );
			$this->assertNotNull( $typeof_line, $encoding . ' typeof op prints its line' );
			$this->assertSame(
				'blob',
				$typeof_line['value'],
				$encoding . ': incremented value storage class is blob (raw type ' . (string) $typeof_line['type'] . ', raw value ' . (string) $typeof_line['value'] . ')'
			);

			$read = $this->runWorker(
				'get_value',
				$cache['db_file'],
				$encoding,
				array(
					'key'   => 'counter',
					'force' => true,
				)
			);
			$get  = $this->findEvent( $read['lines'], 'get' );
			$this->assertNotNull( $get, $encoding . ' fresh read-back prints its line' );
			$this->assertSame(
				3,
				(int) $get['value'],
				$encoding . ': fresh read-back after three increments is numeric 3 (raw type ' . (string) $get['type'] . ', raw value ' . (string) $get['value'] . ')'
			);
		}
	}

	/**
	 * Pin: a busy connection-open must fail
	 * cleanly, never half-initialized. The holder locks a fresh
	 * empty database file with BEGIN IMMEDIATE, so journal-mode
	 * and table creation block past the 50 millisecond writer
	 * timeout. Construction must propagate a RuntimeException
	 * naming the open failure (the worker reports it as a
	 * construct_error line and exits 3), must not unlink the
	 * locked file, and must never produce an object whose first
	 * use dies with an Error on a null prepared statement.
	 */
	public function testBusyOpenFailsCleanlyInsteadOfHalfInit(): void {
		$encodings = $this->encodings();
		foreach ( $encodings as $encoding ) {
			$dir     = $this->tempDir( 'sqlite-dropin-open' );
			$db_file = $dir . '/cache.sqlite';
			// The drop-in inserts a filename token derived from the
			// worker constants before the .sqlite suffix, and serialize
			// mode adds -a; the holder must lock the file the worker
			// will actually open.
			$holder_path = $this->workerCachePath( $db_file, $encoding );
			$holder      = $this->spawnHolder( $holder_path );
			try {
				$result = $this->runWorker(
					'construct_probe',
					$db_file,
					$encoding,
					array( 'timeout_ms' => 50 )
				);
			} finally {
				$holder_result = $this->releaseHolder( $holder );
			}
			$this->assertSame( 0, $holder_result['exit'], $encoding . ' holder exits cleanly on release' );
			$this->assertFileExists( $holder_path, $encoding . ' the locked cache file was not unlinked by the failed open' );
			$this->assertNull(
				$this->findEvent( $result['lines'], 'constructed' ),
				$encoding . ' construction does not succeed against a busy-locked fresh file; stderr: ' . $result['stderr']
			);
			$error = $this->findEvent( $result['lines'], 'construct_error' );
			$this->assertNotNull( $error, $encoding . ' construction propagates a clean failure (worker exit ' . $result['exit'] . ')' );
			$this->assertSame( 'RuntimeException', $error['class'], $encoding . ' open failure propagates as RuntimeException, not a later Error' );
			$this->assertStringContainsString(
				'SQLite Object Cache connection failed',
				(string) $error['message'],
				$encoding . ' the propagated failure names the open failure'
			);
			$this->assertSame( 3, $result['exit'], $encoding . ' worker exits through its construct-error path' );
		}
	}

	/**
	 * Pin: read paths classify busy as a
	 * miss, never unlink-and-die. In DELETE journal mode (the
	 * proven non-WAL shape) an exclusive holder blocks reads
	 * past the 50 millisecond timeout: get and get_multiple
	 * return false misses, the worker stays alive through its
	 * done line, and the cache file survives. The worker
	 * constructs and primes before the holder locks.
	 */
	public function testReadPathsReturnFalseOnBusyLock(): void {
		$encodings = $this->encodings();
		foreach ( $encodings as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 5,
						'group' => 'default',
					),
					array(
						'key'   => 'other',
						'value' => 'old',
						'group' => 'default',
					),
				),
				array( 'journal_mode' => 'DELETE' )
			);
			$ops    = array(
				array(
					'op'    => 'get',
					'key'   => 'counter',
					'force' => true,
				),
				array(
					'op'   => 'signal_file',
					'path' => '{signal}',
				),
				array(
					'op'   => 'wait_file',
					'path' => '{go}',
				),
				array(
					'op'    => 'get',
					'key'   => 'counter',
					'force' => true,
				),
				array(
					'op'    => 'get_multiple',
					'keys'  => array( 'counter', 'other' ),
					'force' => false,
				),
				array(
					'op'    => 'get',
					'key'   => 'other',
					'force' => true,
				),
			);
			$result = $this->runOpsWithHolder(
				$encoding,
				$cache['db_file'],
				$cache['sqlite_path'],
				$ops,
				array(
					'timeout_ms'   => 50,
					'journal_mode' => 'DELETE',
				)
			);
			$prime  = $this->opLine( $result['lines'], 0 );
			$this->assertNotNull( $prime, $encoding . ' priming read prints its line' );
			$this->assertSame( 5, (int) $prime['value'], $encoding . ' priming read sees the seeded counter before the lock' );
			$this->assertSame( 0, $result['exit'], $encoding . ' reader worker exits cleanly (no drop-dead); stderr: ' . $result['stderr'] );
			$this->assertNotNull(
				$this->findEvent( $result['lines'], 'done' ),
				$encoding . ' reader stays alive through every locked read (done line printed)'
			);
			$this->assertFileExists( $cache['sqlite_path'], $encoding . ' cache file still exists after the locked reads' );

			$locked_get = $this->opLine( $result['lines'], 3 );
			$this->assertNotNull( $locked_get, $encoding . ' locked get prints its line' );
			$this->assertTrue( $locked_get['ok'], $encoding . ' locked get does not throw' );
			$this->assertFalse( $locked_get['value'], $encoding . ' locked get returns a false miss (raw type ' . (string) $locked_get['type'] . ')' );

			$locked_multi = $this->opLine( $result['lines'], 4 );
			$this->assertNotNull( $locked_multi, $locked_multi['message'] ?? $encoding . ' locked get_multiple prints its line' );
			$this->assertTrue( $locked_multi['ok'], $encoding . ' locked get_multiple does not throw' );
			$this->assertSame(
				array(
					'counter' => false,
					'other'   => false,
				),
				$locked_multi['value'],
				$encoding . ' locked get_multiple reports false misses per key'
			);
		}
	}

	/**
	 * Pin: the
	 * expiration read under an exclusive lock. The worker
	 * primes, waits for the holder, then calls the expiration
	 * reader directly: busy must come back as false (no
	 * expiration available), never a throw or a death.
	 */
	public function testExpirationReadReturnsFalseOnBusyLock(): void {
		foreach ( $this->encodings() as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'    => 'ttlkey',
						'value'  => 10,
						'group'  => 'default',
						'expire' => 3600,
					),
				),
				array( 'journal_mode' => 'DELETE' )
			);
			$result = $this->runOpsWithHolder(
				$encoding,
				$cache['db_file'],
				$cache['sqlite_path'],
				array(
					array(
						'op'    => 'get',
						'key'   => 'ttlkey',
						'force' => true,
					),
					array(
						'op'   => 'signal_file',
						'path' => '{signal}',
					),
					array(
						'op'   => 'wait_file',
						'path' => '{go}',
					),
					array(
						'op'    => 'call_expiry',
						'key'   => 'ttlkey',
						'group' => 'default',
					),
				),
				array(
					'timeout_ms'   => 50,
					'journal_mode' => 'DELETE',
				)
			);
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' expiration reader stays alive under the exclusive lock' );
			$expiry = $this->opLine( $result['lines'], 3 );
			$this->assertNotNull( $expiry, $encoding . ' expiration read prints its line' );
			$this->assertTrue( $expiry['ok'], $encoding . ' expiration read does not throw under the lock (error: ' . (string) ( $expiry['message'] ?? '' ) . ')' );
			$this->assertFalse(
				$expiry['value'],
				$encoding . ' expiration read returns false under the exclusive lock (raw type ' . (string) $expiry['type'] . ')'
			);
			$this->assertFileExists( $cache['sqlite_path'], $encoding . ' cache file still exists after the locked expiration read' );
		}
	}

	/**
	 * Pin: the expires boundary is exclusive.
	 * A row expiring exactly at the request start time is
	 * reader-expired everywhere: incr must not revive or
	 * increment it, the get_multiple range scan must report it
	 * missing (and not pollute the local cache with it), and a
	 * following plain get must still miss - while the live
	 * neighbouring integer key reads normally. The boundary is
	 * set through a worker op to the worker's own start time,
	 * the same instant the reader statements were prepared with.
	 */
	public function testExpiresBoundaryIsExclusive(): void {
		$encodings = $this->encodings();
		foreach ( $encodings as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 5,
						'group' => 'default',
					),
					array(
						'key'   => 1,
						'value' => 10,
						'group' => 'default',
					),
					array(
						'key'   => 2,
						'value' => 20,
						'group' => 'default',
					),
				)
			);
			$result = $this->runOps(
				$encoding,
				$cache['db_file'],
				array(
					array(
						'op'    => 'expire_at_start',
						'key'   => 'counter',
						'group' => 'default',
					),
					array(
						'op'  => 'incr',
						'key' => 'counter',
					),
					array(
						'op'    => 'expire_at_start',
						'key'   => 1,
						'group' => 'default',
					),
					array(
						'op'    => 'get_multiple',
						'keys'  => array( 1, 2 ),
						'force' => false,
					),
					array(
						'op'    => 'get',
						'key'   => 1,
						'force' => false,
					),
				)
			);
			$this->assertSame( 0, $result['exit'], $encoding . ' boundary worker exits cleanly; stderr: ' . $result['stderr'] );
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' boundary worker prints its done line' );

			$incr = $this->opLine( $result['lines'], 1 );
			$this->assertNotNull( $incr, $encoding . ' boundary incr prints its line' );
			$this->assertFalse(
				$incr['value'],
				$encoding . ' incr does not increment a row expiring at the start time (raw type ' . (string) $incr['type'] . ', raw value ' . (string) $incr['value'] . ')'
			);

			$multi = $this->opLine( $result['lines'], 3 );
			$this->assertNotNull( $multi, $encoding . ' boundary get_multiple prints its line' );
			$this->assertFalse( $multi['value'][1] ?? null, $encoding . ' get_multiple reports the boundary integer key missing' );
			$this->assertSame( 20, (int) ( $multi['value'][2] ?? 0 ), $encoding . ' get_multiple still reads the live neighbour key (raw value ' . (string) ( $multi['value'][2] ?? 'null' ) . ')' );

			$get = $this->opLine( $result['lines'], 4 );
			$this->assertNotNull( $get, $encoding . ' following plain get prints its line' );
			$this->assertFalse(
				$get['value'],
				$encoding . ' plain get after the range scan still misses the boundary key (raw type ' . (string) $get['type'] . ', raw value ' . (string) $get['value'] . ')'
			);
		}
	}

	/**
	 * Pin: the dedicated busy-timeout
	 * constant is wired at connection open. PRAGMA busy_timeout
	 * reads 1234 with only WP_SQLITE_OBJECT_CACHE_BUSY_TIMEOUT
	 * defined, 777 with only the general
	 * WP_SQLITE_OBJECT_CACHE_TIMEOUT defined (existing
	 * configurations keep their waiting behaviour through the
	 * fallback), and 5000 with neither defined.
	 */
	public function testBusyTimeoutConstantIsWiredAtOpen(): void {
		$dir  = $this->tempDir( 'sqlite-dropin-busytimeout' );
		$legs = array(
			array(
				'label'    => 'dedicated constant only',
				'params'   => array( 'busy_timeout_ms' => 1234 ),
				'expected' => 1234,
			),
			array(
				'label'    => 'general timeout only (fallback)',
				'params'   => array( 'timeout_ms' => 777 ),
				'expected' => 777,
			),
			array(
				'label'    => 'neither constant (default)',
				'params'   => array(),
				'expected' => 5000,
			),
		);
		foreach ( $legs as $leg_index => $leg ) {
			$db_file = $dir . '/cache' . $leg_index . '.sqlite';
			$result  = $this->runWorker( 'busy_timeout_probe', $db_file, 'igbinary', $leg['params'] );
			$probe   = $this->findEvent( $result['lines'], 'busy_timeout' );
			$this->assertNotNull( $probe, $leg['label'] . ' probe prints its pragma line; stderr: ' . $result['stderr'] );
			$this->assertSame(
				$leg['expected'],
				(int) $probe['value'],
				$leg['label'] . ': PRAGMA busy_timeout is wired from the dedicated constant with general-timeout fallback (raw type ' . (string) $probe['type'] . ', raw value ' . (string) $probe['value'] . ')'
			);
		}
	}

	/**
	 * Pin: a freshly constructed cache starts its retry
	 * backoff at 64000 microseconds. The worker probe reads
	 * the private delay property by reflection without any
	 * retry_time_ms override, so the constructed default is
	 * what is asserted (trunk started at 64us under the old
	 * retry_time name; 64000us is the behaviour change the
	 * first commit in this branch landed).
	 */
	public function testDefaultRetryDelayIs64000Microseconds(): void {
		$dir     = $this->tempDir( 'sqlite-dropin-retrydefault' );
		$db_file = $dir . '/cache.sqlite';
		$result  = $this->runWorker( 'construct_probe', $db_file, 'igbinary', array() );
		$probe   = $this->findEvent( $result['lines'], 'constructed' );
		$this->assertNotNull( $probe, 'construct probe prints its constructed line; stderr: ' . $result['stderr'] );
		$this->assertSame(
			64000,
			(int) $probe['retry_time_us'],
			'constructed cache default retry delay is 64000us, not trunk 64us (raw value ' . (string) ( $probe['retry_time_us'] ?? 'null' ) . ')'
		);
	}

	/**
	 * Pin: flush and flush_group are honest
	 * about busy failure. Under a held lock past the 50
	 * millisecond timeout both return false (never a success
	 * claim for a flush that did not happen), the cache file is
	 * not unlinked, the worker stays alive, and the seeded
	 * counter still reads back after the lock releases.
	 */
	public function testFlushReturnsFalseOnBusyLock(): void {
		$encodings = $this->encodings();
		foreach ( $encodings as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 5,
						'group' => 'default',
					),
				)
			);
			$holder = $this->spawnHolder( $cache['sqlite_path'] );
			try {
				$result = $this->runOps(
					$encoding,
					$cache['db_file'],
					array(
						array(
							'op' => 'flush',
						),
						array(
							'op'    => 'flush_group',
							'group' => 'default',
						),
						array(
							'op'    => 'get',
							'key'   => 'counter',
							'force' => false,
						),
					),
					array( 'timeout_ms' => 50 )
				);
			} finally {
				$holder_result = $this->releaseHolder( $holder );
			}
			$this->assertSame( 0, $holder_result['exit'], $encoding . ' holder exits cleanly on release' );
			$this->assertSame( 0, $result['exit'], $encoding . ' flush worker exits cleanly; stderr: ' . $result['stderr'] );
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' flush worker stays alive through the locked flushes' );
			$this->assertFileExists( $cache['sqlite_path'], $encoding . ' cache file still exists after the refused flushes (busy is not corruption)' );

			$flush = $this->opLine( $result['lines'], 0 );
			$this->assertNotNull( $flush, $encoding . ' flush prints its line' );
			$this->assertFalse( $flush['value'], $encoding . ' flush returns false under the held lock (raw type ' . (string) $flush['type'] . ')' );
			$flush_group = $this->opLine( $result['lines'], 1 );
			$this->assertNotNull( $flush_group, $encoding . ' flush_group prints its line' );
			$this->assertFalse( $flush_group['value'], $encoding . ' flush_group returns false under the held lock (raw type ' . (string) $flush_group['type'] . ')' );
			$after = $this->opLine( $result['lines'], 2 );
			$this->assertNotNull( $after, $encoding . ' get after the refused flushes prints its line' );
			$this->assertSame(
				5,
				(int) $after['value'],
				$encoding . ' local state still matches persistent state after the refused flushes: non-force get returns the seeded counter (raw type ' . (string) $after['type'] . ', raw value ' . (string) $after['value'] . ')'
			);

			$read = $this->runWorker(
				'get_value',
				$cache['db_file'],
				$encoding,
				array(
					'key'   => 'counter',
					'force' => true,
				)
			);
			$get  = $this->findEvent( $read['lines'], 'get' );
			$this->assertNotNull( $get, $encoding . ' fresh read-back after release prints its line' );
			$this->assertSame( 5, (int) $get['value'], $encoding . ' the refused flushes left the seeded counter untouched (raw type ' . (string) $get['type'] . ')' );
		}
	}

	/**
	 * Characterization, owner decision recorded
	 * for this contract: flush clears data counters and does not
	 * reset stats counters, and that is the intended contract.
	 * A counter stored through the cache is ordinary cache data,
	 * so the WordPress flush contract (clear every group)
	 * clears it like any other key - incr after flush misses,
	 * exactly as after any flush. The hits/misses properties are
	 * per-request diagnostics, not cache data, so flush leaves
	 * them accumulating. Recorded here so either behaviour
	 * changing later must revisit this decision explicitly.
	 */
	public function testFlushCounterCharacterization(): void {
		$encodings = $this->encodings();
		foreach ( $encodings as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 5,
						'group' => 'default',
					),
				)
			);
			$result = $this->runOps(
				$encoding,
				$cache['db_file'],
				array(
					array(
						'op'    => 'get',
						'key'   => 'counter',
						'force' => false,
					),
					array(
						'op'   => 'get_prop',
						'name' => 'cache_hits',
					),
					array(
						'op' => 'flush',
					),
					array(
						'op'   => 'get_prop',
						'name' => 'cache_hits',
					),
					array(
						'op'    => 'get',
						'key'   => 'counter',
						'force' => true,
					),
					array(
						'op'  => 'incr',
						'key' => 'counter',
					),
				)
			);
			$this->assertSame( 0, $result['exit'], $encoding . ' flush-counter worker exits cleanly; stderr: ' . $result['stderr'] );
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' flush-counter worker prints its done line' );

			$hits_before = $this->opLine( $result['lines'], 1 );
			$this->assertNotNull( $hits_before, $encoding . ' pre-flush hits probe prints its line' );
			$flush = $this->opLine( $result['lines'], 2 );
			$this->assertNotNull( $flush, $encoding . ' flush prints its line' );
			$this->assertTrue( $flush['value'], $encoding . ' unlocked flush succeeds' );
			$hits_after = $this->opLine( $result['lines'], 3 );
			$this->assertNotNull( $hits_after, $encoding . ' post-flush hits probe prints its line' );
			$this->assertSame(
				$hits_before['value'],
				$hits_after['value'],
				$encoding . ' stats counter cache_hits is not reset by flush (raw before ' . (string) $hits_before['type'] . '/' . (string) $hits_before['value'] . ', raw after ' . (string) $hits_after['type'] . '/' . (string) $hits_after['value'] . ')'
			);

			$get = $this->opLine( $result['lines'], 4 );
			$this->assertNotNull( $get, $encoding . ' post-flush get prints its line' );
			$this->assertFalse( $get['value'], $encoding . ' data counter is cleared by flush like every other key' );
			$incr = $this->opLine( $result['lines'], 5 );
			$this->assertNotNull( $incr, $encoding . ' post-flush incr prints its line' );
			$this->assertFalse( $incr['value'], $encoding . ' incr after flush misses (the counter was flushed, not resurrected)' );
		}
	}

	/**
	 * Pin: a refused write resyncs local
	 * state to persistent state. Under a held lock, set(new)
	 * returns false and the following non-force get returns the
	 * seeded persistent value (not the unwritten new one);
	 * delete returns false and the following non-force get
	 * again returns the seeded value (not a false miss from a
	 * stale not-in-persistent mark). Fresh read-back after
	 * release confirms the database never changed.
	 */
	public function testFailedSetAndDeleteResyncLocalState(): void {
		$encodings = $this->encodings();
		foreach ( $encodings as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'other',
						'value' => 'old',
						'group' => 'default',
					),
				)
			);
			$holder = $this->spawnHolder( $cache['sqlite_path'] );
			try {
				$result = $this->runOps(
					$encoding,
					$cache['db_file'],
					array(
						array(
							'op'    => 'get',
							'key'   => 'other',
							'force' => true,
						),
						array(
							'op'    => 'set',
							'key'   => 'other',
							'value' => 'new',
						),
						array(
							'op'    => 'get',
							'key'   => 'other',
							'force' => false,
						),
						array(
							'op'  => 'delete',
							'key' => 'other',
						),
						array(
							'op'    => 'get',
							'key'   => 'other',
							'force' => false,
						),
					),
					array(
						'timeout_ms'    => 50,
						'retries'       => 6,
						'retry_time_ms' => 10,
					)
				);
			} finally {
				$holder_result = $this->releaseHolder( $holder );
			}
			$this->assertSame( 0, $holder_result['exit'], $encoding . ' holder exits cleanly on release' );
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' worker stays alive through the refused writes' );

			$prime = $this->opLine( $result['lines'], 0 );
			$this->assertNotNull( $prime, $encoding . ' priming get prints its line' );
			$this->assertSame( 'old', $prime['value'], $encoding . ' priming force get sees the seeded value' );

			$set = $this->opLine( $result['lines'], 1 );
			$this->assertNotNull( $set, $encoding . ' refused set prints its line' );
			$this->assertFalse( $set['value'], $encoding . ' refused set returns false' );
			$after_set = $this->opLine( $result['lines'], 2 );
			$this->assertNotNull( $after_set, $encoding . ' get after refused set prints its line' );
			$this->assertSame(
				'old',
				$after_set['value'],
				$encoding . ' local state resyncs after refused set: non-force get returns the persistent value (raw type ' . (string) $after_set['type'] . ', raw value ' . (string) $after_set['value'] . ')'
			);

			$delete = $this->opLine( $result['lines'], 3 );
			$this->assertNotNull( $delete, $encoding . ' refused delete prints its line' );
			$this->assertFalse( $delete['value'], $encoding . ' refused delete returns false' );
			$after_delete = $this->opLine( $result['lines'], 4 );
			$this->assertNotNull( $after_delete, $encoding . ' get after refused delete prints its line' );
			$this->assertSame(
				'old',
				$after_delete['value'],
				$encoding . ' local state resyncs after refused delete: non-force get returns the persistent value (raw type ' . (string) $after_delete['type'] . ', raw value ' . (string) $after_delete['value'] . ')'
			);

			$read = $this->runWorker(
				'get_value',
				$cache['db_file'],
				$encoding,
				array(
					'key'   => 'other',
					'force' => true,
				)
			);
			$get  = $this->findEvent( $read['lines'], 'get' );
			$this->assertNotNull( $get, $encoding . ' fresh read-back after release prints its line' );
			$this->assertSame( 'old', $get['value'], $encoding . ' persistent value never changed under the refused writes' );
		}
	}

	/**
	 * Pin: batch multiples are honest per
	 * key when their transaction rolls back. A trigger raises
	 * ROLLBACK on the sentinel key, dooming every earlier key
	 * recorded true in the same batch transaction (and the
	 * final COMMIT then has no transaction to commit). For each
	 * batch method: no key may report true unless a fresh
	 * read-back shows its intended persisted state, and the
	 * keys before the sentinel must report false.
	 */
	public function testBatchResultsStayHonestWhenTransactionRollsBack(): void {
		$encodings      = $this->encodings();
		$insert_trigger = "CREATE TRIGGER batch_sentinel BEFORE INSERT ON object_cache WHEN NEW.name = 'default|sentinel' BEGIN SELECT RAISE(ROLLBACK, 'batch sentinel'); END";
		$delete_trigger = "CREATE TRIGGER batch_sentinel BEFORE DELETE ON object_cache WHEN OLD.name = 'default|dsentinel' BEGIN SELECT RAISE(ROLLBACK, 'batch sentinel'); END";
		$drop_trigger   = 'DROP TRIGGER IF EXISTS batch_sentinel';

		foreach ( $encodings as $encoding ) {
			// set_multiple and add_multiple share the insert trigger shape.
			foreach ( array( 'set_multiple', 'add_multiple' ) as $method ) {
				$cache  = $this->initCache( $encoding, array() );
				$result = $this->runOps(
					$encoding,
					$cache['db_file'],
					array(
						array(
							'op'  => 'sql_exec',
							'sql' => $insert_trigger,
						),
						array(
							'op'   => $method,
							'data' => array(
								'k1'       => 'v1',
								'k2'       => 'v2',
								'sentinel' => 'boom',
								'k4'       => 'v4',
							),
						),
						array(
							'op'  => 'sql_exec',
							'sql' => $drop_trigger,
						),
						array(
							'op'    => 'get',
							'key'   => 'k1',
							'force' => true,
						),
						array(
							'op'    => 'get',
							'key'   => 'k2',
							'force' => true,
						),
						array(
							'op'    => 'get',
							'key'   => 'k4',
							'force' => true,
						),
					)
				);
				$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' ' . $method . ' worker stays alive through the rollback' );
				$batch = $this->opLine( $result['lines'], 1 );
				$this->assertNotNull( $batch, $encoding . ' ' . $method . ' prints its batch line' );
				$this->assertTrue( $batch['ok'], $encoding . ' ' . $method . ' does not throw on the rollback trigger; error: ' . (string) ( $batch['message'] ?? '' ) );
				$this->assertFalse( $batch['value']['k1'] ?? null, $encoding . ' ' . $method . ' does not claim k1 succeeded after its batch rolled back (raw batch: ' . (string) json_encode( $batch['value'] ) . ')' );
				$this->assertFalse( $batch['value']['k2'] ?? null, $encoding . ' ' . $method . ' does not claim k2 succeeded after its batch rolled back' );
				$this->assertFalse( $batch['value']['sentinel'] ?? null, $encoding . ' ' . $method . ' reports the sentinel key false' );
				foreach ( array(
					3 => 'k1',
					4 => 'k2',
					5 => 'k4',
				) as $op_index => $key ) {
					$get_line = $this->opLine( $result['lines'], $op_index );
					$this->assertNotNull( $get_line, $encoding . ' ' . $method . ' fresh get for ' . $key . ' prints its line' );
					if ( true === ( $batch['value'][ $key ] ?? null ) ) {
						$this->assertSame(
							'v' . substr( $key, 1 ),
							$get_line['value'],
							$encoding . ' ' . $method . ' reported ' . $key . ' true and the fresh read agrees'
						);
					}
				}
			}

			// delete_multiple against the delete trigger.
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'dk1',
						'value' => 'dv1',
						'group' => 'default',
					),
					array(
						'key'   => 'dk2',
						'value' => 'dv2',
						'group' => 'default',
					),
					array(
						'key'   => 'dsentinel',
						'value' => 'dboom',
						'group' => 'default',
					),
					array(
						'key'   => 'dk4',
						'value' => 'dv4',
						'group' => 'default',
					),
				)
			);
			$result = $this->runOps(
				$encoding,
				$cache['db_file'],
				array(
					array(
						'op'  => 'sql_exec',
						'sql' => $delete_trigger,
					),
					array(
						'op'   => 'delete_multiple',
						'keys' => array( 'dk1', 'dk2', 'dsentinel', 'dk4' ),
					),
					array(
						'op'  => 'sql_exec',
						'sql' => $drop_trigger,
					),
					array(
						'op'    => 'get',
						'key'   => 'dk1',
						'force' => true,
					),
					array(
						'op'    => 'get',
						'key'   => 'dk2',
						'force' => true,
					),
					array(
						'op'    => 'get',
						'key'   => 'dk4',
						'force' => true,
					),
				)
			);
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' delete_multiple worker stays alive through the rollback' );
			$batch = $this->opLine( $result['lines'], 1 );
			$this->assertNotNull( $batch, $encoding . ' delete_multiple prints its batch line' );
			$this->assertTrue( $batch['ok'], $encoding . ' delete_multiple does not throw on the rollback trigger; error: ' . (string) ( $batch['message'] ?? '' ) );
			$this->assertFalse( $batch['value']['dk1'] ?? null, $encoding . ' delete_multiple does not claim dk1 succeeded after its batch rolled back (raw batch: ' . (string) json_encode( $batch['value'] ) . ')' );
			$this->assertFalse( $batch['value']['dk2'] ?? null, $encoding . ' delete_multiple does not claim dk2 succeeded after its batch rolled back' );
			$this->assertFalse( $batch['value']['dsentinel'] ?? null, $encoding . ' delete_multiple reports the sentinel key false' );
			foreach ( array(
				3 => 'dk1',
				4 => 'dk2',
				5 => 'dk4',
			) as $op_index => $key ) {
				$get_line = $this->opLine( $result['lines'], $op_index );
				$this->assertNotNull( $get_line, $encoding . ' delete_multiple fresh get for ' . $key . ' prints its line' );
				if ( true === ( $batch['value'][ $key ] ?? null ) ) {
					$this->assertFalse( $get_line['value'], $encoding . ' delete_multiple reported ' . $key . ' true and the fresh read agrees it is gone' );
				}
			}
		}
	}

	/**
	 * Pin: CLI/maintenance paths never
	 * throw busy uncaught. Under a held lock past the 50
	 * millisecond timeout: set_flag and clear_flag return false
	 * without throwing, vacuum returns false without throwing,
	 * and close (forced to checkpoint by checkpoint_freq=1)
	 * returns true without throwing - the worker stays alive
	 * through its done line and the cache file survives.
	 * Reachability is proven by these pins themselves: each
	 * named path is driven under the lock in one worker.
	 */
	public function testMaintenancePathsDoNotThrowOnBusyLock(): void {
		$encodings = $this->encodings();
		foreach ( $encodings as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 5,
						'group' => 'default',
					),
				)
			);
			$holder = $this->spawnHolder( $cache['sqlite_path'] );
			try {
				$result = $this->runOps(
					$encoding,
					$cache['db_file'],
					array(
						array(
							'op'   => 'set_flag',
							'name' => 'insert',
						),
						array(
							'op'   => 'clear_flag',
							'name' => 'insert',
						),
						array(
							'op' => 'vacuum',
						),
						array(
							'op'    => 'set_prop',
							'name'  => 'checkpoint_freq',
							'value' => 1,
						),
						array(
							'op' => 'close',
						),
					),
					array( 'timeout_ms' => 50 )
				);
			} finally {
				$holder_result = $this->releaseHolder( $holder );
			}
			$this->assertSame( 0, $holder_result['exit'], $encoding . ' holder exits cleanly on release' );
			$this->assertSame( 0, $result['exit'], $encoding . ' maintenance worker exits cleanly; stderr: ' . $result['stderr'] );
			$this->assertNotNull(
				$this->findEvent( $result['lines'], 'done' ),
				$encoding . ' worker stays alive through every locked maintenance call (done line printed)'
			);
			$this->assertFileExists( $cache['sqlite_path'], $encoding . ' cache file still exists after the refused maintenance calls' );

			$expectations = array(
				0 => array( 'set_flag', false ),
				1 => array( 'clear_flag', false ),
				2 => array( 'vacuum', false ),
				4 => array( 'close', true ),
			);
			foreach ( $expectations as $index => $expectation ) {
				list( $name, $expected ) = $expectation;
				$line                    = $this->opLine( $result['lines'], $index );
				$this->assertNotNull( $line, $encoding . ' ' . $name . ' prints its line' );
				$this->assertTrue(
					$line['ok'],
					$encoding . ' ' . $name . ' does not throw under the held lock (error: ' . (string) ( $line['class'] ?? '' ) . ' ' . (string) ( $line['message'] ?? '' ) . ')'
				);
				$this->assertSame(
					$expected,
					$line['value'],
					$encoding . ' ' . $name . ' returns ' . ( $expected ? 'true' : 'false' ) . ' under the held lock (raw type ' . (string) $line['type'] . ')'
				);
			}
		}
	}

	/**
	 * Pin: refused
	 * flush_group and delete keep their APCu copies. With APCu
	 * active in the worker, a refused flush_group and a refused
	 * delete under a held lock leave the APCu entry untouched,
	 * matching the surviving persistent row; mutating APCu
	 * happens only after the persistent operation succeeds.
	 */
	public function testApcuCopySurvivesRefusedFlushGroupAndDelete(): void {
		if ( ! function_exists( 'apcu_enabled' ) || ! apcu_enabled() ) {
			$this->markTestSkipped( 'needs APCu enabled in the PHPUnit process to spawn APCu workers' );
		}
		$cache  = $this->initCache( 'igbinary', array() );
		$result = $this->runOpsWithHolder(
			'igbinary',
			$cache['db_file'],
			$cache['sqlite_path'],
			array(
				array(
					'op'    => 'set',
					'key'   => 'acikey',
					'value' => 'apivalue',
				),
				array(
					'op'    => 'apcu_get',
					'key'   => 'acikey',
					'group' => 'default',
				),
				array(
					'op'   => 'signal_file',
					'path' => '{signal}',
				),
				array(
					'op'   => 'wait_file',
					'path' => '{go}',
				),
				array(
					'op'    => 'flush_group',
					'group' => 'default',
				),
				array(
					'op'    => 'apcu_get',
					'key'   => 'acikey',
					'group' => 'default',
				),
				array(
					'op'  => 'delete',
					'key' => 'acikey',
				),
				array(
					'op'    => 'apcu_get',
					'key'   => 'acikey',
					'group' => 'default',
				),
			),
			array(
				'apcu'          => true,
				'timeout_ms'    => 50,
				'retries'       => 6,
				'retry_time_ms' => 10,
			)
		);
		$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), 'APCu worker stays alive through the refused operations' );

		$seeded = $this->opLine( $result['lines'], 1 );
		$this->assertNotNull( $seeded, 'APCu seed probe prints its line' );
		$this->assertSame( 'apivalue', $seeded['value'], 'set stored the APCu copy (raw value ' . (string) $seeded['value'] . ')' );
		$flush_group = $this->opLine( $result['lines'], 4 );
		$this->assertNotNull( $flush_group, 'flush_group prints its line' );
		$this->assertFalse( $flush_group['value'], 'refused flush_group returns false' );
		$after_flush = $this->opLine( $result['lines'], 5 );
		$this->assertNotNull( $after_flush, 'post-flush APCu probe prints its line' );
		$this->assertSame( 'apivalue', $after_flush['value'], 'refused flush_group leaves the APCu copy matching the surviving row (raw value ' . (string) $after_flush['value'] . ')' );
		$delete = $this->opLine( $result['lines'], 6 );
		$this->assertNotNull( $delete, 'delete prints its line' );
		$this->assertFalse( $delete['value'], 'refused delete returns false' );
		$after_delete = $this->opLine( $result['lines'], 7 );
		$this->assertNotNull( $after_delete, 'post-delete APCu probe prints its line' );
		$this->assertSame( 'apivalue', $after_delete['value'], 'refused delete leaves the APCu copy matching the surviving row (raw value ' . (string) $after_delete['value'] . ')' );
	}

	/**
	 * A batch rollback resyncs local state and
	 * stops the batch. A RAISE(ROLLBACK) trigger on the sentinel
	 * key dooms the batch transaction. Afterwards: pre-sentinel
	 * set/add keys report false and a non-force get misses them
	 * (no unwritten local copy served); pre-sentinel delete keys
	 * report false and a non-force get sees their restored rows;
	 * post-sentinel keys report false and are absent on fresh
	 * read (never written in autocommit after the rollback).
	 * Every assertion is unconditional per key.
	 */
	public function testBatchRollbackResyncsLocalStateAndStopsBatch(): void {
		$insert_trigger = "CREATE TRIGGER batch_sentinel BEFORE INSERT ON object_cache WHEN NEW.name = 'default|sentinel' BEGIN SELECT RAISE(ROLLBACK, 'batch sentinel'); END";
		$delete_trigger = "CREATE TRIGGER batch_sentinel BEFORE DELETE ON object_cache WHEN OLD.name = 'default|dsentinel' BEGIN SELECT RAISE(ROLLBACK, 'batch sentinel'); END";
		$drop_trigger   = 'DROP TRIGGER IF EXISTS batch_sentinel';

		foreach ( $this->encodings() as $encoding ) {
			foreach ( array( 'set_multiple', 'add_multiple' ) as $method ) {
				$cache  = $this->initCache( $encoding, array() );
				$result = $this->runOps(
					$encoding,
					$cache['db_file'],
					array(
						array(
							'op'  => 'sql_exec',
							'sql' => $insert_trigger,
						),
						array(
							'op'   => $method,
							'data' => array(
								'k1'       => 'v1',
								'k2'       => 'v2',
								'sentinel' => 'boom',
								'k4'       => 'v4',
							),
						),
						array(
							'op'  => 'sql_exec',
							'sql' => $drop_trigger,
						),
						array(
							'op'    => 'get',
							'key'   => 'k1',
							'force' => false,
						),
						array(
							'op'    => 'get',
							'key'   => 'k2',
							'force' => false,
						),
						array(
							'op'    => 'get',
							'key'   => 'k4',
							'force' => false,
						),
						array(
							'op'    => 'get',
							'key'   => 'k1',
							'force' => true,
						),
						array(
							'op'    => 'get',
							'key'   => 'k4',
							'force' => true,
						),
					)
				);
				$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' ' . $method . ' worker stays alive through the rollback' );
				$batch = $this->opLine( $result['lines'], 1 );
				$this->assertNotNull( $batch, $encoding . ' ' . $method . ' prints its batch line' );
				$this->assertTrue( $batch['ok'], $encoding . ' ' . $method . ' does not throw on the rollback trigger (error: ' . (string) ( $batch['message'] ?? '' ) . ')' );
				foreach ( array( 'k1', 'k2', 'sentinel', 'k4' ) as $key ) {
					$this->assertFalse(
						$batch['value'][ $key ] ?? null,
						$encoding . ' ' . $method . ' reports ' . $key . ' false after the rollback (raw batch: ' . (string) json_encode( $batch['value'] ) . ')'
					);
				}
				foreach ( array(
					3 => 'k1',
					4 => 'k2',
					5 => 'k4',
				) as $op_index => $key ) {
					$get_line = $this->opLine( $result['lines'], $op_index );
					$this->assertNotNull( $get_line, $encoding . ' ' . $method . ' non-force get for ' . $key . ' prints its line' );
					$this->assertFalse(
						$get_line['value'],
						$encoding . ' ' . $method . ' non-force get for rolled-back ' . $key . ' misses (raw type ' . (string) $get_line['type'] . ', raw value ' . (string) $get_line['value'] . ')'
					);
				}
				foreach ( array(
					6 => 'k1',
					7 => 'k4',
				) as $op_index => $key ) {
					$get_line = $this->opLine( $result['lines'], $op_index );
					$this->assertNotNull( $get_line, $encoding . ' ' . $method . ' fresh get for ' . $key . ' prints its line' );
					$this->assertFalse(
						$get_line['value'],
						$encoding . ' ' . $method . ' fresh read proves rolled-back ' . $key . ' never persisted (raw value ' . (string) $get_line['value'] . ')'
					);
				}
			}

			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'dk1',
						'value' => 'dv1',
						'group' => 'default',
					),
					array(
						'key'   => 'dk2',
						'value' => 'dv2',
						'group' => 'default',
					),
					array(
						'key'   => 'dsentinel',
						'value' => 'dboom',
						'group' => 'default',
					),
					array(
						'key'   => 'dk4',
						'value' => 'dv4',
						'group' => 'default',
					),
				)
			);
			$result = $this->runOps(
				$encoding,
				$cache['db_file'],
				array(
					array(
						'op'  => 'sql_exec',
						'sql' => $delete_trigger,
					),
					array(
						'op'   => 'delete_multiple',
						'keys' => array( 'dk1', 'dk2', 'dsentinel', 'dk4' ),
					),
					array(
						'op'  => 'sql_exec',
						'sql' => $drop_trigger,
					),
					array(
						'op'    => 'get',
						'key'   => 'dk1',
						'force' => false,
					),
					array(
						'op'    => 'get',
						'key'   => 'dk2',
						'force' => false,
					),
					array(
						'op'    => 'get',
						'key'   => 'dk4',
						'force' => false,
					),
					array(
						'op'    => 'get',
						'key'   => 'dk4',
						'force' => true,
					),
				)
			);
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' delete_multiple worker stays alive through the rollback' );
			$batch = $this->opLine( $result['lines'], 1 );
			$this->assertNotNull( $batch, $encoding . ' delete_multiple prints its batch line' );
			$this->assertTrue( $batch['ok'], $encoding . ' delete_multiple does not throw on the rollback trigger (error: ' . (string) ( $batch['message'] ?? '' ) . ')' );
			foreach ( array( 'dk1', 'dk2', 'dsentinel', 'dk4' ) as $key ) {
				$this->assertFalse(
					$batch['value'][ $key ] ?? null,
					$encoding . ' delete_multiple reports ' . $key . ' false after the rollback (raw batch: ' . (string) json_encode( $batch['value'] ) . ')'
				);
			}
			foreach ( array(
				3 => 'dk1',
				4 => 'dk2',
				5 => 'dk4',
			) as $op_index => $key ) {
				$get_line = $this->opLine( $result['lines'], $op_index );
				$this->assertNotNull( $get_line, $encoding . ' delete_multiple non-force get for ' . $key . ' prints its line' );
				$this->assertSame(
					'dv' . substr( $key, 2 ),
					$get_line['value'],
					$encoding . ' delete_multiple non-force get sees the restored row for ' . $key . ' (raw type ' . (string) $get_line['type'] . ', raw value ' . (string) $get_line['value'] . ')'
				);
			}
			$fresh_dk4 = $this->opLine( $result['lines'], 6 );
			$this->assertNotNull( $fresh_dk4, $encoding . ' delete_multiple fresh get for dk4 prints its line' );
			$this->assertSame( 'dv4', $fresh_dk4['value'], $encoding . ' fresh read proves post-sentinel dk4 was never deleted' );
		}
	}

	/**
	 * Maintenance read paths classify busy
	 * instead of throwing. Under a DELETE-mode exclusive lock
	 * past the busy timeout (worker constructed and primed
	 * before the holder locks): sqlite_get_size returns 0,
	 * sqlite_sizes returns the zeroed sizes array,
	 * sqlite_load_usages and sqlite_load_statistics yield no
	 * rows, and the private sqlite_load_sizes reports false -
	 * none of them throws, and the cache file survives. The
	 * Temp directories are created with 0700 permissions.
	 */
	public function testMaintenanceReadsReturnSafeDefaultsOnBusyLock(): void {
		foreach ( $this->encodings() as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 5,
						'group' => 'default',
					),
				),
				array( 'journal_mode' => 'DELETE' )
			);
			$result = $this->runOpsWithHolder(
				$encoding,
				$cache['db_file'],
				$cache['sqlite_path'],
				array(
					array(
						'op'    => 'get',
						'key'   => 'counter',
						'force' => true,
					),
					array(
						'op'   => 'signal_file',
						'path' => '{signal}',
					),
					array(
						'op'   => 'wait_file',
						'path' => '{go}',
					),
					array(
						'op'     => 'call_method',
						'method' => 'sqlite_get_size',
					),
					array(
						'op'     => 'call_method',
						'method' => 'sqlite_sizes',
					),
					array(
						'op'     => 'call_method',
						'method' => 'sqlite_load_usages',
					),
					array(
						'op'     => 'call_method',
						'method' => 'sqlite_load_statistics',
					),
					array(
						'op'     => 'call_method',
						'method' => 'sqlite_load_sizes',
					),
				),
				array(
					'timeout_ms'   => 50,
					'journal_mode' => 'DELETE',
				)
			);
			$this->assertSame( 0, $result['exit'], $encoding . ' maintenance-read worker exits cleanly; stderr: ' . $result['stderr'] );
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' worker stays alive through every locked maintenance read' );
			$this->assertFileExists( $cache['sqlite_path'], $encoding . ' cache file still exists after the locked maintenance reads' );

			$expectations = array(
				3 => array( 'sqlite_get_size', 0 ),
				4 => array(
					'sqlite_sizes',
					array(
						'page_size'   => 0,
						'free_pages'  => 0,
						'total_pages' => 0,
						'stats_items' => 0,
						'stats_size'  => 0,
						'mmap_size'   => 0,
					),
				),
				5 => array( 'sqlite_load_usages', 0 ),
				6 => array( 'sqlite_load_statistics', 0 ),
				7 => array( 'sqlite_load_sizes', false ),
			);
			foreach ( $expectations as $index => $expectation ) {
				list( $name, $expected ) = $expectation;
				$line                    = $this->opLine( $result['lines'], $index );
				$this->assertNotNull( $line, $encoding . ' ' . $name . ' prints its line' );
				$this->assertTrue(
					$line['ok'],
					$encoding . ' ' . $name . ' does not throw under the exclusive lock (error: ' . (string) ( $line['class'] ?? '' ) . ' ' . (string) ( $line['message'] ?? '' ) . ')'
				);
				$this->assertSame(
					$expected,
					$line['value'],
					$encoding . ' ' . $name . ' returns its safe busy default under the lock (raw type ' . (string) $line['type'] . ', raw value ' . (string) json_encode( $line['value'] ) . ')'
				);
			}
		}
	}

	/**
	 * A selective flush that fails partway must
	 * not keep serving landed-batch keys locally. With an
	 * unflushable group configured and 130 flushable keys, a
	 * trigger aborts the second 64-row delete batch at its
	 * sentinel key: the first batch has already landed
	 * persistently. The refused flush returns false, a
	 * non-force get for a primed first-batch key then misses
	 * (local state resynced to the landed deletion), a fresh
	 * read confirms the landing, the aborted batch's keys
	 * remain, and the unflushable group key survives.
	 */
	public function testSelectiveFlushPartialFailureResyncsLocalState(): void {
		foreach ( $this->encodings() as $encoding ) {
			$seed = array();
			for ( $i = 1; $i <= 130; ++$i ) {
				$seed[] = array(
					'key'   => sprintf( 'k%03d', $i ),
					'value' => sprintf( 'val%03d', $i ),
					'group' => 'stuff',
				);
			}
			$seed[] = array(
				'key'   => 'keepkey',
				'value' => 'keepval',
				'group' => 'keep',
			);
			$cache  = $this->initCache( $encoding, $seed );
			$result = $this->runOps(
				$encoding,
				$cache['db_file'],
				array(
					array(
						'op'     => 'call_method',
						'method' => 'add_unflushable_groups',
						'args'   => array( array( 'keep' ) ),
					),
					array(
						'op'    => 'get',
						'key'   => 'k001',
						'group' => 'stuff',
						'force' => true,
					),
					array(
						'op'  => 'sql_exec',
						'sql' => "CREATE TRIGGER flush_sentinel BEFORE DELETE ON object_cache WHEN OLD.name = 'stuff|k100' BEGIN SELECT RAISE(ABORT, 'flush sentinel'); END",
					),
					array(
						'op' => 'flush',
					),
					array(
						'op'    => 'get',
						'key'   => 'k001',
						'group' => 'stuff',
						'force' => false,
					),
					array(
						'op'    => 'get',
						'key'   => 'k100',
						'group' => 'stuff',
						'force' => false,
					),
					array(
						'op'    => 'get',
						'key'   => 'keepkey',
						'group' => 'keep',
						'force' => false,
					),
					array(
						'op'  => 'sql_exec',
						'sql' => 'DROP TRIGGER IF EXISTS flush_sentinel',
					),
					array(
						'op'    => 'get',
						'key'   => 'k001',
						'group' => 'stuff',
						'force' => true,
					),
					array(
						'op' => 'flush',
					),
					array(
						'op'    => 'get',
						'key'   => 'k100',
						'group' => 'stuff',
						'force' => true,
					),
					array(
						'op'    => 'get',
						'key'   => 'keepkey',
						'group' => 'keep',
						'force' => true,
					),
				),
				array( 'selective_flush' => true )
			);
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' selective flush worker stays alive through the refused flush' );

			$prime = $this->opLine( $result['lines'], 1 );
			$this->assertNotNull( $prime, $encoding . ' priming get prints its line' );
			$this->assertSame( 'val001', $prime['value'], $encoding . ' priming read loads the first-batch key locally' );

			$flush = $this->opLine( $result['lines'], 3 );
			$this->assertNotNull( $flush, $encoding . ' selective flush prints its line' );
			$this->assertTrue( $flush['ok'], $encoding . ' selective flush does not throw on the aborted batch (error: ' . (string) ( $flush['message'] ?? '' ) . ')' );
			$this->assertFalse( $flush['value'], $encoding . ' selectively refused flush returns false (raw type ' . (string) $flush['type'] . ')' );

			$landed = $this->opLine( $result['lines'], 4 );
			$this->assertNotNull( $landed, $encoding . ' landed-key get prints its line' );
			$this->assertFalse(
				$landed['value'],
				$encoding . ' non-force get for a landed first-batch key misses after the partial flush (raw type ' . (string) $landed['type'] . ', raw value ' . (string) $landed['value'] . ')'
			);
			$aborted = $this->opLine( $result['lines'], 5 );
			$this->assertNotNull( $aborted, $encoding . ' aborted-batch get prints its line' );
			$this->assertSame( 'val100', $aborted['value'], $encoding . ' aborted-batch key remains readable' );
			$keep = $this->opLine( $result['lines'], 6 );
			$this->assertNotNull( $keep, $encoding . ' unflushable get prints its line' );
			$this->assertSame( 'keepval', $keep['value'], $encoding . ' unflushable group key survives the selective flush' );
			$fresh = $this->opLine( $result['lines'], 8 );
			$this->assertNotNull( $fresh, $encoding . ' fresh landed-key get prints its line' );
			$this->assertFalse( $fresh['value'], $encoding . ' fresh read confirms the first batch landed persistently' );
			$second_flush = $this->opLine( $result['lines'], 9 );
			$this->assertNotNull( $second_flush, $encoding . ' untriggered selective flush prints its line' );
			$this->assertTrue( $second_flush['value'], $encoding . ' selective flush succeeds once the trigger is dropped' );
			$flushed = $this->opLine( $result['lines'], 10 );
			$this->assertNotNull( $flushed, $encoding . ' post-success-flush get prints its line' );
			$this->assertFalse( $flushed['value'], $encoding . ' successful selective flush removes the remaining flushable keys' );
			$kept = $this->opLine( $result['lines'], 11 );
			$this->assertNotNull( $kept, $encoding . ' post-success-flush unflushable get prints its line' );
			$this->assertSame( 'keepval', $kept['value'], $encoding . ' successful selective flush still preserves the unflushable group' );
		}
	}

	/**
	 * (flush checkpoint contract): under a WAL
	 * reader snapshot the TRUNCATE checkpoint is refused as a
	 * busy result row (probe-verified: statement succeeds, busy
	 * column 1, WAL untruncated). Contract: checkpoint() reports
	 * the refusal as false and logs it; flush() still returns
	 * true once its DELETE has landed (checkpointing is
	 * best-effort housekeeping then, mirroring flush(true)
	 * ignoring a refused vacuum), and the deletion is proven by
	 * a fresh read.
	 */
	public function testFlushReturnsTrueWhenCheckpointRefused(): void {
		foreach ( $this->encodings() as $encoding ) {
			$cache  = $this->initCache(
				$encoding,
				array(
					array(
						'key'   => 'counter',
						'value' => 5,
						'group' => 'default',
					),
				)
			);
			$result = $this->runOpsWithHolder(
				$encoding,
				$cache['db_file'],
				$cache['sqlite_path'],
				array(
					array(
						'op'    => 'get',
						'key'   => 'counter',
						'force' => true,
					),
					array(
						'op'   => 'signal_file',
						'path' => '{signal}',
					),
					array(
						'op'   => 'wait_file',
						'path' => '{go}',
					),
					array(
						'op'    => 'set',
						'key'   => 'after-snapshot',
						'value' => 'written-after-reader',
					),
					array(
						'op'     => 'call_method',
						'method' => 'checkpoint',
						'args'   => array( 'TRUNCATE' ),
					),
					array(
						'op' => 'flush',
					),
					array(
						'op'    => 'get',
						'key'   => 'counter',
						'force' => true,
					),
				),
				array( 'timeout_ms' => 50 ),
				'reader'
			);
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $encoding . ' flush worker stays alive under the reader snapshot' );

			$checkpoint = $this->opLine( $result['lines'], 4 );
			$this->assertNotNull( $checkpoint, $encoding . ' checkpoint probe prints its line' );
			$this->assertTrue( $checkpoint['ok'], $encoding . ' checkpoint probe does not throw on the refused checkpoint (error: ' . (string) ( $checkpoint['message'] ?? '' ) . ')' );
			$this->assertFalse(
				$checkpoint['value'],
				$encoding . ' checkpoint reports the busy-row refusal as false (raw type ' . (string) $checkpoint['type'] . ', raw value ' . (string) $checkpoint['value'] . ')'
			);
			$this->assertStringContainsString(
				'checkpoint',
				$result['stderr'],
				$encoding . ' the checkpoint refusal is logged (worker stderr carries the checkpoint log line)'
			);

			$flush = $this->opLine( $result['lines'], 5 );
			$this->assertNotNull( $flush, $encoding . ' flush prints its line' );
			$this->assertTrue( $flush['ok'], $encoding . ' flush does not throw under the reader snapshot' );
			$this->assertTrue(
				$flush['value'],
				$encoding . ' flush returns true once its DELETE has landed, checkpoint refusal notwithstanding (raw type ' . (string) $flush['type'] . ')'
			);
			$get = $this->opLine( $result['lines'], 6 );
			$this->assertNotNull( $get, $encoding . ' post-flush get prints its line' );
			$this->assertFalse( $get['value'], $encoding . ' the flush DELETE landed under the reader snapshot' );
		}
	}

	/**
	 * Batch rollback resyncs the APCu layer
	 * too. With APCu active in the worker (asserted first; the
	 * test skips loudly when the runtime has no APCu, where the
	 * the rollback resync local-resync pin is the covering leg), a
	 * RAISE(ROLLBACK) set_multiple/add_multiple batch must leave
	 * no APCu phantoms for uncommitted keys: apcu_get, non-force
	 * get and fresh force get all miss them, while a committed
	 * control batch keeps its APCu copies. The delete_multiple
	 * direction pins the safe shape: after a rolled-back delete
	 * the APCu copy is gone (cleared on the in-transaction
	 * delete) and the restored row reads back from the database.
	 */
	public function testBatchRollbackLeavesNoApcuPhantoms(): void {
		$insert_trigger = "CREATE TRIGGER batch_sentinel BEFORE INSERT ON object_cache WHEN NEW.name = 'default|sentinel' BEGIN SELECT RAISE(ROLLBACK, 'batch sentinel'); END";
		$delete_trigger = "CREATE TRIGGER batch_sentinel BEFORE DELETE ON object_cache WHEN OLD.name = 'default|dsentinel' BEGIN SELECT RAISE(ROLLBACK, 'batch sentinel'); END";
		$drop_trigger   = 'DROP TRIGGER IF EXISTS batch_sentinel';
		$apcu_params    = array( 'apcu' => true );

		foreach ( array( 'set_multiple', 'add_multiple' ) as $method ) {
			$cache  = $this->initCache( 'igbinary', array() );
			$result = $this->runOps(
				'igbinary',
				$cache['db_file'],
				array(
					array(
						'op'   => 'get_prop',
						'name' => 'apcu_active',
					),
					array(
						/* Committed control is a set_multiple in both loops:
						 * add() deliberately never populates APCu (its
						 * only-if-absent write deletes any copy), so an
						 * add_multiple control could never store one. */
						'op'   => 'set_multiple',
						'data' => array(
							'c1' => 'cv1',
							'c2' => 'cv2',
						),
					),
					array(
						'op'    => 'apcu_get',
						'key'   => 'c1',
						'group' => 'default',
					),
					array(
						'op'  => 'sql_exec',
						'sql' => $insert_trigger,
					),
					array(
						'op'   => $method,
						'data' => array(
							'k1'       => 'v1',
							'k2'       => 'v2',
							'sentinel' => 'boom',
							'k4'       => 'v4',
						),
					),
					array(
						'op'  => 'sql_exec',
						'sql' => $drop_trigger,
					),
					array(
						'op'    => 'apcu_get',
						'key'   => 'k1',
						'group' => 'default',
					),
					array(
						'op'    => 'apcu_get',
						'key'   => 'k2',
						'group' => 'default',
					),
					array(
						'op'    => 'apcu_get',
						'key'   => 'k4',
						'group' => 'default',
					),
					array(
						'op'    => 'get',
						'key'   => 'k1',
						'force' => false,
					),
					array(
						'op'    => 'get',
						'key'   => 'k1',
						'force' => true,
					),
					array(
						'op'    => 'apcu_get',
						'key'   => 'c1',
						'group' => 'default',
					),
				),
				$apcu_params
			);
			$active = $this->opLine( $result['lines'], 0 );
			if ( null === $active || true !== ( $active['value'] ?? null ) ) {
				$this->markTestSkipped( 'APCu not active in the worker runtime; the the rollback resync local-resync pin covers rollback resync without APCu (apcu_active probe: ' . (string) json_encode( $active['value'] ?? null ) . ')' );
			}
			$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), $method . ' APCu worker stays alive through the rollback' );

			$control = $this->opLine( $result['lines'], 2 );
			$this->assertNotNull( $control, $method . ' committed-control APCu probe prints its line' );
			$this->assertSame( 'cv1', $control['value'], $method . ' committed control batch stored its APCu copy in the worker' );

			$batch = $this->opLine( $result['lines'], 4 );
			$this->assertNotNull( $batch, $method . ' rolled-back batch prints its line' );
			foreach ( array( 'k1', 'k2', 'sentinel', 'k4' ) as $key ) {
				$this->assertFalse( $batch['value'][ $key ] ?? null, $method . ' reports rolled-back ' . $key . ' false (raw batch: ' . (string) json_encode( $batch['value'] ) . ')' );
			}
			foreach ( array(
				6 => 'k1',
				7 => 'k2',
				8 => 'k4',
			) as $op_index => $key ) {
				$phantom = $this->opLine( $result['lines'], $op_index );
				$this->assertNotNull( $phantom, $method . ' APCu probe for ' . $key . ' prints its line' );
				$this->assertFalse(
					$phantom['value'],
					$method . ' leaves no APCu phantom for rolled-back ' . $key . ' (raw type ' . (string) $phantom['type'] . ', raw value ' . (string) $phantom['value'] . ')'
				);
			}
			$local = $this->opLine( $result['lines'], 9 );
			$this->assertNotNull( $local, $method . ' non-force get prints its line' );
			$this->assertFalse( $local['value'], $method . ' non-force get misses rolled-back k1 through every layer' );
			$fresh = $this->opLine( $result['lines'], 10 );
			$this->assertNotNull( $fresh, $method . ' fresh get prints its line' );
			$this->assertFalse( $fresh['value'], $method . ' fresh read proves k1 never persisted' );
			$control_after = $this->opLine( $result['lines'], 11 );
			$this->assertNotNull( $control_after, $method . ' committed-control re-probe prints its line' );
			$this->assertSame( 'cv1', $control_after['value'], $method . ' committed control APCu copy survives the later rollback untouched' );
		}

		// delete_multiple direction: in-transaction APCu clears are the
		// safe side (row restored, APCu reloads from the database).
		$cache  = $this->initCache(
			'igbinary',
			array(
				array(
					'key'   => 'dk1',
					'value' => 'dv1',
					'group' => 'default',
				),
				array(
					'key'   => 'dsentinel',
					'value' => 'dboom',
					'group' => 'default',
				),
				array(
					'key'   => 'dk4',
					'value' => 'dv4',
					'group' => 'default',
				),
			)
		);
		$result = $this->runOps(
			'igbinary',
			$cache['db_file'],
			array(
				array(
					'op'   => 'get_prop',
					'name' => 'apcu_active',
				),
				array(
					'op'    => 'get',
					'key'   => 'dk1',
					'force' => true,
				),
				array(
					'op'  => 'sql_exec',
					'sql' => $delete_trigger,
				),
				array(
					'op'   => 'delete_multiple',
					'keys' => array( 'dk1', 'dsentinel', 'dk4' ),
				),
				array(
					'op'  => 'sql_exec',
					'sql' => $drop_trigger,
				),
				array(
					'op'    => 'apcu_get',
					'key'   => 'dk1',
					'group' => 'default',
				),
				array(
					'op'    => 'get',
					'key'   => 'dk1',
					'force' => false,
				),
				array(
					'op'    => 'get',
					'key'   => 'dk4',
					'force' => true,
				),
			),
			$apcu_params
		);
		$active = $this->opLine( $result['lines'], 0 );
		if ( null === $active || true !== ( $active['value'] ?? null ) ) {
			$this->markTestSkipped( 'APCu not active in the worker runtime; the the rollback resync local-resync pin covers rollback resync without APCu (apcu_active probe: ' . (string) json_encode( $active['value'] ?? null ) . ')' );
		}
		$this->assertNotNull( $this->findEvent( $result['lines'], 'done' ), 'delete_multiple APCu worker stays alive through the rollback' );
		$batch = $this->opLine( $result['lines'], 3 );
		$this->assertNotNull( $batch, 'delete_multiple prints its batch line' );
		foreach ( array( 'dk1', 'dsentinel', 'dk4' ) as $key ) {
			$this->assertFalse( $batch['value'][ $key ] ?? null, 'delete_multiple reports rolled-back ' . $key . ' false (raw batch: ' . (string) json_encode( $batch['value'] ) . ')' );
		}
		$phantom = $this->opLine( $result['lines'], 5 );
		$this->assertNotNull( $phantom, 'delete_multiple APCu probe prints its line' );
		$this->assertFalse( $phantom['value'], 'rolled-back delete leaves no APCu copy for dk1 (raw value ' . (string) $phantom['value'] . ')' );
		$restored = $this->opLine( $result['lines'], 6 );
		$this->assertNotNull( $restored, 'delete_multiple restored-row get prints its line' );
		$this->assertSame( 'dv1', $restored['value'], 'restored dk1 reads back through the database after its APCu copy was cleared in-transaction' );
		$fresh_dk4 = $this->opLine( $result['lines'], 7 );
		$this->assertNotNull( $fresh_dk4, 'delete_multiple fresh dk4 get prints its line' );
		$this->assertSame( 'dv4', $fresh_dk4['value'], 'post-sentinel dk4 was never deleted' );
	}

}
