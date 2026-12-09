<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each controller whose every route needs a signed-in listener says so once,
 * with #[RouteGroup]: one page of each, asked for by a guest, is sent to sign
 * in, so a group that went missing shows here.
 */
#[CoversNothing]
final class SignInRequiredTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        yield 'library' => ['/album/' . md5('x')];
        yield 'mixes' => ['/stations/anything'];
        yield 'podcasts' => ['/podcasts'];
        yield 'queue' => ['/queue/panel'];
        yield 'radio' => ['/radio'];
        yield 'wrapped' => ['/wrapped'];
        yield 'stream' => ['/player/stream/' . md5('x')];
        yield 'profile' => ['/profile'];
        yield 'player' => ['/player'];
        yield 'search' => ['/search'];
        yield 'playlists' => ['/playlists'];
        yield 'a playlist' => ['/playlists/' . md5('x')];
        yield 'liked' => ['/playlists/liked'];
        yield 'random' => ['/playlists/random'];
        yield 'add to a playlist' => ['/playlists/add?src=track&ref=' . md5('x')];
    }

    #[DataProvider('pages')]
    public function test_a_guest_is_sent_to_sign_in(string $path): void
    {
        TestApp::boot()->http()->get($path)->assertRedirect('/login');
    }
}
