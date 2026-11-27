<?php

declare(strict_types=1);

/**
 * Server-sent events via nginx + nchan.
 *
 * - subscribe(): call from a PHP endpoint after your own auth check;
 *   hands the client connection to nginx, the PHP worker is freed immediately.
 * - publish(): send a message to all subscribers of a channel;
 *   works from web requests and CLI / long-running workers.
 *
 * Requires the environment variable NCHAN_KEY (the publish key of this domain).
 * Optional NCHAN_PUB_SOCKET: path of a Unix socket on which nginx serves the publish location,
 * instead of TCP on 127.0.0.1:8090. A socket needs no TCP connection per publish (no port, no
 * TIME_WAIT, no connection-tracking entry, which on small Docker hosts filled up under load).
 */
final class Nchan
{
    private const string PUB_URL = 'http://127.0.0.1:8090/pub';
    private const string SOCKET_PUB_URL = 'http://localhost/pub';  // the host is not used with a socket
    private const string SUB_PATH = '/_nchan_sub/';
    private const string CHANNEL_PATTERN = '/^[A-Za-z0-9_-]{1,200}$/';

    private readonly string $key;
    private readonly ?string $socket;
    private ?CurlHandle $curl = null;
    private int $lastStatus = 0;

    public function __construct()
    {
        $key = getenv('NCHAN_KEY');
        if ($key === false || $key === '') {
            $key = $_SERVER['NCHAN_KEY'] ?? $_ENV['NCHAN_KEY'] ?? '';
        }
        if (!is_string($key) || $key === '') {
            throw new RuntimeException('Environment variable NCHAN_KEY is not set');
        }
        $this->key = $key;
        $socket = getenv('NCHAN_PUB_SOCKET');
        $this->socket = is_string($socket) && $socket !== '' ? $socket : null;
    }

    /**
     * Turn the current request into an SSE subscription on $channel.
     * Do your auth check BEFORE calling this. Never returns.
     */
    public function subscribe(string $channel): never
    {
        $this->checkChannel($channel);
        if (headers_sent($file, $line)) {
            throw new LogicException("Cannot subscribe: output already started in $file:$line");
        }
        header('X-Accel-Redirect: ' . self::SUB_PATH . $channel);
        exit;
    }

    /**
     * Publish $data (JSON-encoded) to all subscribers of $channel.
     * Returns true on success; see lastStatus() for the HTTP status on failure.
     */
    public function publish(string $channel, mixed $data): bool
    {
        $this->checkChannel($channel);

        // reuse one handle: keeps the connection to nginx alive in long-running workers
        $this->curl ??= curl_init();
        curl_reset($this->curl);
        curl_setopt_array($this->curl, [
            CURLOPT_URL => ($this->socket === null ? self::PUB_URL : self::SOCKET_PUB_URL) . '?chan=' . $channel,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['X-Pub-Key: ' . $this->key, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 2,
        ]);
        if ($this->socket !== null) {
            curl_setopt($this->curl, CURLOPT_UNIX_SOCKET_PATH, $this->socket);
        }

        $this->lastStatus = curl_exec($this->curl) === false
            ? 0
            : curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);

        return $this->lastStatus >= 200 && $this->lastStatus < 300;
    }

    /**
     * HTTP status of the last publish():
     * 201 = delivered to at least one subscriber, 202 = stored (nobody listening right now),
     * 403 = wrong key, 400 = invalid channel, 0 = connection failed.
     */
    public function lastStatus(): int
    {
        return $this->lastStatus;
    }

    private function checkChannel(string $channel): void
    {
        if (!preg_match(self::CHANNEL_PATTERN, $channel)) {
            throw new InvalidArgumentException("Invalid channel name: '$channel' (allowed: A-Z a-z 0-9 _ -)");
        }
    }
}
