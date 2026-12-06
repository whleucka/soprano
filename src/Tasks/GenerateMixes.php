<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Mixes\AutoPlaylists;
use Hydra\Scheduler\Contracts\TaskInterface;
use Psr\Log\LoggerInterface;

/**
 * The made-for-you mixes, rebuilt nightly for everyone who has played
 * something. One listener failing does not stop the rest; the task fails at
 * the end so the scheduler records it.
 */
final class GenerateMixes implements TaskInterface
{
    public function __construct(
        private readonly AutoPlaylists $mixes,
        private readonly LoggerInterface $log,
    ) {}

    public function run(): void
    {
        $failed = 0;

        foreach ($this->mixes->listeners() as $userId) {
            try {
                $published = $this->mixes->generate($userId);
                $this->log->info('Mixes for user {user}: {summary}', [
                    'user' => $userId,
                    'summary' => implode(' ', array_map(static fn (string $slot, int $n): string => "{$slot}={$n}", array_keys($published), $published)),
                ]);
            } catch (\Throwable $e) {
                $failed++;
                $this->log->error('Mixes for user {user} failed: {message}', ['user' => $userId, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }

        if ($failed > 0) {
            throw new \RuntimeException("The mixes failed for {$failed} listener(s); the log says why.");
        }
    }
}
