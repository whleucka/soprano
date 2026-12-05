<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\AnalyzeTrack;
use App\Library\Essentia;
use App\Repositories\TrackFeatureRepository;
use Hydra\Console\Attributes\AsCommand;
use Hydra\Console\Command;
use Hydra\Console\Contracts\InputInterface;
use Hydra\Console\Contracts\OutputInterface;
use Hydra\Console\ExitCode;
use Hydra\Console\Option;
use Hydra\Queue\Contracts\QueueInterface;

/** Queues an Essentia analysis for every track never analysed. */
#[AsCommand(
    name: 'soprano:features',
    description: 'Queue Essentia audio feature analysis (tempo, key, energy, loudness) for tracks without it',
)]
final class FeaturesCommand extends Command
{
    public function __construct(
        private readonly TrackFeatureRepository $features,
        private readonly Essentia $essentia,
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
        if (!$this->essentia->available()) {
            $output->error('Essentia is not installed here. Run this through ./hydra, inside the php container, or set ESSENTIA_PYTHON.');

            return ExitCode::Failure;
        }

        $ids = $this->features->missing(max(1, (int) $input->option('limit', '100000')));

        foreach ($ids as $id) {
            $this->queue->push(AnalyzeTrack::class, ['track' => $id]);
        }

        $output->success(sprintf('Queued %d track(s) to analyse. At about fifteen seconds each, %d minute(s).', count($ids), (int) ceil(count($ids) / 4)));

        return ExitCode::Success;
    }
}
