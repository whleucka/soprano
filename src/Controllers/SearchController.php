<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\CurrentUser;
use App\Podcasts\Podcasts;
use App\Repositories\PlaylistRepository;
use App\Repositories\RadioRepository;
use App\Repositories\SearchRepository;
use App\Repositories\TrackRepository;
use App\Repositories\UserRepository;
use App\View\People;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Attributes\RouteGroup;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\Query;
use Hydra\Http\Responder;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Search, and browsing by genre and decade when there is nothing to search
 * for.
 *
 * The query is in the URL, so a search can be bookmarked, shared and gone back to. Results come in
 * groups, each capped: people, artists, albums, playlists, stations,
 * podcasts and tracks. Podcasts are the shows kept here: ListenNotes is
 * asked only from the "all podcasts" link, since its plan counts requests.
 */
#[RouteGroup(prefix: '/search', middleware: [AuthenticateMiddleware::class])]
final class SearchController extends Controller
{
    public const PEOPLE = 12;

    public const ARTISTS = 12;

    public const PLAYLISTS = 12;

    public const STATIONS = 12;

    public const PODCASTS = 12;

    public const ALBUMS = 12;

    public const TRACKS = 100;

    /** A genre or decade list: enough to play through, not the whole library at once. */
    public const BROWSE = 500;

    /** Longer than any name worth typing; a longer query is cut, not refused. */
    public const MAX_QUERY = 200;

    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly SearchRepository $search,
        private readonly TrackRepository $tracks,
        private readonly CurrentUser $currentUser,
        private readonly UserRepository $users,
        private readonly People $people,
        private readonly PlaylistRepository $playlists,
        private readonly RadioRepository $radio,
        private readonly Podcasts $podcasts,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('')]
    public function index(Request $request): Response
    {
        $query = mb_substr(trim(Query::fromRequest($request)->string('q')), 0, self::MAX_QUERY);

        if ($query === '') {
            return $this->render('search/browse', [
                'query' => '',
                'genres' => $this->search->genres(),
                'decades' => $this->search->decades(),
            ]);
        }

        $me = $this->currentUser->id();

        return $this->render('search/results', [
            'query' => $query,
            'playlists' => $this->playlists->search($me, $query, self::PLAYLISTS),
            'stations' => $this->radio->search($me, $query, self::STATIONS),
            'podcasts' => $this->podcasts->known($me, $query, self::PODCASTS),
            'allPodcasts' => $this->podcasts->enabled() ? '/podcasts/search?' . http_build_query(['q' => $query]) : null,
            'people' => $this->people->cards($this->users->search($query, self::PEOPLE), $this->currentUser->id()),
            'artists' => $this->search->artists($query, self::ARTISTS),
            'albums' => $this->search->albums($query, self::ALBUMS),
            'tracks' => $this->tracks->rows($this->search->tracks($query, self::TRACKS), $this->currentUser->id()),
        ]);
    }

    #[Route('/genre')]
    public function genre(Request $request): Response
    {
        $genre = trim(Query::fromRequest($request)->string('genre'));
        $ids = $genre === '' ? [] : $this->search->tracksInGenre($genre, self::BROWSE);

        if ($ids === []) {
            throw new NotFoundException('There is no such genre in the library.');
        }

        return $this->list($genre, '/search/genre?' . http_build_query(['genre' => $genre]), $ids);
    }

    #[Route('/decade')]
    public function decade(Request $request): Response
    {
        $decade = Query::fromRequest($request)->string('decade');
        $ids = preg_match('/^[12][0-9]{2}0$/D', $decade) === 1 ? $this->search->tracksInDecade((int) $decade, self::BROWSE) : [];

        if ($ids === []) {
            throw new NotFoundException('There is no such decade in the library.');
        }

        return $this->list("The {$decade}s", "/search/decade?decade={$decade}", $ids);
    }

    /** @param list<int> $ids */
    private function list(string $heading, string $back, array $ids): Response
    {
        return $this->render('search/list', [
            'query' => '',
            'heading' => $heading,
            'back' => $back,
            'tracks' => $this->tracks->rows($ids, $this->currentUser->id()),
            'capped' => count($ids) >= self::BROWSE,
        ]);
    }

}
