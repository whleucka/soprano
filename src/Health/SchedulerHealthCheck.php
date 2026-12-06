<?php

declare(strict_types=1);

namespace App\Health;

use Hydra\Core\Contracts\HealthCheckInterface;
use Hydra\Database\Contracts\ConnectionInterface;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * The scheduler is alive when it has run something lately. The queue
 * worker is scheduled every minute and logs each run, so a log with
 * nothing in the last few minutes means the scheduler has stopped, and with
 * it the queue, the nightly mixes and the library sync.
 */
final readonly class SchedulerHealthCheck implements HealthCheckInterface
{
    /** Minutes without a run before the scheduler counts as down. */
    public const STALE_AFTER = 5;

    public function __construct(
        private ConnectionInterface $db,
        private ClockInterface $clock,
    ) {}

    public function name(): string
    {
        return 'scheduler';
    }

    public function check(): void
    {
        $last = $this->db->selectOne('SELECT MAX(started_at) AS last FROM scheduled_runs')['last'] ?? null;

        if ($last === null) {
            throw new RuntimeException('The scheduler has never run: run bin/console schedule:run every minute (under Docker, the `scheduler` service).');
        }

        $idle = $this->clock->now()->getTimestamp() - (int) $last;

        if ($idle > self::STALE_AFTER * 60) {
            throw new RuntimeException(sprintf('The scheduler has not run for %d minutes: check the `scheduler` service.', intdiv($idle, 60)));
        }
    }
}
