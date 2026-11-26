<?php

declare(strict_types=1);

namespace Phpad;

/**
 * Live delivery to browsers. Production uses nchan; tests use a fake.
 */
interface Publisher
{
    public function publish(string $channel, mixed $data): bool;
}
