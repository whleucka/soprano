<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Library\Identity;
use App\Player\ClientLog;
use App\Player\Outgoing;
use App\Player\Listings;
use App\Player\Player;
use App\Podcasts\Podcasts;
use App\Podcasts\Unavailable;
use App\Repositories\AlbumRepository;
use App\Repositories\ArtistRepository;
use App\Repositories\PodcastProgressRepository;
use App\Repositories\RadioRepository;
use App\Repositories\TrackPlayRepository;
use App\Repositories\TrackRepository;
use App\View\Media;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Attributes\RouteGroup;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\Exceptions\ServiceUnavailableException;
use Hydra\Http\Responder;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The player's API, in JSON. Every move answers with the player's state:
 * `now` (the track playing, its play id and its stream) and `queue` (the
 * position, shuffle, repeat, and the next track's stream to buffer).
 *
 * Every write is a POST with the CSRF token. Echo used GETs so a long session
 * could not lose its telemetry to a rotated token, and Hydra's token lasts
 * the session. A move carries the play it leaves (`from`, `position`,
 * `duration` in ms), which closes that play.
 */
#[RouteGroup(prefix: '/player', middleware: [AuthenticateMiddleware::class])]
final class PlayerController extends Controller
{
    /** The most events one log request is taken for; the player sends 20. */
    public const LOG_BATCH = 50;

    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly Player $player,
        private readonly TrackRepository $tracks,
        private readonly AlbumRepository $albums,
        private readonly ArtistRepository $artists,
        private readonly TrackPlayRepository $plays,
        private readonly PodcastProgressRepository $podcasts,
        private readonly ClientLog $clientLog,
        private readonly Listings $listings,
        private readonly RadioRepository $radio,
        private readonly Podcasts $podcastApi,
        private readonly Media $media,
        private readonly GuardInterface $guard,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('')]
    public function state(): Response
    {
        return $this->respond->json($this->player->state($this->userId()));
    }

    /** The queue, track by track, with the state. */
    #[Route('/queue')]
    public function queue(): Response
    {
        return $this->respond->json([...$this->player->state($this->userId()), 'tracks' => $this->player->tracks($this->userId())]);
    }

    /** One track from outside the queue. `source` says where it came from. */
    #[Route('/play/{hash}', methods: ['POST'])]
    public function play(Request $request, string $hash): Response
    {
        $track = $this->trackOrFail($hash);

        return $this->respond->json($this->player->playOne($this->userId(), (int) $track->id, self::field($request, 'source'), self::outgoing($request)));
    }

    /** An album from the top, or from `index`. */
    #[Route('/play/album/{hash}', methods: ['POST'])]
    public function playAlbum(Request $request, string $hash): Response
    {
        $album = Identity::isHash($hash) ? $this->albums->findByHash($hash) : null;
        $state = $album?->id === null ? null : $this->player->playList(
            $this->userId(),
            $this->tracks->idsOfAlbum($album->id),
            (int) self::field($request, 'index'),
            'album',
            self::outgoing($request),
        );

        return $state === null ? throw new NotFoundException('There is no such album, or it has no tracks.') : $this->respond->json($state);
    }

    /** Everything by an artist, album by album. */
    #[Route('/play/artist/{hash}', methods: ['POST'])]
    public function playArtist(Request $request, string $hash): Response
    {
        $artist = Identity::isHash($hash) ? $this->artists->findByHash($hash) : null;
        $state = $artist?->id === null ? null : $this->player->playList(
            $this->userId(),
            $this->tracks->idsOfArtist($artist->id),
            0,
            'artist',
            self::outgoing($request),
        );

        return $state === null ? throw new NotFoundException('There is no such artist, or they have no tracks.') : $this->respond->json($state);
    }

    /**
     * A list a page showed (Listings), from the track at `index`: the play
     * buttons on every track list.
     */
    #[Route('/play/list/{token}', methods: ['POST'])]
    public function playListing(Request $request, string $token): Response
    {
        $listing = preg_match('/^[0-9a-f]{20}$/D', $token) === 1 ? $this->listings->find($token) : null;

        if ($listing === null) {
            throw new NotFoundException('That list is no longer here: load the page again.');
        }

        $state = $this->player->playList(
            $this->userId(),
            $listing['tracks'],
            max(0, (int) self::field($request, 'index')),
            $listing['source'],
            self::outgoing($request),
        );

        return $state === null ? throw new NotFoundException('That list has no tracks.') : $this->respond->json($state);
    }

    /** A radio station: a live stream from the station's own host (HLS). */
    #[Route('/play/radio/{hash}', methods: ['POST'])]
    public function playRadio(Request $request, string $hash): Response
    {
        $station = Identity::isHash($hash) ? $this->radio->find($hash, $this->userId()) : null;

        if ($station === null) {
            throw new NotFoundException('There is no such station.');
        }

        return $this->respond->json($this->player->playRemote($this->userId(), [
            'type' => 'radio',
            'station' => [
                'hash' => $station['hash'],
                'name' => $station['name'],
                'location' => $station['location'] !== '' ? $station['location'] : (string) $station['country'],
                'cover' => $this->media->url($station['cover']),
            ],
            'stream' => ['src' => $station['src'], 'hls' => str_contains(strtolower($station['src']), '.m3u8')],
        ], self::outgoing($request)));
    }

    /** A podcast episode, from where this listener left it. */
    #[Route('/play/episode/{id}', methods: ['POST'])]
    public function playEpisode(Request $request, string $id): Response
    {
        return $this->episode($request, fn (): ?array => Identity::isHash($id) ? $this->podcastApi->listen($id, $this->userId()) : null);
    }

    /** Echo's "just listen": an episode picked at random. */
    // Not under /play: /play/{hash} would take it for a track.
    #[Route('/just-listen', methods: ['POST'])]
    public function justListen(Request $request): Response
    {
        return $this->episode($request, fn (): ?array => $this->podcastApi->surprise($this->userId()));
    }

    /**
     * @param \Closure(): (array{episode: array{id: string, podcast_hash: string, podcast_title: string, title: string, image: ?string, duration_sec: ?int, audio: string}, resume_ms: int}|null) $find
     */
    private function episode(Request $request, \Closure $find): Response
    {
        if (!$this->podcastApi->enabled()) {
            throw new ServiceUnavailableException(Unavailable::off()->getMessage());
        }

        try {
            $found = $find();
        } catch (Unavailable $e) {
            throw new ServiceUnavailableException($e->getMessage());
        }

        if ($found === null) {
            throw new NotFoundException('There is no such episode, or it has no audio.');
        }

        $episode = $found['episode'];

        return $this->respond->json($this->player->playRemote($this->userId(), [
            'type' => 'podcast',
            'episode' => [
                'id' => $episode['id'],
                'title' => $episode['title'],
                'show' => $episode['podcast_title'],
                'show_hash' => $episode['podcast_hash'],
                'cover' => $this->podcastApi->art($episode['image']),
            ],
            'stream' => ['src' => $episode['audio'], 'resume_ms' => $found['resume_ms']],
        ], self::outgoing($request)));
    }

    /** `auto` marks a natural end of track, where the repeat mode decides. */
    #[Route('/next', methods: ['POST'])]
    public function next(Request $request): Response
    {
        return $this->respond->json($this->player->move($this->userId(), true, self::flag($request, 'auto'), self::outgoing($request)));
    }

    #[Route('/prev', methods: ['POST'])]
    public function prev(Request $request): Response
    {
        return $this->respond->json($this->player->move($this->userId(), false, false, self::outgoing($request)));
    }

    /** Plays the queue's track at `index`. */
    #[Route('/jump', methods: ['POST'])]
    public function jump(Request $request): Response
    {
        return $this->respond->json($this->player->jump($this->userId(), (int) self::field($request, 'index'), self::outgoing($request)));
    }

    /** `track` at the end of the queue, or after the current one with `next`. */
    #[Route('/queue/add', methods: ['POST'])]
    public function add(Request $request): Response
    {
        $track = $this->trackOrFail((string) self::field($request, 'track'));

        return $this->respond->json($this->player->add($this->userId(), (int) $track->id, self::flag($request, 'next')));
    }

    /** Everything but the track playing goes. */
    #[Route('/queue/clear', methods: ['POST'])]
    public function clear(): Response
    {
        return $this->respond->json($this->player->clear($this->userId()));
    }

    #[Route('/queue/remove', methods: ['POST'])]
    public function remove(Request $request): Response
    {
        $track = $this->trackOrFail((string) self::field($request, 'track'));

        return $this->respond->json($this->player->remove($this->userId(), (int) $track->id));
    }

    #[Route('/shuffle', methods: ['POST'])]
    public function shuffle(): Response
    {
        return $this->respond->json($this->player->toggleShuffle($this->userId()));
    }

    #[Route('/repeat', methods: ['POST'])]
    public function repeat(): Response
    {
        return $this->respond->json($this->player->cycleRepeat($this->userId()));
    }

    /**
     * How far a play got, without moving: sent when the page is hidden, and
     * at the end of the last track. `ended` marks a natural end.
     */
    #[Route('/plays/{id}/progress', methods: ['POST'])]
    public function progress(Request $request, string $id): Response
    {
        $duration = self::field($request, 'duration');
        $found = ctype_digit($id) && $this->plays->finish(
            (int) $id,
            $this->userId(),
            (int) self::field($request, 'position'),
            $duration === null ? null : (int) $duration,
            self::flag($request, 'ended'),
        );

        if (!$found) {
            throw new NotFoundException('There is no such play of yours.');
        }

        return $this->respond->noContent();
    }

    /**
     * Where the player is in a podcast episode, every 15 seconds or so and
     * when the page is hidden. Only an episode started here is recorded; the
     * route to start one comes with podcasts, in P5.
     */
    #[Route('/podcast/progress', methods: ['POST'])]
    public function podcastProgress(Request $request): Response
    {
        $episode = (string) self::field($request, 'episode');
        $duration = self::field($request, 'duration');

        if (Identity::isHash($episode)) {
            $this->podcasts->save($this->userId(), $episode, (int) self::field($request, 'position'), $duration === null ? null : (int) $duration);
        }

        return $this->respond->noContent();
    }

    /** Takes an episode out of Continue listening. */
    #[Route('/podcast/dismiss', methods: ['POST'])]
    public function podcastDismiss(Request $request): Response
    {
        $episode = (string) self::field($request, 'episode');

        if (Identity::isHash($episode)) {
            $this->podcasts->dismiss($this->userId(), $episode);
        }

        return $this->respond->noContent();
    }

    /**
     * Playback events from the player (see ClientLog). Sent with
     * navigator.sendBeacon(), which can set no header, so the CSRF token
     * rides in the form as `_token`. Always 204: the player does nothing
     * with an answer.
     *
     * They come together, as `batch`: a JSON list of events. One request
     * each spent the app-wide rate limit on a few skipped tracks, every
     * change of track being half a dozen media events (P6e). One event in
     * the form itself is still taken.
     */
    #[Route('/log', methods: ['POST'])]
    public function log(Request $request): Response
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $batch = is_string($body['batch'] ?? null) ? json_decode($body['batch'], true) : null;
        $events = is_array($batch) ? array_slice(array_values($batch), 0, self::LOG_BATCH) : [$body];

        foreach ($events as $fields) {
            if (is_array($fields)) {
                $this->clientLog->record($this->userId(), $fields);
            }
        }

        return $this->respond->noContent();
    }

    private function trackOrFail(string $hash): \App\Entities\Track
    {
        $track = Identity::isHash($hash) ? $this->tracks->findByHash($hash) : null;

        return $track?->id === null ? throw new NotFoundException('There is no such track in the library.') : $track;
    }

    private function userId(): int
    {
        return (int) $this->guard->id();
    }


    private static function outgoing(Request $request): ?Outgoing
    {
        $from = self::field($request, 'from');
        $duration = self::field($request, 'duration');

        return $from === null || !ctype_digit($from) ? null : new Outgoing(
            (int) $from,
            (int) self::field($request, 'position'),
            $duration === null || !is_numeric($duration) ? null : (int) $duration,
        );
    }

    private static function flag(Request $request, string $name): bool
    {
        return in_array(self::field($request, $name), ['1', 'true'], true);
    }

    private static function field(Request $request, string $name): ?string
    {
        $body = $request->getParsedBody();
        $value = is_array($body) ? ($body[$name] ?? null) : null;

        return is_scalar($value) ? (is_bool($value) ? ($value ? '1' : '0') : (string) $value) : null;
    }
}
