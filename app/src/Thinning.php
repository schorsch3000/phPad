<?php

declare(strict_types=1);

namespace Phpad;

/**
 * Decides which history checkpoints to keep:
 * everything younger than keepAllDays, then the newest per day until dailyDays,
 * the newest per ISO week until weeklyDays, and the newest per month after that.
 * The newest checkpoint overall is always kept, because it is the base of the current document.
 */
final class Thinning
{
    /**
     * @param list<array{id: int, created_at: int}> $checkpoints
     * @return list<int> ids to delete
     */
    public static function toDelete(array $checkpoints, int $now, int $keepAllDays, int $dailyDays, int $weeklyDays): array
    {
        usort($checkpoints, static fn(array $a, array $b): int => [$b['created_at'], $b['id']] <=> [$a['created_at'], $a['id']]);

        $seen = [];
        $delete = [];
        foreach ($checkpoints as $i => $cp) {
            $ageDays = ($now - $cp['created_at']) / 86400;
            if ($ageDays < $keepAllDays) {
                continue;
            }
            $format = match (true) {
                $ageDays < $dailyDays  => 'Y-m-d',
                $ageDays < $weeklyDays => 'o-\WW',
                default                => 'Y-m',
            };
            $bucket = gmdate($format, $cp['created_at']);
            if (isset($seen[$bucket])) {
                $delete[] = $cp['id'];
            } else {
                $seen[$bucket] = true; // newest in this bucket, because the list is sorted newest first
            }
        }
        return $delete;
    }
}
