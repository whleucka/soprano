<?php

declare(strict_types=1);

namespace App\Library;

use Hydra\Filesystem\Contracts\PublicStorageInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * An album's cover: found in the file or beside it, stored on the public disk,
 * and summed up as one colour the player can tint itself with.
 *
 * Stored as the bytes it came in, not re-encoded: Echo wrote every cover out as
 * a PNG, which made a 200 KB JPEG a 2 MB file. The disk names it from what the
 * bytes are. Sizes for the page are the image package's job, in P6.
 */
final class CoverArt
{
    public const DIRECTORY = 'covers';

    /** Folder images, in the order a rip is likely to name the front cover. */
    private const NAMES = ['cover', 'folder', 'front', 'album', 'albumart'];
    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** 4000x4000: about 64 MB decoded, the most a 128 MB worker can spare. */
    private const MAX_DECODE_PIXELS = 16_000_000;

    public function __construct(
        private readonly PublicStorageInterface $disk,
        private readonly StreamFactoryInterface $streams,
    ) {}

    /**
     * Embedded art first, then a folder image, skipping either when GD cannot
     * decode it: a corrupt embedded picture should not hide a good cover.jpg.
     *
     * @return array{key: string, color: ?string}|null null when there is no usable cover
     */
    public function store(?string $embedded, string $directory): ?array
    {
        foreach ([$embedded, $this->folderImage($directory)] as $bytes) {
            if ($bytes === null) {
                continue;
            }

            $size = @getimagesizefromstring($bytes);

            if ($size === false || $size[0] < 1 || $size[1] < 1) {
                continue;
            }

            // GD holds ~4 bytes a pixel once decoded: a poster-sized PNG would
            // take the worker's whole memory_limit. Kept, but not sampled.
            $color = null;

            if ($size[0] * $size[1] <= self::MAX_DECODE_PIXELS) {
                $image = @imagecreatefromstring($bytes);

                if ($image === false) {
                    continue;
                }

                $color = self::dominantColor($image);
            }

            $key = $this->disk->put(self::DIRECTORY, $this->streams->createStream($bytes));

            return ['key' => $key, 'color' => $color];
        }

        return null;
    }

    public function forget(string $key): void
    {
        $this->disk->delete($key);
    }

    /**
     * The commonest colour on a 32x32 thumbnail, in buckets of 5 bits per
     * channel, ignoring near-black and near-white so letterboxing and a white
     * sleeve do not win. Null for a cover that is nothing else.
     */
    public static function dominantColor(\GdImage $image): ?string
    {
        $size = 32;
        $small = imagecreatetruecolor($size, $size);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $size, $size, imagesx($image), imagesy($image));

        $buckets = [];

        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $rgb = (int) imagecolorat($small, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;

                if (max($r, $g, $b) < 25 || min($r, $g, $b) > 230) {
                    continue;
                }

                $key = (($r >> 3) << 10) | (($g >> 3) << 5) | ($b >> 3);
                $buckets[$key] ??= [0, 0, 0, 0];
                $buckets[$key][0]++;
                $buckets[$key][1] += $r;
                $buckets[$key][2] += $g;
                $buckets[$key][3] += $b;
            }
        }

        if ($buckets === []) {
            return null;
        }

        usort($buckets, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        [$count, $r, $g, $b] = $buckets[0];

        return sprintf('#%02x%02x%02x', intdiv($r, $count), intdiv($g, $count), intdiv($b, $count));
    }

    /** Matched without regard to case: rips say Cover.JPG as often as cover.jpg. */
    private function folderImage(string $directory): ?string
    {
        $entries = is_dir($directory) ? (@scandir($directory) ?: []) : [];
        $lookup = [];

        foreach ($entries as $entry) {
            $lookup[strtolower($entry)] = $entry;
        }

        foreach (self::NAMES as $name) {
            foreach (self::EXTENSIONS as $extension) {
                $entry = $lookup["{$name}.{$extension}"] ?? null;

                if ($entry === null) {
                    continue;
                }

                $bytes = @file_get_contents($directory . '/' . $entry);

                if (is_string($bytes) && $bytes !== '') {
                    return $bytes;
                }
            }
        }

        return null;
    }
}
