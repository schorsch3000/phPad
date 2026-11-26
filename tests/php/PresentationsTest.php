<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Db;
use Phpad\HttpError;
use Phpad\PadStore;
use Phpad\Presentations;
use PHPUnit\Framework\TestCase;

final class PresentationsTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private Presentations $presentations;
    private string $padId;

    protected function setUp(): void
    {
        $db = Db::open(':memory:', __DIR__ . '/../../app/migrations');
        $this->presentations = new Presentations($db);
        $this->padId = new PadStore($db)->create(self::NOW);
    }

    private function expectStatus(int $status, callable $fn): void
    {
        try {
            $fn();
            self::fail("expected HTTP $status");
        } catch (HttpError $e) {
            self::assertSame($status, $e->status);
        }
    }

    public function testOnlyTheTokenHolderControlsTheSlides(): void
    {
        ['id' => $id, 'token' => $token] = $this->presentations->start($this->padId, self::NOW);

        $this->presentations->control($id, $token, self::NOW);  // no exception
        $this->expectStatus(403, fn() => $this->presentations->control($id, 'wrong', self::NOW));
        $this->expectStatus(403, fn() => $this->presentations->control($id, null, self::NOW));

        $this->presentations->setSlide($id, 3, self::NOW + 5);
        self::assertSame(['pad_id' => $this->padId, 'slide' => 3, 'ended' => false], $this->presentations->get($id, self::NOW + 5));
    }

    public function testEndsWithoutHeartbeat(): void
    {
        ['id' => $id, 'token' => $token] = $this->presentations->start($this->padId, self::NOW);

        $this->presentations->heartbeat($id, self::NOW + 20);
        self::assertFalse($this->presentations->get($id, self::NOW + 20 + Presentations::TIMEOUT)['ended'] ?? null);
        self::assertTrue($this->presentations->get($id, self::NOW + 21 + Presentations::TIMEOUT)['ended'] ?? null);
        $this->expectStatus(410, fn() => $this->presentations->control($id, $token, self::NOW + 21 + Presentations::TIMEOUT));
    }

    public function testEndAndPurge(): void
    {
        ['id' => $id, 'token' => $token] = $this->presentations->start($this->padId, self::NOW);
        $this->presentations->end($id, self::NOW + 1);
        self::assertTrue($this->presentations->get($id, self::NOW + 2)['ended'] ?? null);
        $this->expectStatus(410, fn() => $this->presentations->control($id, $token, self::NOW + 2));

        $this->presentations->purge(self::NOW + 86400);
        self::assertNotNull($this->presentations->get($id, self::NOW + 86400), 'kept for a day');
        $this->presentations->purge(self::NOW + 86400 + 2);
        self::assertNull($this->presentations->get($id, self::NOW + 86400 + 2));
    }

    public function testUnknownIdsAreNotFound(): void
    {
        self::assertNull($this->presentations->get('not-an-id', self::NOW));
        self::assertNull($this->presentations->get(str_repeat('a', 22), self::NOW));
    }
}
