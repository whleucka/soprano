<?php

declare(strict_types=1);

namespace App\Player;

use App\Entities\Track;
use App\Jobs\EncodeTrack;
use App\Repositories\TrackPlayRepository;
use App\Repositories\TrackRepository;
use Hydra\Filesystem\Contracts\PublicStorageInterface;
use Hydra\Queue\Contracts\QueueInterface;

/**
 * Starting a track for a listener: the play is logged, a missing encode is
 * queued, and the player is told what to show and fetch.
 *
 * The answer carries the stream URL with its file named (?v=) and the gain
 * for that file, both from Playback, so the player cannot apply a gain twice.
 */
final class NowPlaying
{
    /** Where a play started: album, artist, search, liked, random, playlist:<hash>, station:<slug>, … */
    private const SOURCE = '/^[a-z]+(?::[a-z0-9-]{1,48})?$/D';

    public function __construct(
        private readonly TrackRepository $tracks,
        private readonly TrackPlayRepository $plays,
        private readonly Playback $playback,
        private readonly QueueInterface $queue,
        private readonly PublicStorageInterface $disk,
    ) {}

    /**
     * Null when the track's file is not in the library: nothing is logged.
     *
     * @return array{play: int, track: array<string, mixed>, stream: array{src: string, variant: string, gain: float}}|null
     */
    public function start(Track $track, int $userId, ?string $source): ?array
    {
        $stream = $track->id === null ? null : $this->playback->choose($track, $userId);
        $card = $track->id === null ? null : ($this->tracks->rows([$track->id], $userId)[0] ?? null);

        if ($stream === null || $card === null || $track->id === null) {
            return null;
        }

        if ($stream->encodePending) {
            $this->queue->push(EncodeTrack::class, ['track' => $track->id] + ($stream->shrink ? ['shrink' => true] : []));
        }

        $source = $source !== null && preg_match(self::SOURCE, $source) === 1 ? $source : null;
        $cover = $card['cover'];
        unset($card['cover']);

        return [
            'play' => $this->plays->start($track->id, $userId, $source),
            'track' => [...$card, 'cover' => $cover === null ? null : $this->disk->url($cover)],
            'stream' => [
                'src' => "/player/stream/{$track->hash}?v={$stream->variant}",
                'variant' => $stream->variant,
                'gain' => $stream->clientGain,
            ],
        ];
    }
}
