<?php

declare(strict_types=1);

namespace App\Listening;

use App\Repositories\TrackPlayRepository;
use DateTimeImmutable;
use DateTimeZone;
use Hydra\Cache\Contracts\StoreInterface;
use Hydra\Database\Contracts\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * A listener's year in review, and their listening of all time, from
 * track_plays.
 *
 * The year's plays are fetched once (a timestamp and an artist each: a
 * heavy year is some tens of thousands of small rows) and counted in PHP, in
 * the listener's timezone rather than on the server's clock. That is
 * portable, and it is right: a play at 1 am in Halifax is a night owl's, not a 4 am early bird's. The
 * year's bounds are the listener's New Year too.
 *
 * A confirmed skip is not a play, but the seconds heard before
 * it still count as time listened.
 *
 * A heavy listener's year is about a second of queries, so review() and
 * allTime() are cached. A year still running is keyed on the listener's
 * newest play, like count and playlist count, so a play, a heart or a new
 * playlist shows at once; its hour TTL bounds what that key cannot see, a
 * skip or the seconds heard being filled in on the newest play. A year that
 * has ended cannot gain plays, so it is kept a day, through new listening.
 */
final readonly class Wrapped
{
    /** The earliest year a page is offered for. */
    public const FIRST_YEAR = 2000;

    public const MONTHS = [
        1 => 'January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December',
    ];

    /**
     * Listening by time of day, in local hours; night wraps past midnight.
     * Every hour is in exactly one part (WrappedTest holds that).
     */
    public const DAYPARTS = [
        'morning' => ['label' => 'Early Bird', 'icon' => 'bi-sunrise', 'blurb' => 'Mornings are when you press play', 'hours' => [5, 6, 7, 8, 9, 10]],
        'afternoon' => ['label' => 'Daytime Listener', 'icon' => 'bi-sun', 'blurb' => 'Your music keeps the workday moving', 'hours' => [11, 12, 13, 14, 15, 16]],
        'evening' => ['label' => 'Evening Unwinder', 'icon' => 'bi-sunset', 'blurb' => 'You save the good stuff for after hours', 'hours' => [17, 18, 19, 20, 21]],
        'night' => ['label' => 'Night Owl', 'icon' => 'bi-moon-stars', 'blurb' => 'The best listening happens after dark', 'hours' => [22, 23, 0, 1, 2, 3, 4]],
    ];

    /**
     * Listening age, after Spotify's: the age you would be now if the music
     * you played most came out when you were this old. It leans on the
     * "reminiscence bump", the music of our late teens staying ours.
     */
    public const COMING_OF_AGE = 18;

    /** Fewer plays with a release year than this and there is no age to tell. */
    public const AGE_MIN_PLAYS = 10;

    /** Seconds a review is kept: the year in progress, then one that has ended. */
    public const TTL_OPEN = 3600;

    public const TTL_CLOSED = 86400;

    public function __construct(
        private ConnectionInterface $db,
        private StoreInterface $cache,
        private ClockInterface $clock,
    ) {}

    /** The year a review covers now: this one, or last year all January. */
    public static function seasonYear(DateTimeImmutable $now): int
    {
        $year = (int) $now->format('Y');

        return (int) $now->format('n') === 1 ? $year - 1 : $year;
    }

    /** December 1 to January 15, when home offers the review. */
    public static function isSeason(DateTimeImmutable $now): bool
    {
        $month = (int) $now->format('n');

        return $month === 12 || ($month === 1 && (int) $now->format('j') <= 15);
    }

    /**
     * One year, January to December in $zone. `totals.plays` 0 means there
     * is nothing to show.
     *
     * @return array<string, mixed>
     */
    public function review(int $userId, int $year, DateTimeZone $zone): array
    {
        [$from, $to] = self::bounds($year, $zone);
        $closed = $to <= $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $key = $this->key('review', $userId, $year, $zone->getName(), $closed ? 'closed' : $this->fingerprint($userId));

        return $this->remember($key, $closed ? self::TTL_CLOSED : self::TTL_OPEN, fn (): array => $this->compute($userId, $year, $zone, $from, $to));
    }

    /** @return array<string, mixed> */
    private function compute(int $userId, int $year, DateTimeZone $zone, string $from, string $to): array
    {
        $byMonth = array_fill(1, 12, 0);
        $byHour = array_fill(0, 24, 0);
        $byDay = [];
        $artistMonths = [];

        foreach ($this->plays($userId, $from, $to) as $play) {
            $at = (new DateTimeImmutable($play['created_at'], new DateTimeZone('UTC')))->setTimezone($zone);
            $month = (int) $at->format('n');
            $byMonth[$month]++;
            $byHour[(int) $at->format('G')]++;
            $day = $at->format('Y-m-d');
            $byDay[$day] = ($byDay[$day] ?? 0) + 1;
            $key = $play['artist_id'] . ':' . $month;
            $artistMonths[$key] = ($artistMonths[$key] ?? 0) + 1;
        }

        $since = $this->since($userId, $year, $zone);
        $months = [];

        foreach ($byMonth as $m => $plays) {
            if ($since === null || $m >= $since['month']) {
                $months[] = ['month' => self::MONTHS[$m], 'plays' => $plays];
            }
        }

        $totals = $this->totals($userId, $from, $to);
        $totals['days'] = count($byDay);

        return [
            'year' => $year,
            'since' => $since,
            'totals' => $totals,
            'top_tracks' => $this->topTracks($userId, $from, $to),
            'top_artists' => $this->topArtists($userId, $from, $to),
            'top_albums' => $this->topAlbums($userId, $from, $to),
            'top_genres' => $this->topGenres($userId, $from, $to),
            'by_month' => $months,
            'by_month_max' => max(1, ...array_column($months, 'plays')),
            'by_hour' => $byHour,
            'by_hour_max' => max(1, ...$byHour),
            'peak_day' => self::peakDay($byDay),
            'obsession' => $this->obsession($artistMonths),
            'streak' => self::longestStreak(array_keys($byDay)),
            'daypart' => self::daypart($byHour),
            'listening_age' => self::listeningAge($this->releaseYears($userId, $from, $to), $year),
            'liked' => (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM track_likes WHERE user_id = ? AND created_at >= ? AND created_at < ?', [$userId, $from, $to])['n'] ?? 0),
        ];
    }

    /**
     * Listening of all time.
     *
     * @return array<string, mixed>
     */
    public function allTime(int $userId, DateTimeZone $zone): array
    {
        $key = $this->key('all-time', $userId, $zone->getName(), $this->fingerprint($userId));

        return $this->remember($key, self::TTL_OPEN, fn (): array => $this->computeAllTime($userId, $zone));
    }

    /**
     * What a profile shows of someone's listening (specs/people.md): all
     * time's totals, and their top artists and albums. Cached and keyed as
     * allTime() is, so a profile opened often costs a lookup.
     *
     * @return array{totals: array<string, mixed>, artists: list<array{hash: string, name: string, image: ?string, plays: int}>, albums: list<array{hash: string, title: string, artist: string, cover: ?string, plays: int}>}
     */
    public function profile(int $userId, DateTimeZone $zone): array
    {
        $key = $this->key('profile', $userId, $zone->getName(), $this->fingerprint($userId));

        /** @var array{totals: array<string, mixed>, artists: list<array{hash: string, name: string, image: ?string, plays: int}>, albums: list<array{hash: string, title: string, artist: string, cover: ?string, plays: int}>} */
        return $this->remember($key, self::TTL_OPEN, fn (): array => [
            'totals' => $this->allTime($userId, $zone),
            'artists' => $this->topArtists($userId, null, null, 6),
            'albums' => $this->topAlbums($userId, null, null, 6),
        ]);
    }

    /** @return array<string, mixed> */
    private function computeAllTime(int $userId, DateTimeZone $zone): array
    {
        $totals = $this->totals($userId, null, null);
        $first = $this->db->selectOne('SELECT MIN(created_at) AS first FROM track_plays WHERE user_id = ?', [$userId])['first'] ?? null;
        $artist = $this->topArtists($userId, null, null, 1)[0] ?? null;
        $genre = $this->topGenres($userId, null, null, 1)[0] ?? null;

        return $totals + [
            'likes' => (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM track_likes WHERE user_id = ?', [$userId])['n'] ?? 0),
            // Only playlists the listener made: the generated mixes have a slot.
            'playlists' => (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM playlists WHERE user_id = ? AND slot IS NULL', [$userId])['n'] ?? 0),
            'top_artist' => $artist,
            'top_genre' => $genre,
            'first_play' => $first === null ? null : (new DateTimeImmutable((string) $first, new DateTimeZone('UTC')))->setTimezone($zone)->format('F j, Y'),
        ];
    }

    /**
     * The years with a review to read, newest first: from the first play's
     * year to this one.
     *
     * @return list<int>
     */
    public function years(int $userId, DateTimeImmutable $now): array
    {
        $first = $this->db->selectOne('SELECT MIN(created_at) AS first FROM track_plays WHERE user_id = ?', [$userId])['first'] ?? null;
        $last = (int) $now->format('Y');
        $start = $first === null ? $last : max(self::FIRST_YEAR, min($last, (int) substr((string) $first, 0, 4)));

        return range($last, $start);
    }

    /**
     * The longest run of days in a row with a play; null below two days.
     *
     * @param list<string> $days Y-m-d, any order, repeats allowed
     * @return array{days: int, from: string, to: string}|null
     */
    public static function longestStreak(array $days): ?array
    {
        $days = array_values(array_unique($days));
        sort($days);
        $best = null;
        $start = $prev = null;
        $run = 0;

        foreach ($days as $d) {
            $day = new DateTimeImmutable($d);

            if ($prev !== null && $prev->modify('+1 day')->format('Y-m-d') === $day->format('Y-m-d')) {
                $run++;
            } else {
                $start = $day;
                $run = 1;
            }

            // >= keeps the latest of equally long streaks.
            if ($best === null || $run >= $best['days']) {
                $best = ['days' => $run, 'start' => $start, 'end' => $day];
            }

            $prev = $day;
        }

        if ($best === null || $best['days'] < 2) {
            return null;
        }

        return ['days' => $best['days'], 'from' => $best['start']->format('M j'), 'to' => $best['end']->format('M j')];
    }

    /**
     * The part of the day with the most plays, its share, and the busiest hour.
     *
     * @param array<int, int> $byHour plays by hour, 0 to 23
     * @return array{key: string, label: string, icon: string, blurb: string, share: int, peak_hour: string}|null
     */
    public static function daypart(array $byHour): ?array
    {
        $total = array_sum($byHour);

        if ($total <= 0) {
            return null;
        }

        $bestKey = 'morning';
        $bestPlays = -1;

        foreach (self::DAYPARTS as $key => $part) {
            $plays = 0;

            foreach ($part['hours'] as $h) {
                $plays += $byHour[$h] ?? 0;
            }

            if ($plays > $bestPlays) {
                $bestKey = $key;
                $bestPlays = $plays;
            }
        }

        $part = self::DAYPARTS[$bestKey];

        return [
            'key' => $bestKey,
            'label' => $part['label'],
            'icon' => $part['icon'],
            'blurb' => $part['blurb'],
            'share' => (int) round($bestPlays / $total * 100),
            'peak_hour' => self::hourLabel((int) array_search(max($byHour), $byHour, true)),
        ];
    }

    /**
     * The release year the plays centre on (their median), and the age of
     * someone who came of age then, as of $year. `from` and `to` hold the
     * middle half of the plays. A median, not the busiest few years: most
     * listening spreads over decades, and a run of this year's releases
     * (or remasters tagged with their reissue year) would otherwise outvote
     * everything else. Release years after $year (a mistagged file) and
     * before 1900 are left out.
     *
     * @param array<int, int> $playsByYear release year to plays
     * @return array{age: int, from: int, to: int, middle: int}|null
     */
    public static function listeningAge(array $playsByYear, int $year): ?array
    {
        $playsByYear = array_filter($playsByYear, static fn (int $plays, int $released): bool => $plays > 0 && $released >= 1900 && $released <= $year, ARRAY_FILTER_USE_BOTH);
        $total = array_sum($playsByYear);

        if ($total < self::AGE_MIN_PLAYS) {
            return null;
        }

        ksort($playsByYear);
        // The first release year by which a share of the plays is reached.
        $at = static function (float $share) use ($playsByYear, $total): int {
            $seen = 0;

            foreach ($playsByYear as $released => $plays) {
                $seen += $plays;

                if ($seen >= $share * $total) {
                    return $released;
                }
            }

            return (int) array_key_last($playsByYear);
        };
        $middle = $at(0.5);

        return [
            'age' => $year - $middle + self::COMING_OF_AGE,
            'from' => $at(0.25),
            'to' => $at(0.75),
            'middle' => $middle,
        ];
    }

    /** 0 is "12 am", 13 is "1 pm". */
    public static function hourLabel(int $hour): string
    {
        return ($hour % 12 === 0 ? 12 : $hour % 12) . ($hour < 12 ? ' am' : ' pm');
    }

    /**
     * The year's half-open bounds in UTC, as stored: [local Jan 1, next local Jan 1).
     *
     * @return array{string, string}
     */
    public static function bounds(int $year, DateTimeZone $zone): array
    {
        $utc = new DateTimeZone('UTC');
        $from = (new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year), $zone))->setTimezone($utc);
        $to = (new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year + 1), $zone))->setTimezone($utc);

        return [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')];
    }

    /**
     * @param callable(): array<string, mixed> $compute
     * @return array<string, mixed>
     */
    private function remember(string $key, int $ttl, callable $compute): array
    {
        $cached = $this->cache->get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $value = $compute();
        $this->cache->put($key, $value, $ttl);

        return $value;
    }

    /**
     * The key carries this file's hash: a deploy that changes what a review
     * holds, or how it is counted, must not be served the old shape for the
     * rest of a TTL.
     */
    private function key(string $what, int|string ...$parts): string
    {
        static $version = null;
        $version ??= substr((string) md5_file(__FILE__), 0, 8);

        return 'wrapped:' . $what . ':' . $version . ':' . implode(':', $parts);
    }

    /**
     * What a review in progress depends on that changes as someone listens:
     * three index-only lookups, against a second of counting.
     */
    private function fingerprint(int $userId): string
    {
        $row = $this->db->selectOne(
            'SELECT (SELECT MAX(id) FROM track_plays WHERE user_id = ?) AS play,
                    (SELECT COUNT(*) FROM track_likes WHERE user_id = ?) AS likes,
                    (SELECT COUNT(*) FROM playlists WHERE user_id = ? AND slot IS NULL) AS playlists',
            [$userId, $userId, $userId],
        ) ?? [];

        return sprintf('%d-%d-%d', (int) ($row['play'] ?? 0), (int) ($row['likes'] ?? 0), (int) ($row['playlists'] ?? 0));
    }

    /** @return list<array{created_at: string, artist_id: int}> */
    private function plays(int $userId, string $from, string $to): array
    {
        $rows = $this->db->select(
            'SELECT tp.created_at, t.artist_id FROM track_plays tp JOIN tracks t ON t.id = tp.track_id
             WHERE tp.user_id = ? AND tp.created_at >= ? AND tp.created_at < ? AND ' . TrackPlayRepository::NOT_SKIPPED,
            [$userId, $from, $to],
        );

        return array_map(static fn (array $r): array => ['created_at' => (string) $r['created_at'], 'artist_id' => (int) $r['artist_id']], $rows);
    }

    /**
     * Plays by release year: the track's own year, else its album's.
     *
     * @return array<int, int>
     */
    private function releaseYears(int $userId, string $from, string $to): array
    {
        $rows = $this->db->select(
            'SELECT COALESCE(NULLIF(t.year, 0), NULLIF(al.year, 0)) AS released, COUNT(*) AS plays
             FROM track_plays tp JOIN tracks t ON t.id = tp.track_id JOIN albums al ON al.id = t.album_id
             WHERE tp.user_id = ? AND tp.created_at >= ? AND tp.created_at < ? AND ' . TrackPlayRepository::NOT_SKIPPED . '
             GROUP BY COALESCE(NULLIF(t.year, 0), NULLIF(al.year, 0))',
            [$userId, $from, $to],
        );
        $years = [];

        foreach ($rows as $r) {
            if ($r['released'] !== null) {
                $years[(int) $r['released']] = (int) $r['plays'];
            }
        }

        return $years;
    }

    /**
     * When the listener's history begins, if inside this year: the month
     * chart starts there instead of with empty bars that read as silence.
     *
     * @return array{date: string, month: int}|null
     */
    private function since(int $userId, int $year, DateTimeZone $zone): ?array
    {
        $first = $this->db->selectOne('SELECT MIN(created_at) AS first FROM track_plays WHERE user_id = ?', [$userId])['first'] ?? null;

        if ($first === null) {
            return null;
        }

        $at = (new DateTimeImmutable((string) $first, new DateTimeZone('UTC')))->setTimezone($zone);

        return (int) $at->format('Y') === $year ? ['date' => $at->format('F j'), 'month' => (int) $at->format('n')] : null;
    }

    /**
     * @return array{where: string, params: list<int|string>}
     */
    private static function window(int $userId, ?string $from, ?string $to): array
    {
        return $from === null || $to === null
            ? ['where' => 'tp.user_id = ?', 'params' => [$userId]]
            : ['where' => 'tp.user_id = ? AND tp.created_at >= ? AND tp.created_at < ?', 'params' => [$userId, $from, $to]];
    }

    /** @return array{plays: int, minutes: int, hours: int, tracks: int, artists: int, albums: int, days: int} */
    private function totals(int $userId, ?string $from, ?string $to): array
    {
        $w = self::window($userId, $from, $to);
        $ns = TrackPlayRepository::NOT_SKIPPED;
        $row = $this->db->selectOne(
            "SELECT SUM(CASE WHEN {$ns} THEN 1 ELSE 0 END) AS plays,
                    COALESCE(SUM(COALESCE(tp.ms_played, t.length_ms)), 0) AS listened_ms,
                    COUNT(DISTINCT CASE WHEN {$ns} THEN tp.track_id END) AS tracks,
                    COUNT(DISTINCT CASE WHEN {$ns} THEN t.artist_id END) AS artists,
                    COUNT(DISTINCT CASE WHEN {$ns} THEN t.album_id END) AS albums,
                    COUNT(DISTINCT CASE WHEN {$ns} THEN SUBSTR(tp.created_at, 1, 10) END) AS days
             FROM track_plays tp JOIN tracks t ON t.id = tp.track_id
             WHERE {$w['where']}",
            $w['params'],
        ) ?? [];
        $minutes = intdiv((int) ($row['listened_ms'] ?? 0), 60_000);

        return [
            'plays' => (int) ($row['plays'] ?? 0),
            'minutes' => $minutes,
            'hours' => intdiv($minutes, 60),
            'tracks' => (int) ($row['tracks'] ?? 0),
            'artists' => (int) ($row['artists'] ?? 0),
            'albums' => (int) ($row['albums'] ?? 0),
            // UTC days; review() replaces it with the listener's own.
            'days' => (int) ($row['days'] ?? 0),
        ];
    }

    /** @return list<array{id: int, hash: string, title: string, artist: string, artist_hash: string, cover: ?string, plays: int}> */
    private function topTracks(int $userId, ?string $from, ?string $to, int $limit = 10): array
    {
        $w = self::window($userId, $from, $to);
        $rows = $this->db->select(
            'SELECT t.id, t.hash, t.title, ar.name AS artist, ar.hash AS artist_hash, al.cover, COUNT(*) AS plays
             FROM track_plays tp JOIN tracks t ON t.id = tp.track_id JOIN artists ar ON ar.id = t.artist_id JOIN albums al ON al.id = t.album_id
             WHERE ' . $w['where'] . ' AND ' . TrackPlayRepository::NOT_SKIPPED . '
             GROUP BY t.id, t.hash, t.title, ar.name, ar.hash, al.cover
             ORDER BY plays DESC, MAX(tp.id) DESC LIMIT ' . $limit,
            $w['params'],
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'hash' => (string) $r['hash'],
            'title' => (string) $r['title'],
            'artist' => (string) $r['artist'],
            'artist_hash' => (string) $r['artist_hash'],
            'cover' => $r['cover'] === null ? null : (string) $r['cover'],
            'plays' => (int) $r['plays'],
        ], $rows);
    }

    /** @return list<array{hash: string, name: string, image: ?string, plays: int}> */
    private function topArtists(int $userId, ?string $from, ?string $to, int $limit = 5): array
    {
        $w = self::window($userId, $from, $to);
        $rows = $this->db->select(
            'SELECT ar.hash, ar.name, ar.image, COUNT(*) AS plays
             FROM track_plays tp JOIN tracks t ON t.id = tp.track_id JOIN artists ar ON ar.id = t.artist_id
             WHERE ' . $w['where'] . ' AND ' . TrackPlayRepository::NOT_SKIPPED . '
             GROUP BY ar.id, ar.hash, ar.name, ar.image
             ORDER BY plays DESC, MAX(tp.id) DESC LIMIT ' . $limit,
            $w['params'],
        );

        return array_map(static fn (array $r): array => [
            'hash' => (string) $r['hash'],
            'name' => (string) $r['name'],
            'image' => $r['image'] === null ? null : (string) $r['image'],
            'plays' => (int) $r['plays'],
        ], $rows);
    }

    /** @return list<array{hash: string, title: string, artist: string, cover: ?string, plays: int}> */
    private function topAlbums(int $userId, ?string $from, ?string $to, int $limit = 6): array
    {
        $w = self::window($userId, $from, $to);
        $rows = $this->db->select(
            'SELECT al.hash, al.title, ar.name AS artist, al.cover, COUNT(*) AS plays
             FROM track_plays tp JOIN tracks t ON t.id = tp.track_id JOIN albums al ON al.id = t.album_id JOIN artists ar ON ar.id = al.artist_id
             WHERE ' . $w['where'] . ' AND ' . TrackPlayRepository::NOT_SKIPPED . '
             GROUP BY al.id, al.hash, al.title, ar.name, al.cover
             ORDER BY plays DESC, MAX(tp.id) DESC LIMIT ' . $limit,
            $w['params'],
        );

        return array_map(static fn (array $r): array => [
            'hash' => (string) $r['hash'],
            'title' => (string) $r['title'],
            'artist' => (string) $r['artist'],
            'cover' => $r['cover'] === null ? null : (string) $r['cover'],
            'plays' => (int) $r['plays'],
        ], $rows);
    }

    /** @return list<array{genre: string, plays: int}> */
    private function topGenres(int $userId, ?string $from, ?string $to, int $limit = 5): array
    {
        $w = self::window($userId, $from, $to);
        $rows = $this->db->select(
            "SELECT al.genre, COUNT(*) AS plays
             FROM track_plays tp JOIN tracks t ON t.id = tp.track_id JOIN albums al ON al.id = t.album_id
             WHERE {$w['where']} AND " . TrackPlayRepository::NOT_SKIPPED . " AND al.genre IS NOT NULL AND al.genre <> '' AND al.genre <> 'Unknown'
             GROUP BY al.genre
             ORDER BY plays DESC, MAX(tp.id) DESC LIMIT {$limit}",
            $w['params'],
        );

        return array_map(static fn (array $r): array => ['genre' => (string) $r['genre'], 'plays' => (int) $r['plays']], $rows);
    }

    /**
     * @param array<string, int> $byDay
     * @return array{date: string, plays: int}|null
     */
    private static function peakDay(array $byDay): ?array
    {
        if ($byDay === []) {
            return null;
        }

        // The latest of equally busy days.
        $peak = max($byDay);
        $days = array_keys($byDay, $peak, true);
        rsort($days);

        return ['date' => (new DateTimeImmutable($days[0]))->format('F j'), 'plays' => $peak];
    }

    /**
     * The artist and month with the most plays: "your March was all Nick Cave".
     *
     * @param array<string, int> $artistMonths "artistId:month" to plays
     * @return array{artist: string, hash: string, month: string, plays: int}|null
     */
    private function obsession(array $artistMonths): ?array
    {
        if ($artistMonths === []) {
            return null;
        }

        $plays = max($artistMonths);
        [$artistId, $month] = array_map(intval(...), explode(':', (string) array_search($plays, $artistMonths, true)));
        $artist = $this->db->selectOne('SELECT name, hash FROM artists WHERE id = ?', [$artistId]);

        return $artist === null ? null : ['artist' => (string) $artist['name'], 'hash' => (string) $artist['hash'], 'month' => self::MONTHS[$month], 'plays' => $plays];
    }
}
