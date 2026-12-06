<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Auth\CurrentUser;
use App\Entities\Role;
use App\Entities\User;
use Hydra\Auth\Exceptions\AuthenticationException;
use Hydra\Auth\Testing\FakeGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** Who is listening: an int id, and nobody said as a fault rather than user 0. */
#[CoversClass(CurrentUser::class)]
final class CurrentUserTest extends TestCase
{
    public function test_the_signed_in_listener_is_an_int_id(): void
    {
        $current = new CurrentUser(new FakeGuard(new User(42, 'listener', 'listener@example.invalid', 'x', Role::User, '2026-01-01 00:00:00')));

        $this->assertTrue($current->check());
        $this->assertSame(42, $current->id());
    }

    public function test_nobody_signed_in_is_a_fault_that_names_the_fix(): void
    {
        $current = new CurrentUser(new FakeGuard(null));

        $this->assertFalse($current->check());
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('AuthenticateMiddleware');
        $current->id();
    }
}
