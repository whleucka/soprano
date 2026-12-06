<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Hydra\Http\Htmx;
use Hydra\Http\HtmxRedirectMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Hydra's HtmxRedirectMiddleware, except for boosted requests.
 *
 * For an htmx request the framework turns a redirect into a directive that
 * sends the browser there with a full page load: right for a fragment, which
 * has no page to swap. A boosted link or form is a page: fetch follows the
 * redirect by itself, and the boost swaps the #view of where it ends up, so
 * the player keeps playing after "create playlist" lands on the new one. A
 * redirect to a page with no #view (the sign-in page) still becomes a full
 * load, in public/js/shell.js.
 *
 * To go upstream: HtmxRedirectMiddleware should pass boosted requests
 * through itself.
 */
final readonly class BoostedRedirectMiddleware implements MiddlewareInterface
{
    public function __construct(private HtmxRedirectMiddleware $redirects) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (Htmx::fromRequest($request)->isBoosted()) {
            return $handler->handle($request);
        }

        return $this->redirects->process($request, $handler);
    }
}
