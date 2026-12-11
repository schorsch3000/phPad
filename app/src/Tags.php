<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * Tags on pads ('tags' in the config; who sees and sets them: Auth). Stored normalized, so "Meeting" and
 * " meeting " are one tag. When tags are switched off, the rows stay and are simply not shown.
 */
final readonly class Tags
{
    public const int MAX_LENGTH = 40;
    public const int MAX_PER_PAD = 20;

    public function __construct(
        private PDO $db,
    ) {}

    /**
     * A tag as it is stored: spaces trimmed and collapsed, lowercase (and NFC with the intl extension).
     *
     * @throws \InvalidArgumentException with a message for the user, if it cannot be a tag
     */
    public static function normalize(string $tag): string
    {
        $tag = preg_replace('/\s+/u', ' ', $tag);
        if ($tag === null) {
            throw new \InvalidArgumentException('A tag must be UTF-8 text');
        }
        $tag = trim($tag);
        if (class_exists(\Normalizer::class)) {
            $tag = (string) \Normalizer::normalize($tag);
        }
        $tag = mb_strtolower($tag, 'UTF-8');
        if ($tag === '') {
            throw new \InvalidArgumentException('A tag cannot be empty');
        }
        if (mb_strlen($tag, 'UTF-8') > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('A tag has at most ' . self::MAX_LENGTH . ' characters');
        }
        if (preg_match('/[,\p{Cc}]/u', $tag)) {
            throw new \InvalidArgumentException('A tag cannot contain commas or control characters');
        }
        return $tag;
    }

    /**
     * A list of tags from a request, normalized, each once, sorted.
     *
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    public static function normalizeList(mixed $tags): array
    {
        if (!is_array($tags) || !array_is_list($tags)) {
            throw new \InvalidArgumentException('Expected tags: a list of strings');
        }
        $list = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)) {
                throw new \InvalidArgumentException('Expected tags: a list of strings');
            }
            $list[] = self::normalize($tag);
        }
        $list = array_values(array_unique($list));
        if (count($list) > self::MAX_PER_PAD) {
            throw new \InvalidArgumentException('A pad has at most ' . self::MAX_PER_PAD . ' tags');
        }
        sort($list);
        return $list;
    }

    /**
     * @return list<string> the pad's tags, sorted
     */
    public function of(string $padId): array
    {
        $stmt = $this->db->prepare('SELECT t.tag FROM pad_tags t JOIN pads p ON p.num = t.pad WHERE p.id = ? ORDER BY t.tag');
        $stmt->execute([$padId]);
        return array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Replaces the pad's tags.
     *
     * @param list<string> $tags normalized (normalizeList())
     */
    public function set(string $padId, array $tags): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->db->prepare('DELETE FROM pad_tags WHERE pad = (SELECT num FROM pads WHERE id = ?)')->execute([$padId]);
            $stmt = $this->db->prepare('INSERT INTO pad_tags (pad, tag) SELECT num, ? FROM pads WHERE id = ?');
            foreach ($tags as $tag) {
                $stmt->execute([$tag, $padId]);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Every tag in use with the number of its pads, by name.
     *
     * @return list<array{tag: string, count: int}>
     */
    public function counts(): array
    {
        $stmt = $this->db->prepare('SELECT tag, count(*) AS n FROM pad_tags GROUP BY tag ORDER BY tag');
        $stmt->execute();
        return array_values(array_map(static fn(array $r): array => ['tag' => (string) $r['tag'], 'count' => (int) $r['n']], $stmt->fetchAll()));
    }

    /**
     * The tags of every pad that has some, for the list of all pads.
     *
     * @return array<string, list<string>> pad id => its tags, sorted
     */
    public function byPad(): array
    {
        $stmt = $this->db->prepare('SELECT p.id, t.tag FROM pad_tags t JOIN pads p ON p.num = t.pad ORDER BY t.tag');
        $stmt->execute();
        $tags = [];
        foreach ($stmt as $row) {
            $tags[(string) $row['id']][] = (string) $row['tag'];
        }
        return $tags;
    }

    /**
     * Renames a tag on every pad. If $to is a tag already, the two are merged.
     *
     * @return int how many pads had $from
     */
    public function rename(string $from, string $to): int
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $this->db->prepare('SELECT count(*) FROM pad_tags WHERE tag = ?');
            $stmt->execute([$from]);
            $count = (int) $stmt->fetchColumn();
            if ($from !== $to) {
                // pads that have both keep one
                $this->db->prepare('INSERT OR IGNORE INTO pad_tags (pad, tag) SELECT pad, ? FROM pad_tags WHERE tag = ?')->execute([$to, $from]);
                $this->db->prepare('DELETE FROM pad_tags WHERE tag = ?')->execute([$from]);
            }
            $this->db->exec('COMMIT');
            return $count;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * An SQL condition on pads p: the pad has every one of $tags. With its parameters, to bind after the others.
     *
     * @param non-empty-list<string> $tags
     * @return array{string, list<string>}
     */
    public static function filter(array $tags): array
    {
        // the count as a literal: PDO binds execute()'s values as text, and SQLite never finds count(*) = '2'
        return [
            'p.num IN (SELECT pad FROM pad_tags WHERE tag IN (' . implode(',', array_fill(0, count($tags), '?')) . ') GROUP BY pad HAVING count(*) = ' . count($tags) . ')',
            $tags,
        ];
    }
}
