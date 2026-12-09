<?php

declare(strict_types=1);

namespace App\Player;

use App\Entities\Track;
use App\Jobs\EncodeTrack;
use App\Podcasts\Artwork;
use App\Repositories\TrackPlayRepository;
use App\Repositories\TrackRepository;
use App\View\Media;
use Hydra\Queue\Contracts\QueueInterface;

/**
 * What the player is told is playing, in each of its three shapes: a track
 * (its play logged, a missing encode queued), a radio station, or a podcast
 * episode. A station and an episode carry a `type`; a track carries none.
 *
 * A track's answer carries the stream URL with its file named (?v=) and the gain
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
        private readonly Media $media,
        private readonly Artwork $artwork,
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
            'track' => [...$card, 'cover' => $this->media->url($cover)],
            'stream' => [
                'src' => "/player/stream/{$track->hash}?v={$stream->variant}",
                'variant' => $stream->variant,
                'gain' => $stream->clientGain,
            ],
        ];
    }

    /**
     * A radio station: a live stream from the station's own host, HLS when
     * its address names a playlist.
     *
     * @param array{hash: string, name: string, cover: ?string, country: ?string, location: string, src: string} $station
     * @return array<string, mixed>
     */
    public function station(array $station): array
    {
        return [
            'type' => 'radio',
            'station' => [
                'hash' => $station['hash'],
                'name' => $station['name'],
                'location' => $station['location'] !== '' ? $station['location'] : (string) $station['country'],
                'cover' => $this->media->url($station['cover']),
            ],
            'stream' => ['src' => $station['src'], 'hls' => str_contains(strtolower($station['src']), '.m3u8')],
        ];
    }

    /**
     * A podcast episode, from where this listener left it.
     *
     * @param array{id: string, podcast_hash: string, podcast_title: string, title: string, image: ?string, audio: string} $episode
     * @return array<string, mixed>
     */
    public function episode(array $episode, int $resumeMs): array
    {
        return [
            'type' => 'podcast',
            'episode' => [
                'id' => $episode['id'],
                'title' => $episode['title'],
                'show' => $episode['podcast_title'],
                'show_hash' => $episode['podcast_hash'],
                'cover' => $this->artwork->url($episode['image']),
            ],
            'stream' => ['src' => $episode['audio'], 'resume_ms' => $resumeMs],
        ];
    }
}
