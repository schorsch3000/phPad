<?php

declare(strict_types=1);

namespace Phpad;

final class NchanPublisher implements Publisher
{
    private ?\Nchan $nchan = null;

    public function publish(string $channel, mixed $data): bool
    {
        $this->nchan ??= new \Nchan();
        if ($this->nchan->publish($channel, $data)) {
            return true;
        }
        // the data is stored already; clients catch up on their next load or reconnect
        error_log("phpad: nchan publish to $channel failed, HTTP " . $this->nchan->lastStatus());
        return false;
    }
}
