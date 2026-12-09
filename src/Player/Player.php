<?php

declare(strict_types=1);

namespace App\Player;

use App\Repositories\PodcastProgressRepository;
use App\Repositories\TrackLikeRepository;
use App\Repositories\TrackPlayRepository;
use App\Repositories\TrackRepository;
use Psr\Log\LoggerInterface;

/**
 * The player, for one listener in one browser: what is queued, what is
 * playing, and every move between them. Each move closes the outgoing play,
 * changes the queue, starts the next play, and answers with state().
 *
 * @phpstan-type State array{crossfade: bool, now: array<string, mixed>|null, queue: array<string, mixed>}
 */
final class Player
{
    public function __construct(
        private readonly PlayerSession $session,
        private readonly TrackRepository $tracks,
        private readonly TrackPlayRepository $plays,
        private readonly NowPlaying $nowPlaying,
        private readonly Playback $playback,
        private readonly LoggerInterface $log,
        private readonly TrackLikeRepository $likes,
        private readonly PlayerSettings $settings,
        private readonly PodcastProgressRepository $podcasts,
    ) {}

    /**
     * What the player shows: the track playing (as NowPlaying answered when
     * it started) and the queue around it, with the next track's stream so
     * the player can buffer it before the handoff.
     *
     * @return State
     */
    public function state(int $userId): array
    {
        $queue = $this->session->queue($userId);
        $next = $queue->peekNext();
        $nextTrack = $next === null ? null : $this->tracks->find($next);
        $stream = $nextTrack === null ? null : $this->playback->choose($nextTrack, $userId);
        $now = $this->session->now();
        $current = $queue->current();

        // An episode picks up where it was last reported, not where it was
        // when it started: the session's copy is from the start.
        if (is_array($now) && ($now['type'] ?? null) === 'podcast' && is_array($now['episode'] ?? null) && is_array($now['stream'] ?? null)) {
            $id = (string) ($now['episode']['id'] ?? '');
            $now['stream']['resume_ms'] = $this->podcasts->positions($userId, [$id])[$id]['position_ms'] ?? 0;
        }

        // Asked on every answer, not kept with the rest of now playing: a
        // heart pressed on a page would leave a kept one wrong.
        if (is_array($now) && is_array($now['track'] ?? null)) {
            $now['track']['liked'] = $current !== null && $this->likes->liked($userId, [$current]) !== [];
        }

        return [
            // The listener's choice under Settings › Player, read here so a
            // change there reaches a player already open.
            'crossfade' => $this->settings->of($userId)['crossfade'],
            'now' => $now,
            'queue' => [
                'position' => $queue->index,
                'count' => $queue->count(),
                'shuffle' => $queue->shuffle,
                'repeat' => $queue->repeat,
                'source' => $queue->source,
                'next' => $nextTrack === null || $stream === null ? null : [
                    'hash' => $nextTrack->hash,
                    'src' => "/player/stream/{$nextTrack->hash}?v={$stream->variant}",
                    'gain' => $stream->clientGain,
                ],
            ],
        ];
    }

    /**
     * The whole queue, track by track, in list order.
     *
     * @return list<array<string, mixed>>
     */
    public function tracks(int $userId): array
    {
        return $this->tracks->rows($this->session->queue($userId)->tracks, $userId);
    }

    /**
     * A new queue (an album, an artist) and its track at $index playing.
     *
     * @param list<int> $tracks
     * @return State|null null for nothing to play
     */
    public function playList(int $userId, array $tracks, int $index, string $source, ?Outgoing $outgoing = null): ?array
    {
        if ($tracks === []) {
            return null;
        }

        $this->finish($userId, $outgoing, ended: false);

        return $this->start($userId, $this->session->queue($userId)->replace($tracks, $index, $source), $source);
    }

    /** One track from outside the queue, made the queue's current track.
     *
     * @return State
     */
    public function playOne(int $userId, int $trackId, ?string $source, ?Outgoing $outgoing = null): array
    {
        $this->finish($userId, $outgoing, ended: false);

        return $this->start($userId, $this->session->queue($userId)->playOne($trackId), $source);
    }

    /**
     * next or prev. $auto is a natural end of track: the repeat mode decides,
     * and the end of a play is counted once however often it is reported.
     * A player that slept through the answer, or a crossfade that recovered
     * late, asks again; Echo moved the queue twice and skipped a track. Here
     * the retry, naming the same outgoing play, gets the answer the first
     * one got. Echo told retries apart with an eight-second window on the
     * track's hash, which a short track on repeat-one could fall foul of; a
     * play id is never reused.
     *
     * @return State
     */
    public function move(int $userId, bool $forward, bool $auto, ?Outgoing $outgoing): array
    {
        if ($auto && $outgoing !== null && !$this->session->firstEndOf($outgoing->play)) {
            return $this->state($userId);
        }

        $this->finish($userId, $outgoing, ended: $auto);
        [$queue, $track] = $this->session->queue($userId)->advance($forward, $auto);

        if ($track === null) {
            // The end of the queue, repeat off: nothing plays.
            $this->session->save($queue);
            $this->session->setNow(null);

            return $this->state($userId);
        }

        return $this->start($userId, $queue, null);
    }

    /** @return State */
    public function jump(int $userId, int $index, ?Outgoing $outgoing): array
    {
        $this->finish($userId, $outgoing, ended: false);

        return $this->start($userId, $this->session->queue($userId)->jump($index), null);
    }

    /** @return State */
    public function add(int $userId, int $trackId, bool $next): array
    {
        $this->session->save($this->session->queue($userId)->add($trackId, $next));

        return $this->state($userId);
    }

    /**
     * A radio station or a podcast episode: one stream from another site,
     * with nothing before or after it. As in Echo, the queue is let go, so
     * next and previous have nothing to move to; the play that was going
     * is counted as left.
     *
     * @param array<string, mixed> $now as the player shows it ('type' => 'radio'|'podcast')
     * @return State
     */
    public function playRemote(int $userId, array $now, ?Outgoing $outgoing): array
    {
        $this->finish($userId, $outgoing, ended: false);
        $this->session->save($this->session->queue($userId)->replace([]));
        $this->session->setNow($now);

        return $this->state($userId);
    }

    /**
     * Lets go of everything but the track playing.
     *
     * @return State
     */
    public function clear(int $userId): array
    {
        $this->session->save($this->session->queue($userId)->keepCurrent());

        return $this->state($userId);
    }

    /** @return State */
    public function remove(int $userId, int $trackId): array
    {
        $this->session->save($this->session->queue($userId)->remove([$trackId]));

        return $this->state($userId);
    }

    /** @return State */
    public function toggleShuffle(int $userId): array
    {
        $this->session->save($this->session->queue($userId)->toggleShuffle());

        return $this->state($userId);
    }

    /** @return State */
    public function cycleRepeat(int $userId): array
    {
        $this->session->save($this->session->queue($userId)->cycleRepeat());

        return $this->state($userId);
    }

    /** Closes the play being left. A play that is not this listener's is ignored. */
    public function finish(int $userId, ?Outgoing $outgoing, bool $ended): void
    {
        if ($outgoing !== null) {
            $this->plays->finish($outgoing->play, $userId, $outgoing->positionMs, $outgoing->durationMs, $ended);
        }
    }

    /**
     * Starts the queue's current track. A track whose file has gone since it
     * was queued plays nothing, and is logged: in Echo the same case stopped
     * playback without a word.
     *
     * @return State
     */
    private function start(int $userId, Queue $queue, ?string $source): array
    {
        $current = $queue->current();
        $track = $current === null ? null : $this->tracks->find($current);
        $now = $track === null ? null : $this->nowPlaying->start($track, $userId, $source ?? $queue->source);

        if ($now === null && $current !== null) {
            $this->log->warning('The queue moved to track {track}, which is no longer in the library', ['track' => $current, 'source' => $queue->source]);
        }

        $this->session->save($queue);
        $this->session->setNow($now);

        return $this->state($userId);
    }
}
