<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Styles;
use PHPUnit\Framework\TestCase;

/**
 * The site style through HTTP (ServesHttp): admin-only editing, the served stylesheet, the page title and
 * the X-Phpad-Style header that makes open pages switch. A single site, access public-read, passwords
 * "admin" and "admin-user".
 */
final class StyleHttpTest extends TestCase
{
    use ServesHttp;

    private const string SOURCE = "---\ntitle: Team notes\n---\n:root {\n    --accent: #0b7285;\n}\n";

    protected function setUp(): void
    {
        $this->makeDir('style');
        $this->writeSite("$this->dir/data", 'public-read', 'admin');
        $this->startServer();
    }

    protected function tearDown(): void
    {
        $this->stopServer();
    }

    /**
     * @param array<string, string> $admin from login()
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    private function publish(array $admin, string $source, string $base = '', bool $force = false): array
    {
        return $this->request('localhost', 'POST', '/api/style', ['source' => $source, 'base' => $base, 'force' => $force], $admin);
    }

    public function testOnlyAdminsReachTheStyleEditorsApi(): void
    {
        $user = $this->login('localhost', 'admin-user');
        foreach ([[], $user] as $who) {
            self::assertSame(403, $this->request('localhost', 'GET', '/api/style', headers: $who)['status']);
            self::assertSame(403, $this->request('localhost', 'GET', '/api/style/versions', headers: $who)['status']);
            self::assertSame(403, $this->request('localhost', 'GET', '/api/style/versions/1', headers: $who)['status']);
            self::assertSame(403, $this->publish($who, 'body {}')['status']);
        }
        self::assertNull($this->request('localhost', 'GET', '/api/me')['json']['style']['hash'] ?: null, 'nothing was published');

        $admin = $this->login('localhost', 'admin');
        $style = $this->request('localhost', 'GET', '/api/style', headers: $admin)['json'];
        self::assertSame(['source' => Styles::template(), 'hash' => ''], $style, 'the template before the first publish');
    }

    public function testPublishingNeedsTheCsrfToken(): void
    {
        $admin = $this->login('localhost', 'admin');
        self::assertSame(403, $this->publish(['Cookie' => $admin['Cookie']], 'body {}')['status']);
        self::assertSame(403, $this->publish(['Cookie' => $admin['Cookie'], 'X-CSRF-Token' => 'wrong'], 'body {}')['status']);
    }

    public function testPublishingSwitchesTheSite(): void
    {
        $before = $this->request('localhost', 'GET', '/');
        self::assertSame('', $before['headers']['x-phpad-style']);
        self::assertStringContainsString('<title>phPad</title>', $before['body']);
        self::assertStringNotContainsString('/custom/', $before['body']);

        $admin = $this->login('localhost', 'admin');
        $published = $this->publish($admin, self::SOURCE);
        self::assertSame(200, $published['status'], $published['body']);
        $hash = Styles::hash(self::SOURCE);
        self::assertSame(['hash' => $hash, 'title' => 'Team notes'], $published['json']);

        // every response tells open pages, also anonymous ones and those of people typing
        self::assertSame($hash, $this->request('localhost', 'GET', '/api/me')['headers']['x-phpad-style']);
        self::assertSame($hash, $published['headers']['x-phpad-style']);
        self::assertSame(['hash' => $hash, 'title' => 'Team notes'], $this->request('localhost', 'GET', '/api/me')['json']['style']);

        $page = $this->request('localhost', 'GET', '/');
        self::assertStringContainsString('<title>Team notes</title>', $page['body']);
        self::assertStringContainsString("<link rel=\"stylesheet\" id=\"custom-style\" href=\"/custom/$hash.css\">", $page['body']);
        self::assertGreaterThan(strpos($page['body'], '/assets/main.css'), strpos($page['body'], "/custom/$hash.css"), "after phPad's stylesheet, so it wins");

        $css = $this->request('localhost', 'GET', "/custom/$hash.css");
        self::assertSame(200, $css['status']);
        self::assertSame(":root {\n    --accent: #0b7285;\n}\n", $css['body'], 'without the front matter');
        self::assertSame('text/css; charset=utf-8', $css['headers']['content-type']);
        self::assertSame('public, max-age=31536000, immutable', $css['headers']['cache-control']);
        self::assertSame('nosniff', $css['headers']['x-content-type-options']);
    }

    public function testTheWayBackFromABrokenStyle(): void
    {
        $admin = $this->login('localhost', 'admin');
        $this->publish($admin, "---\ntitle: Broken\n---\nbody { display: none; }\n");
        foreach (['/?nocustom', '/p/AAAAAAAAAAAAAAAAAAAAAA?nocustom=1', '/admin/style'] as $path) {
            $page = $this->request('localhost', 'GET', $path);
            self::assertSame(200, $page['status'], $path);
            self::assertStringNotContainsString('/custom/', $page['body'], $path);
            self::assertStringContainsString('<title>Broken</title>', $page['body'], $path);
        }
    }

    public function testTheTitleIsEscaped(): void
    {
        $admin = $this->login('localhost', 'admin');
        self::assertSame(200, $this->publish($admin, "---\ntitle: </title><script>alert(1)</script> & \"x\"\n---\n")['status']);
        $page = $this->request('localhost', 'GET', '/')['body'];
        self::assertStringNotContainsString('<script>alert', $page);
        self::assertStringContainsString('<title>&lt;/title&gt;&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;x&quot;</title>', $page);
    }

    public function testPublishingOverSomeoneElsesStyleNeedsForce(): void
    {
        $admin = $this->login('localhost', 'admin');
        $first = $this->publish($admin, 'a {}')['json']['hash'];
        // a second admin started before that publish, from nothing
        $stale = $this->publish($admin, 'b {}', base: '');
        self::assertSame(409, $stale['status']);
        self::assertSame($first, $this->request('localhost', 'GET', '/api/me')['json']['style']['hash'], 'unchanged');
        self::assertSame(200, $this->publish($admin, 'b {}', base: '', force: true)['status']);
        self::assertSame(200, $this->publish($admin, 'c {}', base: Styles::hash('b {}'))['status'], 'from the current one: fine');
    }

    public function testAnInvalidSourceIsRefusedWithTheReason(): void
    {
        $admin = $this->login('localhost', 'admin');
        $response = $this->publish($admin, "---\nfont: Comic Sans\n---\n");
        self::assertSame(400, $response['status']);
        self::assertStringContainsString('unknown setting \"font\"', $response['body']);
        self::assertSame(400, $this->request('localhost', 'POST', '/api/style', ['base' => ''], $admin)['status'], 'no source');
        self::assertSame('', $this->request('localhost', 'GET', '/api/me')['headers']['x-phpad-style']);
    }

    public function testHistoryOfPublishedVersions(): void
    {
        $admin = $this->login('localhost', 'admin');
        $this->publish($admin, self::SOURCE);
        $this->publish($admin, 'body {}', Styles::hash(self::SOURCE));

        $versions = $this->request('localhost', 'GET', '/api/style/versions', headers: $admin)['json'];
        self::assertSame([Styles::hash('body {}'), Styles::hash(self::SOURCE)], array_column($versions, 'hash'));
        self::assertSame(['', 'Team notes'], array_column($versions, 'title'));
        self::assertSame(['source' => self::SOURCE], $this->request('localhost', 'GET', "/api/style/versions/{$versions[1]['id']}", headers: $admin)['json']);
        self::assertSame(404, $this->request('localhost', 'GET', '/api/style/versions/999', headers: $admin)['status']);
        self::assertSame(['source' => 'body {}', 'hash' => Styles::hash('body {}')], $this->request('localhost', 'GET', '/api/style', headers: $admin)['json']);

        // pages that have not switched yet still get the stylesheet they ask for
        self::assertSame(200, $this->request('localhost', 'GET', '/custom/' . Styles::hash(self::SOURCE) . '.css')['status']);
    }

    public function testUnknownStylesheetsAreNotFound(): void
    {
        foreach (['/custom/0123456789abcdef.css', '/custom/../config.php', '/custom/0123456789ABCDEF.css', '/custom/x.css'] as $path) {
            $response = $this->request('localhost', 'GET', $path);
            self::assertSame(404, $response['status'], $path);
            self::assertStringNotContainsString('immutable', $response['headers']['cache-control'] ?? '', $path);
        }
    }
}
