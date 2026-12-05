<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\LookUpLyrics;
use App\Repositories\TrackLyricsRepository;
use Hydra\Console\Attributes\AsCommand;
use Hydra\Console\Command;
use Hydra\Console\Contracts\InputInterface;
use Hydra\Console\Contracts\OutputInterface;
use Hydra\Console\ExitCode;
use Hydra\Console\Option;
use Hydra\Queue\Contracts\QueueInterface;

/**
 * Queues a lyrics lookup for every track never looked for. The worker does
 * the lookups, at LRCLIB's pace; Admin > Jobs shows them draining.
 */
#[AsCommand(
    name: 'soprano:lyrics',
    description: 'Queue a lyrics lookup for every track that has never had one',
)]
final class LyricsCommand extends Command
{
    public function __construct(
        private readonly TrackLyricsRepository $lyrics,
        private readonly QueueInterface $queue,
    ) {}

    public function options(): array
    {
        return [Option::value('limit', null, 'At most this many tracks', '100000')];
    }

    public function execute(InputInterface $input, OutputInterface $output): ExitCode
    {
        $ids = $this->lyrics->unchecked(max(1, (int) $input->option('limit', '100000')));

        foreach ($ids as $id) {
            $this->queue->push(LookUpLyrics::class, ['track' => $id]);
        }

        $output->success(sprintf('Queued %d lyrics lookup(s). At one a second, about %d minute(s).', count($ids), (int) ceil(count($ids) / 60)));

        return ExitCode::Success;
    }
}
