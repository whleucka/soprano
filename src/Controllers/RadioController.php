<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Library\Identity;
use App\Repositories\RadioRepository;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\Responder;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Internet radio: the curated stations, the liked ones first, then by
 * country; and their hearts. Playing a station is the player's, in P6.
 */
final class RadioController extends Controller
{
    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly RadioRepository $radio,
        private readonly GuardInterface $guard,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('/radio', middleware: [AuthenticateMiddleware::class])]
    public function index(): Response
    {
        $stations = $this->radio->all((int) $this->guard->id());
        $groups = [];
        $liked = array_values(array_filter($stations, static fn (array $s): bool => $s['liked']));

        if ($liked !== []) {
            $groups['Liked'] = $liked;
        }

        foreach ($stations as $station) {
            $groups[$station['country'] ?? 'Elsewhere'][] = $station;
        }

        return $this->render('radio/index', ['groups' => $groups]);
    }

    #[Route('/radio/{hash}/like', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function like(Request $request, string $hash): Response
    {
        $id = Identity::isHash($hash) ? $this->radio->idOf($hash) : null;

        if ($id === null) {
            throw new NotFoundException('There is no such station.');
        }

        return $this->answerLike($request, $this->radio->toggleLike((int) $this->guard->id(), $id), '/radio');
    }
}
