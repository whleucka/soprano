<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Player\NowPlaying;
use App\Repositories\TrackPlayRepository;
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
 * The player's API, in JSON. Every write is a POST, CSRF token included:
 * Echo used GET so a long session could not lose its telemetry to a rotated
 * token, and Hydra's token lasts the session.
 */
#[RouteGroup(prefix: '/player', middleware: [AuthenticateMiddleware::class])]
final class PlayerController extends Controller
{
    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly TrackRepository $tracks,
        private readonly TrackPlayRepository $plays,
        private readonly NowPlaying $nowPlaying,
        private readonly GuardInterface $guard,
    ) {
        parent::__construct($respond, $view);
    }

    /**
     * Starts a track: logs the play, and answers with what to show and the
     * stream to fetch. `source` says where the play came from.
     */
    #[Route('/play/{hash}', methods: ['POST'])]
    public function play(Request $request, string $hash): Response
    {
        $track = preg_match('/^[0-9a-f]{32}$/', $hash) === 1 ? $this->tracks->findByHash($hash) : null;
        $now = $track === null ? null : $this->nowPlaying->start($track, $this->userId(), self::field($request, 'source'));

        if ($now === null) {
            throw new NotFoundException('There is no such track in the library.');
        }

        return $this->respond->json($now);
    }

    /**
     * How far a play got, sent when the player moves on, when the page is
     * hidden, and at the end. `position` and `duration` are milliseconds;
     * `ended` marks a natural end, which is never a skip.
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
            in_array(self::field($request, 'ended'), ['1', 'true'], true),
        );

        if (!$found) {
            throw new NotFoundException('There is no such play of yours.');
        }

        return $this->respond->noContent();
    }

    private function userId(): int
    {
        return (int) $this->guard->id();
    }

    private static function field(Request $request, string $name): ?string
    {
        $body = $request->getParsedBody();
        $value = is_array($body) ? ($body[$name] ?? null) : null;

        return is_scalar($value) ? (is_bool($value) ? ($value ? '1' : '0') : (string) $value) : null;
    }
}
