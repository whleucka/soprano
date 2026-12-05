<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Entities\Album;
use App\Entities\Artist;
use App\Entities\Track;
use App\Library\Identity;
use App\Repositories\AlbumRepository;
use App\Repositories\ArtistRepository;
use App\Repositories\TrackLikeRepository;
use App\Repositories\TrackLyricsRepository;
use App\Repositories\TrackRepository;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\Responder;
use Hydra\View\Contracts\ViewInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The library's pages, one per album, artist and track, and their hearts.
 *
 * Echo built each page from fragments htmx fetched one by one (the actions,
 * the heart, the track list). Here a page is one request; which parts P6
 * swaps in place is P6's to decide. A heart is a POST: from a form it goes
 * back where it was clicked, and asked for JSON it answers with the state.
 */
final class LibraryController extends Controller
{
    /** How many of an artist's tracks the "most played" list shows. */
    public const TOP_TRACKS = 10;

    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly AlbumRepository $albums,
        private readonly ArtistRepository $artists,
        private readonly TrackRepository $tracks,
        private readonly TrackLikeRepository $likes,
        private readonly TrackLyricsRepository $lyrics,
        private readonly GuardInterface $guard,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('/album/{hash}', middleware: [AuthenticateMiddleware::class])]
    public function album(string $hash): Response
    {
        $album = $this->albumOrFail($hash);
        $tracks = $this->tracks->rows($this->tracks->idsOfAlbum((int) $album->id), $this->userId());

        return $this->render('library/album', [
            'album' => $album,
            'artist' => $this->artists->find($album->artistId),
            'tracks' => $tracks,
            'liked' => $tracks !== [] && !in_array(false, array_column($tracks, 'liked'), true),
            'length' => array_sum(array_map(static fn (array $track): int => $track['length_ms'] ?? 0, $tracks)),
            'discs' => count(array_unique(array_map(static fn (array $track): int => $track['disc'] ?? 1, $tracks))),
        ]);
    }

    #[Route('/artist/{hash}', middleware: [AuthenticateMiddleware::class])]
    public function artist(string $hash): Response
    {
        $artist = $this->artistOrFail($hash);
        $id = (int) $artist->id;
        $top = $this->tracks->topOfArtist($id, self::TOP_TRACKS);

        return $this->render('library/artist', [
            'artist' => $artist,
            'stats' => $this->artists->stats($id),
            'albums' => $this->albums->discography($id),
            'top' => $this->tracks->rows(array_keys($top), $this->userId()),
            'plays' => $top,
            'liked' => $this->likes->allLiked($this->userId(), $this->tracks->idsPerformedBy($id)),
        ]);
    }

    #[Route('/track/{hash}', middleware: [AuthenticateMiddleware::class])]
    public function track(string $hash): Response
    {
        $track = $this->trackOrFail($hash);
        $id = (int) $track->id;

        return $this->render('library/track', [
            'track' => $track,
            'card' => $this->tracks->card($id),
            'lyrics' => $this->lyrics->find($id),
            'liked' => $this->likes->allLiked($this->userId(), [$id]),
        ]);
    }

    #[Route('/album/{hash}/like', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function likeAlbum(Request $request, string $hash): Response
    {
        $album = $this->albumOrFail($hash);
        $liked = $this->likes->toggle($this->userId(), $this->tracks->idsOfAlbum((int) $album->id));

        return $this->answer($request, $liked, "/album/{$album->hash}");
    }

    #[Route('/artist/{hash}/like', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function likeArtist(Request $request, string $hash): Response
    {
        $artist = $this->artistOrFail($hash);
        $liked = $this->likes->toggle($this->userId(), $this->tracks->idsPerformedBy((int) $artist->id));

        return $this->answer($request, $liked, "/artist/{$artist->hash}");
    }

    #[Route('/track/{hash}/like', methods: ['POST'], middleware: [AuthenticateMiddleware::class])]
    public function likeTrack(Request $request, string $hash): Response
    {
        $track = $this->trackOrFail($hash);
        $liked = $this->likes->toggle($this->userId(), [(int) $track->id]);

        return $this->answer($request, $liked, "/track/{$track->hash}");
    }

    /**
     * Back to the page the heart was on, which a form names in `back`, or
     * the thing's own page. Only a path on this site is followed, so a
     * crafted form cannot send a listener elsewhere.
     */
    private function answer(Request $request, bool $liked, string $fallback): Response
    {
        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return $this->respond->json(['liked' => $liked]);
        }

        $body = $request->getParsedBody();
        $back = is_array($body) && is_string($body['back'] ?? null) ? $body['back'] : '';

        return $this->respond->redirect(self::isLocalPath($back) ? $back : $fallback);
    }

    /** "/album/x#tracks" yes; "//evil.example", "/\evil", "https://..." and control characters no. */
    public static function isLocalPath(string $path): bool
    {
        return strlen($path) <= 2000
            && preg_match('#^/(?![/\\\\])[^\x00-\x1f\x7f\\\\]*$#D', $path) === 1;
    }

    private function albumOrFail(string $hash): Album
    {
        $album = Identity::isHash($hash) ? $this->albums->findByHash($hash) : null;

        return $album?->id === null ? throw new NotFoundException('There is no such album.') : $album;
    }

    private function artistOrFail(string $hash): Artist
    {
        $artist = Identity::isHash($hash) ? $this->artists->findByHash($hash) : null;

        return $artist?->id === null ? throw new NotFoundException('There is no such artist.') : $artist;
    }

    private function trackOrFail(string $hash): Track
    {
        $track = Identity::isHash($hash) ? $this->tracks->findByHash($hash) : null;

        return $track?->id === null ? throw new NotFoundException('There is no such track.') : $track;
    }

    private function userId(): int
    {
        return (int) $this->guard->id();
    }
}
