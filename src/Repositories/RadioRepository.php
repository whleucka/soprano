<?php

declare(strict_types=1);

namespace App\Repositories;

use Hydra\Database\Contracts\ConnectionInterface;

/**
 * Internet radio: the curated stations, and which of them each listener likes.
 */
final class RadioRepository
{
    private const COLUMNS = 'rs.id, rs.hash, rs.name, rs.cover, rs.country, rs.province, rs.city';

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * Every station, by country, then province, city and name; those with
     * no country last.
     *
     * @return list<array{id: int, hash: string, name: string, cover: ?string, country: ?string, location: string, liked: bool}>
     */
    public function all(int $userId): array
    {
        return $this->map($this->db->select(
            'SELECT ' . self::COLUMNS . ', CASE WHEN l.user_id IS NULL THEN 0 ELSE 1 END AS liked
             FROM radio_stations rs LEFT JOIN radio_station_likes l ON l.radio_station_id = rs.id AND l.user_id = ?
             ORDER BY CASE WHEN rs.country IS NULL THEN 1 ELSE 0 END, rs.country, rs.province, rs.city, rs.name',
            [$userId],
        ));
    }

    /**
     * The stations someone likes, the latest liked first.
     *
     * @return list<array{id: int, hash: string, name: string, cover: ?string, country: ?string, location: string, liked: bool}>
     */
    public function liked(int $userId, int $limit = 50): array
    {
        return $this->map($this->db->select(
            'SELECT ' . self::COLUMNS . ', 1 AS liked
             FROM radio_stations rs JOIN radio_station_likes l ON l.radio_station_id = rs.id
             WHERE l.user_id = ? ORDER BY l.created_at DESC, rs.name LIMIT ' . max(1, $limit),
            [$userId],
        ));
    }

    public function idOf(string $hash): ?int
    {
        $row = $this->db->selectOne('SELECT id FROM radio_stations WHERE hash = ?', [$hash]);

        return $row === null ? null : (int) $row['id'];
    }

    /** Likes it, or stops liking it; returns whether it is liked now. */
    public function toggleLike(int $userId, int $stationId): bool
    {
        return $this->db->transaction(function () use ($userId, $stationId): bool {
            $removed = $this->db->execute('DELETE FROM radio_station_likes WHERE user_id = ? AND radio_station_id = ?', [$userId, $stationId]);

            if ($removed > 0) {
                return false;
            }

            $this->db->execute('INSERT INTO radio_station_likes (user_id, radio_station_id) VALUES (?, ?)', [$userId, $stationId]);

            return true;
        });
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{id: int, hash: string, name: string, cover: ?string, country: ?string, location: string, liked: bool}>
     */
    private function map(array $rows): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'hash' => (string) $row['hash'],
            'name' => (string) $row['name'],
            'cover' => $row['cover'] === null || $row['cover'] === '' ? null : (string) $row['cover'],
            'country' => $row['country'] === null || $row['country'] === '' ? null : (string) $row['country'],
            'location' => implode(', ', array_filter([$row['city'] ?? null, $row['province'] ?? null], static fn (mixed $v): bool => $v !== null && $v !== '')),
            'liked' => (bool) $row['liked'],
        ], $rows);
    }
}
