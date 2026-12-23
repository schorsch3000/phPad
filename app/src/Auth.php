<?php

declare(strict_types=1);

namespace Phpad;

/**
 * Login cookies bound to a password hash.
 *
 * Cookie value: "<role>.<key_id>.<issued_at>.<mac>"
 *   key_id = short fingerprint of the password hash used to log in
 *   mac    = HMAC(server_secret, [tenant |] role.key_id.issued_at | password_hash)
 *
 * Removing a password from the config makes its hash unfindable, so every cookie
 * issued with it stops verifying. Changing server_secret logs out everyone. With several tenants the
 * tenant's tag is part of the mac, so a cookie is valid only for the site it was issued by, even when
 * two tenants share the secret and a password (a tenant made by copying another one's config.php).
 */
final readonly class Auth
{
    public const string COOKIE = 'phpad_auth';
    public const MAX_AGE = 400 * 86400;  // browsers cap cookie lifetime at 400 days
    public const string ANON = 'anon';
    public const string USER = 'user';
    public const string ADMIN = 'admin';

    /**
     * @param string $tenant Tenants::tag() of the site, '' for a single installation
     */
    public function __construct(
        private Config $config,
        private string $tenant = '',
    ) {}

    /**
     * Returns the cookie value for a valid password, or null. Admin passwords win over user passwords.
     */
    public function login(string $password, int $now): ?string
    {
        foreach ([self::ADMIN, self::USER] as $role) {
            foreach ($this->config->passwords[$role] as $hash) {
                if (password_verify($password, $hash)) {
                    $payload = $role . '.' . self::keyId($hash) . '.' . $now;
                    return $payload . '.' . $this->mac($payload, $hash);
                }
            }
        }
        return null;
    }

    /**
     * Role of a cookie value: ADMIN, USER, or ANON if missing, expired or no longer valid.
     */
    public function role(?string $cookie, int $now): string
    {
        $parts = $this->verify($cookie, $now);
        return $parts === null ? self::ANON : $parts['role'];
    }

    /**
     * CSRF token for a valid cookie, null otherwise. Anonymous requests have nothing to forge.
     */
    public function csrfToken(?string $cookie, int $now): ?string
    {
        $parts = $this->verify($cookie, $now);
        return $parts === null ? null : hash_hmac('sha256', 'csrf|' . $parts['mac'], $this->config->serverSecret);
    }

    public static function keyId(string $hash): string
    {
        return substr(hash('sha256', $hash), 0, 16);
    }

    /**
     * @return array{role: string, mac: string}|null
     */
    private function verify(?string $cookie, int $now): ?array
    {
        if ($cookie === null || !preg_match('/^(user|admin)\.([0-9a-f]{16})\.(\d{1,12})\.([0-9a-f]{64})$/', $cookie, $m)) {
            return null;
        }
        [, $role, $keyId, $issuedAt, $mac] = $m;
        if ((int) $issuedAt > $now + 60 || (int) $issuedAt < $now - self::MAX_AGE) {
            return null;
        }
        foreach ($this->config->passwords[$role] as $hash) {
            if (hash_equals(self::keyId($hash), $keyId)) {
                $payload = "$role.$keyId.$issuedAt";
                if (hash_equals($this->mac($payload, $hash), $mac)) {
                    return ['role' => $role, 'mac' => $mac];
                }
            }
        }
        return null;
    }

    private function mac(string $payload, string $hash): string
    {
        return hash_hmac('sha256', ($this->tenant === '' ? '' : "{$this->tenant}|") . $payload . '|' . $hash, $this->config->serverSecret);
    }

    public function canRead(string $role): bool
    {
        return $this->config->access !== Config::ACCESS_PRIVATE || $role !== self::ANON;
    }

    /**
     * May see the list of all pads ('pad_list' in the config). Never more than may read.
     */
    public function canList(string $role): bool
    {
        return match ($this->config->padList) {
            Config::PAD_LIST_EVERYONE => $this->canRead($role),
            Config::PAD_LIST_LOGGED_IN => $role !== self::ANON,
            default => $role === self::ADMIN,
        };
    }

    /**
     * May search the titles and text of all pads ('pad_search' in the config). Never more than may list.
     */
    public function canSearch(string $role): bool
    {
        return $this->canList($role) && match ($this->config->padSearch) {
            Config::PAD_LIST_EVERYONE => true,
            Config::PAD_LIST_LOGGED_IN => $role !== self::ANON,
            default => $role === self::ADMIN,
        };
    }

    public function canWrite(string $role): bool
    {
        return $this->config->access === Config::ACCESS_PUBLIC || $role !== self::ANON;
    }

    /**
     * May see tags: they are on ('tags' in the config), and the role may both list and edit pads.
     */
    public function canSeeTags(string $role): bool
    {
        return $this->config->tags !== Config::TAGS_OFF && $this->canList($role) && $this->canWrite($role);
    }

    /**
     * May set a pad's tags (and create new ones): everyone who sees them with 'editors', else admins.
     */
    public function canEditTags(string $role): bool
    {
        return $this->canSeeTags($role) && ($this->config->tags === Config::TAGS_EDITORS || $role === self::ADMIN);
    }
}
