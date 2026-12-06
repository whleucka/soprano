<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Library\Identity;
use App\Podcasts\Artwork;
use App\Podcasts\Podcasts;
use App\Podcasts\Unavailable;
use App\Repositories\PodcastProgressRepository;
use App\Repositories\PodcastRepository;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\ParsedBody;
use Hydra\Http\Query;
use Hydra\Http\Responder;
use Hydra\Http\Status;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Podcasts: search and ListenNotes' best, a show and its episodes, liked
 * shows and episodes in progress.
 *
 * Echo loaded each of these as an htmx fragment with "load more" appending;
 * here each is a page, and the next page is a link. When ListenNotes cannot
 * answer (no key, quota spent, down), the page says why with a 503, and
 * what is kept here (liked shows, progress) still shows. Playing an episode
 * is the player's, in P6.
 */
final class PodcastController extends Controller
{
    public const MAX_QUERY = 200;

    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly Podcasts $podcasts,
        private readonly PodcastRepository $likes,
        private readonly PodcastProgressRepository $progress,
        private readonly Artwork $artwork,
        private readonly GuardInterface $guard,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('/podcasts', middleware: [AuthenticateMiddleware::class])]
    public function index(): Response
    {
        $genres = [];
        $problem = null;

        if ($this->podcasts->enabled()) {
            try {
                $genres = $this->podcasts->genres();
            } catch (Unavailable $e) {
                $problem = $e->getMessage();
            }
        } else {
            $problem = Unavailable::off()->getMessage();
        }

        return $this->render('podcasts/index', [
            'genres' => $genres,
            'problem' => $problem,
            'liked' => $this->podcasts->liked($this->userId()),
            'progress' => $this->podcasts->inProgress($this->userId()),
        ]);
    }

    #[Route('/podcasts/search', middleware: [AuthenticateMiddleware::class])]
    public function search(Request $request): Response
    {
        $query = Query::fromRequest($request);
        $q = mb_substr(trim($query->string('q')), 0, self::MAX_QUERY);
        $offset = max(0, (int) $query->int('offset', 0));

        if ($q === '') {
            return $this->respond->redirect('/podcasts');
        }

        try {
            $found = $this->podcasts->search($q, $offset, $this->userId());
        } catch (Unavailable $e) {
            return $this->unavailable($e, 'Podcast search');
        }

        return $this->render('podcasts/list', [
            'heading' => "Podcasts for “{$q}”",
            'q' => $q,
            'shows' => $found['shows'],
            'more' => $found['next'] === null ? null : '/podcasts/search?' . http_build_query(['q' => $q, 'offset' => $found['next']]),
            'empty' => "No podcasts found for “{$q}”.",
            'back' => '/podcasts/search?' . http_build_query(['q' => $q, 'offset' => $offset]),
        ]);
    }

    #[Route('/podcasts/best', middleware: [AuthenticateMiddleware::class])]
    public function best(Request $request): Response
    {
        $query = Query::fromRequest($request);
        $genre = $query->int('genre');
        $genre = $genre !== null && $genre > 0 ? $genre : null;
        $page = max(1, (int) $query->int('page', 1));

        try {
            $found = $this->podcasts->best($genre, $page, $this->userId());
        } catch (Unavailable $e) {
            return $this->unavailable($e, 'Best podcasts');
        }

        return $this->render('podcasts/list', [
            'heading' => $found['genre'] !== null ? "Best {$found['genre']} podcasts" : 'Best podcasts',
            'q' => '',
            'shows' => $found['shows'],
            'more' => $found['next'] === null ? null : '/podcasts/best?' . http_build_query(array_filter(['genre' => $genre, 'page' => $found['next']])),
            'empty' => 'No podcasts here right now.',
            'back' => '/podcasts/best?' . http_build_query(array_filter(['genre' => $genre, 'page' => $page > 1 ? $page : null])),
        ]);
    }

    /** A picture for a podcast page, from ListenNotes by way of this site (Artwork). */
    #[Route('/podcasts/art/{token}', middleware: [AuthenticateMiddleware::class])]
    public function art(string $token): Response
    {
        $picture = strlen($token) <= 4096 ? $this->artwork->fetch($token) : null;

        if ($picture === null) {
            throw new NotFoundException('There is no such picture.');
        }

        return $this->respond->text($picture[0])
            ->withHeader('Content-Type', $picture[1])
            ->withHeader('Cache-Control', 'private, max-age=' . Artwork::TTL);
    }

    /** Takes an episode out of Continue listening, from a page; the player has its own (P4). */
    #[Route('/podcasts/progress/{episode}/dismiss', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function dismiss(Request $request, string $episode): Response
    {
        if (Identity::isHash($episode)) {
            $this->progress->dismiss($this->userId(), $episode);
        }

        $back = ParsedBody::fromRequest($request)->string('back');

        return $this->respond->redirect(LibraryController::isLocalPath($back) ? $back : '/podcasts');
    }

    #[Route('/podcasts/{hash}', middleware: [AuthenticateMiddleware::class])]
    public function show(Request $request, string $hash): Response
    {
        if (!Identity::isHash($hash)) {
            throw new NotFoundException('There is no such podcast.');
        }

        $next = Query::fromRequest($request)->int('next');
        $next = $next !== null && $next > 0 ? $next : null;

        try {
            $found = $this->podcasts->show($hash, $next, $this->userId());
        } catch (Unavailable $e) {
            // A liked show still has its snapshot: show that, without episodes.
            $kept = $this->likes->snapshot($hash);

            if ($kept === null) {
                return $this->unavailable($e, 'Podcast');
            }

            $found = ['show' => $kept + ['description' => '', 'liked' => isset($this->likes->likedAmong($this->userId(), [$hash])[$hash]), 'art' => $this->artwork->url($kept['image'])], 'episodes' => [], 'next' => null];

            return $this->render('podcasts/show', $found + ['problem' => $e->getMessage(), 'here' => "/podcasts/{$hash}"], Status::ServiceUnavailable);
        }

        if ($found === null) {
            throw new NotFoundException('There is no such podcast.');
        }

        return $this->render('podcasts/show', $found + [
            'problem' => null,
            'here' => "/podcasts/{$hash}" . ($next === null ? '' : "?next={$next}"),
        ]);
    }

    #[Route('/podcasts/{hash}/like', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function like(Request $request, string $hash): Response
    {
        if (!Identity::isHash($hash)) {
            throw new NotFoundException('There is no such podcast.');
        }

        try {
            $liked = $this->podcasts->toggleLike($hash, $this->userId());
        } catch (Unavailable $e) {
            return $this->unavailable($e, 'Podcast');
        }

        if ($liked === null) {
            throw new NotFoundException('There is no such podcast.');
        }

        return $this->answerLike($request, $liked, "/podcasts/{$hash}");
    }

    private function unavailable(Unavailable $e, string $title): Response
    {
        return $this->render('podcasts/unavailable', ['title' => $title, 'problem' => $e->getMessage()], Status::ServiceUnavailable);
    }

    private function userId(): int
    {
        return (int) $this->guard->id();
    }
}
