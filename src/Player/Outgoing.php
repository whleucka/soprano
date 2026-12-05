<?php

declare(strict_types=1);

namespace App\Player;

/** The play the player is leaving, and how far it got: sent with every move. */
final readonly class Outgoing
{
    public function __construct(
        public int $play,
        public int $positionMs,
        public ?int $durationMs = null,
    ) {}
}
