<?php

declare(strict_types=1);

namespace App\Repositories;

use Hydra\Database\Contracts\ConnectionInterface;

/**
 * The home page's sections: what was added, played and liked. Each answers
 * ids (and a count where the section shows one); the page asks
 * TrackRepository::rows() for what to print, so every list looks the same.
 *
 * The play counts group track_plays on its own first and only then meet the
 * other tables, as Echo learned to: joining first carries every play of the
 * history through the joins to keep fifty.
 *
 * Times are compared as 'Y-m-d H:i:s' strings in UTC, the shape
 * CURRENT_TIMESTAMP writes.
 */
final class ListeningRepository
{
    /** A play that counts: closed, and not a skip. One still open, or left with no position, does not. */
    private const COUNTS = '(skipped = 0 OR (skipped IS NULL AND ms_played IS NOT NULL))';

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * The newest albums.
     *
     * @return list<array{hash: string, title: string, year: ?int, cover: ?string, artist: string}>
     */
    public function recentlyAdded(int $limit): array
    {
        $rows = $this->db->select(
            'SELECT al.hash, al.title, al.year, al.cover, ar.name AS artist
             FROM albums al JOIN artists ar ON ar.id = al.artist_id
             ORDER BY al.id DESC LIMIT ?',
            [$limit],
        );

        return array_map(static fn (array $row): array => [
            'hash' => (string) $row['hash'],
            'title' => (string) $row['title'],
            'year' => $row['year'] === null ? null : (int) $row['year'],
            'cover' => $row['cover'] === null ? null : (string) $row['cover'],
            'artist' => (string) $row['artist'],
        ], $rows);
    }

    /**
     * A listener's own listening since $since, newest first, one track per
     * row at its latest play. Skips count here: a track someone moved on
     * from was still played.
     *
     * @return list<int> track ids
     */
    public function recentlyPlayed(int $userId, string $since, int $limit): array
    {
        $rows = $this->db->select(
            'SELECT track_id, MAX(id) AS last_play
             FROM track_plays WHERE user_id = ? AND created_at > ?
             GROUP BY track_id ORDER BY last_play DESC LIMIT ?',
            [$userId, $since, $limit],
        );

        return array_map(static fn (array $row): int => (int) $row['track_id'], $rows);
    }

    /**
     * Everyone else's listening since $since, newest first, one row per track
     * with its latest play and who played it: the household, as one listener
     * sees it. A play whose account was deleted is somebody else's, with no
     * name. Skips count, as in recentlyPlayed().
     *
     * @return list<array{track_id: int, username: ?string, played_at: string}>
     */
    public function othersPlayed(int $userId, string $since, int $limit): array
    {
        $rows = $this->db->select(
            'SELECT g.track_id, u.username, lp.created_at
             FROM (SELECT track_id, MAX(id) AS last_play
                   FROM track_plays WHERE created_at > ? AND (user_id IS NULL OR user_id <> ?)
                   GROUP BY track_id ORDER BY last_play DESC LIMIT ?) g
             JOIN track_plays lp ON lp.id = g.last_play
             LEFT JOIN users u ON u.id = lp.user_id
             ORDER BY g.last_play DESC',
            [$since, $userId, $limit],
        );

        return array_map(static fn (array $row): array => [
            'track_id' => (int) $row['track_id'],
            'username' => $row['username'] === null ? null : (string) $row['username'],
            'played_at' => (string) $row['created_at'],
        ], $rows);
    }

    /**
     * A listener's most played tracks, all time or since $since.
     *
     * @return array<int, int> track id => plays, most played first
     */
    public function topPlayed(int $userId, ?string $since, int $limit): array
    {
        $rows = $this->db->select(
            'SELECT track_id, COUNT(*) AS plays, MAX(id) AS last_play
             FROM track_plays
             WHERE user_id = ? AND ' . self::COUNTS . ($since === null ? '' : ' AND created_at > ?') . '
             GROUP BY track_id
             ORDER BY plays DESC, last_play DESC
             LIMIT ?',
            $since === null ? [$userId, $limit] : [$userId, $since, $limit],
        );

        return self::counts($rows);
    }

    /**
     * Tracks a listener has played through three times or more and not
     * touched since $before. A skip is a touch: a track passed over last week
     * was not forgotten, so it waits until the skip is old too.
     *
     * @return array<int, int> track id => plays
     */
    public function rediscover(int $userId, string $before, int $limit): array
    {
        $rows = $this->db->select(
            'SELECT track_id, SUM(CASE WHEN ' . self::COUNTS . ' THEN 1 ELSE 0 END) AS plays, MAX(id) AS last_play
             FROM track_plays
             WHERE user_id = ?
             GROUP BY track_id
             HAVING SUM(CASE WHEN ' . self::COUNTS . ' THEN 1 ELSE 0 END) >= 3 AND MAX(created_at) < ?
             ORDER BY plays DESC, last_play DESC
             LIMIT ?',
            [$userId, $before, $limit],
        );

        return self::counts($rows);
    }

    /**
     * A listener's likes, newest first.
     *
     * @return list<int>
     */
    public function recentlyLiked(int $userId, int $limit): array
    {
        $rows = $this->db->select(
            'SELECT track_id FROM track_likes WHERE user_id = ? ORDER BY created_at DESC, track_id DESC LIMIT ?',
            [$userId, $limit],
        );

        return array_map(static fn (array $row): int => (int) $row['track_id'], $rows);
    }

    public function likedCount(int $userId): int
    {
        $row = $this->db->selectOne('SELECT COUNT(*) AS n FROM track_likes WHERE user_id = ?', [$userId]);

        return (int) ($row['n'] ?? 0);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, int>
     */
    private static function counts(array $rows): array
    {
        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['track_id']] = (int) $row['plays'];
        }

        return $counts;
    }
}
