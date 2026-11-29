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
 * instead of TCP on 127.0.0.1:8090.
 *
 * Publishing speaks HTTP/1.1 over a persistent connection (one per PHP-FPM worker, kept across
 * requests). curl set up a new connection per request, which cost about 1.6 ms CPU per publish on a
 * Raspberry Pi, and over TCP each closed connection stayed in the kernel's connection tracking for
 * 120 s (on small Docker hosts that table filled up under load).
 */
final class Nchan
{
    private const string PUB_ADDRESS = 'tcp://127.0.0.1:8090';
    private const string SUB_PATH = '/_nchan_sub/';
    private const string CHANNEL_PATTERN = '/^[A-Za-z0-9_-]{1,200}$/';

    private readonly string $key;
    private readonly ?string $socket;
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
        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $request = "POST /pub?chan=$channel HTTP/1.1\r\nHost: localhost\r\nX-Pub-Key: {$this->key}\r\n"
            . "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
        // a kept connection may have been closed by nginx meanwhile (keepalive_timeout, keepalive_requests):
        // nginx only closes between requests, so then nothing was published and a new connection may retry
        $this->lastStatus = $this->exchange($request, fresh: false) ?? $this->exchange($request, fresh: true) ?? 0;
        return $this->lastStatus >= 200 && $this->lastStatus < 300;
    }

    /**
     * The kept connection to nginx's publish location, or a new one.
     *
     * @return resource|null
     */
    private function connect(): mixed
    {
        $address = $this->socket === null ? self::PUB_ADDRESS : 'unix://' . $this->socket;
        $conn = @stream_socket_client($address, $errno, $error, 1, STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT);
        return $conn === false ? null : $conn;
    }

    /**
     * Sends one request on the kept connection (or a new one) and reads the response.
     * Returns its status, or null if the connection failed.
     */
    private function exchange(string $request, bool $fresh): ?int
    {
        $conn = $this->connect();
        if ($conn !== null && $fresh) {
            // drop the kept one: the next connect to the same address gets a new connection
            fclose($conn);
            $conn = $this->connect();
        }
        if ($conn === null) {
            return null;
        }
        stream_set_timeout($conn, 2);
        if (@fwrite($conn, $request) !== strlen($request)) {
            fclose($conn);
            return null;
        }
        $status = null;
        $length = null;
        $close = false;
        while (($line = fgets($conn)) !== false && $line !== "\r\n") {
            if ($status === null) {
                if (!preg_match('#^HTTP/1\.[01] (\d{3})#', $line, $m)) {
                    break;
                }
                $status = (int) $m[1];
            } elseif (preg_match('/^Content-Length:\s*(\d+)/i', $line, $m)) {
                $length = (int) $m[1];
            } elseif (preg_match('/^Connection:\s*close/i', $line)) {
                $close = true;
            }
        }
        if ($status === null || $line === false || $length === null) {
            fclose($conn);  // broken or unexpected: start over with a new connection next time
            return $status;
        }
        if ($length > 0 && strlen((string) stream_get_contents($conn, $length)) !== $length) {
            $close = true;
        }
        if ($close) {
            fclose($conn);
        }
        return $status;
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
