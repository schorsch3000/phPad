<?php

declare(strict_types=1);

namespace Phpad\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A broken config through HTTP (ServesHttp): an error page, never the config's content.
 */
final class ConfigHttpTest extends TestCase
{
    use ServesHttp;

    protected function setUp(): void
    {
        $this->makeDir('confighttp');
    }

    protected function tearDown(): void
    {
        $this->stopServer();
    }

    private function secretOf(string $config): string
    {
        if (!preg_match("/'server_secret' => '([0-9a-f]+)'/", $config, $m)) {
            self::fail('no secret in the config');
        }
        return $m[1];
    }

    /**
     * Without "<?php", PHP would print the file: the secret and the password hashes.
     */
    private function assertNotPublished(string $host, string $secret): void
    {
        foreach (['/', '/api/me', '/p/AAAAAAAAAAAAAAAAAAAAAA'] as $path) {
            $response = $this->request($host, 'GET', $path);
            self::assertSame(500, $response['status'], $path);
            self::assertSame("phPad is not configured correctly. See the server error log.\n", $response['body'], $path);
            // PHP's built-in server echoes the Host header; nginx does not
            self::assertStringNotContainsString($secret, implode("\n", array_diff_key($response['headers'], ['host' => 1])), $path);
        }
        $log = (string) file_get_contents("$this->dir/server.log");
        self::assertStringContainsString('config.php printed text', $log);
        self::assertStringNotContainsString($secret, $log, 'nor in the log');
    }

    public function testASingleSitesConfigWithoutPhpTagIsNotPublished(): void
    {
        $this->writeSite("$this->dir/data", 'public', 'admin');
        $config = (string) file_get_contents("$this->dir/data/config.php");
        file_put_contents("$this->dir/data/config.php", substr($config, strlen("<?php\n")));
        $this->startServer();
        $this->assertNotPublished('localhost', $this->secretOf($config));
    }

    public function testATenantsConfigWithoutPhpTagIsNotPublished(): void
    {
        file_put_contents("$this->dir/data/config.php", "<?php\nreturn ['multitenant' => true, 'tenants' => ['a.test']];\n");
        $this->writeSite("$this->dir/data/a.test", 'public', 'admin');
        $config = (string) file_get_contents("$this->dir/data/a.test/config.php");
        file_put_contents("$this->dir/data/a.test/config.php", substr($config, strlen("<?php\n")));
        $this->startServer();
        $this->assertNotPublished('a.test', $this->secretOf($config));
    }

    public function testTheTenantListWithoutPhpTagIsNotPublished(): void
    {
        $secretHost = 'secret-tenant-' . bin2hex(random_bytes(4)) . '.test';
        file_put_contents("$this->dir/data/config.php", "return ['multitenant' => true, 'tenants' => ['$secretHost']];\n");
        $this->startServer();
        $this->assertNotPublished($secretHost, $secretHost);
    }
}
