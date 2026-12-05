<?php

declare(strict_types=1);

namespace App\View;

use Hydra\Filesystem\Contracts\PublicStorageInterface;

/**
 * What the library pages print for a cover, an artist's picture or a length.
 * Shared with every template, so a page hands over the stored key and the
 * template asks for the URL.
 */
final readonly class Media
{
    public function __construct(private PublicStorageInterface $disk) {}

    /** The URL of a cover or artist picture on the public disk, or null to draw the placeholder. */
    public function url(?string $key): ?string
    {
        return $key === null || $key === '' ? null : $this->disk->url($key);
    }

    /** A track's length as a player shows it: 3:05, or 1:02:09 past the hour. */
    public static function duration(?int $ms): string
    {
        if ($ms === null || $ms < 0) {
            return '';
        }

        $seconds = intdiv($ms, 1000);
        $hours = intdiv($seconds, 3600);

        return $hours > 0
            ? sprintf('%d:%02d:%02d', $hours, intdiv($seconds % 3600, 60), $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /** A run of tracks summed up: "1 h 5 min", or "42 min". */
    public static function runtime(int $ms): string
    {
        $minutes = intdiv(max(0, $ms), 60_000);
        $hours = intdiv($minutes, 60);

        return $hours > 0 ? sprintf('%d h %d min', $hours, $minutes % 60) : sprintf('%d min', $minutes);
    }
}
