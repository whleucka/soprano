<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Entities\Album;
use App\Library\SearchText;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\Placeholders;

/**
 * The application's side of the albums table.
 *
 * Every value travels bound. Column names are interpolated because no
 * driver binds an identifier, and they come from the two lists below
 * rather than from anything a caller passed in.
 *
 * No upsert: MariaDB spells it ON DUPLICATE KEY and SQLite ON CONFLICT, and
 * the delete-and-insert the skeleton uses for preferences would cascade
 * away everything that points at the row. A caller finds by hash first.
 */
final class AlbumRepository
{
    /** What a read returns, spelled out rather than SELECT *. */
    private const READS = [
        'id', 'hash', 'artist_id', 'title', 'year', 'genre', 'cover', 'dominant_color',
        'replaygain_gain', 'replaygain_peak', 'musicbrainz_id', 'created_at',
        'updated_at',
    ];

    /** What a write sets. The key and the timestamps are the database's. */
    private const COLUMNS = [
        'hash', 'artist_id', 'title', 'year', 'genre', 'cover', 'dominant_color',
        'replaygain_gain', 'replaygain_peak', 'musicbrainz_id',
    ];

    public function __construct(private readonly ConnectionInterface $db) {}

    public function find(int $id): ?Album
    {
        return $this->one('id', $id);
    }

    /** The public handle: what a URL carries. */
    public function findByHash(string $hash): ?Album
    {
        return $this->one('hash', $hash);
    }

    public function create(Album $album): int
    {
        $this->db->execute(
            sprintf(
                'INSERT INTO albums (%s, search_title) VALUES (%s, ?)',
                implode(', ', self::COLUMNS),
                Placeholders::list(self::COLUMNS),
            ),
            [
                $album->hash,
                $album->artistId,
                $album->title,
                $album->year,
                $album->genre,
                $album->cover,
                $album->dominantColor,
                $album->replaygainGain,
                $album->replaygainPeak,
                $album->musicbrainzId,
                SearchText::normalise($album->title),
            ],
        );

        return (int) $this->db->lastInsertId();
    }

    public function delete(int $id): bool
    {
        return $this->db->execute('DELETE FROM albums WHERE id = ?', [$id]) > 0;
    }

    /**
     * An artist's albums: their own first, newest first, then the ones they
     * appear on (a track of theirs on someone else's album, a compilation).
     *
     * @return list<array{hash: string, title: string, year: ?int, cover: ?string, artist: string, appears_on: bool}>
     */
    public function discography(int $artistId): array
    {
        $rows = $this->db->select(
            'SELECT al.hash, al.title, al.year, al.cover, ar.name AS artist, al.artist_id <> ? AS appears_on
             FROM albums al JOIN artists ar ON ar.id = al.artist_id
             WHERE al.artist_id = ? OR EXISTS (SELECT 1 FROM tracks t WHERE t.album_id = al.id AND t.artist_id = ?)
             ORDER BY appears_on, COALESCE(al.year, 0) DESC, al.title, al.id',
            [$artistId, $artistId, $artistId],
        );

        return array_map(static fn (array $row): array => [
            'hash' => (string) $row['hash'],
            'title' => (string) $row['title'],
            'year' => $row['year'] === null ? null : (int) $row['year'],
            'cover' => $row['cover'] === null ? null : (string) $row['cover'],
            'artist' => (string) $row['artist'],
            'appears_on' => (bool) $row['appears_on'],
        ], $rows);
    }

    /**
     * Ids and current covers, of every album or of those with none.
     *
     * @return list<array{id: int, cover: ?string}>
     */
    public function covers(bool $missingOnly): array
    {
        $rows = $this->db->select(
            'SELECT id, cover FROM albums' . ($missingOnly ? ' WHERE cover IS NULL' : '') . ' ORDER BY id',
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'cover' => $row['cover'] === null ? null : (string) $row['cover']],
            $rows,
        );
    }

    public function setCover(int $id, ?string $cover, ?string $dominantColor): void
    {
        $this->db->execute(
            'UPDATE albums SET cover = ?, dominant_color = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
            [$cover, $dominantColor, $id],
        );
    }

    /**
     * Deletes the albums no track belongs to any more, and returns their
     * covers' keys: the files are the caller's to delete, after the rows are.
     *
     * @return list<string>
     */
    public function pruneEmpty(): array
    {
        $empty = 'FROM albums WHERE NOT EXISTS (SELECT 1 FROM tracks WHERE tracks.album_id = albums.id)';
        $covers = $this->db->select("SELECT cover {$empty} AND cover IS NOT NULL");

        $this->db->execute("DELETE {$empty}");

        return array_map(static fn (array $row): string => (string) $row['cover'], $covers);
    }

    /** @param 'id'|'hash' $column */
    private function one(string $column, int|string $value): ?Album
    {
        $row = $this->db->selectOne(
            sprintf('SELECT %s FROM albums WHERE %s = ?', implode(', ', self::READS), $column),
            [$value],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Album
    {
        return new Album(
            hash: (string) $row['hash'],
            artistId: (int) $row['artist_id'],
            title: (string) $row['title'],
            year: $row['year'] === null ? null : (int) $row['year'],
            genre: $row['genre'] === null ? null : (string) $row['genre'],
            cover: $row['cover'] === null ? null : (string) $row['cover'],
            dominantColor: $row['dominant_color'] === null ? null : (string) $row['dominant_color'],
            replaygainGain: $row['replaygain_gain'] === null ? null : (float) $row['replaygain_gain'],
            replaygainPeak: $row['replaygain_peak'] === null ? null : (float) $row['replaygain_peak'],
            musicbrainzId: $row['musicbrainz_id'] === null ? null : (string) $row['musicbrainz_id'],
            id: (int) $row['id'],
            createdAt: (string) $row['created_at'],
            updatedAt: (string) $row['updated_at'],
        );
    }

    /**
     * Fills search_title for rows written before it existed (or imported without
     * it), up to $limit of them. Returns how many it filled.
     */
    public function fillSearch(int $limit): int
    {
        $rows = $this->db->select('SELECT id, title FROM albums WHERE search_title IS NULL ORDER BY id LIMIT ?', [$limit]);

        foreach ($rows as $row) {
            $this->db->execute('UPDATE albums SET search_title = ? WHERE id = ?', [SearchText::normalise((string) $row['title']), (int) $row['id']]);
        }

        return count($rows);
    }
}
