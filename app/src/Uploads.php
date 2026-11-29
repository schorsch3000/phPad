<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * Image uploads. Every image is decoded and re-encoded with GD: this strips metadata (EXIF, GPS)
 * and makes sure the stored file is a plain image, not a file that only looks like one. A JPEG's EXIF
 * orientation (cameras store photos sideways and say how to turn them) is applied to the pixels first,
 * since the stripped file can no longer say it.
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
        $bytes = (string) file_get_contents($tmpFile);
        $orientation = $info[2] === IMAGETYPE_JPEG ? self::jpegOrientation($bytes) : 1;
        // turning the image makes a second copy of it
        $needed = $width * $height * ($orientation === 1 ? 5 : 10) + 8_000_000;
        $available = $this->memoryLimit() - memory_get_usage();
        if ($needed > $available) {
            $mb = static fn(int $bytes): string => round($bytes / 1_000_000) . ' MB';
            throw new HttpError(413, "Image too large to process ({$width}×{$height} pixels need about {$mb($needed)}; PHP memory_limit leaves {$mb($available)})");
        }

        // GD keeps only the first frame; rather say so than silently turn an animation into a still image
        if ($info[2] === IMAGETYPE_GIF && self::isAnimatedGif($bytes)) {
            throw new HttpError(415, 'Animated GIFs are not supported (only the first frame would be kept)');
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new HttpError(415, 'Image could not be decoded');
        }
        $image = $this->orient($image, $orientation);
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
     * The EXIF orientation of a JPEG (1 to 8; 1 = as stored), read from its APP1 segment without PHP's
     * optional exif extension. Anything unexpected counts as 1.
     */
    public static function jpegOrientation(string $bytes): int
    {
        if (!str_starts_with($bytes, "\xff\xd8")) {
            return 1;
        }
        $pos = 2;
        while (($bytes[$pos] ?? '') === "\xff") {
            $marker = ord($bytes[$pos + 1] ?? "\0");
            if ($marker === 0xFF) {  // fill byte
                $pos++;
                continue;
            }
            $size = self::number($bytes, $pos + 2, 2, false);  // includes the two length bytes
            if ($marker === 0xDA || $marker === 0xD9 || $size === null) {  // image data or end: no more metadata
                return 1;
            }
            if ($marker === 0xE1 && substr($bytes, $pos + 4, 6) === "Exif\0\0") {
                return self::tiffOrientation(substr($bytes, $pos + 10, $size - 8));
            }
            $pos += 2 + $size;
        }
        return 1;
    }

    /**
     * Tag 0x0112 of the first IFD of a TIFF header (EXIF's format), in either byte order.
     */
    private static function tiffOrientation(string $tiff): int
    {
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return 1;
        }
        $le = $order === 'II';
        $ifd = self::number($tiff, 4, 4, $le) ?? 0;
        $count = self::number($tiff, $ifd, 2, $le) ?? 0;
        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + 12 * $i;
            $tag = self::number($tiff, $entry, 2, $le);
            if ($tag === null) {
                return 1;
            }
            if ($tag === 0x112) {
                $value = self::number($tiff, $entry + 8, 2, $le);  // a SHORT, at the start of the value field
                return $value !== null && $value >= 1 && $value <= 8 ? $value : 1;
            }
        }
        return 1;
    }

    /**
     * An unsigned 2- or 4-byte number at $pos, little-endian if $le; null if it is not all there.
     */
    private static function number(string $bytes, int $pos, int $size, bool $le): ?int
    {
        if ($pos < 0 || $pos + $size > strlen($bytes)) {
            return null;
        }
        $n = unpack($size === 2 ? ($le ? 'v' : 'n') : ($le ? 'V' : 'N'), $bytes, $pos);
        return $n === false ? null : (int) $n[1];
    }

    /**
     * Turns and mirrors the pixels as EXIF orientation $o says: 2 mirror, 3 turn 180°, 4 flip, 5 mirror and
     * turn 90° to the left, 6 turn 90° to the right, 7 mirror and turn 90° to the right, 8 turn 90° to the left.
     */
    private function orient(\GdImage $image, int $o): \GdImage
    {
        if (in_array($o, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        if ($o === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($o) {  // GD turns to the left
            3 => 180,
            5, 8 => 90,
            6, 7 => 270,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $turned = imagerotate($image, $angle, 0);
        if ($turned === false) {
            throw new \RuntimeException('Could not turn the image');
        }
        return $turned;
    }

    /**
     * More than one image in the file. Walks the GIF's blocks (a byte pattern missed frames whose
     * control block follows the color table); a file it cannot follow counts as animated, so it is refused
     * rather than flattened.
     */
    public static function isAnimatedGif(string $bytes): bool
    {
        $len = strlen($bytes);
        if ($len < 13) {
            return false;
        }
        $pos = 13;  // header (6) and logical screen descriptor (7)
        $flags = ord($bytes[10]);
        if ($flags & 0x80) {
            $pos += 3 * (2 << ($flags & 0x7));  // global color table
        }
        $images = 0;
        while ($pos < $len) {
            switch ($bytes[$pos]) {
                case ';':  // trailer
                    return false;
                case '!':  // extension: label, then data sub-blocks
                    $pos = self::skipSubBlocks($bytes, $pos + 2);
                    break;
                case ',':  // image: descriptor (10 bytes), local color table, LZW code size, data sub-blocks
                    if (++$images > 1) {
                        return true;
                    }
                    if ($pos + 10 > $len) {
                        return false;
                    }
                    $local = ord($bytes[$pos + 9]);
                    $pos += 10 + (($local & 0x80) ? 3 * (2 << ($local & 0x7)) : 0);
                    $pos = self::skipSubBlocks($bytes, $pos + 1);
                    break;
                default:
                    return $images > 0;  // garbage after the first image: nothing more to show
            }
            if ($pos < 0) {
                return $images > 0;  // cut off
            }
        }
        return false;
    }

    /**
     * Skips a chain of data sub-blocks (length byte, data) up to its zero terminator; -1 if it runs past the end.
     */
    private static function skipSubBlocks(string $bytes, int $pos): int
    {
        $len = strlen($bytes);
        while ($pos < $len) {
            $size = ord($bytes[$pos]);
            $pos += 1 + $size;
            if ($size === 0) {
                return $pos;
            }
        }
        return -1;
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
