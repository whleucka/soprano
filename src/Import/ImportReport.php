<?php

declare(strict_types=1);

namespace App\Import;

/** What an import did, or would have done. */
final readonly class ImportReport
{
    /**
     * @param array<string, int> $counts what was written, by kind, in the order it was
     * @param int $unmatched Echo's tracks the library does not have
     * @param list<string> $missing the Echo paths among those that someone's plays, likes or playlists pointed at
     */
    public function __construct(
        public array $counts,
        public int $unmatched,
        public array $missing,
        public bool $dryRun,
    ) {}

    public function count(string $what): int
    {
        return $this->counts[$what] ?? 0;
    }
}
