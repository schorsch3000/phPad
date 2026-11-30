<?php

declare(strict_types=1);

namespace Phpad\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Who gets the list of all pads ('pad_list'), through HTTP (ServesHttp). One tenant per setting, each
 * with the passwords "admin" and "admin-user":
 *
 *   admins.test     pad_list not set (admins), access public-read
 *   logged-in.test  pad_list logged-in, access public-read
 *   everyone.test   pad_list everyone, access public-read
 *   private.test    pad_list everyone, access private: not more than who may read
 */
final class PadListHttpTest extends TestCase
{
    use ServesHttp;

    private const array SITES = [
        'admins.test' => [null, 'public-read'],
        'logged-in.test' => ['logged-in', 'public-read'],
        'everyone.test' => ['everyone', 'public-read'],
        'private.test' => ['everyone', 'private'],
    ];

    protected function setUp(): void
    {
        $this->makeDir('padlist');
        file_put_contents("$this->dir/data/config.php", "<?php\nreturn ['multitenant' => true, 'tenants' => " . var_export(array_keys(self::SITES), true) . "];\n");
        foreach (self::SITES as $host => [$padList, $access]) {
            $this->writeSite("$this->dir/data/$host", $access, 'admin');
            if ($padList !== null) {
                $file = "$this->dir/data/$host/config.php";
                file_put_contents($file, str_replace("'pad_list' => 'admins'", "'pad_list' => '$padList'", (string) file_get_contents($file)));
            }
        }
        $this->startServer();
    }

    protected function tearDown(): void
    {
        $this->stopServer();
    }

    public function testEachSettingListsForWhomItSays(): void
    {
        $expected = [
            // host => status of GET /api/pads/all for anonymous, user, admin
            'admins.test' => [401, 403, 200],
            'logged-in.test' => [401, 200, 200],
            'everyone.test' => [200, 200, 200],
            'private.test' => [401, 200, 200],
        ];
        foreach ($expected as $host => $statuses) {
            $admin = $this->login($host, 'admin');
            $pad = $this->request($host, 'POST', '/api/pads', [], $admin)['json']['id'];
            $who = ['anonymous' => [], 'user' => $this->login($host, 'admin-user'), 'admin' => $admin];
            foreach (array_keys($who) as $i => $name) {
                $list = $this->request($host, 'GET', '/api/pads/all', headers: $who[$name]);
                self::assertSame($statuses[$i], $list['status'], "$host, $name");
                self::assertSame($statuses[$i] === 200, $this->request($host, 'GET', '/api/me', headers: $who[$name])['json']['can_list'], "$host, $name: can_list");
                if ($statuses[$i] === 200) {
                    self::assertContains($pad, array_column($list['json'], 'id'), "$host, $name");
                    self::assertSame(200, $this->request($host, 'GET', '/api/pads/all?q=nothing', headers: $who[$name])['status'], "$host, $name: search");
                }
            }
        }
    }

    public function testDeletingStaysWithAdmins(): void
    {
        $admin = $this->login('everyone.test', 'admin');
        $pad = $this->request('everyone.test', 'POST', '/api/pads', [], $admin)['json']['id'];
        $user = $this->login('everyone.test', 'admin-user');
        self::assertSame(403, $this->request('everyone.test', 'DELETE', "/api/pads/$pad", headers: $user)['status']);
        self::assertSame(200, $this->request('everyone.test', 'GET', "/api/pads/$pad")['status'], 'still there');
    }
}
