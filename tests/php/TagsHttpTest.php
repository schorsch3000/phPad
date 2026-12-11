<?php

declare(strict_types=1);

namespace Phpad\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Tags through HTTP (ServesHttp). One tenant per setting, each with the passwords "admin" and "admin-user":
 *
 *   editors.test   tags editors, pad_list everyone, access public-read
 *   admins.test    tags admins, pad_list logged-in, access public-read
 *   off.test       tags off, pad_list everyone, access public-read
 */
final class TagsHttpTest extends TestCase
{
    use ServesHttp;

    private const array SITES = [
        'editors.test' => ['editors', 'everyone'],
        'admins.test' => ['admins', 'logged-in'],
        'off.test' => ['off', 'everyone'],
    ];

    protected function setUp(): void
    {
        $this->makeDir('tags');
        file_put_contents("$this->dir/data/config.php", "<?php\nreturn ['multitenant' => true, 'tenants' => " . var_export(array_keys(self::SITES), true) . "];\n");
        foreach (self::SITES as $host => [$tags, $padList]) {
            $this->writeSite("$this->dir/data/$host", 'public-read', 'admin');
            $file = "$this->dir/data/$host/config.php";
            file_put_contents($file, str_replace(["'pad_list' => 'admins'", "'tags' => 'off'"], ["'pad_list' => '$padList'", "'tags' => '$tags'"], (string) file_get_contents($file)));
        }
        $this->startServer();
    }

    protected function tearDown(): void
    {
        $this->stopServer();
    }

    public function testEditorsSetTagsAndFilterByThem(): void
    {
        $host = 'editors.test';
        $user = $this->login($host, 'admin-user');
        $a = $this->request($host, 'POST', '/api/pads', ['tags' => ['Meeting', 'team']], $user);
        self::assertSame(201, $a['status'], $a['body']);
        $a = $a['json']['id'];
        $b = $this->request($host, 'POST', '/api/pads', [], $user)['json']['id'];

        self::assertSame(['meeting', 'team'], $this->request($host, 'GET', "/api/pads/$a/tags", headers: $user)['json']['tags']);
        $set = $this->request($host, 'PUT', "/api/pads/$b/tags", ['tags' => [' MEETING ']], $user);
        self::assertSame(200, $set['status'], $set['body']);
        self::assertSame(['meeting'], $set['json']['tags'], 'normalized');

        self::assertSame([['tag' => 'meeting', 'count' => 2], ['tag' => 'team', 'count' => 1]], $this->request($host, 'GET', '/api/tags', headers: $user)['json']);
        $list = $this->request($host, 'GET', '/api/pads/all?tag=meeting&tag=Team', headers: $user)['json'];
        self::assertSame([$a], array_column($list, 'id'), 'pads with every tag');
        self::assertSame(['meeting', 'team'], $list[0]['tags']);
        self::assertSame(400, $this->request($host, 'PUT', "/api/pads/$b/tags", ['tags' => ['a,b']], $user)['status']);
        self::assertSame(400, $this->request($host, 'PUT', "/api/pads/$b/tags", ['tags' => 'meeting'], $user)['status']);
        self::assertSame(404, $this->request($host, 'PUT', '/api/pads/' . str_repeat('x', 22) . '/tags', ['tags' => []], $user)['status']);

        // readers may list (pad_list everyone), but cannot edit (public-read): no tags for them
        self::assertSame(401, $this->request($host, 'GET', '/api/tags')['status']);
        self::assertSame(401, $this->request($host, 'GET', "/api/pads/$a/tags")['status']);
        self::assertSame(403, $this->request($host, 'GET', '/api/pads/all?tag=meeting')['status']);
        $anonList = $this->request($host, 'GET', '/api/pads/all');
        self::assertSame(200, $anonList['status']);
        self::assertArrayNotHasKey('tags', $anonList['json'][0], 'the list without tags');
        $me = $this->request($host, 'GET', '/api/me')['json'];
        self::assertSame([false, false], [$me['can_see_tags'], $me['can_edit_tags']]);

        // renaming and merging: admins only
        self::assertSame(403, $this->request($host, 'POST', '/api/tags/rename', ['from' => 'team', 'to' => 'meeting'], $user)['status']);
        $admin = $this->login($host, 'admin');
        $rename = $this->request($host, 'POST', '/api/tags/rename', ['from' => 'team', 'to' => 'Meeting'], $admin);
        self::assertSame(['tag' => 'meeting', 'pads' => 1], $rename['json']);
        self::assertSame([['tag' => 'meeting', 'count' => 2]], $this->request($host, 'GET', '/api/tags', headers: $user)['json']);
    }

    public function testWithAdminsOnlyAdminsSetTags(): void
    {
        $host = 'admins.test';
        $user = $this->login($host, 'admin-user');
        $admin = $this->login($host, 'admin');
        $pad = $this->request($host, 'POST', '/api/pads', [], $user)['json']['id'];
        self::assertSame(403, $this->request($host, 'PUT', "/api/pads/$pad/tags", ['tags' => ['x']], $user)['status']);
        self::assertSame(403, $this->request($host, 'POST', '/api/pads', ['tags' => ['x']], $user)['status'], 'nor when creating a pad');
        self::assertSame(200, $this->request($host, 'PUT', "/api/pads/$pad/tags", ['tags' => ['x']], $admin)['status']);
        self::assertSame(['x'], $this->request($host, 'GET', "/api/pads/$pad/tags", headers: $user)['json']['tags'], 'users see them');
        $me = $this->request($host, 'GET', '/api/me', headers: $user)['json'];
        self::assertSame([true, false], [$me['can_see_tags'], $me['can_edit_tags']]);
    }

    public function testOffHidesStoredTags(): void
    {
        $host = 'off.test';
        $admin = $this->login($host, 'admin');
        $pad = $this->request($host, 'POST', '/api/pads', [], $admin)['json']['id'];
        self::assertSame(404, $this->request($host, 'GET', '/api/tags', headers: $admin)['status']);
        self::assertSame(404, $this->request($host, 'PUT', "/api/pads/$pad/tags", ['tags' => ['x']], $admin)['status']);
        self::assertArrayNotHasKey('tags', $this->request($host, 'GET', '/api/pads/all', headers: $admin)['json'][0]);
    }
}
