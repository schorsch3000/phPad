<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * Write-behind for Yjs updates: a POST stores its updates in APCu and answers at once; about every
 * $interval seconds one worker writes everything collected into SQLite in a single transaction. One
 * commit per edit cost about a third of the CPU of an edit and most of the SD card writes on a
 * Raspberry Pi. The price: if PHP-FPM restarts or crashes, the last seconds of edits are lost on the
 * server (open tabs send them back when they reconnect).
 *
 * Sequence numbers still come from one counter for all pads and are never reused. Readers see a prefix:
 * a writer stores its entries before it raises the committed counter (both under one lock), and a
 * reader takes the counter first, then the buffered entries up to it, then SQLite. An entry flushed in
 * between is in SQLite by then (the flush commits before it removes entries from APCu).
 */
final readonly class UpdateBuffer
{
    /**
     * Numbers handed out from APCu are reserved in SQLite (sqlite_sequence) in blocks of this size, so after an
     * APCu restart counting continues above every number given out before, also above lost ones.
     */
    private const int SEQ_BLOCK = 1_000_000;

    /**
     * Lifetime of the APCu locks, which frees a lock whose holder died. It must be longer than anything done
     * while holding one: a flush, or an append that writes to SQLite (reserving numbers, APCu full), each of
     * which can wait busy_timeout (5 s) for the database. Expiring under a live holder would hand out the
     * same numbers twice.
     */
    private const int LOCK_SECONDS = 60;

    /**
     * How long a request waits for a lock before it answers 503 (the browser retries).
     */
    private const float LOCK_WAIT_SECONDS = 10.0;

    private function __construct(
        private string $ns,
        private float $interval,
    ) {}

    /**
     * The buffer for this database file, or null without APCu or with $interval 0. The namespace contains the
     * file's inode, so a replaced database (or the fresh one of each test run) does not get old entries.
     */
    public static function forDatabase(string $file, float $interval): ?self
    {
        if ($interval <= 0 || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return null;
        }
        clearstatcache(true, $file);
        return new self('phpad:buf:' . $file . ':' . (is_file($file) ? fileinode($file) : 0), $interval);
    }

    /**
     * Assigns sequence numbers to $updates and keeps them until the next flush.
     *
     * @param non-empty-list<string> $updates
     * @return non-empty-list<int> their sequence numbers
     */
    public function append(PDO $db, string $pad, array $updates, int $now): array
    {
        $this->lock('lock');
        try {
            $seq = apcu_fetch("{$this->ns}:committed", $found);
            $reserved = apcu_fetch("{$this->ns}:reserved");
            if (!$found || !is_int($seq) || !is_int($reserved)) {
                $stmt = $db->prepare("SELECT COALESCE(MAX(seq), 0) FROM sqlite_sequence WHERE name = 'updates'");
                $stmt->execute();
                $seq = $reserved = (int) $stmt->fetchColumn();
            }
            $rows = [];
            foreach ($updates as $data) {
                $rows[] = [++$seq, $pad, $data, $now];
            }
            if ($seq > $reserved) {
                $reserved = $seq + self::SEQ_BLOCK;
                $this->reserve($db, $reserved);
                apcu_store("{$this->ns}:reserved", $reserved);
            }
            $stored = [];
            foreach ($rows as [$s,, $data]) {
                if (!apcu_store("{$this->ns}:u:$pad:$s", [$data, $now])) {
                    // APCu is full: these go straight to SQLite, still under the lock and with their
                    // numbers, so readers never see a later number before them
                    foreach ($stored as $done) {
                        apcu_delete("{$this->ns}:u:$pad:$done");
                    }
                    $this->insert($db, $rows);
                    break;
                }
                $stored[] = $s;
            }
            apcu_store("{$this->ns}:committed", $seq);
            return array_column($rows, 0);
        } finally {
            apcu_delete("{$this->ns}:lock");
        }
    }

    /**
     * Buffered updates of $pad after $after, in order. Call before reading SQLite (see the class comment).
     *
     * @return list<array{seq: int, data: string}>
     */
    public function pending(string $pad, int $after): array
    {
        $committed = $this->committed();
        $out = [];
        foreach ($this->entries('/^' . preg_quote("{$this->ns}:u:$pad:", '/') . '\d+$/') as [$seq,, $data]) {
            if ($seq > $after && $seq <= $committed) {
                $out[$seq] = ['seq' => $seq, 'data' => $data];
            }
        }
        ksort($out);
        return array_values($out);
    }

    /**
     * Writes everything buffered into SQLite, in one transaction. Updates of pads deleted meanwhile are dropped.
     */
    public function flush(PDO $db): void
    {
        $this->lock('flushing');
        try {
            $committed = $this->committed();
            $entries = $this->entries('/^' . preg_quote("{$this->ns}:u:", '/') . '[A-Za-z0-9_-]+:\d+$/');
            $entries = array_filter($entries, static fn(array $e): bool => $e[0] <= $committed);
            if ($entries !== []) {
                $this->insert($db, array_values($entries));
                foreach ($entries as [$seq, $pad]) {
                    apcu_delete("{$this->ns}:u:$pad:$seq");
                }
            }
            if ($committed !== PHP_INT_MAX) {
                apcu_store("{$this->ns}:flushed", $committed);
            }
        } finally {
            apcu_delete("{$this->ns}:flushing");
        }
    }

    /**
     * Writes waiting updates now, waiting for a flush another worker is running.
     */
    public function flushIfWaiting(PDO $db): void
    {
        if ($this->hasUnflushed()) {
            $this->flush($db);
        }
    }

    /**
     * Call after any response: if updates are waiting, the first request takes the job, waits $interval and
     * flushes, as long as new updates keep arriving (for a bounded number of rounds). Any request does it,
     * so a periodic request (Docker's health check, a cron job with curl) writes back what was left when
     * the last writer's job ended, and costs two APCu reads otherwise.
     */
    public function flushSoon(PDO $db): void
    {
        if (!$this->hasUnflushed() || !apcu_add("{$this->ns}:scheduled", 1, (int) ceil($this->interval) + 30)) {
            return;  // another worker will
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        // a bounded number of rounds, so this worker returns to serving requests and never runs into
        // PHP's time limits; the next POST takes the job again
        $rounds = 0;
        do {
            set_time_limit(30);
            usleep((int) ($this->interval * 1.0e6));  // collect for one interval, then write all of it at once
            $this->flush($db);
            apcu_delete("{$this->ns}:scheduled");
            // updates appended after the flush read the counter, by requests that saw the job taken
        } while (++$rounds < 10 && $this->hasUnflushed() && apcu_add("{$this->ns}:scheduled", 1, (int) ceil($this->interval) + 30));
    }

    /**
     * The newest buffered sequence number of $pad, 0 if none.
     */
    public function newest(string $pad): int
    {
        $seqs = array_column($this->pending($pad, 0), 'seq');
        return $seqs === [] ? 0 : max($seqs);
    }

    /**
     * Forgets buffered updates of $pad up to $upto: a checkpoint that covers them was stored.
     */
    public function dropCovered(string $pad, int $upto): void
    {
        foreach ($this->pending($pad, 0) as ['seq' => $seq]) {
            if ($seq <= $upto) {
                apcu_delete("{$this->ns}:u:$pad:$seq");
            }
        }
    }

    /**
     * The highest number whose entries are stored. Should APCu have lost the counter but not the entries,
     * all of them count, so none becomes invisible or is never written.
     */
    private function committed(): int
    {
        $committed = apcu_fetch("{$this->ns}:committed");
        return is_int($committed) ? $committed : PHP_INT_MAX;
    }

    private function reserve(PDO $db, int $upto): void
    {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $db->prepare("UPDATE sqlite_sequence SET seq = MAX(seq, ?) WHERE name = 'updates'");
            $stmt->bindValue(1, $upto, PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->rowCount() === 0) {
                $stmt = $db->prepare("INSERT INTO sqlite_sequence (name, seq) VALUES ('updates', ?)");
                $stmt->bindValue(1, $upto, PDO::PARAM_INT);
                $stmt->execute();
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * @param list<array{int, string, string, int}> $rows seq, pad, data, created_at
     */
    private function insert(PDO $db, array $rows): void
    {
        $db->exec('BEGIN IMMEDIATE');
        try {
            // OR IGNORE: a flush that died between its commit and removing the entries from APCu
            $insert = $db->prepare('INSERT OR IGNORE INTO updates (seq, pad_id, data, created_at) SELECT ?, ?, ?, ? WHERE EXISTS (SELECT 1 FROM pads WHERE id = ?)');
            $touched = [];
            foreach ($rows as [$seq, $pad, $data, $at]) {
                $insert->bindValue(1, $seq, PDO::PARAM_INT);
                $insert->bindValue(2, $pad);
                $insert->bindValue(3, $data, PDO::PARAM_LOB);
                $insert->bindValue(4, $at, PDO::PARAM_INT);
                $insert->bindValue(5, $pad);
                $insert->execute();
                $touched[$pad] = max($touched[$pad] ?? 0, $at);
            }
            // at most once a minute: the admin list does not need it per keystroke
            $stmt = $db->prepare('UPDATE pads SET updated_at = ? WHERE id = ? AND updated_at < ?');
            foreach ($touched as $pad => $at) {
                $stmt->execute([$at, $pad, $at - 60]);
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function hasUnflushed(): bool
    {
        $committed = apcu_fetch("{$this->ns}:committed");
        if (!is_int($committed)) {
            // counter lost: entries may still be there (see committed())
            return $this->entries('/^' . preg_quote("{$this->ns}:u:", '/') . '/') !== [];
        }
        $flushed = apcu_fetch("{$this->ns}:flushed");
        return !is_int($flushed) || $committed > $flushed;
    }

    /**
     * @return list<array{int, string, string, int}> seq, pad, data, created_at
     */
    private function entries(string $pattern): array
    {
        $prefix = strlen("{$this->ns}:u:");
        $out = [];
        foreach (new \APCUIterator($pattern, APC_ITER_KEY | APC_ITER_VALUE) as $key => $item) {
            $value = $item['value'] ?? null;
            if (!is_array($value) || !is_string($value[0] ?? null) || !is_int($value[1] ?? null)) {
                continue;
            }
            $pos = strrpos($key, ':');
            $out[] = [(int) substr($key, $pos + 1), substr($key, $prefix, $pos - $prefix), $value[0], $value[1]];
        }
        return $out;
    }

    private function lock(string $name): void
    {
        // held for microseconds (a few APCu calls) or one flush; the TTL frees it if a worker died holding it
        $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
        while (!apcu_add("{$this->ns}:$name", 1, self::LOCK_SECONDS)) {
            if (microtime(true) > $deadline) {
                throw new HttpError(503, 'The server is busy, retrying');
            }
            usleep(50);
        }
    }
}
