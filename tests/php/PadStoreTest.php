<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;
use Phpad\Db;
use Phpad\HttpError;
use Phpad\PadStore;
use PHPUnit\Framework\TestCase;
use PDO;

final class PadStoreTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private PDO $db;
    private PadStore $pads;
    private Config $config;

    protected function setUp(): void
    {
        $this->db = Db::open(':memory:', __DIR__ . '/../../app/migrations');
        $this->pads = new PadStore($this->db);
        $this->config = Config::fromArray(['access' => 'public', 'server_secret' => str_repeat('x', 32)]);
    }

    private function countRows(string $sql): int
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    public function testMigrationsAreIdempotent(): void
    {
        Db::migrate($this->db, __DIR__ . '/../../app/migrations');
        self::assertSame(2, $this->countRows('SELECT version FROM schema_version'));
    }

    public function testLoadReturnsCheckpointPlusLaterUpdates(): void
    {
        $id = $this->pads->create(self::NOW);
        self::assertTrue($this->pads->exists($id));
        self::assertFalse($this->pads->exists('not-a-valid-id'));

        $s1 = $this->pads->appendUpdate($id, "\x01one", self::NOW);
        $s2 = $this->pads->appendUpdate($id, "\x02two", self::NOW);
        $this->pads->addCheckpoint($id, $s2, 'STATE', "# Hello\n\ntext", 'auto', self::NOW, $this->config);
        $s3 = $this->pads->appendUpdate($id, "\x03three", self::NOW);

        $loaded = $this->pads->load($id);
        self::assertSame('Hello', $loaded['title']);
        self::assertNotNull($loaded['checkpoint']);
        self::assertSame($s2, $loaded['checkpoint']['upto_seq']);
        self::assertSame(base64_encode('STATE'), $loaded['checkpoint']['state']);
        self::assertSame([['seq' => $s3, 'data' => base64_encode("\x03three")]], $loaded['updates']);

        // updates covered by the checkpoint are gone
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM updates'));
        self::assertGreaterThan($s1, $s2);
    }

    public function testABurstIsStoredAsSeparateUpdatesInOrder(): void
    {
        $id = $this->pads->create(self::NOW);
        $seqs = $this->pads->appendUpdates($id, ['k1', 'k2', 'k3'], self::NOW);

        self::assertCount(3, $seqs);
        self::assertSame($seqs, array_column($this->pads->load($id)['updates'], 'seq'));
        self::assertSame(array_map(base64_encode(...), ['k1', 'k2', 'k3']), array_column($this->pads->load($id)['updates'], 'data'));
    }

    public function testLoadAfterReturnsOnlyNewerUpdates(): void
    {
        $id = $this->pads->create(self::NOW);
        $s1 = $this->pads->appendUpdate($id, 'a', self::NOW);
        $s2 = $this->pads->appendUpdate($id, 'b', self::NOW);

        $loaded = $this->pads->load($id, $s1);
        self::assertNull($loaded['checkpoint']);
        self::assertSame([$s2], array_column($loaded['updates'], 'seq'));
    }

    public function testCatchUpIncludesCheckpointWhenItCoversUnseenUpdates(): void
    {
        $id = $this->pads->create(self::NOW);
        $s1 = $this->pads->appendUpdate($id, 'a', self::NOW);
        $s2 = $this->pads->appendUpdate($id, 'b', self::NOW);
        $this->pads->addCheckpoint($id, $s2, 'S2', 'x', 'auto', self::NOW, $this->config);

        // the client had only seen s1; s2 was compacted into the checkpoint
        $loaded = $this->pads->load($id, $s1);
        self::assertSame(base64_encode('S2'), $loaded['checkpoint']['state'] ?? null);

        // a client that had seen s2 needs nothing
        self::assertNull($this->pads->load($id, $s2)['checkpoint']);
    }

    public function testOlderCheckpointIsRejected(): void
    {
        $id = $this->pads->create(self::NOW);
        $s1 = $this->pads->appendUpdate($id, 'a', self::NOW);
        $s2 = $this->pads->appendUpdate($id, 'b', self::NOW);
        $this->pads->addCheckpoint($id, $s2, 'S2', 'x', 'auto', self::NOW, $this->config);

        $this->expectException(HttpError::class);
        $this->pads->addCheckpoint($id, $s1, 'S1', 'x', 'auto', self::NOW, $this->config);
    }

    public function testDeleteCascades(): void
    {
        $id = $this->pads->create(self::NOW);
        $seq = $this->pads->appendUpdate($id, 'a', self::NOW);
        $this->pads->addCheckpoint($id, $seq, 'S', 'x', 'auto', self::NOW, $this->config);
        $this->pads->appendUpdate($id, 'b', self::NOW);

        $this->pads->delete($id);
        self::assertFalse($this->pads->exists($id));
        foreach (['updates', 'checkpoints'] as $table) {
            self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM $table"), $table);
        }
    }

    public function testTitleIsTheFirstH1(): void
    {
        self::assertSame('Plan', PadStore::titleOf("intro\n## Sub\n# Plan #\n# Later"));
        self::assertSame('', PadStore::titleOf("## only h2\n#nospace"));
    }
}
