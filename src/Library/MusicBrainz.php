<?php

declare(strict_types=1);

namespace App\Library;

use App\Http\Client\HttpClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

/**
 * MusicBrainz's web service, for the two questions artist images ask: which
 * artist is this name, and what does MusicBrainz link them to. Keyless; it
 * asks for a User-Agent that names the caller and at most one request a second.
 */
final class MusicBrainz
{
    private const BASE = 'https://musicbrainz.org/ws/2';
    private const INTERVAL_US = 1_000_000;

    /** A search hit below this is someone else with the same name, often enough to matter. */
    public const MIN_SCORE = 95;

    private static float $lastCall = 0.0;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly int $intervalUs = self::INTERVAL_US,
    ) {}

    /** The artist MusicBrainz is sure a name means, or null. */
    public function searchArtist(string $name): ?string
    {
        $data = $this->get('/artist?' . http_build_query(['query' => 'artist:"' . addcslashes($name, '"\\') . '"', 'limit' => 1, 'fmt' => 'json']));
        $hit = $data['artists'][0] ?? null;

        if (!is_array($hit) || (int) ($hit['score'] ?? 0) < self::MIN_SCORE) {
            return null;
        }

        return self::mbid((string) ($hit['id'] ?? ''));
    }

    /**
     * The artist's URL relations, by type: "wikidata", "wikipedia" and so on,
     * each a list of URLs. Empty for an artist MusicBrainz does not know.
     *
     * @return array<string, list<string>>
     */
    public function links(string $mbid): array
    {
        $data = $this->get('/artist/' . rawurlencode($mbid) . '?inc=url-rels&fmt=json');
        $links = [];

        foreach (is_array($data['relations'] ?? null) ? $data['relations'] : [] as $relation) {
            $url = is_array($relation) ? ($relation['url']['resource'] ?? null) : null;

            if (is_string($url) && is_string($relation['type'] ?? null)) {
                $links[$relation['type']][] = $url;
            }
        }

        return $links;
    }

    /**
     * The first id of a tag that may hold several joined by "/" (a track with
     * more than one credited artist), or '' when it is not an id at all.
     */
    public static function mbid(string $value): string
    {
        $first = trim(explode('/', $value)[0]);

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $first) === 1 ? strtolower($first) : '';
    }

    /**
     * Null for a 404. 503 is MusicBrainz saying "slower", and like any other
     * status it throws, so the queue retries after its backoff.
     *
     * @return array<mixed>|null
     */
    private function get(string $path): ?array
    {
        $wait = (int) (self::$lastCall * 1_000_000 + $this->intervalUs - microtime(true) * 1_000_000);

        if ($wait > 0) {
            usleep($wait);
        }

        self::$lastCall = microtime(true);
        $response = $this->http->sendRequest(
            $this->requests->createRequest('GET', self::BASE . $path)->withHeader('Accept', 'application/json'),
        );

        if ($response->getStatusCode() === 404) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException("MusicBrainz answered {$response->getStatusCode()}");
        }

        $data = json_decode((string) $response->getBody(), true);

        return is_array($data) ? $data : null;
    }
}
