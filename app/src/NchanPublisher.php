<?php

declare(strict_types=1);

namespace Phpad;

final readonly class NchanPublisher implements Publisher
{
    private const int RETRY_DELAY_US = 100_000;

    /** @var \Closure(string, mixed): int sends one message, returns the HTTP status (0: no connection) */
    private \Closure $send;

    /**
     * @param (\Closure(string, mixed): int)|null $send for tests; by default the Nchan class
     */
    public function __construct(?\Closure $send = null)
    {
        $this->send = $send ?? static function (string $channel, mixed $data): int {
            static $nchan = null;
            $nchan ??= new \Nchan();
            $nchan->publish($channel, $data);
            return $nchan->lastStatus();
        };
    }

    public function publish(string $channel, mixed $data): bool
    {
        $status = ($this->send)($channel, $data);
        // a hiccup (no connection, nginx busy) is worth one more try; a wrong key or channel is not
        if ($status === 0 || $status >= 500) {
            usleep(self::RETRY_DELAY_US);
            $status = ($this->send)($channel, $data);
        }
        if ($status >= 200 && $status < 300) {
            return true;
        }
        // the data is stored already; open tabs catch up within a minute (and on every reconnect)
        error_log("phpad: nchan publish to $channel failed, HTTP $status");
        return false;
    }
}
