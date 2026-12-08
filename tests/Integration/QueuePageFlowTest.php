<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\LibraryConfig;
use App\Config\TranscodeConfig;
use App\Controllers\QueueController;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The queue page (P6c) and what its buttons call: clearing the rest, and
 * the listener's crossfade choice in the player's state.
 */
#[CoversClass(QueueController::class)]
#[CoversClass(\App\Controllers\PlayerController::class)]
final class QueuePageFlowTest extends TestCase
{
    private const PATHS = ['Artist One/Album A/01 First.mp3', 'Artist One/Album A/02 Second.mp3', 'Comp/01 Song X.flac'];

    private TestApp $app;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->container()->instance(LibraryConfig::class, new LibraryConfig(dirname(__DIR__) . '/Fixtures/music'));
        $this->app->container()->instance(TranscodeConfig::class, new TranscodeConfig(sys_get_temp_dir() . '/soprano-queue-' . bin2hex(random_bytes(4))));

        $pdo = $this->app->pdo();
        $pdo->exec("INSERT INTO artists (id, hash, name) VALUES (1, '" . md5('one') . "', 'Artist One')");
        $pdo->exec("INSERT INTO albums (id, hash, artist_id, title) VALUES (1, '" . md5('album') . "', 1, 'Album A')");
        $insert = $pdo->prepare("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title, disc_number, track_number, length_ms) VALUES (?, ?, 1, 1, ?, 1, 1, 'audio/mpeg', ?, 1, ?, 200000)");

        foreach (self::PATHS as $i => $path) {
            $insert->execute([$i + 1, md5($path), $path, ['First', 'Second', 'Song X'][$i], $i + 1]);
        }

        $this->app->seed('listener');
        $this->app->login('listener');
    }

    public function test_an_empty_queue_says_how_to_start_one(): void
    {
        $this->app->http()->get('/queue')->assertOk()->assertSee('Nothing is queued.');
    }

    public function test_the_pages_region_is_drawn_alone_with_no_layout(): void
    {
        $this->app->http()->post('/player/play/album/' . md5('album'), ['index' => '1'])->assertOk();

        $this->app->http()->get('/queue/body')->assertOk()
            ->assertDontSee('<html')
            ->assertSee('<div id="queue-body"')
            ->assertSeeInOrder(['Now playing', 'Second', 'Up next', 'Song X', 'Earlier', 'First']);
    }

    public function test_the_panel_shows_what_plays_and_what_comes_with_no_layout(): void
    {
        $this->app->http()->get('/queue/panel')->assertOk()->assertSee('Nothing is queued.')->assertDontSee('<html');

        $this->app->http()->post('/player/play/album/' . md5('album'), ['index' => '1'])->assertOk();
        $panel = $this->app->http()->get('/queue/panel');

        $panel->assertOk()
            ->assertDontSee('<html')
            ->assertSeeInOrder(['qp-now-title', 'Second', 'data-queue="shuffle"', 'Song X'])
            // What played before is the page's alone.
            ->assertDontSee('>First<');
        $this->assertSame(1, substr_count($panel->body(), 'data-queue="remove"'));
    }

    public function test_the_shell_has_the_panel_and_the_bar_its_toggle(): void
    {
        $this->app->http()->get('/home')
            ->assertSee('<aside id="queue-panel" class="ls-queue" aria-label="Queue" hidden hx-get="/queue/panel" hx-trigger="soprano:panel"')
            ->assertSee('href="/queue" data-queue-toggle aria-controls="queue-panel"');

        // One toggle, in the player bar; the sidebar no longer has Queue (the phone's tab does).
        $body = $this->app->http()->get('/home')->body();
        $this->assertSame(1, substr_count($body, 'data-queue-toggle'));
        $this->assertStringContainsString('data-queue-toggle', substr($body, (int) strpos($body, 'id="player"')));
        $this->assertStringNotContainsString('class="ls-link" href="/queue"', $body);
        $this->assertStringContainsString('<a href="/queue"', substr($body, (int) strpos($body, 'ls-tabs')));
    }

    public function test_the_page_lists_now_playing_then_what_comes_then_what_played(): void
    {
        $this->app->http()->post('/player/play/album/' . md5('album'), ['index' => '1'])->assertOk();

        $page = $this->app->http()->get('/queue');

        $page->assertOk()
            ->assertSee('hx-get="/queue/body" hx-trigger="soprano:queue from:body"')
            ->assertSeeInOrder(['Now playing', 'Second', 'Up next', 'Song X', 'Earlier', 'First'])
            ->assertSee('data-queue="jump" data-index="0"')
            ->assertSee('Clear the rest');
        // The track playing has no remove button; the other two do.
        $this->assertSame(2, substr_count($page->body(), 'data-queue="remove"'));
    }

    public function test_every_queue_row_has_a_menu_to_its_artist_and_album(): void
    {
        // A phone's tap on the row plays it, so the menu is the way there.
        $this->app->http()->post('/player/play/album/' . md5('album'), ['index' => '1'])->assertOk();

        $body = $this->app->http()->get('/queue/body')->assertOk()
            ->assertSee('href="/artist/' . md5('one') . '"')
            ->assertSee('href="/album/' . md5('album') . '"')
            ->assertSee('href="/track/' . md5(self::PATHS[2]) . '"')
            ->body();

        // The track playing has one too.
        $this->assertSame(3, substr_count($body, 'data-bs-toggle="dropdown"'));
        $this->assertStringNotContainsString('data-queue="add"', $body);
    }

    public function test_clearing_keeps_the_track_playing_and_lets_the_rest_go(): void
    {
        $this->app->http()->post('/player/play/album/' . md5('album'), ['index' => '1'])->assertOk();
        $this->app->http()->post('/player/queue/add', ['track' => md5(self::PATHS[2])])->assertOk();

        $state = json_decode($this->app->http()->post('/player/queue/clear')->body(), true);

        $this->assertIsArray($state);
        $this->assertSame(1, $state['queue']['count']);
        $this->assertSame('Second', $state['now']['track']['title']);
        $this->assertNull($state['queue']['next']);
        $this->app->http()->get('/queue')->assertDontSee('Clear the rest')->assertSee('Nothing after this one.');
    }

    public function test_the_state_carries_the_crossfade_choice(): void
    {
        $off = json_decode($this->app->http()->get('/player')->body(), true);
        $this->assertIsArray($off);
        $this->assertFalse($off['crossfade']);

        $this->app->http()->post('/admin/settings/player', ['shuffle' => '0', 'repeat' => 'off', 'crossfade' => '1', 'data_saver' => '0', 'transcode' => '1'])->assertOk();

        $on = json_decode($this->app->http()->get('/player')->body(), true);
        $this->assertIsArray($on);
        $this->assertTrue($on['crossfade']);
    }

    public function test_every_track_row_can_be_queued(): void
    {
        $this->app->http()->get('/album/' . md5('album'))
            ->assertSee('data-queue="add" data-next="1" data-track="' . md5(self::PATHS[0]) . '"')
            ->assertSee('data-queue="add" data-next="0" data-track="' . md5(self::PATHS[0]) . '"');
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->app->http()->post('/logout');
        $this->app->http()->get('/queue')->assertStatus(302);
    }
}
