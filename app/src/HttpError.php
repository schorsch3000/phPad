<?php

declare(strict_types=1);

namespace Phpad;

/**
 * Thrown by handlers to end a request with an HTTP error; App turns it into a JSON response.
 */
final class HttpError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message
    ) {
        parent::__construct($message);
    }
}
