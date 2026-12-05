<?php

declare(strict_types=1);

namespace App\Http\Client;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Sends a request with curl. Every request carries the app's User-Agent, which
 * the public music APIs ask for so they can tell callers apart, and a short
 * timeout, because the callers are queued jobs a hung host would stall.
 * Redirects are followed, as far as five.
 */
final class CurlHttpClient implements HttpClientInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        private readonly string $userAgent,
        private readonly int $timeout = 20,
    ) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $headers = [];

        foreach ($request->getHeaders() as $name => $values) {
            $headers[] = $name . ': ' . implode(', ', $values);
        }

        $body = (string) $request->getBody();
        $responseHeaders = [];
        $curl = curl_init((string) $request->getUri());

        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $request->getMethod(),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => $request->getHeaderLine('User-Agent') ?: $this->userAgent,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_ENCODING => '',
            // Each redirect starts its headers again; only the last response's are kept.
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[trim($name)][] = trim($value);
                }

                return strlen($line);
            },
        ] + ($body !== '' ? [CURLOPT_POSTFIELDS => $body] : []));

        $content = curl_exec($curl);

        if (!is_string($content)) {
            throw HttpRequestFailed::for($request, curl_error($curl));
        }

        $response = $this->responses
            ->createResponse((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE))
            ->withBody($this->streams->createStream($content));

        foreach ($responseHeaders as $name => $values) {
            $response = $response->withHeader($name, $values);
        }

        return $response;
    }
}
