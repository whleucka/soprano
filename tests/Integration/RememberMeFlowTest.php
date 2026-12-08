<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entities\Role;
use App\Repositories\UserRepository;
use App\Tests\Support\TestApp;
use Hydra\Auth\Contracts\TwoFactorStoreInterface;
use Hydra\Auth\RecoveryCodes;
use Hydra\Auth\Totp;
use Hydra\Http\Testing\TestResponse;
use Hydra\Session\Contracts\SessionInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

/**
 * "Remember me" on the sign-in form: ticked, the sign-in answers with a
 * cookie that signs the browser in again once its session is gone, carried
 * through the second factor when the account has one.
 */
#[CoversNothing]
final class RememberMeFlowTest extends TestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private TestApp $app;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->seed('boss', Role::Admin);
        $this->app->seed('clerk', Role::User);
    }

    public function test_ticked_the_sign_in_sets_a_cookie_that_signs_the_browser_in_again(): void
    {
        $response = $this->signIn('clerk', remember: true)->assertRedirect('/home');

        $cookie = $this->rememberCookie($response);
        $this->assertNotNull($cookie, 'no remember-me cookie was set');
        $this->assertStringContainsString('; HttpOnly', $response->header('Set-Cookie'));
        $this->assertNotNull($this->app->db()->selectOne('SELECT remember_hash FROM sign_ins WHERE user_id = 2 AND remember_hash IS NOT NULL'));

        // The session ends; the browser comes back with only its cookie.
        $returning = $this->app->nextGuard();
        $this->app->get(SessionInterface::class)->clear();
        $this->assertNull($returning->id());

        $this->assertTrue($returning->restore($cookie));
        $this->assertSame(2, $returning->user()?->getAuthIdentifier());
        $this->assertSame(1, (int) $this->app->db()->selectOne('SELECT COUNT(*) AS n FROM sign_ins WHERE user_id = 2')['n'], 'the same sign-in');
    }

    public function test_signed_in_from_the_page_the_cookie_still_comes(): void
    {
        // The form posts through htmx, whose redirect is answered as a
        // directive in a fresh response; the cookie set on the 302 has to
        // come along, or no browser is ever remembered.
        $response = $this->app->http()->htmx()->post('/login', [
            'username' => 'clerk',
            'password' => TestApp::PASSWORD,
            'remember' => '1',
        ]);

        $this->assertNotNull($this->rememberCookie($response), 'no remember-me cookie was set');
    }

    public function test_unticked_there_is_no_cookie_and_nothing_remembered(): void
    {
        $response = $this->signIn('clerk', remember: false)->assertRedirect('/home');

        $this->assertNull($this->rememberCookie($response));
        $this->assertNull($this->app->db()->selectOne('SELECT id FROM sign_ins WHERE remember_hash IS NOT NULL'));
    }

    public function test_a_failed_sign_in_keeps_the_box_ticked(): void
    {
        $this->app->http()
            ->post('/login', ['username' => 'clerk', 'password' => 'wrong', 'remember' => '1'])
            ->assertStatus(422)
            ->assertSee('name="remember" value="1" checked');
    }

    public function test_it_lasts_as_long_as_the_config_says(): void
    {
        $now = $this->app->get(ClockInterface::class)->now()->getTimestamp();

        $this->signIn('clerk', remember: true);

        $until = (int) $this->app->db()->selectOne('SELECT remember_until FROM sign_ins WHERE user_id = 2')['remember_until'];
        $this->assertEqualsWithDelta($now + 2_592_000, $until, 5);
    }

    public function test_with_a_second_factor_the_cookie_comes_with_the_code(): void
    {
        ['hashes' => $hashes] = $this->app->get(RecoveryCodes::class)->generate();
        $user = $this->app->get(UserRepository::class)->byIdentifier(2);
        $this->assertNotNull($user);
        $this->app->get(TwoFactorStoreInterface::class)->enable($user, self::SECRET, $hashes);

        $password = $this->signIn('clerk', remember: true)->assertRedirect('/two-factor');
        $this->assertNull($this->rememberCookie($password), 'not before the second factor');

        $code = $this->app->http()->post('/two-factor', ['code' => $this->code()])->assertRedirect('/home');
        $this->assertNotNull($this->rememberCookie($code));
    }

    private function signIn(string $username, bool $remember): TestResponse
    {
        return $this->app->http()->post('/login', array_filter([
            'username' => $username,
            'password' => TestApp::PASSWORD,
            'remember' => $remember ? '1' : null,
        ]));
    }

    private function rememberCookie(TestResponse $response): ?string
    {
        // Every Set-Cookie, joined: the session's is there too.
        return preg_match('/(?:^|, )hydra_remember=([0-9a-f]{32}\.[0-9a-f]{64});/', $response->header('Set-Cookie'), $m) === 1 ? $m[1] : null;
    }

    private function code(): string
    {
        return $this->app->get(Totp::class)->code(self::SECRET);
    }
}
