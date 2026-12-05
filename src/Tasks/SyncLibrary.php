<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Library\LibrarySync;
use Hydra\Scheduler\Contracts\TaskInterface;
use Psr\Log\LoggerInterface;

/**
 * The library sync, every five minutes. A pass over an unchanged library
 * stats each file and opens none of them, so most runs cost a directory walk.
 * The scheduler's lock keeps a long first import from overlapping the next tick.
 */
final class SyncLibrary implements TaskInterface
{
    public function __construct(
        private readonly LibrarySync $sync,
        private readonly LoggerInterface $log,
    ) {}

    public function run(): void
    {
        $result = $this->sync->sync();

        if (!$result->ok()) {
            throw new \RuntimeException((string) $result->error);
        }

        if ($result->added + $result->updated + $result->removed + $result->failed > 0) {
            $this->log->info('Library synced: {summary}', ['summary' => $result->summary()]);
        }
    }
}
