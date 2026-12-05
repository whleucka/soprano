<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Jobs\LookUpLyrics;
use App\Repositories\TrackLyricsRepository;
use Hydra\Queue\Contracts\QueueInterface;
use Hydra\Scheduler\Contracts\TaskInterface;
use Psr\Clock\ClockInterface;

/**
 * The backstop for lookups the sync's event did not get to: a job that ran
 * out of tries, or tracks imported before the event existed. Nightly, a
 * thousand at most, about seventeen minutes of LRCLIB at its pace; a large
 * backlog drains over several nights.
 */
final class QueueMissingLyrics implements TaskInterface
{
    public const PER_NIGHT = 1000;

    public function __construct(
        private readonly TrackLyricsRepository $lyrics,
        private readonly QueueInterface $queue,
        private readonly ClockInterface $clock,
    ) {}

    public function run(): void
    {
        $before = $this->clock->now()->modify('-1 hour')->format('Y-m-d H:i:s');

        foreach ($this->lyrics->unchecked(self::PER_NIGHT, $before) as $id) {
            $this->queue->push(LookUpLyrics::class, ['track' => $id]);
        }
    }
}
