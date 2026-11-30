<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;
use PHPUnit\Framework\TestCase;

/**
 * app/bin/init-config, run as the admin (or the Docker entrypoint) would.
 */
final class InitConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpad-init-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * @return array{int, string} exit status and output
     */
    private function initConfig(string ...$args): array
    {
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/app/bin/init-config', ...$args];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $out, $status);
        return [$status, implode("\n", $out)];
    }

    public function testOptionsMayComeBeforeOrAfterTheFolder(): void
    {
        foreach (
            [
                'after' => ['{dir}', '--access=private', '--uploads=on'],
                'before' => ['--access=private', '--uploads=on', '{dir}'],
                'spaced' => ['--access', 'private', '{dir}', '--uploads', 'on'],
            ] as $name => $args
        ) {
            $dir = "$this->dir/$name";
            [$status, $out] = $this->initConfig(...str_replace('{dir}', $dir, $args));
            self::assertSame(0, $status, $out);
            $config = Config::fromDataDir($dir);
            self::assertSame('private', $config->access, $name);
            self::assertSame('on', $config->uploadMode, $name);
            self::assertSame(0600, fileperms("$dir/config.php") & 0777);
        }
    }

    public function testPasswordsAreStoredAsHashes(): void
    {
        self::assertSame(0, $this->initConfig($this->dir, '--admin-password=secret one', '--user-password', 'two')[0]);
        $text = (string) file_get_contents("$this->dir/config.php");
        self::assertStringNotContainsString('secret one', $text);
        $config = Config::fromDataDir($this->dir);
        self::assertTrue(password_verify('secret one', $config->passwords['admin'][0]));
        self::assertTrue(password_verify('two', $config->passwords['user'][0]));
    }

    public function testEachConfigGetsItsOwnSecret(): void
    {
        $this->initConfig("$this->dir/a");
        $this->initConfig("$this->dir/b");
        self::assertNotSame(Config::fromDataDir("$this->dir/a")->serverSecret, Config::fromDataDir("$this->dir/b")->serverSecret);
    }

    public function testMistakesCreateNothing(): void
    {
        foreach (
            [
                [['--access=everyone'], 'ERROR: config: "access" must be'],
                [['--uploads=sometimes'], 'ERROR: config: "uploads.mode" must be'],
                [['--bogus'], 'Unknown option --bogus'],
                [['--access'], '--access needs a value'],
                [["$this->dir-other"], 'Only one data dir'],
            ] as [$args, $message]
        ) {
            [$status, $out] = $this->initConfig($this->dir, ...$args);
            self::assertSame(1, $status, $out);
            self::assertStringContainsString($message, $out);
            self::assertDirectoryDoesNotExist($this->dir, implode(' ', $args));
        }
    }

    public function testAnExistingConfigIsLeftAlone(): void
    {
        mkdir($this->dir);
        file_put_contents("$this->dir/config.php", '<?php return [];');
        [$status, $out] = $this->initConfig($this->dir, '--access=private');
        self::assertSame(0, $status);
        self::assertStringContainsString('exists, leaving it alone', $out);
        self::assertSame('<?php return [];', file_get_contents("$this->dir/config.php"));
    }
}
