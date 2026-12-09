<?php

declare(strict_types=1);

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * For a controller with a heart: the library's, a podcast's, a station's.
 */
trait AnswersLikes
{
    /**
     * A heart's answer: `{"liked": bool}` to a script that asks for JSON;
     * otherwise back to the page the heart was on, which a form names in
     * `back`, or the thing's own page. Only a path on this site is followed,
     * so a crafted form cannot send a listener elsewhere.
     */
    protected function answerLike(Request $request, bool $liked, string $fallback): Response
    {
        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return $this->respond->json(['liked' => $liked]);
        }

        return $this->respond->back($request, $fallback);
    }
}
