<?php

declare(strict_types=1);

namespace Phpad;

/**
 * The config.json in the data folder. Read on every request, so edits take effect immediately.
 */
final class Config
{
    public const ACCESS_PUBLIC = 'public';
    public const ACCESS_PUBLIC_READ = 'public-read';
    public const ACCESS_PRIVATE = 'private';

    public const UPLOADS_OFF = 'off';
    public const UPLOADS_ON = 'on';
    public const UPLOADS_EXPIRE = 'expire';

    /**
     * @param array<string, list<string>> $passwords role => password hashes
     */
    private function __construct(
        public readonly string $access,
        public readonly string $serverSecret,
        public readonly array $passwords,
        public readonly string $uploadMode,
        public readonly int $uploadTtlDays,
        public readonly int $uploadMaxBytes,
        public readonly int $keepAllDays,
        public readonly int $dailyDays,
        public readonly int $weeklyDays,
        public readonly bool $rateLimits,
    ) {
    }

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

    /** @param array<mixed> $data */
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
        );
    }

    /** @param array<mixed> $section */
    private static function positiveInt(array $section, string $key, int $default, string $prefix): int
    {
        $value = $section[$key] ?? $default;
        if (!is_int($value) || $value < 1) {
            throw new \RuntimeException("config: \"$prefix.$key\" must be a positive integer");
        }
        return $value;
    }
}
