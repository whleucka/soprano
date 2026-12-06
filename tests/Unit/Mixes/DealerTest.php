<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mixes;

use App\Mixes\Dealer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

#[CoversClass(Dealer::class)]
final class DealerTest extends TestCase
{
    public function test_a_sample_takes_each_track_once_and_caps_each_artist(): void
    {
        $dealer = new Dealer(new Randomizer(new Mt19937(7)));
        // Tracks 1-10 by artist 1, 11-20 by artist 2.
        $artists = [];

        foreach (range(1, 20) as $track) {
            $artists[$track] = $track <= 10 ? 1 : 2;
        }

        $deal = $dealer->sample($artists, array_fill_keys(range(1, 20), 1.0), 8, 3);

        $this->assertCount(6, $deal, 'two artists at three each');
        $this->assertSame($deal, array_values(array_unique($deal)));
        $this->assertCount(3, array_filter($deal, static fn (int $t): bool => $t <= 10));
    }

    public function test_weight_sets_the_odds_not_the_place(): void
    {
        $dealer = new Dealer(new Randomizer(new Mt19937(42)));
        $artists = array_fill_keys(range(1, 10), 1);
        $weights = array_fill_keys(range(1, 10), 1.0);
        $weights[1] = 9.0;
        $first = array_fill_keys(range(1, 10), 0);

        for ($i = 0; $i < 2000; $i++) {
            $first[$dealer->sample($artists, $weights, 1, 10)[0]]++;
        }

        // Track 1 holds 9 of the 18 units of weight: drawn first about half
        // the time, and the others still get their turn.
        $this->assertGreaterThan(850, $first[1]);
        $this->assertLessThan(1150, $first[1]);

        foreach (range(2, 10) as $track) {
            $this->assertGreaterThan(50, $first[$track], "track {$track} is still drawn");
        }
    }

    public function test_a_rank_without_jitter_is_best_first(): void
    {
        $dealer = new Dealer(new Randomizer(new Mt19937(1)));

        $this->assertSame([3, 1, 2], $dealer->rank([1 => 1, 2 => 1, 3 => 1], [1 => 2.0, 2 => 1.0, 3 => 5.0], 0.0, 10, 10));
        $this->assertSame([3], $dealer->rank([1 => 1, 2 => 1, 3 => 1], [3 => 5.0], 0.0, 1, 10));
    }

    public function test_the_same_seed_deals_the_same(): void
    {
        $artists = array_fill_keys(range(1, 50), 1);
        $weights = array_fill_keys(range(1, 50), 1.0);

        $this->assertSame(
            (new Dealer(new Randomizer(new Mt19937(3))))->sample($artists, $weights, 20, 50),
            (new Dealer(new Randomizer(new Mt19937(3))))->sample($artists, $weights, 20, 50),
        );
    }
}
