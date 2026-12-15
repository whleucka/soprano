<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Repositories\RadioRepository;
use Hydra\Filesystem\Contracts\PublicStorageInterface;
use Hydra\Queue\Contracts\JobInterface;
use Hydra\Queue\Worker;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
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
 *
 * Until the station has failed TRIES times: then it is recorded as a miss
 * too. Some sites never answer us (cbc.ca stalls a request that names
 * itself the way ours does), and without a count such a station stayed
 * unchecked, was queued again every night, and ran out of tries every night.
 */
final class FetchStationCover implements JobInterface
{
    public const DIRECTORY = 'radio';

    /** Far above any station logo; a cap on what a station's site can make us carry. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Failed fetches a station gets in all before it is a miss: as many as the queue gives one job. */
    public const TRIES = Worker::DEFAULT_TRIES;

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

        try {
            $response = $this->ask($url);
        } catch (ClientExceptionInterface|\RuntimeException $e) {
            if ($this->radio->recordCoverFailure($id) < self::TRIES) {
                throw $e;
            }

            $this->radio->recordImage($id, null);

            return;
        }

        $this->radio->recordImage($id, $this->store($response));
    }

    /** Throws when the site gave no answer worth keeping, for the queue to retry. */
    private function ask(string $url): ResponseInterface
    {
        $response = $this->http->sendRequest($this->requests->createRequest('GET', $url)->withHeader('Accept', 'image/*'));
        $status = $response->getStatusCode();

        if ($status >= 500) {
            throw new \RuntimeException("A station's site answered {$status} for its cover");
        }

        return $response;
    }

    private function store(ResponseInterface $response): ?string
    {
        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $bytes = (string) $response->getBody();

        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES || @imagecreatefromstring($bytes) === false) {
            return null;
        }

        return $this->disk->put(self::DIRECTORY, $this->streams->createStream($bytes));
    }
}
