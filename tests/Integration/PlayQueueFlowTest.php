<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\LibraryConfig;
use App\Config\TranscodeConfig;
use App\Player\Queue;
use App\Repositories\PreferenceRepository;
use App\Repositories\TrackPlayRepository;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The queue through the whole app. Every track points at the same fixture
 * file: what is under test is the order, not the audio.
 */
#[CoversClass(\App\Player\Player::class)]
#[CoversClass(\App\Player\PlayerSession::class)]
#[CoversClass(\App\Controllers\PlayerController::class)]
final class PlayQueueFlowTest extends TestCase
{
    private const FILE = 'Artist One/Album A/02 Second.mp3';

    private TestApp $app;

    private int $user;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->container()->instance(LibraryConfig::class, new LibraryConfig(dirname(__DIR__) . '/Fixtures/music'));
        $this->app->container()->instance(TranscodeConfig::class, new TranscodeConfig(sys_get_temp_dir() . '/soprano-none'));

        $pdo = $this->app->pdo();
        $pdo->exec("INSERT INTO artists (id, hash, name) VALUES (1, '" . md5('band') . "', 'Band'), (2, '" . md5('guest') . "', 'Guest')");
        // Two albums by Band, the older second by id; disc 2 of the first listed before disc 1.
        $pdo->exec("INSERT INTO albums (id, hash, artist_id, title, year) VALUES (1, '" . md5('new') . "', 1, 'New', 2010), (2, '" . md5('old') . "', 1, 'Old', 1999), (3, '" . md5('other') . "', 2, 'Other', 2000)");
        $insert = $pdo->prepare('INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title, disc_number, track_number, length_ms) VALUES (?, ?, ?, ?, ?, 1, 1, ?, ?, ?, ?, 100000)');

        foreach ([
            [1, 1, 1, 'New 2-1', 2, 1],
            [2, 1, 1, 'New 1-1', 1, 1],
            [3, 1, 1, 'New 1-2', 1, 2],
            [4, 2, 1, 'Old 1', 1, 1],
            [5, 3, 1, 'Band on Other', 1, 1],
            [6, 3, 2, 'Guest song', 1, 2],
        ] as [$id, $album, $artist, $title, $disc, $number]) {
            $insert->execute([$id, md5("t{$id}"), $album, $artist, self::FILE, 'audio/mpeg', $title, $disc, $number]);
        }

        $this->user = $this->app->seed('listener');
        $this->app->login('listener');
    }

    public function test_an_album_plays_disc_by_disc_and_stops_at_its_end(): void
    {
        $state = $this->post('/player/play/album/' . md5('new'));
        $this->assertSame('New 1-1', $state['now']['track']['title']);
        $this->assertSame(md5('t3'), $state['queue']['next']['hash']);
        $this->assertStringStartsWith('/player/stream/' . md5('t3'), $state['queue']['next']['src']);

        $state = $this->next($state, auto: true);
        $this->assertSame('New 1-2', $state['now']['track']['title']);
        $state = $this->next($state, auto: true);
        $this->assertSame('New 2-1', $state['now']['track']['title']);
        $this->assertNull($state['queue']['next']);

        $end = $this->next($state, auto: true);
        $this->assertNull($end['now'], 'repeat off stops at the end');
        $this->assertSame(0, $this->plays()->find($state['now']['play'])['skipped'] ? 1 : 0, 'a natural end is not a skip');
    }

    public function test_a_retried_end_of_track_moves_the_queue_once(): void
    {
        $first = $this->post('/player/play/album/' . md5('new'));
        $second = $this->next($first, auto: true);
        $retry = $this->next($first, auto: true);

        $this->assertSame($second['now'], $retry['now']);
        $this->assertSame(1, $retry['queue']['position']);
        $this->assertSame(2, (int) $this->app->db()->selectOne('SELECT COUNT(*) AS n FROM track_plays')['n'], 'no extra play for the retry');
    }

    public function test_moving_on_closes_the_play_being_left(): void
    {
        $first = $this->post('/player/play/album/' . md5('new'));
        $this->post('/player/next', ['from' => (string) $first['now']['play'], 'position' => '5000']);

        $left = $this->plays()->find($first['now']['play']);
        $this->assertSame(5000, $left['ms_played'] ?? null);
        $this->assertTrue($left['skipped'] ?? null);
    }

    public function test_prev_next_wrap_and_jump(): void
    {
        $state = $this->post('/player/play/album/' . md5('new'), ['index' => '1']);
        $this->assertSame('New 1-2', $state['now']['track']['title']);

        $this->assertSame('New 1-1', $this->post('/player/prev')['now']['track']['title']);
        $this->assertSame('New 2-1', $this->post('/player/prev')['now']['track']['title'], 'prev from the top wraps');
        $this->assertSame('New 1-2', $this->post('/player/jump', ['index' => '1'])['now']['track']['title']);
    }

    public function test_an_artist_plays_oldest_album_first_and_includes_what_they_perform(): void
    {
        $this->post('/player/play/artist/' . md5('band'));

        $titles = array_column($this->get('/player/queue')['tracks'], 'title');
        $this->assertSame(['Old 1', 'Band on Other', 'New 1-1', 'New 1-2', 'New 2-1'], $titles);
    }

    public function test_one_track_from_outside_slots_in_after_the_current_one(): void
    {
        $this->post('/player/play/album/' . md5('new'));
        $state = $this->post('/player/play/' . md5('t6'), ['source' => 'search']);

        $this->assertSame('Guest song', $state['now']['track']['title']);
        $this->assertSame(md5('t3'), $state['queue']['next']['hash']);
        $this->assertSame(['New 1-1', 'Guest song', 'New 1-2', 'New 2-1'], array_column($this->get('/player/queue')['tracks'], 'title'));
        $this->assertSame('search', $this->plays()->find($state['now']['play'])['source'] ?? null);
    }

    public function test_play_next_add_remove_shuffle_and_repeat(): void
    {
        $this->post('/player/play/album/' . md5('new'));
        $this->assertSame(md5('t6'), $this->post('/player/queue/add', ['track' => md5('t6'), 'next' => '1'])['queue']['next']['hash']);
        $this->post('/player/queue/add', ['track' => md5('t4')]);
        $this->assertSame(md5('t3'), $this->post('/player/queue/remove', ['track' => md5('t6')])['queue']['next']['hash']);
        $this->assertSame(['New 1-1', 'New 1-2', 'New 2-1', 'Old 1'], array_column($this->get('/player/queue')['tracks'], 'title'));

        $this->assertTrue($this->post('/player/shuffle')['queue']['shuffle']);
        $this->assertSame(Queue::REPEAT_ALL, $this->post('/player/repeat')['queue']['repeat']);
        $this->assertSame(Queue::REPEAT_ONE, $this->post('/player/repeat')['queue']['repeat']);
    }

    public function test_a_first_queue_takes_the_saved_defaults(): void
    {
        $prefs = $this->app->get(PreferenceRepository::class);
        $prefs->set($this->user, 'default_shuffle', '1');
        $prefs->set($this->user, 'default_repeat', 'all');

        $queue = $this->get('/player')['queue'];

        $this->assertTrue($queue['shuffle']);
        $this->assertSame('all', $queue['repeat']);
    }

    public function test_unknown_albums_artists_and_tracks_are_404s(): void
    {
        $this->app->http()->post('/player/play/album/' . str_repeat('0', 32))->assertStatus(404);
        $this->app->http()->post('/player/play/artist/nope')->assertStatus(404);
        $this->app->http()->post('/player/queue/add', ['track' => str_repeat('0', 32)])->assertStatus(404);
    }

    /**
     * @param array<string, mixed> $from
     * @return array<string, mixed>
     */
    private function next(array $from, bool $auto): array
    {
        return $this->post('/player/next', ['from' => (string) $from['now']['play'], 'position' => '100000', 'auto' => $auto ? '1' : '0']);
    }

    /**
     * @param array<string, string> $body
     * @return array<string, mixed>
     */
    private function post(string $uri, array $body = []): array
    {
        $response = $this->app->http()->post($uri, $body);
        $response->assertOk();
        $state = json_decode($response->body(), true);
        $this->assertIsArray($state);

        return $state;
    }

    /** @return array<string, mixed> */
    private function get(string $uri): array
    {
        $response = $this->app->http()->get($uri);
        $response->assertOk();
        $state = json_decode($response->body(), true);
        $this->assertIsArray($state);

        return $state;
    }

    private function plays(): TrackPlayRepository
    {
        return $this->app->get(TrackPlayRepository::class);
    }
}
