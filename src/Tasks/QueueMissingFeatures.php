<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Jobs\AnalyzeTrack;
use App\Library\Essentia;
use App\Repositories\TrackFeatureRepository;
use Hydra\Queue\Contracts\QueueInterface;
use Hydra\Scheduler\Contracts\TaskInterface;

/**
 * The backstop for tracks the sync's event did not get to. Nightly, two
 * hundred at most: about fifteen seconds each on Echo's server, so under an
 * hour of the worker. A large backlog drains over several nights, or at once
 * with soprano:features. Nothing to do where Essentia is not installed.
 */
final class QueueMissingFeatures implements TaskInterface
{
    public const PER_NIGHT = 200;

    public function __construct(
        private readonly TrackFeatureRepository $features,
        private readonly Essentia $essentia,
        private readonly QueueInterface $queue,
    ) {}

    public function run(): void
    {
        if (!$this->essentia->available()) {
            return;
        }

        foreach ($this->features->missing(self::PER_NIGHT) as $id) {
            $this->queue->push(AnalyzeTrack::class, ['track' => $id]);
        }
    }
}
