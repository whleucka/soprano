<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Health\SchedulerHealthCheck;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Broadcast\Hub\HubHealthCheck;
use Hydra\Cache\CacheHealthCheck;
use Hydra\Cache\Contracts\StoreInterface;
use Hydra\Core\Contracts\HealthCheckInterface;
use Hydra\Database\Contracts\ConnectionInterface;
use Hydra\Database\DatabaseHealthCheck;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Attributes\RouteGroup;
use Hydra\Http\Responder;
use Hydra\Http\Status;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * /api/v1/status, at Echo's address, for an API token (an uptime monitor,
 * say): each
 * part of Soprano that has to be running, ok or down, and 503 if any is
 * down. The public /up checks only what serving a page needs; this adds
 * the SSE hub and the scheduler. Why a check failed goes to the log, not
 * the answer, as with /up.
 */
#[RouteGroup(prefix: '/api/v1', middleware: [AuthenticateMiddleware::class])]
final class StatusController
{
    public function __construct(
        private readonly Responder $respond,
        private readonly ConnectionInterface $db,
        private readonly StoreInterface $cache,
        private readonly HubHealthCheck $hub,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $log,
    ) {}

    #[Route('/status')]
    public function show(): Response
    {
        $checks = [
            new DatabaseHealthCheck($this->db),
            new CacheHealthCheck($this->cache),
            $this->hub,
            new SchedulerHealthCheck($this->db, $this->clock),
        ];
        $results = [];

        foreach ($checks as $check) {
            $results[$check->name()] = $this->run($check);
        }

        $healthy = !in_array('down', $results, true);

        return $this->respond->json([
            'status' => $healthy ? 'ok' : 'down',
            'timestamp' => $this->clock->now()->format(DATE_ATOM),
            'checks' => $results,
        ], $healthy ? Status::Ok : Status::ServiceUnavailable)->withHeader('Cache-Control', 'no-store');
    }

    private function run(HealthCheckInterface $check): string
    {
        try {
            $check->check();

            return 'ok';
        } catch (Throwable $e) {
            $this->log->warning("Health check {$check->name()} failed: {$e->getMessage()}", ['exception' => $e]);

            return 'down';
        }
    }
}
