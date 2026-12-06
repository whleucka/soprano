<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TestApp;
use Hydra\Auth\ApiTokens;
use Hydra\Auth\Contracts\UserProviderInterface;
use Hydra\Broadcast\Hub\HubHealthCheck;
use Hydra\Broadcast\Hub\HubReport;
use Hydra\Broadcast\Testing\FakeHubStatus;
use Hydra\Core\Testing\FrozenClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;

#[CoversNothing]
final class StatusFlowTest extends TestCase
{
    private TestApp $app;

    private string $token;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->container()->instance(ClockInterface::class, new FrozenClock('2026-12-05 12:00:00'));
        $id = $this->app->seed('monitor');
        $user = $this->app->get(UserProviderInterface::class)->byIdentifier($id) ?? throw new RuntimeException('not seeded');
        $this->token = $this->app->get(ApiTokens::class)->issue($user, 'Uptime')->plain;
    }

    public function test_it_needs_a_token(): void
    {
        $this->app->http()->get('/api/v1/status', ['Accept' => 'application/json'])->assertStatus(401);
    }

    public function test_a_stopped_scheduler_and_hub_are_down(): void
    {
        $body = $this->statusOf(503);

        $this->assertSame('down', $body['status']);
        $this->assertSame(['database' => 'ok', 'cache' => 'ok', 'sse' => 'down', 'scheduler' => 'down'], $body['checks']);
        $this->assertSame('2026-12-05T12:00:00+00:00', $body['timestamp']);
    }

    public function test_all_running_is_ok(): void
    {
        $hub = new FakeHubStatus;
        $hub->publish(new HubReport(1, 0, 0, true, 0), 30);
        $this->app->container()->instance(HubHealthCheck::class, new HubHealthCheck($hub));
        // The queue worker ran two minutes ago.
        $this->app->pdo()->prepare('INSERT INTO scheduled_runs (task, outcome, started_at) VALUES (?, ?, ?)')
            ->execute(['Hydra\\Queue\\Worker', 'ran', strtotime('2026-12-05 11:58:00 UTC')]);

        $body = $this->statusOf(200);

        $this->assertSame('ok', $body['status']);
        $this->assertSame(['database' => 'ok', 'cache' => 'ok', 'sse' => 'ok', 'scheduler' => 'ok'], $body['checks']);
    }

    public function test_a_scheduler_quiet_for_more_than_five_minutes_is_down(): void
    {
        $this->app->pdo()->prepare('INSERT INTO scheduled_runs (task, outcome, started_at) VALUES (?, ?, ?)')
            ->execute(['Hydra\\Queue\\Worker', 'ran', strtotime('2026-12-05 11:54:00 UTC')]);

        $this->assertSame('down', $this->statusOf(503)['checks']['scheduler']);
    }

    /** @return array<string, mixed> */
    private function statusOf(int $expect): array
    {
        $response = $this->app->http()->unprepared()
            ->get('/api/v1/status', ['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->assertStatus($expect)
            ->assertHeader('Cache-Control', 'no-store');

        return json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
    }
}
