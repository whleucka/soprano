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

    /**
     * A play that counts as listening, over `track_plays tp`: not skipped,
     * or from before skips were recorded and closed with a duration. The
     * same rule as ListeningRepository's.
     */
    public const COUNTS = '(tp.skipped = 0 OR (tp.skipped IS NULL AND tp.ms_played IS NOT NULL))';

    /** Not a confirmed skip: what the nightly mixes count, as Echo's did. */
    public const NOT_SKIPPED = '(tp.skipped IS NULL OR tp.skipped = 0)';

    private function __construct() {}
}
