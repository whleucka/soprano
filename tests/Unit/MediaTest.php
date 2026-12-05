<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\View\Media;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Media::class)]
final class MediaTest extends TestCase
{
    /** @return iterable<string, array{?int, string}> */
    public static function durations(): iterable
    {
        yield 'unknown' => [null, ''];
        yield 'nonsense' => [-1, ''];
        yield 'zero' => [0, '0:00'];
        yield 'seconds pad' => [61_999, '1:01'];
        yield 'long song' => [599_000, '9:59'];
        yield 'past the hour' => [3_729_000, '1:02:09'];
    }

    #[DataProvider('durations')]
    public function test_a_length_reads_as_a_player_shows_it(?int $ms, string $expected): void
    {
        $this->assertSame($expected, Media::duration($ms));
    }

    public function test_a_runtime_is_hours_and_minutes(): void
    {
        $this->assertSame('0 min', Media::runtime(-5));
        $this->assertSame('42 min', Media::runtime(42 * 60_000 + 59_000));
        $this->assertSame('1 h 5 min', Media::runtime(65 * 60_000));
    }
}
