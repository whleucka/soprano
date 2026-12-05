<?php

declare(strict_types=1);

namespace App\Player;

use App\Config\LibraryConfig;
use App\Entities\Track;
use App\Library\Transcoder;
use App\Repositories\PreferenceRepository;
use App\Repositories\TrackTranscodeRepository;

/**
 * Decides what a listener's player is sent for a track: the Opus encode or
 * the source file, and how much gain the player applies itself.
 *
 * The stream and the player's "now playing" both ask here, so they cannot
 * disagree and apply a gain twice, or not at all.
 *
 * Unlike Echo, a stream never waits for ffmpeg: a track whose encode is not
 * made yet plays from its source, at the full gain on the player's side, and
 * the encode is queued by whoever asked (P4b's play). Echo encoded during the
 * request, and a long FLAC outlasted nginx's 30-second FastCGI timeout.
 */
final class Playback
{
    /** The preference that turns encodes off for one person: "0" for the source file always. */
    public const PREFERENCE = 'transcode';

    public function __construct(
        private readonly LibraryConfig $library,
        private readonly TrackTranscodeRepository $transcodes,
        private readonly Transcoder $transcoder,
        private readonly PreferenceRepository $preferences,
    ) {}

    /** Null when the track's file is not on disk. */
    public function choose(Track $track, int $userId): ?Stream
    {
        $source = $this->source($track);

        if ($source === null || $track->id === null) {
            return null;
        }

        $gain = $this->transcodes->source($track->id)['gain'] ?? null;
        $optedOut = $this->preferences->get($userId, self::PREFERENCE, '1') === '0';
        $state = $this->transcodes->find($track->id);
        $current = $state !== null && $state['mtime'] === $track->fileMtime;

        if (!$optedOut && $current && $state['needed'] && ($opus = $this->opus($track)) !== null) {
            return new Stream(Stream::OPUS, $opus, 'audio/ogg', round(($gain ?? 0.0) - ($state['gain'] ?? 0.0), 2));
        }

        $pending = !$optedOut && ($state === null || ($state['needed'] || !$current));

        return new Stream(Stream::SOURCE, $source, $track->mimeType, $gain ?? 0.0, $pending);
    }

    /** The source file, which a listener may always ask for by name. */
    public function source(Track $track): ?string
    {
        $file = "{$this->library->path}/{$track->path}";

        return is_file($file) ? $file : null;
    }

    /** The track's encode, when there is one made from the file as it is now. */
    public function opus(Track $track): ?string
    {
        $state = $track->id === null ? null : $this->transcodes->find($track->id);
        $file = $this->transcoder->file($track->hash);

        return $state !== null && $state['needed'] && $state['mtime'] === $track->fileMtime && is_file($file) ? $file : null;
    }
}
