<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     */
    private function config(array $extra = []): Config
    {
        return Config::fromArray($extra + ['access' => 'public', 'server_secret' => str_repeat('x', 32)]);  // $extra wins
    }

    public function testCodeThemeDefaultsToDraculaAndCanBeChanged(): void
    {
        self::assertSame('dracula', $this->config()->codeTheme);
        self::assertSame('nord', $this->config(['code_theme' => 'nord'])->codeTheme);
    }

    public function testPadListDefaultsToAdminsAndIsChecked(): void
    {
        self::assertSame('admins', $this->config()->padList);
        foreach (['admins', 'logged-in', 'everyone'] as $value) {
            self::assertSame($value, $this->config(['pad_list' => $value])->padList);
        }
        foreach (['users', 'all', true, ''] as $bad) {
            try {
                $this->config(['pad_list' => $bad]);
                self::fail('accepted ' . var_export($bad, true));
            } catch (\RuntimeException $e) {
                self::assertSame('config: "pad_list" must be "admins", "logged-in" or "everyone"', $e->getMessage());
            }
        }
    }

    public function testPadSearchDefaultsToAdminsAndIsChecked(): void
    {
        self::assertSame('admins', $this->config()->padSearch);
        foreach (['admins', 'logged-in', 'everyone'] as $value) {
            self::assertSame($value, $this->config(['pad_search' => $value])->padSearch);
        }
        foreach (['users', 'all', true, ''] as $bad) {
            try {
                $this->config(['pad_search' => $bad]);
                self::fail('accepted ' . var_export($bad, true));
            } catch (\RuntimeException $e) {
                self::assertSame('config: "pad_search" must be "admins", "logged-in" or "everyone"', $e->getMessage());
            }
        }
    }

    public function testDeleteEmptyPadsIsOffByDefaultAndAtLeastSevenDays(): void
    {
        self::assertSame(0, $this->config()->deleteEmptyPadsAfterDays);
        foreach ([0, 7, 30] as $value) {
            self::assertSame($value, $this->config(['delete_empty_pads_after_days' => $value])->deleteEmptyPadsAfterDays);
        }
        foreach ([1, 6, -7, '7', 7.0, true] as $bad) {
            try {
                $this->config(['delete_empty_pads_after_days' => $bad]);
                self::fail('accepted ' . var_export($bad, true));
            } catch (\RuntimeException $e) {
                self::assertSame('config: "delete_empty_pads_after_days" must be 0 (off) or a whole number of days from 7', $e->getMessage());
            }
        }
    }

    /**
     * rewrite-config and init-config write template(toArray()): a setting missing from either would be
     * dropped from the file, or written without its explanation.
     */
    public function testEverySettingIsInToArrayAndInTheTemplate(): void
    {
        /** @var array<string, true|list<string>> $known */
        $known = new \ReflectionClassConstant(Config::class, 'KNOWN_KEYS')->getValue();
        unset($known['multitenant']);  // belongs only in the tenant list file
        $values = $this->config()->toArray();
        $template = Config::template($values);
        foreach ($known as $key => $sub) {
            self::assertArrayHasKey($key, $values, "toArray() lacks $key");
            self::assertStringContainsString("'$key' =>", $template, "the template lacks $key");
            foreach (is_array($sub) ? $sub : [] as $subKey) {
                self::assertArrayHasKey($subKey, $values[$key], "toArray() lacks $key.$subKey");
                self::assertMatchesRegularExpression("/'$key' => \[.*'$subKey' =>/s", $template, "the template lacks $key.$subKey");
            }
        }
        self::assertSame([], array_diff(array_keys($values), array_keys($known)), 'toArray() has a setting KNOWN_KEYS does not know');
    }

    public function testTagsDefaultToOffAndAreChecked(): void
    {
        self::assertSame('off', $this->config()->tags);
        foreach (['off', 'admins', 'editors'] as $value) {
            self::assertSame($value, $this->config(['tags' => $value])->tags);
        }
        foreach (['on', 'users', true, ''] as $bad) {
            try {
                $this->config(['tags' => $bad]);
                self::fail('accepted ' . var_export($bad, true));
            } catch (\RuntimeException $e) {
                self::assertSame('config: "tags" must be "off", "admins" or "editors"', $e->getMessage());
            }
        }
    }

    public function testUnknownCodeThemeIsRejected(): void
    {
        $this->expectExceptionMessage('config: "code_theme" must be one of dracula, github');
        $this->config(['code_theme' => 'rainbow']);
    }

    public function testSendDelayDefaultsTo250MsAndIsChecked(): void
    {
        self::assertSame(250, $this->config([])->sendDelayMs);
        self::assertSame(0, $this->config(['send_delay_ms' => 0])->sendDelayMs);
        foreach ([-1, 2001, '250', 2.5] as $bad) {
            try {
                $this->config(['send_delay_ms' => $bad]);
                self::fail('accepted ' . var_export($bad, true));
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('send_delay_ms', $e->getMessage());
            }
        }
    }

    public function testUnknownKeysAreReportedAsWarnings(): void
    {
        $config = $this->config(['rate_limit' => false, 'uploads' => ['mode' => 'on', 'ttl' => 3]]);
        self::assertSame([
            'config: unknown setting "rate_limit" is ignored (typo?)',
            'config: unknown setting "uploads.ttl" is ignored (typo?)',
        ], $config->warnings);
        self::assertTrue($config->rateLimits, 'the misspelled setting has no effect');
        self::assertSame([], $this->config(['rate_limits' => false])->warnings);
    }

    private function dataDir(): string
    {
        $dir = sys_get_temp_dir() . '/phpad-config-' . bin2hex(random_bytes(4));
        mkdir($dir);
        return $dir;
    }

    private function removeDir(string $dir): void
    {
        array_map(unlink(...), glob("$dir/*") ?: []);
        rmdir($dir);
    }

    public function testTemplateIsValidPhpWithEveryOptionAndLoadsToTheSameValues(): void
    {
        $values = $this->config([
            'access' => 'private',
            'passwords' => ['user' => [password_hash('u', PASSWORD_DEFAULT, ['cost' => 4])], 'admin' => []],
            'uploads' => ['mode' => 'expire', 'ttl_days' => 9, 'max_bytes' => 1234],
            'code_theme' => 'nord',
            'send_delay_ms' => 400,
            'rate_limits' => false,
        ])->toArray();
        $dir = $this->dataDir();
        try {
            file_put_contents("$dir/config.php", Config::template($values));
            self::assertSame($values, Config::fromDataDir($dir)->toArray());
            self::assertSame([], Config::fromDataDir($dir)->warnings);

            $text = (string) file_get_contents("$dir/config.php");
            foreach (['access', 'server_secret', 'passwords', 'mode', 'ttl_days', 'max_bytes', 'keep_all_days', 'daily_days', 'weekly_days', 'code_theme', 'send_delay_ms', 'rate_limits'] as $option) {
                self::assertStringContainsString("'$option' =>", $text, "option $option is written out");
            }
            self::assertGreaterThan(20, substr_count($text, '//'), 'and explained');
        } finally {
            $this->removeDir($dir);
        }
    }

    public function testOldJsonStillWorksWithAWarning(): void
    {
        $dir = $this->dataDir();
        try {
            file_put_contents("$dir/config.json", json_encode(['access' => 'public', 'server_secret' => str_repeat('x', 32)]));
            $config = Config::fromDataDir($dir);
            self::assertSame('public', $config->access);
            self::assertStringContainsString('rewrite-config', $config->warnings[0] ?? '');
        } finally {
            $this->removeDir($dir);
        }
    }

    public function testOverridesWinAndPasswordsAreCombined(): void
    {
        $dir = $this->dataDir();
        $fromFile = password_hash('a', PASSWORD_DEFAULT, ['cost' => 4]);
        $fromEnv = password_hash('b', PASSWORD_DEFAULT, ['cost' => 4]);
        try {
            $values = $this->config(['passwords' => ['user' => [], 'admin' => [$fromFile]]])->toArray();
            file_put_contents("$dir/config.php", Config::template($values));
            file_put_contents("$dir/overrides.json", json_encode(['passwords' => ['admin' => [$fromEnv]], 'access' => 'private', 'uploads' => ['mode' => 'on']]));
            $config = Config::fromDataDir($dir);
            self::assertSame([$fromFile, $fromEnv], $config->passwords['admin']);
            self::assertSame('private', $config->access);
            self::assertSame('on', $config->uploadMode);
            self::assertSame(5_000_000, $config->uploadMaxBytes, 'other upload settings stay');
            self::assertSame(["$dir/config.php", "$dir/overrides.json"], Config::files($dir), 'both files are watched');
        } finally {
            $this->removeDir($dir);
        }
    }

    public function testSyntaxErrorsNameTheLine(): void
    {
        $dir = $this->dataDir();
        try {
            file_put_contents("$dir/config.php", "<?php\nreturn [\n    'access' => 'public'\n    'server_secret' => 'x',\n];\n");
            $this->expectExceptionMessageMatches('/^config\.php line 4: /');
            Config::fromDataDir($dir);
        } finally {
            $this->removeDir($dir);
        }
    }

    /**
     * Without "<?php", PHP prints the file instead of running it: the secret must not end up in a response.
     */
    public function testAConfigThatPrintsIsRefusedWithoutShowingWhatItPrinted(): void
    {
        $dir = $this->dataDir();
        $secret = 'secret-' . str_repeat('s', 32);
        try {
            foreach (
                [
                    "return ['access' => 'public', 'server_secret' => '$secret'];\n",  // <?php missing
                    "<?php ?>\nleftover $secret\n<?php return ['access' => 'public', 'server_secret' => '$secret'];\n",
                    "<?php echo '$secret'; return ['access' => 'public', 'server_secret' => '$secret'];\n",
                ] as $text
            ) {
                file_put_contents("$dir/config.php", $text);
                try {
                    Config::fromDataDir($dir);
                    self::fail('accepted ' . $text);
                } catch (\RuntimeException $e) {
                    self::assertStringContainsString('printed text', $e->getMessage());
                    self::assertStringNotContainsString($secret, $e->getMessage());
                }
            }
            // whitespace prints nothing that matters; after the return nothing is printed at all
            file_put_contents("$dir/config.php", "\n <?php return ['access' => 'public', 'server_secret' => '$secret']; ?>\nafter the return\n");
            self::assertSame($secret, Config::fromDataDir($dir)->serverSecret);
        } finally {
            $this->removeDir($dir);
        }
        $this->expectOutputString('');  // nothing reached the output
    }

    public function testAccessGenerationChangesWithAccessDataOnly(): void
    {
        $hashA = password_hash('a', PASSWORD_DEFAULT, ['cost' => 4]);
        $hashB = password_hash('b', PASSWORD_DEFAULT, ['cost' => 4]);
        $base = $this->config(['passwords' => ['user' => [$hashA, $hashB]]]);

        $removed = $this->config(['passwords' => ['user' => [$hashA]]]);
        $private = $this->config(['passwords' => ['user' => [$hashA, $hashB]], 'access' => 'private']);
        $cosmetic = $this->config(['passwords' => ['user' => [$hashA, $hashB]], 'code_theme' => 'nord', 'uploads' => ['mode' => 'on']]);

        self::assertNotSame($base->accessGeneration(), $removed->accessGeneration(), 'a password was removed');
        self::assertNotSame($base->accessGeneration(), $private->accessGeneration(), 'the access level changed');
        self::assertSame($base->accessGeneration(), $cosmetic->accessGeneration(), 'nothing about access changed');
    }
}
