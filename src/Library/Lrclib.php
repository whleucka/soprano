<?php

declare(strict_types=1);

namespace App\Library;

use App\Http\Client\HttpClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

/**
 * LRCLIB (lrclib.net): keyless, public lyrics, plain and timestamped (LRC).
 *
 * Only the exact /api/get is used, never /api/search: a search fills a track
 * with the wrong song's lyrics often enough to be worse than none. LRCLIB asks
 * callers to identify themselves and to go gently, so the client's User-Agent
 * names the app and calls are kept a second apart.
 */
final class Lrclib
{
    private const GET = 'https://lrclib.net/api/get';
    private const INTERVAL_US = 1_000_000;

    /** Shared by every instance in the process: one worker, one pace. */
    private static float $lastCall = 0.0;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly int $intervalUs = self::INTERVAL_US,
    ) {}

    /**
     * Null is an answer: LRCLIB has nothing for this track. A status other
     * than 200 or 404 throws, so the job is retried rather than marked a miss.
     *
     * @return array{plain: string, synced: ?string}|null
     */
    public function find(string $title, string $artist, ?string $album, int $durationSeconds): ?array
    {
        $query = http_build_query(array_filter([
            'track_name' => $title,
            'artist_name' => $artist,
            'album_name' => $album,
            'duration' => $durationSeconds,
        ], static fn (mixed $v): bool => $v !== null && $v !== ''));

        $this->pace();
        $response = $this->http->sendRequest(
            $this->requests->createRequest('GET', self::GET . '?' . $query)->withHeader('Accept', 'application/json'),
        );

        if ($response->getStatusCode() === 404) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException("LRCLIB answered {$response->getStatusCode()}");
        }

        $data = json_decode((string) $response->getBody(), true);

        return is_array($data) ? self::lyrics($data) : null;
    }

    /**
     * Some entries carry only timestamped lines; the plain text is made from
     * them, so there is always something to show when the synced view is off.
     *
     * @param array<mixed> $data
     * @return array{plain: string, synced: ?string}|null
     */
    private static function lyrics(array $data): ?array
    {
        $plain = is_string($data['plainLyrics'] ?? null) && trim($data['plainLyrics']) !== '' ? $data['plainLyrics'] : null;
        $synced = is_string($data['syncedLyrics'] ?? null) && trim($data['syncedLyrics']) !== '' ? $data['syncedLyrics'] : null;
        $plain ??= $synced === null ? null : self::untimed($synced);

        return $plain === null || $plain === '' ? null : ['plain' => $plain, 'synced' => $synced];
    }

    /** "[01:02.34] words" is "words"; lines that were only a timestamp go. */
    public static function untimed(string $lrc): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $lrc) ?: [];
        $lines = array_map(static fn (string $line): string => trim((string) preg_replace('/\[\d+:\d+(?:\.\d+)?\]/', '', $line)), $lines);

        return implode("\n", array_values(array_filter($lines, static fn (string $line): bool => $line !== '')));
    }

    private function pace(): void
    {
        $wait = (int) (self::$lastCall * 1_000_000 + $this->intervalUs - microtime(true) * 1_000_000);

        if ($wait > 0) {
            usleep($wait);
        }

        self::$lastCall = microtime(true);
    }
}
