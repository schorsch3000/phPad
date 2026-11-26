<?php

declare(strict_types=1);

namespace Phpad;

final class Http
{
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    /**
     * Request body, refused above $maxBytes.
     *
     * @param positive-int $maxBytes
     */
    public static function body(int $maxBytes): string
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > $maxBytes) {
            throw new HttpError(413, "Request body larger than $maxBytes bytes");
        }
        $body = (string) file_get_contents('php://input', length: $maxBytes + 1);
        if (strlen($body) > $maxBytes) {
            throw new HttpError(413, "Request body larger than $maxBytes bytes");
        }
        return $body;
    }

    /**
     * @param positive-int $maxBytes
     * @return array<mixed>
     */
    public static function jsonBody(int $maxBytes): array
    {
        try {
            $data = json_decode(self::body($maxBytes), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(400, 'Invalid JSON');
        }
        if (!is_array($data)) {
            throw new HttpError(400, 'Expected a JSON object');
        }
        return $data;
    }

    public static function base64(mixed $value, string $field): string
    {
        $bytes = is_string($value) ? base64_decode($value, true) : false;
        if ($bytes === false || $bytes === '') {
            throw new HttpError(400, "\"$field\" must be non-empty base64");
        }
        return $bytes;
    }

    /**
     * @param positive-int $bytes
     */
    public static function randomId(int $bytes = 16): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
