<?php

declare(strict_types=1);

namespace App\Library;

use App\Http\Client\HttpClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

/**
 * Wikidata, Wikipedia and Commons, for one thing: a picture of an artist.
 * Wikidata's P18 ("image") is the curated one; a Wikipedia article's lead
 * image is the fallback.
 */
final class Wikimedia
{
    /** Commons scales to this width on its side, so the download is already the size the page uses. */
    public const WIDTH = 500;

    /** A Wikipedia original wider than this is swapped for the article's thumbnail. */
    private const MAX_ORIGINAL_WIDTH = 1200;

    /** Refused past this: no artist photo needs it, and it is all held in memory. */
    public const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly RequestFactoryInterface $requests,
    ) {}

    /** The image's URL on Commons, scaled, from a Wikidata item URL. Null without a P18. */
    public function wikidataImage(string $itemUrl): ?string
    {
        if (preg_match('~/(Q\d+)$~', $itemUrl, $m) !== 1) {
            return null;
        }

        $data = $this->json("https://www.wikidata.org/wiki/Special:EntityData/{$m[1]}.json");
        $file = $data['entities'][$m[1]]['claims']['P18'][0]['mainsnak']['datavalue']['value'] ?? null;

        return is_string($file) && $file !== ''
            ? 'https://commons.wikimedia.org/wiki/Special:FilePath/' . rawurlencode($file) . '?width=' . self::WIDTH
            : null;
    }

    /** The article's lead image, from a Wikipedia article URL. Null without one. */
    public function wikipediaImage(string $articleUrl): ?string
    {
        if (preg_match('~^https?://([a-z-]+)\.wikipedia\.org/wiki/(.+)$~i', $articleUrl, $m) !== 1) {
            return null;
        }

        // The title in the URL is already percent-encoded, and is passed on as it is.
        $data = $this->json("https://{$m[1]}.wikipedia.org/api/rest_v1/page/summary/{$m[2]}");
        $original = $data['originalimage'] ?? null;
        $thumbnail = $data['thumbnail']['source'] ?? null;

        if (is_array($original) && is_string($original['source'] ?? null) && (int) ($original['width'] ?? PHP_INT_MAX) <= self::MAX_ORIGINAL_WIDTH) {
            return $original['source'];
        }

        return is_string($thumbnail) ? $thumbnail : null;
    }

    /** The image's bytes: null when it is not there, or too big to want. */
    public function download(string $url): ?string
    {
        $response = $this->http->sendRequest($this->requests->createRequest('GET', $url));

        if ($response->getStatusCode() === 404) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException("Wikimedia answered {$response->getStatusCode()} for an image");
        }

        $bytes = (string) $response->getBody();

        return $bytes === '' || strlen($bytes) > self::MAX_BYTES ? null : $bytes;
    }

    /** @return array<mixed>|null */
    private function json(string $url): ?array
    {
        $response = $this->http->sendRequest($this->requests->createRequest('GET', $url)->withHeader('Accept', 'application/json'));

        if ($response->getStatusCode() === 404) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException("Wikimedia answered {$response->getStatusCode()}");
        }

        $data = json_decode((string) $response->getBody(), true);

        return is_array($data) ? $data : null;
    }
}
