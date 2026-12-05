<?php

declare(strict_types=1);

namespace App\Player;

use App\Config\LibraryConfig;
use App\Config\TranscodeConfig;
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

    /**
     * Data saver, "1" to have big lossy files shrunk too: a 320k MP3 is about
     * 2.5 times the bytes of its 128k Opus, and on a weak mobile link that
     * decides whether a track starts at all. Echo measured one phone starting
     * every Opus track within 4 seconds and stalling up to 52 on the MP3s.
     */
    public const DATA_SAVER = 'data_saver';

    /**
     * How much bigger than its encode a lossy file must be before data saver
     * shrinks it. Below this, a second lossy generation saves too little,
     * and it keeps a 96k MP3 from "shrinking" into a bigger 128k Opus.
     */
    public const SHRINK_MARGIN = 1.3;

    public function __construct(
        private readonly LibraryConfig $library,
        private readonly TrackTranscodeRepository $transcodes,
        private readonly Transcoder $transcoder,
        private readonly PreferenceRepository $preferences,
        private readonly TranscodeConfig $config,
    ) {}

    /** Null when the track's file is not on disk. */
    public function choose(Track $track, int $userId): ?Stream
    {
        $source = $this->source($track);

        if ($source === null || $track->id === null) {
            return null;
        }

        $gain = $this->transcodes->source($track->id)['gain'] ?? null;
        $preferences = $this->preferences->all($userId);

        // Turning encodes off outranks everything, data saver included.
        if (($preferences[self::PREFERENCE] ?? '1') === '0') {
            return new Stream(Stream::SOURCE, $source, $track->mimeType, $gain ?? 0.0);
        }

        $state = $this->transcodes->find($track->id);
        $known = $state !== null && $state['mtime'] === $track->fileMtime;
        $lossless = $known && $state['needed'];
        // Asked before the cache is looked at: one encode file serves both
        // cases, and a lossy track's data saver encode must never reach a
        // listener without it.
        $shrink = !$lossless && ($preferences[self::DATA_SAVER] ?? '0') === '1' && $this->worthShrinking($track);

        if (($lossless || $shrink) && ($opus = $this->opus($track)) !== null) {
            return new Stream(Stream::OPUS, $opus, 'audio/ogg', round(($gain ?? 0.0) - ($state['gain'] ?? 0.0), 2));
        }

        return new Stream(Stream::SOURCE, $source, $track->mimeType, $gain ?? 0.0, !$known || $lossless || $shrink, $shrink);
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

        return $state !== null && $state['bytes'] !== null && $state['mtime'] === $track->fileMtime && is_file($file) ? $file : null;
    }

    /**
     * Whether the file is much bigger than its encode would be. Measured by
     * the file's size, not its tagged bitrate: VBR files misstate theirs,
     * and the size, cover art and all, is what the phone downloads. An
     * unknown length is no answer, so the file is left as it is.
     */
    public function worthShrinking(Track $track): bool
    {
        $ms = $track->lengthMs ?? 0;
        $bps = $this->config->bitsPerSecond();

        return $ms > 0 && $bps > 0 && $track->fileSize >= ($bps / 8) * ($ms / 1000) * self::SHRINK_MARGIN;
    }
}
