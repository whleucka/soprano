<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\LibraryConfig;
use App\Config\TranscodeConfig;
use App\Jobs\EncodeTrack;
use App\Repositories\TrackPlayRepository;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\App\Controllers\PlayerController::class)]
#[CoversClass(\App\Player\NowPlaying::class)]
#[CoversClass(TrackPlayRepository::class)]
final class PlayerFlowTest extends TestCase
{
    private const MP3 = 'Artist One/Album A/02 Second.mp3';
    private const FLAC = 'Comp/01 Song X.flac';

    private TestApp $app;

    private string $cache;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->cache = sys_get_temp_dir() . '/soprano-player-' . bin2hex(random_bytes(4));
        $this->app->container()->instance(LibraryConfig::class, new LibraryConfig(dirname(__DIR__) . '/Fixtures/music'));
        $this->app->container()->instance(TranscodeConfig::class, new TranscodeConfig($this->cache));

        $pdo = $this->app->pdo();
        $pdo->exec("INSERT INTO artists (id, hash, name) VALUES (1, 'a1', 'Artist One'), (2, 'a2', 'Various Artists')");
        $pdo->exec("INSERT INTO albums (id, hash, artist_id, title, cover, dominant_color) VALUES (1, 'b1', 1, 'Album A', 'covers/x.jpg', '#bf2e20'), (2, 'b2', 2, 'Comp', NULL, NULL)");
        $insert = $pdo->prepare("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title, length_ms, replaygain_gain) VALUES (?, ?, ?, 1, ?, 1, 1, ?, ?, 200000, ?)");
        $insert->execute([1, md5(self::MP3), 1, self::MP3, 'audio/mpeg', 'Second', -3.25]);
        $insert->execute([2, md5(self::FLAC), 2, self::FLAC, 'audio/flac', 'Song X', null]);

        $this->app->seed('listener');
        $this->app->login('listener');
    }

    public function test_playing_a_track_logs_it_and_says_what_to_fetch_at_what_gain(): void
    {
        $response = $this->app->http()->post('/player/play/' . md5(self::MP3), ['source' => 'album']);

        $response->assertOk();
        $state = json_decode($response->body(), true);
        $this->assertIsArray($state);
        $now = $state['now'];
        $this->assertSame('Second', $now['track']['title']);
        $this->assertSame('Artist One', $now['track']['artist']);
        $this->assertSame('b1', $now['track']['album_hash']);
        $this->assertSame('#bf2e20', $now['track']['color']);
        $this->assertStringEndsWith('covers/x.jpg', (string) $now['track']['cover']);
        $this->assertSame(['src' => '/player/stream/' . md5(self::MP3) . '?v=source', 'variant' => 'source', 'gain' => -3.25], $now['stream']);

        $play = $this->plays()->find((int) $now['play']);
        $this->assertSame(1, $play['track_id'] ?? null);
        $this->assertSame('album', $play['source'] ?? null);
    }

    public function test_a_flac_without_its_encode_queues_one(): void
    {
        $this->app->http()->post('/player/play/' . md5(self::FLAC))->assertOk();

        $this->assertSame(1, (int) $this->app->db()->selectOne('SELECT COUNT(*) AS n FROM jobs WHERE job = ?', [EncodeTrack::class])['n']);
    }

    public function test_a_source_that_is_not_one_is_dropped(): void
    {
        foreach (['<script>', "album\n"] as $source) {
            $state = json_decode($this->app->http()->post('/player/play/' . md5(self::MP3), ['source' => $source])->body(), true);

            $this->assertIsArray($state);
            $play = $this->plays()->find((int) $state['now']['play']);
            $this->assertNotNull($play);
            $this->assertNull($play['source'], var_export($source, true));
        }
    }

    public function test_moving_on_early_is_a_skip_and_finishing_later_undoes_it(): void
    {
        $play = $this->start();

        $this->progress($play, ['position' => 30_000])->assertStatus(204);
        $this->assertTrue($this->plays()->find($play)['skipped'] ?? null);

        $this->progress($play, ['position' => 10_000, 'ended' => '1'])->assertStatus(204);
        $after = $this->plays()->find($play);
        $this->assertFalse($after['skipped'] ?? null);
        $this->assertSame(30_000, $after['ms_played'] ?? null, 'the position only grows');
    }

    public function test_moving_on_after_most_of_it_is_not_a_skip(): void
    {
        $play = $this->start();

        $this->progress($play, ['position' => 170_000]);

        $this->assertFalse($this->plays()->find($play)['skipped'] ?? null);
    }

    public function test_someone_else_s_play_and_a_track_not_in_the_library_are_404s(): void
    {
        $play = $this->start();
        $this->app->http()->post('/logout');
        $this->app->seed('other');
        $this->app->login('other');

        $this->progress($play, ['position' => 1])->assertStatus(404);
        $this->app->http()->post('/player/play/' . str_repeat('0', 32))->assertStatus(404);
        $this->assertNull($this->plays()->find($play)['ms_played'] ?? null);
    }

    private function start(): int
    {
        return (int) (json_decode($this->app->http()->post('/player/play/' . md5(self::MP3))->body(), true)['now']['play'] ?? 0);
    }

    /** @param array<string, int|string> $body */
    private function progress(int $play, array $body): \Hydra\Http\Testing\TestResponse
    {
        return $this->app->http()->post("/player/plays/{$play}/progress", $body);
    }

    private function plays(): TrackPlayRepository
    {
        return $this->app->get(TrackPlayRepository::class);
    }
}
