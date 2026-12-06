<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Player\PlayerSession;
use App\Repositories\TrackRepository;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Responder;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * The queue page: the track playing, what comes next in the order it will
 * play (the shuffle walk, with shuffle on), and what played before. Its
 * buttons are answered by the player module, which asks the page to draw
 * its list again after each change (soprano:queue).
 */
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
        private readonly GuardInterface $guard,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('/queue', middleware: [AuthenticateMiddleware::class])]
    public function index(): Response
    {
        $queue = $this->session->queue((int) $this->guard->id());
        $around = $queue->around();
        $upcoming = array_slice($around['upcoming'], 0, self::UPCOMING);
        $earlier = array_reverse(array_slice($around['earlier'], -self::EARLIER));
        $current = $queue->current() === null ? [] : [$queue->index];
        $cards = $this->tracks->cardsById(array_map(static fn (int $at): int => $queue->tracks[$at], [...$current, ...$upcoming, ...$earlier]));
        $rows = static fn (array $positions): array => array_values(array_filter(array_map(
            static fn (int $at): ?array => isset($cards[$queue->tracks[$at]]) ? ['index' => $at] + $cards[$queue->tracks[$at]] : null,
            $positions,
        )));

        return $this->render('player/queue', [
            'now' => $rows($current)[0] ?? null,
            'upcoming' => $rows($upcoming),
            'more' => count($around['upcoming']) - count($upcoming),
            'earlier' => $rows($earlier),
            'shuffle' => $queue->shuffle,
            'repeat' => $queue->repeat,
            'count' => $queue->count(),
        ]);
    }
}
