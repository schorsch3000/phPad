<?php

declare(strict_types=1);

namespace Phpad;

/**
 * Several sites (tenants) on one installation, one per host name. The config.php of the data folder then
 * contains only ['multitenant' => true, 'tenants' => [host names]], and each tenant has a folder of its
 * own named after its host: <data folder>/<host>/config.php, phpad.sqlite, uploads/. Another name for the
 * same site is a symlink to that folder (or to its config.php); a tenant is identified by the real path of
 * its config.php, so both names share one database, one write buffer and one set of live channels.
 */
final class Tenants
{
    /**
     * A host name as it may appear in the list and as the folder name: lowercase letters, digits and
     * hyphens in dot-separated labels, no port, no trailing dot. Never contains a slash or "..".
     */
    private const string HOST = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/';

    /**
     * The tenants' host names from the config.php of $root, or null without multi-tenant mode (also when
     * there is no config.php: Config reports that, or the old config.json, which has no such mode).
     *
     * @return list<string>|null
     */
    public static function hosts(string $root): ?array
    {
        $file = "$root/" . Config::FILE;
        // without APCu this runs on every request: compiling config.php here and again in Config would
        // cost twice, so a single installation (no "multitenant" in the file) is recognized without that
        if (!str_contains((string) @file_get_contents($file), 'multitenant')) {
            return null;
        }
        $data = Config::readPhp($file);
        $mode = $data['multitenant'] ?? false;
        if (!is_bool($mode)) {
            throw new \RuntimeException('config: "multitenant" must be true or false');
        }
        if (!$mode) {
            return null;
        }
        $unknown = array_diff(array_keys($data), ['multitenant', 'tenants']);
        if ($unknown !== []) {
            throw new \RuntimeException('config: with "multitenant", config.php holds only "multitenant" and "tenants"; the other settings belong in each tenant\'s config.php (found: ' . implode(', ', $unknown) . ')');
        }
        $hosts = $data['tenants'] ?? null;
        if (!is_array($hosts) || !array_is_list($hosts) || $hosts === []) {
            throw new \RuntimeException('config: "tenants" must be a list of host names');
        }
        foreach ($hosts as $host) {
            if (!is_string($host) || !preg_match(self::HOST, $host)) {
                throw new \RuntimeException('config: "tenants" contains ' . var_export($host, true) . ', not a host name (lowercase, without port or path)');
            }
        }
        return array_values(array_unique($hosts));
    }

    /**
     * The host name of a Host header, lowercase, without port and trailing dot; null if it is none.
     */
    public static function normalizeHost(string $header): ?string
    {
        $host = rtrim((string) preg_replace('/:\d{1,5}$/', '', strtolower(trim($header))), '.');
        return preg_match(self::HOST, $host) ? $host : null;
    }

    /**
     * The data folder of a tenant: the folder its config.php really is in, after following symlinks.
     */
    public static function dataDir(string $root, string $host): string
    {
        if (!preg_match(self::HOST, $host)) {
            throw new \InvalidArgumentException("Not a host name: $host");
        }
        $file = realpath("$root/$host/" . Config::FILE);
        if ($file === false) {
            throw new \RuntimeException("tenant $host: $root/$host/" . Config::FILE . " is missing (create it with app/bin/init-config $root/$host)");
        }
        return dirname($file);
    }

    /**
     * Every data folder under $root, once each: $root itself for a single installation, else one per
     * tenant (names that lead to the same folder count once, under the first of them). A tenant whose
     * folder is missing is passed to $onError and skipped, so the others are still served.
     *
     * @param \Closure(string $host, \RuntimeException $e): void $onError
     * @return array<string, string> host (or $root for a single installation) => data folder
     */
    public static function dataDirs(string $root, \Closure $onError): array
    {
        $hosts = self::hosts($root);
        if ($hosts === null) {
            return [$root => $root];
        }
        $dirs = [];
        foreach ($hosts as $host) {
            try {
                $dir = self::dataDir($root, $host);
            } catch (\RuntimeException $e) {
                $onError($host, $e);
                continue;
            }
            if (!in_array($dir, $dirs, true)) {
                $dirs[$host] = $dir;
            }
        }
        return $dirs;
    }

    /**
     * A short name of a tenant for keys shared by all tenants: rate limit counters in APCu, nchan channels.
     */
    public static function tag(string $dataDir): string
    {
        return substr(hash('sha256', $dataDir), 0, 8);
    }
}
