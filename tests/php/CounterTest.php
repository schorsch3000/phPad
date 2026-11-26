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
}
