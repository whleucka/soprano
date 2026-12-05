<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Hydra\HttpClient\Testing\FakeClient;
use Nyholm\Psr7\Factory\Psr17Factory;

/**
 * hydrakit/http-client's FakeClient, scripted in one line: a status and body
 * per request, in order, and a null for a request that gets no response.
 */
final class FakeHttp
{
    /** @param list<array{int, string}|null> $script */
    public static function script(array $script): FakeClient
    {
        $factory = new Psr17Factory;
        $client = new FakeClient($factory, $factory);

        foreach ($script as $answer) {
            $answer === null ? $client->failNext() : $client->respond($answer[0], $answer[1]);
        }

        return $client;
    }
}
