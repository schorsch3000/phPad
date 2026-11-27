<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\NchanPublisher;
use PHPUnit\Framework\TestCase;

final class NchanPublisherTest extends TestCase
{
    /**
     * @param list<int> $statuses what the fake nchan answers, one per attempt
     * @return array{bool, int} result and number of attempts
     */
    private function publish(array $statuses): array
    {
        $attempts = 0;
        $publisher = new NchanPublisher(static function () use (&$attempts, $statuses): int {
            return $statuses[$attempts++] ?? 0;
        });
        $result = $publisher->publish('pad_x', ['type' => 'update']);
        return [$result, $attempts];
    }

    public function testDeliveredAtOnce(): void
    {
        self::assertSame([true, 1], $this->publish([201]));
        self::assertSame([true, 1], $this->publish([202]), 'stored for later subscribers is fine too');
    }

    public function testATransientFailureIsRetriedOnce(): void
    {
        ini_set('error_log', '/dev/null');
        self::assertSame([true, 2], $this->publish([0, 201]));
        self::assertSame([true, 2], $this->publish([502, 201]));
        self::assertSame([false, 2], $this->publish([0, 0]));
    }

    public function testAWrongKeyOrChannelIsNotRetried(): void
    {
        ini_set('error_log', '/dev/null');
        self::assertSame([false, 1], $this->publish([403]));
        self::assertSame([false, 1], $this->publish([400]));
    }
}
