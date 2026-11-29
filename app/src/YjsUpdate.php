<?php

declare(strict_types=1);

namespace Phpad;

/**
 * Checks that bytes are a well-formed Yjs update (format v1, as Y.encodeStateAsUpdate() and the editor
 * produce), without applying it. The server stores updates as they are and every browser applies them,
 * so a broken one would break the pad for everyone who opens it later: a cut-off update makes loading
 * fail, and a huge count makes Yjs's decoder (which reads zeros past the end instead of failing) loop for
 * billions of steps and hang the tab. Every length and count here must fit into the bytes that are left.
 *
 * The layout follows Yjs 13 (src/utils/encoding.js, src/structs, lib0 decoding): structs grouped by
 * client, then the delete set. Whether the update makes sense for the document (it may refer to items
 * the pad does not have yet) is Yjs's business: it keeps such updates pending.
 */
final class YjsUpdate
{
    private const int MAX_DEPTH = 100;  // nesting of "any" values (objects in arrays in objects ...)

    private int $pos = 0;
    private readonly int $end;

    private function __construct(
        private readonly string $bytes,
    ) {
        $this->end = strlen($bytes);
    }

    /**
     * @throws \InvalidArgumentException with what is wrong
     */
    public static function check(string $bytes): void
    {
        $r = new self($bytes);
        $r->structs();
        $r->deleteSet();
        if ($r->pos !== $r->end) {
            throw new \InvalidArgumentException('unexpected bytes after the update');
        }
    }

    /**
     * An awareness update (cursors, names): for each client its id, clock and state as JSON.
     *
     * @throws \InvalidArgumentException
     */
    public static function checkAwareness(string $bytes): void
    {
        $r = new self($bytes);
        $clients = $r->count(3);
        for ($i = 0; $i < $clients; $i++) {
            $r->uint();
            $r->uint();
            $r->json();
        }
        if ($r->pos !== $r->end) {
            throw new \InvalidArgumentException('unexpected bytes after the awareness update');
        }
    }

    private function structs(): void
    {
        $clients = $this->count(3);  // each: struct count, client, clock
        for ($c = 0; $c < $clients; $c++) {
            $structs = $this->count(1);
            $this->uint();  // client
            $this->uint();  // clock
            for ($s = 0; $s < $structs; $s++) {
                $this->struct();
            }
        }
    }

    private function struct(): void
    {
        $info = $this->byte();
        $ref = $info & 0b11111;
        if ($ref === 0 || $ref === 10) {  // GC, Skip
            $this->uint();
            return;
        }
        if ($info & 0x80) {  // origin
            $this->uint();
            $this->uint();
        }
        if ($info & 0x40) {  // right origin
            $this->uint();
            $this->uint();
        }
        if (($info & 0xC0) === 0) {  // no origin to take the parent from
            if ($this->uint() === 1) {
                $this->string();  // a root type's name
            } else {
                $this->uint();  // the parent item's id
                $this->uint();
            }
            if ($info & 0x20) {
                $this->string();  // key in a map
            }
        }
        match ($ref) {
            1 => $this->uint(),  // deleted: length
            2 => $this->repeat(fn() => $this->json(allowUndefined: true)),  // JSON values
            3 => $this->buffer(),  // binary
            4 => $this->string(),  // text
            5 => $this->json(),  // embed
            6 => $this->format(),
            7 => $this->type(),
            8 => $this->repeat(fn() => $this->any(0)),  // any values
            9 => $this->subdocument(),
            default => throw new \InvalidArgumentException("unknown content type $ref"),
        };
    }

    /**
     * Text formatting: attribute name, then its value as JSON.
     */
    private function format(): void
    {
        $this->string();
        $this->json();
    }

    /**
     * A subdocument: its guid, then its options.
     */
    private function subdocument(): void
    {
        $this->string();
        $this->any(0);
    }

    private function type(): void
    {
        $type = $this->uint();
        if ($type > 6) {
            throw new \InvalidArgumentException("unknown shared type $type");
        }
        if ($type === 3 || $type === 5) {  // XmlElement, XmlHook: their name
            $this->string();
        }
    }

    private function deleteSet(): void
    {
        $clients = $this->count(2);  // each: client, range count
        for ($c = 0; $c < $clients; $c++) {
            $this->uint();
            $ranges = $this->count(2);  // each: clock, length
            for ($d = 0; $d < $ranges; $d++) {
                $this->uint();
                $this->uint();
            }
        }
    }

    /**
     * lib0's writeAny: a type byte, then the value.
     */
    private function any(int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \InvalidArgumentException('values nested too deeply');
        }
        $type = $this->byte();
        match ($type) {
            127, 126, 121, 120 => null,  // undefined, null, false, true
            125 => $this->int(),
            124 => $this->take(4),  // float32
            123, 122 => $this->take(8),  // float64, bigint64
            119 => $this->string(),
            118 => $this->repeat(function () use ($depth): void {  // object
                $this->string();
                $this->any($depth + 1);
            }, 2),
            117 => $this->repeat(fn() => $this->any($depth + 1)),  // array
            116 => $this->buffer(),
            default => throw new \InvalidArgumentException("unknown value type $type"),
        };
    }

    /**
     * A count, then that many items of at least $minBytes each.
     */
    private function repeat(callable $item, int $minBytes = 1): void
    {
        $n = $this->count($minBytes);
        for ($i = 0; $i < $n; $i++) {
            $item();
        }
    }

    /**
     * A count of things that take at least $minBytes each: it cannot exceed what is left.
     */
    private function count(int $minBytes): int
    {
        $n = $this->uint();
        if ($n * $minBytes > $this->end - $this->pos) {
            throw new \InvalidArgumentException('a count larger than the update');
        }
        return $n;
    }

    private function json(bool $allowUndefined = false): void
    {
        $s = $this->string();
        if ($allowUndefined && $s === 'undefined') {
            return;
        }
        try {
            json_decode($s, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('invalid JSON in the update');
        }
    }

    private function string(): string
    {
        $s = $this->buffer();
        if (!mb_check_encoding($s, 'UTF-8')) {
            throw new \InvalidArgumentException('invalid UTF-8 in the update');
        }
        return $s;
    }

    private function buffer(): string
    {
        return $this->take($this->uint());
    }

    private function take(int $n): string
    {
        if ($n > $this->end - $this->pos) {
            throw new \InvalidArgumentException('the update ends too early');
        }
        $s = substr($this->bytes, $this->pos, $n);
        $this->pos += $n;
        return $s;
    }

    private function byte(): int
    {
        if ($this->pos >= $this->end) {
            throw new \InvalidArgumentException('the update ends too early');
        }
        return ord($this->bytes[$this->pos++]);
    }

    /**
     * lib0's varUint: 7 bits per byte, least significant first, the high bit set on every byte but the
     * last. Up to JavaScript's largest safe integer, 2^53 - 1: eight bytes, the eighth with only 4 bits
     * (49 to 52). lib0 checks the range only before reading another byte, so a larger number in the last
     * byte would lose precision silently, and a client id or clock would point at the wrong item.
     * Overlong forms (a last byte of 0 after others) are refused: lib0 never writes them.
     */
    private function uint(): int
    {
        $n = 0;
        for ($shift = 0;; $shift += 7) {
            $b = $this->byte();
            if ($shift === 49 && $b > 0xF) {
                throw new \InvalidArgumentException('a number outside the safe integer range');
            }
            $n |= ($b & 0x7F) << $shift;
            if ($b < 0x80) {
                if ($b === 0 && $shift > 0) {
                    throw new \InvalidArgumentException('a number in an overlong encoding');
                }
                return $n;
            }
        }
    }

    /**
     * lib0's varInt: like varUint, but the first byte has the sign (0x40) and 6 bits of value. Up to
     * ±(2^53 - 1): eight bytes, the eighth with only 5 bits (48 to 52). Overlong forms are refused; a negative
     * zero (0x40) is not one, lib0 writes -0 like that.
     */
    private function int(): void
    {
        $b = $this->byte();
        for ($shift = 6; $b & 0x80; $shift += 7) {
            $b = $this->byte();
            if ($shift === 48 && $b > 0x1F) {
                throw new \InvalidArgumentException('a number outside the safe integer range');
            }
            if ($b === 0) {
                throw new \InvalidArgumentException('a number in an overlong encoding');
            }
        }
    }
}
