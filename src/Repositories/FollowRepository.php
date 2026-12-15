<?php

declare(strict_types=1);

namespace App\Repositories;

use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\Placeholders;

/**
 * Who follows whom. One-way and without approval (specs/people.md): a
 * follow is one row, written by the follower alone.
 */
final class FollowRepository
{
    /** A list of people on a profile: more than a household, fewer than a page can hold. */
    public const LIST = 200;

    public function __construct(private readonly ConnectionInterface $db) {}

    /** Following someone already followed changes nothing; nobody follows themselves. */
    public function follow(int $followerId, int $followedId): void
    {
        if ($followerId === $followedId || $this->isFollowing($followerId, $followedId)) {
            return;
        }

        $this->db->execute('INSERT INTO follows (follower_id, followed_id) VALUES (?, ?)', [$followerId, $followedId]);
    }

    public function unfollow(int $followerId, int $followedId): void
    {
        $this->db->execute('DELETE FROM follows WHERE follower_id = ? AND followed_id = ?', [$followerId, $followedId]);
    }

    public function isFollowing(int $followerId, int $followedId): bool
    {
        return $this->db->selectOne('SELECT 1 AS yes FROM follows WHERE follower_id = ? AND followed_id = ?', [$followerId, $followedId]) !== null;
    }

    /** @return array{followers: int, following: int} */
    public function counts(int $userId): array
    {
        $row = $this->db->selectOne(
            'SELECT (SELECT COUNT(*) FROM follows WHERE followed_id = ?) AS followers,
                    (SELECT COUNT(*) FROM follows WHERE follower_id = ?) AS following',
            [$userId, $userId],
        ) ?? [];

        return ['followers' => (int) ($row['followers'] ?? 0), 'following' => (int) ($row['following'] ?? 0)];
    }

    /**
     * Who follows $userId, newest first.
     *
     * @return list<int> user ids
     */
    public function followers(int $userId): array
    {
        return $this->ids('SELECT follower_id AS id FROM follows WHERE followed_id = ? ORDER BY created_at DESC, follower_id LIMIT ' . self::LIST, $userId);
    }

    /**
     * Whom $userId follows, newest first.
     *
     * @return list<int> user ids
     */
    public function following(int $userId): array
    {
        return $this->ids('SELECT followed_id AS id FROM follows WHERE follower_id = ? ORDER BY created_at DESC, followed_id LIMIT ' . self::LIST, $userId);
    }

    /**
     * Which of $ids $followerId follows: a list of people draws its buttons from this.
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    public function followedAmong(int $followerId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $in = Placeholders::list($ids);
        $rows = $this->db->select("SELECT followed_id FROM follows WHERE follower_id = ? AND followed_id IN ({$in})", [$followerId, ...$ids]);

        return array_fill_keys(array_map(static fn (array $row): int => (int) $row['followed_id'], $rows), true);
    }

    /** @return list<int> */
    private function ids(string $sql, int $userId): array
    {
        return array_map(static fn (array $row): int => (int) $row['id'], $this->db->select($sql, [$userId]));
    }
}
