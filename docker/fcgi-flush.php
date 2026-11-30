<?php

declare(strict_types=1);

use Phpad\Tenants;

// Sends one request with X-Phpad-Flush straight to PHP-FPM (FastCGI over its socket, no nginx), so phPad
// writes back the edits waiting in its write buffer. The entrypoint runs it on stop, after nginx is gone.
// With several tenants, one request per tenant (each has a write buffer of its own).
//   php fcgi-flush.php <php-fpm socket> <path of htdocs/index.php> [data dir]
// Exit status 0 when phPad answered 200 to every request.

[, $socket, $script, $dataDir] = $argv + [null, '/run/php/phpad.sock', '/srv/phpad/htdocs/index.php', getenv('PHPAD_DATA_DIR') ?: '/data'];

require dirname($script) . '/../app/src/bootstrap.php';

/** One FastCGI record: version 1, type, request id 1, content length, no padding. */
$record = static fn(int $type, string $content): string => pack('CCnnCx', 1, $type, 1, strlen($content), 0) . $content;
$pair = static function (string $name, string $value): string {
    $len = static fn(int $n): string => $n < 128 ? chr($n) : pack('N', $n | 0x80000000);
    return $len(strlen($name)) . $len(strlen($value)) . $name . $value;
};

$flush = static function (string $host) use ($socket, $script, $record, $pair): bool {
    $conn = @stream_socket_client("unix://$socket", $errno, $error, 5);
    if ($conn === false) {
        fwrite(STDERR, "fcgi-flush: cannot connect to $socket: $error\n");
        return false;
    }
    stream_set_timeout($conn, 10);

    $params = '';
    foreach (
        [
            'SCRIPT_FILENAME' => $script,
            'SCRIPT_NAME' => '/index.php',
            'DOCUMENT_ROOT' => dirname($script),
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/api/me',
            'QUERY_STRING' => '',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_NAME' => 'localhost',
            'HTTP_HOST' => $host,
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_PHPAD_FLUSH' => '1',
        ] as $name => $value
    ) {
        $params .= $pair($name, $value);
    }

    fwrite($conn, $record(1, pack('nCx5', 1, 0))  // BEGIN_REQUEST: responder, close afterwards
        . $record(4, $params) . $record(4, '')  // PARAMS, then the empty one that ends them
        . $record(5, ''));  // STDIN: empty

    $stdout = '';
    while (!feof($conn)) {
        $header = fread($conn, 8);
        if ($header === false || strlen($header) < 8) {
            break;
        }
        ['type' => $type, 'length' => $length, 'padding' => $padding] = unpack('Cversion/Ctype/nid/nlength/Cpadding/Creserved', $header);
        $content = $length > 0 ? (string) stream_get_contents($conn, $length) : '';
        if ($padding > 0) {
            fread($conn, $padding);
        }
        if ($type === 6) {
            $stdout .= $content;  // STDOUT: the response
        } elseif ($type === 3) {
            break;  // END_REQUEST
        }
    }
    fclose($conn);

    // PHP-FPM sends "Status: <code>" only when it is not 200
    $ok = $stdout !== '' && !preg_match('/^Status: (?!200)\d+/mi', $stdout);
    if (!$ok) {
        fwrite(STDERR, "fcgi-flush ($host): " . strtok($stdout, "\r\n") . "\n");
    }
    return $ok;
};

$ok = true;
$hosts = Tenants::hosts($dataDir) === null
    ? ['localhost']
    : array_keys(Tenants::dataDirs($dataDir, static function (string $host, RuntimeException $e): void {
        fwrite(STDERR, "fcgi-flush: {$e->getMessage()}\n");
    }));
foreach ($hosts as $host) {
    $ok = $flush($host) && $ok;
}
exit($ok ? 0 : 1);
