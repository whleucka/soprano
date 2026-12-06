<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Player\Queue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

#[CoversClass(Queue::class)]
final class QueueTest extends TestCase
{
    private function random(): Randomizer
    {
        return new Randomizer(new Mt19937(7));
    }

    private function album(int $index = 0, string $repeat = Queue::REPEAT_OFF, bool $shuffle = false): Queue
    {
        return (new Queue(repeat: $repeat, shuffle: $shuffle))->replace([10, 11, 12, 13], $index, 'album', $this->random());
    }

    /**
     * Every track the walk visits from the start until it stops or comes back.
     *
     * @return list<int>
     */
    private static function play(Queue $queue, bool $auto = true): array
    {
        $seen = [$queue->current()];

        for ($i = 0; $i < 10; $i++) {
            [$queue, $track] = $queue->advance(true, $auto);

            if ($track === null || $track === $seen[0]) {
                break;
            }

            $seen[] = $track;
        }

        return $seen;
    }

    public function test_an_album_plays_through_and_stops_with_repeat_off(): void
    {
        $queue = $this->album();

        $this->assertSame([10, 11, 12, 13], self::play($queue));
        [, $after] = $this->album(3)->advance(true, true);
        $this->assertNull($after);
        $this->assertNull($this->album(3)->peekNext());
    }

    public function test_pressing_next_at_the_end_wraps_whatever_the_repeat(): void
    {
        [$queue, $track] = $this->album(3)->advance(true, false);

        $this->assertSame(10, $track);
        $this->assertSame(0, $queue->index);
        $this->assertSame(13, $this->album(0)->advance(false)[1], 'prev from the start wraps too');
    }

    public function test_repeat_all_wraps_and_repeat_one_stays(): void
    {
        $this->assertSame(10, $this->album(3, Queue::REPEAT_ALL)->advance(true, true)[1]);
        $this->assertSame(12, $this->album(2, Queue::REPEAT_ONE)->advance(true, true)[1]);
        $this->assertSame(13, $this->album(2, Queue::REPEAT_ONE)->advance(true, false)[1], 'next still moves on repeat one');
        $this->assertSame(12, $this->album(2, Queue::REPEAT_ONE)->peekNext());
    }

    public function test_a_lone_track_advances_only_on_repeat_all(): void
    {
        $one = (new Queue())->replace([5]);

        $this->assertNull($one->advance(true, true)[1]);
        $this->assertNull($one->advance(true, false)[1]);
        $this->assertSame(5, $one->withRepeat(Queue::REPEAT_ALL)->advance(true, true)[1]);
    }

    public function test_shuffle_plays_everything_once_starting_from_the_current_track(): void
    {
        $queue = $this->album(2, shuffle: true);

        $walk = self::play($queue);
        $this->assertSame(12, $walk[0]);
        $this->assertEqualsCanonicalizing([10, 11, 12, 13], $walk);
        $this->assertSame($walk[1], $queue->peekNext(), 'the preload agrees with the move');
    }

    public function test_prev_under_shuffle_walks_back_through_what_played(): void
    {
        [$queue, $second] = $this->album(0, shuffle: true)->advance();
        [$queue, $third] = $queue->advance();
        [, $back] = $queue->advance(false);

        $this->assertNotSame($second, $third);
        $this->assertSame($second, $back);
    }

    public function test_jumping_under_shuffle_deals_a_walk_from_the_new_track(): void
    {
        $queue = $this->album(0, shuffle: true)->jump(3, $this->random());

        $this->assertSame(13, $queue->current());
        $this->assertSame(3, $queue->order[0] ?? null);
        $this->assertEqualsCanonicalizing([10, 11, 12, 13], self::play($queue));
    }

    public function test_play_next_and_add_keep_the_walk_whole(): void
    {
        $queue = $this->album(0, shuffle: true)->add(99, next: true)->add(98);

        $this->assertSame([10, 99, 11, 12, 13, 98], $queue->tracks);
        $this->assertSame(99, $queue->peekNext(), 'play next is next, even shuffled');
        $this->assertEqualsCanonicalizing([10, 11, 12, 13, 98, 99], self::play($queue));
    }

    public function test_add_many_skips_what_is_queued(): void
    {
        $queue = $this->album()->addMany([11, 20, 21, 20]);

        $this->assertSame([10, 11, 12, 13, 20, 21], $queue->tracks);
    }

    public function test_removing_keeps_the_position_on_the_same_track(): void
    {
        $queue = $this->album(2)->remove([10]);

        $this->assertSame([11, 12, 13], $queue->tracks);
        $this->assertSame(12, $queue->current());

        $removedCurrent = $this->album(2)->remove([12]);
        $this->assertSame(13, $removedCurrent->current(), 'what slid into its place');

        $last = $this->album(3)->remove([13]);
        $this->assertSame(12, $last->current());
    }

    public function test_removing_under_shuffle_keeps_the_walk_over_the_rest(): void
    {
        $queue = $this->album(1, shuffle: true)->remove([12, 13]);

        $this->assertSame([10, 11], $queue->tracks);
        $this->assertEqualsCanonicalizing([0, 1], $queue->order ?? []);
        $this->assertSame(11, $queue->current());
    }

    public function test_a_track_from_outside_goes_in_after_the_current_one(): void
    {
        $queue = $this->album(1)->playOne(50);

        $this->assertSame([10, 11, 50, 12, 13], $queue->tracks);
        $this->assertSame(50, $queue->current());
        $this->assertSame(12, $queue->peekNext());
        $this->assertSame(11, $queue->advance(false)[1], 'prev walks back into the queue');

        $this->assertSame(3, $this->album(1)->playOne(13)->index, 'a queued track is jumped to');
        $this->assertSame([7], (new Queue())->playOne(7)->tracks);
    }

    public function test_repeat_cycles_and_shuffle_toggles(): void
    {
        $queue = $this->album(1);

        $this->assertSame(Queue::REPEAT_ALL, $queue->cycleRepeat()->repeat);
        $this->assertSame(Queue::REPEAT_OFF, $queue->cycleRepeat()->cycleRepeat()->cycleRepeat()->repeat);

        $on = $queue->toggleShuffle($this->random());
        $this->assertTrue($on->shuffle);
        $this->assertSame(1, $on->order[0] ?? null);
        $this->assertNull($on->toggleShuffle()->order);
    }

    public function test_it_survives_the_session_and_a_malformed_one(): void
    {
        $queue = $this->album(2, Queue::REPEAT_ONE, true);

        $this->assertEquals($queue, Queue::fromArray($queue->toArray()));
        $this->assertEquals(new Queue(), Queue::fromArray('nonsense'));
        $this->assertSame(1, Queue::fromArray(['tracks' => [1, 2], 'index' => 9])->index, 'clamped to the last track');
        $this->assertSame(Queue::REPEAT_OFF, Queue::fromArray(['tracks' => [1], 'repeat' => 'sometimes'])->repeat);
    }

    public function test_a_walk_that_no_longer_fits_is_dealt_again(): void
    {
        $broken = new Queue([1, 2, 3], 0, true, Queue::REPEAT_OFF, [0]);

        $this->assertEqualsCanonicalizing([1, 2, 3], self::play($broken));
    }

    public function test_around_lists_what_played_and_what_comes_in_playing_order(): void
    {
        $this->assertSame(['earlier' => [0, 1], 'upcoming' => [3]], $this->album(2)->around());
        $this->assertSame(['earlier' => [], 'upcoming' => []], (new Queue())->around());

        // With shuffle, the walk: the positions after the current one in it.
        $shuffled = $this->album(1, shuffle: true);
        $walk = $shuffled->order;
        $this->assertNotNull($walk);
        $at = (int) array_search(1, $walk, true);
        $this->assertSame(['earlier' => array_slice($walk, 0, $at), 'upcoming' => array_slice($walk, $at + 1)], $shuffled->around());
        // And what comes is what next plays.
        $this->assertSame($shuffled->tracks[$shuffled->around()['upcoming'][0]], $shuffled->peekNext());
    }

    public function test_clearing_keeps_only_the_track_playing(): void
    {
        $kept = $this->album(2, Queue::REPEAT_ALL, true)->keepCurrent();

        $this->assertSame([12], $kept->tracks);
        $this->assertSame(0, $kept->index);
        $this->assertSame([0], $kept->order);
        $this->assertSame(Queue::REPEAT_ALL, $kept->repeat);
        $this->assertSame('album', $kept->source);
        $this->assertSame([], (new Queue())->keepCurrent()->tracks);
    }
}
