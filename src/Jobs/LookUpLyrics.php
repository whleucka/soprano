<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Config\LibraryConfig;
use App\Library\Identity;
use App\Library\Lrclib;
use App\Library\TagReader;
use App\Repositories\TrackLyricsRepository;
use App\Repositories\TrackRepository;
use Hydra\Queue\Contracts\JobInterface;

/**
 * Finds one track's lyrics: in the file's own tags first, then at LRCLIB.
 * Either way a row is written, so a miss is not looked for again; only a
 * failed request throws, and the queue retries it.
 */
final class LookUpLyrics implements JobInterface
{
    /** Names that are not a performer: LRCLIB would match them to nothing, or to the wrong song. */
    private const NOT_A_PERFORMER = [Identity::VARIOUS_ARTISTS, TagReader::UNKNOWN_ARTIST];

    public function __construct(
        private readonly TrackRepository $tracks,
        private readonly TrackLyricsRepository $lyrics,
        private readonly TagReader $reader,
        private readonly Lrclib $lrclib,
        private readonly LibraryConfig $library,
    ) {}

    public function handle(array $payload): void
    {
        $id = (int) ($payload['track'] ?? 0);
        $track = $this->tracks->describe($id);

        // Gone since it was queued, or already done by another lookup.
        if ($track === null || $this->lyrics->checked($id)) {
            return;
        }

        $embedded = $this->reader->read($this->library->path . '/' . $track['path'])?->lyrics;

        if ($embedded !== null) {
            $this->lyrics->record($id, $embedded, null);

            return;
        }

        $seconds = (int) round(($track['length_ms'] ?? 0) / 1000);

        // LRCLIB matches on title, artist and duration; without all three a
        // lookup is a guess.
        if ($seconds <= 0 || in_array($track['artist'], self::NOT_A_PERFORMER, true)) {
            $this->lyrics->record($id, null, null);

            return;
        }

        $found = $this->lrclib->find($track['title'], $track['artist'], $track['album'], $seconds);
        $this->lyrics->record($id, $found['plain'] ?? null, $found['synced'] ?? null);
    }
}
