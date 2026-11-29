<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * SQLite connection plus forward-only migrations from app/migrations/NNN_name.sql.
 */
final class Db
{
    /**
     * With persistent connections, SQLite's own checkpoint is only a backstop (pages of WAL).
     */
    private const int AUTOCHECKPOINT_BACKSTOP_PAGES = 10_000;

    /**
     * About every this many write requests, one checkpoints the WAL after its response (checkpointSometimes()).
     */
    private const int CHECKPOINT_EVERY_WRITES = 200;

    /**
     * @param bool|null $persistent keep the connection open across requests; by default only under PHP-FPM
     */
    public static function open(string $file, string $migrationsDir, ?bool $persistent = null): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];
        // SQLite checkpoints and deletes the WAL whenever the last connection closes. Without persistent
        // connections that happened at the end of nearly every request: the WAL was created, copied into
        // the database and synced per edit (~50 KB written per keystroke batch, 1.6 MB/s with 5 people on
        // a Raspberry Pi). Each FPM worker now keeps its connection, so the WAL stays and SQLite
        // checkpoints every 1000 pages. The key contains the file's inode: a database file replaced on
        // disk gets new connections instead of old ones writing to the deleted file.
        if ($persistent ?? PHP_SAPI === 'fpm-fcgi') {
            clearstatcache(true, $file);
            $options[PDO::ATTR_PERSISTENT] = 'phpad-' . (is_file($file) ? fileinode($file) : 'new');
        }
        $pdo = new PDO('sqlite:' . $file, options: $options);
        if (isset($options[PDO::ATTR_PERSISTENT])) {
            // a request that died inside a transaction (fatal error, time limit) must not leave the next
            // request on this worker inside it, holding the write lock
            register_shutdown_function(self::rollBackLeftover(...), $pdo);
        }
        // these settings belong to the connection: a kept one has them already (six statements per request
        // were a tenth of an edit's CPU on a Raspberry Pi)
        $reused = false;
        if (isset($options[PDO::ATTR_PERSISTENT])) {
            $stmt = $pdo->prepare('PRAGMA foreign_keys');
            $stmt->execute();
            $reused = (int) $stmt->fetchColumn() === 1;
        }
        if (!$reused) {
            self::configure($pdo, isset($options[PDO::ATTR_PERSISTENT]));
        }
        // With APCu, the migration check (glob + SELECT) runs once per database file and migrations folder:
        // a deploy that adds a migration changes the folder's mtime, a replaced database file its inode.
        // mtime has whole seconds, so a folder changed within the last two seconds is not trusted yet
        // (another file may still arrive in the same second).
        clearstatcache(true, $migrationsDir);
        $mtime = (int) filemtime($migrationsDir);
        $apcu = function_exists('apcu_enabled') && apcu_enabled() && $mtime < time() - 1;
        $key = 'phpad:migrated:' . $file . ':' . (is_file($file) ? fileinode($file) : 0) . ':' . $mtime;
        if (!$apcu || apcu_fetch($key) !== true) {
            self::migrate($pdo, $migrationsDir);
            if ($apcu) {
                apcu_store($key, true);
            }
        }
        return $pdo;
    }

    private static function configure(PDO $pdo, bool $persistent): void
    {
        $pdo->exec('PRAGMA busy_timeout = 5000');
        // Only takes effect for a new, empty database. Each commit appends every page it changed to the WAL,
        // and a stored update row changes about five (table, index, sqlite_sequence): with 4 KB pages
        // that was ~22 KB per edit, 3.8 MB/s of SD card writes with 60 people typing on a Raspberry Pi.
        $pdo->exec('PRAGMA page_size = 1024');
        $pdo->exec('PRAGMA journal_mode = WAL');
        // In WAL mode NORMAL is crash-safe (no corruption); it skips the fsync on every commit, which made
        // each write cost ~50 ms on a slow disk and capped the whole server at ~20 writes per second.
        // A power cut can lose the last commits, which then never reached the other clients either.
        $pdo->exec('PRAGMA synchronous = NORMAL');
        if ($persistent) {
            // SQLite's automatic checkpoint runs inside the commit that crosses the limit, so one unlucky
            // request waited for copying the WAL into the database (the p99 under load). The checkpoint now
            // runs after a response instead (checkpointSometimes()); this is the backstop.
            $pdo->exec('PRAGMA wal_autocheckpoint = ' . self::AUTOCHECKPOINT_BACKSTOP_PAGES);
        }
        // last: a kept connection with foreign_keys on has all of the above (see open())
        $pdo->exec('PRAGMA foreign_keys = ON');
    }

    /**
     * Applies missing migrations. Cheap when nothing is pending; safe when several requests race.
     */
    public static function migrate(PDO $pdo, string $dir): void
    {
        $files = glob($dir . '/[0-9][0-9][0-9]_*.sql') ?: [];
        sort($files);
        $latest = count($files) === 0 ? 0 : (int) basename(end($files));

        if (self::version($pdo) >= $latest) {
            return;
        }

        // BEGIN IMMEDIATE takes the write lock, so concurrent requests wait here and then see the new version
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS schema_version (version INTEGER NOT NULL)');
            $current = self::version($pdo);
            foreach ($files as $file) {
                $n = (int) basename($file);
                if ($n > $current) {
                    $pdo->exec((string) file_get_contents($file));
                    $current = $n;
                }
            }
            $pdo->exec('DELETE FROM schema_version');
            $pdo->prepare('INSERT INTO schema_version (version) VALUES (?)')->execute([$current]);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Call after a write request: about every CHECKPOINT_EVERY_WRITES-th one sends its response first,
     * then copies the WAL into the database (PASSIVE: never waits for other connections).
     */
    public static function checkpointSometimes(PDO $pdo): void
    {
        if (random_int(1, self::CHECKPOINT_EVERY_WRITES) !== 1) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        self::checkpoint($pdo);
    }

    public static function checkpoint(PDO $pdo): void
    {
        try {
            $pdo->exec('PRAGMA wal_checkpoint(PASSIVE)');
        } catch (\PDOException) {
            // busy: the next one will do it
        }
    }

    /**
     * Rolls back a transaction that is still open (BEGIN via exec(), so PDO does not track it).
     */
    public static function rollBackLeftover(PDO $pdo): void
    {
        try {
            $pdo->exec('ROLLBACK');
        } catch (\PDOException) {
            // no transaction was open: the normal case
        }
    }

    private static function version(PDO $pdo): int
    {
        try {
            $stmt = $pdo->prepare('SELECT version FROM schema_version');
            $stmt->execute();
            return (int) $stmt->fetchColumn();
        } catch (\PDOException) {
            return 0;  // table does not exist yet
        }
    }
}
