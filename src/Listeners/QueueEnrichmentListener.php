<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Jobs\EncodeTrack;
use App\Jobs\FindArtistImage;
use App\Jobs\LookUpLyrics;
use App\Library\TracksAdded;
use App\Repositories\ArtistRepository;
use Hydra\Queue\Contracts\QueueInterface;

/**
 * Queues what new tracks need: an encode check and a lyrics lookup for each
 * track, and an image lookup for each of their artists never looked for.
 */
final class QueueEnrichmentListener
{
    public function __construct(
        private readonly QueueInterface $queue,
        private readonly ArtistRepository $artists,
    ) {}

    public function __invoke(TracksAdded $event): void
    {
        foreach ($event->trackIds as $id) {
            $this->queue->push(EncodeTrack::class, ['track' => $id]);
            $this->queue->push(LookUpLyrics::class, ['track' => $id]);
        }

        foreach ($this->artists->uncheckedOfTracks($event->trackIds) as $id) {
            $this->queue->push(FindArtistImage::class, ['artist' => $id]);
        }
    }
}
