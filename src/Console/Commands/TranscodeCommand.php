<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\EncodeTrack;
use App\Repositories\TrackTranscodeRepository;
use Hydra\Console\Attributes\AsCommand;
use Hydra\Console\Command;
use Hydra\Console\Contracts\InputInterface;
use Hydra\Console\Contracts\OutputInterface;
use Hydra\Console\ExitCode;
use Hydra\Console\Option;
use Hydra\Queue\Contracts\QueueInterface;

/** Queues the Opus encodes that are missing or stale, without waiting for the night. */
#[AsCommand(
    name: 'soprano:transcode',
    description: 'Queue the Opus encodes that are missing or stale (new, retagged, or a gain learned since)',
)]
final class TranscodeCommand extends Command
{
    public function __construct(
        private readonly TrackTranscodeRepository $transcodes,
        private readonly QueueInterface $queue,
    ) {}

    public function options(): array
    {
        return [
            Option::value('limit', null, 'At most this many tracks', '100000'),
        ];
    }

    public function execute(InputInterface $input, OutputInterface $output): ExitCode
    {
        $ids = $this->transcodes->due(max(1, (int) $input->option('limit', '100000')));

        foreach ($ids as $id) {
            $this->queue->push(EncodeTrack::class, ['track' => $id]);
        }

        $output->success(sprintf('Queued %d track(s) to encode or check.', count($ids)));

        return ExitCode::Success;
    }
}
