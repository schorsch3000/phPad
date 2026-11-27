<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;
use Phpad\Db;
use Phpad\PadStore;
use PHPUnit\Framework\TestCase;
use PDO;
use PDOStatement;

/**
 * A connection that runs a callback right before a given query is prepared, to place another
 * connection's write exactly between two reads of the code under test.
 */
final class InterleavingPdo extends PDO
{
    /**
     * @var (callable(): mixed)|null
     */
    public $before;

    public string $beforeQueryContaining = '';

    /**
     * @param array<mixed> $options
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->before !== null && str_contains($query, $this->beforeQueryContaining)) {
            $before = $this->before;
            $this->before = null;
            $before();
        }
        return parent::prepare($query, $options);
    }
}

final class PadStoreConcurrencyTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/phpad-race-' . bin2hex(random_bytes(4)) . '.sqlite';
    }

    protected function tearDown(): void
    {
        foreach ([$this->file, "{$this->file}-wal", "{$this->file}-shm"] as $f) {
            @unlink($f);
        }
    }

    public function testACheckpointStoredDuringALoadCannotHideUpdates(): void
    {
        $migrations = __DIR__ . '/../../app/migrations';
        $config = Config::fromArray(['access' => 'public', 'server_secret' => str_repeat('x', 32)]);

        // the writer: another request on its own connection
        $writer = new PadStore(Db::open($this->file, $migrations));
        $id = $writer->create(self::NOW);
        $s1 = $writer->appendUpdate($id, 'one', self::NOW);
        $writer->addCheckpoint($id, $s1, 'STATE-1', 'x', 'auto', self::NOW, $config);
        $s2 = $writer->appendUpdate($id, 'two', self::NOW);

        // the loading request: between reading the checkpoint and reading the updates, the writer
        // stores a new checkpoint covering s2, which deletes s2 from the updates table
        $pdo = new InterleavingPdo('sqlite:' . $this->file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->beforeQueryContaining = 'FROM updates';
        $pdo->before = static fn(): int => $writer->addCheckpoint($id, $s2, 'STATE-2', 'x', 'auto', self::NOW, $config);

        $loaded = new PadStore($pdo)->load($id);

        // a consistent snapshot: the old checkpoint plus update s2 (the state before the writer's commit)
        self::assertSame(base64_encode('STATE-1'), $loaded['checkpoint']['state'] ?? null);
        self::assertSame([$s2], array_column($loaded['updates'], 'seq'), 'update two must not go missing');
    }
}
