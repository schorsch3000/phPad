<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * The site's own stylesheet, written by an admin on /admin/style. Every publish is a new row; the newest
 * is in use, the KEEP newest are the history. The source may start with front matter for the site title:
 *
 *   ---
 *   title: Team notes
 *   ---
 *   :root { --accent: #0b7285; }
 *
 * Browsers load the CSS as /custom/<hash>.css (immutable, the hash is of the source) and switch to a new
 * one without reloading the page when X-Phpad-Style changes.
 */
final readonly class Styles
{
    public const int MAX_BYTES = 65_536;

    /**
     * Published versions kept; publishing one more drops the oldest.
     */
    public const int KEEP = 128;

    public const int MAX_TITLE = 100;

    /**
     * How long APCu remembers the style in use. Publishing forgets it at once; the limit is for changes
     * made to the database by other means.
     */
    private const int CACHE_SECONDS = 60;

    public const string HASH_PATTERN = '/^[0-9a-f]{16}$/';

    /**
     * @param string|null $cache APCu key prefix for this database file (PadStore::cacheFor()); with it, the
     *     style in use is remembered, so the header every response carries costs no query
     */
    public function __construct(
        private PDO $db,
        private ?string $cache = null,
    ) {}

    /**
     * The commented starting point: every variable worth changing, nothing changed yet.
     */
    public static function template(): string
    {
        return (string) file_get_contents(PHPAD_APP_DIR . '/templates/custom.css');
    }

    /**
     * Splits a source into its title (from the front matter, '' without one) and the CSS.
     *
     * @return array{title: string, css: string}
     * @throws \InvalidArgumentException with a message for the admin
     */
    public static function parse(string $source): array
    {
        if (strlen($source) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The stylesheet is larger than ' . self::MAX_BYTES / 1024 . ' KB');
        }
        if (!mb_check_encoding($source, 'UTF-8') || str_contains($source, "\0")) {
            throw new \InvalidArgumentException('The stylesheet is not valid UTF-8 text');
        }
        $source = str_replace("\r\n", "\n", $source);
        if (!preg_match('/\A---\n(.*?)^---[ \t]*(?:\n|\z)/ms', $source, $m)) {
            if (str_starts_with($source, "---\n")) {
                throw new \InvalidArgumentException('The front matter has no closing --- line');
            }
            return ['title' => '', 'css' => $source];
        }
        $title = '';
        foreach (explode("\n", $m[1]) as $i => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $number = $i + 2;
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_-]*)\s*:\s*(.*)$/', $line, $kv)) {
                throw new \InvalidArgumentException("Front matter line $number: expected \"key: value\"");
            }
            if ($kv[1] !== 'title') {
                throw new \InvalidArgumentException("Front matter line $number: unknown setting \"{$kv[1]}\" (only title is supported)");
            }
            $title = preg_match('/^(["\'])(.*)\1$/', $kv[2], $q) ? $q[2] : $kv[2];
            if (preg_match('/\p{Cc}/u', $title) || mb_strlen($title) > self::MAX_TITLE) {
                throw new \InvalidArgumentException('The title must be one line of at most ' . self::MAX_TITLE . ' characters');
            }
        }
        return ['title' => $title, 'css' => substr($source, strlen($m[0]))];
    }

    public static function hash(string $source): string
    {
        return substr(hash('sha256', $source), 0, 16);
    }

    /**
     * The style in use, null before the first publish.
     *
     * @return array{hash: string, title: string}|null
     */
    public function current(): ?array
    {
        $key = "{$this->cache}:style";
        if ($this->cache !== null) {
            $hit = apcu_fetch($key, $found);
            if ($found && is_array($hit) && array_key_exists('style', $hit)) {
                return $hit['style'];
            }
        }
        $stmt = $this->db->prepare('SELECT hash, title FROM styles ORDER BY id DESC LIMIT 1');
        $stmt->execute();
        $row = $stmt->fetch();
        $style = $row === false ? null : ['hash' => (string) $row['hash'], 'title' => (string) $row['title']];
        if ($this->cache !== null) {
            apcu_store($key, ['style' => $style], self::CACHE_SECONDS);
        }
        return $style;
    }

    /**
     * Publishes $source as the style in use and drops versions beyond KEEP.
     *
     * @return array{hash: string, title: string}
     * @throws \InvalidArgumentException when the source is not acceptable (see parse())
     */
    public function publish(string $source, int $now): array
    {
        ['title' => $title] = self::parse($source);
        $hash = self::hash($source);
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this
                ->db
                ->prepare('INSERT INTO styles (source, hash, title, created_at) VALUES (?, ?, ?, ?)')
                ->execute([$source, $hash, $title, $now]);
            $this
                ->db
                ->prepare('DELETE FROM styles WHERE id <= (SELECT id FROM styles ORDER BY id DESC LIMIT 1 OFFSET ?)')
                ->execute([self::KEEP]);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        if ($this->cache !== null) {
            apcu_delete("{$this->cache}:style");
        }
        return ['hash' => $hash, 'title' => $title];
    }

    /**
     * The published versions, newest first.
     *
     * @return list<array{id: int, hash: string, title: string, created_at: int}>
     */
    public function versions(): array
    {
        $stmt = $this->db->prepare('SELECT id, hash, title, created_at FROM styles ORDER BY id DESC');
        $stmt->execute();
        return array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'hash' => (string) $r['hash'],
            'title' => (string) $r['title'],
            'created_at' => (int) $r['created_at'],
        ], array_values($stmt->fetchAll()));
    }

    /**
     * The source in use, null before the first publish.
     *
     * @return array{source: string, hash: string}|null
     */
    public function latest(): ?array
    {
        $stmt = $this->db->prepare('SELECT source, hash FROM styles ORDER BY id DESC LIMIT 1');
        $stmt->execute();
        $row = $stmt->fetch();
        return $row === false ? null : ['source' => (string) $row['source'], 'hash' => (string) $row['hash']];
    }

    /**
     * The source of one published version.
     */
    public function source(int $id): ?string
    {
        $stmt = $this->db->prepare('SELECT source FROM styles WHERE id = ?');
        $stmt->execute([$id]);
        $source = $stmt->fetchColumn();
        return $source === false ? null : (string) $source;
    }

    /**
     * The CSS of the version with this hash (any kept version, so tabs that have not switched yet still get theirs).
     */
    public function css(string $hash): ?string
    {
        if (!preg_match(self::HASH_PATTERN, $hash)) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT source FROM styles WHERE hash = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$hash]);
        $source = $stmt->fetchColumn();
        return $source === false ? null : self::parse((string) $source)['css'];
    }
}
