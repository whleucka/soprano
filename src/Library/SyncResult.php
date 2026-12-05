<?php

declare(strict_types=1);

namespace App\Library;

/**
 * What one pass over the library did. unchanged counts the files whose size
 * and modification time matched, and so were not read at all.
 */
final readonly class SyncResult
{
    public function __construct(
        public int $scanned = 0,
        public int $added = 0,
        public int $updated = 0,
        public int $unchanged = 0,
        public int $removed = 0,
        public int $failed = 0,
        public ?string $error = null,
    ) {}

    public function ok(): bool
    {
        return $this->error === null;
    }

    public function summary(): string
    {
        return sprintf(
            'scanned %d, added %d, updated %d, unchanged %d, removed %d, failed %d',
            $this->scanned,
            $this->added,
            $this->updated,
            $this->unchanged,
            $this->removed,
            $this->failed,
        );
    }
}
