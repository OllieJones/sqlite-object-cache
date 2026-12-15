<?php
/**
 * Subprocess worker for the SQLite object-cache drop-in unit tests
 * . Each invocation is a fresh PHP process that loads
 * the tracked drop-in asset directly, so barrier, lock-held, and
 * fresh-process read-back legs never pollute the PHPUnit process
 * with drop-in constants or classes.
 *
 * Usage: php SqliteObjectCacheWorker.php <mode> <dropin> <db-file> <encoding> <params-json>
 *
 * Modes: init, get_value, barrier_incr, run_ops, construct_probe,
 * busy_timeout_probe, hold_lock, sql_exec.
 *
 * WordPress stubs below are enumerated from the tracked drop-in
 * asset in this repo: apply_filters, is_multisite, get_current_blog_id,
 * wp_is_writable, __, wp_load_translations_early,
 * wp_suspend_cache_addition, _doing_it_wrong, _deprecated_function,
 * get_option, update_option, maybe_serialize, maybe_unserialize and
 * is_serialized. sanitize_key comes from the real core
 * wp-includes/formatting.php when present (the file the unit
 * bootstrap contract endorses loading for pure helpers); the
 * serialize trio stays hand-copied because core's functions.php
 * drags the locale and registry cascade the unit bootstrap
 * deliberately avoids. A worker process loads no WordPress, so
 * these definitions cannot shadow the real functions.
 *
 * @package SQLiteObjectCacheTests
 */

if ( 'cli' !== php_sapi_name() ) {
	exit( 2 );
}

$worker_mode = $argv[1] ?? '';
$dropin      = $argv[2] ?? '';
$db_file     = $argv[3] ?? '';
$encoding    = $argv[4] ?? 'igbinary';
$params      = json_decode( $argv[5] ?? '{}', true );
if ( ! is_array( $params ) ) {
	$params = array();
}

// Real core formatting helpers (sanitize_key and friends) when the
// checkout carries them; the guarded stubs below cover the rest.
$worker_abspath = dirname( __DIR__, 2 ) . '/web/wp/';
if ( file_exists( $worker_abspath . 'wp-includes/formatting.php' ) ) {
	require_once $worker_abspath . 'wp-includes/formatting.php';
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value = null ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub; fresh process loads no WordPress.
		unset( $tag );
		return $value;
	}
}
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite(): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub.
		return false;
	}
}
if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id(): int { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub.
		return 1;
	}
}
if ( ! function_exists( 'wp_is_writable' ) ) {
	function wp_is_writable( string $path ): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub.
		return is_writable( $path );
	}
}
if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub mirroring the unit bootstrap identity stub.
		unset( $domain );
		return $text;
	}
}
if ( ! function_exists( 'wp_load_translations_early' ) ) {
	function wp_load_translations_early(): void { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub.
	}
}
if ( ! function_exists( 'wp_suspend_cache_addition' ) ) {
	function wp_suspend_cache_addition( ?bool $suspend = null ): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub mirroring core semantics.
		static $suspended = false;
		$previous         = $suspended;
		if ( null !== $suspend ) {
			$suspended = $suspend;
		}
		if ( func_num_args() === 0 ) {
			return $suspended;
		}
		return $previous;
	}
}
if ( ! function_exists( '_doing_it_wrong' ) ) {
	function _doing_it_wrong( $fn_name, $message, $version ): void { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub.
		unset( $fn_name, $message, $version );
	}
}
if ( ! function_exists( '_deprecated_function' ) ) {
	function _deprecated_function( $fn_name, $version, $replacement = null ): void { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub.
		unset( $fn_name, $version, $replacement );
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default_value = false ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub: every option reads as absent.
		unset( $name );
		return $default_value;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub.
		unset( $name, $value, $autoload );
		return true;
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ): string { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub approximating core sanitize_key for group names.
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) ?? '';
	}
}
if ( ! function_exists( 'is_serialized' ) ) {
	function is_serialized( $data, bool $strict = true ): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub.
		if ( ! is_string( $data ) ) {
			return false;
		}
		$data = trim( $data );
		if ( 'N;' === $data ) {
			return true;
		}
		if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
			return false;
		}
		if ( $strict ) {
			$lastc = substr( $data, -1 );
			if ( ';' !== $lastc && '}' !== $lastc ) {
				return false;
			}
		}
		$token = $data[0];
		switch ( $token ) {
			case 's':
				if ( $strict ) {
					if ( '"' !== substr( $data, -2, 1 ) ) {
						return false;
					}
				}
				// Fall through.
			case 'a':
			case 'O':
			case 'E':
				return (bool) preg_match( "/^{$token}:[0-9]+:/s", $data );
			case 'b':
			case 'i':
			case 'd':
				$end = $strict ? '$' : '';
				return (bool) preg_match( "/^{$token}:[0-9E+-.]+;{$end}/", $data );
		}
		return false;
	}
}
if ( ! function_exists( 'maybe_serialize' ) ) {
	function maybe_serialize( $data ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub mirroring core maybe_serialize.
		if ( is_array( $data ) || is_object( $data ) ) {
			return serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Worker stub mirroring core maybe_serialize.
		}
		if ( is_serialized( $data, false ) ) {
			return serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Worker stub mirroring core maybe_serialize.
		}
		return $data;
	}
}
if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $data ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Worker stub mirroring core maybe_unserialize.
		if ( is_serialized( $data ) ) {
			return @unserialize( trim( (string) $data ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Core maybe_unserialize silences the same way.
		}
		return $data;
	}
}

if ( 'hold_lock' === $worker_mode ) {
	// Hold BEGIN IMMEDIATE (or EXCLUSIVE) on the cache file until
	// the release file appears, then exit and release the lock.
	$hold_db = new SQLite3( $db_file );
	$hold_db->enableExceptions( true );
	$hold_db->busyTimeout( 10000 );
	if ( 'reader' === strtolower( (string) ( $params['lock'] ?? '' ) ) ) {
		// Hold a WAL read snapshot: writers can still write, but a
		// TRUNCATE checkpoint cannot reset the WAL under this reader.
		$hold_db->exec( 'BEGIN' );
		$hold_db->querySingle( 'SELECT COUNT(*) FROM object_cache' );
		file_put_contents( $params['ready_file'], '1' );
		$deadline = microtime( true ) + 120;
		while ( microtime( true ) < $deadline && ! file_exists( $params['release_file'] ) ) {
			usleep( 20000 );
		}
		$hold_db->close();
		exit( 0 );
	}
	$hold_exclusive = 'exclusive' === strtolower( (string) ( $params['lock'] ?? 'immediate' ) );
	$hold_db->exec( $hold_exclusive ? 'BEGIN EXCLUSIVE' : 'BEGIN IMMEDIATE' );
	if ( $hold_exclusive ) {
		// In rollback-journal modes the exclusive file lock is only taken
		// once the transaction writes; a no-op rewrite of the cache rows
		// forces it. Guarded for a fresh empty file with no table yet.
		try {
			$hold_db->exec( 'UPDATE object_cache SET value = value' );
		} catch ( Throwable $ignored ) {
			unset( $ignored );
		}
	}
	file_put_contents( $params['ready_file'], '1' );
	$deadline = microtime( true ) + 120;
	while ( microtime( true ) < $deadline && ! file_exists( $params['release_file'] ) ) {
		usleep( 20000 );
	}
	$hold_db->close();
	exit( 0 );
}

$worker_root = dirname( __DIR__, 2 );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $worker_root . '/web/wp/' );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'DB_HOST' ) ) {
	define( 'DB_HOST', 'localhost' );
}
if ( ! defined( 'DB_USER' ) ) {
	define( 'DB_USER', 'worker' );
}
if ( ! defined( 'DB_NAME' ) ) {
	define( 'DB_NAME', 'worker' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'worker-key' );
}
if ( ! defined( 'AUTH_SALT' ) ) {
	define( 'AUTH_SALT', 'worker-salt' );
}
if ( ! defined( 'WP_SQLITE_OBJECT_CACHE_DB_FILE' ) ) {
	define( 'WP_SQLITE_OBJECT_CACHE_DB_FILE', $db_file );
}
if ( 'serialize' === $encoding && ! defined( 'WP_SQLITE_OBJECT_CACHE_SERIALIZE' ) ) {
	define( 'WP_SQLITE_OBJECT_CACHE_SERIALIZE', true );
}
if ( isset( $params['timeout_ms'] ) && ! defined( 'WP_SQLITE_OBJECT_CACHE_TIMEOUT' ) ) {
	define( 'WP_SQLITE_OBJECT_CACHE_TIMEOUT', (int) $params['timeout_ms'] );
}
if ( isset( $params['busy_timeout_ms'] ) && ! defined( 'WP_SQLITE_OBJECT_CACHE_BUSY_TIMEOUT' ) ) {
	define( 'WP_SQLITE_OBJECT_CACHE_BUSY_TIMEOUT', (int) $params['busy_timeout_ms'] );
}
if ( ! empty( $params['selective_flush'] ) && ! defined( 'WP_SQLITE_OBJECT_CACHE_SELECTIVE_FLUSH' ) ) {
	define( 'WP_SQLITE_OBJECT_CACHE_SELECTIVE_FLUSH', true );
}
if ( ! empty( $params['apcu'] ) && ! defined( 'WP_SQLITE_OBJECT_CACHE_APCU' ) ) {
	define( 'WP_SQLITE_OBJECT_CACHE_APCU', true );
}
if ( isset( $params['journal_mode'] ) && ! defined( 'WP_SQLITE_OBJECT_CACHE_JOURNAL_MODE' ) ) {
	define( 'WP_SQLITE_OBJECT_CACHE_JOURNAL_MODE', (string) $params['journal_mode'] );
}

require_once $dropin;

/**
 * Export a value for JSON lines with its raw type.
 *
 * @param mixed $value Value to export.
 * @return array<string,mixed>
 */
function worker_export( $value ): array {
	$type = gettype( $value );
	if ( is_int( $value ) || is_float( $value ) || is_string( $value ) || is_bool( $value ) || null === $value ) {
		return array(
			'type'  => $type,
			'value' => $value,
		);
	}
	if ( is_array( $value ) ) {
		$clean = array();
		foreach ( $value as $k => $v ) {
			$clean[ $k ] = is_scalar( $v ) || null === $v ? $v : (string) gettype( $v );
		}
		return array(
			'type'  => $type,
			'value' => $clean,
		);
	}
	return array(
		'type'  => $type,
		'value' => (string) $value,
	);
}

/**
 * Print one JSON result line.
 *
 * @param array<string,mixed> $line Line to print.
 */
function worker_print( array $line ): void {
	echo json_encode( $line ) . "\n";
	flush();
}

try {
	$cache = new WP_Object_Cache();
} catch ( Throwable $ex ) {
	worker_print(
		array(
			'event'   => 'construct_error',
			'class'   => get_class( $ex ),
			'message' => substr( $ex->getMessage(), 0, 400 ),
		)
	);
	exit( 3 );
}

if ( isset( $params['retry_time_ms'] ) ) {
	$cache->retry_time_us = (int) $params['retry_time_ms'] * 1000;
}
if ( isset( $params['retries'] ) ) {
	$cache->retries = (int) $params['retries'];
}

switch ( $worker_mode ) {
	case 'init':
		$cache->flush();
		foreach ( (array) ( $params['seed'] ?? array() ) as $row ) {
			$cache->set( $row['key'], $row['value'], $row['group'] ?? 'default', (int) ( $row['expire'] ?? 0 ) );
		}
		worker_print(
			array(
				'event'       => 'init',
				'sqlite_path' => $cache->sqlite_path,
			)
		);
		exit( 0 );

	case 'get_value':
		$found = null;
		$value = $cache->get( $params['key'], $params['group'] ?? 'default', (bool) ( $params['force'] ?? true ), $found );
		worker_print(
			array(
				'event' => 'get',
				'found' => $found,
			) + worker_export( $value )
		);
		exit( 0 );

	case 'busy_timeout_probe':
		$pragma = $cache->sqlite->querySingle( 'PRAGMA busy_timeout' );
		worker_print(
			array(
				'event' => 'busy_timeout',
				'value' => $pragma,
				'type'  => gettype( $pragma ),
			)
		);
		exit( 0 );

	case 'construct_probe':
		$retry_prop      = property_exists( $cache, 'retry_time_us' ) ? 'retry_time_us' : 'retry_time';
		$retry_reflect   = new ReflectionProperty( $cache, $retry_prop );
		$retry_reflect->setAccessible( true );
		worker_print(
			array(
				'event'         => 'constructed',
				'sqlite_path'   => $cache->sqlite_path,
				'retry_time_us' => $retry_reflect->getValue( $cache ),
			)
		);
		exit( 0 );

	case 'barrier_incr':
		// Load the counter into this process, signal readiness,
		// wait for all parties, then increment.
		$cache->get( $params['key'], $params['group'] ?? 'default', true );
		file_put_contents( $params['ready_dir'] . '/' . (int) $params['index'] . '.ready', '1' );
		$deadline = microtime( true ) + 30;
		while ( microtime( true ) < $deadline ) {
			$count = 0;
			foreach ( (array) glob( $params['ready_dir'] . '/*.ready' ) as $ready ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_glob -- Barrier polling in a subprocess worker.
				unset( $ready );
				++$count;
			}
			if ( $count >= (int) $params['parties'] ) {
				break;
			}
			usleep( 20000 );
		}
		$ok      = 0;
		$failed  = 0;
		$results = array();
		for ( $i = 0; $i < (int) $params['increments']; ++$i ) {
			$r         = $cache->incr( $params['key'], 1, $params['group'] ?? 'default' );
			$results[] = worker_export( $r );
			if ( false === $r ) {
				++$failed;
			} else {
				++$ok;
			}
		}
		worker_print(
			array(
				'event'  => 'barrier_done',
				'ok'     => $ok,
				'failed' => $failed,
				'last'   => end( $results ),
			)
		);
		exit( 0 );

	case 'sql_exec':
		$cache->sqlite->exec( (string) $params['sql'] );
		worker_print( array( 'event' => 'sql_done' ) );
		exit( 0 );

	case 'run_ops':
		foreach ( (array) ( $params['ops'] ?? array() ) as $index => $op ) {
			$op_name = (string) ( $op['op'] ?? '' );
			try {
				switch ( $op_name ) {
					case 'set':
						$result = $cache->set( $op['key'], $op['value'] ?? null, $op['group'] ?? 'default', (int) ( $op['expire'] ?? 0 ) );
						break;
					case 'get':
						$result = $cache->get( $op['key'], $op['group'] ?? 'default', (bool) ( $op['force'] ?? false ) );
						break;
					case 'add':
						$result = $cache->add( $op['key'], $op['value'] ?? null, $op['group'] ?? 'default', (int) ( $op['expire'] ?? 0 ) );
						break;
					case 'delete':
						$result = $cache->delete( $op['key'], $op['group'] ?? 'default' );
						break;
					case 'incr':
						$result = $cache->incr( $op['key'], (int) ( $op['offset'] ?? 1 ), $op['group'] ?? 'default' );
						break;
					case 'decr':
						$result = $cache->decr( $op['key'], (int) ( $op['offset'] ?? 1 ), $op['group'] ?? 'default' );
						break;
					case 'set_multiple':
						$data   = (array) ( $op['data'] ?? array() );
						$result = $cache->set_multiple( $data, $op['group'] ?? 'default', (int) ( $op['expire'] ?? 0 ) );
						break;
					case 'add_multiple':
						$data   = (array) ( $op['data'] ?? array() );
						$result = $cache->add_multiple( $data, $op['group'] ?? 'default', (int) ( $op['expire'] ?? 0 ) );
						break;
					case 'delete_multiple':
						$result = $cache->delete_multiple( (array) ( $op['keys'] ?? array() ), $op['group'] ?? 'default' );
						break;
					case 'get_multiple':
						$result = $cache->get_multiple( (array) ( $op['keys'] ?? array() ), $op['group'] ?? 'default', (bool) ( $op['force'] ?? false ) );
						break;
					case 'flush':
						$result = $cache->flush( (bool) ( $op['vacuum'] ?? false ) );
						break;
					case 'flush_group':
						$result = $cache->flush_group( (string) $op['group'] );
						break;
					case 'set_flag':
						$result = $cache->set_flag( (string) ( $op['name'] ?? 'insert' ) );
						break;
					case 'clear_flag':
						$result = $cache->clear_flag( (string) ( $op['name'] ?? 'insert' ) );
						break;
					case 'vacuum':
						$result = $cache->vacuum();
						break;
					case 'close':
						$result = $cache->close();
						break;
					case 'set_prop':
						$cache->{$op['name']} = $op['value'] ?? null;
						$result               = true;
						break;
					case 'get_prop':
						$result = $cache->{$op['name']};
						break;
					case 'sql_exec':
						$cache->sqlite->exec( (string) $op['sql'] );
						$result = true;
						break;
					case 'expire_at_start':
						$start   = (int) $cache->start_time;
						$keypart = (string) $op['key'];
						if ( ctype_digit( $keypart ) ) {
							$keypart = "\x1f" . str_pad( $keypart, 7, '0', STR_PAD_LEFT );
						}
						$name = $op['group'] . '|' . $keypart;
						$stmt = $cache->sqlite->prepare( 'UPDATE object_cache SET expires = :exp WHERE name = :name' );
						$stmt->bindValue( ':exp', $start, SQLITE3_INTEGER );
						$stmt->bindValue( ':name', $name, SQLITE3_TEXT );
						$res = $stmt->execute();
						$res->finalize();
						$result = true;
						break;
					case 'signal_file':
						file_put_contents( (string) $op['path'], '1' );
						$result = true;
						break;
					case 'wait_file':
						$wait_deadline = microtime( true ) + (float) ( $op['timeout_s'] ?? 30 );
						while ( microtime( true ) < $wait_deadline && ! file_exists( (string) $op['path'] ) ) {
							usleep( 20000 );
						}
						$result = file_exists( (string) $op['path'] );
						break;
					case 'expires_value':
						$exp_stmt = $cache->sqlite->prepare( 'SELECT expires FROM object_cache WHERE name = :name' );
						$exp_stmt->bindValue( ':name', ( $op['group'] ?? 'default' ) . '|' . $op['key'], SQLITE3_TEXT );
						$exp_res = $exp_stmt->execute();
						$exp_row = $exp_res->fetchArray( SQLITE3_NUM );
						$exp_res->finalize();
						$result = false === $exp_row ? null : $exp_row[0];
						break;
					case 'apcu_get':
						$apcu_key = $cache->apcusalt . ( $op['group'] ?? 'default' ) . '|' . $op['key'];
						$result   = apcu_fetch( $apcu_key, $apcu_found );
						if ( ! $apcu_found ) {
							$result = false;
						}
						break;
					case 'call_method':
						$method_caller = Closure::bind(
							function ( $method, $args ) {
								return $this->{$method}( ...$args ); // phpcs:ignore PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundOutsideClass -- Bound to the cache object above; maintenance readers are the seam under test.
							},
							$cache,
							$cache
						);
						$called        = $method_caller( (string) $op['method'], (array) ( $op['args'] ?? array() ) );
						if ( $called instanceof SQLite3Result ) {
							$called->finalize();
							$result = true;
						} elseif ( $called instanceof Traversable ) {
							$count = 0;
							foreach ( $called as $ignored_row ) {
								unset( $ignored_row );
								++$count;
							}
							$result = $count;
						} else {
							$result = $called;
						}
						break;
					case 'call_expiry':
						$expiry_reader = Closure::bind(
							function ( $name ) {
								return $this->get_expiration_by_name( $name ); // phpcs:ignore PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundOutsideClass -- Bound to the cache object below; the private expiration reader is the seam under test.
							},
							$cache,
							$cache
						);
						$result        = $expiry_reader( ( $op['group'] ?? 'default' ) . '|' . $op['key'] );
						break;
					case 'typeof_value':
						$type_stmt = $cache->sqlite->prepare( 'SELECT typeof(value) FROM object_cache WHERE name = :name' );
						$type_stmt->bindValue( ':name', ( $op['group'] ?? 'default' ) . '|' . $op['key'], SQLITE3_TEXT );
						$type_res = $type_stmt->execute();
						$row      = $type_res->fetchArray( SQLITE3_NUM );
						$type_res->finalize();
						$result = false === $row ? null : $row[0];
						break;
					default:
						$result = null;
				}
				worker_print(
					array(
						'index' => $index,
						'op'    => $op_name,
						'ok'    => true,
					) + worker_export( $result )
				);
			} catch ( Throwable $ex ) {
				worker_print(
					array(
						'index'   => $index,
						'op'      => $op_name,
						'ok'      => false,
						'class'   => get_class( $ex ),
						'message' => substr( $ex->getMessage(), 0, 400 ),
					)
				);
			}
		}
		worker_print( array( 'event' => 'done' ) );
		exit( 0 );

	default:
		worker_print(
			array(
				'event' => 'unknown_mode',
				'mode'  => $worker_mode,
			)
		);
		exit( 2 );
}
