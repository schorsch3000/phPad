<?php

declare(strict_types=1);

namespace Phpad;

/**
 * The config.json in the data folder. Read on every request, so edits take effect immediately.
 */
final readonly class Config
{
    public const string ACCESS_PUBLIC = 'public';
    public const string ACCESS_PUBLIC_READ = 'public-read';
    public const string ACCESS_PRIVATE = 'private';
    public const string UPLOADS_OFF = 'off';
    public const string UPLOADS_ON = 'on';
    public const string UPLOADS_EXPIRE = 'expire';

    /**
     * Color schemes for code highlighting (defined in frontend/src/style.css). Users can override the default.
     */
    public const array CODE_THEMES = ['dracula', 'github', 'one', 'solarized', 'nord', 'monokai', 'gruvbox'];

    /**
     * Every key config.json may contain; anything else is most likely a typo and produces a warning.
     */
    private const array KNOWN_KEYS = [
        'access' => true,
        'server_secret' => true,
        'passwords' => ['user', 'admin'],
        'uploads' => ['mode', 'ttl_days', 'max_bytes'],
        'history' => ['keep_all_days', 'daily_days', 'weekly_days'],
        'rate_limits' => true,
        'code_theme' => true,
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
        public int $uploadTtlDays,
        public int $uploadMaxBytes,
        public int $keepAllDays,
        public int $dailyDays,
        public int $weeklyDays,
        public bool $rateLimits,
        public string $codeTheme,
        public array $warnings,
    ) {}

    public static function load(string $file): self
    {
        $json = @file_get_contents($file);
        if ($json === false) {
            throw new \RuntimeException("Cannot read config file $file");
        }
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \RuntimeException('config.json must contain an object');
        }
        return self::fromArray($data);
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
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

        $history = $data['history'] ?? [];

        $codeTheme = $data['code_theme'] ?? 'dracula';
        if (!in_array($codeTheme, self::CODE_THEMES, true)) {
            throw new \RuntimeException('config: "code_theme" must be one of ' . implode(', ', self::CODE_THEMES));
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
            self::positiveInt($uploads, 'ttl_days', 30, 'uploads'),
            self::positiveInt($uploads, 'max_bytes', 5_000_000, 'uploads'),
            self::positiveInt($history, 'keep_all_days', 7, 'history'),
            self::positiveInt($history, 'daily_days', 30, 'history'),
            self::positiveInt($history, 'weekly_days', 365, 'history'),
            $rateLimits,
            $codeTheme,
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
