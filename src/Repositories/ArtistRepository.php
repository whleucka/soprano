<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Library\SearchText;
use App\Entities\Artist;
use Hydra\Database\Contracts\ConnectionInterface;

/**
 * The application's side of the artists table.
 *
 * Every value travels bound. Column names are interpolated because no
 * driver binds an identifier, and they come from the two lists below
 * rather than from anything a caller passed in.
 *
 * No upsert: MariaDB spells it ON DUPLICATE KEY and SQLite ON CONFLICT, and
 * the delete-and-insert the skeleton uses for preferences would cascade
 * away everything that points at the row. A caller finds by hash first.
 */
final class ArtistRepository
{
    /** What a read returns, spelled out rather than SELECT *. */
    private const READS = [
        'id', 'hash', 'name', 'musicbrainz_id', 'image', 'image_checked_at',
        'created_at', 'updated_at',
    ];

    /** What a write sets. The key and the timestamps are the database's. */
    private const COLUMNS = [
        'hash', 'name', 'musicbrainz_id', 'image', 'image_checked_at',
    ];

    public function __construct(private readonly ConnectionInterface $db) {}

    public function find(int $id): ?Artist
    {
        return $this->one('id', $id);
    }

    /** The public handle: what a URL carries. */
    public function findByHash(string $hash): ?Artist
    {
        return $this->one('hash', $hash);
    }

    public function create(Artist $artist): int
    {
        $this->db->execute(
            sprintf(
                'INSERT INTO artists (%s, search_name) VALUES (%s, ?)',
                implode(', ', self::COLUMNS),
                implode(', ', array_fill(0, count(self::COLUMNS), '?')),
            ),
            [
                $artist->hash,
                $artist->name,
                $artist->musicbrainzId,
                $artist->image,
                $artist->imageCheckedAt,
                SearchText::normalise($artist->name),
            ],
        );

        return (int) $this->db->lastInsertId();
    }

    public function delete(int $id): bool
    {
        return $this->db->execute('DELETE FROM artists WHERE id = ?', [$id]) > 0;
    }

    /**
     * The numbers under an artist's name: albums (their own and the ones they
     * appear on), the tracks they perform, and how long those run.
     *
     * @return array{albums: int, tracks: int, length_ms: int}
     */
    public function stats(int $artistId): array
    {
        $row = $this->db->selectOne(
            'SELECT
                (SELECT COUNT(*) FROM albums al
                 WHERE al.artist_id = ? OR EXISTS (SELECT 1 FROM tracks t WHERE t.album_id = al.id AND t.artist_id = ?)) AS albums,
                (SELECT COUNT(*) FROM tracks WHERE artist_id = ?) AS tracks,
                (SELECT COALESCE(SUM(length_ms), 0) FROM tracks WHERE artist_id = ?) AS length_ms',
            [$artistId, $artistId, $artistId, $artistId],
        );

        return [
            'albums' => (int) ($row['albums'] ?? 0),
            'tracks' => (int) ($row['tracks'] ?? 0),
            'length_ms' => (int) ($row['length_ms'] ?? 0),
        ];
    }

    /**
     * Marks the artist looked for, with the image found or null for a miss.
     * A MusicBrainz id the lookup worked out is kept, unless one is already set.
     */
    public function recordImage(int $id, ?string $image, ?string $musicbrainzId): void
    {
        $this->db->execute(
            'UPDATE artists SET image = ?, image_checked_at = CURRENT_TIMESTAMP,
                    musicbrainz_id = COALESCE(musicbrainz_id, ?), updated_at = CURRENT_TIMESTAMP
             WHERE id = ?',
            [$image, $musicbrainzId, $id],
        );
    }

    /**
     * The artists of these tracks, performers and album artists both, that
     * have never been looked for.
     *
     * @param list<int> $trackIds
     * @return list<int>
     */
    public function uncheckedOfTracks(array $trackIds): array
    {
        $ids = [];

        foreach (array_chunk($trackIds, 500) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            $rows = $this->db->select(
                "SELECT a.id FROM artists a
                 WHERE a.image_checked_at IS NULL AND a.id IN (
                     SELECT t.artist_id FROM tracks t WHERE t.id IN ({$in})
                     UNION SELECT al.artist_id FROM tracks t JOIN albums al ON al.id = t.album_id WHERE t.id IN ({$in})
                 )",
                [...$chunk, ...$chunk],
            );

            foreach ($rows as $row) {
                $ids[(int) $row['id']] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Artists never looked for, or with $missing every artist without an
     * image, looked for or not.
     *
     * @return list<int>
     */
    public function withoutImage(int $limit, bool $missing = false): array
    {
        $rows = $this->db->select(
            'SELECT id FROM artists WHERE ' . ($missing ? 'image IS NULL' : 'image_checked_at IS NULL')
            . ' ORDER BY id LIMIT ' . max(1, $limit),
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /** Deletes the artists no album is by and no track is performed by. */
    public function pruneUnused(): int
    {
        return $this->db->execute(
            'DELETE FROM artists
             WHERE NOT EXISTS (SELECT 1 FROM albums WHERE albums.artist_id = artists.id)
               AND NOT EXISTS (SELECT 1 FROM tracks WHERE tracks.artist_id = artists.id)',
        );
    }

    /** @param 'id'|'hash' $column */
    private function one(string $column, int|string $value): ?Artist
    {
        $row = $this->db->selectOne(
            sprintf('SELECT %s FROM artists WHERE %s = ?', implode(', ', self::READS), $column),
            [$value],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Artist
    {
        return new Artist(
            hash: (string) $row['hash'],
            name: (string) $row['name'],
            musicbrainzId: $row['musicbrainz_id'] === null ? null : (string) $row['musicbrainz_id'],
            image: $row['image'] === null ? null : (string) $row['image'],
            imageCheckedAt: $row['image_checked_at'] === null ? null : (string) $row['image_checked_at'],
            id: (int) $row['id'],
            createdAt: (string) $row['created_at'],
            updatedAt: (string) $row['updated_at'],
        );
    }

    /**
     * Fills search_name for rows written before it existed (or imported without
     * it), up to $limit of them. Returns how many it filled.
     */
    public function fillSearch(int $limit): int
    {
        $rows = $this->db->select('SELECT id, name FROM artists WHERE search_name IS NULL ORDER BY id LIMIT ?', [$limit]);

        foreach ($rows as $row) {
            $this->db->execute('UPDATE artists SET search_name = ? WHERE id = ?', [SearchText::normalise((string) $row['name']), (int) $row['id']]);
        }

        return count($rows);
    }
}
