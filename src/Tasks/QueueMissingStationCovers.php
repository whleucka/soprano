<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Jobs\FetchStationCover;
use App\Repositories\RadioRepository;
use Hydra\Queue\Contracts\QueueInterface;
use Hydra\Scheduler\Contracts\TaskInterface;

/**
 * Nightly, a job for each radio station whose cover has not been copied
 * here yet. A station tried once without success is left alone.
 */
final class QueueMissingStationCovers implements TaskInterface
{
    public const PER_NIGHT = 500;

    public function __construct(
        private readonly RadioRepository $radio,
        private readonly QueueInterface $queue,
    ) {}

    public function run(): void
    {
        foreach ($this->radio->withoutImage(self::PER_NIGHT) as $id) {
            $this->queue->push(FetchStationCover::class, ['station' => $id]);
        }
    }
}
