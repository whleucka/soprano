<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Library\SearchText;
use Hydra\Database\Contracts\ConnectionInterface;

/**
 * Search and browse. A query is normalised as the stored names are
 * (SearchText), then matched with LIKE on them: a name equal to the query
 * first, then one that starts with it, then one with a word that does, then
 * any that contains it.
 *
 * A normalised query has only letters, digits and single spaces, so it
 * carries no LIKE wildcard of its own.
 */
final class SearchRepository
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @return list<array{hash: string, name: string, image: ?string}>
     */
    public function artists(string $query, int $limit): array
    {
        $q = SearchText::normalise($query);

        if ($q === '') {
            return [];
        }

        $rows = $this->db->select(
            'SELECT hash, name, image FROM artists
             WHERE search_name LIKE ?
             ORDER BY ' . self::rank('search_name') . ', name, id
             LIMIT ?',
            [...self::like($q), ...self::rankParams($q), $limit],
        );

        return array_map(static fn (array $row): array => [
            'hash' => (string) $row['hash'],
            'name' => (string) $row['name'],
            'image' => $row['image'] === null ? null : (string) $row['image'],
        ], $rows);
    }

    /**
     * @return list<array{hash: string, title: string, year: ?int, cover: ?string, artist: string}>
     */
    public function albums(string $query, int $limit): array
    {
        $q = SearchText::normalise($query);

        if ($q === '') {
            return [];
        }

        $rows = $this->db->select(
            'SELECT al.hash, al.title, al.year, al.cover, ar.name AS artist
             FROM albums al JOIN artists ar ON ar.id = al.artist_id
             WHERE al.search_title LIKE ?
             ORDER BY ' . self::rank('al.search_title') . ', al.title, al.id
             LIMIT ?',
            [...self::like($q), ...self::rankParams($q), $limit],
        );

        return array_map(self::album(...), $rows);
    }

    /**
     * Tracks whose title matches, or whose artist or album does: searching a
     * band's name finds their songs, as in Echo. A title match ranks first.
     *
     * @return list<int>
     */
    public function tracks(string $query, int $limit): array
    {
        $q = SearchText::normalise($query);

        if ($q === '') {
            return [];
        }

        $like = '%' . $q . '%';
        $rows = $this->db->select(
            'SELECT t.id FROM tracks t
             JOIN artists ar ON ar.id = t.artist_id JOIN albums al ON al.id = t.album_id
             WHERE t.search_title LIKE ? OR ar.search_name LIKE ? OR al.search_title LIKE ?
             ORDER BY CASE WHEN t.search_title LIKE ? THEN 0 ELSE 1 END, ' . self::rank('t.search_title') . ',
                      ar.name, al.title, COALESCE(t.disc_number, 1), COALESCE(t.track_number, 0), t.id
             LIMIT ?',
            [$like, $like, $like, $like, ...self::rankParams($q), $limit],
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Album genres, the most used first. An untagged album ('' or
     * "Unknown") is left out.
     *
     * @return list<array{genre: string, albums: int}>
     */
    public function genres(): array
    {
        $rows = $this->db->select(
            "SELECT genre, COUNT(*) AS albums FROM albums
             WHERE genre IS NOT NULL AND genre <> '' AND genre <> 'Unknown'
             GROUP BY genre ORDER BY albums DESC, genre",
        );

        return array_map(static fn (array $row): array => ['genre' => (string) $row['genre'], 'albums' => (int) $row['albums']], $rows);
    }

    /**
     * Decades by album year, newest first. A year before 1000 is a tagging
     * slip, not a decade.
     *
     * @return list<array{decade: int, albums: int}>
     */
    public function decades(): array
    {
        $rows = $this->db->select(
            'SELECT year - (year % 10) AS decade, COUNT(*) AS albums FROM albums
             WHERE year >= 1000
             GROUP BY year - (year % 10) ORDER BY decade DESC',
        );

        return array_map(static fn (array $row): array => ['decade' => (int) $row['decade'], 'albums' => (int) $row['albums']], $rows);
    }

    /**
     * The tracks of albums in a genre, artist by artist, album by album.
     *
     * @return list<int>
     */
    public function tracksInGenre(string $genre, int $limit): array
    {
        return $this->ids(
            'WHERE al.genre = ? ORDER BY ar.name, al.title, al.id, COALESCE(t.disc_number, 1), COALESCE(t.track_number, 0), t.id LIMIT ?',
            [$genre, $limit],
        );
    }

    /**
     * The tracks of albums from a decade, oldest first. Echo also took any
     * album with "90s" in its title; a compilation that wants to be in a
     * decade can be tagged with its year.
     *
     * @return list<int>
     */
    public function tracksInDecade(int $decade, int $limit): array
    {
        return $this->ids(
            'WHERE al.year BETWEEN ? AND ? ORDER BY al.year, ar.name, al.title, al.id, COALESCE(t.disc_number, 1), COALESCE(t.track_number, 0), t.id LIMIT ?',
            [$decade, $decade + 9, $limit],
        );
    }

    /**
     * @param list<int|string> $params
     * @return list<int>
     */
    private function ids(string $where, array $params): array
    {
        $rows = $this->db->select(
            "SELECT t.id FROM tracks t JOIN albums al ON al.id = t.album_id JOIN artists ar ON ar.id = al.artist_id {$where}",
            $params,
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /** Equal, then starts with, then a word starts with, then contains. */
    private static function rank(string $column): string
    {
        return "CASE WHEN {$column} = ? THEN 0 WHEN {$column} LIKE ? THEN 1 WHEN {$column} LIKE ? THEN 2 ELSE 3 END";
    }

    /** @return list<string> */
    private static function rankParams(string $q): array
    {
        return [$q, $q . '%', '% ' . $q . '%'];
    }

    /** @return list<string> */
    private static function like(string $q): array
    {
        return ['%' . $q . '%'];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{hash: string, title: string, year: ?int, cover: ?string, artist: string}
     */
    private static function album(array $row): array
    {
        return [
            'hash' => (string) $row['hash'],
            'title' => (string) $row['title'],
            'year' => $row['year'] === null ? null : (int) $row['year'],
            'cover' => $row['cover'] === null ? null : (string) $row['cover'],
            'artist' => (string) $row['artist'],
        ];
    }
}
