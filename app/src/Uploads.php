<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * Image uploads. Every image is decoded and re-encoded with GD: this strips metadata (EXIF, GPS)
 * and makes sure the stored file is a plain image, not a file that only looks like one.
 */
final readonly class Uploads
{
    private const int MAX_PIXELS = 40_000_000;

    /**
     * image type => [mime, extension]
     */
    private const array TYPES = [
        IMAGETYPE_PNG => ['image/png', 'png'],
        IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
        IMAGETYPE_GIF => ['image/gif', 'gif'],
        IMAGETYPE_WEBP => ['image/webp', 'webp'],
    ];

    public function __construct(
        private PDO $db,
        private string $dir
    ) {}

    /**
     * Stores the uploaded file for a pad and returns its id.
     */
    public function store(string $padId, string $tmpFile, Config $config, int $now): string
    {
        if (filesize($tmpFile) > $config->uploadMaxBytes) {
            throw new HttpError(413, 'Image larger than ' . $config->uploadMaxBytes . ' bytes');
        }
        $info = @getimagesize($tmpFile);
        if ($info === false || !isset(self::TYPES[$info[2]])) {
            throw new HttpError(415, 'Only PNG, JPEG, GIF and WebP images are allowed');
        }
        [$width, $height] = $info;
        if ($width * $height > self::MAX_PIXELS) {
            throw new HttpError(413, "Image has too many pixels ({$width}×{$height})");
        }
        // decoding needs about 4 bytes per pixel plus GD's overhead; better a clear answer than PHP
        // running out of memory halfway (which would end the request with a bare 500)
        $needed = $width * $height * 5 + 8_000_000;
        $available = $this->memoryLimit() - memory_get_usage();
        if ($needed > $available) {
            $mb = static fn(int $bytes): string => round($bytes / 1_000_000) . ' MB';
            throw new HttpError(413, "Image too large to process ({$width}×{$height} pixels need about {$mb($needed)}; PHP memory_limit leaves {$mb($available)})");
        }

        $bytes = (string) file_get_contents($tmpFile);
        // GD keeps only the first frame; rather say so than silently turn an animation into a still image
        if ($info[2] === IMAGETYPE_GIF && $this->isAnimatedGif($bytes)) {
            throw new HttpError(415, 'Animated GIFs are not supported (only the first frame would be kept)');
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new HttpError(415, 'Image could not be decoded');
        }
        [$mime, $ext] = self::TYPES[$info[2]];

        if (!is_dir($this->dir) && !mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("Cannot create upload directory {$this->dir}");
        }
        $id = Http::randomId(16);
        $path = "{$this->dir}/$id.$ext";

        imagesavealpha($image, true);
        $ok = match ($ext) {
            'png' => imagepng($image, $path, 9),
            'jpg' => imagejpeg($image, $path, 85),
            'gif' => imagegif($image, $path),
            'webp' => imagewebp($image, $path, 85),
        };
        if (!$ok) {
            throw new \RuntimeException('Could not write image');
        }

        $expires = $config->uploadMode === Config::UPLOADS_EXPIRE ? $now + $config->uploadTtlDays * 86400 : null;
        $this
            ->db
            ->prepare('INSERT INTO uploads (id, pad_id, mime, bytes, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $padId, $mime, (int) filesize($path), $now, $expires]);
        return $id;
    }

    /**
     * More than one frame: a graphic control extension followed by an image, twice.
     */
    private function isAnimatedGif(string $bytes): bool
    {
        return preg_match_all('/\x00\x21\xF9\x04.{4}\x00[\x2C\x21]/s', $bytes) > 1;
    }

    /**
     * PHP's memory_limit in bytes; unlimited (-1) counts as plenty.
     */
    private function memoryLimit(): int
    {
        $value = trim(ini_get('memory_limit'));
        if ($value === '' || $value === '-1') {
            return PHP_INT_MAX;
        }
        $number = (int) $value;
        return match (strtoupper(substr($value, -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }

    /**
     * @return array{pad_id: string, mime: string, path: string}|null
     */
    public function find(string $id, int $now): ?array
    {
        if (!preg_match(PadStore::ID_PATTERN, $id)) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT pad_id, mime, expires_at FROM uploads WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false || ($row['expires_at'] !== null && (int) $row['expires_at'] < $now)) {
            return null;
        }
        $ext = array_column(self::TYPES, 1, 0)[$row['mime']];
        return ['pad_id' => $row['pad_id'], 'mime' => $row['mime'], 'path' => "{$this->dir}/$id.$ext"];
    }

    /**
     * @param list<string> $ids
     */
    public function removeFiles(array $ids): void
    {
        foreach ($ids as $id) {
            foreach (self::TYPES as [, $ext]) {
                @unlink("{$this->dir}/$id.$ext");
            }
        }
    }

    public function purgeExpired(int $now): void
    {
        $stmt = $this->db->prepare('SELECT id FROM uploads WHERE expires_at IS NOT NULL AND expires_at < ?');
        $stmt->execute([$now]);
        $ids = array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
        $delete = $this->db->prepare('DELETE FROM uploads WHERE id = ?');
        foreach ($ids as $id) {
            $delete->execute([$id]);
        }
        $this->removeFiles($ids);
    }
}
