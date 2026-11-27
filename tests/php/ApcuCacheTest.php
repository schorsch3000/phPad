<?php

declare(strict_types=1);

namespace Phpad\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The APCu caches for the config and the migration check. APCu is off in the CLI by default and
 * apc.enable_cli cannot be set at runtime, so each case runs in its own PHP process with it on.
 */
final class ApcuCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!function_exists('apcu_enabled')) {
            self::markTestSkipped('APCu is not installed');
        }
        $this->dir = sys_get_temp_dir() . '/phpad-apcu-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/data/", 0700, true);
        mkdir("{$this->dir}/web/assets", 0700, true);
        mkdir("{$this->dir}/migrations");
        foreach (glob(__DIR__ . '/../../app/migrations/*.sql') ?: [] as $f) {
            copy($f, "{$this->dir}/migrations/" . basename($f));
        }
        file_put_contents("{$this->dir}/web/assets/manifest.json", '{"build":"1"}');
        $this->writeConfig('public');
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    private function writeConfig(string $access): void
    {
        file_put_contents("{$this->dir}/data/config.php", "<?php return ['access' => '$access', 'server_secret' => '" . str_repeat('x', 32) . "'];\n");
    }

    /**
     * Runs $code with APCu on (one process, so one cache) and returns what it printed.
     */
    private function php(string $code): string
    {
        $bootstrap = var_export(__DIR__ . '/../../app/src/bootstrap.php', true);
        $dir = var_export($this->dir, true);
        exec('php -d apc.enable_cli=1 -r ' . escapeshellarg("require $bootstrap; \$d = $dir; $code") . ' 2>&1', $out, $status);
        self::assertSame(0, $status, implode("\n", $out));
        return implode("\n", $out);
    }

    public function testTheConfigIsCachedForTheTtlAndReadAgainWithoutIt(): void
    {
        $code = <<<'PHP'
            $load = fn(int $ttl) => Phpad\App::configAndVersion("$d/data", "$d/web", $ttl);
            [$config, $version] = $load(15);
            file_put_contents("$d/data/config.php", str_replace("'public'", "'private'", file_get_contents("$d/data/config.php")));
            [$cached, $cachedVersion] = $load(15);
            [$fresh, $freshVersion] = $load(0);
            echo json_encode([$config->access, $cached->access, $cachedVersion === $version, $fresh->access, $freshVersion === $version]);
            PHP;
        self::assertSame('["public","public",true,"private",false]', $this->php($code));
    }

    public function testTheMigrationCheckRunsOncePerMigrationsFolderAndDatabaseFile(): void
    {
        $code = <<<'PHP'
            $open = fn() => Phpad\Db::open("$d/data/phpad.sqlite", "$d/migrations", persistent: false);
            $has = fn(PDO $db, string $table) => (int) $db->query("SELECT count(*) FROM sqlite_master WHERE name = '$table'")->fetchColumn();
            $past = time() - 100;
            touch("$d/migrations", $past);
            $open();                                      // migrated, and remembered
            file_put_contents("$d/migrations/900_extra.sql", 'CREATE TABLE extra (x);');
            touch("$d/migrations", $past);                // pretend the folder did not change
            $skipped = $has($open(), 'extra');
            touch("$d/migrations", time() - 50);          // a deploy changed the folder
            $checked = $has($open(), 'extra');
            $open();                                      // remembered again
            file_put_contents("$d/migrations/950_recent.sql", 'CREATE TABLE recent (x);');  // folder mtime: now
            $recent = $has($open(), 'recent');            // too recent to trust: checked
            echo json_encode([$skipped, $checked, $recent]);
            PHP;
        self::assertSame('[0,1,1]', $this->php($code));
    }
}
