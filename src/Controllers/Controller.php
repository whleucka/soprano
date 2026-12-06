<?php

declare(strict_types=1);

namespace App\Controllers;

use Hydra\Kernel\Controller as KernelController;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The app-owned extension point for helpers every controller in this project
 * should have. The response and view helpers stay in {@see KernelController} so
 * they cannot drift between Hydra apps.
 */
abstract class Controller extends KernelController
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

        $body = $request->getParsedBody();
        $back = is_array($body) && is_string($body['back'] ?? null) ? $body['back'] : '';

        return $this->respond->redirect(LibraryController::isLocalPath($back) ? $back : $fallback);
    }
}
