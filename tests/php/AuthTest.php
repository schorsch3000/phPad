<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Auth;
use Phpad\Config;
use PHPUnit\Framework\TestCase;

final class AuthTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    /**
     * @param list<string> $user
     * @param list<string> $admin
     */
    private function config(array $user, array $admin = [], string $secret = 'secret-secret-secret-secret-secret', string $access = 'public-read'): Config
    {
        return Config::fromArray([
            'access' => $access,
            'server_secret' => $secret,
            'passwords' => ['user' => $user, 'admin' => $admin],
        ]);
    }

    private function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT, ['cost' => 4]);
    }

    public function testValidPasswordGivesCookieWithRole(): void
    {
        $auth = new Auth($this->config([$this->hash('old'), $this->hash('new')], [$this->hash('boss')]));

        self::assertSame(Auth::USER, $auth->role($auth->login('new', self::NOW), self::NOW));
        self::assertSame(Auth::ADMIN, $auth->role($auth->login('boss', self::NOW), self::NOW));
        self::assertNull($auth->login('wrong', self::NOW));
    }

    public function testRemovingThePasswordInvalidatesItsCookies(): void
    {
        $old = $this->hash('old');
        $new = $this->hash('new');
        $cookieOld = new Auth($this->config([$old, $new]))->login('old', self::NOW);
        $cookieNew = new Auth($this->config([$old, $new]))->login('new', self::NOW);

        $rotated = new Auth($this->config([$new]));
        self::assertSame(Auth::ANON, $rotated->role($cookieOld, self::NOW));
        self::assertSame(Auth::USER, $rotated->role($cookieNew, self::NOW));
    }

    public function testChangingTheSecretLogsEveryoneOut(): void
    {
        $hash = $this->hash('pw');
        $cookie = new Auth($this->config([$hash]))->login('pw', self::NOW);

        $auth = new Auth($this->config([$hash], secret: 'another-secret-another-secret-xx'));
        self::assertSame(Auth::ANON, $auth->role($cookie, self::NOW));
    }

    public function testACookieIsValidOnlyForTheTenantThatIssuedIt(): void
    {
        $hash = $this->hash('pw');
        $config = $this->config([$hash]);  // two tenants with the same secret and password: a copied config.php
        $cookie = new Auth($config, 'aaaa1111')->login('pw', self::NOW);
        self::assertSame(Auth::USER, new Auth($config, 'aaaa1111')->role($cookie, self::NOW));
        self::assertSame(Auth::ANON, new Auth($config, 'bbbb2222')->role($cookie, self::NOW));
        self::assertNull(new Auth($config, 'bbbb2222')->csrfToken($cookie, self::NOW));
        self::assertSame(Auth::ANON, new Auth($config)->role($cookie, self::NOW), 'nor for a single installation');
        self::assertSame(Auth::ANON, new Auth($config, 'aaaa1111')->role(new Auth($config)->login('pw', self::NOW), self::NOW));
    }

    public function testTamperedOrExpiredCookiesAreRejected(): void
    {
        $hash = $this->hash('pw');
        $auth = new Auth($this->config([$hash], [$hash]));
        $cookie = (string) $auth->login('pw', self::NOW);
        self::assertStringStartsWith('admin.', $cookie);

        self::assertSame(Auth::ANON, $auth->role('user' . substr($cookie, 5), self::NOW), 'role swapped');
        self::assertSame(Auth::ANON, $auth->role(substr($cookie, 0, -1) . (str_ends_with($cookie, '0') ? '1' : '0'), self::NOW), 'mac changed');
        self::assertSame(Auth::ANON, $auth->role($cookie, self::NOW + Auth::MAX_AGE + 1), 'expired');
        self::assertSame(Auth::ANON, $auth->role('garbage', self::NOW));
        self::assertSame(Auth::ANON, $auth->role(null, self::NOW));
    }

    public function testCsrfTokenOnlyForValidCookies(): void
    {
        $auth = new Auth($this->config([$this->hash('pw')]));
        $cookie = $auth->login('pw', self::NOW);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $auth->csrfToken($cookie, self::NOW));
        self::assertNull($auth->csrfToken(null, self::NOW));
    }

    public function testAccessLevels(): void
    {
        $cases = [
            // access, anon read, anon write, user read, user write
            ['public', true, true, true, true],
            ['public-read', true, false, true, true],
            ['private', false, false, true, true],
        ];
        foreach ($cases as [$access, $anonRead, $anonWrite, $userRead, $userWrite]) {
            $auth = new Auth($this->config([], access: $access));
            self::assertSame($anonRead, $auth->canRead(Auth::ANON), $access);
            self::assertSame($anonWrite, $auth->canWrite(Auth::ANON), $access);
            self::assertSame($userRead, $auth->canRead(Auth::USER), $access);
            self::assertSame($userWrite, $auth->canWrite(Auth::USER), $access);
        }
    }

    public function testWhoSeesTheListOfAllPads(): void
    {
        $cases = [
            // pad_list, access, anon, user, admin
            ['admins', 'public', false, false, true],
            ['logged-in', 'public', false, true, true],
            ['everyone', 'public', true, true, true],
            ['everyone', 'public-read', true, true, true],
            ['everyone', 'private', false, true, true],  // never more than may read
            ['logged-in', 'private', false, true, true],
        ];
        foreach ($cases as [$padList, $access, $anon, $user, $admin]) {
            $case = "$padList / $access";
            $auth = new Auth(Config::fromArray(['access' => $access, 'server_secret' => str_repeat('x', 32), 'pad_list' => $padList]));
            self::assertSame($anon, $auth->canList(Auth::ANON), $case);
            self::assertSame($user, $auth->canList(Auth::USER), $case);
            self::assertSame($admin, $auth->canList(Auth::ADMIN), $case);
        }
        $default = new Auth($this->config([]));
        self::assertSame([false, false, true], [$default->canList(Auth::ANON), $default->canList(Auth::USER), $default->canList(Auth::ADMIN)], 'admins only by default');
    }

    public function testWhoMaySearchAllPads(): void
    {
        $cases = [
            // pad_list, pad_search, access, anon, user, admin
            ['admins', 'admins', 'public', false, false, true],
            ['everyone', 'admins', 'public', false, false, true],
            ['everyone', 'logged-in', 'public', false, true, true],
            ['everyone', 'everyone', 'public', true, true, true],
            ['everyone', 'everyone', 'private', false, true, true],  // never more than may read
            ['logged-in', 'everyone', 'public', false, true, true],  // never more than may list
            ['admins', 'everyone', 'public', false, false, true],
        ];
        foreach ($cases as [$padList, $padSearch, $access, $anon, $user, $admin]) {
            $case = "$padList / $padSearch / $access";
            $auth = new Auth(Config::fromArray(['access' => $access, 'server_secret' => str_repeat('x', 32), 'pad_list' => $padList, 'pad_search' => $padSearch]));
            self::assertSame($anon, $auth->canSearch(Auth::ANON), $case);
            self::assertSame($user, $auth->canSearch(Auth::USER), $case);
            self::assertSame($admin, $auth->canSearch(Auth::ADMIN), $case);
        }
        $default = new Auth(Config::fromArray(['access' => 'public', 'server_secret' => str_repeat('x', 32), 'pad_list' => 'everyone']));
        self::assertSame([false, false, true], [$default->canSearch(Auth::ANON), $default->canSearch(Auth::USER), $default->canSearch(Auth::ADMIN)], 'admins only by default');
    }

    public function testTagsAreForWhoMayListAndEditAndSetAsTheSettingSays(): void
    {
        $cases = [
            // tags, pad_list, access => [see, edit] for anon, user, admin
            ['off', 'everyone', 'public', [[false, false], [false, false], [false, false]]],
            ['editors', 'everyone', 'public', [[true, true], [true, true], [true, true]]],
            ['admins', 'everyone', 'public', [[true, false], [true, false], [true, true]]],
            // readers who cannot edit see no tags, even if they may list
            ['editors', 'everyone', 'public-read', [[false, false], [true, true], [true, true]]],
            // nor those who may edit but not list
            ['editors', 'admins', 'public', [[false, false], [false, false], [true, true]]],
            ['editors', 'logged-in', 'private', [[false, false], [true, true], [true, true]]],
            ['admins', 'logged-in', 'private', [[false, false], [true, false], [true, true]]],
        ];
        foreach ($cases as [$tags, $padList, $access, $expected]) {
            $auth = new Auth(Config::fromArray(['access' => $access, 'server_secret' => str_repeat('x', 32), 'pad_list' => $padList, 'tags' => $tags]));
            foreach ([Auth::ANON, Auth::USER, Auth::ADMIN] as $i => $role) {
                self::assertSame($expected[$i], [$auth->canSeeTags($role), $auth->canEditTags($role)], "$tags / $padList / $access: $role");
            }
        }
    }
}
