<?php

declare(strict_types=1);

namespace App\Player;

/**
 * Which file one listener is sent for one track, and the gain the player must
 * still apply to it in dB. An Opus encode carries its gain already, so its
 * clientGain is only the difference when the gain has moved since the encode.
 */
final readonly class Stream
{
    public const OPUS = 'opus';
    public const SOURCE = 'source';

    public function __construct(
        public string $variant,
        public string $file,
        public string $contentType,
        public float $clientGain,
        /** True when the track wants an Opus encode it does not have yet. */
        public bool $encodePending = false,
        /** The encode wanted is a data saver one, of a lossy track. */
        public bool $shrink = false,
    ) {}
}
