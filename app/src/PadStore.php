<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * Pads, their Yjs update log and their history checkpoints.
 * The server never interprets Yjs data; it only stores and returns the bytes.
 */
final readonly class PadStore
{
    public const string ID_PATTERN = '/^[A-Za-z0-9_-]{22}$/';

    /**
     * Updates and checkpoints refer to their pad by pads.num, a small integer: the 22-character id would be
     * stored in every row and every index entry.
     */
    private const string PAD = '(SELECT num FROM pads WHERE id = ?)';

    /**
     * How long APCu remembers that a pad exists. Deleting a pad forgets it at once.
     */
    private const int EXISTS_CACHE_SECONDS = 60;

    /**
     * @param UpdateBuffer|null $buffer with it, updates are kept in APCu and written in batches (see UpdateBuffer)
     * @param string|null $cache APCu key prefix for this database file; with it, exists() is remembered (every
     *     edit and cursor move asks, and the query was a tenth of an edit's CPU on a Raspberry Pi)
     */
    public function __construct(
        private PDO $db,
        private ?UpdateBuffer $buffer = null,
        private ?string $cache = null,
    ) {}

    public function create(int $now): string
    {
        $id = Http::randomId(16);  // 22 characters, also valid in nchan channel names
        $this
            ->db
            ->prepare("INSERT INTO pads (id, title, created_at, updated_at) VALUES (?, '', ?, ?)")
            ->execute([$id, $now, $now]);
        return $id;
    }

    /**
     * The APCu key prefix for a database file, null without APCu. It contains the file's inode, so a replaced
     * database (a restored backup, each test run's fresh one) does not see old entries.
     */
    public static function cacheFor(string $file): ?string
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            return null;
        }
        clearstatcache(true, $file);
        return 'phpad:pads:' . $file . ':' . (is_file($file) ? fileinode($file) : 0);
    }

    public function exists(string $id): bool
    {
        if (!preg_match(self::ID_PATTERN, $id)) {
            return false;
        }
        if ($this->cache !== null && apcu_fetch("{$this->cache}:exists:$id") === true) {
            return true;
        }
        $stmt = $this->db->prepare('SELECT 1 FROM pads WHERE id = ?');
        $stmt->execute([$id]);
        $exists = $stmt->fetchColumn() !== false;
        if ($exists && $this->cache !== null) {
            apcu_store("{$this->cache}:exists:$id", true, self::EXISTS_CACHE_SECONDS);
        }
        return $exists;
    }

    /**
     * Which of these pads still exist (for the start page's recent list).
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public function existing(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn(string $id): bool => (bool) preg_match(self::ID_PATTERN, $id))));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->prepare('SELECT id FROM pads WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        return array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Everything a client needs to build the current document:
     * the newest checkpoint (if any) and all updates after it. With $after, only what is newer than that sequence number.
     *
     * @return array{title: string, checkpoint: array{id: int, upto_seq: int, state: string}|null, updates: list<array{seq: int, data: string}>}
     */
    public function load(string $id, ?int $after = null): array
    {
        // buffered updates first, then SQLite: an update flushed in between is in SQLite by then
        $pending = $this->buffer?->pending($id, $after ?? 0) ?? [];
        // One read transaction, so all queries see the same state. Otherwise a checkpoint stored between
        // reading the old checkpoint and reading the updates would hide the updates it covers (it deletes
        // them), and the client would never get them.
        $this->db->exec('BEGIN');
        try {
            $stmt = $this->db->prepare('SELECT title FROM pads WHERE id = ?');
            $stmt->execute([$id]);
            $title = (string) $stmt->fetchColumn();

            // With $after, the checkpoint is only needed when it covers updates the client has not seen:
            // those updates were deleted when the checkpoint was stored.
            $checkpoint = null;
            $stmt = $this->db->prepare('SELECT id, upto_seq, state FROM checkpoints WHERE pad = ' . self::PAD . ' AND upto_seq > ? ORDER BY upto_seq DESC, id DESC LIMIT 1');
            $stmt->execute([$id, $after ?? -1]);
            $row = $stmt->fetch();
            if ($row !== false) {
                $checkpoint = ['id' => (int) $row['id'], 'upto_seq' => (int) $row['upto_seq'], 'state' => base64_encode($row['state'])];
                $after = (int) $row['upto_seq'];
            }

            // a batch is found by its last update; the ones in it up to $after are skipped below
            $stmt = $this->db->prepare('SELECT seq, data, parts FROM updates WHERE pad = ' . self::PAD . ' AND seq > ? ORDER BY seq');
            $stmt->execute([$id, $after ?? 0]);
            $stored = [];
            foreach ($stmt as $row) {
                foreach ($this->unpackBatch((int) $row['seq'], $row['data'], $row['parts']) as [$seq, $data]) {
                    $stored[$seq] = $data;
                }
            }
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        $this->db->exec('COMMIT');

        foreach ($pending as $u) {
            $stored[$u['seq']] ??= $u['data'];
        }
        // by sequence number: a batch written straight to SQLite (APCu full) can be stored before an older one
        ksort($stored);
        $updates = [];
        foreach ($stored as $seq => $data) {
            if ($seq > ($after ?? 0)) {
                $updates[] = ['seq' => $seq, 'data' => base64_encode($data)];
            }
        }

        return ['title' => $title, 'checkpoint' => $checkpoint, 'updates' => $updates];
    }

    /**
     * Stores one Yjs update and returns its sequence number.
     */
    public function appendUpdate(string $id, string $data, int $now): int
    {
        return $this->appendUpdates($id, [$data], $now)[0];
    }

    /**
     * Stores several Yjs updates (one per keystroke of a burst) in one transaction.
     *
     * @param non-empty-list<string> $updates
     * @return non-empty-list<int> their sequence numbers, in order
     */
    public function appendUpdates(string $id, array $updates, int $now): array
    {
        if ($this->buffer instanceof UpdateBuffer) {
            return $this->buffer->append($this->db, $id, $updates, $now);
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // one row for all of them, numbered after the highest number ever given out
            $stmt = $this->db->prepare("SELECT COALESCE(MAX(seq), 0) FROM sqlite_sequence WHERE name = 'updates'");
            $stmt->execute();
            $first = (int) $stmt->fetchColumn() + 1;
            $batch = $seqs = [];
            foreach ($updates as $i => $data) {
                $batch[] = [$seqs[] = $first + $i, $data];
            }
            self::insertBatch($this->db, $id, $batch, $now);
            // at most once a minute: the admin list does not need it per keystroke
            $this->db->prepare('UPDATE pads SET updated_at = ? WHERE id = ? AND updated_at < ?')->execute([$now, $id, $now - 60]);
            $this->db->exec('COMMIT');
            return $seqs;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Stores a checkpoint that covers all updates up to $uptoSeq, then deletes those updates
     * and thins out old checkpoints. Returns the checkpoint id.
     */
    public function addCheckpoint(string $id, int $uptoSeq, string $state, string $text, string $kind, int $now, Config $config): int
    {
        $this->buffer?->flush($this->db);  // the checkpoint is checked against, and deletes, stored updates
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // everything is checked against this pad only: sequence numbers are shared by all pads
            $stmt = $this->db->prepare('SELECT id, upto_seq, state FROM checkpoints WHERE pad = ' . self::PAD . ' ORDER BY upto_seq DESC, id DESC LIMIT 1');
            $stmt->execute([$id]);
            $latest = $stmt->fetch() ?: null;
            $latestUpto = $latest === null ? 0 : (int) $latest['upto_seq'];
            if ($uptoSeq < $latestUpto) {
                throw new HttpError(409, 'A newer checkpoint exists');
            }
            // a retry of a checkpoint that was stored (but whose response got lost): nothing to do
            if ($latest !== null && $uptoSeq === $latestUpto && $latest['state'] === $state) {
                $this->db->exec('COMMIT');
                return (int) $latest['id'];
            }
            // it may only cover what this pad has: its remaining updates (stored, or appended to the buffer since
            // the flush above), or what its last checkpoint covered
            $stmt = $this->db->prepare('SELECT COALESCE(MAX(seq), 0) FROM updates WHERE pad = ' . self::PAD);
            $stmt->execute([$id]);
            $buffered = $this->buffer?->newest($id) ?? 0;
            if ($uptoSeq > max($latestUpto, (int) $stmt->fetchColumn(), $buffered)) {
                throw new HttpError(400, 'upto_seq is beyond the newest update of this pad');
            }

            $stmt = $this->db->prepare('INSERT INTO checkpoints (pad, upto_seq, state, text, kind, created_at) VALUES (' . self::PAD . ', ?, ?, ?, ?, ?)');
            $stmt->bindValue(1, $id);
            $stmt->bindValue(2, $uptoSeq, PDO::PARAM_INT);
            $stmt->bindValue(3, $state, PDO::PARAM_LOB);
            $stmt->bindValue(4, $text);
            $stmt->bindValue(5, $kind);
            $stmt->bindValue(6, $now, PDO::PARAM_INT);
            $stmt->execute();
            $checkpointId = (int) $this->db->lastInsertId();

            // a batch that reaches beyond $uptoSeq stays; load() skips its covered updates, the next checkpoint deletes it
            $this->db->prepare('DELETE FROM updates WHERE pad = ' . self::PAD . ' AND seq <= ?')->execute([$id, $uptoSeq]);
            $this->db->prepare('UPDATE pads SET title = ?, updated_at = ? WHERE id = ?')->execute([self::titleOf($text), $now, $id]);
            $this->thin($id, $now, $config);

            $this->db->exec('COMMIT');
            // buffered updates it covers are in its state; a flush that stores them anyway leaves rows below
            // upto_seq, which no load returns and the next checkpoint deletes
            $this->buffer?->dropCovered($id, $uptoSeq);
            return $checkpointId;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function thin(string $id, int $now, Config $config): void
    {
        $stmt = $this->db->prepare('SELECT id, created_at FROM checkpoints WHERE pad = ' . self::PAD);
        $stmt->execute([$id]);
        $rows = array_values(array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'created_at' => (int) $r['created_at']], $stmt->fetchAll()));
        $delete = Thinning::toDelete($rows, $now, $config->keepAllDays, $config->dailyDays, $config->weeklyDays);
        $stmt = $this->db->prepare('DELETE FROM checkpoints WHERE id = ?');
        foreach ($delete as $checkpointId) {
            $stmt->execute([$checkpointId]);
        }
    }

    /**
     * @return list<array{id: int, kind: string, created_at: int, title: string}>
     */
    public function checkpoints(string $id): array
    {
        $stmt = $this->db->prepare('SELECT id, kind, created_at, text FROM checkpoints WHERE pad = ' . self::PAD . ' ORDER BY created_at DESC, id DESC');
        $stmt->execute([$id]);
        $list = [];
        foreach ($stmt as $row) {
            $list[] = ['id' => (int) $row['id'], 'kind' => $row['kind'], 'created_at' => (int) $row['created_at'], 'title' => self::titleOf($row['text'])];
        }
        return $list;
    }

    public function checkpointText(string $id, int $checkpointId): ?string
    {
        $stmt = $this->db->prepare('SELECT text FROM checkpoints WHERE pad = ' . self::PAD . ' AND id = ?');
        $stmt->execute([$id, $checkpointId]);
        $text = $stmt->fetchColumn();
        return $text === false ? null : (string) $text;
    }

    /**
     * All pads, newest first; with $tags, only those that have every one of them.
     *
     * @param list<string> $tags normalized (Tags::normalize())
     * @return list<array{id: string, title: string, created_at: int, updated_at: int}>
     */
    public function all(array $tags = []): array
    {
        [$where, $params] = $tags === [] ? ['1', []] : Tags::filter($tags);
        $stmt = $this->db->prepare("SELECT p.id, p.title, p.created_at, p.updated_at FROM pads p WHERE $where ORDER BY p.updated_at DESC");
        $stmt->execute($params);
        return array_values(array_map(static fn(array $r): array => [
            'id' => $r['id'],
            'title' => $r['title'],
            'created_at' => (int) $r['created_at'],
            'updated_at' => (int) $r['updated_at'],
        ], $stmt->fetchAll()));
    }

    /**
     * Pads whose title or newest saved version contains $query (for admins), newest first, with a piece of
     * text around the first match. Edits after the newest version are not searched. LIKE ignores case for
     * ASCII letters only; the snippet search ignores it for all. With $tags, only pads that have every one.
     *
     * @param list<string> $tags normalized (Tags::normalize())
     * @return list<array{id: string, title: string, created_at: int, updated_at: int, snippet: string}>
     */
    public function search(string $query, int $limit = 100, array $tags = []): array
    {
        $like = '%' . addcslashes($query, '%_\\') . '%';
        [$where, $params] = $tags === [] ? ['1', []] : Tags::filter($tags);
        $stmt = $this->db->prepare(
            "SELECT p.id, p.title, p.created_at, p.updated_at, c.text FROM pads p
            LEFT JOIN checkpoints c ON c.id = (SELECT id FROM checkpoints WHERE pad = p.num ORDER BY upto_seq DESC, id DESC LIMIT 1)
            WHERE (p.title LIKE ? ESCAPE '\' OR c.text LIKE ? ESCAPE '\') AND $where
            ORDER BY p.updated_at DESC LIMIT ?",
        );
        $i = 0;
        foreach ([$like, $like, ...$params] as $value) {
            $stmt->bindValue(++$i, $value);
        }
        $stmt->bindValue(++$i, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_values(array_map(static fn(array $r): array => [
            'id' => $r['id'],
            'title' => $r['title'],
            'created_at' => (int) $r['created_at'],
            'updated_at' => (int) $r['updated_at'],
            'snippet' => self::snippet((string) $r['text'], $query),
        ], $stmt->fetchAll()));
    }

    /**
     * About 60 characters on each side of the first match, on one line; '' if the text does not contain it.
     */
    private static function snippet(string $text, string $query): string
    {
        $pos = mb_stripos($text, $query, 0, 'UTF-8');
        if ($pos === false) {
            return '';
        }
        $start = max(0, $pos - 60);
        $piece = mb_substr($text, $start, mb_strlen($query, 'UTF-8') + 120, 'UTF-8');
        $piece = trim((string) preg_replace('/\s+/u', ' ', $piece));
        return ($start > 0 ? '…' : '') . $piece . ($start + 120 + mb_strlen($query, 'UTF-8') < mb_strlen($text, 'UTF-8') ? '…' : '');
    }

    /**
     * Deletes the pad; the database cascades to updates, checkpoints, uploads and presentations.
     *
     * @return list<string> upload ids whose files must be removed from disk
     */
    public function delete(string $id): array
    {
        $this->buffer?->flush($this->db);
        $stmt = $this->db->prepare('SELECT id FROM uploads WHERE pad_id = ?');
        $stmt->execute([$id]);
        $uploads = array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
        $this->db->prepare('DELETE FROM pads WHERE id = ?')->execute([$id]);
        if ($this->cache !== null) {
            apcu_delete("{$this->cache}:exists:$id");
        }
        return $uploads;
    }

    /**
     * Deletes the pads that are empty and unchanged since $before ('delete_empty_pads_after_days'), with their
     * history, tags and presentations. Returns the ids of their uploads, whose files the caller removes.
     *
     * The server never reads the Yjs updates, so a pad counts as empty only when its text is known: it has
     * no updates and no saved version (nobody ever wrote in it), or its newest saved version has nothing but
     * whitespace and no update came after it. A pad with edits not saved as a version yet is kept, whatever
     * they contain. Checked and deleted in one write transaction, after writing back the write buffer, so an
     * edit cannot slip in between; one that reaches the buffer later finds no pad and is dropped, as after
     * an admin deletes a pad.
     *
     * @return list<string>
     */
    public function deleteEmpty(int $before): array
    {
        $this->buffer?->flush($this->db);
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // a batch that reaches beyond the newest version's upto_seq counts as newer (see addCheckpoint())
            $stmt = $this->db->prepare(
                'SELECT p.id, c.text FROM pads p
                LEFT JOIN checkpoints c ON c.id = (SELECT id FROM checkpoints WHERE pad = p.num ORDER BY upto_seq DESC, id DESC LIMIT 1)
                WHERE p.updated_at < ? AND NOT EXISTS (SELECT 1 FROM updates u WHERE u.pad = p.num AND u.seq > COALESCE(c.upto_seq, 0))',
            );
            $stmt->bindValue(1, $before, PDO::PARAM_INT);
            $stmt->execute();
            $uploads = [];
            $selectUploads = $this->db->prepare('SELECT id FROM uploads WHERE pad_id = ?');
            $delete = $this->db->prepare('DELETE FROM pads WHERE id = ?');
            foreach ($stmt->fetchAll() as ['id' => $id, 'text' => $text]) {
                if (!self::isBlank((string) $text) || ($this->buffer?->newest($id) ?? 0) > 0) {
                    continue;
                }
                $selectUploads->execute([$id]);
                array_push($uploads, ...array_map(strval(...), $selectUploads->fetchAll(PDO::FETCH_COLUMN)));
                $delete->execute([$id]);
                if ($this->cache !== null) {
                    apcu_delete("{$this->cache}:exists:$id");
                }
            }
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        $this->db->exec('COMMIT');
        return $uploads;
    }

    /**
     * Nothing but whitespace, also Unicode spaces (no-break, ideographic, ...), zero-width spaces and the BOM.
     * Text that is not valid UTF-8 is not blank.
     */
    public static function isBlank(string $text): bool
    {
        return preg_match('/^[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]*$/u', $text) === 1;
    }

    /**
     * With a buffer, writes waiting updates now (before stopping PHP-FPM).
     */
    public function flushNow(): void
    {
        $this->buffer?->flushIfWaiting($this->db);
    }

    /**
     * After any response: with a buffer, makes sure waiting updates are written soon (UpdateBuffer::flushSoon()).
     */
    public function flushSoon(): void
    {
        $this->buffer?->flushSoon($this->db);
    }

    /**
     * Stores updates of one pad as one row (nothing if the pad was deleted). OR IGNORE: a flush that died
     * between its commit and removing its entries from APCu writes the same batch again. Call inside a
     * transaction.
     *
     * @param non-empty-list<array{int, string}> $updates sequence number and data, ascending
     */
    public static function insertBatch(PDO $db, string $id, array $updates, int $now): void
    {
        $last = $updates[count($updates) - 1][0];
        $parts = null;
        if (count($updates) > 1) {
            // per update: how far below the batch's number it is, and its length
            $parts = '';
            foreach ($updates as [$seq, $data]) {
                $parts .= pack('NN', $last - $seq, strlen($data));
            }
        }
        $stmt = $db->prepare('INSERT OR IGNORE INTO updates (seq, pad, data, parts, created_at) SELECT ?, num, ?, ?, ? FROM pads WHERE id = ?');
        $stmt->bindValue(1, $last, PDO::PARAM_INT);
        $stmt->bindValue(2, implode('', array_column($updates, 1)), PDO::PARAM_LOB);
        $stmt->bindValue(3, $parts, $parts === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
        $stmt->bindValue(4, $now, PDO::PARAM_INT);
        $stmt->bindValue(5, $id);
        $stmt->execute();
    }

    /**
     * The updates in a stored batch (see insertBatch()).
     *
     * @return list<array{int, string}> sequence number and data
     */
    private function unpackBatch(int $seq, string $data, ?string $parts): array
    {
        if ($parts === null) {
            return [[$seq, $data]];
        }
        $out = [];
        $offset = 0;
        foreach (str_split($parts, 8) as $part) {
            ['below' => $below, 'length' => $length] = unpack('Nbelow/Nlength', $part) ?: throw new \UnexpectedValueException('Broken update batch');
            $out[] = [$seq - $below, substr($data, $offset, $length)];
            $offset += $length;
        }
        return $out;
    }

    /**
     * The first level-1 heading, or '' if there is none.
     */
    public static function titleOf(string $text): string
    {
        // the same rule as titleOf() in frontend/src/titlehash.js: lines inside fenced code blocks do not count
        $fence = null;
        // like the JS split(/\r?\n/). Not \R: without the u flag it also matches the byte 0x85, which is part of
        // many UTF-8 letters (Å, ą, ń, х, ...), and the title would be cut in the middle of one
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            if ($fence !== null) {
                if (preg_match('/^ {0,3}(`{3,}|~{3,})\s*$/', $line, $m) && $m[1][0] === $fence[0] && strlen($m[1]) >= strlen($fence)) {
                    $fence = null;
                }
            } elseif (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m)) {
                $fence = $m[1];
            } elseif (preg_match('/^ {0,3}#[ \t]+(.+?)[ \t#]*$/', $line, $m)) {
                return mb_scrub(mb_substr(trim($m[1]), 0, 200), 'UTF-8');
            }
        }
        return '';
    }
}
