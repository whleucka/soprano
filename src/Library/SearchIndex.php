<?php

declare(strict_types=1);

namespace App\Library;

use App\Repositories\AlbumRepository;
use App\Repositories\ArtistRepository;
use App\Repositories\TrackRepository;

/**
 * Catches up the search text of rows that have none: the library from before
 * the columns, or rows an import wrote directly. A batch per call, so a large
 * library is caught up over a few sync ticks rather than in one.
 */
final readonly class SearchIndex
{
    public const BATCH = 5000;

    public function __construct(
        private TrackRepository $tracks,
        private AlbumRepository $albums,
        private ArtistRepository $artists,
    ) {}

    /** How many rows it filled. */
    public function fill(int $batch = self::BATCH): int
    {
        return $this->artists->fillSearch($batch) + $this->albums->fillSearch($batch) + $this->tracks->fillSearch($batch);
    }
}
