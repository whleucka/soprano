<?php

declare(strict_types=1);

namespace App\Mixes;

use App\Repositories\TrackPlayRepository;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\Placeholders;

/**
 * Artist radio: from one artist, a queue that starts with their tracks and
 * branches out to related artists drawn from the listener's own signal, kept
 * to the seed's genres so it stays on-genre. Nothing external is asked.
 *
 *   related score = playlists the listener made holding both × 3
 *                 + the neighbour's tracks they like × 1
 *
 * Without the genre gate, "related" was really "your general taste" and a
 * prog-rock seed pulled in boy bands. The gate matches genre families, not
 * strings: the seed's genre words ("Progressive Rock" gives progressive,
 * rock) matched as whole words, so "Progressive Metal" qualifies and "Pop"
 * does not. A neighbour qualifies only when matching genres cover most of
 * its catalogue, so one compilation track tagged rock does not let a pop act
 * in. A seed without usable genres is not gated at all rather than left with
 * nothing. With too little signal, the listener's most played artists in
 * those genres fill in.
 *
 * Echo gated with MariaDB's REGEXP; here the database counts tracks per
 * artist and genre and PHP matches the words, case-insensitive as MariaDB's
 * collation was. Neighbours come from playlists the listener made, not the
 * generated mixes, which are built from plays and would only echo them.
 */
final readonly class ArtistRadio
{
    public const SIZE = 50;

    /** The seed's own tracks first, up to this many. */
    private const SEED_QUOTA = 15;

    /** Tracks per neighbour, so the queue stays varied. */
    private const PER_NEIGHBOUR = 3;

    /** The jitter against the scores, where a like is 3. */
    private const NOVELTY = 2.0;

    private const W_PLAYLIST = 3;

    private const W_LIKE = 1;

    private const MAX_RELATED = 30;

    private const MIN_RELATED = 5;

    /** A neighbour's catalogue must be at least this share in the seed's genres… */
    private const GENRE_SHARE = 0.5;

    /** …and at least this many tracks, or a two-track artist clears it by luck. */
    private const MIN_GENRE_TRACKS = 2;

    public function __construct(
        private ConnectionInterface $db,
        private Affinity $affinity,
        private Dealer $dealer,
    ) {}

    /**
     * A queue for the listener: track ids, the seed's first. Empty when the
     * artist has no tracks long enough to play.
     *
     * @return list<int>
     */
    public function deal(int $artistId, int $userId): array
    {
        $taste = $this->affinity->of($userId);
        $seed = $this->pool([$artistId], null);

        if ($seed === []) {
            return [];
        }

        $words = $this->genreWords($artistId);
        $related = $this->related($artistId, $userId, $words);

        if (count($related) < self::MIN_RELATED) {
            $fallback = $this->gate($this->mostPlayed($artistId, $userId, self::MAX_RELATED * 4), $words);
            $related = array_slice(array_values(array_unique([...$related, ...$fallback])), 0, self::MAX_RELATED);
        }

        $queue = $this->dealer->rank($seed, $taste->scores, self::NOVELTY, self::SEED_QUOTA, self::SEED_QUOTA);
        $need = self::SIZE - count($queue);

        if ($need > 0 && $related !== []) {
            $queue = [...$queue, ...$this->dealer->rank($this->pool($related, $words), $taste->scores, self::NOVELTY, $need, self::PER_NEIGHBOUR)];
        }

        return $queue;
    }

    /**
     * The artists the listener has played lately, most recent first: the
     * home page's artist radio row.
     *
     * @return list<array{hash: string, name: string, image: ?string}>
     */
    public function seeds(int $userId, int $limit = 12): array
    {
        $rows = $this->db->select(
            'SELECT ar.hash, ar.name, ar.image, MAX(tp.created_at) AS last_played
             FROM track_plays tp JOIN tracks t ON t.id = tp.track_id JOIN artists ar ON ar.id = t.artist_id
             WHERE tp.user_id = ? AND ' . TrackPlayRepository::COUNTS . '
             GROUP BY ar.id, ar.hash, ar.name, ar.image
             ORDER BY last_played DESC, ar.name
             LIMIT ' . max(1, $limit),
            [$userId],
        );

        return array_map(static fn (array $row): array => [
            'hash' => (string) $row['hash'],
            'name' => (string) $row['name'],
            'image' => $row['image'] === null ? null : (string) $row['image'],
        ], $rows);
    }

    /**
     * The seed's genre words: its albums' genres split into words of three
     * letters or more, lower case. Untagged and 'Unknown' are no genre.
     *
     * @return list<string>
     */
    public function genreWords(int $artistId): array
    {
        $rows = $this->db->select(
            "SELECT DISTINCT al.genre FROM tracks t JOIN albums al ON al.id = t.album_id
             WHERE t.artist_id = ? AND al.genre IS NOT NULL AND al.genre <> '' AND al.genre <> 'Unknown'",
            [$artistId],
        );

        $words = [];

        foreach ($rows as $row) {
            foreach (preg_split('/[^A-Za-z]+/', (string) $row['genre']) ?: [] as $word) {
                if (strlen($word) >= 3) {
                    $words[strtolower($word)] = true;
                }
            }
        }

        return array_keys($words);
    }

    /**
     * Whether a genre is in the family: one of the words, whole, so "rock"
     * matches "Punk Rock" and not "Rockabilly".
     *
     * @param list<string> $words
     */
    public static function inFamily(?string $genre, array $words): bool
    {
        if ($genre === null || $words === []) {
            return false;
        }

        return preg_match('/(^|[^a-z])(' . implode('|', $words) . ')([^a-z]|$)/i', $genre) === 1;
    }

    /**
     * Artists who share the listener's playlists with the seed, or whose
     * tracks they like, best first and gated to the seed's genres.
     *
     * @param list<string> $words
     * @return list<int>
     */
    private function related(int $seedId, int $userId, array $words): array
    {
        $scores = [];

        $together = $this->db->select(
            'SELECT t2.artist_id, COUNT(DISTINCT pt1.playlist_id) AS w
             FROM playlist_tracks pt1
             JOIN playlists p ON p.id = pt1.playlist_id AND p.user_id = ? AND p.slot IS NULL
             JOIN tracks t1 ON t1.id = pt1.track_id AND t1.artist_id = ?
             JOIN playlist_tracks pt2 ON pt2.playlist_id = pt1.playlist_id
             JOIN tracks t2 ON t2.id = pt2.track_id
             WHERE t2.artist_id <> ?
             GROUP BY t2.artist_id',
            [$userId, $seedId, $seedId],
        );

        foreach ($together as $row) {
            $scores[(int) $row['artist_id']] = ($scores[(int) $row['artist_id']] ?? 0) + (int) $row['w'] * self::W_PLAYLIST;
        }

        $liked = $this->db->select(
            'SELECT t.artist_id, COUNT(*) AS w FROM track_likes tl JOIN tracks t ON t.id = tl.track_id
             WHERE tl.user_id = ? AND t.artist_id <> ? GROUP BY t.artist_id',
            [$userId, $seedId],
        );

        foreach ($liked as $row) {
            $scores[(int) $row['artist_id']] = ($scores[(int) $row['artist_id']] ?? 0) + (int) $row['w'] * self::W_LIKE;
        }

        // Best first; an artist id breaks a tie so the order is the same every time.
        uksort($scores, static fn (int $a, int $b): int => [$scores[$b], $a] <=> [$scores[$a], $b]);

        return array_slice($this->gate(array_keys($scores), $words), 0, self::MAX_RELATED);
    }

    /**
     * The listener's most played artists other than the seed, by plays that count.
     *
     * @return list<int>
     */
    private function mostPlayed(int $seedId, int $userId, int $limit): array
    {
        $rows = $this->db->select(
            'SELECT t.artist_id, COUNT(*) AS plays FROM track_plays tp JOIN tracks t ON t.id = tp.track_id
             WHERE tp.user_id = ? AND t.artist_id <> ? AND ' . TrackPlayRepository::COUNTS . '
             GROUP BY t.artist_id ORDER BY plays DESC, t.artist_id LIMIT ' . max(1, $limit),
            [$userId, $seedId],
        );

        return array_map(static fn (array $row): int => (int) $row['artist_id'], $rows);
    }

    /**
     * The candidates whose catalogue belongs to the seed's genre family, in
     * the order given. No words: no gate.
     *
     * @param list<int> $artistIds
     * @param list<string> $words
     * @return list<int>
     */
    private function gate(array $artistIds, array $words): array
    {
        if ($artistIds === [] || $words === []) {
            return $artistIds;
        }

        $total = [];
        $matching = [];

        foreach (Placeholders::chunks($artistIds) as $chunk) {
            $in = Placeholders::list($chunk);
            $rows = $this->db->select(
                "SELECT t.artist_id, al.genre, COUNT(*) AS n FROM tracks t JOIN albums al ON al.id = t.album_id
                 WHERE t.artist_id IN ({$in}) GROUP BY t.artist_id, al.genre",
                $chunk,
            );

            foreach ($rows as $row) {
                $id = (int) $row['artist_id'];
                $total[$id] = ($total[$id] ?? 0) + (int) $row['n'];

                if (self::inFamily($row['genre'] === null ? null : (string) $row['genre'], $words)) {
                    $matching[$id] = ($matching[$id] ?? 0) + (int) $row['n'];
                }
            }
        }

        return array_values(array_filter(
            $artistIds,
            static fn (int $id): bool => ($matching[$id] ?? 0) >= max(($total[$id] ?? 0) * self::GENRE_SHARE, self::MIN_GENRE_TRACKS),
        ));
    }

    /**
     * These artists' tracks, long enough for a mix; with words, only those
     * on an album in the family, so a neighbour let in for one genre does
     * not bring the rest of its catalogue.
     *
     * @param list<int> $artistIds
     * @param list<string>|null $words
     * @return array<int, int> track id => artist id
     */
    private function pool(array $artistIds, ?array $words): array
    {
        $pool = [];

        foreach (Placeholders::chunks($artistIds) as $chunk) {
            $in = Placeholders::list($chunk);
            $rows = $this->db->select(
                "SELECT t.id, t.artist_id, al.genre FROM tracks t JOIN albums al ON al.id = t.album_id
                 WHERE t.artist_id IN ({$in}) AND " . Mixes::LONG_ENOUGH,
                [...$chunk, Mixes::MIN_LENGTH_MS],
            );

            foreach ($rows as $row) {
                if ($words !== null && $words !== [] && !self::inFamily($row['genre'] === null ? null : (string) $row['genre'], $words)) {
                    continue;
                }

                $pool[(int) $row['id']] = (int) $row['artist_id'];
            }
        }

        return $pool;
    }
}
