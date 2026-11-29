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

    public function testExistingReturnsOnlyPadsThatExist(): void
    {
        $a = $this->pads->create(self::NOW);
        $b = $this->pads->create(self::NOW);
        $this->pads->delete($b);
        $found = $this->pads->existing([$a, $b, $a, 'AAAAAAAAAAAAAAAAAAAAAA', 'not-a-valid-id', '']);
        self::assertSame([$a], $found);
        self::assertSame([], $this->pads->existing([]));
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

    public function testCheckpointBoundsAreCheckedPerPadNotGlobally(): void
    {
        $a = $this->pads->create(self::NOW);
        $b = $this->pads->create(self::NOW);
        // interleaved: sequence numbers are shared by all pads
        $a1 = $this->pads->appendUpdate($a, 'a1', self::NOW);
        $this->pads->appendUpdate($b, 'b1', self::NOW);
        $a2 = $this->pads->appendUpdate($a, 'a2', self::NOW);
        $b2 = $this->pads->appendUpdate($b, 'b2', self::NOW);

        // pad A cannot claim to cover B's newer sequence number
        try {
            $this->pads->addCheckpoint($a, $b2, 'A', 'x', 'auto', self::NOW, $this->config);
            self::fail('accepted an upto_seq beyond pad A');
        } catch (HttpError $e) {
            self::assertSame(400, $e->status);
        }
        self::assertSame([$a1, $a2], array_column($this->pads->load($a)['updates'], 'seq'), 'nothing was deleted');
        $this->pads->addCheckpoint($a, $a2, 'A', 'x', 'auto', self::NOW, $this->config);
    }

    public function testRetriedCheckpointIsAcceptedOnceEvenWhenNoUpdatesAreLeft(): void
    {
        $a = $this->pads->create(self::NOW);
        $b = $this->pads->create(self::NOW);
        $a1 = $this->pads->appendUpdate($a, 'a1', self::NOW);
        $b1 = $this->pads->appendUpdate($b, 'b1', self::NOW);
        $first = $this->pads->addCheckpoint($a, $a1, 'STATE', 'x', 'auto', self::NOW, $this->config);
        $this->pads->addCheckpoint($b, $b1, 'B', 'x', 'auto', self::NOW, $this->config);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM updates'), 'the whole updates table is empty now');

        // the response of the first request got lost; the browser sends the same checkpoint again
        self::assertSame($first, $this->pads->addCheckpoint($a, $a1, 'STATE', 'x', 'auto', self::NOW, $this->config));
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM checkpoints WHERE pad_id = '$a'"));

        // a different state for the same position (e.g. a restore) is a new checkpoint
        self::assertNotSame($first, $this->pads->addCheckpoint($a, $a1, 'RESTORED', 'y', 'restore', self::NOW, $this->config));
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
        // a heading-like line inside a code block is code, not the title
        self::assertSame('Real title', PadStore::titleOf("```bash\n# just a comment\n```\n# Real title"));
        self::assertSame('Real title', PadStore::titleOf("~~~~\n```\n# still code\n~~~~\n# Real title"));
        // letters containing the byte 0x85 (which \R without /u took for a line break), and Windows line ends
        self::assertSame('Åland, Łódź, Хороший день', PadStore::titleOf("# Åland, Łódź, Хороший день\r\ntext"));
        self::assertSame('Broken ?', PadStore::titleOf("# Broken \xc3"));  // never invalid UTF-8
        self::assertSame('', PadStore::titleOf("```\n# unclosed fence: everything after it is code"));
    }
}
