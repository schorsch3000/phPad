<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Thinning;
use PHPUnit\Framework\TestCase;

final class ThinningTest extends TestCase
{
    private const int NOW = 1_800_000_000;
    private const int HOUR = 3600;
    private const int DAY = 86400;

    /**
     * @return list<int> remaining ages in hours
     */
    private function keep(int ...$agesInHours): array
    {
        $checkpoints = [];
        foreach (array_values($agesInHours) as $i => $age) {
            $checkpoints[] = ['id' => $i + 1, 'created_at' => self::NOW - $age * self::HOUR];
        }
        $delete = Thinning::toDelete($checkpoints, self::NOW, 7, 30, 365);
        $kept = [];
        foreach ($checkpoints as $cp) {
            if (!in_array($cp['id'], $delete, true)) {
                $kept[] = (int) round((self::NOW - $cp['created_at']) / self::HOUR);
            }
        }
        return $kept;
    }

    public function testKeepsEverythingFromTheLastWeek(): void
    {
        self::assertSame([1, 2, 3, 50, 160], $this->keep(1, 2, 3, 50, 160));
    }

    public function testKeepsOneCheckpointPerOlderDay(): void
    {
        $start = intdiv(self::NOW, self::DAY) * self::DAY;  // midnight UTC
        $offset = (int) ((self::NOW - $start) / self::HOUR);
        // three checkpoints on the same day, 10 days ago
        $day10 = 10 * 24 + $offset;
        self::assertSame([$day10 - 3], $this->keep($day10 - 3, $day10 - 2, $day10 - 1));
    }

    public function testOlderRangesKeepOnePerWeekThenPerMonth(): void
    {
        $kept = $this->keep(...array_map(static fn(int $d): int => $d * 24, range(31, 800, 1)));
        // about one per week between 30 and 365 days, then about one per month
        self::assertGreaterThan(40, count($kept));
        self::assertLessThan(70, count($kept));
    }

    public function testNewestIsAlwaysKeptEvenWhenOld(): void
    {
        self::assertSame([400 * 24], $this->keep(400 * 24, 400 * 24 + 1));
    }
}
