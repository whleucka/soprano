<?php

declare(strict_types=1);

namespace App\Library;

/**
 * The gain that brings a track to reference loudness, in dB: its ReplayGain
 * tag when it has one, else Essentia's measured loudness mapped onto the same
 * scale, so the whole library levels and not only its tagged part.
 *
 * Baked into Opus encodes; applied by the player for files that stream as
 * they are (P4).
 */
final class Loudness
{
    /**
     * ReplayGain tags and Essentia's avg_loudness_db use different references.
     * Over Echo's library, on tracks with both, tag gain + loudness sat at
     * -24.2 dB with a standard deviation of about 1 dB.
     */
    public const ESSENTIA_REFERENCE_DB = -24.2;

    /** Peaks are not stored, so boosts stay small enough not to clip a quiet master; cuts are always safe. */
    public const MAX_BOOST_DB = 6.0;
    public const MAX_CUT_DB = -24.0;

    /** Null when neither is known: play it as it is. */
    public static function gainDb(?float $tagGain, ?float $essentiaLoudness): ?float
    {
        $gain = $tagGain ?? ($essentiaLoudness === null ? null : self::ESSENTIA_REFERENCE_DB - $essentiaLoudness);

        return $gain === null ? null : round(max(self::MAX_CUT_DB, min(self::MAX_BOOST_DB, $gain)), 2);
    }
}
