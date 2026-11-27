<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Db;
use PHPUnit\Framework\TestCase;
use PDO;

final class DbTest extends TestCase
{
    private const string MIGRATIONS = __DIR__ . '/../../app/migrations';

    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/phpad-db-' . bin2hex(random_bytes(4)) . '.sqlite';
    }

    protected function tearDown(): void
    {
        foreach ([$this->file, "{$this->file}-wal", "{$this->file}-shm", "{$this->file}.old"] as $f) {
            @unlink($f);
        }
    }

    /**
     * A connection-private marker: TEMP tables are visible only on the connection that made them.
     */
    private function mark(PDO $pdo): void
    {
        $pdo->exec('CREATE TEMP TABLE marker (x)');
    }

    private function isMarked(PDO $pdo): bool
    {
        return $this->countRows($pdo, "SELECT count(*) FROM sqlite_temp_master WHERE name = 'marker'") === 1;
    }

    private function countRows(PDO $pdo, string $sql): int
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    public function testPersistentConnectionsAreReusedAndKeepTheWal(): void
    {
        Db::open($this->file, self::MIGRATIONS, persistent: true);  // creates the file
        $first = Db::open($this->file, self::MIGRATIONS, persistent: true);
        $this->mark($first);
        $first->exec("INSERT INTO pads (id, created_at, updated_at) VALUES ('p', 1, 1)");
        unset($first);  // the end of a request

        $second = Db::open($this->file, self::MIGRATIONS, persistent: true);
        self::assertTrue($this->isMarked($second), 'the next request gets the same connection');
        self::assertFileExists("{$this->file}-wal", 'the WAL is not checkpointed and deleted after each request');
    }

    public function testAReplacedDatabaseFileGetsANewConnection(): void
    {
        Db::open($this->file, self::MIGRATIONS, persistent: true);
        $this->mark(Db::open($this->file, self::MIGRATIONS, persistent: true));

        // like restoring a backup: the file at the path is a different one now
        rename($this->file, "{$this->file}.old");
        copy("{$this->file}.old", $this->file);

        self::assertFalse($this->isMarked(Db::open($this->file, self::MIGRATIONS, persistent: true)));
    }

    public function testCliConnectionsAreNotPersistentByDefault(): void
    {
        $this->mark(Db::open($this->file, self::MIGRATIONS));
        self::assertFalse($this->isMarked(Db::open($this->file, self::MIGRATIONS)));
    }

    public function testATransactionLeftOpenByADeadRequestIsRolledBack(): void
    {
        $pdo = Db::open($this->file, self::MIGRATIONS, persistent: true);
        $pdo->exec('BEGIN IMMEDIATE');
        $pdo->exec("INSERT INTO pads (id, created_at, updated_at) VALUES ('half', 1, 1)");

        // what the shutdown function does when the request ends this way
        Db::rollBackLeftover($pdo);
        Db::rollBackLeftover($pdo);  // and nothing happens without an open transaction

        $other = Db::open($this->file, self::MIGRATIONS, persistent: false);
        $other->exec('PRAGMA busy_timeout = 0');
        $other->exec('BEGIN IMMEDIATE');  // the write lock is free again
        $other->exec('ROLLBACK');
        self::assertSame(0, $this->countRows($other, "SELECT count(*) FROM pads WHERE id = 'half'"));
    }

    public function testNewDatabasesUseSmallPages(): void
    {
        $db = Db::open($this->file, self::MIGRATIONS);
        self::assertSame(1024, $this->countRows($db, 'PRAGMA page_size'));
    }

    public function testPersistentConnectionsCheckpointAfterResponsesInsteadOfInCommits(): void
    {
        $db = Db::open($this->file, self::MIGRATIONS, persistent: true);
        self::assertSame(10_000, $this->countRows($db, 'PRAGMA wal_autocheckpoint'), 'only a backstop');
        self::assertSame(1000, $this->countRows(Db::open($this->file, self::MIGRATIONS), 'PRAGMA wal_autocheckpoint'), 'CLI: SQLite default');

        for ($i = 0; $i < 50; $i++) {
            $db->exec("INSERT INTO pads (id, title, created_at, updated_at) VALUES ('p$i', '" . str_repeat('x', 500) . "', 1, 1)");
        }
        clearstatcache();
        $before = filesize($this->file);
        Db::checkpoint($db);
        clearstatcache();
        self::assertGreaterThan($before, filesize($this->file), 'the WAL was copied into the database file');
    }
}
