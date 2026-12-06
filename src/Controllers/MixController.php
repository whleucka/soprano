<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Library\Identity;
use App\Mixes\ArtistRadio;
use App\Mixes\Stations;
use App\Repositories\ArtistRepository;
use App\Repositories\TrackRepository;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\Responder;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * A station and an artist's radio, each dealt fresh when the page opens.
 *
 * In Echo neither had a page: a click dealt straight into the queue. Until
 * the player (P6), the page shows the deal; then it gains a play button.
 */
final class MixController extends Controller
{
    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly Stations $stations,
        private readonly ArtistRadio $artistRadio,
        private readonly ArtistRepository $artists,
        private readonly TrackRepository $tracks,
        private readonly GuardInterface $guard,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('/stations/{slug}', middleware: [AuthenticateMiddleware::class])]
    public function station(string $slug): Response
    {
        $station = Stations::STATIONS[$slug] ?? throw new NotFoundException('There is no such station.');
        $user = (int) $this->guard->id();

        return $this->render('mixes/station', [
            'slug' => $slug,
            'station' => $station,
            'tracks' => $this->tracks->rows($this->stations->deal($slug, $user), $user),
        ]);
    }

    #[Route('/artist/{hash}/radio', middleware: [AuthenticateMiddleware::class])]
    public function artist(string $hash): Response
    {
        $artist = Identity::isHash($hash) ? $this->artists->findByHash($hash) : null;

        if ($artist?->id === null) {
            throw new NotFoundException('There is no such artist.');
        }

        $user = (int) $this->guard->id();

        return $this->render('mixes/artist', [
            'artist' => $artist,
            'tracks' => $this->tracks->rows($this->artistRadio->deal($artist->id, $user), $user),
        ]);
    }
}
