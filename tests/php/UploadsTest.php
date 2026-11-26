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
}
