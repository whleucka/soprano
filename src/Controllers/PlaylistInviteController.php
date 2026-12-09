<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\CurrentUser;
use App\Auth\Intended;
use App\Repositories\PlaylistRepository;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Responder;
use Hydra\Http\Status;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * A playlist's invite link: the page that offers to join, and joining.
 * The owner turns the link on and off from the playlist (PlaylistController).
 */
final class PlaylistInviteController extends Controller
{
    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly PlaylistRepository $playlists,
        private readonly CurrentUser $currentUser,
        private readonly Intended $intended,
    ) {
        parent::__construct($respond, $view);
    }

    /**
     * Not behind AuthenticateMiddleware: a guest is sent to sign in as it
     * would send them, with this link kept to come back to (Intended).
     * Any token is taken, so a link mangled in pasting still gets the page
     * that says the invitation has ended rather than a bare 404.
     */
    #[Route('/invite/{token}')]
    public function show(string $token): Response
    {
        if (!$this->currentUser->check()) {
            $this->intended->remember("/invite/{$token}");

            return $this->respond->redirect('/login');
        }

        $playlist = $this->playlists->findByInvite($token);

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

    #[Route('/invite/{token:[0-9a-f]{32}}', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function accept(string $token): Response
    {
        $playlist = $this->playlists->findByInvite($token);

        if ($playlist === null) {
            // Turned off between opening the page and pressing Join.
            return $this->render('playlists/invite', ['playlist' => null], Status::NotFound);
        }

        if ($playlist->userId !== $this->currentUser->id()) {
            $this->playlists->join($playlist->id, $this->currentUser->id());
        }

        return $this->respond->redirect("/playlists/{$playlist->hash}");
    }
}
