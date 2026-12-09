<?php

declare(strict_types=1);

namespace App\Mixes;

use App\Repositories\PlaylistRepository;
use App\Repositories\PreferenceRepository;
use App\Repositories\TrackPlayRepository;
use App\View\Timezones;
use DateTimeImmutable;
use DateTimeZone;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\Placeholders;
use Psr\Clock\ClockInterface;

/**
 * The nightly mixes made for each listener from their history. Each one owns
 * a slot ('heavy-rotation', 'morning-mix', ...) in playlists.slot, one per
 * listener; a rebuild swaps the tracks under the same hash, so a link to one
 * keeps working, as a daily mix does. A slot with too little to go on is
 * taken away rather than published as a stub.
 *
 * Echo leaned on MariaDB here (RAND, HOUR, INTERVAL, REGEXP). The windows
 * are now worked out from the clock, the shuffles come from the Dealer, and
 * the hours are read in the listener's own timezone rather than the
 * server's, so a morning mix is their morning.
 */
final readonly class AutoPlaylists
{
    /** Tracks in a mix at most. A playlist page draws them a batch at a time, so a long mix costs it nothing. */
    public const SIZE = 250;

    /** A mix with fewer tracks than this is taken away. */
    public const MIN_TRACKS = 5;

    /** Plays inside an hour band before its mix exists. */
    public const MIN_BAND_PLAYS = 25;

    /** @var array<string, array{name: string, icon: string}> slot => what it is called, in home page order */
    public const SLOTS = [
        'heavy-rotation' => ['name' => 'Heavy Rotation', 'icon' => 'bi-fire'],
        'morning-mix' => ['name' => 'Morning Mix', 'icon' => 'bi-sunrise'],
        'evening-mix' => ['name' => 'Evening Mix', 'icon' => 'bi-sunset'],
        'time-machine' => ['name' => 'Time Machine', 'icon' => 'bi-clock-history'],
        'rediscover' => ['name' => 'Rediscover', 'icon' => 'bi-arrow-repeat'],
        'fresh-arrivals' => ['name' => 'Fresh Arrivals', 'icon' => 'bi-stars'],
    ];

    /** Inclusive local hours, as Echo's BETWEEN. */
    private const MORNING = [5, 11];

    private const EVENING = [17, 23];

    public function __construct(
        private ConnectionInterface $db,
        private PlaylistRepository $playlists,
        private PreferenceRepository $preferences,
        private Timezones $timezones,
        private ClockInterface $clock,
        private Dealer $dealer,
    ) {}

    /**
     * Everyone with something played: the listeners worth a mix.
     *
     * @return list<int>
     */
    public function listeners(): array
    {
        $rows = $this->db->select('SELECT DISTINCT user_id FROM track_plays WHERE user_id IS NOT NULL ORDER BY user_id');

        return array_map(static fn (array $row): int => (int) $row['user_id'], $rows);
    }

    /**
     * Rebuilds every slot for one listener.
     *
     * @return array<string, int> slot => tracks published, 0 where it was taken away
     */
    public function generate(int $userId): array
    {
        $zone = new DateTimeZone($this->timezones->resolve($this->preferences->get($userId, Timezones::PREFERENCE)));
        $plays = $this->plays($userId, $zone);

        $mixes = [
            'heavy-rotation' => $this->heavyRotation($userId),
            'morning-mix' => $this->hourBand($plays, ...self::MORNING),
            'evening-mix' => $this->hourBand($plays, ...self::EVENING),
            'time-machine' => $this->timeMachine($userId),
            'rediscover' => $this->rediscover($userId),
            'fresh-arrivals' => $this->freshArrivals($userId),
        ];

        $published = [];

        foreach ($mixes as $slot => $trackIds) {
            $trackIds = array_slice(array_values(array_unique($trackIds)), 0, self::SIZE);
            $enough = count($trackIds) >= self::MIN_TRACKS;
            $this->playlists->publishSlot($userId, $slot, self::SLOTS[$slot]['name'], $enough ? $trackIds : null);
            $published[$slot] = $enough ? count($trackIds) : 0;
        }

        return $published;
    }

    /**
     * The most played of the last 30 days, skips left out; the latest
     * played first among equals.
     *
     * @return list<int>
     */
    private function heavyRotation(int $userId): array
    {
        return $this->ids($this->db->select(
            'SELECT t.id FROM track_plays tp JOIN tracks t ON t.id = tp.track_id
             WHERE tp.user_id = ? AND tp.created_at > ? AND ' . TrackPlayRepository::NOT_SKIPPED . ' AND ' . Mixes::LONG_ENOUGH . '
             GROUP BY t.id ORDER BY COUNT(*) DESC, MAX(tp.id) DESC LIMIT ' . self::SIZE,
            [$userId, $this->ago('-30 days'), Mixes::MIN_LENGTH_MS],
        ));
    }

    /**
     * Liked, or once played three times or more, and not played for six
     * months, which takes in liked tracks never played. Liked first, then the
     * once heaviest, at random among equals.
     *
     * @return list<int>
     */
    private function rediscover(int $userId): array
    {
        $rows = $this->db->select(
            'SELECT t.id, CASE WHEN tl.track_id IS NULL THEN 0 ELSE 1 END AS liked, COALESCE(p.plays, 0) AS plays
             FROM tracks t
             LEFT JOIN (SELECT track_id, COUNT(*) AS plays, MAX(created_at) AS last_played FROM track_plays
                        WHERE user_id = ? GROUP BY track_id) p ON p.track_id = t.id
             LEFT JOIN track_likes tl ON tl.track_id = t.id AND tl.user_id = ?
             WHERE (tl.track_id IS NOT NULL OR COALESCE(p.plays, 0) >= 3)
               AND (p.last_played IS NULL OR p.last_played < ?)
               AND ' . Mixes::LONG_ENOUGH,
            [$userId, $userId, $this->ago('-6 months'), Mixes::MIN_LENGTH_MS],
        );

        // Shuffled, then a stable sort: the random order survives only
        // between equals, which is what Echo's trailing RAND() did.
        $rows = $this->dealer->shuffle($rows);
        usort($rows, static fn (array $a, array $b): int => [(int) $b['liked'], (int) $b['plays']] <=> [(int) $a['liked'], (int) $a['plays']]);

        return array_slice($this->ids($rows), 0, self::SIZE);
    }

    /**
     * Added in the last 30 days and played at most once, newest first.
     *
     * @return list<int>
     */
    private function freshArrivals(int $userId): array
    {
        return $this->ids($this->db->select(
            'SELECT t.id FROM tracks t LEFT JOIN track_plays tp ON tp.track_id = t.id AND tp.user_id = ?
             WHERE t.created_at > ? AND ' . Mixes::LONG_ENOUGH . '
             GROUP BY t.id HAVING COUNT(tp.id) <= 1 ORDER BY t.id DESC LIMIT ' . self::SIZE,
            [$userId, $this->ago('-30 days'), Mixes::MIN_LENGTH_MS],
        ));
    }

    /**
     * The decades the listener plays, each given its share of the mix by
     * its share of their plays, filled at random from that decade and
     * shuffled together.
     *
     * @return list<int>
     */
    private function timeMachine(int $userId): array
    {
        $decades = $this->db->select(
            'SELECT al.year - (al.year % 10) AS decade, COUNT(*) AS plays
             FROM track_plays tp JOIN tracks t ON t.id = tp.track_id JOIN albums al ON al.id = t.album_id
             WHERE tp.user_id = ? AND al.year >= 1000
             GROUP BY al.year - (al.year % 10) ORDER BY plays DESC, decade',
            [$userId],
        );

        $total = array_sum(array_map(static fn (array $row): int => (int) $row['plays'], $decades));

        if ($total === 0) {
            return [];
        }

        $picked = [];

        foreach ($decades as $row) {
            $take = (int) round(self::SIZE * (int) $row['plays'] / $total);

            if ($take < 1) {
                continue;
            }

            $decade = (int) $row['decade'];
            $ids = $this->ids($this->db->select(
                'SELECT t.id FROM tracks t JOIN albums al ON al.id = t.album_id
                 WHERE al.year BETWEEN ? AND ? AND ' . Mixes::LONG_ENOUGH,
                [$decade, $decade + 9, Mixes::MIN_LENGTH_MS],
            ));
            $picked = [...$picked, ...array_slice($this->dealer->shuffle($ids), 0, $take)];
        }

        return array_slice($this->dealer->shuffle($picked), 0, self::SIZE);
    }

    /**
     * A time-of-day mix: the artists and genres the listener plays inside
     * the band, the tracks they play most in it first, then the rest of
     * those artists and genres at random. Nothing when the band has too
     * little history to say anything.
     *
     * @param list<array{track: int, skipped: bool, hour: int, artist: int, genre: ?string}> $plays
     * @return list<int>
     */
    private function hourBand(array $plays, int $from, int $to): array
    {
        $band = array_filter($plays, static fn (array $p): bool => $p['hour'] >= $from && $p['hour'] <= $to);

        if (count($band) < self::MIN_BAND_PLAYS) {
            return [];
        }

        $artists = [];
        $genres = [];
        $counted = [];

        foreach ($band as $p) {
            if ($p['genre'] !== null && $p['genre'] !== '' && $p['genre'] !== 'Unknown') {
                $genres[$p['genre']] = ($genres[$p['genre']] ?? 0) + 1;
            }

            if (!$p['skipped']) {
                $artists[$p['artist']] = ($artists[$p['artist']] ?? 0) + 1;
                $counted[$p['track']] = ($counted[$p['track']] ?? 0) + 1;
            }
        }

        $artists = array_slice(self::top($artists), 0, 15);
        $genres = array_slice(self::top($genres), 0, 5);

        if ($artists === [] && $genres === []) {
            return [];
        }

        $where = [];
        $params = [];

        if ($artists !== []) {
            $where[] = 't.artist_id IN (' . Placeholders::list($artists) . ')';
            $params = [...$params, ...$artists];
        }

        if ($genres !== []) {
            $where[] = 'al.genre IN (' . Placeholders::list($genres) . ')';
            // A genre that reads as a number came back from array keys as an int.
            $params = [...$params, ...array_map('strval', $genres)];
        }

        $ids = $this->dealer->shuffle($this->ids($this->db->select(
            'SELECT t.id FROM tracks t JOIN albums al ON al.id = t.album_id
             WHERE (' . implode(' OR ', $where) . ') AND ' . Mixes::LONG_ENOUGH,
            [...$params, Mixes::MIN_LENGTH_MS],
        )));
        usort($ids, static fn (int $a, int $b): int => ($counted[$b] ?? 0) <=> ($counted[$a] ?? 0));

        return array_slice($ids, 0, self::SIZE);
    }

    /**
     * Every play the listener has, with the hour on their clock.
     *
     * @return list<array{track: int, skipped: bool, hour: int, artist: int, genre: ?string}>
     */
    private function plays(int $userId, DateTimeZone $zone): array
    {
        $rows = $this->db->select(
            'SELECT tp.track_id, tp.skipped, tp.created_at, t.artist_id, al.genre
             FROM track_plays tp JOIN tracks t ON t.id = tp.track_id JOIN albums al ON al.id = t.album_id
             WHERE tp.user_id = ?',
            [$userId],
        );

        $utc = new DateTimeZone('UTC');

        return array_map(static fn (array $row): array => [
            'track' => (int) $row['track_id'],
            'skipped' => (int) $row['skipped'] === 1,
            'hour' => (int) (new DateTimeImmutable((string) $row['created_at'], $utc))->setTimezone($zone)->format('G'),
            'artist' => (int) $row['artist_id'],
            'genre' => $row['genre'] === null ? null : (string) $row['genre'],
        ], $rows);
    }

    /**
     * Keys by count, highest first; the key breaks a tie.
     *
     * @template K of int|string
     * @param array<K, int> $counts
     * @return list<K>
     */
    private static function top(array $counts): array
    {
        uksort($counts, static fn (int|string $a, int|string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return array_keys($counts);
    }

    private function ago(string $modify): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->modify($modify)->format('Y-m-d H:i:s');
    }

    /**
     * @param array<array-key, array<string, mixed>> $rows
     * @return list<int>
     */
    private function ids(array $rows): array
    {
        return array_values(array_map(static fn (array $row): int => (int) $row['id'], $rows));
    }
}
