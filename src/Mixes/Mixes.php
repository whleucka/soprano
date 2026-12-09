<?php

declare(strict_types=1);

namespace App\Mixes;

/**
 * What every generated queue shares.
 */
final class Mixes
{
    /**
     * Nothing shorter than this goes in something generated: silence tracks
     * and interludes analyse fine and can score well (a silent track is very
     * "chill"). A track whose length is unknown is let through, as in Echo.
     */
    public const MIN_LENGTH_MS = 20_000;

    /** SQL over `tracks t`, bound to MIN_LENGTH_MS. */
    public const LONG_ENOUGH = '(t.length_ms IS NULL OR t.length_ms >= ?)';

    private function __construct() {}
}
