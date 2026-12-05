<?php

declare(strict_types=1);

namespace App\Entities;

/**
 * One row of artists: someone an album is by, or a track is performed by.
 *
 * Unlike the skeleton's write-only entities this one carries its id: every
 * page that shows an artist links to it. hash is public, the route handle,
 * which the generator took for a secret by its name.
 */
final readonly class Artist
{
    public function __construct(
        public string $hash,
        public string $name,
        public ?string $musicbrainzId,
        public ?string $image,
        public ?string $imageCheckedAt,
        // The database's: null on an entity that has not been written yet.
        public ?int $id = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {}
}
