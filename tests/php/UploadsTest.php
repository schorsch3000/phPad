<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;
use Phpad\Db;
use Phpad\HttpError;
use Phpad\PadStore;
use Phpad\Uploads;
use PHPUnit\Framework\TestCase;

final class UploadsTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private string $dir;
    private Uploads $uploads;
    private string $padId;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpad-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $db = Db::open(':memory:', __DIR__ . '/../../app/migrations');
        $this->uploads = new Uploads($db, $this->dir . '/uploads');
        $this->padId = new PadStore($db)->create(self::NOW);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{uploads/*,*}', GLOB_BRACE) ?: [] as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
        @rmdir($this->dir . '/uploads');
        rmdir($this->dir);
    }

    /**
     * @param array<string, mixed> $uploads
     */
    private function config(array $uploads = []): Config
    {
        return Config::fromArray(['access' => 'public', 'server_secret' => str_repeat('x', 32), 'uploads' => $uploads + ['mode' => 'on']]);
    }

    private function file(string $bytes): string
    {
        $path = $this->dir . '/in-' . bin2hex(random_bytes(4));
        file_put_contents($path, $bytes);
        return $path;
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(4, 3);
        self::assertNotFalse($image);
        ob_start();
        imagejpeg($image);
        return (string) ob_get_clean();
    }

    public function testJpegIsReencodedWithoutMetadata(): void
    {
        // insert an EXIF segment (with a fake GPS marker) right after the JPEG start marker
        $exif = "Exif\0\0GPS-LATITUDE-52.5200";
        $jpeg = $this->jpeg();
        $withExif = substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);

        $id = $this->uploads->store($this->padId, $this->file($withExif), $this->config(), self::NOW);
        $found = $this->uploads->find($id, self::NOW);
        self::assertNotNull($found);
        self::assertSame('image/jpeg', $found['mime']);

        $stored = (string) file_get_contents($found['path']);
        self::assertStringNotContainsString('GPS-LATITUDE', $stored);
        self::assertSame([4, 3], array_slice((array) getimagesizefromstring($stored), 0, 2));
    }

    public function testCodeAppendedToAnImageIsDropped(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==');
        $id = $this->uploads->store($this->padId, $this->file($png . '<?php system($_GET["c"]); ?>'), $this->config(), self::NOW);

        $found = $this->uploads->find($id, self::NOW);
        self::assertNotNull($found);
        self::assertStringNotContainsString('<?php', (string) file_get_contents($found['path']));
    }

    public function testRejectsWhatIsNotAnAllowedImage(): void
    {
        foreach (['not an image at all', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'] as $bytes) {
            try {
                $this->uploads->store($this->padId, $this->file($bytes), $this->config(), self::NOW);
                self::fail('accepted: ' . $bytes);
            } catch (HttpError $e) {
                self::assertSame(415, $e->status);
            }
        }
    }

    public function testRejectsFilesAboveTheSizeLimit(): void
    {
        $this->expectExceptionObject(new HttpError(413, 'Image larger than 100 bytes'));
        $this->uploads->store($this->padId, $this->file($this->jpeg()), $this->config(['max_bytes' => 100]), self::NOW);
    }

    public function testExpiredUploadsDisappearAndAreDeleted(): void
    {
        $config = $this->config(['mode' => 'expire', 'ttl_days' => 2]);
        $id = $this->uploads->store($this->padId, $this->file($this->jpeg()), $config, self::NOW);
        $found = $this->uploads->find($id, self::NOW);
        self::assertNotNull($found);
        $path = $found['path'];

        self::assertNotNull($this->uploads->find($id, self::NOW + 2 * 86400 - 1), 'still valid just before expiry');
        self::assertNull($this->uploads->find($id, self::NOW + 2 * 86400 + 1), 'not served after expiry');

        $this->uploads->purgeExpired(self::NOW + 2 * 86400 + 1);
        self::assertFileDoesNotExist($path);
    }

    public function testUploadsWithoutExpiryStay(): void
    {
        $id = $this->uploads->store($this->padId, $this->file($this->jpeg()), $this->config(['mode' => 'on']), self::NOW);
        $this->uploads->purgeExpired(self::NOW + 10 * 365 * 86400);
        self::assertNotNull($this->uploads->find($id, self::NOW + 10 * 365 * 86400));
    }

    /**
     * A minimal GIF with the given number of 1x1 frames.
     */
    private function gif(int $frames): string
    {
        $gif = "GIF89a\x01\0\x01\0\x80\0\0\0\0\0\xff\xff\xff";
        for ($i = 0; $i < $frames; $i++) {
            $gif .= "!\xf9\x04\0\n\0\0\0";  // graphic control extension (100 ms)
            $gif .= ",\0\0\0\0\x01\0\x01\0\0";  // image descriptor
            $gif .= "\x02\x02D\x01\0";  // image data
        }
        return $gif . ';';
    }

    public function testAnimatedGifsAreRejectedStillGifsAccepted(): void
    {
        $id = $this->uploads->store($this->padId, $this->file($this->gif(1)), self::config(), self::NOW);
        self::assertSame('image/gif', $this->uploads->find($id, self::NOW)['mime'] ?? null);

        $this->expectExceptionObject(new HttpError(415, 'Animated GIFs are not supported (only the first frame would be kept)'));
        $this->uploads->store($this->padId, $this->file($this->gif(3)), self::config(), self::NOW);
    }

    public function testFramesAreCountedWhereverTheyStart(): void
    {
        // the first frame's control block follows the color table directly: a byte pattern missed it
        self::assertTrue(Uploads::isAnimatedGif($this->gif(2)));
        // frames without control blocks, and a loop extension before them (as most tools write it)
        $plain = str_replace("!\xf9\x04\0\n\0\0\0", '', $this->gif(2));
        self::assertTrue(Uploads::isAnimatedGif($plain));
        $loop = substr($this->gif(2), 0, 19) . "!\xff\vNETSCAPE2.0\x03\x01\0\0\0" . substr($this->gif(2), 19);  // after header and color table
        self::assertTrue(Uploads::isAnimatedGif($loop));
        // a still image, also as GD writes it
        self::assertFalse(Uploads::isAnimatedGif($this->gif(1)));
        $image = imagecreatetruecolor(3, 2);
        self::assertNotFalse($image);
        ob_start();
        imagegif($image);
        self::assertFalse(Uploads::isAnimatedGif((string) ob_get_clean()));
    }

    public function testImagesTooLargeForTheMemoryLimitAreRejectedBeforeDecoding(): void
    {
        // 4000x4000 needs ~80 MB to decode; a compressed palette PNG of it is tiny
        $image = imagecreate(4000, 4000);
        self::assertNotFalse($image);
        imagecolorallocate($image, 255, 255, 255);
        ob_start();
        imagepng($image, null, 9);
        $png = (string) ob_get_clean();
        unset($image);

        $limit = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage() + 40_000_000));
        try {
            $this->uploads->store($this->padId, $this->file($png), self::config(['max_bytes' => 50_000_000]), self::NOW);
            self::fail('accepted an image PHP cannot decode within its memory limit');
        } catch (HttpError $e) {
            self::assertSame(413, $e->status);
            self::assertStringContainsString('4000×4000', $e->getMessage());
        } finally {
            ini_set('memory_limit', (string) $limit);
        }
    }

    /**
     * A 40×20 JPEG with four colored quarters and EXIF orientation $o, in Intel or Motorola byte order.
     */
    private function orientedJpeg(int $o, bool $intel): string
    {
        $image = imagecreatetruecolor(40, 20);
        self::assertNotFalse($image);
        foreach ([[0, 0, 0xFF0000], [20, 0, 0xFF], [0, 10, 0xFF00], [20, 10, 0xFFFF00]] as [$x, $y, $color]) {
            imagefilledrectangle($image, $x, $y, $x + 19, $y + 9, $color);
        }
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();
        [$u16, $u32] = $intel ? ['v', 'V'] : ['n', 'N'];
        $tiff = ($intel ? 'II' : 'MM') . pack($u16, 42) . pack($u32, 8)
            . pack($u16, 1) . pack($u16, 0x112) . pack($u16, 3) . pack($u32, 1) . pack($u16, $o) . "\0\0" . pack($u32, 0);
        $app1 = "Exif\0\0" . $tiff;
        return substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2);
    }

    public function testExifOrientationIsAppliedToThePixels(): void
    {
        // where a point (x, y) of the stored 40×20 image ends up when shown, per EXIF orientation
        $show = [
            1 => static fn(int $x, int $y): array => [$x, $y],
            2 => static fn(int $x, int $y): array => [39 - $x, $y],
            3 => static fn(int $x, int $y): array => [39 - $x, 19 - $y],
            4 => static fn(int $x, int $y): array => [$x, 19 - $y],
            5 => static fn(int $x, int $y): array => [$y, $x],
            6 => static fn(int $x, int $y): array => [19 - $y, $x],
            7 => static fn(int $x, int $y): array => [19 - $y, 39 - $x],
            8 => static fn(int $x, int $y): array => [$y, 39 - $x],
        ];
        $quarters = ['red' => [10, 5], 'blue' => [30, 5], 'green' => [10, 15], 'yellow' => [30, 15]];
        foreach ([true, false] as $intel) {
            foreach ($show as $o => $map) {
                $bytes = $this->orientedJpeg($o, $intel);
                self::assertSame($o, Uploads::jpegOrientation($bytes));
                $id = $this->uploads->store($this->padId, $this->file($bytes), $this->config(), self::NOW);
                $stored = imagecreatefromjpeg("{$this->dir}/uploads/$id.jpg");
                self::assertNotFalse($stored);
                self::assertSame($o >= 5 ? [20, 40] : [40, 20], [imagesx($stored), imagesy($stored)], "orientation $o: size");
                foreach ($quarters as $name => [$x, $y]) {
                    [$sx, $sy] = $map($x, $y);
                    $rgb = imagecolorat($stored, $sx, $sy);
                    $seen = [(($rgb >> 16) & 0xFF) > 128, (($rgb >> 8) & 0xFF) > 128, ($rgb & 0xFF) > 128];
                    $expected = ['red' => [true, false, false], 'blue' => [false, false, true], 'green' => [false, true, false], 'yellow' => [true, true, false]][$name];
                    self::assertSame($expected, $seen, "orientation $o (" . ($intel ? 'II' : 'MM') . "): $name");
                }
            }
        }
    }

    public function testBrokenOrMissingExifCountsAsUpright(): void
    {
        self::assertSame(1, Uploads::jpegOrientation($this->jpeg()));
        self::assertSame(1, Uploads::jpegOrientation('not a jpeg'));
        self::assertSame(1, Uploads::jpegOrientation(substr($this->orientedJpeg(6, true), 0, 30)));
        $bad = $this->orientedJpeg(6, true);
        self::assertSame(1, Uploads::jpegOrientation(substr_replace($bad, pack('V', 999999), 16, 4)), 'IFD offset beyond the data');
    }
}
