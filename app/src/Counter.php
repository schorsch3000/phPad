<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * Fixed-window counters for rate limiting. Uses APCu when it is installed and enabled,
 * otherwise a table in SQLite, so limits work either way; APCu just saves the database writes.
 */
final readonly class Counter
{
    private bool $apcu;

    /**
     * @param string $scope keeps the counters of tenants apart in APCu, which they share (Tenants::tag())
     */
    public function __construct(
        private PDO $db,
        private string $scope = '',
    ) {
        $this->apcu = function_exists('apcu_enabled') && apcu_enabled();
    }

    /**
     * Counts one hit for $key in the current window of $windowSeconds and returns whether it is within $limit.
     *
     * @param positive-int $limit
     * @param positive-int $windowSeconds
     * @param positive-int $sample count every n-th request n times (SQLite only; for high limits)
     */
    public function allow(string $key, int $limit, int $windowSeconds, int $now, int $sample = 1): bool
    {
        $window = intdiv($now, $windowSeconds);
        $fullKey = "phpad:{$this->scope}$key:$window";
        $expires = ($window + 1) * $windowSeconds;

        if ($this->apcu) {
            apcu_add($fullKey, 0, $expires - $now + 1);
            $count = apcu_inc($fullKey);
            if ($count !== false) {
                return $count <= $limit;
            }
            // the entry was evicted between add and inc: fall through to the database
        }

        // In SQLite every count is a write. For high limits (sample > 1) only every sample-th request
        // writes, counting sample at once; the others just read. Same limit on average, a fraction of
        // the writes (which compete for the single writer lock with the actual edits).
        if ($sample > 1 && random_int(1, $sample) !== 1) {
            $stmt = $this->db->prepare('SELECT value FROM counters WHERE key = ?');
            $stmt->execute([$fullKey]);
            return (int) $stmt->fetchColumn() <= $limit;
        }
        $stmt = $this->db->prepare(
            'INSERT INTO counters (key, value, expires_at) VALUES (?, ?, ?)
             ON CONFLICT (key) DO UPDATE SET value = value + excluded.value
             RETURNING value'
        );
        $stmt->execute([$fullKey, $sample, $expires]);
        return (int) $stmt->fetchColumn() <= $limit;
    }

    public function purge(int $now): void
    {
        $this->db->prepare('DELETE FROM counters WHERE expires_at < ?')->execute([$now]);
    }
}
