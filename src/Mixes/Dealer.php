<?php

declare(strict_types=1);

namespace App\Mixes;

use Random\Randomizer;

/**
 * Deals a queue from a pool of candidate tracks, the two ways Echo did, with
 * a cap on tracks per artist so no one artist takes over:
 *
 * - sample(): weight sets each track's odds of being drawn, not its place.
 *   Each track draws the race key -ln(U)/weight and the smallest keys win
 *   (Efraimidis and Spirakis), which samples without replacement in
 *   proportion to weight: a favourite is likelier, and the long tail is
 *   always in play. The stations deal this way.
 * - rank(): score plus a random jitter, best first. A favourite nearly
 *   always makes it, and the jitter only reorders near-ties. Artist radio
 *   deals this way.
 *
 * The randomness comes from the container's Randomizer, so a test seeds it
 * and gets the same deal every run.
 */
final readonly class Dealer
{
    public function __construct(private Randomizer $random) {}

    /**
     * @param array<int, int> $artists track id => artist id: the pool
     * @param array<int, float> $weights track id => weight, above 0
     * @return list<int> track ids
     */
    public function sample(array $artists, array $weights, int $size, int $perArtist): array
    {
        $keys = [];

        foreach ($artists as $track => $artist) {
            // 1 - [0, 1) is (0, 1], so the log never sees 0.
            $keys[$track] = -log(1.0 - $this->random->nextFloat()) / $weights[$track];
        }

        asort($keys);

        return $this->cap(array_keys($keys), $artists, $size, $perArtist);
    }

    /**
     * @param array<int, int> $artists track id => artist id: the pool
     * @param array<int, float> $scores track id => score; missing is 0
     * @return list<int> track ids
     */
    public function rank(array $artists, array $scores, float $jitter, int $size, int $perArtist): array
    {
        $keys = [];

        foreach (array_keys($artists) as $track) {
            $keys[$track] = ($scores[$track] ?? 0.0) + $this->random->nextFloat() * $jitter;
        }

        arsort($keys);

        return $this->cap(array_keys($keys), $artists, $size, $perArtist);
    }

    /**
     * @template T
     * @param array<T> $items
     * @return list<T>
     */
    public function shuffle(array $items): array
    {
        return $this->random->shuffleArray(array_values($items));
    }

    /**
     * @param list<int> $ordered
     * @param array<int, int> $artists
     * @return list<int>
     */
    private function cap(array $ordered, array $artists, int $size, int $perArtist): array
    {
        $out = [];
        $per = [];

        foreach ($ordered as $track) {
            $artist = $artists[$track];

            if (($per[$artist] ?? 0) >= $perArtist) {
                continue;
            }

            $per[$artist] = ($per[$artist] ?? 0) + 1;
            $out[] = $track;

            if (count($out) >= $size) {
                break;
            }
        }

        return $out;
    }
}
