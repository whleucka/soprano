<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Config\LibraryConfig;
use App\Library\Transcoder;
use App\Repositories\TrackTranscodeRepository;
use Hydra\Queue\Contracts\JobInterface;

/**
 * Brings one track's Opus encode up to date: made when the source needs one
 * and it is missing, made again when the source or its gain has moved on,
 * left alone otherwise. A track that needs no encode is recorded as such, so
 * an .m4a is probed once.
 *
 * ffmpeg failing throws, and the queue tries again.
 */
final class EncodeTrack implements JobInterface
{
    public function __construct(
        private readonly TrackTranscodeRepository $transcodes,
        private readonly Transcoder $transcoder,
        private readonly LibraryConfig $library,
    ) {}

    public function handle(array $payload): void
    {
        $id = (int) ($payload['track'] ?? 0);
        $source = $this->transcodes->source($id);
        $file = $source === null ? '' : "{$this->library->path}/{$source['path']}";

        // Gone from the database or the disk: the sync deletes the row, and
        // the nightly prune the encode.
        if ($source === null || !is_file($file)) {
            return;
        }

        $state = $this->transcodes->find($id);
        $sameSource = $state !== null && $state['mtime'] === $source['mtime'];
        $force = (bool) ($payload['force'] ?? false);

        if ($sameSource && !$state['needed']) {
            return;
        }

        if ($sameSource && !$force && TrackTranscodeRepository::sameGain($state['gain'], $source['gain']) && is_file($this->transcoder->file($source['hash']))) {
            return;
        }

        if (!$sameSource && !$this->transcoder->needed($file)) {
            $this->transcoder->forget($source['hash']);
            $this->transcodes->record($id, false, $source['mtime'], null, null);

            return;
        }

        $bytes = $this->transcoder->encode($file, $source['hash'], $source['gain']);
        $this->transcodes->record($id, true, $source['mtime'], $source['gain'], $bytes);
    }
}
