<?php

declare(strict_types=1);

namespace App\Repositories;

use Hydra\Database\Contracts\ConnectionInterface;

/**
 * The track_lyrics table, where a row means "looked for": both texts null is
 * a miss that is not looked for again.
 */
final class TrackLyricsRepository
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function checked(int $trackId): bool
    {
        return $this->db->selectOne('SELECT 1 AS checked FROM track_lyrics WHERE track_id = ?', [$trackId]) !== null;
    }

    /**
     * Written once per track. A second record for the same track (two lookups
     * queued for it) is a duplicate key, and the first answer stands.
     */
    public function record(int $trackId, ?string $plain, ?string $synced): void
    {
        if ($this->checked($trackId)) {
            return;
        }

        $this->db->execute(
            'INSERT INTO track_lyrics (track_id, plain, synced) VALUES (?, ?, ?)',
            [$trackId, $plain, $synced],
        );
    }

    /** @return array{plain: ?string, synced: ?string}|null null when never looked for */
    public function find(int $trackId): ?array
    {
        $row = $this->db->selectOne('SELECT plain, synced FROM track_lyrics WHERE track_id = ?', [$trackId]);

        return $row === null ? null : [
            'plain' => $row['plain'] === null ? null : (string) $row['plain'],
            'synced' => $row['synced'] === null ? null : (string) $row['synced'],
        ];
    }

    /**
     * Tracks never looked for, oldest first. $before keeps the backstop off the
     * tracks whose lookups the sync has only just queued.
     *
     * @return list<int>
     */
    public function unchecked(int $limit, ?string $before = null): array
    {
        $rows = $this->db->select(
            'SELECT t.id FROM tracks t
             WHERE NOT EXISTS (SELECT 1 FROM track_lyrics l WHERE l.track_id = t.id)'
            . ($before === null ? '' : ' AND t.created_at < ?')
            . ' ORDER BY t.id LIMIT ' . max(1, $limit),
            $before === null ? [] : [$before],
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }
}
