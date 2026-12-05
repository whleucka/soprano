<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Jobs\FindArtistImage;
use App\Repositories\ArtistRepository;
use Hydra\Queue\Contracts\QueueInterface;
use Hydra\Scheduler\Contracts\TaskInterface;

/**
 * The backstop for artists the sync's event did not get to. Nightly, five
 * hundred at most: up to four requests each, MusicBrainz at one a second.
 */
final class QueueMissingArtistImages implements TaskInterface
{
    public const PER_NIGHT = 500;

    public function __construct(
        private readonly ArtistRepository $artists,
        private readonly QueueInterface $queue,
    ) {}

    public function run(): void
    {
        foreach ($this->artists->withoutImage(self::PER_NIGHT) as $id) {
            $this->queue->push(FindArtistImage::class, ['artist' => $id]);
        }
    }
}
