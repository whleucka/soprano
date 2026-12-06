<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\LibraryConfig;
use App\Config\TranscodeConfig;
use App\Player\Listings;
use App\Tests\Support\TestApp;
use Hydra\Session\Stores\ArraySessionStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The play buttons (P6b): a track list remembers itself as shown, and its
 * buttons play that list from the row pressed; the layout carries the player
 * to a listener and not to a guest.
 */
#[CoversClass(Listings::class)]
#[CoversClass(\App\Controllers\PlayerController::class)]
final class PlayButtonsFlowTest extends TestCase
{
    private const FIRST = 'Artist One/Album A/01 First.mp3';
    private const SECOND = 'Artist One/Album A/02 Second.mp3';

    private TestApp $app;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->container()->instance(LibraryConfig::class, new LibraryConfig(dirname(__DIR__) . '/Fixtures/music'));
        $this->app->container()->instance(TranscodeConfig::class, new TranscodeConfig(sys_get_temp_dir() . '/soprano-buttons-' . bin2hex(random_bytes(4))));

        $pdo = $this->app->pdo();
        $pdo->exec("INSERT INTO artists (id, hash, name) VALUES (1, '" . md5('one') . "', 'Artist One')");
        $pdo->exec("INSERT INTO albums (id, hash, artist_id, title) VALUES (1, '" . md5('album') . "', 1, 'Album A')");
        $insert = $pdo->prepare("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title, disc_number, track_number, length_ms) VALUES (?, ?, 1, 1, ?, 1, 1, 'audio/mpeg', ?, 1, ?, 200000)");
        $insert->execute([1, md5(self::FIRST), self::FIRST, 'First', 1]);
        $insert->execute([2, md5(self::SECOND), self::SECOND, 'Second', 2]);

        $this->app->seed('listener');
        $this->app->login('listener');
    }

    public function test_an_album_row_plays_the_album_from_that_row(): void
    {
        $page = $this->app->http()->get('/album/' . md5('album'));
        $page->assertOk();
        preg_match_all('#data-play="(/player/play/list/[0-9a-f]{20})" data-index="(\d+)"#', $page->body(), $buttons, PREG_SET_ORDER);

        // Play all, then two per row: its number and its title.
        $this->assertCount(5, $buttons);
        $this->assertSame('0', $buttons[0][2]);
        $this->assertSame(['0', '0', '1', '1'], array_column(array_slice($buttons, 1), 2));
        $this->assertSame(1, count(array_unique(array_column($buttons, 1))), 'Every button plays the same list.');

        $response = $this->app->http()->post($buttons[3][1], ['index' => $buttons[3][2]]);

        $response->assertOk();
        $state = json_decode($response->body(), true);
        $this->assertIsArray($state);
        $this->assertSame('Second', $state['now']['track']['title']);
        $this->assertFalse($state['now']['track']['liked']);
        $this->assertSame(1, $state['queue']['position']);
        $this->assertSame(2, $state['queue']['count']);
        $this->assertSame('album:' . md5('album'), $state['queue']['source']);

        $source = $this->app->db()->selectOne('SELECT source FROM track_plays WHERE id = ?', [$state['now']['play']]);
        $this->assertSame('album:' . md5('album'), $source['source'] ?? null);
    }

    public function test_the_state_says_whether_the_track_playing_is_liked_now(): void
    {
        $this->app->http()->post('/player/play/' . md5(self::FIRST))->assertOk();
        $this->app->http()->post('/track/' . md5(self::FIRST) . '/like', [], ['Accept' => 'application/json'])->assertOk();

        $state = json_decode($this->app->http()->get('/player')->body(), true);

        $this->assertIsArray($state);
        $this->assertTrue($state['now']['track']['liked']);
    }

    public function test_a_list_this_session_was_not_shown_is_not_found(): void
    {
        $this->app->http()->post('/player/play/list/' . str_repeat('a', 20), ['index' => '0'])->assertStatus(404);
        $this->app->http()->post('/player/play/list/nope', ['index' => '0'])->assertStatus(404);
    }

    public function test_a_listener_gets_the_player_and_a_guest_does_not(): void
    {
        $page = $this->app->http()->get('/home');
        $page->assertSee('id="player"');
        $page->assertSee('/js/player/player.');
        $page->assertSee('data-csrf="');

        $this->app->http()->post('/logout')->assertStatus(302);

        $login = $this->app->http()->get('/login');
        $login->assertDontSee('id="player"');
    }

    public function test_a_list_shown_again_is_the_same_list_and_only_the_last_few_are_kept(): void
    {
        $session = new ArraySessionStore;
        $session->start();
        $listings = new Listings($session);

        $first = $listings->remember('album:x', [1, 2]);
        $this->assertSame($first, $listings->remember('album:x', [1, 2]));
        $this->assertNotSame($first, $listings->remember('album:x', [2, 1]));

        for ($i = 0; $i < Listings::KEEP; $i++) {
            $listings->remember('search', [$i]);
        }

        $this->assertNull($listings->find($first));
        $this->assertSame(['source' => 'search', 'tracks' => [Listings::KEEP - 1]], $listings->find($listings->remember('search', [Listings::KEEP - 1])));
    }
}
