<?php

declare(strict_types=1);

namespace App\Repositories;

use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\Placeholders;

/**
 * Liked podcasts. A show lives at ListenNotes; liking it keeps a snapshot
 * here (podcasts), so the liked list and the home row draw without asking
 * the API, and still draw when it is off or out of quota.
 */
final class PodcastRepository
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * The shows someone likes, the latest liked first.
     *
     * @return list<array{hash: string, title: string, publisher: string, image: ?string, total_episodes: int}>
     */
    public function liked(int $userId, int $limit = 100): array
    {
        $rows = $this->db->select(
            'SELECT p.hash, p.title, p.publisher, p.image, p.thumbnail, p.total_episodes
             FROM podcasts p JOIN podcast_likes l ON l.podcast_id = p.id
             WHERE l.user_id = ? ORDER BY l.created_at DESC, p.title LIMIT ' . max(1, $limit),
            [$userId],
        );

        return array_map(self::map(...), $rows);
    }

    /**
     * Shows kept here (someone liked them) whose title or publisher has
     * $query in it: search's answer that never asks ListenNotes.
     *
     * @return list<array{hash: string, title: string, publisher: string, image: ?string, total_episodes: int}>
     */
    public function search(string $query, int $limit): array
    {
        $like = Like::contains($query);
        $rows = $this->db->select(
            'SELECT p.hash, p.title, p.publisher, p.image, p.thumbnail, p.total_episodes
             FROM podcasts p
             WHERE ' . Like::condition('p.title') . ' OR ' . Like::condition('p.publisher') . '
             ORDER BY ' . Like::rank('p.title') . ', p.title
             LIMIT ' . max(1, $limit),
            [$like, $like, ...Like::rankParams($query)],
        );

        return array_map(self::map(...), $rows);
    }

    /**
     * The snapshot of one show, liked by anyone; null when nobody has.
     *
     * @return array{hash: string, title: string, publisher: string, image: ?string, total_episodes: int}|null
     */
    public function snapshot(string $hash): ?array
    {
        $row = $this->db->selectOne('SELECT hash, title, publisher, image, thumbnail, total_episodes FROM podcasts WHERE hash = ?', [$hash]);

        return $row === null ? null : self::map($row);
    }

    /**
     * Which of these shows someone likes.
     *
     * @param list<string> $hashes
     * @return array<string, true>
     */
    public function likedAmong(int $userId, array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }

        $in = Placeholders::list($hashes);
        $rows = $this->db->select(
            "SELECT p.hash FROM podcasts p JOIN podcast_likes l ON l.podcast_id = p.id WHERE l.user_id = ? AND p.hash IN ({$in})",
            [$userId, ...$hashes],
        );

        return array_fill_keys(array_map(static fn (array $row): string => (string) $row['hash'], $rows), true);
    }

    /**
     * Likes the show or stops liking it; returns whether it is liked now.
     * Liking keeps (or refreshes) the snapshot; $show is null when the
     * snapshot is already here and ListenNotes was not asked.
     *
     * @param array{hash: string, title: string, publisher: string, description: string, image: ?string, total_episodes: int, listennotes_url: ?string}|null $show
     */
    public function toggleLike(int $userId, string $hash, ?array $show): bool
    {
        return $this->db->transaction(function () use ($userId, $hash, $show): bool {
            if ($show !== null) {
                $this->keep($show);
            }

            $id = $this->db->selectOne('SELECT id FROM podcasts WHERE hash = ?', [$hash])['id'] ?? null;

            if ($id === null) {
                return false;
            }

            if ($this->db->execute('DELETE FROM podcast_likes WHERE user_id = ? AND podcast_id = ?', [$userId, $id]) > 0) {
                return false;
            }

            $this->db->execute('INSERT INTO podcast_likes (user_id, podcast_id) VALUES (?, ?)', [$userId, $id]);

            return true;
        });
    }

    /** @param array{hash: string, title: string, publisher: string, description: string, image: ?string, total_episodes: int, listennotes_url: ?string} $show */
    private function keep(array $show): void
    {
        $values = [
            mb_substr($show['title'], 0, 255),
            $show['publisher'] === '' ? null : mb_substr($show['publisher'], 0, 255),
            $show['description'] === '' ? null : $show['description'],
            $show['image'],
            $show['image'],
            $show['total_episodes'],
            $show['listennotes_url'],
        ];

        $updated = $this->db->execute(
            'UPDATE podcasts SET title = ?, publisher = ?, description = ?, image = ?, thumbnail = ?, total_episodes = ?, listennotes_url = ? WHERE hash = ?',
            [...$values, $show['hash']],
        );

        if ($updated === 0 && $this->db->selectOne('SELECT 1 AS yes FROM podcasts WHERE hash = ?', [$show['hash']]) === null) {
            $this->db->execute(
                'INSERT INTO podcasts (title, publisher, description, image, thumbnail, total_episodes, listennotes_url, hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [...$values, $show['hash']],
            );
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{hash: string, title: string, publisher: string, image: ?string, total_episodes: int}
     */
    private static function map(array $row): array
    {
        $image = $row['thumbnail'] ?? $row['image'] ?? null;

        return [
            'hash' => (string) $row['hash'],
            'title' => (string) $row['title'],
            'publisher' => (string) ($row['publisher'] ?? ''),
            'image' => $image === null || $image === '' ? null : (string) $image,
            'total_episodes' => (int) ($row['total_episodes'] ?? 0),
        ];
    }
}
