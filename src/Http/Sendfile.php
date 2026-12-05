<?php

declare(strict_types=1);

namespace App\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * A file on disk as the response, sent by nginx where it can be and by PHP
 * where it cannot.
 *
 * Behind nginx, PHP decides who may have which file and answers with an
 * X-Accel-Redirect to an `internal` location. nginx then sends the bytes
 * itself, ranges and all, and no PHP worker is held for the length of a song.
 * Only directories listed in $locations go that way, and only the location
 * blocks in docker/nginx/default.conf can serve them.
 *
 * Anywhere else (the tests, `php -S`) PHP answers Range requests itself, with
 * one range per request, as browsers ask for audio. Hydra's emitter writes a
 * body in one piece, so a range is read into memory, at most MAX_RANGE bytes:
 * an open-ended "bytes=0-" gets the first 8 MiB, which a media element
 * follows with the next request. A whole-file 200 reads the whole file.
 *
 * Hydra has no sendfile yet (SPEC §7). This is shaped to become a Responder
 * method.
 */
final class Sendfile
{
    public const MAX_RANGE = 8 * 1024 * 1024;

    /**
     * @param array<string, string> $locations directory => the internal URI prefix nginx serves it under
     */
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly bool $nginx,
        private readonly array $locations = [],
    ) {}

    public function respond(ServerRequestInterface $request, string $file, string $contentType, string $cacheControl = 'private, no-cache'): ResponseInterface
    {
        if ($this->nginx && ($uri = $this->internalUri($file)) !== null) {
            // nginx keeps Content-Type and Cache-Control from this response,
            // and works out length, ranges and validators from the file.
            return $this->responses->createResponse(200)
                ->withHeader('X-Accel-Redirect', $uri)
                ->withHeader('Content-Type', $contentType)
                ->withHeader('Cache-Control', $cacheControl);
        }

        return $this->fromPhp($request, $file, $contentType, $cacheControl);
    }

    private function fromPhp(ServerRequestInterface $request, string $file, string $contentType, string $cacheControl): ResponseInterface
    {
        clearstatcache(true, $file);
        $size = (int) filesize($file);
        $mtime = (int) filemtime($file);
        $etag = sprintf('"%x-%x"', $mtime, $size);

        $response = $this->responses->createResponse(200)
            ->withHeader('Content-Type', $contentType)
            ->withHeader('Cache-Control', $cacheControl)
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('ETag', $etag)
            ->withHeader('Last-Modified', gmdate('D, d M Y H:i:s', $mtime) . ' GMT');

        $ifRange = $request->getHeaderLine('If-Range');
        $range = ($ifRange === '' || $ifRange === $etag) ? self::range($request->getHeaderLine('Range'), $size) : null;

        if ($range === false) {
            return $response->withStatus(416)
                ->withHeader('Content-Range', "bytes */{$size}")
                ->withBody($this->streams->createStream(''));
        }

        if ($range === null) {
            return $response->withHeader('Content-Length', (string) $size)
                ->withBody($this->streams->createStreamFromFile($file, 'rb'));
        }

        [$start, $end] = $range;
        $length = $end - $start + 1;
        $handle = fopen($file, 'rb');

        if ($handle === false) {
            throw new \RuntimeException("Could not open {$file} to send it.");
        }

        fseek($handle, $start);
        $bytes = (string) fread($handle, $length);
        fclose($handle);

        return $response->withStatus(206)
            ->withHeader('Content-Range', "bytes {$start}-{$end}/{$size}")
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withBody($this->streams->createStream($bytes));
    }

    /**
     * The one range asked for, clamped to the file and to MAX_RANGE; null to
     * send the whole file (no Range, one PHP does not read, or several);
     * false when it starts past the end.
     *
     * @return array{0: int, 1: int}|false|null
     */
    public static function range(string $header, int $size): array|false|null
    {
        if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }

        if ($m[1] === '') {
            // "bytes=-500": the last 500 bytes.
            $start = max(0, $size - (int) $m[2]);
            $end = $size - 1;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        }

        if ($size === 0 || $start >= $size || $end < $start) {
            return false;
        }

        return [$start, min($end, $start + self::MAX_RANGE - 1)];
    }

    private function internalUri(string $file): ?string
    {
        foreach ($this->locations as $directory => $prefix) {
            $directory = rtrim($directory, '/') . '/';

            if (str_starts_with($file, $directory) && !str_contains($file, '/../')) {
                $relative = substr($file, strlen($directory));

                return rtrim($prefix, '/') . '/' . implode('/', array_map(rawurlencode(...), explode('/', $relative)));
            }
        }

        return null;
    }
}
