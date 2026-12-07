<?php

declare(strict_types=1);

namespace App\Tests\Unit\Listening;

use App\Listening\Wrapped;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Wrapped::class)]
final class WrappedTest extends TestCase
{
    public function test_every_hour_is_in_exactly_one_part_of_the_day(): void
    {
        $hours = array_merge(...array_column(Wrapped::DAYPARTS, 'hours'));
        sort($hours);

        $this->assertSame(range(0, 23), $hours);
    }

    public function test_the_part_of_the_day_with_most_plays_and_its_busiest_hour(): void
    {
        $byHour = array_fill(0, 24, 0);
        $byHour[23] = 5;
        $byHour[1] = 6;
        $byHour[9] = 4;

        $part = Wrapped::daypart($byHour);

        $this->assertNotNull($part);
        $this->assertSame('night', $part['key']);
        $this->assertSame(73, $part['share']);
        $this->assertSame('1 am', $part['peak_hour']);
        $this->assertNull(Wrapped::daypart(array_fill(0, 24, 0)));
    }

    public function test_the_longest_streak_is_the_latest_of_equals_and_needs_two_days(): void
    {
        $this->assertSame(
            ['days' => 3, 'from' => 'Mar 30', 'to' => 'Apr 1'],
            Wrapped::longestStreak(['2026-01-05', '2026-01-06', '2026-01-07', '2026-04-01', '2026-03-31', '2026-03-30', '2026-03-31']),
        );
        $this->assertNull(Wrapped::longestStreak(['2026-01-05', '2026-01-07']));
        $this->assertNull(Wrapped::longestStreak([]));
    }

    public function test_hour_labels(): void
    {
        $this->assertSame(['12 am', '1 am', '11 am', '12 pm', '1 pm', '11 pm'], array_map(Wrapped::hourLabel(...), [0, 1, 11, 12, 13, 23]));
    }

    public function test_the_season_straddles_new_year(): void
    {
        $at = static fn (string $d): DateTimeImmutable => new DateTimeImmutable($d);

        $this->assertFalse(Wrapped::isSeason($at('2026-11-30')));
        $this->assertTrue(Wrapped::isSeason($at('2026-12-01')));
        $this->assertTrue(Wrapped::isSeason($at('2027-01-15')));
        $this->assertFalse(Wrapped::isSeason($at('2027-01-16')));
        $this->assertSame(2026, Wrapped::seasonYear($at('2026-12-20')));
        $this->assertSame(2026, Wrapped::seasonYear($at('2027-01-31')));
        $this->assertSame(2027, Wrapped::seasonYear($at('2027-02-01')));
    }

    public function test_a_year_begins_at_the_listeners_midnight(): void
    {
        $this->assertSame(['2026-01-01 04:00:00', '2027-01-01 04:00:00'], Wrapped::bounds(2026, new DateTimeZone('America/Halifax')));
        $this->assertSame(['2025-12-31 15:00:00', '2026-12-31 15:00:00'], Wrapped::bounds(2026, new DateTimeZone('Asia/Tokyo')));
    }

    public function test_the_listening_age_is_read_from_the_median_release_year(): void
    {
        // 15 plays: the 8th is from 2006, so 18 then is 38 in 2026.
        $age = Wrapped::listeningAge([1975 => 2, 2004 => 3, 2006 => 5, 2008 => 4, 2025 => 1], 2026);

        $this->assertSame(['age' => 38, 'from' => 2004, 'to' => 2008, 'middle' => 2006], $age);
    }

    public function test_a_cluster_of_recent_releases_does_not_outvote_a_spread_of_older_ones(): void
    {
        // The busiest five years are 2022-2026, but most plays are older.
        $age = Wrapped::listeningAge([1999 => 15, 2001 => 15, 2005 => 15, 2008 => 15, 2012 => 15, 2024 => 20, 2025 => 20], 2026);

        $this->assertNotNull($age);
        $this->assertSame(2008, $age['middle']);
        $this->assertSame(36, $age['age']);
    }

    public function test_this_years_music_alone_makes_a_listener_who_just_came_of_age(): void
    {
        $age = Wrapped::listeningAge([2026 => 20], 2026);

        $this->assertNotNull($age);
        $this->assertSame([2026, 2026, 18], [$age['from'], $age['to'], $age['age']]);
    }

    public function test_no_listening_age_from_too_few_dated_plays_or_impossible_years(): void
    {
        $this->assertNull(Wrapped::listeningAge([1999 => Wrapped::AGE_MIN_PLAYS - 1], 2026));
        $this->assertNull(Wrapped::listeningAge([2031 => 50, 1066 => 50], 2026));
        $this->assertNull(Wrapped::listeningAge([], 2026));
    }

    public function test_one_release_year_is_the_listening_age_of_its_own(): void
    {
        $age = Wrapped::listeningAge([1996 => 10], 2026);

        $this->assertNotNull($age);
        $this->assertSame([1996, 1996, 1996, 48], [$age['from'], $age['to'], $age['middle'], $age['age']]);
    }
}
