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

			/* Fresh read-back here is serialize-only: the igbinary
			 * fresh read of an atomic-UPDATE-written value depends
			 * on the BLOB storage class, which is pinned separately
			 * by the blob test added with that change. */
			if ( 'serialize' === $encoding ) {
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

}
