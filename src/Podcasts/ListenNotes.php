<?php

declare(strict_types=1);

namespace App\Podcasts;

use App\Config\PodcastConfig;
use Hydra\Cache\Contracts\StoreInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * ListenNotes' podcast API (v2), with every answer cached: the free plan
 * counts requests, and a search or a show is the same for everyone for a
 * while. Only a good answer is cached, so a failure is asked again.
 *
 * A failure throws Unavailable, saying why in words a listener can read; a
 * show or episode that does not exist is null. The key is sent as a header,
 * and never logged.
 */
final readonly class ListenNotes
{
    public const BASE = 'https://listen-api.listennotes.com/api/v2';

    public const SEARCH_TTL = 600;

    public const DETAIL_TTL = 3600;

    public const GENRES_TTL = 7 * 86400;

    public function __construct(
        private PodcastConfig $config,
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StoreInterface $cache,
        private LoggerInterface $log,
    ) {}

    public function enabled(): bool
    {
        return $this->config->enabled();
    }

    /**
     * Shows matching the words, a page of ten from the offset.
     *
     * @return array<string, mixed>
     */
    public function search(string $q, int $offset = 0): array
    {
        return $this->get('/search', ['q' => $q, 'type' => 'podcast', 'offset' => $offset, 'sort_by_date' => 0], self::SEARCH_TTL) ?? [];
    }

    /**
     * ListenNotes' best shows, overall or in a genre.
     *
     * @return array<string, mixed>
     */
    public function best(int $page = 1, ?int $genre = null): array
    {
        return $this->get('/best_podcasts', array_filter(['page' => $page, 'genre_id' => $genre]), self::DETAIL_TTL) ?? [];
    }

    /** @return array<string, mixed> */
    public function genres(): array
    {
        return $this->get('/genres', ['top_level_only' => 1], self::GENRES_TTL) ?? [];
    }

    /**
     * A show and a page of its episodes, newest first; $next is the
     * publication time (unix ms) the previous page ended at.
     *
     * @return array<string, mixed>|null null: there is no such show
     */
    public function podcast(string $id, ?int $next = null): ?array
    {
        return $this->get('/podcasts/' . rawurlencode($id), array_filter(['sort' => 'recent_first', 'next_episode_pub_date' => $next]), self::DETAIL_TTL);
    }

    /**
     * One episode, with its audio and its show.
     *
     * @return array<string, mixed>|null null: there is no such episode
     */
    public function episode(string $id): ?array
    {
        return $this->get('/episodes/' . rawurlencode($id), [], self::DETAIL_TTL);
    }

    /**
     * An episode picked at random: "just listen". Never cached, so each
     * press brings a different one.
     *
     * @return array<string, mixed>|null
     */
    public function justListen(): ?array
    {
        return $this->get('/just_listen', [], 0);
    }

    /**
     * @param array<string, scalar|null> $query
     * @return array<string, mixed>|null
     */
    private function get(string $path, array $query, int $ttl): ?array
    {
        if ($this->config->listenNotesKey === null) {
            throw Unavailable::off();
        }

        $url = self::BASE . $path . ($query === [] ? '' : '?' . http_build_query($query));
        $key = 'podcasts.ln.' . sha1($url);
        $cached = $ttl > 0 ? $this->cache->get($key) : null;

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = $this->http->sendRequest(
                $this->requests->createRequest('GET', $url)
                    ->withHeader('X-ListenAPI-Key', $this->config->listenNotesKey)
                    ->withHeader('Accept', 'application/json'),
            );
        } catch (ClientExceptionInterface $e) {
            $this->log->warning('ListenNotes did not answer {path}: {message}', ['path' => $path, 'message' => $e->getMessage()]);

            throw Unavailable::down();
        }

        $status = $response->getStatusCode();

        if ($status === 404) {
            return null;
        }

        if ($status !== 200) {
            $this->log->warning('ListenNotes answered {status} for {path}', ['status' => $status, 'path' => $path]);

            throw match (true) {
                $status === 429 => Unavailable::quota(),
                $status === 401 || $status === 403 => Unavailable::refused(),
                default => Unavailable::down(),
            };
        }

        $data = json_decode((string) $response->getBody(), true);

        if (!is_array($data)) {
            throw Unavailable::down();
        }

        if ($ttl > 0) {
            $this->cache->put($key, $data, $ttl);
        }

        return $data;
    }
}
