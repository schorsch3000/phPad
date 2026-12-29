<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;
use Phpad\Counter;
use Phpad\Db;
use Phpad\Housekeeping;
use Phpad\HttpError;
use Phpad\PadStore;
use Phpad\Presentations;
use Phpad\Uploads;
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
        self::assertSame(count(glob(__DIR__ . '/../../app/migrations/*.sql') ?: []), $this->countRows('SELECT version FROM schema_version'));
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

    public function testABurstIsOneRowAndLoadsAsSeparateUpdates(): void
    {
        $id = $this->pads->create(self::NOW);
        [$s1, $s2, $s3] = $this->pads->appendUpdates($id, ['one', 'two', 'three'], self::NOW);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM updates'));
        self::assertSame([$s1 + 1, $s1 + 2], [$s2, $s3]);
        $decoded = static fn(array $updates): array => array_map(static fn(array $u): array => [$u['seq'], base64_decode($u['data'])], $updates);
        self::assertSame([[$s1, 'one'], [$s2, 'two'], [$s3, 'three']], $decoded($this->pads->load($id)['updates']));
        // a client that has seen part of the batch gets the rest
        self::assertSame([[$s3, 'three']], $decoded($this->pads->load($id, $s2)['updates']));

        // a checkpoint in the middle of a batch: the batch stays, its covered updates are not served
        $this->pads->addCheckpoint($id, $s2, 'S2', 'x', 'auto', self::NOW, $this->config);
        $loaded = $this->pads->load($id);
        self::assertSame($s2, $loaded['checkpoint']['upto_seq'] ?? null);
        self::assertSame([[$s3, 'three']], $decoded($loaded['updates']));
        $this->pads->addCheckpoint($id, $s3, 'S3', 'x', 'auto', self::NOW, $this->config);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM updates'));
    }

    public function testMigrationKeepsPadsUpdatesAndCheckpointsOfTheOldSchema(): void
    {
        $old = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $old->exec('PRAGMA foreign_keys = ON');
        foreach (['001_init', '002_counters'] as $name) {
            $old->exec((string) file_get_contents(__DIR__ . "/../../app/migrations/$name.sql"));
        }
        $old->exec('CREATE TABLE schema_version (version INTEGER NOT NULL); INSERT INTO schema_version VALUES (2)');
        $a = str_repeat('a', 22);
        $old->exec("INSERT INTO pads VALUES ('$a', 'Old', 1, 1)");
        $old->exec("INSERT INTO updates (pad_id, data, created_at) VALUES ('$a', 'u1', 1), ('$a', 'u2', 1), ('$a', 'u3', 1)");
        $old->exec("INSERT INTO checkpoints (pad_id, upto_seq, state, text, kind, created_at) VALUES ('$a', 1, 'S1', '# Old', 'auto', 1)");
        $old->exec("UPDATE sqlite_sequence SET seq = 1000003 WHERE name = 'updates'");  // reserved by the write buffer

        Db::migrate($old, __DIR__ . '/../../app/migrations');
        $pads = new PadStore($old);
        $loaded = $pads->load($a);
        self::assertSame(base64_encode('S1'), $loaded['checkpoint']['state'] ?? null);
        self::assertSame([[2, base64_encode('u2')], [3, base64_encode('u3')]], array_map(static fn(array $u): array => [$u['seq'], $u['data']], $loaded['updates']));
        self::assertSame(1000004, $pads->appendUpdate($a, 'u4', 2), 'numbering continues above the reserved ones');
        $b = $pads->create(2);
        $pads->appendUpdate($b, 'b1', 2);
        $pads->delete($a);
        $count = static function (string $sql) use ($old): int {
            $stmt = $old->prepare($sql);
            $stmt->execute();
            return (int) $stmt->fetchColumn();
        };
        self::assertSame([1, 0], [$count('SELECT COUNT(*) FROM updates'), $count('SELECT COUNT(*) FROM checkpoints')]);
    }

    public function testSearchFindsTitlesAndTheNewestVersionOnly(): void
    {
        $a = $this->pads->create(self::NOW);
        $s1 = $this->pads->appendUpdate($a, 'x', self::NOW);
        $this->pads->addCheckpoint($a, $s1, 'S1', "# Apples\n\nold text about bananas", 'auto', self::NOW, $this->config);
        $s2 = $this->pads->appendUpdate($a, 'y', self::NOW);
        $this->pads->addCheckpoint($a, $s2, 'S2', "# Apples\n\nnew text about Cherries and 100% juice", 'auto', self::NOW, $this->config);
        $b = $this->pads->create(self::NOW);  // never saved: no text to search

        $ids = static fn(array $rows): array => array_column($rows, 'id');
        self::assertSame([$a], $ids($this->pads->search('apples')), 'title, any case');
        self::assertSame([$a], $ids($this->pads->search('cherries')));
        self::assertSame([], $ids($this->pads->search('bananas')), 'only in an older version');
        self::assertSame([$a], $ids($this->pads->search('100%')));
        self::assertSame([], $ids($this->pads->search('1%0')), '% and _ are not wildcards');
        self::assertSame('# Apples new text about Cherries and 100% juice', $this->pads->search('cherries')[0]['snippet']);
        $long = $this->pads->create(self::NOW);
        $s3 = $this->pads->appendUpdate($long, 'z', self::NOW);
        $this->pads->addCheckpoint($long, $s3, 'S3', str_repeat('lorem ipsum ', 20) . 'NEEDLE' . str_repeat(' dolor sit', 20), 'auto', self::NOW, $this->config);
        $snippet = $this->pads->search('needle')[0]['snippet'];
        self::assertStringStartsWith('…', $snippet);
        self::assertStringEndsWith('…', $snippet);
        self::assertStringContainsString('NEEDLE', $snippet);
        self::assertLessThan(140, mb_strlen($snippet));
        self::assertNotContains($b, $ids($this->pads->search('text')));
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
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM checkpoints WHERE pad = (SELECT num FROM pads WHERE id = '$a')"));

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

    public function testDeleteEmptyRemovesOnlyPadsKnownToBeEmptyAndOldEnough(): void
    {
        $old = self::NOW - 10 * 86400;
        $cutoff = self::NOW - 7 * 86400;
        $version = function (string $id, string $text, int $at): void {
            $seq = $this->pads->appendUpdate($id, 'u', $at);
            $this->pads->addCheckpoint($id, $seq, 'S', $text, 'auto', $at, $this->config);
        };

        $neverWritten = $this->pads->create($old);
        $recent = $this->pads->create(self::NOW - 86400);  // never written, but too young
        $emptied = $this->pads->create($old);
        $version($emptied, "  \n\t\n\u{00A0}\u{200B}\u{3000}\n", $old);
        $withText = $this->pads->create($old);
        $version($withText, "# Notes\n", $old);
        $unsaved = $this->pads->create($old);  // edits without a saved version: content unknown
        $this->pads->appendUpdate($unsaved, 'u', $old);
        $emptyThenEdited = $this->pads->create($old);  // an empty version, but an edit came after it
        $version($emptyThenEdited, '', $old);
        $this->pads->appendUpdate($emptyThenEdited, 'u', $old);
        $this->db->prepare("INSERT INTO uploads (id, pad_id, mime, bytes, created_at) VALUES ('img1', ?, 'image/png', 1, ?)")->execute([$emptied, $old]);

        self::assertSame(['img1'], $this->pads->deleteEmpty($cutoff));
        foreach (['never written' => [$neverWritten, false], 'too young' => [$recent, true], 'emptied' => [$emptied, false], 'with text' => [$withText, true], 'unsaved edits' => [$unsaved, true], 'edited after the empty version' => [$emptyThenEdited, true]] as $case => [$id, $kept]) {
            self::assertSame($kept, $this->pads->exists($id), $case);
        }
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM uploads'));
        self::assertSame([], $this->pads->deleteEmpty($cutoff), 'nothing left to delete');
    }

    public function testBlankMeansOnlyWhitespace(): void
    {
        foreach (['', ' ', "\n\r\n\t", "\u{00A0}\u{2003}\u{3000}", "\u{200B}\u{FEFF}"] as $text) {
            self::assertTrue(PadStore::isBlank($text), json_encode($text) ?: '');
        }
        foreach (['x', " .\n", "# \n", "\xff"] as $text) {
            self::assertFalse(PadStore::isBlank($text), bin2hex($text));
        }
    }

    public function testHousekeepingDeletesEmptyPadsOnlyWhenSwitchedOn(): void
    {
        $id = $this->pads->create(self::NOW - 30 * 86400 - 1);  // unchanged a little longer than 30 days
        $run = fn(Config $config) => Housekeeping::run($this->db, $config, $this->pads, new Uploads($this->db, sys_get_temp_dir()), new Presentations($this->db), new Counter($this->db), self::NOW);

        $run($this->config);
        self::assertTrue($this->pads->exists($id), 'off by default');
        $run(Config::fromArray(['access' => 'public', 'server_secret' => str_repeat('x', 32), 'delete_empty_pads_after_days' => 31]));
        self::assertTrue($this->pads->exists($id), 'not old enough');
        $run(Config::fromArray(['access' => 'public', 'server_secret' => str_repeat('x', 32), 'delete_empty_pads_after_days' => 30]));
        self::assertFalse($this->pads->exists($id));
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
