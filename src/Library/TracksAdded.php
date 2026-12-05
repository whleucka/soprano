<?php

declare(strict_types=1);

namespace App\Library;

/**
 * Dispatched once at the end of a sync that added tracks. Everything a new
 * track needs after it is in the library (lyrics, artist images, transcoding,
 * audio features) starts from here, as queued jobs, so the sync itself only
 * ever reads tags.
 */
final readonly class TracksAdded
{
    /** @param list<int> $trackIds */
    public function __construct(public array $trackIds) {}
}
