<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;

/**
 * phPad in PHP's built-in server, for tests that talk HTTP to it: htdocs/index.php with the data folder
 * $this->dir/data and APCu on (when it is installed), so the caches are part of what is tested. The
 * webroot is a copy with a stand-in build manifest, so pages render without `make build`.
 */
trait ServesHttp
{
    private string $dir;
    private int $port;
    /** @var resource|null */
    private $server;

    private function makeDir(string $name): void
    {
        $this->dir = sys_get_temp_dir() . "/phpad-$name-" . bin2hex(random_bytes(4));
        mkdir("$this->dir/data", 0700, true);
    }

    /**
     * A data folder of one site with an admin password.
     */
    private function writeSite(string $dir, string $access, string $adminPassword): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $values = Config::fromArray(['access' => $access, 'server_secret' => bin2hex(random_bytes(32))])->toArray();
        $values['passwords']['admin'] = [password_hash($adminPassword, PASSWORD_BCRYPT, ['cost' => 4])];  // fast to check
        $values['passwords']['user'] = [password_hash("$adminPassword-user", PASSWORD_BCRYPT, ['cost' => 4])];
        file_put_contents("$dir/config.php", Config::template($values));
    }

    private function startServer(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $root = dirname(__DIR__, 2);
        mkdir("$this->dir/web/assets", 0700, true);
        copy("$root/htdocs/index.php", "$this->dir/web/index.php");
        file_put_contents("$this->dir/web/assets/manifest.json", '{"js":"main.js","css":"main.css"}');
        $env = [
            'PHPAD_APP_DIR' => "$root/app",
            'PHPAD_DATA_DIR' => "$this->dir/data",
            'PHPAD_CONFIG_CACHE_SECONDS' => '15',
            'PHPAD_WRITE_BUFFER_SECONDS' => '0.05',  // the built-in server waits for the flush: keep it short
            // no nchan here: publishes fail at once (and are logged), subscribing only sets a header
            'NCHAN_KEY' => 'test',
            'NCHAN_PUB_SOCKET' => "$this->dir/no-nchan.sock",
            'PATH' => (string) getenv('PATH'),
        ];
        $command = [PHP_BINARY, '-d', 'apc.enable_cli=1', '-S', "127.0.0.1:$this->port", '-t', "$this->dir/web", "$this->dir/web/index.php"];
        $server = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$this->dir/server.log", 'a'], 2 => ['file', "$this->dir/server.log", 'a']], $pipes, $root, $env);
        self::assertIsResource($server);
        $this->server = $server;
        for ($i = 0; $i < 100; $i++) {
            $conn = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.1);
            if ($conn !== false) {
                fclose($conn);
                return;
            }
            usleep(50_000);
        }
        self::fail('the PHP server did not start: ' . @file_get_contents("$this->dir/server.log"));
    }

    private function stopServer(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if (isset($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /**
     * One HTTP/1.0 request, so the Host header is exactly $host (or missing with null).
     *
     * @param array<mixed>|null $json
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    private function request(?string $host, string $method, string $path, ?array $json = null, array $headers = []): array
    {
        $conn = fsockopen('127.0.0.1', $this->port, $errno, $error, 5);
        self::assertNotFalse($conn, $error);
        $body = $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR);
        $head = "$method $path HTTP/1.0\r\n" . ($host === null ? '' : "Host: $host\r\n");
        if ($json !== null) {
            $headers += ['Content-Type' => 'application/json'];
        }
        $headers['Content-Length'] = (string) strlen($body);
        foreach ($headers as $name => $value) {
            $head .= "$name: $value\r\n";
        }
        fwrite($conn, "$head\r\n$body");
        $response = (string) stream_get_contents($conn);
        fclose($conn);

        [$rawHead, $rawBody] = explode("\r\n\r\n", $response, 2) + ['', ''];
        $lines = explode("\r\n", $rawHead);
        $status = (int) (explode(' ', array_shift($lines))[1] ?? 0);
        $parsed = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + ['', ''];
            $parsed[strtolower($name)] = trim($value);
        }
        return ['status' => $status, 'headers' => $parsed, 'body' => $rawBody, 'json' => json_decode($rawBody, true)];
    }

    /**
     * @return array{Cookie: string, X-CSRF-Token: string} the headers of a logged-in request
     */
    private function login(?string $host, string $password): array
    {
        $response = $this->request($host, 'POST', '/api/login', ['password' => $password]);
        self::assertSame(200, $response['status'], $response['body']);
        if (!preg_match('/^phpad_auth=([^;]+)/', $response['headers']['set-cookie'] ?? '', $m)) {
            self::fail('no login cookie');
        }
        $cookie = 'phpad_auth=' . $m[1];
        $me = $this->request($host, 'GET', '/api/me', headers: ['Cookie' => $cookie]);
        return ['Cookie' => $cookie, 'X-CSRF-Token' => (string) $me['json']['csrf']];
    }
}
