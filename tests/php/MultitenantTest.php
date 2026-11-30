<?php

declare(strict_types=1);

namespace Phpad\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Several sites on one installation, through real HTTP requests (ServesHttp), with a data folder that lists
 * the tenants:
 *
 *   a.test        access public, admin password "a-admin"
 *   www.a.test    symlink to a.test: the same site
 *   b.test        access private, admin password "b-admin"
 *   copy.test     a copy of a.test's config.php: the same secret and password, but a site of its own
 *   gone.test     listed, but without a folder
 */
final class MultitenantTest extends TestCase
{
    use ServesHttp;

    protected function setUp(): void
    {
        $this->makeDir('mt');
        file_put_contents("$this->dir/data/config.php", "<?php\nreturn ['multitenant' => true, 'tenants' => ['a.test', 'www.a.test', 'b.test', 'copy.test', 'gone.test']];\n");
        $this->writeSite("$this->dir/data/a.test", 'public', 'a-admin');
        $this->writeSite("$this->dir/data/b.test", 'private', 'b-admin');
        mkdir("$this->dir/data/copy.test");
        copy("$this->dir/data/a.test/config.php", "$this->dir/data/copy.test/config.php");
        symlink('a.test', "$this->dir/data/www.a.test");
        $this->startServer();
    }

    protected function tearDown(): void
    {
        $this->stopServer();
    }

    /**
     * @param array<string, string> $auth from login()
     */
    private function createPad(string $host, array $auth = []): string
    {
        $response = $this->request($host, 'POST', '/api/pads', [], $auth);
        self::assertSame(201, $response['status'], $response['body']);
        return $response['json']['id'];
    }

    /**
     * Posts one (empty) Yjs update and returns its sequence number.
     *
     * @param array<string, string> $auth from login()
     */
    private function postUpdate(string $host, string $pad, array $auth = []): int
    {
        $response = $this->request($host, 'POST', "/api/pads/$pad/updates", ['steps' => [['t' => 0, 'u' => base64_encode("\0\0")]]], $auth);
        self::assertSame(200, $response['status'], $response['body']);
        return $response['json']['seq'];
    }

    public function testEachHostGetsTheConfigOfItsOwnFolder(): void
    {
        self::assertSame('public', $this->request('a.test', 'GET', '/api/me')['json']['access']);
        self::assertSame('private', $this->request('b.test', 'GET', '/api/me')['json']['access']);

        // config cache (APCu) on: a change in one tenant must not leak into another one either
        file_put_contents("$this->dir/data/b.test/config.php", str_replace("'code_theme' => 'dracula'", "'code_theme' => 'nord'", (string) file_get_contents("$this->dir/data/b.test/config.php")));
        self::assertSame('dracula', $this->request('a.test', 'GET', '/api/me')['json']['code_theme']);
        self::assertSame('dracula', $this->request('www.a.test', 'GET', '/api/me')['json']['code_theme']);
    }

    public function testTheHostHeaderIsMatchedWithoutCaseAndPort(): void
    {
        foreach (['A.TEST', "a.test:$this->port", 'a.test.', 'WWW.a.test:80'] as $host) {
            self::assertSame('public', $this->request($host, 'GET', '/api/me')['json']['access'] ?? null, $host);
        }
    }

    public function testUnlistedHostsGetNothing(): void
    {
        foreach ([null, '', 'evil.test', 'test', '127.0.0.1', '../a.test', 'a.test/../b.test', 'x.a.test', 'data', '..', '[::1]'] as $host) {
            $response = $this->request($host, 'GET', '/api/me');
            self::assertSame(404, $response['status'], var_export($host, true));
            self::assertSame("Unknown host.\n", $response['body'], var_export($host, true));
        }
    }

    public function testAListedHostWithoutFolderIsAnErrorNotAnotherSite(): void
    {
        $response = $this->request('gone.test', 'GET', '/api/me');
        self::assertSame(500, $response['status']);
        self::assertStringNotContainsString('access', $response['body']);
        self::assertStringContainsString('tenant gone.test', (string) file_get_contents("$this->dir/server.log"));
    }

    public function testPadIdsAreSeparatePerSite(): void
    {
        $a = $this->createPad('a.test');
        $b = $this->createPad('b.test', $bAuth = $this->login('b.test', 'b-admin'));
        $copy = $this->createPad('copy.test');

        self::assertSame(200, $this->request('a.test', 'GET', "/api/pads/$a")['status']);
        self::assertSame(200, $this->request('www.a.test', 'GET', "/api/pads/$a")['status'], 'an alias is the same site');
        self::assertSame(404, $this->request('b.test', 'GET', "/api/pads/$a", headers: $bAuth)['status']);
        self::assertSame(404, $this->request('copy.test', 'GET', "/api/pads/$a")['status']);
        self::assertSame(404, $this->request('a.test', 'GET', "/api/pads/$b")['status']);
        self::assertSame(404, $this->request('a.test', 'GET', "/api/pads/$copy")['status']);

        self::assertSame([$a], $this->request('a.test', 'GET', "/api/pads?ids=$a,$b,$copy")['json']['ids']);
        self::assertSame([$b], $this->request('b.test', 'GET', "/api/pads?ids=$a,$b,$copy", headers: $bAuth)['json']['ids']);
        self::assertSame([$copy], $this->request('copy.test', 'GET', "/api/pads?ids=$a,$b,$copy")['json']['ids']);

        $admin = $this->request('b.test', 'GET', '/api/admin/pads', headers: $bAuth);
        self::assertSame(200, $admin['status'], $admin['body']);
        self::assertStringNotContainsString($a, $admin['body']);
        self::assertStringNotContainsString($copy, $admin['body']);
    }

    public function testAnAliasSharesOneSequenceOfUpdates(): void
    {
        $pad = $this->createPad('a.test');
        $other = $this->createPad('copy.test');
        $seqs = [];
        foreach (['a.test', 'www.a.test', 'a.test', 'www.a.test'] as $host) {
            $seqs[] = $this->postUpdate($host, $pad);
            $this->postUpdate('copy.test', $other);
        }
        $sorted = $seqs;
        sort($sorted);
        self::assertSame($sorted, $seqs, 'ascending across both names');
        self::assertSame($seqs, array_values(array_unique($seqs)), 'never the same number twice');

        usleep(200_000);  // past the write buffer
        foreach (['a.test', 'www.a.test'] as $host) {
            self::assertSame($seqs, array_column($this->request($host, 'GET', "/api/pads/$pad")['json']['updates'], 'seq'), $host);
        }
        self::assertCount(4, $this->request('copy.test', 'GET', "/api/pads/$other")['json']['updates']);
    }

    public function testALoginIsValidOnlyForItsOwnSite(): void
    {
        $auth = $this->login('a.test', 'a-admin');
        self::assertSame('admin', $this->request('a.test', 'GET', '/api/me', headers: $auth)['json']['role']);
        self::assertSame('admin', $this->request('www.a.test', 'GET', '/api/me', headers: $auth)['json']['role'], 'an alias is the same site');

        // copy.test has the same secret and password hash, b.test others: the cookie counts on neither
        foreach (['copy.test', 'b.test'] as $host) {
            $me = $this->request($host, 'GET', '/api/me', headers: $auth)['json'];
            self::assertSame('anon', $me['role'], $host);
            self::assertNull($me['csrf'], $host);
        }
        self::assertSame(401, $this->request('b.test', 'GET', '/api/pads?ids=', headers: $auth)['status']);
        self::assertSame(403, $this->request('copy.test', 'GET', '/api/admin/pads', headers: $auth)['status']);

        // the same password logs in on copy.test, with a cookie of its own
        $copyAuth = $this->login('copy.test', 'a-admin');
        self::assertNotSame($auth['Cookie'], $copyAuth['Cookie']);
        self::assertSame('anon', $this->request('a.test', 'GET', '/api/me', headers: $copyAuth)['json']['role']);
        self::assertSame(403, $this->request('b.test', 'POST', '/api/login', ['password' => 'a-admin'])['status'], "another site's password");
    }

    public function testLiveChannelsArePerSite(): void
    {
        $channel = function (string $host, string $pad): string {
            $response = $this->request($host, 'GET', "/events/pad/$pad");
            self::assertSame(200, $response['status'], $response['body']);
            return $response['headers']['x-accel-redirect'] ?? '';
        };
        $pad = $this->createPad('a.test');
        $viaA = $channel('a.test', $pad);
        self::assertStringContainsString("_pad_{$pad}_", $viaA);
        self::assertSame($viaA, $channel('www.a.test', $pad), 'an alias is the same site');

        // copy.test: the same config, so the same access generation; only the tenant tag keeps them apart
        $other = $this->createPad('copy.test');
        $viaCopy = $channel('copy.test', $other);
        [$tagA] = explode('_', basename($viaA));
        [$tagCopy] = explode('_', basename($viaCopy));
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $tagA);
        self::assertNotSame($tagA, $tagCopy);
        $generation = static fn(string $channel): string => (string) preg_replace('/^.*_/', '', $channel);
        self::assertSame($generation($viaA), $generation($viaCopy));
    }

    public function testRateLimitsArePerSite(): void
    {
        // new pads: 60 per hour and address (logins have the same limit, but each wrong one waits 0.2 to 0.4 s)
        for ($i = 0; $i < 60; $i++) {
            $this->createPad($i % 2 === 0 ? 'a.test' : 'www.a.test');
        }
        self::assertSame(429, $this->request('a.test', 'POST', '/api/pads', [])['status']);
        self::assertSame(429, $this->request('www.a.test', 'POST', '/api/pads', [])['status'], 'an alias is the same site');
        self::assertSame(201, $this->request('copy.test', 'POST', '/api/pads', [])['status']);
    }

    public function testEachSiteHasItsOwnStyle(): void
    {
        $auth = $this->login('a.test', 'a-admin');
        $published = $this->request('a.test', 'POST', '/api/style', ['source' => "---\ntitle: A\n---\nbody {}", 'base' => ''], $auth);
        self::assertSame(200, $published['status'], $published['body']);
        $hash = $published['json']['hash'];

        self::assertSame($hash, $this->request('www.a.test', 'GET', '/api/me')['headers']['x-phpad-style'], 'an alias is the same site');
        self::assertSame(200, $this->request('www.a.test', 'GET', "/custom/$hash.css")['status']);
        foreach (['copy.test', 'b.test'] as $host) {
            self::assertSame('', $this->request($host, 'GET', '/api/me')['headers']['x-phpad-style'], $host);
            self::assertSame(404, $this->request($host, 'GET', "/custom/$hash.css")['status'], $host);
            self::assertStringContainsString('<title>phPad</title>', $this->request($host, 'GET', '/')['body'], $host);
        }
        self::assertStringContainsString('<title>A</title>', $this->request('a.test', 'GET', '/')['body']);
        self::assertSame(403, $this->request('copy.test', 'GET', '/api/style', headers: $auth)['status'], "another site's admin");
    }

    public function testToolsHandleEveryTenantOnce(): void
    {
        $bin = dirname(__DIR__, 2) . '/app/bin';
        $run = function (string $tool, string ...$args) use ($bin): array {
            exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, "$bin/$tool", ...$args])) . ' 2>&1', $out, $status);
            return [$status, implode("\n", $out)];
        };
        [$status, $out] = $run('check-config', "$this->dir/data");
        self::assertSame(1, $status, 'gone.test has no folder');
        self::assertStringContainsString("www.a.test\n  same site as a.test", $out);
        self::assertStringContainsString('ERROR: tenant gone.test', $out);
        self::assertSame(2, substr_count($out, 'access:       public'), 'a.test and copy.test');
        self::assertSame(1, substr_count($out, 'access:       private'));

        unlink("$this->dir/data/config.php");
        file_put_contents("$this->dir/data/config.php", "<?php\nreturn ['multitenant' => true, 'tenants' => ['a.test', 'www.a.test', 'b.test']];\n");
        self::assertSame([0, 'Database is up to date.'], $run('migrate', "$this->dir/data"));
        self::assertFileExists("$this->dir/data/a.test/phpad.sqlite");
        self::assertFileExists("$this->dir/data/b.test/phpad.sqlite");
        self::assertFileDoesNotExist("$this->dir/data/phpad.sqlite", 'nothing in the list folder itself');
        self::assertSame([0, ''], $run('cleanup', "$this->dir/data"));
        self::assertSame(0, $run('check-config', "$this->dir/data/b.test")[0], 'a single tenant');
        self::assertSame(1, $run('rewrite-config', "$this->dir/data")[0], 'the list is not a site config');
    }
}
