<?php

declare(strict_types=1);

namespace Phpad;

use PDO;

/**
 * A running presentation of a pad. Only the browser holding the control token may change slides.
 * There is no server process watching it: a presentation without a heartbeat for TIMEOUT seconds counts as ended.
 */
final readonly class Presentations
{
    public const int TIMEOUT = 30;

    public function __construct(
        private PDO $db
    ) {}

    /**
     * @return array{id: string, token: string}
     */
    public function start(string $padId, int $now): array
    {
        $id = Http::randomId(16);
        $token = Http::randomId(24);
        $this
            ->db
            ->prepare('INSERT INTO presentations (id, pad_id, control_hash, slide, heartbeat_at, created_at) VALUES (?, ?, ?, 0, ?, ?)')
            ->execute([$id, $padId, hash('sha256', $token), $now, $now]);
        return ['id' => $id, 'token' => $token];
    }

    /**
     * @return array{pad_id: string, slide: int, ended: bool}|null
     */
    public function get(string $id, int $now): ?array
    {
        if (!preg_match(PadStore::ID_PATTERN, $id)) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT pad_id, slide, heartbeat_at, ended_at FROM presentations WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        return [
            'pad_id' => $row['pad_id'],
            'slide' => (int) $row['slide'],
            'ended' => $row['ended_at'] !== null || (int) $row['heartbeat_at'] < $now - self::TIMEOUT,
        ];
    }

    /**
     * Checks the control token and that the presentation is still running; throws otherwise.
     */
    public function control(string $id, mixed $token, int $now): void
    {
        $stmt = $this->db->prepare('SELECT control_hash, heartbeat_at, ended_at FROM presentations WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false || !is_string($token) || !hash_equals($row['control_hash'], hash('sha256', $token))) {
            throw new HttpError(403, 'Not the presenter');
        }
        if ($row['ended_at'] !== null || (int) $row['heartbeat_at'] < $now - self::TIMEOUT) {
            throw new HttpError(410, 'Presentation has ended');
        }
    }

    public function setSlide(string $id, int $slide, int $now): void
    {
        $this->db->prepare('UPDATE presentations SET slide = ?, heartbeat_at = ? WHERE id = ?')->execute([$slide, $now, $id]);
    }

    public function heartbeat(string $id, int $now): void
    {
        $this->db->prepare('UPDATE presentations SET heartbeat_at = ? WHERE id = ?')->execute([$now, $id]);
    }

    public function end(string $id, int $now): void
    {
        $this->db->prepare('UPDATE presentations SET ended_at = ? WHERE id = ? AND ended_at IS NULL')->execute([$now, $id]);
    }

    /**
     * Removes presentations that ended (explicitly or by timeout) more than a day ago.
     */
    public function purge(int $now): void
    {
        // bound as integer: COALESCE() has no column affinity, so a string parameter would compare as text
        $stmt = $this->db->prepare('DELETE FROM presentations WHERE COALESCE(ended_at, heartbeat_at) < ?');
        $stmt->bindValue(1, $now - 86400, PDO::PARAM_INT);
        $stmt->execute();
    }
}
