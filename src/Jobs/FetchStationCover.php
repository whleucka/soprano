<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Repositories\RadioRepository;
use Hydra\Filesystem\Contracts\PublicStorageInterface;
use Hydra\Queue\Contracts\JobInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * A radio station's cover, copied from the station's own site to the public
 * disk, so pages show it from here: the CSP lets images come from this site
 * only, and a listener's browser never calls the station's site for one.
 *
 * Stored as it came, once GD can decode it. A cover that is gone (any 4xx),
 * too big, or not an image is recorded as a miss and not asked for again;
 * a server error or a failed connection throws, and the queue retries it,
 * as FindArtistImage does.
 */
final class FetchStationCover implements JobInterface
{
    public const DIRECTORY = 'radio';

    /** Far above any station logo; a cap on what a station's site can make us carry. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private readonly RadioRepository $radio,
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly PublicStorageInterface $disk,
        private readonly StreamFactoryInterface $streams,
    ) {}

    public function handle(array $payload): void
    {
        $id = (int) ($payload['station'] ?? 0);
        $station = $this->radio->coverOf($id);

        if ($station === null || $station['image'] !== null || $station['checked']) {
            return;
        }

        $url = $station['cover'];

        if ($url === null || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            $this->radio->recordImage($id, null);

            return;
        }

        $this->radio->recordImage($id, $this->fetch($url));
    }

    private function fetch(string $url): ?string
    {
        $response = $this->http->sendRequest($this->requests->createRequest('GET', $url)->withHeader('Accept', 'image/*'));
        $status = $response->getStatusCode();

        if ($status >= 500) {
            throw new \RuntimeException("A station's site answered {$status} for its cover");
        }

        if ($status !== 200) {
            return null;
        }

        $bytes = (string) $response->getBody();

        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES || @imagecreatefromstring($bytes) === false) {
            return null;
        }

        return $this->disk->put(self::DIRECTORY, $this->streams->createStream($bytes));
    }
}
