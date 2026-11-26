<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * Periodic cleanup: run by app/bin/cleanup (cron) and on about 1 % of requests.
 */
final class Housekeeping
{
    public static function run(PDO $db, Config $config, Uploads $uploads, Presentations $presentations, Counter $counter, int $now): void
    {
        $uploads->purgeExpired($now);
        $counter->purge($now);
        $presentations->purge($now);

        // checkpoints are thinned when a new one is added; this catches pads nobody edits any more
        $select = $db->prepare('SELECT id, created_at FROM checkpoints WHERE pad_id = ?');
        $delete = $db->prepare('DELETE FROM checkpoints WHERE id = ?');
        $padIds = $db->prepare('SELECT id FROM pads');
        $padIds->execute();
        foreach ($padIds->fetchAll(PDO::FETCH_COLUMN) as $padId) {
            $select->execute([$padId]);
            $rows = array_values(array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'created_at' => (int) $r['created_at']], $select->fetchAll()));
            foreach (Thinning::toDelete($rows, $now, $config->keepAllDays, $config->dailyDays, $config->weeklyDays) as $checkpointId) {
                $delete->execute([$checkpointId]);
            }
        }
    }
}
