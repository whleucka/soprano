<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\CurrentUser;
use App\Player\PlayerSession;
use App\Repositories\TrackRepository;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Attributes\RouteGroup;
use Hydra\Http\Responder;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * The queue page: the track playing, what comes next in the order it will
 * play (the shuffle walk, with shuffle on), and what played before. Its
 * buttons are answered by the player module, which asks the page to draw
 * its list again after each change (soprano:queue).
 */
#[RouteGroup(middleware: [AuthenticateMiddleware::class])]
final class QueueController extends Controller
{
    /** A random queue holds thousands; the page shows the next this many. */
    public const UPCOMING = 200;

    /** And this many of those before the current one, nearest first. */
    public const EARLIER = 50;

    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly PlayerSession $session,
        private readonly TrackRepository $tracks,
        private readonly CurrentUser $currentUser,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('/queue')]
    public function index(): Response
    {
        return $this->render('player/queue', $this->lists());
    }

    /** The queue page's own region, drawn again after each change (soprano:queue). */
    #[Route('/queue/body')]
    public function body(): Response
    {
        return $this->render('player/queue-body', $this->lists(), layout: false);
    }

    /**
     * The queue as the panel beside the page shows it on a wide screen:
     * no layout, asked for when the panel opens and again after each
     * change while it is open.
     */
    #[Route('/queue/panel')]
    public function panel(): Response
    {
        return $this->render('player/queue-panel', $this->lists(), layout: false);
    }

    /**
     * The track playing, what is next and what came before, each with its
     * place in the list, for the page and the panel alike.
     *
     * @return array{remote: array<string, mixed>|null, now: array<string, mixed>|null, upcoming: list<array<string, mixed>>, more: int, earlier: list<array<string, mixed>>, shuffle: bool, repeat: string, count: int}
     */
    private function lists(): array
    {
        $queue = $this->session->queue($this->currentUser->id());
        $around = $queue->around();
        $upcoming = array_slice($around['upcoming'], 0, self::UPCOMING);
        $earlier = array_reverse(array_slice($around['earlier'], -self::EARLIER));
        $current = $queue->current() === null ? [] : [$queue->index];
        $cards = $this->tracks->rowsById(array_map(static fn (int $at): int => $queue->tracks[$at], [...$current, ...$upcoming, ...$earlier]), $this->currentUser->id());
        $rows = static fn (array $positions): array => array_values(array_filter(array_map(
            static fn (int $at): ?array => isset($cards[$queue->tracks[$at]]) ? ['index' => $at] + $cards[$queue->tracks[$at]] : null,
            $positions,
        )));

        // A station or an episode plays in place of the queue, which it empties.
        $playing = $this->session->now();
        $remote = in_array($playing['type'] ?? null, ['radio', 'podcast'], true) ? $playing : null;

        return [
            'remote' => $remote,
            'now' => $rows($current)[0] ?? null,
            'upcoming' => $rows($upcoming),
            'more' => count($around['upcoming']) - count($upcoming),
            'earlier' => $rows($earlier),
            'shuffle' => $queue->shuffle,
            'repeat' => $queue->repeat,
            'count' => $queue->count(),
        ];
    }
}
