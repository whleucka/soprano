<?php

declare(strict_types=1);

namespace App\Repositories;

use Hydra\Database\Placeholders;
use Hydra\Database\Contracts\ConnectionInterface;

/**
 * Where each listener is in each podcast episode, for resuming and for
 * "Continue listening".
 *
 * A row is made when an episode starts (touch), with enough of the episode
 * to show it without asking ListenNotes again. The player's position reports
 * only update a row, never make one, so an episode dismissed while it plays
 * stays dismissed. A position near the end means finished, and the row goes.
 */
final class PodcastProgressRepository
{
    /** Shorter than this is a listener sampling the episode, not progress to show. */
    public const SHOWN_FROM_MS = 30_000;

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * An episode is starting: its row is made or refreshed, and the answer
     * is where to resume, 0 for the start, or for an episode finished before.
     *
     * @param array{id: string, podcast_hash: string, podcast_title: string, title: string, image: ?string, duration_sec: ?int} $episode
     */
    public function touch(int $userId, array $episode): int
    {
        $row = $this->find($userId, $episode['id']);
        $values = [
            mb_substr($episode['podcast_title'], 0, 255),
            mb_substr($episode['title'], 0, 255),
            $episode['image'] === null || $episode['image'] === '' ? null : mb_substr($episode['image'], 0, 1024),
        ];

        if ($row === null) {
            $this->db->execute(
                'INSERT INTO podcast_progress (user_id, episode_id, podcast_hash, podcast_title, episode_title, image, duration_sec, position_ms)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0)',
                [$userId, $episode['id'], $episode['podcast_hash'], ...$values, $episode['duration_sec'] ?: null],
            );

            return 0;
        }

        $resume = self::finished($row['position_ms'], $row['duration_sec']) ? 0 : $row['position_ms'];

        // Titles and artwork change upstream; updated_at moving puts the
        // episode first in Continue listening.
        $this->db->execute(
            'UPDATE podcast_progress SET podcast_title = ?, episode_title = ?, image = ?, position_ms = ?, updated_at = CURRENT_TIMESTAMP
             WHERE user_id = ? AND episode_id = ?',
            [...$values, $resume, $userId, $episode['id']],
        );

        return $resume;
    }

    /**
     * The player's report of where it is. Ignored for an episode with no row
     * (never started here, or dismissed); a finished episode's row goes.
     */
    public function save(int $userId, string $episodeId, int $positionMs, ?int $durationMs): void
    {
        $row = $this->find($userId, $episodeId);

        if ($row === null) {
            return;
        }

        $durationSec = $durationMs !== null && $durationMs > 0 ? (int) round($durationMs / 1000) : $row['duration_sec'];

        if (self::finished($positionMs, $durationSec)) {
            $this->dismiss($userId, $episodeId);

            return;
        }

        $this->db->execute(
            'UPDATE podcast_progress SET position_ms = ?, duration_sec = ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ? AND episode_id = ?',
            [max(0, $positionMs), $durationSec ?: null, $userId, $episodeId],
        );
    }

    public function dismiss(int $userId, string $episodeId): void
    {
        $this->db->execute('DELETE FROM podcast_progress WHERE user_id = ? AND episode_id = ?', [$userId, $episodeId]);
    }

    /**
     * Episodes partway through, latest first.
     *
     * @return list<array{episode_id: string, podcast_hash: string, podcast_title: string, episode_title: string, image: ?string, duration_sec: ?int, position_ms: int}>
     */
    public function inProgress(int $userId, int $limit = 12): array
    {
        $rows = $this->db->select(
            'SELECT episode_id, podcast_hash, podcast_title, episode_title, image, duration_sec, position_ms
             FROM podcast_progress WHERE user_id = ? AND position_ms >= ?
             ORDER BY updated_at DESC, episode_id LIMIT ' . max(1, $limit),
            [$userId, self::SHOWN_FROM_MS],
        );

        return array_map(static fn (array $row): array => [
            'episode_id' => (string) $row['episode_id'],
            'podcast_hash' => (string) $row['podcast_hash'],
            'podcast_title' => (string) $row['podcast_title'],
            'episode_title' => (string) $row['episode_title'],
            'image' => $row['image'] === null ? null : (string) $row['image'],
            'duration_sec' => $row['duration_sec'] === null ? null : (int) $row['duration_sec'],
            'position_ms' => (int) $row['position_ms'],
        ], $rows);
    }

    /**
     * Within the last 30 seconds, or the last 5%, whichever is longer: the
     * outro and the ads after it. An unknown length is never finished.
     */
    public static function finished(int $positionMs, ?int $durationSec): bool
    {
        if ($durationSec === null || $durationSec <= 0) {
            return false;
        }

        return $durationSec - $positionMs / 1000 <= max(30, $durationSec * 0.05);
    }

    /** @return array{position_ms: int, duration_sec: ?int}|null */
    private function find(int $userId, string $episodeId): ?array
    {
        $row = $this->db->selectOne('SELECT position_ms, duration_sec FROM podcast_progress WHERE user_id = ? AND episode_id = ?', [$userId, $episodeId]);

        return $row === null ? null : [
            'position_ms' => (int) $row['position_ms'],
            'duration_sec' => $row['duration_sec'] === null ? null : (int) $row['duration_sec'],
        ];
    }

    /**
     * Where someone is in each of these episodes, for an episode list.
     *
     * @param list<string> $episodeIds
     * @return array<string, array{position_ms: int, duration_sec: ?int}>
     */
    public function positions(int $userId, array $episodeIds): array
    {
        if ($episodeIds === []) {
            return [];
        }

        $in = Placeholders::list($episodeIds);
        $rows = $this->db->select(
            "SELECT episode_id, position_ms, duration_sec FROM podcast_progress WHERE user_id = ? AND position_ms > 0 AND episode_id IN ({$in})",
            [$userId, ...$episodeIds],
        );

        $out = [];

        foreach ($rows as $row) {
            $out[(string) $row['episode_id']] = [
                'position_ms' => (int) $row['position_ms'],
                'duration_sec' => $row['duration_sec'] === null ? null : (int) $row['duration_sec'],
            ];
        }

        return $out;
    }
}
