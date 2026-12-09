<?php

declare(strict_types=1);

namespace App\Library;

/**
 * What one audio file says about itself, already settled: every fallback has
 * been applied, so sync stores these as they are.
 *
 * Two kinds of value sit side by side. albumYearTag and albumArtist are the
 * raw strings the album's hash is built from, kept exactly as Echo hashed
 * them so the Echo import joins on it; year and the rest are what is stored.
 */
final readonly class Tags
{
    public function __construct(
        public string $artist,
        public string $albumArtist,
        public string $album,
        public string $title,
        public ?int $trackNumber,
        public ?int $discNumber,
        public ?string $genre,
        public ?int $year,
        public string $albumYearTag,
        public ?int $lengthMs,
        public ?int $bitrate,
        public string $mimeType,
        public ?float $trackGain,
        public ?float $trackPeak,
        public ?float $albumGain,
        public ?float $albumPeak,
        public string $artistMbid,
        public string $albumMbid,
        public ?string $cover,
        public ?string $lyrics = null,
    ) {}
}
