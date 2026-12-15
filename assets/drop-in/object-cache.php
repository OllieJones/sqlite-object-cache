<?php
/**
 * Plugin Name: SQLite Object Cache (Drop-in)
 * Version: 1.7.0
 * Note: This Version number must match the one in SQLite_Object_Cache::_construct.
 * Plugin URI: https://wordpress.org/plugins/sqlite-object-cache/
 * Description: A persistent object cache backend powered by SQLite3.
 * Author:  Oliver Jones
 * Author URI: https://plumislandmedia.net
 * License: GPLv2+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP: 5.6
 * Tested up to: 7.2
 * Stable tag: 1.7.0
 *
 * NOTE: This uses the file .../wp-content/.ht.object-cache.<token>.sqlite
 * and the associated files ending in -shm and -wal to hold cached data.
 * The token comes from AUTH_KEY and AUTH_SALT in wp-config.php, so nobody
 * who lacks them can guess these names. They also start with .ht. because
 * many web servers block requests for files with that prefix. Use the UNIX
 * ls -a command to see these files from your command line.
 *
 * Some config settings control this.
 * WP_SQLITE_OBJECT_CACHE_APCU, if true, enables cache acceleration with APCu RAM. This setting can be updated from the plugin's Settings page.
 * WP_SQLITE_OBJECT_CACHE_DB_FILE, if defined, is the cache file path.
 *      /var/tmp/cache.sqlite puts the cache file outside the document root.
 * WP_CACHE_KEY_SALT, if present, is used as part of the cache file name, and as a seed the for APCu key prefixes.
 * WP_SQLITE_OBJECT_CACHE_TIMEOUT is the SQLite timeout in place of 5000 milliseconds.
 * WP_SQLITE_OBJECT_CACHE_BUSY_TIMEOUT is the SQLite busy timeout in milliseconds, set at connection open
 *      in place of 5000 milliseconds. When it is not defined, WP_SQLITE_OBJECT_CACHE_TIMEOUT governs,
 *      so existing configurations keep their current waiting behaviour.
 * WP_SQLITE_OBJECT_CACHE_SERIALIZE, if true, requires the use of php serialize, disabling igbinary.
 * WP_SQLITE_OBJECT_CACHE_JOURNAL_MODE is the SQLite journal mode in place of 'WAL'.
 *   It can be DELETE | TRUNCATE | PERSIST | MEMORY | WAL. See https://www.sqlite.org/pragma.html#pragma_journal_mode.
 * WP_SQLITE_OBJECT_CACHE_INTKEY_LENGTH is the number of digits for optimizing consecutive integer cache keys, default 6.
 * WP_SQLITE_OBJECT_CACHE_INTKEY_ERODE_GAPS allows fewer SQL statements but can retrieve extra items, default 2.
 * WP_SQLITE_OBJECT_CACHE_MMAP_SIZE sets SQLite's mmap_size in MiB. Default 0: disabled.
 * WP_SQLITE_OBJECT_CACHE_CHECKPOINT_FREQ. How often, probabilistically, to force checkpointing SQLite3. Make this number smaller on busy sites if your WAL file gets too long. Default 5000.
 *
 * Credit: Till Krüss's https://wordpress.org/plugins/redis-cache/ plugin. Thanks, Till!
 *
 * @package SQLiteCache
 */

/**  @noinspection SqlDialectInspection */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( defined( 'WP_SQLITE_OBJECT_CACHE_DISABLED' ) && WP_SQLITE_OBJECT_CACHE_DISABLED ) {
    return;
}

/**
 * hrtime polyfill if needed, pre php 7.3.
 */
if ( ! function_exists( 'hrtime' ) ) {
    function hrtime( $as_float = false ) {
        if ( $as_float ) {
            return microtime( true ) * 1000;
        }
        $result    = microtime( false );
        $result[1] = 1000 * $result [1];
        return $result;
    }
}

/**
 * Object Cache API: WP_Object_Cache class, reworked for SQLite3 drop-in.
 *
 * NOTE WELL: SQL in this file is not for use with $wpdb, but for SQLite3.
 *
 * @package WordPress
 * @subpackage Cache
 * @since 5.4.0
 */

/**
 * Core class that implements an object cache.
 *
 * The WordPress Object Cache is used to save on trips to the database. The
 * Object Cache stores cache data to memory and makes the cache
 * contents available by using a key, which is used to name and later retrieve
 * the cache contents.
 *
 * This module is a drop-in, placed in the WP_CONTENT folder, implementing
 * the WordPress Object Cache class, while using SQLite3 for persistent storage.
 *
 * @since 0.1.0
 */
class WP_Object_Cache {
    const OBJECT_STATS_TABLE = 'object_stats';
    const OBJECT_CACHE_TABLE = 'object_cache';
    const OBJECT_FLAGS_TABLE = 'object_flags';
    const NOEXPIRE_TIMESTAMP_OFFSET = 500000000000;
    const INTKEY_LENGTH = 6;
    const MMAP_SIZE = 0.0;
    const INTKEY_ERODE_GAPS = 2;
    const INTKEY_SENTINEL = "\x1f"; /* Only one character allowed here. */
    const SQLITE_TIMEOUT = 5000;
    const SQLITE_BUSY_TIMEOUT = 5000;
    /* SQLite result codes the busy/corruption classifiers match on. */
    const SQLITE_BUSY = 5;
    const SQLITE_LOCKED = 6;
    const SQLITE_CORRUPT = 11;
    const SQLITE_NOTADB = 26;
    const SQLITE_FILENAME = '.ht.object-cache.sqlite';
    const JOURNAL_MODE = 'WAL';  /* or 'MEMORY' */
    const TRANSACTION_SIZE_LIMIT = 64;
    const CHECKPOINT_FREQ = 2000;

    private $dropin_version = '1.7.0';
    /** @var bool True if a transaction is active. */
    private $transaction_active = false;
    /** Path to SQLite file.  @var string */
    public $sqlite_path;

    /**
     * @var string|null Version of SQLite3 software in use.
     */
    private $sqlite_version;

    /**
     * @var int Checkpoint frequency. Probabilistic.
     */
    private $checkpoint_freq;

    /**
     * SQLite's journal mode.
     *
     * Avoid the OFF journal mode, especially in pre-3.24 versions of SQLite.
     *
     * @see https://www.sqlite.org/pragma.html#pragma_journal_mode
     *
     * @var string  MEMORY, WAL, DELETE, TRUNCATE, PERSIST, OFF
     */
    private $sqlite_journal_mode;
    /**
     * Timeout waiting for transaction completion.
     *
     * @var int
     */
    private $sqlite_timeout;
    /**
     * Busy timeout in milliseconds, applied at connection open.
     *
     * @var int
     */
    private $sqlite_busy_timeout;
    /**
     * The amount of times the cache data was already stored in the cache.
     *
     * @since 2.5.0
     * @var int
     */
    public $cache_hits = 0;
    /**
     * Amount of times the cache did not have the request in cache.
     *
     * @since 2.0.0
     * @var int
     */
    public $cache_misses = 0;
    /**
     * The amount of times the cache data was already stored in the persistent cache.
     *
     * @since 2.5.0
     * @var int
     */
    public $persistent_hits = 0;
    /**
     * Amount of times the cache did not have the request in persistent cache.
     *
     * @since 2.0.0
     * @var int
     */
    public $persistent_misses = 0;
    /**
     * Amount of times the apcu cache had the item.
     *
     * @since 2.0.0
     * @var int
     */
    public $apcu_hits = 0;
    /**
     * Amount of times the apcu cache did not have the item.
     *
     * @since 2.0.0
     * @var int
     */
    public $apcu_misses = 0;
    /**
     * The blog prefix to prepend to keys in non-global groups.
     *
     * @since 3.5.0
     * @var string For multisite, n:, For single site, empty.
     */
    public $blog_prefix;
    /**
     * List of groups that will not be flushed.
     *
     * @var array
     */
    public $unflushable_groups = array();
    /**
     * List of groups not saved to cache.
     *
     * @var array
     */
    public $ignored_groups = array(
        'counts',
        'plugins',
        'themes',
    );
    /**
     * List of groups and their types.
     *
     * @var array
     */
    public $group_type = array();
    /**
     * Prefix used for global groups.
     *
     * @var string
     */
    public $global_prefix = '';
    /**
     * List of global groups.
     *
     * @var array
     */
    protected $global_groups = array(
        'blog-details',
        'blog-id-cache',
        'blog-lookup',
        'global-posts',
        'networks',
        'rss',
        'sites',
        'site-details',
        'site-lookup',
        'site-options',
        'site-transient',
        'users',
        'useremail',
        'userlogins',
        'usermeta',
        'user_meta',
        'userslugs',
    );

    /**
     * @var array One-level associative array $name=>$value
     */
    private $cache = array();
    /**
     * Holds the value of is_multisite().
     *
     * @since 3.5.0
     * @var bool
     */
    private $multisite;

    /**
     * Prepared statement to get one cache element.
     *
     * @var SQLite3Stmt SELECT statement.
     */
    private $getone_stmt;

    /**
     * Prepared statement to get a range of cache elements, for get_multiple.
     *
     * @var SQLite3Stmt SELECT statement.
     */
    private $getrange_stmt;

    /**
     * Prepared statement to delete one cache element.
     *
     * @var SQLite3Stmt DELETE statement.
     */
    private $deleteone_stmt;

    /**
     * Prepared statement to delete a group of cache elements.
     *
     * @var SQLite3Stmt
     */
    private $deletegroup_stmt;

    /**
     * Prepared statement to upsert one cache element.
     *
     * @var SQLite3Stmt
     */
    private $upsertone_stmt;

    /**
     * Prepared statement to insert one cache element.
     *
     * @var SQLite3Stmt
     */
    private $insertone_stmt;

    /**
     * Prepared statement to update one cache element.
     *
     * @var SQLite3Stmt
     */
    private $updateone_stmt;

    /**
     * Prepared statement to insert one cache element only if no live element has its name.
     *
     * @var SQLite3Stmt
     */
    private $addone_stmt;

    /**
     * Prepared statement to increment or decrement one cache element in a single
     * atomic UPDATE statement.
     *
     * @var SQLite3Stmt|null
     */
    private $incr_stmt;

    /**
     * The new value computed by the most recent incr SQL function call on this
     * connection, and whether it was called at all. Reset by incr() before each
     * statement execution.
     *
     * @var int|float|null
     */
    private $incr_callback_value;
    private $incr_callback_seen = false;

    /**
     * Prepared statement to clear a flagt.
     *
     * @var SQLite3Stmt
     */
    private $clearflag_stmt;

    /**
     * Prepared statement to set a flagt.
     *
     * @var SQLite3Stmt
     */
    private $setflag_stmt;

    /**
     * Associative array of items we know ARE NOT in SQLite.
     *
     * When a name is not in this array it means we don't know if it is in SQLite or not.
     *
     * @var array Keys are cached item names. Values are true.
     */
    private $not_in_persistent_cache = array();
    /**
     * Cache table name.
     *
     * @var string  Usually 'object_cache'.
     */
    private $cache_table_name;
    /**
     * Flags table name.
     *
     * @var string  Usually 'object_flags'.
     */
    private $flags_table_name;
    /**
     * Flag for availability of igbinary serialization extension.
     * This will be false if igbinary is not available or if WP_SQLITE_OBJECT_CACHE_SERIALIZE is true.
     *
     * @var bool true if it is available.
     */
    private $has_igbinary;
    /**
     * The expiration time of non-expiring cache entries has this added to the timestamp.
     *
     * This is a sentinel value, marking a non-expiring cache entry AND
     * recording when it was inserted or updated.
     * It allows a least-recently-changed cache-entry purging strategy.
     *
     * If we wanted a least-recently-used purge, we would need to
     * update each cache item's row whenever we accessed it. That
     * would cost more than it's worth.
     *
     * @var int a large number of seconds, much larger than 2**32
     */
    private $noexpire_timestamp_offset;
    /**
     *  The starting time of the request, from time().
     *
     * @var
     */
    private $start_time;
    /**
     *  The starting time of the request, from hrtime().
     *
     * @var
     */
    private $start_hrtime;
    /**
     * An array of overall get times, excluding RAM cache.
     *
     * @var array
     */
    private $get_times = array();
    /**
     * An array of elapsed times for each cache-retrieval operation.
     *
     * @var array[float]
     */
    private $select_times = array();
    /**
     * An array of elapsed times for each cache-insertion / update operation.
     *
     * @var array[float]
     */
    private $insert_times = array();
    /**
     * An array of elapsed times for each single-row cache deletion operation.
     *
     * @var array[float]
     */
    private $delete_times = array();

    /**
     * The times for individual checkpoint -- PRAGMA wal_checkpoint(RESTART) -- times
     *
     * @var array
     */
    private $checkpoint_times = array();
    /**
     * The times for individual get_multiple operations.
     *
     * @var array[float]
     */
    private $get_multiple_times = array();
    /**
     * The times for apcu_store operations.
     *
     * @var array
     */
    private $apcu_fetch_hit_times = array();
    /**
     * The times for apcu_store operations.
     *
     * @var array
     */
    private $apcu_fetch_miss_times = array();
    /**
     * The times for apcu_store operations.
     *
     * @var array
     */
    private $apcu_store_times = array();

    /**
     * The humber of keys for individual get_multiple operations.
     *
     * @var array[int]
     */
    private $get_multiple_keys = array();
    /**
     * The time it took to open the db.
     *
     * @var float
     */
    private $open_time;

    /**
     * Monitoring options for the SQLite cache.
     *
     * Options in array [
     *    'capture' => (bool)
     *    'resolution' => how often in seconds (float)
     *    'lifetime' => how long until entries expire in seconds (int)
     *    'verbose'  => (bool) capture extra stuff.
     *  ]
     *
     * @var array $options Option list.
     */
    private $monitoring_options;

    /**
     * Recursion count.
     *
     * @var int Recursion in the get command.
     */
    private $get_depth = 31;
    /**
     * Database object.
     *
     * @var SQLite3 instance.
     */
    private $sqlite;
    /**
     * @var int The max number of digits in optimized integer cache keys.
     *
     * Longer integers than this are treated as text.
     */
    private $intkey_length;
    /**
     * @var int The maximum value of integer keys before we handle them as strings.
     *
     * Longer integers than this are treated as text.
     */
    private $intkey_max;
    /**
     * @var int Erode gaps in consecutive runs of integers by this amount.
     *
     * This makes for fewer SQL queries at the cost of some extra retrieved items.
     */
    private $erode_gaps;

    /**
     * @var int mmap_size setting for SQLite. Zero to disable.
     */
    private $mmap_size = 0;
    /**
     *  The APCu cache is active in this request
     *
     * @var bool
     */
    private $apcu_active = false;
    /**
     *  The APCu cache is active in this site, but not in this request.
     *
     *  This happens for wp-cli programs.
     *
     * @var bool
     */
    private $apcu_supported = false;
    /**
     * @var string The currently-in-use file prefix.
     */
    public $salt;
    /**
     * @var string The APCu prefix, ending with '|'.
     */
    public $apcusalt;
    /**
     * @var bool  The most recent BEGIN was IMMEDIATE.
     */
    private $begin_immmediate = false;
    /**
     * @var bool A write failed non-busy while a batch transaction was active,
     *           which is how a rolled-back transaction surfaces (the batch
     *           itself was rolled back under the failed statement).
     */
    private $batch_rolled_back = false;
    /**
     * @var int Number of times to retry a blocked operation.
     */
    private $retries = 6;
    /**
     * @var int Starting delay time before retrying, in microseconds. Doubles every retry.
     */
    private $retry_time_us = 64000;
    /**
     * Constructor for SQLite Object Cache.
     *
     * @since 2.0.8
     */
    public function __construct() {
        $this->start_hrtime = hrtime( true );
        $this->start_time   = time();
        global $table_prefix;
        $this->cache_group_types();

        /* The environment. */
        $apc                  = defined( 'WP_SQLITE_OBJECT_CACHE_APCU' ) && WP_SQLITE_OBJECT_CACHE_APCU;
        $cli                  = defined( 'WP_CLI' ) && WP_CLI;
        $this->apcu_active    = $apc && function_exists( 'apcu_enabled' ) && apcu_enabled() && ! $cli;
        $this->apcu_supported = $apc && $cli;

        $force_serialize    = defined( 'WP_SQLITE_OBJECT_CACHE_SERIALIZE' ) && WP_SQLITE_OBJECT_CACHE_SERIALIZE;
        $this->has_igbinary = function_exists( 'igbinary_serialize' ) && ! $force_serialize;
        $this->salt = defined( 'WP_SQLITE_OBJECT_CACHE_SALT' )
        ? WP_SQLITE_OBJECT_CACHE_SALT
        : ( defined( 'WP_CACHE_KEY_SALT' )
        ? $this->get_filesafe_string( WP_CACHE_KEY_SALT )
        : $this->get_filesafe_hash( $table_prefix . DB_HOST . DB_USER . DB_NAME . AUTH_KEY . AUTH_SALT, 12 )
        );
        $this->apcusalt = defined( 'WP_SQLITE_OBJECT_CACHE_APCUSALT' )
        ? $this->get_filesafe_string( WP_SQLITE_OBJECT_CACHE_APCUSALT )
        : $this->get_filesafe_hash( $this->salt . $table_prefix . DB_HOST . DB_USER . DB_NAME, strlen( $this->salt ) );

        $this->apcusalt = $this->apcusalt . '|';
        $this->sqlite_path = $this->create_database_path();

        $this->checkpoint_freq = 4 * ( defined( 'WP_SQLITE_OBJECT_CACHE_CHECKPOINT_FREQ' )
        ? (int) WP_SQLITE_OBJECT_CACHE_CHECKPOINT_FREQ
        : self::CHECKPOINT_FREQ );

        $this->sqlite_timeout = defined( 'WP_SQLITE_OBJECT_CACHE_TIMEOUT' )
        ? WP_SQLITE_OBJECT_CACHE_TIMEOUT
        : self::SQLITE_TIMEOUT;

        /*
        A dedicated busy timeout knob, falling back to the general timeout so existing
        * WP_SQLITE_OBJECT_CACHE_TIMEOUT configurations keep their current behaviour,
        * and to the class constant when neither WordPress constant is defined. */
        $this->sqlite_busy_timeout = defined( 'WP_SQLITE_OBJECT_CACHE_BUSY_TIMEOUT' )
        ? (int) WP_SQLITE_OBJECT_CACHE_BUSY_TIMEOUT
        : ( defined( 'WP_SQLITE_OBJECT_CACHE_TIMEOUT' ) ? (int) WP_SQLITE_OBJECT_CACHE_TIMEOUT : self::SQLITE_BUSY_TIMEOUT );

        $this->sqlite_journal_mode = defined( 'WP_SQLITE_OBJECT_CACHE_JOURNAL_MODE' )
        ? WP_SQLITE_OBJECT_CACHE_JOURNAL_MODE
        : self::JOURNAL_MODE;

        $this->erode_gaps = defined( 'WP_SQLITE_OBJECT_CACHE_INTKEY_ERODE_GAPS' )
        ? (int) WP_SQLITE_OBJECT_CACHE_INTKEY_ERODE_GAPS
        : self::INTKEY_ERODE_GAPS;

        $this->intkey_length = defined( 'WP_SQLITE_OBJECT_CACHE_INTKEY_LENGTH' )
        ? (int) WP_SQLITE_OBJECT_CACHE_INTKEY_LENGTH
        : self::INTKEY_LENGTH;

        $this->intkey_max = - 1 + (int) str_pad( '1', 1 + $this->intkey_length, 0, STR_PAD_RIGHT );

        $this->mmap_size = defined( 'WP_SQLITE_OBJECT_CACHE_MMAP_SIZE' )
        ? (int) WP_SQLITE_OBJECT_CACHE_MMAP_SIZE
        : self::MMAP_SIZE;
        $this->mmap_size = (int) $this->mmap_size * 1024 * 1024;

        $this->multisite                 = is_multisite();
        $this->blog_prefix               = $this->multisite ? get_current_blog_id() . ':' : '';
        $this->cache_table_name          = self::OBJECT_CACHE_TABLE;
        $this->flags_table_name          = self::OBJECT_FLAGS_TABLE;
        $this->noexpire_timestamp_offset = self::NOEXPIRE_TIMESTAMP_OFFSET;
        $this->open_connection();

        /* If wp-cli code cached something into SQLite, clear the APCu cache because it's stale. */
        if ( $this->apcu_active && $this->clear_flag() ) {
            $this->apcu_clear_cache();
        }
    }

    /**
     * Defer the closing of the SQLite connection to another destructor.
     *
     * This is needed because some plugins set transients in their object destructors.
     */
    public function __destruct() {
        global $sqlite_object_cache_reaper;
        $sqlite_object_cache_reaper = new SQLite_Object_Cache_Reaper( $this->sqlite );
    }

    /**
     * Whether an exception is SQLite reporting lock contention (SQLITE_BUSY or
     * SQLITE_LOCKED), as opposed to a genuine failure. A locked cache file is a
     * normal occurrence under concurrency and is never, by itself, corruption.
     *
     * @param Exception $ex The exception to classify.
     *
     * @return bool
     */
    private function is_busy_error( $ex ) {
        $message = $ex->getMessage();
        if ( false !== strpos( $message, 'database is locked' ) || false !== strpos( $message, 'database table is locked' ) ) {
            return true;
        }
        $codes = $this->error_codes( $ex );

        return in_array( self::SQLITE_BUSY, $codes, true ) || in_array( self::SQLITE_LOCKED, $codes, true );
    }

    /**
     * The SQLite result codes an exception carries: its own code plus the
     * connection's last error code when a connection exists.
     *
     * @param Exception $ex The exception to read codes from.
     *
     * @return int[]
     */
    private function error_codes( $ex ) {
        $codes = array( (int) $ex->getCode() );
        if ( $this->sqlite ) {
            $codes[] = (int) $this->sqlite->lastErrorCode();
        }

        return $codes;
    }

    /**
     * Whether an exception is a corruption-class error: the database file itself
     * is damaged or is not a database at all. These are the only errors for which
     * deleting the cache files and recreating them is a sensible recovery.
     * SQLITE_CORRUPT (11) and SQLITE_NOTADB (26), plus their message forms.
     *
     * @param Exception $ex The exception to classify.
     *
     * @return bool
     */
    private function is_corruption_error( $ex ) {
        $message = $ex->getMessage();
        if ( false !== strpos( $message, 'database disk image is malformed' )
        || false !== strpos( $message, 'file is encrypted or is not a database' )
        || false !== strpos( $message, 'not a database' ) ) {
            return true;
        }
        $codes = $this->error_codes( $ex );

        return in_array( self::SQLITE_CORRUPT, $codes, true ) || in_array( self::SQLITE_NOTADB, $codes, true );
    }

    /**
     * Handle a failed write operation. Busy and other non-corruption failures are
     * logged and reported to the caller as false, per the object-cache API
     * contract: the request continues and the cache file is left alone. Only a
     * corruption-class error deletes the cache files and ends the request, so
     * the next request recreates a clean database.
     *
     * @param string    $context Operation name for the log line.
     * @param Exception $ex      The failure.
     *
     * @return bool Always false when it returns.
     */
    private function handle_write_failure( $context, $ex ) {
        $this->error_log( $context, $ex );
        if ( $this->is_corruption_error( $ex ) ) {
            $this->delete_offending_files();
            self::drop_dead();
        }

        return false;
    }

    /**
     * Roll back any transaction this connection has open, ignoring the case
     * where it has none. Used after a failed batched write so the connection
     * is left usable.
     *
     * @return void
     */
    private function rollback_quietly() {
        try {
            $this->sqlite->exec( 'ROLLBACK' );
        } catch ( Exception $ex ) {
            /* No transaction was active. */
        }
        $this->transaction_active = false;
    }

    /**
     * Resync local state for keys whose batch never committed: discard any
     * local copy written inside the rolled-back transaction and forget any
     * not-in-persistent mark, so the next read reloads the persistent state
     * (absent for a rolled-back set, restored for a rolled-back delete).
     *
     * @param array  $keys  Cache keys (not normalized names).
     * @param string $group Cache group the keys belong to.
     *
     * @return void
     */
    private function resync_batch_keys( $keys, $group ) {
        foreach ( $keys as $key ) {
            $name = $this->normalize_name( $key, $group );
            unset( $this->cache[ $name ] );
            unset( $this->not_in_persistent_cache[ $name ] );
            if ( $this->apcu_active ) {
                /*
                APCu copies written inside the rolled-back transaction must not
                 * survive it: readers check APCu first and would serve rows the
                 * database no longer has. */
                apcu_delete( $this->apcusalt . $name );
            }
        }
    }

    /**
     * Begin a transaction.
     *
     * Retries a bounded number of times with doubling backoff while the database
     * is locked. Returns false when the lock outlasts the retries; the caller
     * decides what that means for its operation. Non-lock failures are thrown
     * for the caller to classify with handle_write_failure().
     *
     * @param boolean $immediate True for BEGIN IMMEDIATE.
     *
     * @return bool True if a transaction was begun.
     * @throws Exception On a non-lock failure.
     */
    private function begin( $immediate = false ) {

        $retries    = $this->retries;
        $retry_time = $this->retry_time_us;
        $this->begin_immmediate = $immediate;

        while ( $retries-- > 0 ) {
            try {
                $result = $this->sqlite->exec( $immediate ? 'BEGIN IMMEDIATE' : 'BEGIN' );
                if ( $result ) {
                    return true;
                }
            } catch ( Exception $ex ) {
                if ( ! $this->is_busy_error( $ex ) ) {
                    throw $ex;
                }
                if ( $retries <= 0 ) {
                    break;
                }
                usleep( $retry_time );
                $retry_time += $retry_time;
            }
        }

        return false;
    }

    /** COMMIT the present batch and BEGIN a new one.
     *
     * @return bool True if the new batch was begun.
     * @throws Exception
     */
    private function begin_new_batch() {
        $this->commit();

        return $this->begin( $this->begin_immmediate );
    }

    /** COMMIT the present transaction.
     *
     * @return void
     */
    private function commit() {
        $this->sqlite->exec( 'COMMIT' );
    }

    /**
     * Convert a list of integers into a list of runs: consecutive integers.
     *
     * Runs expand to include up to $erode_gaps extra integers, to make
     * fewer, longer runs. (Each run turns into a single database query,
     * so fewer of them is better.)
     *
     * @param int[] $intkeys List of integers. This can contain duplicate values.
     * @param int   $erode_gaps Combine runs separated by this or fewer integers.
     *
     * @return array  Associative array with elements start => end
     */
    private function runs( &$intkeys, $erode_gaps = 2 ) {
        if ( 0 === count( $intkeys ) ) {
            return array();
        }
        sort( $intkeys, SORT_NUMERIC );
        $previous = $intkeys[0];
        $runstart = $previous;
        $runs     = array();
        foreach ( $intkeys as $intkey ) {
            if ( $intkey > $previous + 1 + $erode_gaps ) {
                $runs[ $runstart ] = $previous;
                $runstart          = $intkey;
            }
            $previous = $intkey;
        }
        if ( null !== $runstart ) {
            $runs[ $runstart ] = $previous;
        }

        return $runs;
    }

    /**
     * Returns a filename-safe hash.
     *
     * @param string  $source The string to hash.
     * @param integer $length The desired length of the result.
     *
     * @return string The hash.
     */
    public function get_filesafe_hash( $source, $length ) {
        return substr( $this->get_filesafe_string( base64_encode( md5( $source ) ) ), 0, $length );
    }

    /**
     * Returns a filename-safe version of a strting.
     *
     * @param string $source Input text string.
     *
     * @return string Input with non-filename-safe characters changed to underscores.
     */
    public function get_filesafe_string( $source ) {
        return preg_replace( '/[^-_A-Za-z0-9]/', '_', $source );
    }

    /**
     * Create the pathname for the sqlite database.
     *
     * This is based on WP_SQLITE_OBJECT_CACHE_DB_FILE, WP_CACHE_KEY_SALT,
     * and whether igbinary is available.
     * It may have -wal, -wal2, -journal, or -shm appended to it by the SQLite engine.
     *
     * We need to name the file so we don't get file name collisions when creating snapshots
     * (for staging or other purposes) under the same web root. Hence, some of this complexity.
     *
     * @return string Full filesystem pathname for SQLite database.
     */
    private function create_database_path() {
        global $table_prefix;

        if ( defined( 'WP_SQLITE_OBJECT_CACHE_DB_FILE' ) ) {
            $result = WP_SQLITE_OBJECT_CACHE_DB_FILE;
            /* If the db file is on some path outside the web root, disambiguate it. */
            $filesalt = $this->salt . '-' . $this->get_filesafe_hash( $table_prefix . DB_HOST . DB_USER . DB_NAME, 8 );
        } else {
            $result = WP_CONTENT_DIR . '/' . self::SQLITE_FILENAME;
            $filesalt = $this->salt;
        }
        $filesalt .= $this->has_igbinary ? '' : '-a';

        if ( strlen( $filesalt ) > 0 ) {
            $splits = explode( '.', $result );
            if ( count( $splits ) >= 2 && 'sqlite' === $splits [ count( $splits ) - 1 ] ) {
                $splits[ count( $splits ) - 1 ] = $filesalt;
                $splits []                      = 'sqlite';
                $result                         = implode( '.', $splits );
            } else {
                $result .= '.' . $filesalt . '.sqlite';
            }
        }

        $directory = dirname( $result );
        if ( ! wp_is_writable( $directory ) ) {
            $message = sprintf( 'The SQLite Object Cache cannot be activated because the %s directory is not writable.', $directory );
            self::drop_dead( $message );
        }

        return $result;
    }

    /**
     * @param string|null $msg
     *
     * @return void
     */
    public static function drop_dead( $msg = null ) {
        $apc = defined( 'WP_SQLITE_OBJECT_CACHE_APCU' ) && WP_SQLITE_OBJECT_CACHE_APCU;
        $cli = defined( 'WP_CLI' ) && WP_CLI;
        if ( $apc && function_exists( 'apcu_enabled' ) && apcu_enabled() && ! $cli ) {
            /* We have a mess on our hands. Clear the whole APCu cache. */
            apcu_clear_cache();
        }
	  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        die( self::strip_special( $msg ?: 'The SQLite Object Cache temporarily failed. Please try again now.' ) );
    }

    /**
     * Log an error.
     *
     * @param string    $msg
     * @param Exception $exception
     *
     * @return void
     */
    private function error_log( $msg, $exception = null ) {
        $log_exception   = (bool) $exception;
        $server_software = 'unk';
	  // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        if ( isset( $_SERVER['SERVER_SOFTWARE'] ) && is_string( $_SERVER['SERVER_SOFTWARE'] ) ) {
            $server_software = $_SERVER['SERVER_SOFTWARE'];
        }
	  // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $msgs    = array();
        $msgs [] = 'SQLite Object Cache:';
        $msgs [] = $this->dropin_version;
        $msgs [] = 'SQLite:';
        $msgs [] = $this->sqlite_get_version();
        $msgs [] = $this->has_igbinary ? 'igbinary' : 'no igbinary';
        $msgs [] = $this->apcu_active ? 'APCu active' : 'APCu inactive';
        $msgs [] = 'php:';
        $msgs [] = PHP_VERSION;
        $msgs [] = 'server:';
	  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        $msgs [] = self::strip_special( $server_software );
        $msgs [] = $msg;
        if ( $this->sqlite ) {
            if ( $this->sqlite->lastErrorMsg() ) {
                $msgs []       = $this->sqlite->lastErrorMsg();
                $msgs []       = '(' . $this->sqlite->lastErrorCode() . ')';
                $log_exception = $log_exception && $this->sqlite->lastErrorMsg() !== $exception->getMessage();
            }
        }
        if ( $log_exception ) {
            $msgs[]  = $exception->getMessage();
            $msgs [] = '(' . $exception->getCode() . ')';
            $msgs [] = $exception->getTraceAsString();
        }
	  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log( implode( ' ', $msgs ) );
    }

    /**
     * Open SQLite3 connection.
     *
     * @return void
     */
    private function open_connection() {
        if ( $this->sqlite ) {
            return;
        }
        $retries = 3;
        $last    = null;
        while ( $retries-- > 0 ) {
            try {
                $this->actual_open_connection();

                return;
            } catch ( Exception $ex ) {
                /*
                Something went wrong opening. Only a corruption-class failure justifies
                * deleting the cache files; a busy file is another request's live cache,
                * so retry the open without unlinking anything. Close and clear the
                * half-open connection so a retry never inherits prepared-state or a
                * locked handle from the failed attempt. */
                $last = $ex;
                $this->error_log( 'open_connection failure', $ex );
                if ( $this->sqlite ) {
                    try {
                        $this->sqlite->close();
                    } catch ( Exception $close_ex ) {
                        unset( $close_ex );
                    }
                    $this->sqlite = null;
                }
                if ( $this->is_corruption_error( $ex ) ) {
                    $this->delete_offending_files( $retries );
                }
            }
        }
        /*
        Never return a half-initialized object: prepared statements may be
        * absent when the open fails this way, and every later call would die
        * with an Error on null instead of a diagnosable failure here. */
        throw new RuntimeException(
            'SQLite Object Cache connection failed: ' . ( $last ? $last->getMessage() : 'unknown error' ),
            0,
            $last
        );
    }

    /**
     * Open SQLite3 connection.
     *
     * @return void
     * @throws Exception Announce SQLite failure.
     */
    private function actual_open_connection() {
        $start = hrtime( true );

        if ( defined( 'PHP_OS' ) || 0 !== stripos( PHP_OS, 'WIN' ) ) {
            /* Not Windows: Create file manually to set correct file permissions and make the DB group writable, for WP-CLI's sake */
            if ( ! file_exists( $this->sqlite_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
                touch( $this->sqlite_path );
                chmod( $this->sqlite_path, 0660 );
            }
        }

        $this->sqlite = new SQLite3( $this->sqlite_path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE, '' );
        $this->sqlite->enableExceptions( true );
        /*
        Set the busy timeout explicitly at connection open, so the waiting behaviour is
        * visible in the connection state rather than implicit in the PHP binding call. */
        $this->sqlite->exec( 'PRAGMA busy_timeout = ' . (int) $this->sqlite_busy_timeout );

        /*
        Set some initial pragma stuff.
        * Notice we sometimes use a journal mode (MEMORY) that risks database corruption.
        * That's OK, because it's faster, and because we have an error
        * recovery procedure that deletes and recreates a corrupt database file.
        */
        $this->sqlite->exec( 'PRAGMA page_size = 4096' );
        if ( $this->mmap_size ) {
            $this->sqlite->exec( 'PRAGMA mmap_size = ' . $this->mmap_size );
        }
        $this->sqlite->exec( 'PRAGMA synchronous = OFF' );
        $this->sqlite->exec( "PRAGMA journal_mode = $this->sqlite_journal_mode" );
        $this->sqlite->exec( "PRAGMA encoding = 'UTF-8'" );
        $this->sqlite->exec( 'PRAGMA case_sensitive_like = true' );
        $this->create_object_cache_tables();
        $this->prepare_statements( $this->cache_table_name );

        $this->open_time = hrtime( true ) - $start;
    }

    /**
     * Set group type array
     *
     * @return void
     */
    protected function cache_group_types() {
        foreach ( $this->global_groups as $group ) {
            $this->group_type[ $group ] = 'global';
        }

        foreach ( $this->unflushable_groups as $group ) {
            $this->group_type[ $group ] = 'unflushable';
        }

        foreach ( $this->ignored_groups as $group ) {
            $this->group_type[ $group ] = 'ignored';
        }
    }

    /**
     * Do the necessary Data Definition Language work, for the cache table and flags table
     *
     * We use a single name column comprising group|key in one text string.
     * Why?
     * In recent versions of SQLite, it can serve as a clustered-index simple primary key.
     * SQLite's ANALYZE facilty only builds query - planner stats for the first column of composite keys .
     *
     * "groups" are all text .
     *
     * "keys" are sometimes alphanumeric text and sometimes integers . So, they are all treated as text
     * in the name column of the database .
     *
     * Now, range scanning( BETWEEN ) is a hassle in get_multiple, especially when using
     * get_multiple to retrieve a range of keys from a group.
     *
     * @return void
     * @throws Exception If something fails .
     * @noinspection SqlResolve
     */
    private function create_object_cache_tables() {
        if ( ! $this->begin() ) {
            /*
            Locked past the retry window while opening. The following prepare calls
            * will fail and open_connection() will retry the whole open. */
            return;
        }
        /* does our table exist?  */
        $query = "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND tbl_name = '$this->cache_table_name';";
        if ( 0 === $this->sqlite->querySingle( $query ) ) {
            /* We need to create tables. */
            $this->delete_legacy_files();
            /* later versions of SQLite3 have clustered primary keys, "WITHOUT ROWID" */
            $uses_rowid = version_compare( $this->sqlite_get_version(), '3.8.2' ) < 0;
            if ( $uses_rowid ) {
                /* @noinspection SqlIdentifier */
                $t = "
						CREATE TABLE IF NOT EXISTS $this->cache_table_name (
						   name TEXT NOT NULL COLLATE BINARY,
						   expires INT,
						   value BLOB
						);
						CREATE UNIQUE INDEX IF NOT EXISTS cache_name ON $this->cache_table_name (name);
						CREATE INDEX IF NOT EXISTS expires ON $this->cache_table_name (expires);";
            } else {
                /* @noinspection SqlIdentifier */
                $t = "
						CREATE TABLE IF NOT EXISTS $this->cache_table_name (
						   name TEXT NOT NULL PRIMARY KEY COLLATE BINARY,
						   expires INT,
						   value BLOB
						) WITHOUT ROWID;
						CREATE INDEX IF NOT EXISTS expires ON $this->cache_table_name (expires);";
            }
            $this->sqlite->exec( $t );

            if ( $uses_rowid ) {
                /* @noinspection SqlIdentifier */
                $t = "
						CREATE TABLE IF NOT EXISTS $this->flags_table_name (
						   name TEXT NOT NULL COLLATE BINARY
						);
						CREATE UNIQUE INDEX IF NOT EXISTS flags_name ON $this->flags_table_name (name);";
            } else {
                /* @noinspection SqlIdentifier */
                $t = "
						CREATE TABLE IF NOT EXISTS $this->flags_table_name (
						   name TEXT NOT NULL PRIMARY KEY COLLATE BINARY
						) WITHOUT ROWID;";
            }
            $this->sqlite->exec( $t );

            /* Put the drop-in's version number in the SQLite file, for troubleshooting. */
            $version = str_replace( '.', '0', $this->dropin_version );
            if ( is_numeric( $version ) ) {
                $this->sqlite->exec( 'PRAGMA user_version=' . ( (int) $version ) . ';' );
            }
            /* Creating SQLite tables; clear APCu at the same time. */
            $this->apcu_clear_cache();
        }
        $this->commit();
    }

    /**
     * Do the necessary Data Definition Language work.
     *
     * @param string $tbl The name of the table.
     *
     * @return void
     * @throws Exception If something fails.
     * @noinspection SqlResolve
     */
    private function maybe_create_stats_table( $tbl ) {
        if ( ! $this->begin() ) {
            return;
        }
        /* Does our table exist?  */
        $q = "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND tbl_name = '$tbl';";
        $r = $this->sqlite->querySingle( $q );
        if ( 0 === $r ) {
            /* @noinspection SqlIdentifier */
            $t = "
						CREATE TABLE IF NOT EXISTS $tbl (
						   value BLOB,
						   timestamp INT
						);
						CREATE INDEX IF NOT EXISTS expires ON $tbl (timestamp);";
            $this->sqlite->exec( $t );
        }
        $this->commit();
    }

    /**
     * Create the prepared statements to use.
     *
     * @param string $tbl Table name.
     *
     * @return void
     * @throws Exception Announce failure.
     * @noinspection SqlResolve
     */
    private function prepare_statements( $tbl ) {
        $now                    = $this->start_time;
        $this->getone_stmt      =
        $this->sqlite->prepare( "SELECT value, expires FROM $tbl WHERE name = :name AND expires > $now;" );
        $this->getrange_stmt    =
        $this->sqlite->prepare( "SELECT name, value, expires FROM $tbl WHERE name BETWEEN :first AND :last AND expires > $now;" );
        $this->deleteone_stmt   = $this->sqlite->prepare( "DELETE FROM $tbl WHERE name = :name;" );
        $this->deletegroup_stmt = $this->sqlite->prepare( "DELETE FROM $tbl WHERE name LIKE :group || '%';" );
        /* One statement, so no other request can write the name between the check and the insert. It replaces an expired element. */
        $this->addone_stmt =
        $this->sqlite->prepare( "INSERT OR REPLACE INTO $tbl (name, value, expires) SELECT :name, :value, $now + :expires WHERE NOT EXISTS (SELECT 1 FROM $tbl WHERE name = :name AND expires > $now);" );
        /*
        * Some versions of SQLite3 built into php predate the 3.38 advent of unixepoch() (2022-02-22).
        * And, others predate the 3.24 advent of UPSERT (that is, ON CONFLICT) syntax.
        * In that case we have to do attempt-update then insert to get updates to work. Sigh.
        */
        $has_upsert = version_compare( $this->sqlite_get_version(), '3.24', 'ge' );
        if ( $has_upsert ) {
            $this->upsertone_stmt =
            $this->sqlite->prepare( "INSERT INTO $tbl (name, value, expires) VALUES (:name, :value, $now + :expires) ON CONFLICT(name) DO UPDATE SET value=excluded.value, expires=excluded.expires;" );
        } else {
            $this->insertone_stmt =
            $this->sqlite->prepare( "INSERT INTO $tbl (name, value, expires) VALUES (:name, :value, $now + :expires);" );
            $this->updateone_stmt =
            $this->sqlite->prepare( "UPDATE $tbl SET value = :value, expires = $now + :expires WHERE name = :name;" );
        }
        /*
        * One atomic UPDATE for incr/decr. The stored value is a serialized PHP value
        * (igbinary or serialize()), so SQL cannot do the arithmetic on the blob itself.
        * A connection-local SQL function computes the new encoded value from the current
        * encoded value as part of the single UPDATE statement, which SQLite executes
        * atomically under its write lock. The expires column is not touched, so the
        * existing TTL is preserved. Connections without createFunction support use the
        * transactional fallback in incr().
        *
        * The statement deliberately has no RETURNING clause: with the PHP SQLite3
        * binding, fetching a RETURNING row steps the statement again and applies the
        * UPDATE a second time. The SQL function instead records the value it computed
        * on this object, and incr() returns that recorded value after the statement
        * completes, so the returned value is the one the statement wrote.
        */
        $this->incr_stmt = null;
        if ( method_exists( $this->sqlite, 'createFunction' ) ) {
            $this->sqlite->createFunction(
                'sqlite_object_cache_incr_value',
                function ( $value, $offset ) {
                    return $this->incr_encoded_value( $value, (int) $offset );
                },
                2
            );
            $this->incr_stmt =
            $this->sqlite->prepare( "UPDATE $tbl SET value = CAST(sqlite_object_cache_incr_value(value, :offset) AS BLOB) WHERE name = :name AND expires > $now;" );
        }
    }

    /**
     * Compute the new encoded value for an increment, as part of the atomic UPDATE.
     * Mirrors the previous in-PHP semantics exactly: a missing or non-numeric stored
     * value starts from 0, the offset is added, and the result is floored at 0.
     *
     * @param mixed $value  The currently stored encoded value.
     * @param int   $offset The amount to add (negative to decrement).
     *
     * @return string The new encoded value.
     */
    private function incr_encoded_value( $value, $offset ) {
        $data    = $this->decode( $value );
        $current = ( is_int( $data ) || is_float( $data ) || ( is_string( $data ) && is_numeric( $data ) ) ) ? $data : 0;
        $new     = $current + $offset;
        if ( $new < 0 ) {
            $new = 0;
        }
        /* Record the value this statement is about to write, for incr() to return. */
        $this->incr_callback_value = $new;
        $this->incr_callback_seen  = true;
        $encoded                   = $this->encode( $new );

        return is_string( $encoded ) ? $encoded : (string) $encoded;
    }

    /**
     * Serialize data for persistence if need be. Use igbinary if available.
     *
     * @param mixed $data To be serialized.
     *
     * @return string|mixed Data ready for dbms insertion.
     */
    private function encode( $data ) {
        return $this->has_igbinary
        ? igbinary_serialize( $data )
        : maybe_serialize( $data );
    }


    /**
     * Unserialize persistend data. Use igbinary if available.
     *
     * @param mixed $data To be unserialized.
     *
     * @return string|mixed Data ready for use.
     */
    private function decode( $data ) {
        return $this->has_igbinary
        ? igbinary_unserialize( $data )
        : maybe_unserialize( $data );
    }

    /**
     * @param mixed $data The serialized data to reconsititute
     *
     * @return mixed|string The data, cloned if an object.
     */
    private function reconstitute( $data ) {
        $ret = $this->decode( $data );
        return is_object( $ret ) ? clone $ret : $ret;
    }

    /**
     * Determine whether we can use SQLite3.
     *
     * @return bool|string true, or an error message.
     */
    public static function has_sqlite() {

        if ( ! class_exists( 'SQLite3' ) || ! extension_loaded( 'sqlite3' ) ) {
            return 'The SQLite Object Cache cannot be activated because the SQLite3 extension is not loaded.';
        }

        return true;
    }

    /**
     * Set the monitoring options for the SQLite cache.
     *
     * Options in array [
     *    'capture' => (bool)
     *    'resolution' => how often in seconds (float)
     *    'lifetime' => how long until entries expire in seconds (int)
     *    'verbose'  => (bool) capture extra stuff.
     *  ]
     *
     * @param array $options Option list.
     *
     * @return void
     */
    public function set_sqlite_monitoring_options( $options ) {
        $this->monitoring_options = $options;
    }

    /**
     * Is recording this performance sample appropriate.
     *
     * We decide to take a performance sample based upon:
     *  -- the sqlite_object_cache_settings option existing.
     *  -- $option.capture having the 'on' value.
     *  -- $option.samplerate >= 100 or samplerate greater than a random number.
     *
     * @return bool True if this sample should be recorded.
     */
    private function is_sample() {
        $options = get_option( 'sqlite_object_cache_settings', 'missing_option' );
        if ( 'missing_option' === $options ) {
            /* set an absent option to the empty array, so we don't repeatedly hammer the cache looking for a missing option */
            update_option( 'sqlite_object_cache_settings', array(), true );

            return false;
        }
        if ( is_array( $options ) && array_key_exists( 'capture', $options ) && 'on' === $options['capture'] ) {
            if ( array_key_exists( 'samplerate', $options ) && is_numeric( $options['samplerate'] ) ) {
                /* samplerate is a percentage likelihood in the option setting */
                $samplerate = $options['samplerate'];
                if ( $samplerate > 0 ) {
                    /* a random sample at $samplerate */
                    if ( $samplerate >= 100 ) {
                        return true;
                    }
					// phpcs:ignore 	WordPress.WP.AlternativeFunctions.rand_rand
                    return ( $samplerate * 10000 ) > rand( 1, 1000000 );
                }
            }
        }

        return false;
    }

    /**
     * Capture statistics if need be. Leave the connection open for late-arriving cache operations.
     *
     * @return bool
     */
    public function close() {
        if ( $this->sqlite ) {
            if ( $this->is_sample() ) {
                $this->capture( $this->monitoring_options );
            }
            /*
            * Once in a while checkpoint the whole WAL log, so it doesn't grow without bound on a busy site.
            * One in four times we do this, truncate (zero the length of) the WAL log file  */
		  // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_rand
            $r = rand( 1, $this->checkpoint_freq );
            if ( 1 === $r ) {
                $this->checkpoint( 'TRUNCATE' );
            } elseif ( $r <= 4 ) {
                $this->checkpoint();
            }
        }
        return true;
    }

    /**
     * Remove statistics entries from the cache
     *
     * @param int|null $age Number of seconds' worth to retain. Default: retain none.
     *
     * @return void
     */
    public function sqlite_reset_statistics( $age = null ) {

        try {
            $object_stats = self::OBJECT_STATS_TABLE;
            $this->maybe_create_stats_table( $object_stats );
            if ( ! is_numeric( $age ) ) {
                /* @noinspection SqlWithoutWhere */
                $sql = "DELETE FROM $object_stats;";
                $this->sqlite->exec( $sql );
            } else {
                $expires = (int) ( $this->start_time - $age );
                $limit   = self::TRANSACTION_SIZE_LIMIT;
                $hits    = $limit;
                while ( $hits >= $limit ) {
                    /* @noinspection SqlResolve */
                    $sql = "DELETE FROM $object_stats WHERE timestamp IN (SELECT timestamp FROM $object_stats WHERE timestamp < $expires LIMIT $limit);";
                    $this->sqlite->exec( $sql );
                    $hits = $this->sqlite->changes();
                }
            }
        } catch ( Exception $ex ) {
            $this->error_log( 'SQLite Object Cache exception resetting statistics. ', $ex );
        }
    }

    /**
     * Remove old entries.
     *
     * @return boolean True if any items were removed.
     * @noinspection SqlResolve
     */
    public function sqlite_remove_expired() {
        $items_removed = 0;
        try {
            $limit = self::TRANSACTION_SIZE_LIMIT;
            $hit   = $limit;

            /* Remove items with definite expirations, like transients */
            $sql = 'DELETE FROM ' . $this->cache_table_name . ' WHERE name IN (SELECT name FROM ' . $this->cache_table_name . ' WHERE expires <= ' . $this->start_time . ' LIMIT ' . $limit . ')';

            while ( $hit >= $limit ) {
                $this->sqlite->exec( $sql );
                $hit           = $this->sqlite->changes();
                $items_removed += $hit;
            }
        } catch ( Exception $ex ) {
            $this->error_log( 'sqlite_remove_expired', $ex );
        }
        $this->checkpoint( 'TRUNCATE' );

        return $items_removed > 0;
    }

    /**
     * Get the size of the cache database.
     *
     * @return int Size of current cache database in bytes.
     */
    public function sqlite_get_size() {
        try {
            $object_cache = self::OBJECT_CACHE_TABLE;
            $sql          = "SELECT SUM(LENGTH(value) + LENGTH(name)) length FROM $object_cache";
            $stmt         = $this->sqlite->prepare( $sql );
            $resultset    = $stmt->execute();
            $row          = $resultset->fetchArray( SQLITE3_NUM );
            $result       = $row[0];
            $resultset->finalize();
        } catch ( Exception $ex ) {
            /*
            Busy contract: an unreadable size reports 0, never a throw into
            * maintenance callers. Corruption keeps the fatal recovery. */
            $this->handle_write_failure( 'sqlite_get_size', $ex );

            return 0;
        }

        return (int) $result;
    }

    /**
     * Read object names, sizes, expirations from cache, ordered by expiration time oldest first.
     *
     * @param $timestamps true If the timestamps returned should be expirations, false means raw
     *
     * @return Generator of name/length/timestamp rows.
     * @throws Exception Announce SQLite failure.
     * @noinspection SqlResolve
     */
    public function &sqlite_load_usages( $timestamps = true ) {
        $object_cache = self::OBJECT_CACHE_TABLE;
        $offset       = $this->noexpire_timestamp_offset;
        $sql          = "SELECT name, LENGTH(value) + LENGTH(name) length, expires FROM $object_cache";
        $resultset    = null;
        try {
            $stmt      = $this->sqlite->prepare( $sql );
            $resultset = $stmt->execute();
            while ( true ) {
                $row = $resultset->fetchArray( SQLITE3_ASSOC );
                if ( ! $row ) {
                    break;
                }
                $row = (object) $row;
                if ( $timestamps ) {
                    $expires = $row->expires;
                    if ( $expires >= self::NOEXPIRE_TIMESTAMP_OFFSET ) {
                        $expires -= self::NOEXPIRE_TIMESTAMP_OFFSET;
                    }
                    $row->expires = $expires;
                }
                yield $row;
            }
        } catch ( Exception $ex ) {
            /* Busy contract: an unreadable usage scan yields nothing. */
            $this->handle_write_failure( 'sqlite_load_usages', $ex );

            return;
        } finally {
            if ( $resultset ) {
                $resultset->finalize();
            }
        }
    }

    public function sqlite_sizes() {
        $object_stats = self::OBJECT_STATS_TABLE;
        $items        = array(
            'page_size'   => 'PRAGMA page_size;',
            'free_pages'  => 'PRAGMA freelist_count;',
            'total_pages' => 'PRAGMA page_count;',
            'stats_items' => "SELECT COUNT(value) FROM $object_stats;",
            'stats_size'  => "SELECT SUM(LENGTH(value)+ 4) FROM $object_stats;",
            'mmap_size'   => 'PRAGMA mmap_size;',
        );

        try {
            $this->maybe_create_stats_table( $object_stats );

            $result = array();
            foreach ( $items as $item => $query ) {
                $stmt      = $this->sqlite->prepare( $query );
                $resultset = $stmt->execute();
                $row       = $resultset->fetchArray( SQLITE3_NUM );
                $val       = (int) $row[0];
                $resultset->finalize();
                $result [ $item ] = $val;
            }
        } catch ( Exception $ex ) {
            /* Busy contract: unreadable sizes report the zeroed array. */
            $this->handle_write_failure( 'sqlite_sizes', $ex );

            return array_fill_keys( array_keys( $items ), 0 );
        }

        return $result;
    }

    /**
     * Read timestamps and object sizes of non-expiring items, oldest first, in buckets of 16 seconds.
     *
     * Object sizes are the summed lengths of name, value, and timestamp, and ignore index overhead.
     *
     * @return SQLite3Result|false Resultset containing length/timestamp rows, or false when the read was refused (busy).
     * @throws Exception Announce SQLite failure.
     * @noinspection SqlResolve
     */
    private function sqlite_load_sizes() {
        try {
            $object_cache = self::OBJECT_CACHE_TABLE;
            $offset       = $this->noexpire_timestamp_offset;
            $sql          =
            "SELECT SUM(LENGTH(value) + LENGTH(name) + 6) length, ((expires+15)/16)*16 expires FROM $object_cache WHERE expires >= $offset GROUP BY ((expires+15)/16)*16 ORDER BY ((expires+15)/16)*16";
            $stmt         = $this->sqlite->prepare( $sql );

            return $stmt->execute();
        } catch ( Exception $ex ) {
            /* Busy contract: false, which the caller already treats as nothing to do. */
            $this->handle_write_failure( 'sqlite_load_sizes', $ex );

            return false;
        }
    }

    /**
     * Read rows from the stored statistics.
     *
     * @return Generator
     * @throws Exception Announce SQLite failure.
     * @noinspection SqlResolve
     */
    public function sqlite_load_statistics() {
        $object_stats = self::OBJECT_STATS_TABLE;
        $resultset    = null;
        try {
            $this->maybe_create_stats_table( $object_stats );
            $sql       = "SELECT value FROM $object_stats;";
            $stmt      = $this->sqlite->prepare( $sql );
            $resultset = $stmt->execute();
            while ( true ) {
                $row = $resultset->fetchArray( SQLITE3_NUM );
                if ( ! $row ) {
                    break;
                }
                $value = $this->decode( $row[0] );
                yield (object) $value;
            }
        } catch ( Exception $ex ) {
            /* Busy contract: an unreadable statistics scan yields nothing. */
            $this->handle_write_failure( 'sqlite_load_statistics', $ex );

            return;
        } finally {
            if ( $resultset ) {
                $resultset->finalize();
            }
        }
    }

    /**
     * Do the performance-capture operation.
     *
     * Put a row named sqlite_object_cache.mon.123456 into sqlite containing the raw data.
     *
     * @param array $options Contents of $this->monitoring_options.
     *
     * @return void
     * @noinspection SqlResolve
     */
    private function capture( $options ) {
        $now = microtime( true );
        global $wpdb;
        $record = array(
            'time'              => $now,
            'elapsed'           => hrtime( true ) - $this->start_hrtime,
            'RAMhits'           => $this->cache_hits,
            'RAMmisses'         => $this->cache_misses,
            'DISKhits'          => $this->persistent_hits,
            'DISKmisses'        => $this->persistent_misses,
            'open'              => $this->open_time,
            'selects'           => $this->select_times,
            'gets'              => $this->get_times,
            'get_multiples'     => $this->get_multiple_times,
            'get_multiple_keys' => $this->get_multiple_keys,
            'inserts'           => $this->insert_times,
            'deletes'           => $this->delete_times,
            'checkpoints'       => $this->checkpoint_times,
            'DBMSqueries'       => $wpdb->num_queries,
            'RAM'               => memory_get_peak_usage( true ),
            'APCuhits'          => $this->apcu_hits,
            'APCumisses'        => $this->apcu_misses,
            'APCufetchhit'      => $this->apcu_fetch_hit_times,
            'APCufetchmiss'     => $this->apcu_fetch_miss_times,
            'APCustore'         => $this->apcu_store_times,

        );
        $object_stats = self::OBJECT_STATS_TABLE;
        try {
            $this->maybe_create_stats_table( $object_stats );
            $sql  =
            "INSERT INTO $object_stats (value, timestamp) VALUES (:value, :timestamp);";
            $stmt = $this->sqlite->prepare( $sql );
            $stmt->bindValue( ':value', $this->encode( $record ), SQLITE3_BLOB );
            $stmt->bindValue( ':timestamp', $this->start_time, SQLITE3_INTEGER );
            $result = $stmt->execute();
            $result->finalize();
        } catch ( Exception $ex ) {
            $this->error_log( 'error capturing performance stats, skipping.', $ex );
        }
        unset( $record, $stmt );
    }

    /** Get the version of the drop-in.
     *
     * @return string drop-in version.
     */
    public function dropin_get_version() {
        return $this->dropin_version;
    }

    /**
     *  Get the version of SQLite in use.
     *
     * @return string
     */
    public function sqlite_get_version() {
        if ( $this->sqlite_version ) {
            return $this->sqlite_version;
        }
        $v                    = SQLite3::version();
        $this->sqlite_version = $v['versionString'];

        return $this->sqlite_version;
    }

    /**
     * Sets the list of groups not to be cached by Redis.
     *
     * @param array $groups List of groups that are to be ignored.
     */
    public function add_non_persistent_groups( $groups ) {
        /**
         * Filters list of groups to be added to {@see self::$ignored_groups}
         *
         * @param string[] $groups List of groups to be ignored.
         *
         * @since 2.1.7
         */
        $groups = apply_filters( 'sqlite_object_cache_add_non_persistent_groups', (array) $groups );

        $this->ignored_groups = array_unique( array_merge( $this->ignored_groups, $groups ) );
        $this->cache_group_types();
    }

    /**
     * Makes private properties readable for backward compatibility.
     *
     * @param string $name Property to get.
     *
     * @return mixed Property.
     * @since 4.0.0
     */
    public function __get( $name ) {
        return $this->$name;
    }

    /**
     * Makes private properties settable for backward compatibility.
     *
     * @param string $name Property to set.
     * @param mixed  $value Property value.
     *
     * @return mixed Newly-set property.
     * @since 4.0.0
     */
    public function __set( $name, $value ) {
        return $this->$name = $value;
    }

    /**
     * Makes private properties checkable for backward compatibility.
     *
     * @param string $name Property to check if set.
     *
     * @return bool Whether the property is set.
     * @since 4.0.0
     */
    public function __isset( $name ) {
        return isset( $this->$name );
    }

    /**
     * Makes private properties un-settable for backward compatibility.
     *
     * @param string $name Property to unset.
     *
     * @since 4.0.0
     */
    public function __unset( $name ) {
        unset( $this->$name );
    }

    /**
     * Adds multiple values to the cache in one call.
     *
     * @param array  $data Array of keys and values to be added.
     * @param string $group Optional. Where the cache contents are grouped. Default empty.
     * @param int    $expire Optional. When to expire the cache contents, in seconds.
     *                          Default 0 (no expiration).
     *
     * @return bool[] Array of return values, grouped by key. Each value is either
     *                true on success, or false if cache key and group already exist.
     * @since 6.0.0
     */
    public function add_multiple( array &$data, $group = '', $expire = 0 ) {
        if ( 0 === count( $data ) ) {
            return array();
        }
        $values = array();
        /* sort the array to reduce index page fragmentation */
        ksort( $data, SORT_NUMERIC );
        try {
            /* use a transaction to accelerate add_multiple */
            if ( ! $this->begin( true ) ) {
                foreach ( $data as $key => $value ) {
                    $values[ $key ] = false;
                }

                return $values;
            }
            $this->transaction_active = true;
            $transaction_size = self::TRANSACTION_SIZE_LIMIT;
            $committed        = array();
            $batch_keys       = array();
            $this->batch_rolled_back = false;
            foreach ( $data as $key => $value ) {
                $values[ $key ] = $this->add( $key, $value, $group, $expire );
                $batch_keys[]   = $key;
                if ( $this->batch_rolled_back ) {
                    /*
                    The batch transaction was rolled back under the failed key:
                    * stop here instead of letting later keys run in autocommit. */
                    break;
                }
                /* limit the size of the transaction, hopefully preventing timeouts in other clients */
                if ( --$transaction_size <= 0 ) {
                    if ( ! $this->begin_new_batch() ) {
                        /*
                        begin_new_batch committed the current batch before failing to
                        * begin the next one; those keys keep their recorded results. */
                        foreach ( $batch_keys as $bk ) {
                                $committed[ $bk ] = true;
                        }
                        $this->rollback_quietly();
                        foreach ( $data as $k => $v ) {
                            if ( ! isset( $committed[ $k ] ) ) {
                                $values[ $k ] = false;
                            }
                        }

                        return $values;
                    }
                    foreach ( $batch_keys as $bk ) {
                        $committed[ $bk ] = true;
                    }
                    $batch_keys       = array();
                    $transaction_size = self::TRANSACTION_SIZE_LIMIT;
                }
            }
            if ( $this->batch_rolled_back ) {
                $this->rollback_quietly();
                $uncommitted = array();
                foreach ( $data as $key => $value ) {
                    if ( ! isset( $committed[ $key ] ) ) {
                        $values[ $key ] = false;
                        $uncommitted[]  = $key;
                    }
                }
                $this->resync_batch_keys( $uncommitted, $group );

                return $values;
            }
            $this->commit();
            $this->transaction_active = false;
        } catch ( Exception $ex ) {
            $this->rollback_quietly();
            $this->handle_write_failure( 'add_multiple', $ex );
            /*
            Keys in a rolled-back batch lose any success claim recorded inside
            * the transaction; only keys a successful COMMIT reached keep theirs.
            * Their local copies resync to the surviving persistent state. */
            $uncommitted = array();
            foreach ( $data as $key => $value ) {
                if ( ! isset( $committed[ $key ] ) ) {
                    $values[ $key ] = false;
                    $uncommitted[]  = $key;
                }
            }
            $this->resync_batch_keys( $uncommitted, $group );
        }

        return $values;
    }

    /**
     * Adds data to the cache if it doesn't already exist.
     *
     * @param int|string $key What to call the contents in the cache.
     * @param mixed      $data The contents to store in the cache.
     * @param string     $group Optional. Where to group the cache contents. Default 'default'.
     * @param int        $expire Optional. When to expire the cache contents, in seconds.
     *                                  Default 0 (no expiration).
     *
     * @return bool True on success, false if cache key and group already exist.
     * @throws Exception Announce database failure.
     * @since 2.0.0
     *
     * @uses WP_Object_Cache::cache_item_exists() Checks to see if the cache already has data.
     * @uses WP_Object_Cache::set()     Sets the data after the checking the cache
     *                                  contents existence.
     */
    public function add( $key, $data, $group = 'default', $expire = 0 ) {
        if ( wp_suspend_cache_addition() ) {
            return false;
        }

        if ( ! $this->is_valid_key( $key ) ) {
            return false;
        }

        $name = $this->normalize_name( $key, $group );

        if ( ! $this->cache_item_not_exists( $name ) ) {
            return false;
        }

        if ( $this->is_ignored_group( $group ) ) {
            return $this->set( $key, $data, $group, (int) $expire );
        }

        if ( is_object( $data ) ) {
            $data = clone $data;
        }

        /* Another request may have stored the name since this one looked, so let SQLite decide. */
        $start = hrtime( true );
        $added = $this->put_by_name( $name, $data, (int) $expire, true );
        $this->insert_times[] = hrtime( true ) - $start;
        if ( ! $added ) {
            unset( $this->not_in_persistent_cache[ $name ] );

            return false;
        }
        $this->cache[ $name ] = $data;

        return true;
    }

    /**
     * Serves as a utility function to determine whether a key is valid.
     *
     * @param int|string $key Cache key to check for validity.
     *
     * @return bool Whether the key is valid.
     * @since 6.1.0
     */
    protected function is_valid_key( $key ) {
        if ( is_int( $key ) ) {
            return true;
        }

        if ( is_string( $key ) && trim( $key ) !== '' ) {
            return true;
        }

        $type = gettype( $key );

        if ( ! function_exists( '__' ) ) {
            wp_load_translations_early();
        }

	  // phpcs:disable WordPress.WP.I18n.MissingArgDomain,WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
        $message =
        // Core I18n Phrases
        is_string( $key ) ? __( 'Cache key must not be an empty string.' )
        /* translators: This i18n string is from core. */
        : sprintf( __( 'Cache key must be integer or non-empty string, %s given.' ), $type );
        _doing_it_wrong( sprintf( '%s::%s', __CLASS__, debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 2 )[1]['function'] ), $message, '6.1.0' );
	  //phpcs:enable WordPress.WP.I18n.MissingArgDomain,WordPress.Security.EscapeOutput.OutputNotEscaped,,WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace

        return false;
    }

    /**
     * Determine whether a key exists in the cache.
     *
     * As a side-effect and optimization, copy the value from the SQLite store
     * to RAM if it exists in the SQLite store.
     *
     * @param int|string $name Cache key to check for existence.
     *
     * @return bool Whether the key exists in the cache for the given group.
     * @throws Exception Announce database failure.
     * @since 3.4.0
     */
    protected function cache_item_exists( $name ) {
        $exists = false;

        if ( array_key_exists( $name, $this->not_in_persistent_cache ) ) {
            return false;
        }
        $val = $this->get_by_name( $name, $fetchsuccess );
        if ( $fetchsuccess ) {
            $this->cache[ $name ] = $val;
            $exists               = true;
            $this->persistent_hits++;
            unset( $this->not_in_persistent_cache[ $name ] );
        } else {
            $this->persistent_misses++;
            $this->not_in_persistent_cache[ $name ] = true;
        }

        return $exists;
    }

    /**
     * Determine whether a key does not exist in the cache. either local or SQLite
     *
     * @param int|string $name Cache key to check for existence.
     *
     * @return bool Whether the key does not exists in the cache.
     * @throws Exception Announce database failure.
     * @since 3.4.0
     */
    protected function cache_item_not_exists( $name ) {

        if ( array_key_exists( $name, $this->cache ) ) {
            return false;
        }
        if ( array_key_exists( $name, $this->not_in_persistent_cache ) ) {
            return true;
        }

        return ! $this->cache_item_exists( $name );
    }

    /**
     * Get one item from external cache.
     *
     * @param string    $name Cache key.
     * @param bool|null $success Set to true if the item was found.
     *
     * @return mixed|null Cached item, cloned if an object. Null if not found. (Cached item can be false.)
     */
    private function get_by_name( $name, &$success ) {
        if ( $this->apcu_active ) {
            $astart = hrtime( true );
            $data   = apcu_fetch( $this->apcusalt . $name, $fetchsuccess );
            if ( $fetchsuccess ) {
                if ( is_object( $data ) ) {
                    $data = clone $data;
                }
                ++$this->apcu_hits;
                $this->apcu_fetch_hit_times[] = hrtime( true ) - $astart;
                $success                      = true;
                return $data;
            } else {
                ++$this->apcu_misses;
                $this->apcu_fetch_miss_times[] = hrtime( true ) - $astart;
            }
        }
        $data         = null;
        $fetchsuccess = false;
        $expires      = 0;
        $start        = hrtime( true );
        try {
            $stmt = $this->getone_stmt;
            $stmt->bindValue( ':name', $name, SQLITE3_TEXT );
            $result = $stmt->execute();
            $row    = $result->fetchArray( SQLITE3_NUM );
            $result->finalize();
            if ( false !== $row ) {
                $fetchsuccess = true;
                $expires      = $row[1];
                if ( $expires < self::NOEXPIRE_TIMESTAMP_OFFSET ) {
                    /* Item has explicit expiration time. */
                    $expires -= $this->start_time;
                    if ( $expires <= 0 ) {
                        /* Item has expired */
                        unset( $this->cache[ $name ] );
                        $this->not_in_persistent_cache [ $name ] = true;
                        $success                                 = false;
                        return null;
                    }
                } else {
                    $expires = DAY_IN_SECONDS;
                }
                $data = $this->reconstitute( $row[0] );
            }
            if ( $fetchsuccess ) {
                /* Pull item into APCu */
                if ( $this->apcu_active ) {
                    $astart = hrtime( true );
                    apcu_store( $this->apcusalt . $name, $data, $expires );
                    $this->apcu_store_times[] = hrtime( true ) - $astart;
                }

                unset( $this->not_in_persistent_cache[ $name ] );
            } else {
                $this->not_in_persistent_cache [ $name ] = true;
            }
        } catch ( Exception $ex ) {
            unset( $this->not_in_persistent_cache [ $name ] );
            /*
            A busy read is a miss, not corruption: log it and fall through with
            * fetchsuccess false. Only a corruption-class error deletes the cache
            * files and ends the request (inside handle_write_failure). */
            $this->handle_write_failure( 'get_by_name', $ex );
            $fetchsuccess = false;
            $data         = null;
        }
        $this->select_times[] = hrtime( true ) - $start;

        $success = $fetchsuccess;
        return $data;
    }

    /**
     * Get the expiration time of an item
     *
     * @param string $name Cache key.
     *
     * @return boolean | integer  False if no such item, the expiration ttl (from now)), or zero if no expireation.
     */
    private function get_expiration_by_name( $name ) {
        try {
            $stmt = $this->getone_stmt;
            $stmt->bindValue( ':name', $name, SQLITE3_TEXT );
            $result = $stmt->execute();
            $row    = $result->fetchArray( SQLITE3_NUM );
            $result->finalize();
            if ( false !== $row ) {
                $expires = $row[1];
                if ( $expires < self::NOEXPIRE_TIMESTAMP_OFFSET ) {
                    /* Item has explicit expiration time. */
                    $expires -= $this->start_time;
                    if ( $expires <= 0 ) {
                        if ( $this->apcu_active ) {
                            apcu_delete( $this->apcusalt . $name );
                        }
                        return false;
                    } else {
                        return $expires;
                    }
                } else {
                    return 0;
                }
            } else {
                return false;
            }
        } catch ( Exception $ex ) {
            unset( $this->not_in_persistent_cache [ $name ] );
            /* Busy reads report as no expiration available; only corruption is fatal. */
            $this->handle_write_failure( 'get_by_name', $ex );

            return false;
        }
    }

    /**
     * Sets the data contents into the cache.
     *
     * The cache contents are grouped by the $group parameter followed by the
     * $key. This allows for duplicate IDs in unique groups. Therefore, naming of
     * the group should be used with care and should follow normal function
     * naming guidelines outside of core WordPress usage.
     *
     * The $expire parameter is not used, because the cache will automatically
     * expire for each time a page is accessed and PHP finishes. The method is
     * more for cache plugins which use files.
     *
     * @param int|string $key What to call the contents in the cache.
     * @param mixed      $data The contents to store in the cache. Objects are cloned before being stored.
     * @param string     $group Optional. Where to group the cache contents. Default 'default'.
     * @param int        $expire Optional. Not used.
     *
     * @return bool True if contents were set, false if key is invalid or the persistent write failed.
     * @since 2.0.0
     * @since 6.1.0 Returns false if cache key is invalid.
     */
    public function set( $key, $data, $group = 'default', $expire = 0 ) {

        if ( ! $this->is_valid_key( $key ) ) {
            return false;
        }

        $name = $this->normalize_name( $key, $group );

        if ( is_object( $data ) ) {
            $data = clone $data;
        }

        $this->cache[ $name ] = $data;

        if ( $this->is_ignored_group( $group ) ) {
            return true;
        }

        $start  = hrtime( true );
        $result = $this->put_by_name( $name, $data, $expire );
        $this->insert_times[] = hrtime( true ) - $start;

        if ( ! $result ) {
            /*
            The persistent write was refused: drop the local copy that was
            * never stored and forget any not-in-persistent mark, so the next
            * read reloads the persistent value instead of this request's
            * unwritten one. */
            unset( $this->cache[ $name ] );
            unset( $this->not_in_persistent_cache[ $name ] );
        }

        return $result;
    }

    /**
     * Write to the persistent cache, with timeout retry.
     *
     * @param string $name What to call the contents in the cache.
     * @param mixed  $data The contents to store in the cache.
     * @param int    $expire Optional.
     * @param bool   $only_if_absent Optional. Write only if no live element has the name.
     *
     * @return bool True if written, false if $only_if_absent and the name exists.
     */
    private function put_by_name( $name, $data, $expire, $only_if_absent = false ) {
        $exception  = null;
        $expires    = $expire ?: $this->noexpire_timestamp_offset;
        $retries    = $this->retries;
        $retry_time = $this->retry_time_us;
        while ( $retries-- > 0 ) {
            try {
                if ( ! $this->actual_put_by_name( $name, $this->encode( $data ), $expires, $only_if_absent ) ) {
                    return false;
                }
                unset( $this->not_in_persistent_cache[ $name ] );
                if ( $this->apcu_active && $only_if_absent ) {
                    /* A set() in another request can land between our insert and here. The next read takes APCu from SQLite. */
                    apcu_delete( $this->apcusalt . $name );
                } elseif ( $this->apcu_active ) {
                    $astart = hrtime( true );
                    apcu_store( $this->apcusalt . $name, $data, $expire ?: DAY_IN_SECONDS );
                    $this->apcu_store_times[] = hrtime( true ) - $astart;
                }
                return true;
            } catch ( Exception $ex ) {
                $exception = $ex;
                if ( ! $this->is_busy_error( $ex ) ) {
                    if ( $this->transaction_active ) {
                        /*
                        A non-busy failure inside a batch transaction (for example a
                        * RAISE ROLLBACK trigger) has already rolled the batch back
                        * under this statement; tell the batch loop to stop instead
                        * of letting later keys run on in autocommit. */
                        $this->batch_rolled_back = true;
                    }
                    break;
                }
            }
            usleep( $retry_time );
            $retry_time += $retry_time;
        }
        if ( $exception ) {
            /*
            Busy past the retry window, or another failure: log it and report false.
            * Only a corruption-class error deletes the cache files and ends the request. */
            $this->handle_write_failure( 'put_by_name', $exception );
        }
        return false;
    }

    /**
     * Actually write to the cache.
     *
     * @param string $name What to call the contents in the cache.
     * @param string $value The seriolized value.
     * @param int    $expires Expiration time.
     * @param bool   $only_if_absent Write only if no live element has the name.
     *
     * @return bool True if written.
     */
    private function actual_put_by_name( $name, $value, $expires, $only_if_absent ) {
        if ( $this->apcu_supported ) {
            $this->set_flag();
        }
        if ( $only_if_absent ) {
            $stmt = $this->addone_stmt;
            $stmt->bindValue( ':name', $name, SQLITE3_TEXT );
            $stmt->bindValue( ':value', $value, SQLITE3_BLOB );
            $stmt->bindValue( ':expires', $expires, SQLITE3_INTEGER );
            $result = $stmt->execute();
            $result->finalize();

            return $this->sqlite->changes() > 0;
        }
        if ( $this->upsertone_stmt ) {
            $stmt = $this->upsertone_stmt;
            $stmt->bindValue( ':name', $name, SQLITE3_TEXT );
            $stmt->bindValue( ':value', $value, SQLITE3_BLOB );
            $stmt->bindValue( ':expires', $expires, SQLITE3_INTEGER );
            $result = $stmt->execute();
            $result->finalize();
        } else {
            /*
            Pre-upsert version (pre- 3.24) of SQLite,
            * Need to try update, then do insert if need be.
            * Race conditions are possible, hence BEGIN / COMMIT
            */
            $began_here = false;
            if ( ! $this->transaction_active ) {
                $began_here = $this->begin( true );
                if ( ! $began_here ) {
                    return false;
                }
                $this->transaction_active = true;
            }
            $stmt = $this->updateone_stmt;
            $stmt->bindValue( ':name', $name, SQLITE3_TEXT );
            $stmt->bindValue( ':value', $value, SQLITE3_BLOB );
            $stmt->bindValue( ':expires', $expires, SQLITE3_INTEGER );
            $result = $stmt->execute();
            $result->finalize();
            if ( 0 === $this->sqlite->changes() ) {
                /* Updated zero rows, so we need an insert. */
                $stmt = $this->insertone_stmt;
                $stmt->bindValue( ':name', $name, SQLITE3_TEXT );
                $stmt->bindValue( ':value', $value, SQLITE3_BLOB );
                $stmt->bindValue( ':expires', $expires, SQLITE3_INTEGER );
                $result = $stmt->execute();
                $result->finalize();

            }
            if ( $began_here ) {
                $this->commit();
                $this->transaction_active = false;
            }
        }
        return true;
    }

    /**
     * Replaces the contents in the cache, if contents already exist.
     *
     * @param int|string $key What to call the contents in the cache.
     * @param mixed      $data The contents to store in the cache.
     * @param string     $group Optional. Where to group the cache contents. Default 'default'.
     * @param int        $expire Optional. When to expire the cache contents, in seconds.
     *                                  Default 0 (no expiration).
     *
     * @return bool True if contents were replaced, false if original value does not exist.
     * @see WP_Object_Cache::set()
     *
     * @since 2.0.0
     */
    public function replace( $key, $data, $group = 'default', $expire = 0 ) {
        if ( ! $this->is_valid_key( $key ) ) {
            return false;
        }

        $name = $this->normalize_name( $key, $group );

        if ( $this->cache_item_not_exists( $name ) ) {
            return false;
        }

        return $this->set( $key, $data, $group, (int) $expire );
    }

    /**
     * Sets multiple values to the cache in one call.
     *
     * @param array  $data Array of key and value to be set.
     * @param string $group Optional. Where the cache contents are grouped. Default empty.
     * @param int    $expire Optional. When to expire the cache contents, in seconds.
     *                          Default 0 (no expiration).
     *
     * @return bool[] Array of return values, grouped by key.
     * @since 6.0.0
     */
    public function set_multiple( array &$data, $group = '', $expire = 0 ) {
        if ( 0 === count( $data ) ) {
            return array();
        }
        $values = array();
        /* Sort the array to reduce index page fragmentation */
        ksort( $data, SORT_NUMERIC );
        try {
            /* use a transaction to accelerate set_multiple */
            if ( ! $this->begin( true ) ) {
                foreach ( $data as $key => $value ) {
                    $values[ $key ] = false;
                }

                return $values;
            }
            $this->transaction_active = true;
            $transaction_size = self::TRANSACTION_SIZE_LIMIT;
            $committed        = array();
            $batch_keys       = array();
            $this->batch_rolled_back = false;

            foreach ( $data as $key => $value ) {
                $values[ $key ] = $this->set( $key, $value, $group, $expire );
                $batch_keys[]   = $key;
                if ( $this->batch_rolled_back ) {
                    /*
                    The batch transaction was rolled back under the failed key:
                    * stop here instead of letting later keys run in autocommit. */
                    break;
                }
                /* limit the size of the transaction, hopefully preventing timeouts in other clients */
                if ( --$transaction_size <= 0 ) {
                    if ( ! $this->begin_new_batch() ) {
                        /*
                        begin_new_batch committed the current batch before failing to
                        * begin the next one; those keys keep their recorded results. */
                        foreach ( $batch_keys as $bk ) {
                                $committed[ $bk ] = true;
                        }
                        $this->rollback_quietly();
                        foreach ( $data as $k => $v ) {
                            if ( ! isset( $committed[ $k ] ) ) {
                                $values[ $k ] = false;
                            }
                        }

                        return $values;
                    }
                    foreach ( $batch_keys as $bk ) {
                        $committed[ $bk ] = true;
                    }
                    $batch_keys       = array();
                    $transaction_size = self::TRANSACTION_SIZE_LIMIT;
                }
            }
            if ( $this->batch_rolled_back ) {
                $this->rollback_quietly();
                $uncommitted = array();
                foreach ( $data as $key => $value ) {
                    if ( ! isset( $committed[ $key ] ) ) {
                        $values[ $key ] = false;
                        $uncommitted[]  = $key;
                    }
                }
                $this->resync_batch_keys( $uncommitted, $group );

                return $values;
            }
            $this->commit();
            $this->transaction_active = false;
        } catch ( Exception $ex ) {
            $this->rollback_quietly();
            $this->handle_write_failure( 'set_multiple', $ex );
            /*
            Keys in a rolled-back batch lose any success claim recorded inside
            * the transaction; only keys a successful COMMIT reached keep theirs.
            * Their local copies resync to the surviving persistent state. */
            $uncommitted = array();
            foreach ( $data as $key => $value ) {
                if ( ! isset( $committed[ $key ] ) ) {
                    $values[ $key ] = false;
                    $uncommitted[]  = $key;
                }
            }
            $this->resync_batch_keys( $uncommitted, $group );
        }

        return $values;
    }

    /**
     * Retrieves multiple values from the cache in one call.
     *
     * @param string[]|int[] $input_keys
     * @param string         $group Optional. Where the cache contents are grouped. Default 'default'.
     * @param bool           $force Optional. Whether to force an update of the local cache
     *                                from the persistent cache. Default false.
     *
     * @return array Array of return values, grouped by key. Each value is either
     *               the cache contents on success, or false on failure. Objects are cloned
     *               before putting them in the array.
     * @since 5.5.5
     */
    public function get_multiple( $input_keys, $group = 'default', $force = false ) {
        $values = array();
        if ( count( $input_keys ) <= 1 || $force ) {
            /* Send the degenerate get_multiple calls, and forced calls, to plain old get. That logic is simpler. */
            foreach ( $input_keys as $key ) {
                $values[ $key ] = $this->get( $key, $group, $force );
            }

            return $values;
        }
        $start = hrtime( true );

        $normalized     = array();
        $keys_not_found = array();
        /* Find already-cached keys, pruning down the list of keys to fetch. */
        foreach ( $input_keys as $key ) {
            $name                = $this->normalize_name( $key, $group );
            $normalized [ $key ] = $name;
            if ( array_key_exists( $name, $this->cache ) ) {
                $values [ $key ] = is_object( $this->cache[ $name ] )
                ? clone $this->cache[ $name ]
                : $this->cache[ $name ];
                ++$this->cache_hits;
            } else {
                $keys_not_found[ $key ] = $name;
                $values[ $key ]         = false;
            }
        }

        /* Examine APCu cache for stashed items. */
        if ( $this->apcu_active && count( $keys_not_found ) > 0 ) {
            $keys_not_found_apcu = array();
            foreach ( $keys_not_found as $key => $name ) {
                // TODO this can get an array form of the fetch operation.
                $astart = hrtime( true );
                $val    = apcu_fetch( $this->apcusalt . $name, $success );
                if ( $success ) {
                    if ( is_object( $val ) ) {
                        $val = clone $val;
                    }
                    ++$this->apcu_hits;
                    $this->apcu_fetch_hit_times[] = hrtime( true ) - $astart;

                    $values [ $key ] = $val;
                } else {
                    ++$this->apcu_misses;
                    $this->apcu_fetch_miss_times[] = hrtime( true ) - $astart;
                    $keys_not_found_apcu[ $key ]   = $name;
                }
            }
            $keys_not_found = $keys_not_found_apcu;
        }

        if ( count( $keys_not_found ) <= 1 ) {
            /* Degenerate case after fulfilment from RAM: handle as simple get */
            foreach ( $keys_not_found as $key => $name ) {
                $success = false;
                $data    = $this->get_by_normalized_name( $name, $success );
                if ( $success ) {
                    $values[ $key ] = $data;
                }
            }

            $this->get_multiple_times[] = hrtime( true ) - $start;
            $this->get_multiple_keys [] = count( $input_keys );
            return $values;
        }
        /* split into alpha and numeric keys */
        $alphakeys = array();
        $intkeys   = array();
        foreach ( $keys_not_found as $key => $name ) {
            if ( is_numeric( $key ) && (int) $key == $key && (int) $key > 0 && (int) $key <= $this->intkey_max ) {
                $intkeys [] = (int) $key;
                /* Temporarily mark all the numeric keys as missing. We clear these later when finding them. */
                $this->not_in_persistent_cache [ $normalized[ $key ] ] = true;
            } else {
                $alphakeys [ $key ] = $name;
            }
        }
        try {
            /* Get the consecutive integer key runs */
            $runs = $this->runs( $intkeys, $this->erode_gaps );

            /* use a transaction to accelerate get_multiple */
            $begun = $this->begin();
            $this->transaction_active = $begun;
            $transaction_size = self::TRANSACTION_SIZE_LIMIT;

            /* Start by loading the consecutive runs of int keys */
            foreach ( $runs as $first => $last ) {
                $stmt = $this->getrange_stmt;
                $stmt->bindValue( ':first', $normalized[ $first ], SQLITE3_TEXT );
                $stmt->bindValue( ':last', $normalized[ $last ], SQLITE3_TEXT );
                $resultset = $stmt->execute();
                while ( true ) {
                    $row = $resultset->fetchArray( SQLITE3_NUM );
                    if ( ! $row ) {
                        break;
                    }
                    ++$this->persistent_hits;
                    $name                 = $row[0];
                    $this->cache[ $name ] = $this->reconstitute( $row[1] );

                    $expires = $row[2];
                    if ( $expires < self::NOEXPIRE_TIMESTAMP_OFFSET ) {
                        $expires -= $this->start_time;
                    } else {
                        $expires = DAY_IN_SECONDS;
                    }
                    if ( $expires > 0 ) {
                            /* Item has not expired */
                            ++$this->persistent_hits;
                            $this->cache[ $name ] = $this->reconstitute( $row[1] );
                            unset( $this->not_in_persistent_cache[ $name ] );

                        if ( $this->apcu_active ) {
                            $astart = hrtime( true );
                            apcu_store( $this->apcusalt . $name, $this->cache[ $name ], $expires );
                            $this->apcu_store_times[] = hrtime( true ) - $astart;

                        }
                    }
                }
                $resultset->finalize();
                /* limit the size of the transaction, hopefully preventing timeouts in other clients */
                if ( --$transaction_size <= 0 ) {
                    if ( $begun ) {
                        $begun = $this->begin_new_batch();
                    }
                    $transaction_size = self::TRANSACTION_SIZE_LIMIT;
                }
            }
            /* Do the alpha keys, if any */
            foreach ( $alphakeys as $key => $name ) {
                if ( false === $values[ $key ] ) {
                    $success = false;
                    $data    = $this->get_by_normalized_name( $name, $success );
                    if ( $success ) {
                        $values[ $key ] = $data;
                    }
                    /* limit the size of the transaction, hopefully preventing timeouts in other clients */
                    if ( --$transaction_size <= 0 ) {
                        if ( $begun ) {
                            $begun = $this->begin_new_batch();
                        }
                        $transaction_size = self::TRANSACTION_SIZE_LIMIT;
                    }
                }
            }
            foreach ( $intkeys as $key ) {
                if ( false === $values[ $key ] ) {
                    $success = false;
                    $data    = $this->get_by_normalized_name( $normalized[ $key ], $success );
                    if ( $success ) {
                        $values[ $key ] = $data;
                    }
                    /* limit the size of the transaction, hopefully preventing timeouts in other clients */
                    if ( --$transaction_size <= 0 ) {
                        if ( $begun ) {
                            $begun = $this->begin_new_batch();
                        }
                        $transaction_size = self::TRANSACTION_SIZE_LIMIT;
                    }
                }
            }
            if ( $begun ) {
                $this->commit();
            }
            $this->transaction_active = false;
        } catch ( Exception $ex ) {
            $this->rollback_quietly();
            /*
            A failed snapshot read degrades to the values already gathered, with
            * unfetched keys reported as misses. Only corruption is fatal here. */
            $this->handle_write_failure( 'get_multiple', $ex );
        }
        $this->get_multiple_keys []  = count( $input_keys );
        $this->get_multiple_times [] = hrtime( true ) - $start;

        return $values;
    }

    /**
     * Get the cache row name for a key and group.
     *
     * Notice that numeric keys have leading zeros applied so we can do range queries.
     *
     * @param int|string $key Key name.
     * @param string     $group Group name, default = 'default'.
     *
     * @return string
     */
    private function normalize_name( $key, $group ) {
        if ( is_numeric( $key ) && (int) $key == $key && (int) $key >= 0 && (int) $key <= $this->intkey_max ) {
            $key = self::INTKEY_SENTINEL . str_pad( $key, 1 + $this->intkey_length, '0', STR_PAD_LEFT );
        }

        if ( $this->multisite && ! isset( $this->global_groups[ $group ] ) ) {
            $key = $this->blog_prefix . $key;
        }
        if ( empty( $group ) ) {
            $group = 'default';
        }

        return $group . '|' . $key;
    }

    /**
     * Retrieves the cache contents, if it exists.
     *
     * The contents will be first attempted to be retrieved by searching by the
     * key in the cache group. If the cache is hit (success) then the contents
     * are returned.
     *
     * On failure, the number of cache misses will be incremented.
     *
     * @param int|string $key The key under which the cache contents are stored.
     * @param string     $group Optional. Where the cache contents are grouped. Default 'default'.
     * @param bool       $force Optional. Whether to force an update of the local cache
     *                                from the persistent cache. Default false.
     * @param bool       $found Optional. Whether the key was found in the cache (passed by reference).
     *                                Disambiguates a return of false, a storable value. Default null.
     *
     * @return mixed|false The cache contents on success, false on failure to retrieve contents.
     * @since 2.0.0
     */
    public function get( $key, $group = 'default', $force = false, &$found = null ) {
        if ( --$this->get_depth <= 0 ) {
            return false;
        }

        if ( ! $this->is_valid_key( $key ) ) {
            ++$this->get_depth;

            return false;
        }

        $start = hrtime( true );
        $name  = $this->normalize_name( $key, $group );

        if ( $force ) {
            unset( $this->cache[ $name ] );
            unset( $this->not_in_persistent_cache[ $name ] );
        }

        try {
            if ( array_key_exists( $name, $this->cache ) ) {
                $found = true;
                ++$this->cache_hits;
                ++$this->get_depth;

                return is_object( $this->cache[ $name ] ) ? clone( $this->cache[ $name ] ) : $this->cache[ $name ];
            }
            if ( $this->cache_item_exists( $name ) ) {
                $found = true;
                ++$this->cache_hits;
                ++$this->get_depth;

                $this->get_times[] = hrtime( true ) - $start;

                return is_object( $this->cache[ $name ] ) ? clone( $this->cache[ $name ] ) : $this->cache[ $name ];
            }
        } catch ( Exception $ex ) {
            /* Busy is a miss here too; only corruption unlinks and ends the request. */
            $this->handle_write_failure( 'get', $ex );

            ++$this->get_depth;

            return false;
        }

        $found = false;
        $this->cache_misses++;

        ++$this->get_depth;

        return false;
    }

    /**
     * Retrieves the cache contents, if it exists.
     *
     * The contents will be first attempted to be retrieved by searching by the
     * key in the cache group. If the cache is hit (success) then the contents
     * are returned.
     *
     * On failure, the number of cache misses will be incremented.
     *
     * @param string $name Normalized name.
     * @param bool   $found Whether the key was found in the cache (passed by reference). Disambiguates a return of false, a storable value.
     *
     * @return mixed|false The cache contents -- clones of objects -- on success, false on failure to retrieve contents.
     * @since 2.0.0
     */
    private function get_by_normalized_name( $name, &$found ) {
        if ( --$this->get_depth <= 0 ) {
            $found = false;
            return false;
        }
        try {
            if ( array_key_exists( $name, $this->cache ) || $this->cache_item_exists( $name ) ) {
                ++$this->cache_hits;
                ++$this->get_depth;
                $found = true;

                return is_object( $this->cache[ $name ] ) ? clone( $this->cache[ $name ] ) : $this->cache[ $name ];
            }
        } catch ( Exception $ex ) {
            /* Busy is a miss here too; only corruption unlinks and ends the request. */
            $this->handle_write_failure( 'get_by_normalized_name', $ex );

            ++$this->get_depth;

            $found = false;
            return false;
        }
        $this->cache_misses++;
        ++$this->get_depth;

        $found = false;
        return false;
    }

    /**
     * Deletes multiple values from the cache in one call.
     *
     * @param array  $keys Array of keys to be deleted.
     * @param string $group Optional. Where the cache contents are grouped. Default empty.
     *
     * @return bool[] Array of return values, grouped by key. Each value is either
     *                true on success, or false if the contents were not deleted.
     * @since 6.0.0
     */
    public function delete_multiple( array $keys, $group = '' ) {
        if ( 0 === count( $keys ) ) {
            return array();
        }
        $values = array();

        /* use a transaction to accelerate delete_multiple */
        try {
            if ( ! $this->begin( true ) ) {
                foreach ( $keys as $key ) {
                    $values[ $key ] = false;
                }

                return $values;
            }
            $this->transaction_active = true;
            $transaction_size         = self::TRANSACTION_SIZE_LIMIT;
            $committed                = array();
            $batch_keys               = array();
            $this->batch_rolled_back  = false;

            foreach ( $keys as $key ) {
                $values[ $key ] = $this->delete( $key, $group );
                $batch_keys[]   = $key;
                if ( $this->batch_rolled_back ) {
                    /*
                    The batch transaction was rolled back under the failed key:
                    * stop here instead of letting later keys run in autocommit. */
                    break;
                }
                /* limit the size of the transaction, hopefully preventing timeouts in other clients */
                if ( --$transaction_size <= 0 ) {
                    if ( ! $this->begin_new_batch() ) {
                        /*
                        begin_new_batch committed the current batch before failing to
                        * begin the next one; those keys keep their recorded results. */
                        foreach ( $batch_keys as $bk ) {
                                $committed[ $bk ] = true;
                        }
                        $this->rollback_quietly();
                        foreach ( $keys as $k ) {
                            if ( ! isset( $committed[ $k ] ) ) {
                                $values[ $k ] = false;
                            }
                        }

                        return $values;
                    }
                    foreach ( $batch_keys as $bk ) {
                        $committed[ $bk ] = true;
                    }
                    $batch_keys           = array();
                    $transaction_size     = self::TRANSACTION_SIZE_LIMIT;
                }
            }
            if ( $this->batch_rolled_back ) {
                $this->rollback_quietly();
                $uncommitted = array();
                foreach ( $keys as $key ) {
                    if ( ! isset( $committed[ $key ] ) ) {
                        $values[ $key ] = false;
                        $uncommitted[]  = $key;
                    }
                }
                $this->resync_batch_keys( $uncommitted, $group );

                return $values;
            }
            $this->commit();
            $this->transaction_active = false;
        } catch ( Exception $ex ) {
            $this->rollback_quietly();
            $this->handle_write_failure( 'delete_multiple', $ex );
            /*
            Keys in a rolled-back batch lose any success claim recorded inside
            * the transaction; only keys a successful COMMIT reached keep theirs.
            * Their local marks resync so restored rows are visible again. */
            $uncommitted = array();
            foreach ( $keys as $key ) {
                if ( ! isset( $committed[ $key ] ) ) {
                    $values[ $key ] = false;
                    $uncommitted[]  = $key;
                }
            }
            $this->resync_batch_keys( $uncommitted, $group );
        }

        return $values;
    }

    /**
     * Removes the contents of the cache key in the group.
     *
     * If the cache key does not exist in the group, then nothing will happen.
     *
     * @param int|string $key What the contents in the cache are called.
     * @param string     $group Optional. Where the cache contents are grouped. Default 'default'.
     * @param bool       $deprecated Optional. Unused. Default false.
     *
     * @return bool True on success, false if the contents were not deleted.
     * @since 2.0.0
     */
    public function delete( $key, $group = 'default', $deprecated = false ) {
        if ( ! $this->is_valid_key( $key ) ) {
            return false;
        }

        $name = $this->normalize_name( $key, $group );
        unset( $this->cache[ $name ] );

        $deleted = $this->delete_by_name( $name );
        if ( ! $deleted ) {
            /*
            The persistent row still exists: forget the not-in-persistent mark
            * the failed attempt recorded, so the next read reloads the row
            * instead of reporting a false miss. */
            unset( $this->not_in_persistent_cache[ $name ] );
        }

        return $deleted;
    }

    /**
     *  Flush a group from the APCu cache.
     *
     * @param string $group to clear from APCu cache.
     *
     * @return void
     */
    public function apcu_clear_cache_group( $group ) {
        /* Immediate cache group purge. */
        if ( $this->apcu_active ) {
            foreach ( new APCUIterator( '/^' . preg_quote( $this->apcusalt . $group . '|', '/' ) . '/', APC_ITER_KEY ) as $item ) {
                apcu_delete( $item['key'] );
            }
        }
        /* Deferred cache clear if we're in CLI context. */
        if ( $this->apcu_supported ) {
            $this->set_flag();
        }
    }

    /**
     *  Clear the APCu cache.
     *
     * @return void
     */
    public function apcu_clear_cache() {
        /* Immediate cache clear. */
        if ( $this->apcu_active ) {
            foreach ( new APCUIterator( '/^' . preg_quote( $this->apcusalt, '/' ) . '/', APC_ITER_KEY ) as $item ) {
                apcu_delete( $item['key'] );
            }
        }
        /* Deferred cache clear if we're in CLI context. */
        if ( $this->apcu_supported ) {
            $this->set_flag();
        }
    }

    /**
     * Delete the oldest elements until the size falls below the target size.
     *
     * This uses a least-recently-UPDATED approach to aging the elements. A least-recently-USED
     * approach requires writing the time of use to the cache with every access, and that
     * is too expensive.
     *
     * @param int $target_size Desired size in bytes.
     * @param int $current_size Current size in bytes.
     *
     * @return void
     */
    public function sqlite_delete_old( $target_size, $current_size ) {
        $horizon = null;
        if ( ! $this->sqlite ) {
            return;
        }
        try {
            if ( $target_size < $current_size ) {
                $resultset = $this->sqlite_load_sizes();
                if ( ! $resultset ) {
                    return;
                }
                while ( true ) {
                    $row = $resultset->fetchArray( SQLITE3_NUM );
                    if ( ! $row ) {
                        break;
                    }
                    /* Find the time horizon that will delete enough entries */
                    $horizon      = $row[1];
                    $current_size -= $row[0];
                    if ( $current_size <= $target_size ) {
                        break;
                    }
                }
                $resultset->finalize();
                if ( ! $horizon ) {
                    return;
                }
                $object_cache = self::OBJECT_CACHE_TABLE;
                $offset       = $this->noexpire_timestamp_offset;
                $limit        = self::TRANSACTION_SIZE_LIMIT;
                $hit          = $limit;
                $cleared      = false;

                while ( $hit >= $limit ) {
                    if ( ! $cleared ) {
                        /* Clear the APCu cache when we bulk-delete entries from SQLite. */
                        $this->apcu_clear_cache();
                        $cleared = true;
                    }
                    $sql = "DELETE FROM $object_cache WHERE name IN (SELECT name FROM $object_cache WHERE expires >= $offset AND expires <= $horizon LIMIT $limit)";
                    $this->sqlite->exec( $sql );
                    $hit = $this->sqlite->changes();
                }
                if ( $cleared ) {
                    /* Clear the APCu cache again after bulk delete to avoid a race condition. */
                    $this->apcu_clear_cache();
                }
                $this->sqlite->exec( 'PRAGMA optimize;' );
            }
            $this->checkpoint( 'TRUNCATE' );
        } catch ( Exception $ex ) {
            /* Empty, intentionally. */
        }
    }

    /**
     * Delete from the persistent cache.
     *
     * @param string $name What to call the contents in the cache.
     *
     * @return bool True if the delete was executed, false if it failed.
     */
    private function delete_by_name( $name ) {
        $exception                              = null;
        $retries                                = $this->retries;
        $retry_time                             = $this->retry_time_us;
        $stmt                                   = $this->deleteone_stmt;
        $this->not_in_persistent_cache[ $name ] = true;
        $start                                  = hrtime( true );
        while ( $retries-- > 0 ) {
            try {
                $stmt->bindValue( ':name', $name, SQLITE3_TEXT );
                $result = $stmt->execute();
                $result->finalize();
                $this->delete_times[] = hrtime( true ) - $start;
                if ( $this->apcu_active ) {
                    /*
                    Only now that the persistent row is gone: a refused delete
                    * leaves the APCu copy consistent with the surviving row. */
                    apcu_delete( $this->apcusalt . $name );
                }

                return true;
            } catch ( Exception $ex ) {
                $exception = $ex;
                if ( ! $this->is_busy_error( $ex ) ) {
                    if ( $this->transaction_active ) {
                        /*
                        As in put_by_name: a non-busy failure inside a batch
                        * transaction means the batch was rolled back under this
                        * statement; the batch loop must stop here. */
                        $this->batch_rolled_back = true;
                    }
                    break;
                }
            }
            usleep( $retry_time );
            $retry_time += $retry_time;
        }
        if ( $exception ) {
            $this->handle_write_failure( 'delete_by_name', $exception );
        }

        return false;
    }

    /**
     * Increments numeric cache item's value.
     *
     * @param int|string $key The cache key to increment.
     * @param int        $offset Optional. The amount by which to increment the item's value.
     *                                  Default 1.
     * @param string     $group Optional. The group the key is in. Default 'default'.
     *
     * @return int|false The item's new value on success, false on failure.
     * @since 3.3.0
     */
    public function incr( $key, $offset = 1, $group = 'default' ) {
        if ( ! $this->is_valid_key( $key ) ) {
            return false;
        }

        $name   = $this->normalize_name( $key, $group );
        $offset = (int) $offset;

        if ( ! $this->incr_stmt ) {
            return $this->incr_transactional( $name, $offset );
        }

        /*
        * One atomic UPDATE statement. It reads the value stored in SQLite, never the
        * in-request PHP copy, so a value loaded earlier in this request cannot lose
        * bumps made by other requests in the meantime. A missing or expired item
        * updates no row and returns false, matching the previous behaviour.
        */
        $exception  = null;
        $retries    = $this->retries;
        $retry_time = $this->retry_time_us;
        $done       = false;
        while ( $retries-- > 0 ) {
            $this->incr_callback_seen  = false;
            $this->incr_callback_value = null;
            try {
                $stmt = $this->incr_stmt;
                $stmt->bindValue( ':name', $name, SQLITE3_TEXT );
                $stmt->bindValue( ':offset', $offset, SQLITE3_INTEGER );
                $result = $stmt->execute();
                $result->finalize();
                $done = true;
                break;
            } catch ( Exception $ex ) {
                $exception = $ex;
                if ( ! $this->is_busy_error( $ex ) ) {
                    break;
                }
                if ( $retries <= 0 ) {
                    break;
                }
                usleep( $retry_time );
                $retry_time += $retry_time;
            }
        }
        if ( ! $done ) {
            /*
            Locked past the retry window, or another failure: report false. Only a
            * corruption-class error deletes the cache files and ends the request. */
            $this->handle_write_failure( 'incr', $exception );

            return false;
        }

        if ( ! $this->incr_callback_seen ) {
            /* The SQL function never ran, so the UPDATE matched no live row. */
            unset( $this->cache[ $name ] );
            $this->not_in_persistent_cache[ $name ] = true;

            return false;
        }

        $new                    = $this->incr_callback_value;
        $this->cache[ $name ]   = $new;
        unset( $this->not_in_persistent_cache[ $name ] );
        if ( $this->apcu_active ) {
            /* Drop any APCu copy so the next read in any request reloads the incremented value. */
            apcu_delete( $this->apcusalt . $name );
        }

        return $new;
    }

    /**
     * Increment fallback for connections without createFunction support.
     * The read-modify-write runs inside one BEGIN IMMEDIATE transaction, and the
     * local in-request copy is discarded first so the value read is the stored one.
     *
     * @param string $name   Normalized cache name.
     * @param int    $offset The amount to add (negative to decrement).
     *
     * @return int|float|false The item's new value on success, false on failure.
     */
    private function incr_transactional( $name, $offset ) {
        $started_here = ! $this->transaction_active;
        if ( $started_here ) {
            try {
                if ( ! $this->begin( true ) ) {
                    return false;
                }
            } catch ( Exception $ex ) {
                $this->handle_write_failure( 'incr', $ex );

                return false;
            }
            $this->transaction_active = true;
        }
        unset( $this->cache[ $name ] );
        if ( $this->cache_item_not_exists( $name ) ) {
            if ( $started_here ) {
                $this->commit();
                $this->transaction_active = false;
            }

            return false;
        }

        if ( ! is_numeric( $this->cache[ $name ] ) ) {
            $this->cache[ $name ] = 0;
        }
        $this->cache[ $name ] += $offset;
        if ( $this->cache[ $name ] < 0 ) {
            $this->cache[ $name ] = 0;
        }

        /* Maintain the original TTL on these incremented items. */
        $expires = $this->get_expiration_by_name( $name );
        $written = true;
        if ( false !== $expires ) {
            $written = $this->put_by_name( $name, $this->cache[ $name ], $expires );
        }

        if ( $started_here ) {
            $this->commit();
            $this->transaction_active = false;
        }

        return $written ? $this->cache[ $name ] : false;
    }

    /**
     * Decrements numeric cache item's value.
     *
     * @param int|string $key The cache key to decrement.
     * @param int        $offset Optional. The amount by which to decrement the item's value.
     *                                  Default 1.
     * @param string     $group Optional. The group the key is in. Default 'default'.
     *
     * @return int|false The item's new value on success, false on failure.
     * @since 3.3.0
     */
    public function decr( $key, $offset = 1, $group = 'default' ) {
        return $this->incr( $key, - $offset, $group );
    }

    /**
     * Checkpoint and immediately vacuum.
     *
     * @return bool True on success, false when refused (for example the cache file stayed locked past its busy timeout).
     */
    public function vacuum() {
        try {
            if ( ! $this->checkpoint( 'TRUNCATE' ) ) {
                return false;
            }
            $this->sqlite->exec( 'VACUUM;' );
        } catch ( Exception $ex ) {
            $this->handle_write_failure( 'vacuum', $ex );

            return false;
        }

        return true;
    }

    /**
     * Clears the object cache of all data.
     *
     * @param bool $vacuum True to do a VACUUM operation.
     *
     * @return bool True on success, false when the flush was refused (for example the cache file stayed locked past its busy timeout).
     * @since 2.0.0
     */
    public function flush( $vacuum = false ) {
        try {
            $selective =
            defined( 'WP_SQLITE_OBJECT_CACHE_SELECTIVE_FLUSH' ) ? WP_SQLITE_OBJECT_CACHE_SELECTIVE_FLUSH : null;

            if ( $selective && is_array( $this->unflushable_groups ) && count( $this->unflushable_groups ) > 0 ) {
                $clauses = array();
                foreach ( $this->unflushable_groups as $unflushable_group ) {
                    $unflushable_group = sanitize_key( $unflushable_group );
                    $clauses []        = "(name NOT LIKE '$unflushable_group|%')";
                }
                /* @noinspection SqlConstantCondition, SqlConstantExpression */
                $limit = self::TRANSACTION_SIZE_LIMIT;
                $hit   = $limit;
                /*
                Best-effort housekeeping before the delete: a refused checkpoint
                 * is logged inside checkpoint() and does not refuse the flush. */
                $this->checkpoint();
                $sql = 'DELETE FROM ' . $this->cache_table_name . ' WHERE name IN (SELECT name FROM ' . $this->cache_table_name . ' WHERE ' . implode( ' AND ', $clauses ) . ' LIMIT ' . $limit . ');';
                while ( $hit >= $limit ) {
                    $this->sqlite->exec( $sql );
                    $hit = $this->sqlite->changes();
                }
            } else {
                /* SQLite's TRUNCATE TABLE equivalent */
                $sql = 'DELETE FROM ' . $this->cache_table_name . ';';
                $this->sqlite->exec( $sql );
            }
            /*
            The persistent rows are gone: only now mirror that in the local and
            * APCu copies, so a refused flush leaves every layer consistent with
            * the rows that are still there. */
            $this->apcu_clear_cache();
            $this->cache                   = array();
            $this->not_in_persistent_cache = array();
            /*
            Flush checkpoint contract: once the DELETE has landed the flush
            * has happened, so checkpointing is best-effort housekeeping from
            * here (a refusal is logged inside checkpoint()) - mirroring how
            * flush(true) below ignores a refused vacuum. The flush verdict is
            * decided by the delete, never by its checkpoints. */
            $this->checkpoint( 'TRUNCATE' );
            $this->sqlite->exec( 'PRAGMA optimize' );

            if ( $vacuum ) {
                /*
                Housekeeping after a landed flush: a refused vacuum does not
                * un-flush the rows, so its result does not change this return. */
                $this->vacuum();
            }
        } catch ( Exception $ex ) {
            /*
            Busy is not corruption: report the refused flush honestly and leave
            * the files alone. Only a corruption-class error recreates the cache.
            * Some delete batches may already have landed before the refusal:
            * resync every layer so no landed deletion keeps being served. */
            $this->handle_write_failure( 'flush failure', $ex );
            $this->resync_after_refused_flush();

            return false;
        }

        return true;
    }

    /**
     * Resync every cache layer after a refused flush: clear the local and
     * APCu copies and forget not-in-persistent marks, so the next read in
     * any layer reloads the surviving persistent state (landed batches gone,
     * unlanded batches and unflushable groups still present).
     *
     * @return void
     */
    private function resync_after_refused_flush() {
        $this->apcu_clear_cache();
        $this->cache                   = array();
        $this->not_in_persistent_cache = array();
    }

    /**
     * Clears the in-memory cache of all data leaving the external cache untouched.
     *
     * @return bool Always returns true.
     * @throws Exception Announce SQLite failure.
     * @since 2.0.0
     */
    public function flush_runtime() {
        $this->cache                   = array();
        $this->not_in_persistent_cache = array();
        /* Reset time horizon for subsequent fetches, for more precise expirations. */
        $now = time();
        if ( $now > $this->start_time ) {
            /* The current time is later than the start time. possibly due to sleep or some slow operation. */
            $this->start_time = $now;
            $this->prepare_statements( $this->cache_table_name );
            /* APCu expiration is bound to the pageview start time. So clean up expired items. */
            if ( $this->apcu_active ) {
                foreach ( new APCUIterator( '/^' . preg_quote( $this->apcusalt, '/' ) . '/', APC_ITER_KEY | APC_ITER_CTIME | APC_ITER_TTL ) as $item ) {
                    if ( $item['ttl'] !== 0 && is_numeric( $item['creation_time'] ) && $item['creation_time'] + $item['ttl'] <= $now ) {
                        apcu_delete( $item['key'] );
                    }
                }
            }

            /* Deferred cache clear if we're in CLI context. */
            if ( $this->apcu_supported ) {
                $this->set_flag();
            }
        }
        return true;
    }

    /**
     * Removes all cache items in a group.
     *
     * @param string $group Name of group to remove from cache.
     *
     * @return bool True on success, false when the flush was refused.
     * @since 6.1.0
     */
    public function flush_group( $group ) {
        try {
            $names_to_flush = array();
            $prefix         = $group . '|';
            foreach ( $this->cache as $name => $data ) {
                if ( str_starts_with( $name, $prefix ) ) {
                    $names_to_flush [] = $name;
                }
            }
            $stmt = $this->deletegroup_stmt;
            $stmt->bindValue( ':group', $prefix, SQLITE3_TEXT );
            $result = $stmt->execute();
            $result->finalize();
            /*
            Persistent rows are gone: only now clear the APCu copies, so a
            * refused flush_group leaves APCu consistent with the rows. */
            $this->apcu_clear_cache_group( $group );
        } catch ( Exception $ex ) {
            /*
            Busy is not corruption: report false and keep the local entries that
            * still match the persistent rows. Only corruption is fatal here. */
            $this->handle_write_failure( 'flush_group', $ex );

            return false;
        }
        foreach ( $names_to_flush as $name ) {
            unset( $this->cache[ $name ] );
            $this->not_in_persistent_cache[ $name ] = true;
        }
        unset( $names_to_flush );

        return true;
    }

    /**
     * Sets the list of groups not to flushed cached.
     *
     * @param array $groups List of groups that are unflushable.
     */
    public function add_unflushable_groups( $groups ) {
        $groups = (array) $groups;

        $this->unflushable_groups = array_unique( array_merge( $this->unflushable_groups, $groups ) );
        $this->cache_group_types();
    }

    /**
     * Sets the list of global cache groups.
     *
     * @param string|string[] $groups List of groups that are global.
     *
     * @since 3.0.0
     */
    public function add_global_groups( $groups ) {
        $groups = (array) $groups;

        $groups              = array_fill_keys( $groups, true );
        $this->global_groups = array_merge( $this->global_groups, $groups );

        $this->cache_group_types();
    }

    /**
     * Switches the internal blog ID.
     *
     * This changes the blog ID used to create keys in blog specific groups.
     *
     * @param int $blog_id Blog ID.
     *
     * @since 3.5.0
     */
    public function switch_to_blog( $blog_id ) {
        $blog_id           = (int) $blog_id;
        $this->blog_prefix = $this->multisite ? $blog_id . ':' : '';
    }

    /**
     * Resets cache keys.
     *
     * @since 3.0.0
     *
     * @deprecated 3.5.0 Use WP_Object_Cache::switch_to_blog()
     * @see switch_to_blog()
     */
    public function reset() {
        _deprecated_function( __FUNCTION__, '3.5.0', 'WP_Object_Cache::switch_to_blog()' );

        // Clear out non-global caches since the blog ID has changed.
        $names_to_flush = array();
        foreach ( $this->cache as $name => $data ) {
            $splits = explode( '|', $name, 2 );
            if ( 2 === count( $splits ) ) {
                $group = $splits[0];
                if ( ! isset( $this->global_groups[ $group ] ) ) {
                    $names_to_flush[] = $name;
                }
            }
        }
        foreach ( $names_to_flush as $name ) {
            unset( $this->cache[ $name ] );
            $this->not_in_persistent_cache[ $name ] = true;
        }
    }

    /**
     * Echoes the stats of the caching.
     *
     * Gives the cache hits, and cache misses. Also prints every cached group,
     * key and the data.
     *
     * @since 2.0.0
     */
    public function stats() {
	  // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<p><strong>Cache Hits:</strong> ' . (int) $this->cache_hits . '<br />';
        echo '<p><strong>Cache Misses:</strong> ' . (int) $this->cache_misses . '<br />';
        echo '<p><strong>APCu Hits:</strong> ' . (int) $this->apcu_hits . '<br />';
        echo '<strong>APCu Misses:</strong> ' . (int) $this->apcu_misses . '<br /></p>' . PHP_EOL;
	  // phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * Return the cache type. For use by "wp-cli cache type" and other display code.
     *
     * @return string The type of cache, "SQLite".
     */
    public function get_cache_type() {
        return $this->apcu_active ? 'APCu|SQLite' : 'SQLite';
    }

    /**
     * Checks if the given group is part the ignored group array
     *
     * @param string $group Name of the group to check, pre-sanitized.
     *
     * @return bool
     */
    protected function is_ignored_group( $group ) {
        return $this->is_group_of_type( $group, 'ignored' );
    }

    /**
     * Checks the type of the given group
     *
     * @param string $group Name of the group to check, pre-sanitized.
     * @param string $type Type of the group to check.
     *
     * @return bool
     */
    private function is_group_of_type( $group, $type ) {
        return isset( $this->group_type[ $group ] ) && $this->group_type[ $group ] === $type;
    }

    private static function strip_special( $message ) {
        return preg_replace( '/[^-_.$@!&* 0-9A-Za-z]/', '_', $message ?: '' );
    }

    /**
     * Checks if the given group is part the global group array
     *
     * @param string $group Name of the group to check, pre-sanitized.
     *
     * @return bool
     */
    protected function is_global_group( $group ) {
        return $this->is_group_of_type( $group, 'global' );
    }

    /**
     * Get the names of the SQLite files.
     *
     * Notice there are, possibly, multiple files used to hold sqlite data.
     *
     * @param string|null $path SQLite file pathname, default the one in use.
     *
     * @return Generator Name of one of the possible SQLite files.
     */
    public function sqlite_files( $path = null ) {
        $path = null === $path ? $this->sqlite_path : $path;
        foreach ( array( '', '-shm', '-wal', '-wal2', '-journal' ) as $suffix ) {
            yield $path . $suffix;
        }
    }

    /**
     * Delete cache files that earlier versions kept in wp-content under a guessable name.
     *
     * Some web servers send those files to anyone who asks for them. This runs on every
     * open because, after an update, PHP can keep running the old drop-in from opcache
     * for a while, and that drop-in creates the files again.
     *
     * @return void
     */
    public function delete_legacy_files() {
        if ( defined( 'WP_SQLITE_OBJECT_CACHE_DB_FILE' ) ) {
            return;
        }
        foreach ( array( '', '-a' ) as $suffix ) {
            $legacy = WP_CONTENT_DIR . '/.ht.object-cache.' . $suffix . '.sqlite';
            if ( @file_exists( $legacy ) ) {
                foreach ( $this->sqlite_files( $legacy ) as $file ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                    @unlink( $file );
                }
            }
        }
    }

    /**
     * Delete sqlite files in hopes of recovering from trouble.
     *
     * @param int $retries
     *
     * @return void
     */
    private function delete_offending_files( $retries = 0 ) {
        $this->apcu_clear_cache();
        try {
		  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( "sqlite_object_cache failure, unlinking sqlite files to retry. $retries" );
            ob_start();
            foreach ( $this->sqlite_files() as $file ) {
                if ( @file_exists( realpath( $file ) ) ) {
				  // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                    @unlink( realpath( $file ) );
                }
            }
            ob_end_clean();
        } catch ( Exception $e ) {
		  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( 'sqlite_object_cache cleanup failure: ' . $e->getMessage() );
        }
    }

    /**
     * Checkpoint the WAL log, incorporating it into the database.
     *
     * This should be done infrequently, but frequently enough so that the log doesn't just keep getting
     * bigger in busy sites with lots of concurrency.
     *
     * @param string $arg 'TRUNCATE' to remove WAL file or, the default, 'RESTART' to re-use it.
     *
     * @return bool True if the checkpoint ran, false if it was refused.
     */
    private function checkpoint( $arg = 'RESTART' ) {
        $start = hrtime( true );
        try {
            $stmt   = $this->sqlite->prepare( "PRAGMA wal_checkpoint($arg)" );
            $result = $stmt->execute();
            $row    = $result->fetchArray( SQLITE3_NUM );
            $result->finalize();
        } catch ( Exception $ex ) {
            /*
            A refused checkpoint (busy past the timeout) is housekeeping lost,
            * not a failed request: log it, classify corruption as fatal, and
            * report false so callers like close() and vacuum() stay alive. */
            $this->handle_write_failure( 'checkpoint', $ex );

            return false;
        }
        if ( $row && 1 === (int) $row[0] ) {
            /*
            Refused without an exception: a reader snapshot blocks the
            * checkpoint (busy column 1) while the statement itself succeeds.
            * Log the refusal and report false; callers decide what a refused
            * checkpoint means for their operation. */
            $this->error_log( 'checkpoint refused (busy): wal_checkpoint(' . $arg . ') could not complete' );

            return false;
        }
        $this->checkpoint_times[] = 0.000001 * ( hrtime( true ) - $start );

        return true;
    }

    /**
     * Set a named flag.
     *
     * @param $name string The name of the flag. Default: 'insert'.
     *
     * @return bool true if the flag was already set, false if it wasn't.
     */
    public function set_flag( $name = 'insert' ) {
        try {
            if ( ! $this->setflag_stmt ) {
                $tbl                = $this->flags_table_name;
                $this->setflag_stmt =
                $this->sqlite->prepare( "INSERT OR IGNORE INTO $tbl (name) VALUES (:name );" );
            }
            $stmt = $this->setflag_stmt;
            $stmt->bindValue( ':name', $name, SQLITE3_TEXT );
            $result  = $stmt->execute();
            $already = 0 === $this->sqlite->changes();
            $result->finalize();
        } catch ( Exception $ex ) {
            /*
            Busy past the timeout reports false instead of throwing into CLI
            * and deferred-clear callers; only corruption is fatal here. */
            $this->handle_write_failure( 'set_flag', $ex );

            return false;
        }
        return $already;
    }

    /**
     * Clear a named flag.
     *
     * @param $name string The name of the flag. Default: 'insert'.
     *
     * @return bool true if the flag was set, false if it wasn't.
     */
    public function clear_flag( $name = 'insert' ) {
        try {
            if ( ! $this->clearflag_stmt ) {
                $tbl                  = $this->flags_table_name;
                $this->clearflag_stmt =
                $this->sqlite->prepare( "DELETE FROM $tbl WHERE name = :name;" );
            }
            $stmt = $this->clearflag_stmt;
            $stmt->bindValue( ':name', $name, SQLITE3_TEXT );
            $result  = $stmt->execute();
            $already = 1 === $this->sqlite->changes();
            $result->finalize();
        } catch ( Exception $e ) {
            /*
            Busy past the timeout reports false instead of dying; only a
            * corruption-class error deletes the files and ends the request. */
            $this->handle_write_failure( 'clear_flag', $e );

            return false;
        }
        return $already;
    }
}

/**
 * Object Cache API
 *
 * @link https://developer.wordpress.org/reference/classes/wp_object_cache/
 *
 * @package WordPress
 * @subpackage Cache
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * Sets up Object Cache Global and assigns it.
 *
 * @throws RuntimeException If we cannot write the db file into the specified directory.
 * @since 2.0.0
 *
 * @global WP_Object_Cache $wp_object_cache
 */
function wp_cache_init() {
    $message = WP_Object_Cache::has_sqlite();
    if ( true === $message ) {
        // We need to override this WordPress global in order to inject our cache.
	  // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $GLOBALS['wp_object_cache'] = new WP_Object_Cache();
    } else {
        WP_Object_Cache::drop_dead( $message );
    }
}

/**
 * Adds data to the cache, if the cache key doesn't already exist.
 *
 * @param int|string $key The cache key to use for retrieval later.
 * @param mixed      $data The data to add to the cache.
 * @param string     $group Optional. The group to add the cache to. Enables the same key
 *                               to be used across groups. Default empty.
 * @param int        $expire Optional. When the cache data should expire, in seconds.
 *                                  Default 0 (no expiration).
 *
 * @return bool True on success, false if cache key and group already exist.
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 2.0.0
 *
 * @see WP_Object_Cache::add()
 */
function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
    global $wp_object_cache;

    return $wp_object_cache->add( $key, $data, $group, (int) $expire );
}

/**
 * Adds multiple values to the cache in one call.
 *
 * @param array  $data Array of keys and values to be set.
 * @param string $group Optional. Where the cache contents are grouped. Default empty.
 * @param int    $expire Optional. When to expire the cache contents, in seconds.
 *                          Default 0 (no expiration).
 *
 * @return bool[] Array of return values, grouped by key. Each value is either
 *                true on success, or false if cache key and group already exist.
 * @see WP_Object_Cache::add_multiple()
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 6.0.0
 */
function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) {
    global $wp_object_cache;

    return $wp_object_cache->add_multiple( $data, $group, $expire );
}

/**
 * Replaces the contents of the cache with new data.
 *
 * @param int|string $key The key for the cache data that should be replaced.
 * @param mixed      $data The new data to store in the cache.
 * @param string     $group Optional. The group for the cache data that should be replaced.
 *                               Default empty.
 * @param int        $expire Optional. When to expire the cache contents, in seconds.
 *                                  Default 0 (no expiration).
 *
 * @return bool True if contents were replaced, false if original value does not exist.
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 2.0.0
 *
 * @see WP_Object_Cache::replace()
 */
function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
    global $wp_object_cache;

    return $wp_object_cache->replace( $key, $data, $group, (int) $expire );
}

/**
 * Saves the data to the cache.
 *
 * Differs from wp_cache_add() and wp_cache_replace() in that it will always write data.
 *
 * @param int|string $key The cache key to use for retrieval later.
 * @param mixed      $data The contents to store in the cache.
 * @param string     $group Optional. Where to group the cache contents. Enables the same key
 *                               to be used across groups. Default empty.
 * @param int        $expire Optional. When to expire the cache contents, in seconds.
 *                                  Default 0 (no expiration).
 *
 * @return bool True on success, false on failure.
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 2.0.0
 *
 * @see WP_Object_Cache::set()
 */
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
    global $wp_object_cache;

    return $wp_object_cache->set( $key, $data, $group, (int) $expire );
}

/**
 * Sets multiple values to the cache in one call.
 *
 * @param array  $data Array of keys and values to be set.
 * @param string $group Optional. Where the cache contents are grouped. Default empty.
 * @param int    $expire Optional. When to expire the cache contents, in seconds.
 *                               Default 0 (no expiration).
 *
 * @return bool[] Array of return values, grouped by key. Each value is either
 *                true on success, or false on failure.
 * @see WP_Object_Cache::set_multiple()
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 6.0.0
 */
function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) {
    global $wp_object_cache;

    return $wp_object_cache->set_multiple( $data, $group, $expire );
}

/**
 * Retrieves the cache contents from the cache by key and group.
 *
 * @param int|string $key The key under which the cache contents are stored.
 * @param string     $group Optional. Where the cache contents are grouped. Default empty.
 * @param bool       $force Optional. Whether to force an update of the local cache
 *                                from the persistent cache. Default false.
 * @param bool       $found Optional. Whether the key was found in the cache (passed by reference).
 *                                Disambiguates a return of false, a storable value. Default null.
 *
 * @return mixed|false The cache contents on success, false on failure to retrieve contents.
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 2.0.0
 *
 * @see WP_Object_Cache::get()
 */
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
    global $wp_object_cache;

    return $wp_object_cache->get( $key, $group, $force, $found );
}

/**
 * Retrieves multiple values from the cache in one call.
 *
 * @param array  $keys Array of keys under which the cache contents are stored.
 * @param string $group Optional. Where the cache contents are grouped. Default empty.
 * @param bool   $force Optional. Whether to force an update of the local cache
 *                        from the persistent cache. Default false.
 *
 * @return array Array of return values, grouped by key. Each value is either
 *               the cache contents on success, or false on failure.
 * @see WP_Object_Cache::get_multiple()
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 5.5.0
 */
function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
    if ( 0 === count( $keys ) ) {
        return array();
    }
    global $wp_object_cache;

    return $wp_object_cache->get_multiple( $keys, $group, $force );
}

/**
 * Removes the cache contents matching key and group.
 *
 * @param int|string $key What the contents in the cache are called.
 * @param string     $group Optional. Where the cache contents are grouped. Default empty.
 *
 * @return bool True on successful removal, false on failure.
 * @since 2.0.0
 *
 * @see WP_Object_Cache::delete()
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 */
function wp_cache_delete( $key, $group = '' ) {
    global $wp_object_cache;

    return $wp_object_cache->delete( $key, $group );
}

/**
 * Deletes multiple values from the cache in one call.
 *
 * @param array  $keys Array of keys for deletion.
 * @param string $group Optional. Where the cache contents are grouped. Default empty.
 *
 * @return bool[] Array of return values, grouped by key. Each value is either
 *                true on success, or false if the contents were not deleted.
 * @since 6.0.0
 *
 * @see WP_Object_Cache::delete_multiple()
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 */
function wp_cache_delete_multiple( array $keys, $group = '' ) {
    global $wp_object_cache;

    return $wp_object_cache->delete_multiple( $keys, $group );
}

/**
 * Increments numeric cache item's value.
 *
 * @param int|string $key The key for the cache contents that should be incremented.
 * @param int        $offset Optional. The amount by which to increment the item's value.
 *                                  Default 1.
 * @param string     $group Optional. The group the key is in. Default empty.
 *
 * @return int|false The item's new value on success, false on failure.
 * @see WP_Object_Cache::incr()
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 3.3.0
 */
function wp_cache_incr( $key, $offset = 1, $group = '' ) {
    global $wp_object_cache;

    return $wp_object_cache->incr( $key, $offset, $group );
}

/**
 * Decrements numeric cache item's value.
 *
 * @param int|string $key The cache key to decrement.
 * @param int        $offset Optional. The amount by which to decrement the item's value.
 *                                  Default 1.
 * @param string     $group Optional. The group the key is in. Default empty.
 *
 * @return int|false The item's new value on success, false on failure.
 * @see WP_Object_Cache::decr()
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 3.3.0
 */
function wp_cache_decr( $key, $offset = 1, $group = '' ) {
    global $wp_object_cache;

    return $wp_object_cache->decr( $key, $offset, $group );
}

/**
 * Removes all cache items.
 *
 * @return bool True on success, false on failure.
 * @see WP_Object_Cache::flush()
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 2.0.0
 */
function wp_cache_flush() {
    global $wp_object_cache;

    return $wp_object_cache->flush();
}

/**
 * Removes all cache items from the in-memory runtime cache.
 *
 * @return bool True on success, false on failure.
 * @see WP_Object_Cache::flush()
 *
 * @since 6.0.0
 */
function wp_cache_flush_runtime() {
    global $wp_object_cache;

    return $wp_object_cache->flush_runtime();
}

/**
 * Removes all cache items in a group, if the object cache implementation supports it.
 *
 * Before calling this function, always check for group flushing support using the
 * `wp_cache_supports( 'flush_group' )` function.
 *
 * @param string $group Name of group to remove from cache.
 *
 * @return bool True if group was flushed, false otherwise.
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 6.1.0
 *
 * @see WP_Object_Cache::flush_group()
 */
function wp_cache_flush_group( $group ) {
    global $wp_object_cache;

    return $wp_object_cache->flush_group( $group );
}

/**
 * Determines whether the object cache implementation supports a particular feature.
 *
 * @param string $feature Name of the feature to check for. Possible values include:
 *                        'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple',
 *                        'flush_runtime', 'flush_group'.
 *
 * @return bool True if the feature is supported, false otherwise.
 * @since 6.1.0
 */
function wp_cache_supports( $feature ) {
    switch ( $feature ) {
        case 'add_multiple':
        case 'set_multiple':
        case 'get_multiple':
        case 'delete_multiple':
        case 'flush_runtime':
        case 'flush_group':
            return true;

        default:
            return false;
    }
}

/**
 * Closes the cache.
 *
 * This function has ceased to do anything since WordPress 2.5. The
 * functionality was removed along with the rest of the persistent cache.
 *
 * This does not mean that plugins can't implement this function when they need
 * to make sure that the cache is cleaned up after WordPress no longer needs it.
 *
 * @return true Always returns true.
 * @since 2.0.0
 */
function wp_cache_close() {
    global $wp_object_cache;

    return $wp_object_cache->close();
}

/**
 * Adds a group or set of groups to the list of global groups.
 *
 * @param string|string[] $groups A group or an array of groups to add.
 *
 * @see WP_Object_Cache::add_global_groups()
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 2.6.0
 */
function wp_cache_add_global_groups( $groups ) {
    global $wp_object_cache;

    $wp_object_cache->add_global_groups( $groups );
}

/**
 * Adds a group or set of groups to the list of non-persistent groups.
 *
 * @param string|string[] $groups A group or an array of groups to add.
 *
 * @since 2.6.0
 */
function wp_cache_add_non_persistent_groups( $groups ) {

    global $wp_object_cache;

    $wp_object_cache->add_non_persistent_groups( $groups );
}

/**
 * Switches the internal blog ID.
 *
 * This changes the blog id used to create keys in blog specific groups.
 *
 * @param int $blog_id Site ID.
 *
 * @see WP_Object_Cache::switch_to_blog()
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 *
 * @since 3.5.0
 */
function wp_cache_switch_to_blog( $blog_id ) {
    global $wp_object_cache;

    $wp_object_cache->switch_to_blog( $blog_id );
}

/**
 * Resets internal cache keys and structures.
 *
 * If the cache back end uses global blog or site IDs as part of its cache keys,
 * this function instructs the back end to reset those keys and perform any cleanup
 * since blog or site IDs have changed since cache init.
 *
 * This function is deprecated. Use wp_cache_switch_to_blog() instead of this
 * function when preparing the cache for a blog switch. For clearing the cache
 * during unit tests, consider using wp_cache_init(). wp_cache_init() is not
 * recommended outside unit tests as the performance penalty for using it is high.
 *
 * @since 3.0.0
 * @deprecated 3.5.0 Use wp_cache_switch_to_blog()
 * @see WP_Object_Cache::reset()
 *
 * @global WP_Object_Cache $wp_object_cache Object cache global instance.
 */
function wp_cache_reset() {
    _deprecated_function( __FUNCTION__, '3.5.0', 'wp_cache_switch_to_blog()' );

    global $wp_object_cache;

    $wp_object_cache->reset();
}
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

/**
 * Manage the deferring of destructing the SQLite3 connection.
 *
 * This is necessary because some plugins set transients in their object destructors.
 */
class SQLite_Object_Cache_Reaper {
    private $db;
    public function __construct( $db ) {
        $this->db = $db;
    }
    public function __destruct() {
        if ( $this->db ) {
            $this->db->close();
        }
        unset( $this->db );
    }
}
