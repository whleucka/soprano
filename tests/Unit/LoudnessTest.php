<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Library\Loudness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Loudness::class)]
final class LoudnessTest extends TestCase
{
    public function test_the_tag_wins_and_essentia_maps_onto_its_scale(): void
    {
        $this->assertSame(-7.3, Loudness::gainDb(-7.3, -10.0));
        $this->assertSame(-14.2, Loudness::gainDb(null, -10.0));
        $this->assertNull(Loudness::gainDb(null, null));
    }

    public function test_boosts_are_capped_harder_than_cuts(): void
    {
        $this->assertSame(Loudness::MAX_BOOST_DB, Loudness::gainDb(11.0, null));
        $this->assertSame(Loudness::MAX_CUT_DB, Loudness::gainDb(-40.0, null));
    }
}
