<?php

declare(strict_types=1);

namespace App\Auth;

use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Auth\Exceptions\AuthenticationException;

/**
 * Who is listening, as the app's controllers ask it: an int id. Hydra's
 * guard answers `int|string|null`, since an app may key users by UUID;
 * Soprano's are ints, so the cast is made here once rather than in every
 * controller. A route behind AuthenticateMiddleware always has someone, so
 * nobody is a bug, said as one, rather than user 0.
 */
final readonly class CurrentUser
{
    public function __construct(private GuardInterface $guard) {}

    public function check(): bool
    {
        return $this->guard->check();
    }

    public function id(): int
    {
        $id = $this->guard->id();

        if ($id === null) {
            throw new AuthenticationException('Nobody is signed in. A route that asks who is listening needs AuthenticateMiddleware.');
        }

        return (int) $id;
    }
}
