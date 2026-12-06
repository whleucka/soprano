<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Repositories\PreferenceRepository;
use App\Tests\Support\TestApp;
use App\View\Themes;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/** The listener's shell (views/layouts/app.php): what boosted navigation and the player stand on. */
#[CoversNothing]
final class ShellLayoutTest extends TestCase
{
    private TestApp $app;

    private int $listener;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->listener = $this->app->seed('listener');
        $this->app->login('listener');
    }

    public function test_the_page_is_swapped_in_view_and_the_player_sits_outside_it(): void
    {
        $body = $this->app->http()->get('/home')->assertOk()->body();

        $this->assertMatchesRegularExpression('/<div id="shell" hx-nonce:inherited="[^"]+" hx-boost:inherited="swap:outerSync select:#view target:#view" hx-indicator:inherited="#loading" class="ls" data-player-theme="echo">\s*<div id="view" hx-history-elt hx-nonce="[^"]+" class="ls-view">/', $body);
        $this->assertStringContainsString('/js/shell.', $body);

        // The player comes after #shell closes: no swap reaches it.
        $view = strpos($body, '<div id="view"');
        $player = strpos($body, '<div id="player"');
        $this->assertNotFalse($view);
        $this->assertNotFalse($player);
        $this->assertSame(1, substr_count($body, 'id="player"'));
        $this->assertGreaterThan($view, $player);
    }

    public function test_the_player_bar_links_are_boostable_from_the_start(): void
    {
        // htmx boosts links once, on load, and passes over one starting with
        // '#': the player sets the real address later, so a '#' would make
        // that link a whole page load, stopping the music.
        $body = $this->app->http()->get('/home')->assertOk()->body();
        $player = substr($body, (int) strpos($body, 'id="player"'));

        $this->assertMatchesRegularExpression('/data-p="title" href="\/queue"/', $player);
        $this->assertStringNotContainsString('href="#"', $player);
    }

    public function test_the_bar_can_open_to_the_whole_screen_on_a_phone(): void
    {
        $body = $this->app->http()->get('/home')->assertOk()->body();
        $player = substr($body, (int) strpos($body, 'id="player"'));

        // The close button, and the queue drawn under the open view from the panel's endpoint.
        $this->assertStringContainsString('data-act="collapse"', $player);
        $this->assertMatchesRegularExpression('/id="now-queue" hx-get="\/queue\/panel" hx-trigger="soprano:panel" hx-swap="innerHTML" hx-nonce="[^"]+"/', $player);
    }

    public function test_the_shortcuts_are_listed_and_hinted(): void
    {
        $body = $this->app->http()->get('/home')->assertOk()->body();

        $this->assertStringContainsString('<dialog id="shortcuts"', $body);
        $this->assertStringContainsString('data-shortcuts>Keyboard shortcuts', $body);
        $this->assertStringContainsString('data-act="next" aria-keyshortcuts="N" title="Next (N)"', $body);
        // Every key the player answers to is in the list (public/js/player/logic.js).
        foreach (['Space', 'K', 'N', 'P', '→', '←', '↑', '↓', 'M', 'L', 'S', 'R', 'Q', '/', 'Esc', '?'] as $key) {
            $this->assertStringContainsString('<kbd>' . htmlspecialchars($key) . '</kbd>', $body, $key);
        }
    }

    public function test_the_shell_nonce_is_this_pages(): void
    {
        $response = $this->app->http()->get('/home');
        preg_match('/hx-nonce:inherited="([^"]+)"/', $response->body(), $shell);
        preg_match('/<script nonce="([^"]+)"/', $response->body(), $script);

        $this->assertNotEmpty($shell[1] ?? null);
        $this->assertSame($script[1] ?? null, $shell[1]);
    }

    public function test_links_into_the_admin_and_signing_out_are_not_boosted(): void
    {
        $this->app->http()->get('/home')
            ->assertSee('href="/admin/settings" hx-boost="false" hx-nonce=')
            ->assertSee('action="/logout" hx-boost="false" hx-nonce=');
    }

    public function test_the_listener_wears_their_theme(): void
    {
        $this->app->http()->get('/home')->assertSee('data-theme="' . Themes::FALLBACK . '"');

        $other = array_values(array_diff($this->app->get(Themes::class)->names(), [Themes::FALLBACK]))[0];
        $this->app->get(PreferenceRepository::class)->set($this->listener, Themes::PREFERENCE, $other);

        $this->app->http()->get('/home')->assertSee('data-theme="' . $other . '"');
    }

    public function test_the_retiring_service_worker_is_served(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/sw.js');

        $this->assertStringContainsString('caches.delete', $script);
        $this->assertStringContainsString('registration.unregister', $script);
        $this->assertStringNotContainsString("addEventListener('fetch'", $script);
    }

    public function test_a_boosted_form_follows_its_redirect_and_an_htmx_fragment_is_sent(): void
    {
        $boosted = $this->app->http()->post('/playlists', ['title' => 'Boosted'], ['HX-Request' => 'true', 'HX-Boosted' => 'true']);
        $boosted->assertStatus(302);
        $this->assertStringStartsWith('/playlists/', $boosted->header('Location'));

        // A fragment request keeps Hydra's directive: there is no page to swap.
        $fragment = $this->app->http()->post('/playlists', ['title' => 'Fragment'], ['HX-Request' => 'true']);
        $fragment->assertOk()->assertSee('data-hydra-redirect="/playlists/');
    }
}
