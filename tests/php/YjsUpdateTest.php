<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\YjsUpdate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The fixtures are real updates from Yjs 13 (node: Y.Doc edits, Y.encodeStateAsUpdate, Y.mergeUpdates).
 * A fuzz run of about 7300 cut, flipped and padded variants of them found no update this check accepts
 * that hangs Yjs; a few well-formed ones Yjs still rejects when applying, which the browser skips.
 */
final class YjsUpdateTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function realUpdates(): array
    {
        return [
            'text: insert, delete, format, embed (one editing session)' => ['AQzHrPCzBQAEAQJtZAFIhMes8LMFAAFlgces8LMFAQOEx6zwswUEASCEx6zwswUFAXeEx6zwswUGCsO2cmxkIPCfjolGx6zwswUABGJvbGQEdHJ1ZcbHrPCzBQXHrPCzBQYEYm9sZARudWxsxses8LMFAMes8LMFAQRib2xkBG51bGzFx6zwswUQx6zwswUBEXsiaW1hZ2UiOiJ4LnBuZyJ9xses8LMFEces8LMFAQRib2xkBHRydWXEx6zwswUGx6zwswUHCgojIGhlYWRpbmcBx6zwswUBAgM='],
            'map, array, nested values, binary, XML, as a full state' => ['ARL0vK/nCAAoAQFtAW4BfSooAQFtA25lZwF9RygBAW0BZgF8P8AAACgBAW0DYmlnAXoAAAEAAAAAACEBAW0BcwEoAQFtAWIBeCgBAW0DbnVsAX4oAQFtA29iagF2AgF4dQJ9AXYBAXl3AXoBdXQDAQIDIwEBbQNiaW4CCQgBAQFhAYj0vK/nCAkCdwN0d292AQV0aHJlZX0Dh/S8r+cICwEoAPS8r+cIDAFrAXcBdgcBAXgDAXAoAPS8r+cIDgVjbGFzcwF3AWMHAPS8r+cIDgYEAPS8r+cIEAN0eHSH9Lyv5wgOBQRob29rAfS8r+cIAgQBCQE='],
            'subdocument' => ['AQH1yc7KBwApAQFtA3N1YiQ3MDRjZDQxOC1kMmIwLTQ4MjYtYWUyZi01Y2Q0NzI5M2E5N2J2AQRtZXRhdgEBYX0BAA=='],
            'garbage-collected deletions' => ['AQHV/+D6AwABAQF0CAHV/+D6AwEACA=='],
            'merged updates with a gap (Skip)' => ['AQOx+JCVCwAEAQF0AWEKAYSx+JCVCwEBYwA='],
            'merged updates' => ['AQOx+JCVCwAEAQF0AWGEsfiQlQsAAWKEsfiQlQsBAWMA'],
        ];
    }

    #[DataProvider('realUpdates')]
    public function testRealUpdatesPass(string $b64): void
    {
        YjsUpdate::check((string) base64_decode($b64, true));
        $this->addToAssertionCount(1);
    }

    #[DataProvider('realUpdates')]
    public function testEveryCutOffVersionIsRefused(string $b64): void
    {
        $bytes = (string) base64_decode($b64, true);
        for ($n = 0; $n < strlen($bytes); $n++) {
            try {
                YjsUpdate::check(substr($bytes, 0, $n));
                self::fail("accepted the first $n bytes");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function malformed(): array
    {
        return [
            // 4 billion clients: Yjs reads zeros past the end and loops, the tab hangs
            'a huge count' => ['/////w8=', 'count larger'],
            'empty' => ['', 'ends too early'],
            'cut off' => ['AQHC', 'count larger'],
            'bytes after the end' => ['AAAA', 'unexpected bytes'],
            'unknown content type' => ['AQEBAAsBAXQA', 'unknown content type'],
            'a number of 8 bytes' => ['gICAgICAgIABAA==', 'too large'],
        ];
    }

    #[DataProvider('malformed')]
    public function testMalformedUpdatesAreRefused(string $b64, string $why): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($why);
        YjsUpdate::check((string) base64_decode($b64, true));
    }

    public function testAwarenessUpdates(): void
    {
        // one client (id 7, clock 2) with a state, as y-protocols encodes it
        $state = '{"user":{"name":"Ann"}}';
        YjsUpdate::checkAwareness("\x01\x07\x02" . chr(strlen($state)) . $state);
        foreach (["\x05\x07", "\x01\x07\x02\x03{x", "\x01\x07\x02\x01x"] as $bad) {
            try {
                YjsUpdate::checkAwareness($bad);
                self::fail('accepted ' . bin2hex($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
