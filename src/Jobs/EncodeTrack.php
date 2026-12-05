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
 * `shrink` asks for an encode of a lossy track too, for a listener on data
 * saver (see Playback). It is recorded with needed = 0 and its size, so
 * nothing else is sent it, and a retag clears it like any other.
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

        $needed = $sameSource ? $state['needed'] : $this->transcoder->needed($file);
        $shrink = (bool) ($payload['shrink'] ?? false);

        if (!$needed && !$shrink) {
            // A lossy track. An encode made for data saver from an older file
            // goes with it; one made from this file stays.
            if (!$sameSource) {
                $this->transcoder->forget($source['hash']);
                $this->transcodes->record($id, false, $source['mtime'], null, null);
            }

            return;
        }

        $made = $sameSource && $state['bytes'] !== null && is_file($this->transcoder->file($source['hash']));

        // A shrunk encode with an older gain is kept: the player makes up
        // the difference, and re-encoding a lossy file again costs quality.
        if ($made && !$force && (!$needed || TrackTranscodeRepository::sameGain($state['gain'], $source['gain']))) {
            return;
        }

        $bytes = $this->transcoder->encode($file, $source['hash'], $source['gain']);
        $this->transcodes->record($id, $needed, $source['mtime'], $source['gain'], $bytes);
    }
}
