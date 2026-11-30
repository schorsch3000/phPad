<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;
use PHPUnit\Framework\TestCase;

/**
 * app/bin/rewrite-config, run as the admin would after an update.
 */
final class RewriteConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpad-rewrite-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * @return array{int, string} exit status and output
     */
    private function rewrite(): array
    {
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/app/bin/rewrite-config', $this->dir];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $out, $status);
        return [$status, implode("\n", $out)];
    }

    public function testAnOldConfigGetsEverySettingWithItsDefault(): void
    {
        $secret = str_repeat('s', 40);
        $old = "<?php\nreturn ['access' => 'private', 'server_secret' => '$secret', 'uploads' => ['mode' => 'on']];\n";
        file_put_contents("$this->dir/config.php", $old);

        [$status, $out] = $this->rewrite();
        self::assertSame(0, $status, $out);
        self::assertSame($old, file_get_contents("$this->dir/config.php.bak"), 'the previous file is kept');

        $text = (string) file_get_contents("$this->dir/config.php");
        $defaults = Config::fromArray(['access' => 'public', 'server_secret' => $secret])->toArray();
        foreach (array_keys($defaults) as $key) {
            self::assertStringContainsString("'$key' =>", $text, "$key is missing");
        }
        self::assertStringContainsString("'pad_list' => 'admins',", $text);

        // the same values: what was set stays, the rest are the defaults
        $config = Config::fromDataDir($this->dir);
        self::assertSame([], $config->warnings);
        self::assertSame([...$defaults, 'access' => 'private', 'uploads' => ['mode' => 'on'] + $defaults['uploads']], $config->toArray());

        [$status, $out] = $this->rewrite();
        self::assertSame(0, $status);
        self::assertStringContainsString('already up to date', $out, 'a second run changes nothing');
    }

    public function testSettingsItCannotCarryOverAreNamedAndStayInTheBackup(): void
    {
        file_put_contents("$this->dir/config.php", "<?php\nreturn ['access' => 'public', 'server_secret' => '" . str_repeat('s', 40) . "', 'pad_lsit' => 'everyone'];\n");
        [$status, $out] = $this->rewrite();
        self::assertSame(0, $status, $out);
        self::assertStringContainsString('not carried over: config: unknown setting "pad_lsit"', $out);
        self::assertStringNotContainsString('pad_lsit', (string) file_get_contents("$this->dir/config.php"));
        self::assertStringContainsString('pad_lsit', (string) file_get_contents("$this->dir/config.php.bak"));
    }
}
