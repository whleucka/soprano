<?php

declare(strict_types=1);

namespace App\Repositories;

use Hydra\Database\Contracts\ConnectionInterface;

/**
 * Internet radio: the curated stations, and which of them each listener likes.
 */
final class RadioRepository
{
    private const COLUMNS = 'rs.id, rs.hash, rs.name, rs.image, rs.country, rs.province, rs.city';

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * Stations whose name, city or province has $query in it, for search: a
     * name match before a place match, then by name.
     *
     * @return list<array{id: int, hash: string, name: string, cover: ?string, country: ?string, location: string, liked: bool}>
     */
    public function search(int $userId, string $query, int $limit): array
    {
        $like = Like::contains($query);

        return $this->map($this->db->select(
            'SELECT ' . self::COLUMNS . ', CASE WHEN l.user_id IS NULL THEN 0 ELSE 1 END AS liked
             FROM radio_stations rs LEFT JOIN radio_station_likes l ON l.radio_station_id = rs.id AND l.user_id = ?
             WHERE ' . Like::condition('rs.name') . ' OR ' . Like::condition('rs.city') . ' OR ' . Like::condition('rs.province') . '
             ORDER BY ' . Like::rank('rs.name') . ', CASE WHEN ' . Like::condition('rs.name') . ' THEN 0 ELSE 1 END, rs.name, rs.city
             LIMIT ' . max(1, $limit),
            [$userId, $like, $like, $like, ...Like::rankParams($query), $like],
        ));
    }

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

    /**
     * One station, with its stream, for the player.
     *
     * @return array{id: int, hash: string, name: string, cover: ?string, country: ?string, location: string, liked: bool, src: string}|null
     */
    public function find(string $hash, int $userId): ?array
    {
        $row = $this->db->selectOne(
            'SELECT ' . self::COLUMNS . ', rs.src, CASE WHEN l.user_id IS NULL THEN 0 ELSE 1 END AS liked
             FROM radio_stations rs LEFT JOIN radio_station_likes l ON l.radio_station_id = rs.id AND l.user_id = ?
             WHERE rs.hash = ?',
            [$userId, $hash],
        );

        return $row === null ? null : [...$this->map([$row])[0], 'src' => (string) $row['src']];
    }

    public function idOf(string $hash): ?int
    {
        $row = $this->db->selectOne('SELECT id FROM radio_stations WHERE hash = ?', [$hash]);

        return $row === null ? null : (int) $row['id'];
    }

    /**
     * Stations with a cover address whose picture has not been tried yet.
     *
     * @return list<int>
     */
    public function withoutImage(int $limit): array
    {
        $rows = $this->db->select(
            "SELECT id FROM radio_stations WHERE cover IS NOT NULL AND cover <> '' AND image IS NULL AND image_checked_at IS NULL
             ORDER BY id LIMIT " . max(1, $limit),
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * What a cover fetch needs to know about a station.
     *
     * @return array{cover: ?string, image: ?string, checked: bool}|null
     */
    public function coverOf(int $id): ?array
    {
        $row = $this->db->selectOne('SELECT cover, image, image_checked_at FROM radio_stations WHERE id = ?', [$id]);

        return $row === null ? null : [
            'cover' => $row['cover'] === null || $row['cover'] === '' ? null : (string) $row['cover'],
            'image' => $row['image'] === null ? null : (string) $row['image'],
            'checked' => $row['image_checked_at'] !== null,
        ];
    }

    /** The fetch was tried: $image is the stored copy's key, or null for none to be had. */
    public function recordImage(int $id, ?string $image): void
    {
        $this->db->execute('UPDATE radio_stations SET image = ?, image_checked_at = CURRENT_TIMESTAMP WHERE id = ?', [$image, $id]);
    }

    /** A cover fetch got no usable answer; returns how many times that has happened now. */
    public function recordCoverFailure(int $id): int
    {
        $this->db->execute('UPDATE radio_stations SET image_failures = image_failures + 1 WHERE id = ?', [$id]);
        $row = $this->db->selectOne('SELECT image_failures FROM radio_stations WHERE id = ?', [$id]);

        return $row === null ? 0 : (int) $row['image_failures'];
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
            // Our copy on the public disk; the station's own address is never shown.
            'cover' => $row['image'] === null || $row['image'] === '' ? null : (string) $row['image'],
            'country' => $row['country'] === null || $row['country'] === '' ? null : (string) $row['country'],
            'location' => implode(', ', array_filter([$row['city'] ?? null, $row['province'] ?? null], static fn (mixed $v): bool => $v !== null && $v !== '')),
            'liked' => (bool) $row['liked'],
        ], $rows);
    }
}
