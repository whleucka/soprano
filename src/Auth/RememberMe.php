<?php

declare(strict_types=1);

namespace App\Auth;

use Hydra\Auth\AuthConfig;
use Hydra\Auth\SessionGuard;
use Hydra\Session\Contracts\SessionInterface;

/**
 * The "Remember me" box, from the sign-in form to the guard. Asked on the
 * password step and kept after the step that signs in, which is the second
 * factor's when the account has one: the choice waits in the session
 * between the two.
 */
final class RememberMe
{
    private const KEY = 'auth.remember';

    public function __construct(
        private readonly SessionGuard $guard,
        private readonly SessionInterface $session,
        private readonly AuthConfig $config,
    ) {}

    /** What the form asked for, for the sign-in about to happen. */
    public function ask(bool $remember): void
    {
        $remember ? $this->session->set(self::KEY, true) : $this->session->remove(self::KEY);
    }

    /** After login(): remember this browser if the form asked to. */
    public function keep(): void
    {
        if ($this->session->get(self::KEY) === true) {
            $this->guard->remember($this->config->rememberTtl);
        }

        $this->session->remove(self::KEY);
    }
}
