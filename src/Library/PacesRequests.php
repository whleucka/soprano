<?php

declare(strict_types=1);

namespace App\Library;

/**
 * At most one request per $intervalUs to a service that asks for it
 * (MusicBrainz and LRCLIB ask for one a second). The last call is static, so
 * it is shared by every instance in the process: one worker, one pace. Each
 * class that uses this keeps its own, since they are different services.
 */
trait PacesRequests
{
    private static float $lastCall = 0.0;

    private function pace(): void
    {
        $wait = (int) (self::$lastCall * 1_000_000 + $this->intervalUs - microtime(true) * 1_000_000);

        if ($wait > 0) {
            usleep($wait);
        }

        self::$lastCall = microtime(true);
    }
}
