<?php

declare(strict_types=1);

namespace App\Entities;

/**
 * One row of tracks: one audio file in the library. path is relative to the
 * library root, hash is md5(path), and artistId is who performs it (the album
 * artist is the album's).
 *
 * Carries its id and its public hash, as Artist does.
 */
final readonly class Track
{
    public function __construct(
        public string $hash,
        public int $albumId,
        public int $artistId,
        public string $path,
        public int $fileSize,
        public int $fileMtime,
        public string $mimeType,
        public string $title,
        public ?int $discNumber,
        public ?int $trackNumber,
        public ?int $lengthMs,
        public ?int $bitrate,
        public ?string $genre,
        public ?int $year,
        public ?float $replaygainGain,
        public ?float $replaygainPeak,
        // The database's: null on an entity that has not been written yet.
        public ?int $id = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {}
}
