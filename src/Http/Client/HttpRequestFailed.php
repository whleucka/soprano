<?php

declare(strict_types=1);

namespace App\Http\Client;

use Psr\Http\Message\RequestInterface;

/** No response came back. Thrown from a job, it is a failed attempt the queue retries. */
final class HttpRequestFailed extends \RuntimeException
{
    public static function for(RequestInterface $request, string $reason): self
    {
        return new self(sprintf('%s %s got no response: %s', $request->getMethod(), $request->getUri()->getHost(), $reason));
    }
}
