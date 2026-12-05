<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Jobs\LookUpLyrics;
use App\Library\TracksAdded;
use Hydra\Queue\Contracts\QueueInterface;

/** Queues what each new track needs, one job per track and kind. */
final class QueueEnrichmentListener
{
    public function __construct(private readonly QueueInterface $queue) {}

    public function __invoke(TracksAdded $event): void
    {
        foreach ($event->trackIds as $id) {
            $this->queue->push(LookUpLyrics::class, ['track' => $id]);
        }
    }
}
