<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\SearchRepository;
use App\Repositories\TrackRepository;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Attributes\RouteGroup;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\Responder;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Search, and browsing by genre and decade when there is nothing to search
 * for.
 *
 * Echo kept the last search in the session and rebuilt the page from
 * fragments (the box, the hero, the results); here the query is in the URL,
 * so a search can be bookmarked, shared and gone back to. Results come in
 * three groups (artists, albums, tracks), each capped.
 */
#[RouteGroup(prefix: '/search', middleware: [AuthenticateMiddleware::class])]
final class SearchController extends Controller
{
    public const ARTISTS = 12;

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
        private readonly GuardInterface $guard,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('')]
    public function index(Request $request): Response
    {
        $query = mb_substr(trim(self::param($request, 'q')), 0, self::MAX_QUERY);

        if ($query === '') {
            return $this->render('search/browse', [
                'query' => '',
                'genres' => $this->search->genres(),
                'decades' => $this->search->decades(),
            ]);
        }

        return $this->render('search/results', [
            'query' => $query,
            'artists' => $this->search->artists($query, self::ARTISTS),
            'albums' => $this->search->albums($query, self::ALBUMS),
            'tracks' => $this->tracks->rows($this->search->tracks($query, self::TRACKS), $this->userId()),
        ]);
    }

    #[Route('/genre')]
    public function genre(Request $request): Response
    {
        $genre = trim(self::param($request, 'genre'));
        $ids = $genre === '' ? [] : $this->search->tracksInGenre($genre, self::BROWSE);

        if ($ids === []) {
            throw new NotFoundException('There is no such genre in the library.');
        }

        return $this->list($genre, '/search/genre?' . http_build_query(['genre' => $genre]), $ids);
    }

    #[Route('/decade')]
    public function decade(Request $request): Response
    {
        $decade = self::param($request, 'decade');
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
            'tracks' => $this->tracks->rows($ids, $this->userId()),
            'capped' => count($ids) >= self::BROWSE,
        ]);
    }

    private static function param(Request $request, string $name): string
    {
        $value = $request->getQueryParams()[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    private function userId(): int
    {
        return (int) $this->guard->id();
    }
}
