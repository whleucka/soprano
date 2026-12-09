<?php

declare(strict_types=1);

namespace App\Mixes;

use Hydra\Cache\Contracts\StoreInterface;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\Placeholders;

/**
 * Mood and activity stations built from audio features (track_features,
 * filled by the Essentia backfill) crossed with the listener's affinity:
 * a station's filter picks the pool, and the Dealer samples a queue from it
 * with affinity setting each track's odds.
 *
 * Thresholds are percentiles of this library, not fixed numbers: d75 is the
 * 75th percentile of danceability here, l25 the 25th of loudness, and so on,
 * so "danceable" means more danceable than most of this library and a
 * station keeps its character as the library grows. BPM stays absolute,
 * since tempo is a musical fact, and is matched with its half or double
 * because the extractor can jump an octave.
 *
 * Echo resolved the thresholds with MariaDB's PERCENTILE_CONT and filtered in
 * SQL; here both are PHP over one read of the features, which is the same
 * answer (PERCENTILE_CONT's linear interpolation) on any database. A missing
 * feature fails every test it is in, as NULL did in Echo's WHERE.
 *
 * Stations are dealt fresh on each play and never saved. The station
 * definitions and their reasoning are Echo's.
 */
final readonly class Stations
{
    public const SIZE = 200;

    /** A tenth of the queue, so a few very danceable artists cannot fill Party. */
    public const PER_ARTIST = 20;

    /**
     * Affinity is a weight: a never-heard track weighs BASE, so a like (+3)
     * makes a track four times likelier rather than certain; FLOOR keeps a
     * much-skipped track rare rather than impossible.
     */
    private const BASE = 1.0;

    private const FLOOR = 0.15;

    /**
     * How long the home page may count on the pool counts. Counting reads
     * every analysed track (about half a second at 30,000) and only decides
     * whether an empty station is hidden; the counts move only as the
     * analysis works through the library. Echo kept them an hour.
     */
    private const POOLS_TTL = 6 * 3600;

    /**
     * slug => what the listener sees. `hours` is a [start, end) window of the
     * listener's local clock, which may wrap midnight, used only to suggest
     * one station as the right-now pick; the timed windows tile the day.
     *
     * @var array<string, array{name: string, icon: string, blurb: string, hours?: array{int, int}}>
     */
    public const STATIONS = [
        'party' => ['name' => 'Party', 'icon' => 'bi-cup-straw', 'blurb' => 'Danceable and upbeat', 'hours' => [17, 21]],
        'feel-good' => ['name' => 'Feel Good', 'icon' => 'bi-sun', 'blurb' => 'Bright, bouncy, major-key', 'hours' => [6, 12]],
        'steady' => ['name' => 'Steady', 'icon' => 'bi-water', 'blurb' => 'Even-keeled, nothing jarring', 'hours' => [12, 17]],
        'chill' => ['name' => 'Chill', 'icon' => 'bi-moon-stars', 'blurb' => 'Quieter, low-key listening', 'hours' => [21, 23]],
        'wind-down' => ['name' => 'Wind Down', 'icon' => 'bi-cloud-moon', 'blurb' => 'Soft and slow, lights off', 'hours' => [23, 6]],
        'rainy-day' => ['name' => 'Rainy Day', 'icon' => 'bi-cloud-drizzle', 'blurb' => 'Minor-key and moody'],
        'full-throttle' => ['name' => 'Full Throttle', 'icon' => 'bi-lightning-charge', 'blurb' => 'Loud, fast and abrasive'],
        'workout' => ['name' => 'Workout', 'icon' => 'bi-heart-pulse', 'blurb' => 'Driving and relentless'],
        'dynamics' => ['name' => 'Dynamics', 'icon' => 'bi-soundwave', 'blurb' => 'Wide range, room to breathe'],
        'deep-cuts' => ['name' => 'Deep Cuts', 'icon' => 'bi-compass', 'blurb' => "Never played, by artists you're into"],
    ];

    /** @var array<string, array{string, float}> threshold => [feature, percentile] */
    private const PERCENTILES = [
        'd40' => ['danceability', 0.40], 'd60' => ['danceability', 0.60], 'd75' => ['danceability', 0.75],
        'l25' => ['loudness', 0.25], 'l40' => ['loudness', 0.40], 'l50' => ['loudness', 0.50], 'l75' => ['loudness', 0.75],
        'e50' => ['energy', 0.50],
        'z60' => ['zcr', 0.60],
        'dc40' => ['dynamics', 0.40], 'dc75' => ['dynamics', 0.75],
    ];

    public function __construct(
        private ConnectionInterface $db,
        private StoreInterface $cache,
        private Affinity $affinity,
        private Dealer $dealer,
    ) {}

    /**
     * The stations with something to play, the right-now pick first and
     * flagged. A station whose pool is empty is left out: a button that
     * cannot play anything is worse than none. Deep Cuts is counted on its
     * feature filter alone, so it stays even for someone it would deal
     * nothing to; that check is per listener and not worth a query per page.
     *
     * @return array<string, array{name: string, icon: string, blurb: string, now: bool}>
     */
    public function available(int $hour): array
    {
        $pools = $this->cache->get('mixes.station-pools');

        if (!is_array($pools)) {
            $pools = $this->pools();
            $this->cache->put('mixes.station-pools', $pools, self::POOLS_TTL);
        }

        $out = [];

        foreach (self::STATIONS as $slug => $station) {
            if (($pools[$slug] ?? 0) > 0) {
                $out[$slug] = ['name' => $station['name'], 'icon' => $station['icon'], 'blurb' => $station['blurb'], 'now' => false];
            }
        }

        $now = self::suggestedFor($hour, array_keys($out));

        if ($now !== null) {
            $out[$now]['now'] = true;
            $out = [$now => $out[$now]] + $out;
        }

        return $out;
    }

    /**
     * The station to suggest at this hour of the listener's day: the one
     * whose window holds it; when that one has nothing to play, the first
     * timed station that does, then the first at all. Null only when
     * nothing is eligible.
     *
     * @param list<string>|null $eligible null: every station
     */
    public static function suggestedFor(int $hour, ?array $eligible = null): ?string
    {
        $ok = static fn (string $slug): bool => $eligible === null || in_array($slug, $eligible, true);

        foreach (self::STATIONS as $slug => $station) {
            if (!isset($station['hours']) || !$ok($slug)) {
                continue;
            }

            [$start, $end] = $station['hours'];

            if ($start <= $end ? $hour >= $start && $hour < $end : $hour >= $start || $hour < $end) {
                return $slug;
            }
        }

        if ($eligible === null) {
            return null;
        }

        foreach (self::STATIONS as $slug => $station) {
            if (isset($station['hours']) && $ok($slug)) {
                return $slug;
            }
        }

        return $eligible[0] ?? null;
    }

    /**
     * A fresh queue from the station for this listener: track ids, empty
     * for an unknown station or one with nothing analysed to play.
     *
     * @return list<int>
     */
    public function deal(string $slug, int $userId): array
    {
        if (!isset(self::STATIONS[$slug])) {
            return [];
        }

        $features = $this->features();
        $thresholds = self::thresholds($features);

        if ($thresholds === null) {
            return [];
        }

        $taste = $this->affinity->of($userId);
        $familiar = $slug === 'deep-cuts' ? $this->familiarArtists($taste) : [];
        $artists = [];
        $weights = [];

        foreach ($features as $track => $f) {
            if (!self::matches($slug, $f, $thresholds)) {
                continue;
            }

            // Deep Cuts is the one station on history, not sound: never
            // played, by an artist already played or liked. Nearly all of a
            // library is unplayed, so the familiar artist is what makes it a
            // recommendation and not a shuffle.
            if ($slug === 'deep-cuts' && (isset($taste->played[$track]) || !isset($familiar[$f['artist']]))) {
                continue;
            }

            $artists[$track] = $f['artist'];
            $weights[$track] = max(self::FLOOR, $taste->score($track) + self::BASE);
        }

        return $this->dealer->sample($artists, $weights, self::SIZE, self::PER_ARTIST);
    }

    /**
     * How many tracks each station could deal from, before any listener's
     * history. All zeros before anything has been analysed.
     *
     * @return array<string, int>
     */
    public function pools(): array
    {
        $features = $this->features();
        $thresholds = self::thresholds($features);
        $pools = array_fill_keys(array_keys(self::STATIONS), 0);

        if ($thresholds === null) {
            return $pools;
        }

        foreach ($features as $f) {
            foreach (array_keys(self::STATIONS) as $slug) {
                if (self::matches($slug, $f, $thresholds)) {
                    $pools[$slug]++;
                }
            }
        }

        return $pools;
    }

    /**
     * The percentile thresholds over the analysed tracks, by PERCENTILE_CONT's
     * rule: linear interpolation at p × (n − 1) of the sorted values. Null
     * before anything has been analysed.
     *
     * @param array<int, array<string, mixed>> $features
     * @return array<string, float>|null
     */
    public static function thresholds(array $features): ?array
    {
        if ($features === []) {
            return null;
        }

        $columns = [];

        foreach ($features as $f) {
            foreach (['danceability', 'loudness', 'energy', 'zcr', 'dynamics'] as $column) {
                if ($f[$column] !== null) {
                    $columns[$column][] = (float) $f[$column];
                }
            }
        }

        $thresholds = [];

        foreach (self::PERCENTILES as $name => [$column, $p]) {
            $values = $columns[$column] ?? [];

            if ($values === []) {
                // Nothing to compare against: NAN fails every comparison, as
                // a NULL threshold would have.
                $thresholds[$name] = NAN;

                continue;
            }

            sort($values);
            $at = $p * (count($values) - 1);
            $low = (int) floor($at);
            $high = (int) ceil($at);
            $thresholds[$name] = $values[$low] + ($values[$high] - $values[$low]) * ($at - $low);
        }

        return $thresholds;
    }

    /**
     * Whether one track's features fit the station. Each filter is Echo's
     * WHERE clause, threshold for threshold.
     *
     * @param array<string, mixed> $f
     * @param array<string, float> $t
     */
    public static function matches(string $slug, array $f, array $t): bool
    {
        $bpm = $f['bpm'];
        $dance = $f['danceability'];
        $loud = $f['loudness'];
        $energy = $f['energy'];
        $zcr = $f['zcr'];
        $dyn = $f['dynamics'];
        $scale = $f['scale'];

        $fast = $bpm !== null && ($bpm >= 120 || $bpm * 2 >= 150);

        return match ($slug) {
            'party' => self::ge($dance, $t['d75']) && self::tempo($bpm, 95, 170),
            'feel-good' => self::ge($dance, $t['d40']) && self::lt($dance, $t['d75']) && $scale === 'major'
                && self::tempo($bpm, 100, 165) && self::ge($loud, $t['l25']),
            // Mid-loud and never moving: the loudness floor keeps it apart from Chill.
            'steady' => self::gt($loud, $t['l40']) && self::lt($loud, $t['l75']) && self::lt($dance, $t['d60'])
                && self::lt($dyn, $t['dc40']) && self::lt($zcr, $t['z60']),
            'chill' => self::lt($dance, $t['d40']) && self::le($loud, $t['l40']),
            'wind-down' => self::lt($dance, $t['d40']) && self::le($loud, $t['l25']) && self::lt($bpm, 115),
            'rainy-day' => $scale === 'minor' && self::le($loud, $t['l50']) && self::lt($dance, $t['d60']),
            // Full Throttle and Workout split loud-and-fast by timbre: high
            // zcr is abrasive, low is smooth; Workout also wants no quiet
            // passages to break stride.
            'full-throttle' => self::ge($loud, $t['l75']) && self::ge($energy, $t['e50']) && $fast && self::ge($zcr, $t['z60']),
            'workout' => self::ge($loud, $t['l75']) && self::ge($energy, $t['e50']) && $fast && self::lt($zcr, $t['z60']) && self::lt($dyn, $t['dc40']),
            // Records that still have quiet passages; the loudness ceiling
            // keeps brickwalled masters out.
            'dynamics' => self::ge($dyn, $t['dc75']) && self::le($loud, $t['l50']),
            'deep-cuts' => true,
            default => false,
        };
    }

    // Every comparison fails on a missing feature, as NULL does in SQL.
    // Methods, not closures: matches() runs once per track per station.

    private static function ge(?float $v, float $x): bool
    {
        return $v !== null && $v >= $x;
    }

    private static function gt(?float $v, float $x): bool
    {
        return $v !== null && $v > $x;
    }

    private static function lt(?float $v, float $x): bool
    {
        return $v !== null && $v < $x;
    }

    private static function le(?float $v, float $x): bool
    {
        return $v !== null && $v <= $x;
    }

    /** In the range, or half of it is: the extractor can read a tempo an octave up. */
    private static function tempo(?float $v, float $lo, float $hi): bool
    {
        return $v !== null && (($v >= $lo && $v <= $hi) || ($v / 2 >= $lo && $v / 2 <= $hi));
    }

    /**
     * Every analysed track long enough for a mix, with what the filters read.
     *
     * @return array<int, array{artist: int, bpm: ?float, danceability: ?float, loudness: ?float, energy: ?float, zcr: ?float, dynamics: ?float, scale: ?string}>
     */
    private function features(): array
    {
        $rows = $this->db->select(
            'SELECT tf.track_id, t.artist_id, tf.bpm, tf.danceability, tf.avg_loudness_db, tf.energy, tf.zcr, tf.dyn_complexity, tf.key_scale
             FROM track_features tf JOIN tracks t ON t.id = tf.track_id
             WHERE tf.error IS NULL AND ' . Mixes::LONG_ENOUGH,
            [Mixes::MIN_LENGTH_MS],
        );

        $float = static fn (mixed $v): ?float => $v === null ? null : (float) $v;
        $out = [];

        foreach ($rows as $row) {
            $out[(int) $row['track_id']] = [
                'artist' => (int) $row['artist_id'],
                'bpm' => $float($row['bpm']),
                'danceability' => $float($row['danceability']),
                'loudness' => $float($row['avg_loudness_db']),
                'energy' => $float($row['energy']),
                'zcr' => $float($row['zcr']),
                'dynamics' => $float($row['dyn_complexity']),
                'scale' => $row['key_scale'] === null ? null : (string) $row['key_scale'],
            ];
        }

        return $out;
    }

    /**
     * Artists with a track the listener has played or liked.
     *
     * @return array<int, true>
     */
    private function familiarArtists(Taste $taste): array
    {
        $ids = array_keys($taste->played + $taste->liked);
        $artists = [];

        foreach (Placeholders::chunks($ids) as $chunk) {
            $in = Placeholders::list($chunk);

            foreach ($this->db->select("SELECT DISTINCT artist_id FROM tracks WHERE id IN ({$in})", $chunk) as $row) {
                $artists[(int) $row['artist_id']] = true;
            }
        }

        return $artists;
    }
}
