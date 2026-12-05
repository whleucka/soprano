<?php

declare(strict_types=1);

namespace App\Entities;

/**
 * One row of albums. artistId is the album artist: "Various Artists" on a
 * compilation, while each track says who performs it.
 *
 * Carries its id and its public hash, as Artist does.
 */
final readonly class Album
{
    public function __construct(
        public string $hash,
        public int $artistId,
        public string $title,
        public ?int $year,
        public ?string $genre,
        public ?string $cover,
        public ?string $dominantColor,
        public ?float $replaygainGain,
        public ?float $replaygainPeak,
        public ?string $musicbrainzId,
        // The database's: null on an entity that has not been written yet.
        public ?int $id = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {}
}
