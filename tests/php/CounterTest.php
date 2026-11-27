<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Counter;
use Phpad\Db;
use PHPUnit\Framework\TestCase;

final class CounterTest extends TestCase
{
    public function testLimitPerWindow(): void
    {
        $counter = new Counter(Db::open(':memory:', __DIR__ . '/../../app/migrations'));
        $now = 1_800_000_000;  // a multiple of 60, so the window starts here

        self::assertTrue($counter->allow('login:1.2.3.4', 2, 60, $now));
        self::assertTrue($counter->allow('login:1.2.3.4', 2, 60, $now + 1));
        self::assertFalse($counter->allow('login:1.2.3.4', 2, 60, $now + 2));
        self::assertTrue($counter->allow('login:5.6.7.8', 2, 60, $now + 2), 'other key');
        self::assertTrue($counter->allow('login:1.2.3.4', 2, 60, $now + 60), 'next window');
    }

    public function testSampledCountingKeepsTheLimitOnAverageWithFewerWrites(): void
    {
        $db = Db::open(':memory:', __DIR__ . '/../../app/migrations');
        $counter = new Counter($db);
        $now = 1_800_000_000;

        $allowed = 0;
        for ($i = 0; $i < 1000; $i++) {
            $allowed += $counter->allow('awareness:1.2.3.4', 300, 60, $now, 10) ? 1 : 0;
        }
        // about 300 get through (the limit), counted in steps of 10 by about 100 writes instead of 1000.
        // Random: the limit is reached after 30 sampled writes, about 300 ± 52 requests; ±4 sigma here.
        self::assertGreaterThan(90, $allowed);
        self::assertLessThan(510, $allowed);
        $stmt = $db->prepare('SELECT value FROM counters');
        $stmt->execute();
        $value = (int) $stmt->fetchColumn();
        self::assertSame(0, $value % 10);
        self::assertGreaterThan(600, $value);
        self::assertLessThan(1400, $value);
    }
}
