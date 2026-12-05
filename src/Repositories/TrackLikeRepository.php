<?php

declare(strict_types=1);

namespace App\Repositories;

use Hydra\Database\Contracts\ConnectionInterface;

/**
 * The track_likes table: a listener's hearts. An album or an artist is not
 * liked on its own; liking one likes its tracks, and its heart is full only
 * when every one of them is.
 */
final class TrackLikeRepository
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * Which of these tracks the listener likes.
     *
     * @param list<int> $trackIds
     * @return list<int>
     */
    public function liked(int $userId, array $trackIds): array
    {
        $liked = [];

        foreach (array_chunk(array_values(array_unique($trackIds)), 500) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            $rows = $this->db->select("SELECT track_id FROM track_likes WHERE user_id = ? AND track_id IN ({$in})", [$userId, ...$chunk]);

            foreach ($rows as $row) {
                $liked[] = (int) $row['track_id'];
            }
        }

        return $liked;
    }

    /**
     * True when there are tracks and the listener likes every one.
     *
     * @param list<int> $trackIds
     */
    public function allLiked(int $userId, array $trackIds): bool
    {
        $trackIds = array_values(array_unique($trackIds));

        return $trackIds !== [] && count($this->liked($userId, $trackIds)) === count($trackIds);
    }

    /**
     * The heart's click: likes every one of these tracks, or, when they are
     * all liked already, unlikes them all. A part-liked album fills up first,
     * so one more click is always what clears it. Returns whether they are
     * liked now.
     *
     * A like already there keeps its created_at, which is when it was liked:
     * "recently liked" orders by it.
     *
     * @param list<int> $trackIds
     */
    public function toggle(int $userId, array $trackIds): bool
    {
        $trackIds = array_values(array_unique($trackIds));

        if ($trackIds === []) {
            return false;
        }

        return $this->db->transaction(function () use ($userId, $trackIds): bool {
            $already = $this->liked($userId, $trackIds);

            if (count($already) === count($trackIds)) {
                foreach (array_chunk($trackIds, 500) as $chunk) {
                    $in = implode(', ', array_fill(0, count($chunk), '?'));
                    $this->db->execute("DELETE FROM track_likes WHERE user_id = ? AND track_id IN ({$in})", [$userId, ...$chunk]);
                }

                return false;
            }

            foreach (array_diff($trackIds, $already) as $trackId) {
                $this->db->execute('INSERT INTO track_likes (user_id, track_id) VALUES (?, ?)', [$userId, $trackId]);
            }

            return true;
        });
    }
}
