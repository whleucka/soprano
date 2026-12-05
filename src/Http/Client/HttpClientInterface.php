<?php

declare(strict_types=1);

namespace App\Http\Client;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PSR-18's ClientInterface in all but name: psr/http-client is not installed,
 * and Hydra has no HTTP client yet (SPEC §7). When one lands, implementations
 * swap this for Psr\Http\Client\ClientInterface and callers do not change.
 *
 * Like PSR-18, a response is a response whatever its status: a 404 is an
 * answer. Only a request that got no answer at all throws.
 */
interface HttpClientInterface
{
    /** @throws HttpRequestFailed when there was no response: DNS, connect, timeout, TLS */
    public function sendRequest(RequestInterface $request): ResponseInterface;
}
