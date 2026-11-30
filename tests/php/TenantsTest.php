<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;
use Phpad\Tenants;
use PHPUnit\Framework\TestCase;

final class TenantsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/phpad-tenants-' . bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function writeRoot(string $php): void
    {
        file_put_contents("$this->root/config.php", "<?php\nreturn $php;\n");
    }

    private function addTenant(string $host): void
    {
        mkdir("$this->root/$host");
        file_put_contents("$this->root/$host/config.php", Config::template(Config::fromArray(['access' => 'public', 'server_secret' => str_repeat('x', 32)])->toArray()));
    }

    public function testSingleInstallationHasNoTenants(): void
    {
        $this->writeRoot("['access' => 'public', 'server_secret' => '" . str_repeat('x', 32) . "']");
        self::assertNull(Tenants::hosts($this->root));
        $this->writeRoot("['multitenant' => false, 'access' => 'public', 'server_secret' => '" . str_repeat('x', 32) . "']");
        self::assertNull(Tenants::hosts($this->root));
        self::assertSame([], Config::fromDataDir($this->root)->warnings, 'multitenant => false is a known setting');
        self::assertSame([$this->root => $this->root], Tenants::dataDirs($this->root, static fn(): null => null));
    }

    public function testNoConfigIsLeftToConfig(): void
    {
        self::assertNull(Tenants::hosts($this->root));
    }

    public function testListsTheTenants(): void
    {
        $this->writeRoot("['multitenant' => true, 'tenants' => ['pad.example.com', 'other.example.org', 'pad.example.com']]");
        self::assertSame(['pad.example.com', 'other.example.org'], Tenants::hosts($this->root));
    }

    public function testRootConfigHoldsOnlyTheList(): void
    {
        $this->writeRoot("['multitenant' => true, 'tenants' => ['pad.example.com'], 'access' => 'public']");
        $this->expectExceptionMessage('found: access');
        Tenants::hosts($this->root);
    }

    public function testListedNamesMustBeHostNames(): void
    {
        foreach (["'Pad.example.com'", "'pad.example.com:8080'", "'../etc'", "'a/b'", "''", "'pad.example.com.'", '42'] as $bad) {
            $this->writeRoot("['multitenant' => true, 'tenants' => [$bad]]");
            try {
                Tenants::hosts($this->root);
                self::fail("accepted $bad");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('not a host name', $e->getMessage());
            }
        }
        foreach (['[]', "'pad.example.com'", "['a' => 'pad.example.com']"] as $bad) {
            $this->writeRoot("['multitenant' => true, 'tenants' => $bad]");
            try {
                Tenants::hosts($this->root);
                self::fail("accepted $bad");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('must be a list of host names', $e->getMessage());
            }
        }
    }

    public function testNormalizesTheHostHeader(): void
    {
        self::assertSame('pad.example.com', Tenants::normalizeHost('Pad.Example.COM'));
        self::assertSame('pad.example.com', Tenants::normalizeHost('pad.example.com:8443'));
        self::assertSame('pad.example.com', Tenants::normalizeHost('pad.example.com.'));
        self::assertSame('localhost', Tenants::normalizeHost('localhost'));
        foreach (['', '..', '../x', 'a/b', '[::1]:80', 'pad.example.com:abc', "pad\0.com", 'pad example.com', str_repeat('a', 64) . '.com'] as $bad) {
            self::assertNull(Tenants::normalizeHost($bad), var_export($bad, true));
        }
    }

    public function testDataDirFollowsSymlinks(): void
    {
        $this->addTenant('example.com');
        symlink('example.com', "$this->root/www.example.com");
        mkdir("$this->root/alias.example.com");
        symlink('../example.com/config.php', "$this->root/alias.example.com/config.php");
        $real = (string) realpath("$this->root/example.com");
        self::assertSame($real, Tenants::dataDir($this->root, 'example.com'));
        self::assertSame($real, Tenants::dataDir($this->root, 'www.example.com'));
        self::assertSame($real, Tenants::dataDir($this->root, 'alias.example.com'), 'a symlinked config.php leads to its folder');
        self::assertSame(Tenants::tag($real), Tenants::tag(Tenants::dataDir($this->root, 'www.example.com')));
    }

    public function testDataDirsListsEachFolderOnceAndReportsMissingOnes(): void
    {
        $this->addTenant('example.com');
        $this->addTenant('other.org');
        symlink('example.com', "$this->root/www.example.com");
        $this->writeRoot("['multitenant' => true, 'tenants' => ['www.example.com', 'missing.net', 'example.com', 'other.org']]");
        $errors = [];
        $dirs = Tenants::dataDirs($this->root, static function (string $host, \RuntimeException $e) use (&$errors): void {
            $errors[] = $host;
        });
        self::assertSame(['www.example.com' => realpath("$this->root/example.com"), 'other.org' => realpath("$this->root/other.org")], $dirs);
        self::assertSame(['missing.net'], $errors);
    }

    public function testMissingTenantFolderNamesTheFix(): void
    {
        $this->expectExceptionMessage('app/bin/init-config');
        Tenants::dataDir($this->root, 'example.com');
    }

    public function testTenantConfigMustNotBeMultitenant(): void
    {
        $this->expectExceptionMessage('multi-tenant');
        Config::fromArray(['multitenant' => true, 'access' => 'public', 'server_secret' => str_repeat('x', 32)]);
    }
}
