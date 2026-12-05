<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\LibraryConfig;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/** The stream route through the whole stack: sign-in, middleware, Range, and nginx. */
#[CoversNothing]
final class StreamFlowTest extends TestCase
{
    private const MP3 = 'Artist One/Album A/02 Second.mp3';

    private TestApp $app;

    private string $hash;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->container()->instance(LibraryConfig::class, new LibraryConfig(dirname(__DIR__) . '/Fixtures/music'));
        $this->hash = md5(self::MP3);

        $pdo = $this->app->pdo();
        $pdo->exec("INSERT INTO artists (id, hash, name) VALUES (1, 'a', 'A')");
        $pdo->exec("INSERT INTO albums (id, hash, artist_id, title) VALUES (1, 'b', 1, 'B')");
        $pdo->prepare("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title) VALUES (1, ?, 1, 1, ?, 1, 1, 'audio/mpeg', 'T')")
            ->execute([$this->hash, self::MP3]);
    }

    protected function tearDown(): void
    {
        unset($_ENV['SENDFILE']);
    }

    public function test_a_signed_in_listener_gets_the_range_they_asked_for(): void
    {
        $this->app->seed('listener');
        $this->app->login('listener');

        $response = $this->app->http()->get("/player/stream/{$this->hash}", ['Range' => 'bytes=0-1023']);

        $response->assertStatus(206)
            ->assertHeader('Content-Type', 'audio/mpeg')
            ->assertHeader('Accept-Ranges', 'bytes');
        $this->assertStringStartsWith('bytes 0-1023/', $response->header('Content-Range'));
        $this->assertSame(1024, strlen($response->body()));
        $this->assertStringContainsString('private', $response->header('Cache-Control'));
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->app->http()->get("/player/stream/{$this->hash}")->assertRedirect('/login');
    }

    public function test_an_unknown_track_and_a_missing_encode_are_404s(): void
    {
        $this->app->seed('listener');
        $this->app->login('listener');

        $this->app->http()->get('/player/stream/' . str_repeat('0', 32))->assertStatus(404);
        $this->app->http()->get('/player/stream/not-a-hash')->assertStatus(404);
        $this->app->http()->get("/player/stream/{$this->hash}?v=opus")->assertStatus(404);
        $this->app->http()->get("/player/stream/{$this->hash}?v=source", ['Range' => 'bytes=0-0'])->assertStatus(206);
    }

    public function test_behind_nginx_a_library_file_is_handed_to_its_internal_location(): void
    {
        // The process environment wins over .env, and is what an Environment
        // writes to; tearDown() takes the switch away again.
        $_ENV['SENDFILE'] = 'nginx';

        $this->app->seed('listener');
        $this->app->login('listener');

        $this->app->http()->get("/player/stream/{$this->hash}?v=source", ['Range' => 'bytes=0-1023'])
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'audio/mpeg')
            ->assertHeader('X-Accel-Redirect', '/_sendfile/music/Artist%20One/Album%20A/02%20Second.mp3');
    }
}
