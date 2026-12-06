<?php

declare(strict_types=1);

namespace App\Podcasts;

use Hydra\Cache\Contracts\StoreInterface;
use Hydra\Core\Security\Signer;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

/**
 * Podcast artwork, served from this site. ListenNotes' pictures live on its
 * CDN, which the CSP's img-src 'self' refuses; and a listener's browser is
 * not to call anyone else for a picture (the station covers were decided the
 * same way). Search results are too many and too fleeting to copy to disk,
 * so a page's picture goes through /podcasts/art/{token}, fetched here and
 * kept a week in the cache.
 *
 * Not an open proxy: the token is the picture's address signed with
 * APP_KEY, so only an address this server put on a page can be fetched,
 * and only from ListenNotes' own hosts, over HTTPS.
 */
final readonly class Artwork
{
    public const TTL = 7 * 86400;

    public const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private Signer $signer,
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StoreInterface $cache,
    ) {}

    /** The path on this site for a ListenNotes picture, or null to draw the placeholder. */
    public function url(?string $remote): ?string
    {
        if ($remote === null || !self::allowed($remote)) {
            return null;
        }

        return '/podcasts/art/' . rtrim(strtr(base64_encode($this->signer->sign($remote)), '+/', '-_'), '=');
    }

    /**
     * The picture behind a token, as [bytes, content type]; null for a token
     * this server did not make, or a picture that cannot be had.
     *
     * @return array{string, string}|null
     */
    public function fetch(string $token): ?array
    {
        $signed = base64_decode(strtr($token, '-_', '+/'), true);
        $remote = $signed === false ? null : $this->signer->verify($signed);

        if ($remote === null || !self::allowed($remote)) {
            return null;
        }

        $key = 'podcasts.art.' . sha1($remote);
        $cached = $this->cache->get($key);

        if (is_array($cached) && is_string($cached[0] ?? null) && is_string($cached[1] ?? null)) {
            return [$cached[0], $cached[1]];
        }

        try {
            $response = $this->http->sendRequest($this->requests->createRequest('GET', $remote)->withHeader('Accept', 'image/*'));
        } catch (ClientExceptionInterface) {
            return null;
        }

        $bytes = (string) $response->getBody();
        $info = $response->getStatusCode() === 200 && $bytes !== '' && strlen($bytes) <= self::MAX_BYTES ? @getimagesizefromstring($bytes) : false;

        // A raster image only: an SVG served from this site could carry script.
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return null;
        }

        $picture = [$bytes, $info['mime']];
        $this->cache->put($key, $picture, self::TTL);

        return $picture;
    }

    /** HTTPS, on listennotes.com or one of its subdomains. */
    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return ($parts['scheme'] ?? '') === 'https'
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['port'])
            && ($host === 'listennotes.com' || str_ends_with($host, '.listennotes.com'));
    }
}
