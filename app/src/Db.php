<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * SQLite connection plus forward-only migrations from app/migrations/NNN_name.sql.
 */
final class Db
{
    public static function open(string $file, string $migrationsDir): PDO
    {
        $pdo = new PDO('sqlite:' . $file, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        // In WAL mode NORMAL is crash-safe (no corruption); it skips the fsync on every commit, which made
        // each write cost ~50 ms on a slow disk and capped the whole server at ~20 writes per second.
        // A power cut can lose the last commits, which then never reached the other clients either.
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        self::migrate($pdo, $migrationsDir);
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
