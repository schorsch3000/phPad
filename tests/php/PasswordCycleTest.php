<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;
use PHPUnit\Framework\TestCase;

/**
 * app/bin/password-cycle, run as from cron with the password on stdin.
 */
final class PasswordCycleTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpad-cycle-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * @param list<string> $args
     * @return array{int, string} exit status and output
     */
    private function cycle(string $password, array $args, string $dataDir = ''): array
    {
        $command = implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, dirname(__DIR__, 2) . '/app/bin/password-cycle', ...$args]));
        $env = $dataDir === '' ? '' : 'PHPAD_DATA_DIR=' . escapeshellarg($dataDir) . ' ';
        exec('printf %s ' . escapeshellarg("$password\n") . " | $env$command 2>&1", $out, $status);
        return [$status, implode("\n", $out)];
    }

    /**
     * @param list<string> $candidates
     * @return list<string> the passwords out of $candidates that config.php in $dir accepts for users
     */
    private function userPasswords(string $dir, array $candidates): array
    {
        $hashes = Config::fromDataDir($dir)->passwords['user'];
        return array_values(array_filter($candidates, static fn(string $p): bool => array_filter($hashes, static fn(string $h): bool => password_verify($p, $h)) !== []));
    }

    public function testTheOldestPasswordsGoBeyondTheNumber(): void
    {
        file_put_contents("$this->dir/config.php", "<?php\nreturn ['access' => 'private', 'server_secret' => '" . str_repeat('s', 40) . "', 'passwords' => ['user' => ['" . password_hash('a', PASSWORD_DEFAULT) . "'], 'admin' => ['" . password_hash('admin', PASSWORD_DEFAULT) . "']]];\n");
        chmod("$this->dir/config.php", 0640);

        [$status, $out] = $this->cycle('b', [$this->dir, '2']);
        self::assertSame(0, $status, $out);
        self::assertSame(['a', 'b'], $this->userPasswords($this->dir, ['a', 'b']));

        [$status, $out] = $this->cycle('c', [$this->dir, '2']);
        self::assertSame(0, $status, $out);
        self::assertSame(['b', 'c'], $this->userPasswords($this->dir, ['a', 'b', 'c']));

        $config = Config::fromDataDir($this->dir);
        self::assertSame('private', $config->access, 'the other settings stay');
        self::assertTrue(password_verify('admin', $config->passwords['admin'][0]), 'admin passwords stay');
        self::assertSame(0640, fileperms("$this->dir/config.php") & 0777);
    }

    public function testATenantByHost(): void
    {
        file_put_contents("$this->dir/config.php", "<?php\nreturn ['multitenant' => true, 'tenants' => ['pad.example.com']];\n");
        mkdir("$this->dir/pad.example.com");
        file_put_contents("$this->dir/pad.example.com/config.php", "<?php\nreturn ['access' => 'private', 'server_secret' => '" . str_repeat('s', 40) . "'];\n");

        [$status, $out] = $this->cycle('a', [$this->dir, '1']);
        self::assertSame(1, $status);
        self::assertStringContainsString('lists the tenants', $out);

        [$status, $out] = $this->cycle('a', ['pad.example.com', '1'], $this->dir);
        self::assertSame(0, $status, $out);
        self::assertSame(['a'], $this->userPasswords("$this->dir/pad.example.com", ['a']));
    }

    public function testRefusesWhatItWouldLose(): void
    {
        file_put_contents("$this->dir/config.php", "<?php\nreturn ['access' => 'public', 'server_secret' => '" . str_repeat('s', 40) . "'];\n");
        [$status] = $this->cycle('a', [$this->dir, '0']);
        self::assertSame(1, $status, 'keeps at least one');
        [$status, $out] = $this->cycle('', [$this->dir, '2']);
        self::assertSame(1, $status);
        self::assertStringContainsString('Empty password', $out);

        file_put_contents("$this->dir/config.php", "<?php\nreturn ['access' => 'public', 'server_secret' => '" . str_repeat('s', 40) . "', 'pad_lsit' => 'everyone'];\n");
        [$status, $out] = $this->cycle('a', [$this->dir, '2']);
        self::assertSame(1, $status);
        self::assertStringContainsString('pad_lsit', $out);
        self::assertSame([], Config::fromDataDir($this->dir)->passwords['user']);
    }
}
