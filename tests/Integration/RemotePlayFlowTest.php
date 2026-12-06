<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\PodcastConfig;
use App\Tests\Support\FakeHttp;
use App\Tests\Support\TestApp;
use Hydra\Http\Testing\TestResponse;
use Hydra\HttpClient\Testing\FakeClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;

/**
 * Radio and podcast episodes in the player (P6d): what the player is told
 * to play, what is left behind, the episode's resume point, ListenNotes
 * scripted by FakeClient, and the CSP that lets their audio in.
 */
#[CoversClass(\App\Controllers\PlayerController::class)]
#[CoversClass(\App\Podcasts\Podcasts::class)]
#[CoversClass(\App\Player\Player::class)]
final class RemotePlayFlowTest extends TestCase
{
    private const SHOW = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const EPISODE = 'cccccccccccccccccccccccccccccccc';

    private TestApp $app;

    private int $listener;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->pdo()->exec("INSERT INTO radio_stations (id, hash, name, country, city, province, image, src) VALUES
            (1, '" . md5('cjsr') . "', 'CJSR', 'Canada', 'Edmonton', 'AB', 'radio/cjsr.jpg', 'https://streams.example.invalid/cjsr/playlist.m3u8')");
        $this->listener = $this->app->seed('listener');
    }

    public function test_a_station_plays_its_stream_and_lets_the_queue_go(): void
    {
        $this->listenNotes(null, []);
        $this->app->login('listener');
        $this->app->pdo()->exec("INSERT INTO artists (id, hash, name) VALUES (1, 'a1', 'A')");
        $this->app->pdo()->exec("INSERT INTO albums (id, hash, artist_id, title) VALUES (1, 'b1', 1, 'B')");
        $this->app->pdo()->exec("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title) VALUES (1, '" . md5('t') . "', 1, 1, 'gone.mp3', 1, 1, 'audio/mpeg', 'T')");
        $this->app->http()->post('/player/queue/add', ['track' => md5('t')])->assertOk();

        $state = $this->json($this->app->http()->post('/player/play/radio/' . md5('cjsr')));

        $this->assertSame('radio', $state['now']['type']);
        $this->assertSame(['hash' => md5('cjsr'), 'name' => 'CJSR', 'location' => 'Edmonton, AB'], array_diff_key($state['now']['station'], ['cover' => 1]));
        $this->assertStringEndsWith('radio/cjsr.jpg', (string) $state['now']['station']['cover']);
        $this->assertSame(['src' => 'https://streams.example.invalid/cjsr/playlist.m3u8', 'hls' => true], $state['now']['stream']);
        $this->assertSame(0, $state['queue']['count']);
        $this->assertNull($state['queue']['next']);
        // And it stays what plays across a page load.
        $this->assertSame('radio', $this->json($this->app->http()->get('/player'))['now']['type']);
        $this->assertSame(0, (int) $this->app->db()->selectOne('SELECT COUNT(*) AS n FROM track_plays')['n'], 'radio is not a track play');
    }

    public function test_a_station_shows_in_the_queue_panel_and_page(): void
    {
        $this->listenNotes(null, []);
        $this->app->login('listener');
        $this->app->http()->post('/player/play/radio/' . md5('cjsr'))->assertOk();

        $this->app->http()->get('/queue/panel')->assertOk()
            ->assertSeeInOrder(['Live radio', 'CJSR', 'Edmonton, AB', 'plays on until you stop it'])
            ->assertDontSee('Nothing is queued.');
        $this->app->http()->get('/queue')->assertOk()
            ->assertSeeInOrder(['Now playing', 'Live radio', 'CJSR'])
            // No queue to count, shuffle or repeat.
            ->assertDontSee('0 tracks')
            ->assertDontSee('data-queue="shuffle"');
    }

    public function test_an_unknown_station_is_not_found(): void
    {
        $this->listenNotes(null, []);
        $this->app->login('listener');

        $this->app->http()->post('/player/play/radio/' . md5('nope'))->assertStatus(404);
        $this->app->http()->post('/player/play/radio/nope')->assertStatus(404);
    }

    public function test_an_episode_plays_over_https_from_where_it_was_left(): void
    {
        $http = $this->listenNotes('test-key', [[200, (string) json_encode(self::episode('http://feeds.example.invalid/ep1.mp3?x=1'))]]);
        $this->app->login('listener');
        $this->app->pdo()->prepare('INSERT INTO podcast_progress (user_id, episode_id, podcast_hash, podcast_title, episode_title, duration_sec, position_ms) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->listener, self::EPISODE, self::SHOW, 'Show', 'Ep', 3600, 754_000]);

        $state = $this->json($this->app->http()->post('/player/play/episode/' . self::EPISODE));

        $this->assertSame('podcast', $state['now']['type']);
        $this->assertSame('Episode & One', $state['now']['episode']['title']);
        $this->assertSame('History Show', $state['now']['episode']['show']);
        $this->assertSame(self::SHOW, $state['now']['episode']['show_hash']);
        $this->assertStringContainsString('/podcasts/art/', (string) $state['now']['episode']['cover']);
        $this->assertSame(['src' => 'https://feeds.example.invalid/ep1.mp3?x=1', 'resume_ms' => 754_000], $state['now']['stream']);
        $this->assertStringEndsWith('/episodes/' . self::EPISODE, (string) $http->sent()[0]->getUri()->getPath());

        // Reported further on, and the page loaded again: it picks up there.
        $this->app->http()->post('/player/podcast/progress', ['episode' => self::EPISODE, 'position' => '1200000', 'duration' => '3600000'])->assertStatus(204);
        $this->assertSame(1_200_000, $this->json($this->app->http()->get('/player'))['now']['stream']['resume_ms']);
    }

    public function test_an_episode_shows_in_the_queue_panel(): void
    {
        $this->listenNotes('test-key', [[200, (string) json_encode(self::episode('https://feeds.example.invalid/ep1.mp3'))]]);
        $this->app->login('listener');
        $this->app->http()->post('/player/play/episode/' . self::EPISODE)->assertOk();

        $this->app->http()->get('/queue/panel')->assertOk()
            ->assertSeeInOrder(['Podcast', 'Episode &amp; One', 'href="/podcasts/' . self::SHOW . '"', 'History Show', 'An episode plays on its own.']);
    }

    public function test_just_listen_is_asked_afresh_each_time_and_starts_from_the_top(): void
    {
        $http = $this->listenNotes('test-key', [
            [200, (string) json_encode(self::episode('https://feeds.example.invalid/a.mp3'))],
            [200, (string) json_encode(self::episode('https://feeds.example.invalid/b.mp3'))],
        ]);
        $this->app->login('listener');

        $first = $this->json($this->app->http()->post('/player/just-listen'));
        $second = $this->json($this->app->http()->post('/player/just-listen'));

        $this->assertSame('https://feeds.example.invalid/a.mp3', $first['now']['stream']['src']);
        $this->assertSame(0, $first['now']['stream']['resume_ms']);
        $this->assertSame('https://feeds.example.invalid/b.mp3', $second['now']['stream']['src']);
        $this->assertCount(2, $http->sent(), 'not answered from the cache');
        $this->assertStringEndsWith('/just_listen', (string) $http->sent()[0]->getUri()->getPath());
        // Started, so it is in Continue listening.
        $this->assertSame(1, (int) $this->app->db()->selectOne('SELECT COUNT(*) AS n FROM podcast_progress WHERE user_id = ?', [$this->listener])['n']);
    }

    public function test_an_episode_without_playable_audio_is_not_found(): void
    {
        $this->listenNotes('test-key', [[200, (string) json_encode(self::episode('ftp://feeds.example.invalid/a.mp3'))], [404, '{}']]);
        $this->app->login('listener');

        $this->app->http()->post('/player/play/episode/' . self::EPISODE)->assertStatus(404);
        $this->app->http()->post('/player/play/episode/' . str_repeat('e', 32))->assertStatus(404);
        $this->app->http()->post('/player/play/episode/not-an-id')->assertStatus(404);
    }

    public function test_with_podcasts_off_or_down_an_episode_says_so(): void
    {
        $http = $this->listenNotes(null, []);
        $this->app->login('listener');
        $this->app->http()->post('/player/play/episode/' . self::EPISODE)->assertStatus(503);
        $this->app->http()->post('/player/just-listen')->assertStatus(503);
        $this->assertSame([], $http->sent());

        $this->listenNotes('test-key', [[429, '{}']]);
        $this->app->http()->post('/player/just-listen')->assertStatus(503);
    }

    public function test_the_pages_carry_the_buttons(): void
    {
        $this->listenNotes(null, []);
        $this->app->login('listener');

        $this->app->http()->get('/radio')->assertSee('data-play="/player/play/radio/' . md5('cjsr') . '"');
    }

    public function test_the_policy_lets_audio_in_from_any_https_host_and_nothing_else_widens(): void
    {
        $this->listenNotes(null, []);
        $policy = $this->app->http()->get('/login')->header('Content-Security-Policy');

        $this->assertStringContainsString("media-src 'self' blob: https:", $policy);
        $this->assertStringContainsString("connect-src 'self' https:", $policy);
        $this->assertStringContainsString("img-src 'self' data:;", $policy . ';');
        $this->assertMatchesRegularExpression("~script-src 'self' 'nonce-[^']+' https://cdnjs.cloudflare.com~", $policy);
    }

    /** @return array<string, mixed> */
    private function json(TestResponse $response): array
    {
        $response->assertOk();
        $data = json_decode($response->body(), true);
        $this->assertIsArray($data);

        return $data;
    }

    /** @param list<array{int, string}> $script */
    private function listenNotes(?string $key, array $script): FakeClient
    {
        $http = FakeHttp::script($script);
        $this->app->container()->instance(PodcastConfig::class, new PodcastConfig($key));
        $this->app->container()->instance(ClientInterface::class, $http);

        return $http;
    }

    /** @return array<string, mixed> */
    private static function episode(string $audio): array
    {
        return [
            'id' => self::EPISODE,
            'title' => 'Episode &amp; One',
            'audio' => $audio,
            'audio_length_sec' => 3600,
            'thumbnail' => 'https://cdn-images-1.listennotes.com/podcasts/ep.jpg',
            'podcast' => ['id' => self::SHOW, 'title' => 'History Show', 'thumbnail' => 'https://cdn-images-1.listennotes.com/podcasts/show.jpg'],
        ];
    }
}
