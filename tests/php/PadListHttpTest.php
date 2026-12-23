<?php

declare(strict_types=1);

namespace Phpad\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Who gets the list of all pads ('pad_list') and its search ('pad_search'), through HTTP (ServesHttp). One
 * tenant per setting, each with the passwords "admin" and "admin-user":
 *
 *   admins.test     pad_list and pad_search not set (admins), access public-read
 *   logged-in.test  both logged-in, access public-read
 *   everyone.test   both everyone, access public-read
 *   private.test    both everyone, access private: not more than who may read
 *   list-only.test  pad_list everyone, pad_search not set (admins)
 *   search-wide.test  pad_list logged-in, pad_search everyone: not more than who may list
 */
final class PadListHttpTest extends TestCase
{
    use ServesHttp;

    private const array SITES = [
        'admins.test' => [null, null, 'public-read'],
        'logged-in.test' => ['logged-in', 'logged-in', 'public-read'],
        'everyone.test' => ['everyone', 'everyone', 'public-read'],
        'private.test' => ['everyone', 'everyone', 'private'],
        'list-only.test' => ['everyone', null, 'public-read'],
        'search-wide.test' => ['logged-in', 'everyone', 'public-read'],
    ];

    protected function setUp(): void
    {
        $this->makeDir('padlist');
        file_put_contents("$this->dir/data/config.php", "<?php\nreturn ['multitenant' => true, 'tenants' => " . var_export(array_keys(self::SITES), true) . "];\n");
        foreach (self::SITES as $host => [$padList, $padSearch, $access]) {
            $this->writeSite("$this->dir/data/$host", $access, 'admin');
            $file = "$this->dir/data/$host/config.php";
            $config = (string) file_get_contents($file);
            if ($padList !== null) {
                $config = str_replace("'pad_list' => 'admins'", "'pad_list' => '$padList'", $config);
            }
            if ($padSearch !== null) {
                $config = str_replace("'pad_search' => 'admins'", "'pad_search' => '$padSearch'", $config);
            }
            file_put_contents($file, $config);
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
                }
            }
        }
    }

    public function testEachSettingSearchesForWhomItSays(): void
    {
        $expected = [
            // host => status of GET /api/pads/all?q=… for anonymous, user, admin
            'admins.test' => [401, 403, 200],
            'logged-in.test' => [401, 200, 200],
            'everyone.test' => [200, 200, 200],
            'private.test' => [401, 200, 200],
            'list-only.test' => [403, 403, 200],
            'search-wide.test' => [401, 200, 200],
        ];
        foreach ($expected as $host => $statuses) {
            $who = ['anonymous' => [], 'user' => $this->login($host, 'admin-user'), 'admin' => $this->login($host, 'admin')];
            foreach (array_keys($who) as $i => $name) {
                self::assertSame($statuses[$i], $this->request($host, 'GET', '/api/pads/all?q=nothing', headers: $who[$name])['status'], "$host, $name");
                self::assertSame($statuses[$i] === 200, $this->request($host, 'GET', '/api/me', headers: $who[$name])['json']['can_search'], "$host, $name: can_search");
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
