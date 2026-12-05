<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Library\Identity;
use App\Entities\Track;
use App\Http\Sendfile;
use App\Player\Playback;
use App\Player\Stream;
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
 * A track's audio, for a signed-in listener's <audio> element.
 *
 * ?v=opus or ?v=source names the file, as the player's "now playing" said
 * to fetch it, so the gain that came with that answer matches the bytes
 * that arrive. Without it, the stream chooses as Playback does.
 */
final class StreamController extends Controller
{
    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly TrackRepository $tracks,
        private readonly Playback $playback,
        private readonly Sendfile $sendfile,
        private readonly GuardInterface $guard,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('/player/stream/{hash}', middleware: [AuthenticateMiddleware::class])]
    public function stream(Request $request, string $hash): Response
    {
        $track = Identity::isHash($hash) ? $this->tracks->findByHash($hash) : null;

        if ($track === null) {
            throw new NotFoundException('There is no such track.');
        }

        $variant = $request->getQueryParams()['v'] ?? null;
        [$file, $type] = match ($variant) {
            Stream::SOURCE => [$this->playback->source($track), $track->mimeType],
            Stream::OPUS => [$this->playback->opus($track), 'audio/ogg'],
            default => $this->chosen($track),
        };

        if ($file === null) {
            throw new NotFoundException($variant === Stream::OPUS
                ? 'This track has no Opus encode yet; ask for ?v=source.'
                : "This track's file is not in the library.");
        }

        return $this->sendfile->respond($request, $file, $type);
    }

    /** @return array{0: ?string, 1: string} */
    private function chosen(Track $track): array
    {
        $stream = $this->playback->choose($track, (int) $this->guard->id());

        return $stream === null ? [null, ''] : [$stream->file, $stream->contentType];
    }
}
