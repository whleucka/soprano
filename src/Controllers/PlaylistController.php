<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\CurrentUser;
use App\Auth\Intended;
use App\Config\AppConfig;
use App\Authorization\EditPlaylistTracks;
use App\Authorization\ManagePlaylist;
use App\Entities\Playlist;
use App\Library\Identity;
use App\Mixes\RandomPlaylist;
use App\Player\Listings;
use App\Repositories\AlbumRepository;
use App\Repositories\ArtistRepository;
use App\Repositories\ListeningRepository;
use App\Repositories\PlaylistRepository;
use App\Repositories\TrackRepository;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Authorization\Contracts\GateInterface;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\ParsedBody;
use Hydra\Http\Query;
use Hydra\Http\Responder;
use Hydra\Http\Status;
use Hydra\Validation\Rules\MaxLength;
use Hydra\Validation\Rules\Required;
use Hydra\Validation\Validator;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Playlists: the ones someone made, the ones they joined, and "Liked".
 *
 * Someone sees a playlist they own or joined; to anyone else it is a 404, as
 * in Echo, so a hash says nothing about whether it exists. A member may add
 * and take out tracks (EditPlaylistTracks); renaming, deleting, sharing and
 * saying who is in are the owner's (ManagePlaylist), and a refusal there is a
 * 403, since they can see it.
 *
 * Echo did this in modals that htmx fetched, and changed things with GETs.
 * Here each is a page or a POST that goes back where it came from.
 */
final class PlaylistController extends Controller
{
    public const MAX_NAME = 255;

    /** The virtual playlist that is the listener's likes. Not a hash, so no real playlist can have it. */
    public const LIKED = 'liked';

    /** The virtual playlist that is the library shuffled; its seed is in the address. */
    public const RANDOM = 'random';

    /** As many likes as "Liked" lists. */
    public const LIKED_LIMIT = 2500;

    /**
     * Rows of a playlist drawn at a time. All 2,500 of "Liked" at once was
     * 7.7 MB of HTML and some 100,000 elements, which the browser took
     * seconds over; the rest come in as the listener scrolls toward them.
     */
    public const BATCH = 100;

    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly PlaylistRepository $playlists,
        private readonly TrackRepository $tracks,
        private readonly AlbumRepository $albums,
        private readonly ArtistRepository $artists,
        private readonly ListeningRepository $listening,
        private readonly CurrentUser $currentUser,
        private readonly GateInterface $gate,
        private readonly Validator $validator,
        private readonly Intended $intended,
        private readonly AppConfig $app,
        private readonly RandomPlaylist $random,
        private readonly Listings $listings,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('/playlists', middleware: [AuthenticateMiddleware::class])]
    public function index(): Response
    {
        return $this->renderIndex();
    }

    /** A new playlist; with a selection (`src`, `ref`), it starts with those tracks. */
    #[Route('/playlists', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function create(Request $request): Response
    {
        $input = ParsedBody::fromRequest($request);
        $name = trim($input->string('title'));
        $error = $this->nameError($name);
        $selection = $this->selection($input->string('src'), $input->string('ref'));

        if ($error !== null) {
            return $selection === null
                ? $this->renderIndex($error, $name, Status::UnprocessableEntity)
                : $this->renderPicker($input->string('src'), $input->string('ref'), $selection, $error, $name, Status::UnprocessableEntity);
        }

        $playlist = $this->playlists->create($this->currentUser->id(), $name);

        if ($selection !== null) {
            $this->playlists->toggle($playlist->id, $selection['ids']);
        }

        return $this->respond->redirect("/playlists/{$playlist->hash}");
    }

    /**
     * Where a track, an album or an artist is put on a playlist: each
     * playlist the listener can add to, saying whether it holds them already.
     * Echo's picker modal.
     */
    #[Route('/playlists/add', middleware: [AuthenticateMiddleware::class])]
    public function add(Request $request): Response
    {
        $query = Query::fromRequest($request);
        $src = $query->string('src');
        $ref = $query->string('ref');
        $selection = $this->selection($src, $ref) ?? throw new NotFoundException('There is nothing like that to add.');

        return $this->renderPicker($src, $ref, $selection);
    }

    /**
     * The library shuffled. Without a seed, a fresh one is picked and the
     * address takes it, so a reload, or "Shuffle again", is a choice.
     */
    #[Route('/playlists/random', middleware: [AuthenticateMiddleware::class])]
    public function random(Request $request): Response
    {
        $seed = Query::fromRequest($request)->int('seed');

        if ($seed === null || !RandomPlaylist::validSeed($seed)) {
            return $this->respond->redirect('/playlists/random?seed=' . random_int(1, RandomPlaylist::MAX_SEED));
        }

        return $this->render('playlists/random', [
            'seed' => $seed,
            'tracks' => $this->tracks->rows($this->random->deal($seed), $this->currentUser->id()),
        ]);
    }

    #[Route('/playlists/{hash}', middleware: [AuthenticateMiddleware::class])]
    public function show(string $hash): Response
    {
        if ($hash === self::LIKED) {
            return $this->renderLiked();
        }

        return $this->renderShow($this->visibleOrFail($hash));
    }

    /**
     * A playlist's next rows, "Liked" among them, from the list the page was
     * drawn with (the listing its play buttons play), so a track added or
     * taken out since cannot shift the rows against the indexes they play
     * from. Who may see the playlist is asked again: a member taken off it
     * stops getting rows.
     */
    #[Route('/playlists/{hash}/more/{token}', middleware: [AuthenticateMiddleware::class])]
    public function more(Request $request, string $hash, string $token): Response
    {
        $playlist = $hash === self::LIKED ? null : $this->visibleOrFail($hash);
        $source = self::source($hash);
        $listing = Listings::isToken($token) ? $this->listings->find($token) : null;

        if ($listing === null || $listing['source'] !== $source) {
            throw new NotFoundException('That list is no longer here: load the page again.');
        }

        $from = max(0, Query::fromRequest($request)->int('from') ?? 0);

        return $this->render('playlists/more', [
            'hash' => $hash,
            'source' => $source,
            'removeFrom' => $playlist?->hash,
        ] + $this->batch($hash, $listing['tracks'], $token, $from), layout: false);
    }

    #[Route('/playlists/{hash}/rename', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function rename(Request $request, string $hash): Response
    {
        $playlist = $this->managed($hash);
        $name = trim(ParsedBody::fromRequest($request)->string('title'));
        $error = $this->nameError($name);

        if ($error !== null) {
            return $this->renderShow($playlist, $error, $name, Status::UnprocessableEntity);
        }

        $this->playlists->rename($playlist->id, $name);

        return $this->respond->redirect("/playlists/{$playlist->hash}");
    }

    #[Route('/playlists/{hash}/delete', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function delete(string $hash): Response
    {
        $this->playlists->delete($this->managed($hash)->id);

        return $this->respond->redirect('/playlists');
    }

    /** The picker's click: puts the selection on the playlist, or takes it off when it is all there. */
    #[Route('/playlists/{hash}/tracks', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function toggle(Request $request, string $hash): Response
    {
        $playlist = $this->editable($hash);
        $input = ParsedBody::fromRequest($request);
        $selection = $this->selection($input->string('src'), $input->string('ref')) ?? throw new NotFoundException('There is nothing like that to add.');

        $this->playlists->toggle($playlist->id, $selection['ids']);

        return $this->respond->back($request, "/playlists/{$playlist->hash}");
    }

    #[Route('/playlists/{hash}/remove', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function remove(Request $request, string $hash): Response
    {
        $playlist = $this->editable($hash);
        $track = $this->trackId(ParsedBody::fromRequest($request)->string('track')) ?? throw new NotFoundException('There is no such track.');

        $this->playlists->remove($playlist->id, [$track]);

        return $this->respond->redirect("/playlists/{$playlist->hash}");
    }

    /** A new invite link; the one before it stops working. */
    #[Route('/playlists/{hash}/invite', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function invite(string $hash): Response
    {
        $playlist = $this->managed($hash);
        $this->playlists->setInvite($playlist->id, bin2hex(random_bytes(16)));

        return $this->respond->redirect("/playlists/{$playlist->hash}#sharing");
    }

    /** No invite link. Who has joined stays. */
    #[Route('/playlists/{hash}/invite/off', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function inviteOff(string $hash): Response
    {
        $playlist = $this->managed($hash);
        $this->playlists->setInvite($playlist->id, null);

        return $this->respond->redirect("/playlists/{$playlist->hash}#sharing");
    }

    #[Route('/playlists/{hash}/members/remove', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function removeMember(Request $request, string $hash): Response
    {
        $playlist = $this->managed($hash);
        $member = ParsedBody::fromRequest($request)->int('member');

        if ($member !== null) {
            $this->playlists->removeMember($playlist->id, $member);
        }

        return $this->respond->redirect("/playlists/{$playlist->hash}#sharing");
    }

    /** A member leaves. The owner cannot: they delete it instead. */
    #[Route('/playlists/{hash}/leave', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function leave(string $hash): Response
    {
        $playlist = $this->visibleOrFail($hash);

        if ($playlist->userId === $this->currentUser->id()) {
            throw new NotFoundException('You own this playlist; delete it instead.');
        }

        $this->playlists->removeMember($playlist->id, $this->currentUser->id());

        return $this->respond->redirect('/playlists');
    }

    /**
     * Not behind AuthenticateMiddleware: a guest is sent to sign in as it
     * would send them, with this link kept to come back to (Intended).
     */
    #[Route('/invite/{token}')]
    public function invitation(string $token): Response
    {
        if (!$this->currentUser->check()) {
            $this->intended->remember("/invite/{$token}");

            return $this->respond->redirect('/login');
        }

        $playlist = Identity::isHash($token) ? $this->playlists->findByInvite($token) : null;

        if ($playlist === null) {
            return $this->render('playlists/invite', ['playlist' => null], Status::NotFound);
        }

        // Already in (the owner opening their own link, or a second click):
        // nothing to accept, so straight there.
        if ($this->playlists->findVisible($playlist->hash, $this->currentUser->id()) !== null) {
            return $this->respond->redirect("/playlists/{$playlist->hash}");
        }

        return $this->render('playlists/invite', [
            'playlist' => $playlist,
            'owner' => $this->playlists->ownerName($playlist),
            'tracks' => count($this->playlists->trackIds($playlist->id)),
        ]);
    }

    #[Route('/invite/{token}', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function accept(string $token): Response
    {
        $playlist = Identity::isHash($token) ? $this->playlists->findByInvite($token) : null;

        if ($playlist === null) {
            // Turned off between opening the page and pressing Join.
            return $this->render('playlists/invite', ['playlist' => null], Status::NotFound);
        }

        if ($playlist->userId !== $this->currentUser->id()) {
            $this->playlists->join($playlist->id, $this->currentUser->id());
        }

        return $this->respond->redirect("/playlists/{$playlist->hash}");
    }

    private function renderLiked(): Response
    {
        $ids = $this->listening->recentlyLiked($this->currentUser->id(), self::LIKED_LIMIT);

        return $this->render('playlists/liked', ['count' => count($ids)] + $this->firstBatch(self::LIKED, $ids));
    }

    /**
     * The list is remembered whole, as its play buttons play it, and drawn
     * a batch at a time from that.
     *
     * @param list<int> $ids
     * @return array{tracks: list<array<string, mixed>>, playUrl: string, offset: int, more: ?string}
     */
    private function firstBatch(string $hash, array $ids): array
    {
        // An empty list has no play buttons, and nothing to keep in the session.
        $token = $ids === [] ? '' : $this->listings->remember(self::source($hash), $ids);

        return $this->batch($hash, $ids, $token, 0);
    }

    /**
     * One batch: its rows, where their play buttons play from, and where the
     * next batch is, if there is one.
     *
     * @param list<int> $ids the whole list, as remembered
     * @return array{tracks: list<array<string, mixed>>, playUrl: string, offset: int, more: ?string}
     */
    private function batch(string $hash, array $ids, string $token, int $from): array
    {
        $next = $from + self::BATCH;

        return [
            'tracks' => $this->tracks->rows(array_slice($ids, $from, self::BATCH), $this->currentUser->id()),
            'playUrl' => '/player/play/list/' . $token,
            'offset' => $from,
            'more' => $next < count($ids) ? "/playlists/{$hash}/more/{$token}?from={$next}" : null,
        ];
    }

    /** What plays from a playlist count as from (NowPlaying::SOURCE). */
    private static function source(string $hash): string
    {
        return $hash === self::LIKED ? self::LIKED : "playlist:{$hash}";
    }

    private function renderIndex(?string $error = null, string $name = '', Status $status = Status::Ok): Response
    {
        return $this->render('playlists/index', [
            'playlists' => $this->playlists->listFor($this->currentUser->id()),
            'liked' => min($this->listening->likedCount($this->currentUser->id()), self::LIKED_LIMIT),
            'error' => $error,
            'name' => $name,
        ], $status);
    }

    /** @param array{label: string, ids: list<int>} $selection */
    private function renderPicker(string $src, string $ref, array $selection, ?string $error = null, string $name = '', Status $status = Status::Ok): Response
    {
        return $this->render('playlists/add', [
            'src' => $src,
            'ref' => $ref,
            'label' => $selection['label'],
            'count' => count($selection['ids']),
            'playlists' => $this->playlists->pickFor($this->currentUser->id(), $selection['ids']),
            'error' => $error,
            'name' => $name,
        ], $status);
    }

    private function renderShow(Playlist $playlist, ?string $error = null, string $name = '', Status $status = Status::Ok): Response
    {
        $manage = $this->gate->allows(ManagePlaylist::class, $playlist);
        $ids = $this->playlists->trackIds($playlist->id);

        return $this->render('playlists/show', [
            'playlist' => $playlist,
            'owned' => $playlist->userId === $this->currentUser->id(),
            'owner' => $this->playlists->ownerName($playlist),
            'manage' => $manage,
            'count' => count($ids),
            'length' => $this->playlists->runtime($playlist->id),
            'members' => $manage ? $this->playlists->members($playlist->id) : [],
            'invite' => $manage && $playlist->inviteToken !== null ? "{$this->app->url}/invite/{$playlist->inviteToken}" : null,
            'error' => $error,
            'name' => $error === null ? $playlist->name : $name,
        ] + $this->firstBatch($playlist->hash, $ids), $status);
    }

    /**
     * What a picker acts on: one track, an album's tracks, or the tracks an
     * artist performs (the set their heart likes). Null for anything else,
     * or for a hash that is not in the library.
     *
     * @return array{label: string, ids: list<int>}|null
     */
    private function selection(string $src, string $ref): ?array
    {
        if ($src === '' || !Identity::isHash($ref)) {
            return null;
        }

        return match ($src) {
            'track' => ($track = $this->tracks->findByHash($ref)) === null || $track->id === null ? null
                : ['label' => $track->title, 'ids' => [$track->id]],
            'album' => ($album = $this->albums->findByHash($ref)) === null || $album->id === null ? null
                : ['label' => $album->title, 'ids' => $this->tracks->idsOfAlbum($album->id)],
            'artist' => ($artist = $this->artists->findByHash($ref)) === null || $artist->id === null ? null
                : ['label' => $artist->name, 'ids' => $this->tracks->idsPerformedBy($artist->id)],
            default => null,
        };
    }

    private function nameError(string $name): ?string
    {
        $result = $this->validator->validate(['title' => $name], ['title' => [
            new Required('Give the playlist a name.'),
            new MaxLength(self::MAX_NAME, 'A playlist name is at most ' . self::MAX_NAME . ' characters.'),
        ]]);

        return $result->passes() ? null : $result->first('title');
    }

    private function visibleOrFail(string $hash): Playlist
    {
        $playlist = Identity::isHash($hash) ? $this->playlists->findVisible($hash, $this->currentUser->id()) : null;

        return $playlist ?? throw new NotFoundException('There is no such playlist.');
    }

    private function editable(string $hash): Playlist
    {
        $playlist = $this->visibleOrFail($hash);
        $this->gate->authorize(EditPlaylistTracks::class, $playlist);

        return $playlist;
    }

    private function managed(string $hash): Playlist
    {
        $playlist = $this->visibleOrFail($hash);
        $this->gate->authorize(ManagePlaylist::class, $playlist);

        return $playlist;
    }

    private function trackId(string $hash): ?int
    {
        return Identity::isHash($hash) ? $this->tracks->findByHash($hash)?->id : null;
    }


}
