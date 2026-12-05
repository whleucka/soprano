<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Http\Client\HttpClientInterface;
use App\Http\Client\HttpRequestFailed;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Answers from a script, in order, and keeps every request it was sent. A
 * null in the script is a request that got no response.
 */
final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<RequestInterface> */
    public array $sent = [];

    /** @param list<array{int, string}|null> $script status and body per request */
    public function __construct(private array $script) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->sent[] = $request;
        if ($this->script === []) {
            throw new \LogicException('FakeHttpClient: no answer scripted for ' . $request->getUri());
        }

        $next = array_shift($this->script);

        if ($next === null) {
            throw HttpRequestFailed::for($request, 'scripted failure');
        }

        return new Response($next[0], [], $next[1]);
    }
}
