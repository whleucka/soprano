<?php

declare(strict_types=1);

namespace App\Repositories;

use Hydra\Database\Contracts\ConnectionInterface;

/**
 * The track_plays table: one row per play, opened when it starts and closed
 * with how far it got.
 *
 * Echo closed "the latest play of this track by this listener", which picked
 * the wrong row when the same track was playing in two tabs. Here the player
 * is handed the play's id when it starts and closes that one.
 */
final class TrackPlayRepository
{
    /** Below this share of the track, a play the listener moved on from is a skip. */
    public const SKIP_BELOW = 0.8;

    /** A position past a day is a client clock gone wrong, not a play. */
    private const MAX_MS = 86_400_000;

    public function __construct(private readonly ConnectionInterface $db) {}

    public function start(int $trackId, int $userId, ?string $source): int
    {
        $this->db->execute(
            'INSERT INTO track_plays (track_id, user_id, source) VALUES (?, ?, ?)',
            [$trackId, $userId, $source],
        );

        return (int) $this->db->lastInsertId();
    }

    /**
     * Records how far the play got. A natural end is never a skip; a move to
     * another track is, under 80% of the track (its length, else the
     * duration the player reported, else unknown). The position only grows,
     * so a play reported at pagehide and then finished on return becomes a
     * completed play.
     *
     * False when there is no such play of this listener's.
     */
    public function finish(int $playId, int $userId, int $positionMs, ?int $durationMs, bool $ended): bool
    {
        $row = $this->db->selectOne(
            'SELECT p.ms_played, t.length_ms FROM track_plays p JOIN tracks t ON t.id = p.track_id
             WHERE p.id = ? AND p.user_id = ?',
            [$playId, $userId],
        );

        if ($row === null) {
            return false;
        }

        $played = max((int) ($row['ms_played'] ?? 0), min(max(0, $positionMs), self::MAX_MS));
        $length = (int) ($row['length_ms'] ?? 0) ?: (int) $durationMs;
        $skipped = $ended ? 0 : ($length > 0 ? (int) ($played < $length * self::SKIP_BELOW) : null);

        $this->db->execute('UPDATE track_plays SET ms_played = ?, skipped = ? WHERE id = ?', [$played, $skipped, $playId]);

        return true;
    }

    /** @return array{track_id: int, user_id: ?int, ms_played: ?int, skipped: ?bool, source: ?string}|null */
    public function find(int $playId): ?array
    {
        $row = $this->db->selectOne('SELECT track_id, user_id, ms_played, skipped, source FROM track_plays WHERE id = ?', [$playId]);

        return $row === null ? null : [
            'track_id' => (int) $row['track_id'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'ms_played' => $row['ms_played'] === null ? null : (int) $row['ms_played'],
            'skipped' => $row['skipped'] === null ? null : (bool) $row['skipped'],
            'source' => $row['source'] === null ? null : (string) $row['source'],
        ];
    }
}
