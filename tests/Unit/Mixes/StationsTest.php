<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mixes;

use App\Mixes\Stations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Stations::class)]
final class StationsTest extends TestCase
{
    public function test_thresholds_interpolate_as_percentile_cont_does(): void
    {
        // Danceability 1..5: the 40th percentile sits at 0.4 × 4 = 1.6 places
        // in, between 2 and 3.
        $features = [];

        foreach ([3, 1, 5, 2, 4] as $i => $d) {
            $features[$i + 1] = self::features(danceability: (float) $d, loudness: (float) -$d);
        }

        $t = Stations::thresholds($features);

        $this->assertNotNull($t);
        $this->assertEqualsWithDelta(2.6, $t['d40'], 1e-9);
        $this->assertEqualsWithDelta(4.0, $t['d75'], 1e-9);
        $this->assertEqualsWithDelta(-4.0, $t['l25'], 1e-9);
        $this->assertNan($t['e50'], 'no energy measured anywhere: nothing passes a test on it');
    }

    public function test_no_features_no_thresholds(): void
    {
        $this->assertNull(Stations::thresholds([]));
    }

    public function test_a_missing_feature_fails_the_filter_it_is_in(): void
    {
        $t = ['d40' => 0.5, 'd60' => 0.6, 'd75' => 0.7, 'l25' => -20.0, 'l40' => -15.0, 'l50' => -12.0, 'l75' => -8.0, 'e50' => 0.5, 'z60' => 0.1, 'dc40' => 3.0, 'dc75' => 5.0];

        $this->assertTrue(Stations::matches('party', self::features(danceability: 0.9, bpm: 128.0), $t));
        $this->assertTrue(Stations::matches('party', self::features(danceability: 0.9, bpm: 250.0), $t), 'half of 250 is in range: an octave jump');
        $this->assertFalse(Stations::matches('party', self::features(danceability: 0.9, bpm: null), $t));
        $this->assertFalse(Stations::matches('party', self::features(danceability: null, bpm: 128.0), $t));
        $this->assertTrue(Stations::matches('chill', self::features(danceability: 0.1, loudness: -30.0), $t));
        $this->assertFalse(Stations::matches('wind-down', self::features(danceability: 0.1, loudness: -30.0, bpm: null), $t));
        $this->assertTrue(Stations::matches('rainy-day', self::features(danceability: 0.1, loudness: -30.0, scale: 'minor'), $t));
        $this->assertFalse(Stations::matches('rainy-day', self::features(danceability: 0.1, loudness: -30.0, scale: 'major'), $t));
        $this->assertTrue(Stations::matches('deep-cuts', self::features(), $t));
        $this->assertFalse(Stations::matches('no-such-station', self::features(), $t));
    }

    public function test_full_throttle_and_workout_never_share_a_track(): void
    {
        $t = ['d40' => 0.5, 'd60' => 0.6, 'd75' => 0.7, 'l25' => -20.0, 'l40' => -15.0, 'l50' => -12.0, 'l75' => -8.0, 'e50' => 0.5, 'z60' => 0.1, 'dc40' => 3.0, 'dc75' => 5.0];

        foreach ([0.05, 0.1, 0.2] as $zcr) {
            $f = self::features(loudness: -5.0, energy: 0.9, bpm: 140.0, zcr: $zcr, dynamics: 1.0);
            $this->assertNotSame(Stations::matches('full-throttle', $f, $t), Stations::matches('workout', $f, $t), "zcr {$zcr}");
        }
    }

    /** @return iterable<string, array{int, string}> */
    public static function hours(): iterable
    {
        yield 'early morning' => [6, 'feel-good'];
        yield 'noon' => [12, 'steady'];
        yield 'evening' => [18, 'party'];
        yield 'late' => [22, 'chill'];
        yield 'before midnight' => [23, 'wind-down'];
        yield 'small hours' => [3, 'wind-down'];
    }

    #[DataProvider('hours')]
    public function test_the_right_now_pick_follows_the_clock(int $hour, string $station): void
    {
        $this->assertSame($station, Stations::suggestedFor($hour));
    }

    public function test_the_timed_stations_tile_the_day(): void
    {
        foreach (range(0, 23) as $hour) {
            $this->assertNotNull(Stations::suggestedFor($hour), "hour {$hour}");
        }
    }

    public function test_with_the_hours_station_empty_the_first_timed_one_stands_in(): void
    {
        $this->assertSame('feel-good', Stations::suggestedFor(18, ['feel-good', 'rainy-day']));
        $this->assertSame('rainy-day', Stations::suggestedFor(18, ['rainy-day', 'dynamics']));
        $this->assertNull(Stations::suggestedFor(18, []));
    }

    /** @return array{artist: int, bpm: ?float, danceability: ?float, loudness: ?float, energy: ?float, zcr: ?float, dynamics: ?float, scale: ?string} */
    private static function features(
        ?float $danceability = null,
        ?float $loudness = null,
        ?float $bpm = null,
        ?float $energy = null,
        ?float $zcr = null,
        ?float $dynamics = null,
        ?string $scale = null,
    ): array {
        return ['artist' => 1, 'bpm' => $bpm, 'danceability' => $danceability, 'loudness' => $loudness, 'energy' => $energy, 'zcr' => $zcr, 'dynamics' => $dynamics, 'scale' => $scale];
    }
}
