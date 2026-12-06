<?php

declare(strict_types=1);

namespace App\Mixes;

/**
 * One listener's history, as the mixes read it: an affinity score per track,
 * and which tracks they have played or liked at all.
 */
final readonly class Taste
{
    /**
     * @param array<int, float> $scores track id => affinity; a track missing scores 0
     * @param array<int, true> $played every track with a play, skips included
     * @param array<int, true> $liked
     */
    public function __construct(
        public array $scores,
        public array $played,
        public array $liked,
    ) {}

    public function score(int $trackId): float
    {
        return $this->scores[$trackId] ?? 0.0;
    }
}
