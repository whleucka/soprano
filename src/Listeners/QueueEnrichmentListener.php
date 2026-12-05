<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Jobs\AnalyzeTrack;
use App\Jobs\EncodeTrack;
use App\Jobs\FindArtistImage;
use App\Jobs\LookUpLyrics;
use App\Library\TracksAdded;
use App\Library\Essentia;
use App\Repositories\ArtistRepository;
use Hydra\Queue\Contracts\QueueInterface;

/**
 * Queues what new tracks need: an analysis, an encode check and a lyrics
 * lookup for each track, and an image lookup for each of their artists never
 * looked for.
 *
 * The analysis goes first: its loudness is the gain an untagged track is
 * encoded with, so with the queue taken in order the encode has it already.
 */
final class QueueEnrichmentListener
{
    public function __construct(
        private readonly QueueInterface $queue,
        private readonly ArtistRepository $artists,
        private readonly Essentia $essentia,
    ) {}

    public function __invoke(TracksAdded $event): void
    {
        $analyze = $this->essentia->available();

        foreach ($event->trackIds as $id) {
            if ($analyze) {
                $this->queue->push(AnalyzeTrack::class, ['track' => $id]);
            }

            $this->queue->push(EncodeTrack::class, ['track' => $id]);
            $this->queue->push(LookUpLyrics::class, ['track' => $id]);
        }

        foreach ($this->artists->uncheckedOfTracks($event->trackIds) as $id) {
            $this->queue->push(FindArtistImage::class, ['artist' => $id]);
        }
    }
}
