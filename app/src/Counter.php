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

    public function __construct(
        private PDO $db
    ) {
        $this->apcu = function_exists('apcu_enabled') && apcu_enabled();
    }

    /**
     * Counts one hit for $key in the current window of $windowSeconds and returns whether it is within $limit.
     *
     * @param positive-int $limit
     * @param positive-int $windowSeconds
     */
    public function allow(string $key, int $limit, int $windowSeconds, int $now): bool
    {
        $window = intdiv($now, $windowSeconds);
        $fullKey = "phpad:$key:$window";
        $expires = ($window + 1) * $windowSeconds;

        if ($this->apcu) {
            apcu_add($fullKey, 0, $expires - $now + 1);
            $count = apcu_inc($fullKey);
            if ($count !== false) {
                return $count <= $limit;
            }
            // the entry was evicted between add and inc: fall through to the database
        }

        $stmt = $this->db->prepare(
            'INSERT INTO counters (key, value, expires_at) VALUES (?, 1, ?)
             ON CONFLICT (key) DO UPDATE SET value = value + 1
             RETURNING value'
        );
        $stmt->execute([$fullKey, $expires]);
        return (int) $stmt->fetchColumn() <= $limit;
    }

    public function purge(int $now): void
    {
        $this->db->prepare('DELETE FROM counters WHERE expires_at < ?')->execute([$now]);
    }
}
