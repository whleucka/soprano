<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Library\SearchText;
use App\Entities\Track;
use Hydra\Database\Contracts\ConnectionInterface;

/**
 * The application's side of the tracks table.
 *
 * Every value travels bound. Column names are interpolated because no
 * driver binds an identifier, and they come from the two lists below
 * rather than from anything a caller passed in.
 *
 * No upsert: MariaDB spells it ON DUPLICATE KEY and SQLite ON CONFLICT, and
 * the delete-and-insert the skeleton uses for preferences would cascade
 * away everything that points at the row. A caller finds by hash first.
 */
final class TrackRepository
{
    /** What a read returns, spelled out rather than SELECT *. */
    private const READS = [
        'id', 'hash', 'album_id', 'artist_id', 'path', 'file_size', 'file_mtime',
        'mime_type', 'title', 'disc_number', 'track_number', 'length_ms', 'bitrate',
        'genre', 'year', 'replaygain_gain', 'replaygain_peak', 'created_at',
        'updated_at',
    ];

    /** What a write sets. The key and the timestamps are the database's. */
    private const COLUMNS = [
        'hash', 'album_id', 'artist_id', 'path', 'file_size', 'file_mtime',
        'mime_type', 'title', 'disc_number', 'track_number', 'length_ms', 'bitrate',
        'genre', 'year', 'replaygain_gain', 'replaygain_peak',
    ];

    public function __construct(private readonly ConnectionInterface $db) {}

    public function find(int $id): ?Track
    {
        return $this->one('id', $id);
    }

    /** The public handle: what a URL carries. */
    public function findByHash(string $hash): ?Track
    {
        return $this->one('hash', $hash);
    }

    public function create(Track $track): int
    {
        $this->db->execute(
            sprintf(
                'INSERT INTO tracks (%s, search_title) VALUES (%s, ?)',
                implode(', ', self::COLUMNS),
                implode(', ', array_fill(0, count(self::COLUMNS), '?')),
            ),
            [
                $track->hash,
                $track->albumId,
                $track->artistId,
                $track->path,
                $track->fileSize,
                $track->fileMtime,
                $track->mimeType,
                $track->title,
                $track->discNumber,
                $track->trackNumber,
                $track->lengthMs,
                $track->bitrate,
                $track->genre,
                $track->year,
                $track->replaygainGain,
                $track->replaygainPeak,
                SearchText::normalise($track->title),
            ],
        );

        return (int) $this->db->lastInsertId();
    }

    public function delete(int $id): bool
    {
        return $this->db->execute('DELETE FROM tracks WHERE id = ?', [$id]) > 0;
    }

    /**
     * Every track's hash with what sync compares a file against, in one
     * query: a library of 50,000 tracks is a few megabytes here and saves
     * 50,000 lookups.
     *
     * @return array<string, array{id: int, size: int, mtime: int}>
     */
    public function index(): array
    {
        $index = [];

        foreach ($this->db->select('SELECT id, hash, file_size, file_mtime FROM tracks') as $row) {
            $index[(string) $row['hash']] = [
                'id' => (int) $row['id'],
                'size' => (int) $row['file_size'],
                'mtime' => (int) $row['file_mtime'],
            ];
        }

        return $index;
    }

    /**
     * Rewrites a track in place, so its id, and the plays, likes and
     * playlists that point at it, are kept. The hash is not a column here:
     * a different path is a different track.
     */
    public function update(int $id, Track $track): void
    {
        $columns = array_values(array_diff(self::COLUMNS, ['hash']));

        $this->db->execute(
            sprintf(
                'UPDATE tracks SET %s, search_title = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
                implode(', ', array_map(static fn (string $c): string => "{$c} = ?", $columns)),
            ),
            [
                $track->albumId,
                $track->artistId,
                $track->path,
                $track->fileSize,
                $track->fileMtime,
                $track->mimeType,
                $track->title,
                $track->discNumber,
                $track->trackNumber,
                $track->lengthMs,
                $track->bitrate,
                $track->genre,
                $track->year,
                $track->replaygainGain,
                $track->replaygainPeak,
                SearchText::normalise($track->title),
                $id,
            ],
        );
    }

    /**
     * Deletes by hash, in chunks so the bound list stays under every
     * driver's placeholder limit. Lyrics, features, plays, likes and
     * playlist entries go with them.
     *
     * @param list<string> $hashes
     */
    public function deleteByHashes(array $hashes): int
    {
        $deleted = 0;

        foreach (array_chunk($hashes, 500) as $chunk) {
            $deleted += $this->db->execute(
                sprintf('DELETE FROM tracks WHERE hash IN (%s)', implode(', ', array_fill(0, count($chunk), '?'))),
                $chunk,
            );
        }

        return $deleted;
    }

    /**
     * What a lookup by name needs: the title, who performs it, the album and
     * the length. Null for a track that is gone.
     *
     * @return array{title: string, artist: string, album: string, length_ms: ?int, path: string}|null
     */
    public function describe(int $id): ?array
    {
        $row = $this->db->selectOne(
            'SELECT t.title, ar.name AS artist, al.title AS album, t.length_ms, t.path
             FROM tracks t JOIN artists ar ON ar.id = t.artist_id JOIN albums al ON al.id = t.album_id
             WHERE t.id = ?',
            [$id],
        );

        return $row === null ? null : [
            'title' => (string) $row['title'],
            'artist' => (string) $row['artist'],
            'album' => (string) $row['album'],
            'length_ms' => $row['length_ms'] === null ? null : (int) $row['length_ms'],
            'path' => (string) $row['path'],
        ];
    }

    /**
     * What the player shows for a track: its own names and hashes, its
     * album's, and the album cover.
     *
     * @return array{hash: string, title: string, length_ms: ?int, artist: string, artist_hash: string, album: string, album_hash: string, album_artist: string, cover: ?string, color: ?string}|null
     */
    public function card(int $id): ?array
    {
        $row = $this->db->selectOne(
            'SELECT t.hash, t.title, t.length_ms, ar.name AS artist, ar.hash AS artist_hash,
                    al.title AS album, al.hash AS album_hash, aa.name AS album_artist,
                    al.cover, al.dominant_color
             FROM tracks t
             JOIN artists ar ON ar.id = t.artist_id
             JOIN albums al ON al.id = t.album_id
             JOIN artists aa ON aa.id = al.artist_id
             WHERE t.id = ?',
            [$id],
        );

        return $row === null ? null : [
            'hash' => (string) $row['hash'],
            'title' => (string) $row['title'],
            'length_ms' => $row['length_ms'] === null ? null : (int) $row['length_ms'],
            'artist' => (string) $row['artist'],
            'artist_hash' => (string) $row['artist_hash'],
            'album' => (string) $row['album'],
            'album_hash' => (string) $row['album_hash'],
            'album_artist' => (string) $row['album_artist'],
            'cover' => $row['cover'] === null ? null : (string) $row['cover'],
            'color' => $row['dominant_color'] === null ? null : (string) $row['dominant_color'],
        ];
    }

    /**
     * Cards for many tracks at once, in the order asked for. Ids with no
     * track (deleted since they were queued) are left out.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function cards(array $ids): array
    {
        $found = $this->cardsById($ids);

        return array_values(array_filter(array_map(static fn (int $id): ?array => $found[$id] ?? null, $ids)));
    }

    /**
     * The same cards, by track id; a track no longer in the library is absent.
     *
     * @param list<int> $ids
     * @return array<int, array{hash: string, title: string, length_ms: ?int, artist: string, artist_hash: string, album: string, album_hash: string, cover: ?string}>
     */
    public function cardsById(array $ids): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            $rows = $this->db->select(
                "SELECT t.id, t.hash, t.title, t.length_ms, ar.name AS artist, ar.hash AS artist_hash,
                        al.title AS album, al.hash AS album_hash, al.cover
                 FROM tracks t JOIN artists ar ON ar.id = t.artist_id JOIN albums al ON al.id = t.album_id
                 WHERE t.id IN ({$in})",
                $chunk,
            );

            foreach ($rows as $row) {
                $found[(int) $row['id']] = [
                    'hash' => (string) $row['hash'],
                    'title' => (string) $row['title'],
                    'length_ms' => $row['length_ms'] === null ? null : (int) $row['length_ms'],
                    'artist' => (string) $row['artist'],
                    'artist_hash' => (string) $row['artist_hash'],
                    'album' => (string) $row['album'],
                    'album_hash' => (string) $row['album_hash'],
                    'cover' => $row['cover'] === null ? null : (string) $row['cover'],
                ];
            }
        }

        return $found;
    }

    /**
     * An album's tracks in playing order. Echo ordered by track number
     * alone, which interleaved the discs of a double album.
     *
     * @return list<int>
     */
    public function idsOfAlbum(int $albumId): array
    {
        $rows = $this->db->select(
            'SELECT id FROM tracks WHERE album_id = ?
             ORDER BY COALESCE(disc_number, 1), COALESCE(track_number, 0), id',
            [$albumId],
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Everything by an artist, as performer or album artist: album by album,
     * oldest first, each in playing order. Echo ordered the albums by hash,
     * which is to say at random.
     *
     * @return list<int>
     */
    public function idsOfArtist(int $artistId): array
    {
        $rows = $this->db->select(
            'SELECT t.id FROM tracks t JOIN albums al ON al.id = t.album_id
             WHERE t.artist_id = ? OR al.artist_id = ?
             ORDER BY COALESCE(al.year, 9999), al.title, al.id,
                      COALESCE(t.disc_number, 1), COALESCE(t.track_number, 0), t.id',
            [$artistId, $artistId],
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * What a track list on a page shows, for these tracks in this order: the
     * disc and number, the length, who performs it, its album and cover, and whether
     * the listener likes it. Ids with no track are left out.
     *
     * @param list<int> $ids
     * @return list<array{id: int, hash: string, title: string, disc: ?int, number: ?int, length_ms: ?int, artist: string, artist_hash: string, album: string, album_hash: string, cover: ?string, liked: bool}>
     */
    public function rows(array $ids, int $userId): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            $rows = $this->db->select(
                "SELECT t.id, t.hash, t.title, t.disc_number, t.track_number, t.length_ms,
                        ar.name AS artist, ar.hash AS artist_hash, al.title AS album, al.hash AS album_hash, al.cover,
                        EXISTS (SELECT 1 FROM track_likes tl WHERE tl.track_id = t.id AND tl.user_id = ?) AS liked
                 FROM tracks t JOIN artists ar ON ar.id = t.artist_id JOIN albums al ON al.id = t.album_id
                 WHERE t.id IN ({$in})",
                [$userId, ...$chunk],
            );

            foreach ($rows as $row) {
                $found[(int) $row['id']] = [
                    'id' => (int) $row['id'],
                    'hash' => (string) $row['hash'],
                    'title' => (string) $row['title'],
                    'disc' => $row['disc_number'] === null ? null : (int) $row['disc_number'],
                    'number' => $row['track_number'] === null ? null : (int) $row['track_number'],
                    'length_ms' => $row['length_ms'] === null ? null : (int) $row['length_ms'],
                    'artist' => (string) $row['artist'],
                    'artist_hash' => (string) $row['artist_hash'],
                    'album' => (string) $row['album'],
                    'album_hash' => (string) $row['album_hash'],
                    'cover' => $row['cover'] === null ? null : (string) $row['cover'],
                    'liked' => (bool) $row['liked'],
                ];
            }
        }

        return array_values(array_filter(array_map(static fn (int $id): ?array => $found[$id] ?? null, $ids)));
    }

    /**
     * An artist's most played tracks, by everyone's plays, with the count. A
     * play counts once it was closed and was not a skip; one still open, or
     * left with no position, does not.
     *
     * @return array<int, int> track id => plays, most played first
     */
    public function topOfArtist(int $artistId, int $limit = 10): array
    {
        $rows = $this->db->select(
            'SELECT t.id, COUNT(*) AS plays
             FROM track_plays tp JOIN tracks t ON t.id = tp.track_id
             WHERE t.artist_id = ? AND (tp.skipped = 0 OR (tp.skipped IS NULL AND tp.ms_played IS NOT NULL))
             GROUP BY t.id, t.title
             ORDER BY plays DESC, t.title, t.id
             LIMIT ?',
            [$artistId, $limit],
        );

        $top = [];

        foreach ($rows as $row) {
            $top[(int) $row['id']] = (int) $row['plays'];
        }

        return $top;
    }

    /**
     * The tracks an artist performs, the set their heart likes. Echo's heart
     * took the same set: an album they are only the album artist of, such as
     * a compilation they curated, is not theirs to like wholesale.
     *
     * @return list<int>
     */
    public function idsPerformedBy(int $artistId): array
    {
        $rows = $this->db->select('SELECT id FROM tracks WHERE artist_id = ? ORDER BY id', [$artistId]);

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * The album's files, relative to the library root, in playing order: where
     * its cover is looked for. A missing disc number is disc 1, so it does not
     * sort ahead of a track that has one.
     *
     * @return list<string>
     */
    public function pathsOfAlbum(int $albumId): array
    {
        $rows = $this->db->select(
            'SELECT path FROM tracks WHERE album_id = ?
             ORDER BY COALESCE(disc_number, 1), COALESCE(track_number, 0), id',
            [$albumId],
        );

        return array_map(static fn (array $row): string => (string) $row['path'], $rows);
    }

    /** @param 'id'|'hash' $column */
    private function one(string $column, int|string $value): ?Track
    {
        $row = $this->db->selectOne(
            sprintf('SELECT %s FROM tracks WHERE %s = ?', implode(', ', self::READS), $column),
            [$value],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Track
    {
        return new Track(
            hash: (string) $row['hash'],
            albumId: (int) $row['album_id'],
            artistId: (int) $row['artist_id'],
            path: (string) $row['path'],
            fileSize: (int) $row['file_size'],
            fileMtime: (int) $row['file_mtime'],
            mimeType: (string) $row['mime_type'],
            title: (string) $row['title'],
            discNumber: $row['disc_number'] === null ? null : (int) $row['disc_number'],
            trackNumber: $row['track_number'] === null ? null : (int) $row['track_number'],
            lengthMs: $row['length_ms'] === null ? null : (int) $row['length_ms'],
            bitrate: $row['bitrate'] === null ? null : (int) $row['bitrate'],
            genre: $row['genre'] === null ? null : (string) $row['genre'],
            year: $row['year'] === null ? null : (int) $row['year'],
            replaygainGain: $row['replaygain_gain'] === null ? null : (float) $row['replaygain_gain'],
            replaygainPeak: $row['replaygain_peak'] === null ? null : (float) $row['replaygain_peak'],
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
        $rows = $this->db->select('SELECT id, title FROM tracks WHERE search_title IS NULL ORDER BY id LIMIT ?', [$limit]);

        foreach ($rows as $row) {
            $this->db->execute('UPDATE tracks SET search_title = ? WHERE id = ?', [SearchText::normalise((string) $row['title']), (int) $row['id']]);
        }

        return count($rows);
    }
}
