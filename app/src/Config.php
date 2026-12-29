<?php

declare(strict_types=1);

namespace Phpad;

/**
 * config.php in the data folder (an array with comments, see template()), plus overrides.json that the
 * Docker image writes from its environment. Read on every request, so edits take effect immediately.
 */
final readonly class Config
{
    public const string ACCESS_PUBLIC = 'public';
    public const string ACCESS_PUBLIC_READ = 'public-read';
    public const string ACCESS_PRIVATE = 'private';
    public const string UPLOADS_OFF = 'off';
    public const string UPLOADS_ON = 'on';
    public const string UPLOADS_EXPIRE = 'expire';
    public const string PAD_LIST_ADMINS = 'admins';
    public const string PAD_LIST_LOGGED_IN = 'logged-in';
    public const string PAD_LIST_EVERYONE = 'everyone';
    public const string TAGS_OFF = 'off';
    public const string TAGS_ADMINS = 'admins';
    public const string TAGS_EDITORS = 'editors';

    /**
     * Color schemes for code highlighting (defined in frontend/src/style.css). Users can override the default.
     */
    public const array CODE_THEMES = ['dracula', 'github', 'one', 'solarized', 'nord', 'monokai', 'gruvbox'];

    /**
     * Every key the config may contain; anything else is most likely a typo and produces a warning.
     */
    private const array KNOWN_KEYS = [
        'access' => true,
        'server_secret' => true,
        'passwords' => ['user', 'admin'],
        'uploads' => ['mode', 'ttl_days', 'max_bytes'],
        'history' => ['keep_all_days', 'daily_days', 'weekly_days'],
        'rate_limits' => true,
        'code_theme' => true,
        'send_delay_ms' => true,
        'delete_empty_pads_after_days' => true,
        'pad_list' => true,
        'pad_search' => true,
        'tags' => true,
        // only meaningful in the config.php of a multi-tenant installation (Tenants); false is accepted here
        'multitenant' => true,
    ];

    /**
     * @param array<string, list<string>> $passwords role => password hashes
     * @param list<string> $warnings unknown keys, e.g. a misspelled setting that is therefore ignored
     */
    private function __construct(
        public string $access,
        public string $serverSecret,
        public array $passwords,
        public string $uploadMode,
        public string $padList,
        public string $padSearch,
        public string $tags,
        public int $uploadTtlDays,
        public int $uploadMaxBytes,
        public int $keepAllDays,
        public int $dailyDays,
        public int $weeklyDays,
        public bool $rateLimits,
        public string $codeTheme,
        public int $sendDelayMs,
        public int $deleteEmptyPadsAfterDays,
        public array $warnings,
    ) {}

    public const string FILE = 'config.php';

    /**
     * Default of send_delay_ms.
     */
    public const int SEND_DELAY_MS = 250;

    /**
     * Smallest delete_empty_pads_after_days other than 0 (off): nobody tracks open tabs, so only time protects
     * someone who has an empty pad open and is about to write in it.
     */
    public const int DELETE_EMPTY_PADS_MIN_DAYS = 7;

    /**
     * the format before config.php; still read, with a warning to convert it
     */
    public const string LEGACY_FILE = 'config.json';

    /**
     * machine-written (Docker entrypoint, from PHPAD_* variables); wins over config.php
     */
    public const string OVERRIDES_FILE = 'overrides.json';

    /**
     * Loads the configuration of a data folder.
     */
    public static function fromDataDir(string $dir): self
    {
        $warnings = [];
        if (is_file("$dir/" . self::FILE)) {
            $data = self::readPhp("$dir/" . self::FILE);
        } elseif (is_file("$dir/" . self::LEGACY_FILE)) {
            $data = self::readJson("$dir/" . self::LEGACY_FILE);
            $warnings[] = 'config: config.json is the old format; convert it with app/bin/rewrite-config (adds comments for every option)';
        } else {
            throw new \RuntimeException("No config file in $dir (create one with app/bin/init-config)");
        }
        if (is_file("$dir/" . self::OVERRIDES_FILE)) {
            $data = self::merge($data, self::readJson("$dir/" . self::OVERRIDES_FILE));
        }
        $config = self::fromArray($data);
        return $warnings === [] ? $config : $config->withWarnings($warnings);
    }

    /**
     * The config file of a data folder on its own (config.php, else the old config.json), without
     * overrides.json: what app/bin/rewrite-config rewrites.
     *
     * @return array{file: string, config: self}
     */
    public static function ownFile(string $dir): array
    {
        if (is_file("$dir/" . self::FILE)) {
            return ['file' => "$dir/" . self::FILE, 'config' => self::fromArray(self::readPhp("$dir/" . self::FILE))];
        }
        if (is_file("$dir/" . self::LEGACY_FILE)) {
            return ['file' => "$dir/" . self::LEGACY_FILE, 'config' => self::fromArray(self::readJson("$dir/" . self::LEGACY_FILE))];
        }
        throw new \RuntimeException("No config file in $dir (create one with app/bin/init-config)");
    }

    /**
     * The files fromDataDir() reads, to notice changes (see App::version()).
     *
     * @return list<string>
     */
    public static function files(string $dir): array
    {
        $files = [];
        foreach ([self::FILE, self::LEGACY_FILE, self::OVERRIDES_FILE] as $name) {
            if (is_file("$dir/$name")) {
                $files[] = "$dir/$name";
            }
        }
        return $files;
    }

    /**
     * @return array<mixed>
     */
    public static function readPhp(string $file): array
    {
        // edits must apply at once, also with opcache.validate_timestamps=0 or within its revalidate window
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
        // Whatever the file prints is caught and dropped: without "<?php" at the start, PHP prints the whole
        // file, secret and password hashes included, into the response. Only whitespace is harmless.
        ob_start();
        try {
            $data = (static fn(string $f): mixed => require $f)($file);
        } catch (\ParseError $e) {
            throw new \RuntimeException("config.php line {$e->getLine()}: {$e->getMessage()}", 0, $e);
        } finally {
            $output = (string) ob_get_clean();
        }
        if (trim($output) !== '') {
            // the output is not part of the message: it may be the secret
            throw new \RuntimeException('config.php printed text instead of only returning the settings: it must start with <?php and print nothing');
        }
        if (!is_array($data)) {
            throw new \RuntimeException('config.php must return an array (return [ ... ];)');
        }
        return $data;
    }

    /**
     * @return array<mixed>
     */
    private static function readJson(string $file): array
    {
        $data = json_decode((string) @file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \RuntimeException(basename($file) . ' must contain an object');
        }
        return $data;
    }

    /**
     * Overrides win; password lists are combined (both sets stay valid).
     *
     * @param array<mixed> $base
     * @param array<mixed> $overrides
     * @return array<mixed>
     */
    private static function merge(array $base, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            if ($key === 'passwords' && is_array($value)) {
                foreach ($value as $role => $hashes) {
                    $base['passwords'][$role] = array_values(array_unique([...($base['passwords'][$role] ?? []), ...$hashes]));
                }
            } elseif (is_array($value) && is_array($base[$key] ?? null)) {
                $base[$key] = [...$base[$key], ...$value];
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }

    /**
     * @param list<string> $warnings
     */
    private function withWarnings(array $warnings): self
    {
        return new self(
            $this->access,
            $this->serverSecret,
            $this->passwords,
            $this->uploadMode,
            $this->padList,
            $this->padSearch,
            $this->tags,
            $this->uploadTtlDays,
            $this->uploadMaxBytes,
            $this->keepAllDays,
            $this->dailyDays,
            $this->weeklyDays,
            $this->rateLimits,
            $this->codeTheme,
            $this->sendDelayMs,
            $this->deleteEmptyPadsAfterDays,
            [...$warnings, ...$this->warnings],
        );
    }

    /**
     * Changes whenever who may read could change: the secret, the access level or any password.
     */
    public function accessGeneration(): string
    {
        return substr(hash('sha256', $this->serverSecret . '|' . $this->access . '|' . json_encode($this->passwords)), 0, 10);
    }

    /**
     * Every setting with its value, in the shape config.php uses.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'access' => $this->access,
            'server_secret' => $this->serverSecret,
            'passwords' => $this->passwords,
            'pad_list' => $this->padList,
            'pad_search' => $this->padSearch,
            'tags' => $this->tags,
            'uploads' => ['mode' => $this->uploadMode, 'ttl_days' => $this->uploadTtlDays, 'max_bytes' => $this->uploadMaxBytes],
            'history' => ['keep_all_days' => $this->keepAllDays, 'daily_days' => $this->dailyDays, 'weekly_days' => $this->weeklyDays],
            'delete_empty_pads_after_days' => $this->deleteEmptyPadsAfterDays,
            'code_theme' => $this->codeTheme,
            'send_delay_ms' => $this->sendDelayMs,
            'rate_limits' => $this->rateLimits,
        ];
    }

    /**
     * config.php with every option, its value and an explanation. Used by init-config and rewrite-config.
     *
     * @param array<string, mixed> $v as returned by toArray()
     */
    public static function template(array $v): string
    {
        $e = static fn(mixed $value): string => self::export($value);
        $hashes = static function (array $list): string {
            if ($list === []) {
                return '[]';
            }
            return "[\n" . implode('', array_map(static fn(string $h): string => '            ' . self::export($h) . ",\n", $list)) . '        ]';
        };
        $themes = implode(', ', array_map(static fn(string $t): string => "'$t'", self::CODE_THEMES));

        return <<<PHP
            <?php

            // phPad configuration. phPad reads this file on every request, so changes apply at once.
            // `php app/bin/check-config` shows what phPad uses and warns about misspelled settings.

            return [
                // Who may do what, for the whole server:
                //   'public'       anyone can read and edit, and create pads
                //   'public-read'  anyone can read; editing and creating pads need a password
                //   'private'      reading and editing both need a password
                'access' => {$e($v['access'])},

                // Signs the login cookies. Keep it long, random and secret. Changing it logs out everyone.
                'server_secret' => {$e($v['server_secret'])},

                // Password hashes: create one with `php app/bin/hash-password` and paste it in quotes.
                // Several per role are fine, e.g. while changing passwords; removing a hash ends every
                // login made with it at once.
                'passwords' => [
                    // may read and edit
                    'user' => {$hashes($v['passwords']['user'])},
                    // may additionally list all pads and delete pads
                    'admin' => {$hashes($v['passwords']['admin'])},
                ],

                // Who sees the list of all pads:
                //   'admins'     only admins
                //   'logged-in'  everyone logged in, with the user or the admin password
                //   'everyone'   everyone who may read (with 'access' => 'private', that is logged-in only)
                // Deleting pads stays with admins.
                'pad_list' => {$e($v['pad_list'])},

                // Who may search all pads' titles and text, with the same choices as 'pad_list'. Never more
                // people than see the list: 'everyone' here with 'admins' there means admins only.
                'pad_search' => {$e($v['pad_search'])},

                // Tags on pads, and a list of them on the start page that leads to the pads with a tag. Only
                // people who may see the list of all pads ('pad_list') and may edit pads ('access') see tags.
                //   'off'      no tags; tags set before stay stored, unseen, until they are switched on again
                //   'admins'   only admins set and change tags
                //   'editors'  everyone who sees them sets and changes tags, and creates new ones
                // Renaming and merging tags stays with admins.
                'tags' => {$e($v['tags'])},

                // Image uploads. Uploading always needs a password, whatever 'access' says.
                'uploads' => [
                    // 'off'     no uploads
                    // 'on'      images stay until their pad is deleted
                    // 'expire'  images are deleted after ttl_days
                    'mode' => {$e($v['uploads']['mode'])},
                    // with 'expire': how many days an image is kept
                    'ttl_days' => {$e($v['uploads']['ttl_days'])},
                    // largest image in bytes; PHP's upload_max_filesize and post_max_size and the web server
                    // (nginx: client_max_body_size) must allow at least as much
                    'max_bytes' => {$e($v['uploads']['max_bytes'])},
                ],

                // Version history: every saved version is kept for keep_all_days, then one per day until
                // daily_days, one per week until weekly_days, and one per month after that.
                'history' => [
                    'keep_all_days' => {$e($v['history']['keep_all_days'])},
                    'daily_days' => {$e($v['history']['daily_days'])},
                    'weekly_days' => {$e($v['history']['weekly_days'])},
                ],

                // Deletes pads that have been empty (no text, or only spaces and line breaks) for this many days,
                // with their history: 0 is off, otherwise at least 7. Counted from the last change; a pad whose
                // newest edits were not saved as a version yet is never counted as empty.
                'delete_empty_pads_after_days' => {$e($v['delete_empty_pads_after_days'])},

                // Default color scheme for code blocks; everyone can pick their own in a pad's status bar.
                // $themes
                'code_theme' => {$e($v['code_theme'])},

                // How long a browser collects keystrokes before it sends them (milliseconds, 0 to 2000). Others
                // see each keystroke about this much later, still in its typing rhythm. Longer means fewer
                // requests: on a Raspberry Pi 3 with 60 people typing, 100 ms cost 2.2 CPU cores, 250 ms 1.0
                // and 500 ms 0.7.
                'send_delay_ms' => {$e($v['send_delay_ms'])},

                // Per-IP limits on logins, new pads, uploads, cursor updates and anonymous edits.
                // Leave this on; it exists so the automated tests (all from one address) can switch it off.
                'rate_limits' => {$e($v['rate_limits'])},
            ];

            PHP;
    }

    private static function export(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            default => var_export((string) $value, true),
        };
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if (($data['multitenant'] ?? false) !== false) {
            throw new \RuntimeException("config: this is the config.php of a multi-tenant installation, which only lists the tenants; check or edit a tenant's folder instead");
        }

        $access = $data['access'] ?? null;
        if (!in_array($access, [self::ACCESS_PUBLIC, self::ACCESS_PUBLIC_READ, self::ACCESS_PRIVATE], true)) {
            throw new \RuntimeException('config: "access" must be "public", "public-read" or "private"');
        }

        $secret = $data['server_secret'] ?? null;
        if (!is_string($secret) || strlen($secret) < 32) {
            throw new \RuntimeException('config: "server_secret" must be a string of at least 32 characters');
        }

        $passwords = ['user' => [], 'admin' => []];
        foreach ($passwords as $role => $_) {
            $list = $data['passwords'][$role] ?? [];
            if (!is_array($list) || !array_is_list($list)) {
                throw new \RuntimeException("config: \"passwords.$role\" must be a list of password hashes");
            }
            foreach ($list as $hash) {
                if (!is_string($hash) || password_get_info($hash)['algo'] === null) {
                    throw new \RuntimeException("config: \"passwords.$role\" contains something that is not a password hash (use app/bin/hash-password)");
                }
            }
            $passwords[$role] = $list;
        }

        $uploads = $data['uploads'] ?? [];
        $uploadMode = $uploads['mode'] ?? self::UPLOADS_OFF;
        if (!in_array($uploadMode, [self::UPLOADS_OFF, self::UPLOADS_ON, self::UPLOADS_EXPIRE], true)) {
            throw new \RuntimeException('config: "uploads.mode" must be "off", "on" or "expire"');
        }

        $padList = $data['pad_list'] ?? self::PAD_LIST_ADMINS;
        if (!in_array($padList, [self::PAD_LIST_ADMINS, self::PAD_LIST_LOGGED_IN, self::PAD_LIST_EVERYONE], true)) {
            throw new \RuntimeException('config: "pad_list" must be "admins", "logged-in" or "everyone"');
        }

        $padSearch = $data['pad_search'] ?? self::PAD_LIST_ADMINS;
        if (!in_array($padSearch, [self::PAD_LIST_ADMINS, self::PAD_LIST_LOGGED_IN, self::PAD_LIST_EVERYONE], true)) {
            throw new \RuntimeException('config: "pad_search" must be "admins", "logged-in" or "everyone"');
        }

        $tags = $data['tags'] ?? self::TAGS_OFF;
        if (!in_array($tags, [self::TAGS_OFF, self::TAGS_ADMINS, self::TAGS_EDITORS], true)) {
            throw new \RuntimeException('config: "tags" must be "off", "admins" or "editors"');
        }

        $history = $data['history'] ?? [];

        $codeTheme = $data['code_theme'] ?? 'dracula';
        if (!in_array($codeTheme, self::CODE_THEMES, true)) {
            throw new \RuntimeException('config: "code_theme" must be one of ' . implode(', ', self::CODE_THEMES));
        }

        $sendDelayMs = $data['send_delay_ms'] ?? self::SEND_DELAY_MS;
        if (!is_int($sendDelayMs) || $sendDelayMs < 0 || $sendDelayMs > 2000) {
            throw new \RuntimeException('config: "send_delay_ms" must be a whole number of milliseconds from 0 to 2000');
        }

        $deleteEmpty = $data['delete_empty_pads_after_days'] ?? 0;
        if (!is_int($deleteEmpty) || ($deleteEmpty !== 0 && $deleteEmpty < self::DELETE_EMPTY_PADS_MIN_DAYS)) {
            throw new \RuntimeException('config: "delete_empty_pads_after_days" must be 0 (off) or a whole number of days from ' . self::DELETE_EMPTY_PADS_MIN_DAYS);
        }

        $rateLimits = $data['rate_limits'] ?? true;
        if (!is_bool($rateLimits)) {
            throw new \RuntimeException('config: "rate_limits" must be true or false');
        }

        return new self(
            $access,
            $secret,
            $passwords,
            $uploadMode,
            $padList,
            $padSearch,
            $tags,
            self::positiveInt($uploads, 'ttl_days', 30, 'uploads'),
            self::positiveInt($uploads, 'max_bytes', 5_000_000, 'uploads'),
            self::positiveInt($history, 'keep_all_days', 7, 'history'),
            self::positiveInt($history, 'daily_days', 30, 'history'),
            self::positiveInt($history, 'weekly_days', 365, 'history'),
            $rateLimits,
            $codeTheme,
            $sendDelayMs,
            $deleteEmpty,
            self::unknownKeys($data),
        );
    }

    /**
     * @param array<mixed> $data
     * @return list<string>
     */
    private static function unknownKeys(array $data): array
    {
        $warnings = [];
        foreach ($data as $key => $value) {
            $known = self::KNOWN_KEYS[$key] ?? null;
            if ($known === null) {
                $warnings[] = "config: unknown setting \"$key\" is ignored (typo?)";
            } elseif (is_array($known) && is_array($value)) {
                foreach (array_keys($value) as $sub) {
                    if (!in_array($sub, $known, true)) {
                        $warnings[] = "config: unknown setting \"$key.$sub\" is ignored (typo?)";
                    }
                }
            }
        }
        return $warnings;
    }

    /**
     * @param array<mixed> $section
     */
    private static function positiveInt(array $section, string $key, int $default, string $prefix): int
    {
        $value = $section[$key] ?? $default;
        if (!is_int($value) || $value < 1) {
            throw new \RuntimeException("config: \"$prefix.$key\" must be a positive integer");
        }
        return $value;
    }
}
