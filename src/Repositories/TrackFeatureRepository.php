<?php

declare(strict_types=1);

namespace App\Repositories;

use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\Placeholders;

/**
 * The track_features table, where a row means "analysed": a row with error
 * set and every feature null is a file Essentia could not decode, and is not
 * tried again.
 */
final class TrackFeatureRepository
{
    private const FEATURES = ['bpm', 'danceability', 'energy', 'avg_loudness_db', 'dyn_complexity', 'key_root', 'key_scale', 'key_strength', 'zcr'];

    public function __construct(private readonly ConnectionInterface $db) {}

    public function analysed(int $trackId): bool
    {
        return $this->db->selectOne('SELECT 1 AS analysed FROM track_features WHERE track_id = ?', [$trackId]) !== null;
    }

    /**
     * Written once per track, from the extractor's JSON. A second record for
     * the same track (two analyses queued for it) leaves the first.
     *
     * @param array<string, mixed> $data
     */
    public function record(int $trackId, array $data): void
    {
        if ($this->analysed($trackId)) {
            return;
        }

        $error = isset($data['error']) ? substr((string) $data['error'], 0, 255) : null;
        $values = array_map(
            static fn (string $feature): mixed => $error === null && is_scalar($data[$feature] ?? null) ? $data[$feature] : null,
            self::FEATURES,
        );

        $this->db->execute(
            'INSERT INTO track_features (track_id, ' . implode(', ', self::FEATURES) . ', extractor, error)
             VALUES (?, ' . Placeholders::list(self::FEATURES) . ', ?, ?)',
            [$trackId, ...$values, substr((string) ($data['extractor'] ?? 'unknown'), 0, 32), $error],
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $trackId): ?array
    {
        return $this->db->selectOne('SELECT * FROM track_features WHERE track_id = ?', [$trackId]);
    }

    /**
     * Tracks never analysed, oldest first.
     *
     * @return list<int>
     */
    public function missing(int $limit): array
    {
        $rows = $this->db->select(
            'SELECT t.id FROM tracks t LEFT JOIN track_features f ON f.track_id = t.id
             WHERE f.track_id IS NULL ORDER BY t.id LIMIT ' . max(1, $limit),
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }
}
