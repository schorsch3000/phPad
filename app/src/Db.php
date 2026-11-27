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
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        // In WAL mode NORMAL is crash-safe (no corruption); it skips the fsync on every commit, which made
        // each write cost ~50 ms on a slow disk and capped the whole server at ~20 writes per second.
        // A power cut can lose the last commits, which then never reached the other clients either.
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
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
