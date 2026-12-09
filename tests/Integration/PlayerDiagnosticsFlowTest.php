<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\PlayerController;
use App\Player\ClientLog;
use App\Repositories\PodcastProgressRepository;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClientLog::class)]
final class PlayerDiagnosticsFlowTest extends TestCase
{
    private TestApp $app;

    private int $user;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->user = $this->app->seed('listener');
        $this->app->login('listener');
    }

    public function test_a_playback_event_is_logged_clamped_and_cleaned(): void
    {
        $this->app->http()->post('/player/log', [
            'e' => 'stalled',
            'h' => str_repeat('a', 32),
            't' => '99999999999',
            'rs' => '2',
            'ctx' => 'running',
            'n' => 'retry 2 <script>',
        ])->assertStatus(204);

        $line = $this->line('Player: stalled');
        $this->assertNotNull($line);
        $this->assertSame(str_repeat('a', 32), $line['context']['track']);
        $this->assertSame(86_400_000, $line['context']['position_ms']);
        $this->assertSame(2, $line['context']['ready_state']);
        $this->assertSame('retry 2 script', $line['context']['note']);
        $this->assertSame($this->user, $line['context']['user']);
    }

    public function test_an_event_not_on_the_list_and_a_bad_hash_are_not_written(): void
    {
        $this->app->http()->post('/player/log', ['e' => 'drop table', 'h' => 'x'])->assertStatus(204);
        $this->app->http()->post('/player/log', ['e' => 'pause', 'h' => 'not-a-hash', 'ctx' => 'whatever'])->assertStatus(204);

        $this->assertNull($this->line('Player: drop table'));
        $pause = $this->line('Player: pause');
        $this->assertNotNull($pause);
        $this->assertArrayNotHasKey('track', $pause['context']);
        $this->assertArrayNotHasKey('audio_context', $pause['context']);
    }

    public function test_a_batch_of_events_is_one_request_and_each_keeps_its_moment(): void
    {
        $batch = json_encode([
            ['e' => 'abort', 'ty' => 'track', 'ag' => '4200'],
            ['e' => 'not-an-event'],
            'not even a list of fields',
            ['e' => 'playing', 'ty' => 'track', 'rs' => '4', 'ag' => '3900'],
        ]);

        $this->app->http()->post('/player/log', ['batch' => $batch])->assertStatus(204);

        $this->assertSame(4200, $this->line('Player: abort')['context']['ago_ms'] ?? null);
        $this->assertSame(4, $this->line('Player: playing')['context']['ready_state'] ?? null);
        $this->assertNull($this->line('Player: not-an-event'));
    }

    public function test_a_batch_is_capped(): void
    {
        $batch = json_encode(array_fill(0, PlayerController::LOG_BATCH + 10, ['e' => 'pause']));

        $this->app->http()->post('/player/log', ['batch' => $batch])->assertStatus(204);

        $paused = array_filter($this->app->log()->records(), static fn (array $r): bool => $r['message'] === 'Player: pause');
        $this->assertCount(PlayerController::LOG_BATCH, $paused);
    }

    public function test_podcast_progress_through_the_route_and_dismiss_from_the_page(): void
    {
        $episode = str_repeat('e', 32);
        $progress = $this->app->get(PodcastProgressRepository::class);
        $progress->touch($this->user, ['id' => $episode, 'podcast_hash' => str_repeat('p', 32), 'podcast_title' => 'Show', 'title' => 'One', 'image' => null, 'duration_sec' => 3600]);

        $this->app->http()->post('/player/podcast/progress', ['episode' => $episode, 'position' => '120000'])->assertStatus(204);
        $this->assertSame(120_000, $progress->inProgress($this->user)[0]['position_ms'] ?? null);

        // The player has no dismiss of its own: Continue listening's cross is the page's.
        $this->app->http()->post('/player/podcast/dismiss', ['episode' => $episode])->assertStatus(404);
        $this->app->http()->post("/podcasts/progress/{$episode}/dismiss")->assertRedirect('/podcasts');
        $this->assertSame([], $progress->inProgress($this->user));
    }

    /** @return array{level: mixed, message: string, context: array<string, mixed>}|null */
    private function line(string $message): ?array
    {
        foreach ($this->app->log()->records() as $record) {
            if ($record['message'] === $message) {
                return $record;
            }
        }

        return null;
    }
}
