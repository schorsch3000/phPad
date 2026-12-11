<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Db;
use Phpad\PadStore;
use Phpad\Tags;
use PHPUnit\Framework\TestCase;
use PDO;

final class TagsTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private PDO $db;
    private PadStore $pads;
    private Tags $tags;

    protected function setUp(): void
    {
        $this->db = Db::open(':memory:', __DIR__ . '/../../app/migrations');
        $this->pads = new PadStore($this->db);
        $this->tags = new Tags($this->db);
    }

    public function testTagsAreNormalized(): void
    {
        self::assertSame('team meeting', Tags::normalize("  Team \t  MEETING "));
        self::assertSame('übersicht', Tags::normalize('Übersicht'));
        self::assertSame('c++', Tags::normalize('C++'));
        self::assertSame(['a', 'b'], Tags::normalizeList(['b', 'A', ' a ']), 'each once, sorted');
        foreach (['', '   ', 'a,b', "a\x01b", str_repeat('x', 41), "\xff"] as $bad) {
            try {
                Tags::normalize($bad);
                self::fail('accepted ' . var_export($bad, true));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame(str_repeat('ä', 40), Tags::normalize(str_repeat('Ä', 40)), 'characters count, not bytes');
    }

    public function testListsAreChecked(): void
    {
        foreach (['meeting', ['a' => 'x'], [1], array_map(strval(...), range(1, 21))] as $bad) {
            try {
                Tags::normalizeList($bad);
                self::fail('accepted ' . var_export($bad, true));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertCount(20, Tags::normalizeList([...array_map(strval(...), range(1, 20)), '1']), 'duplicates do not count');
    }

    public function testSetCountAndFilter(): void
    {
        $a = $this->pads->create(self::NOW);
        $b = $this->pads->create(self::NOW + 1);
        $c = $this->pads->create(self::NOW + 2);
        $this->tags->set($a, ['meeting', 'team']);
        $this->tags->set($b, ['meeting']);
        $this->tags->set($c, []);

        self::assertSame(['meeting', 'team'], $this->tags->of($a));
        self::assertSame([], $this->tags->of($c));
        self::assertSame([['tag' => 'meeting', 'count' => 2], ['tag' => 'team', 'count' => 1]], $this->tags->counts());
        self::assertSame([$a => ['meeting', 'team'], $b => ['meeting']], $this->tags->byPad());

        self::assertSame([$b, $a], array_column($this->pads->all(['meeting']), 'id'), 'newest first');
        self::assertSame([$a], array_column($this->pads->all(['meeting', 'team']), 'id'), 'every tag');
        self::assertSame([], $this->pads->all(['nothing']));
        self::assertCount(3, $this->pads->all());

        $this->tags->set($a, ['team']);
        self::assertSame(['team'], $this->tags->of($a), 'replaces the list');
    }

    public function testSearchCombinesWithTags(): void
    {
        $a = $this->pads->create(self::NOW);
        $b = $this->pads->create(self::NOW);
        foreach ([$a, $b] as $id) {
            $this->db->prepare('UPDATE pads SET title = ? WHERE id = ?')->execute(['Weekly 50%', $id]);
        }
        $this->tags->set($a, ['meeting']);
        self::assertCount(2, $this->pads->search('50%'));
        self::assertSame([$a], array_column($this->pads->search('50%', tags: ['meeting']), 'id'));
        self::assertSame([], $this->pads->search('weekly 5_', tags: ['meeting']), 'LIKE wildcards stay escaped');
    }

    public function testRenameAndMerge(): void
    {
        $a = $this->pads->create(self::NOW);
        $b = $this->pads->create(self::NOW);
        $this->tags->set($a, ['meeting', 'meetng']);
        $this->tags->set($b, ['meetng']);

        self::assertSame(2, $this->tags->rename('meetng', 'meeting'));
        self::assertSame(['meeting'], $this->tags->of($a), 'a pad with both keeps one');
        self::assertSame(['meeting'], $this->tags->of($b));

        self::assertSame(2, $this->tags->rename('meeting', 'standup'));
        self::assertSame([['tag' => 'standup', 'count' => 2]], $this->tags->counts());
        self::assertSame(0, $this->tags->rename('nothing', 'else'));
    }

    public function testDeletingAPadRemovesItsTags(): void
    {
        $a = $this->pads->create(self::NOW);
        $this->tags->set($a, ['meeting']);
        $this->pads->delete($a);
        self::assertSame([], $this->tags->counts());
    }
}
