<?php

declare(strict_types=1);

namespace App\Auth;

use App\Controllers\HomeController;
use App\Controllers\LibraryController;
use Hydra\Session\Contracts\SessionInterface;

/**
 * Where a guest was going when they were sent to sign in, so signing in
 * takes them there rather than home: an invite link opened before signing
 * in is the case. Hydra's AuthenticateMiddleware does not keep it (SPEC §7),
 * so a page that wants it says so with remember().
 *
 * Only a path on this site is kept, and it is used once.
 */
final readonly class Intended
{
    private const KEY = 'auth.intended';

    public function __construct(private SessionInterface $session) {}

    public function remember(string $path): void
    {
        if (LibraryController::isLocalPath($path)) {
            $this->session->set(self::KEY, $path);
        }
    }

    /** The path to go to after signing in, which is home unless a page asked. */
    public function pull(): string
    {
        $path = $this->session->get(self::KEY);
        $this->session->remove(self::KEY);

        return is_string($path) && LibraryController::isLocalPath($path) ? $path : HomeController::PATH;
    }
}
