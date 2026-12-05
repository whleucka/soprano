<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\FindArtistImage;
use App\Repositories\ArtistRepository;
use Hydra\Console\Attributes\AsCommand;
use Hydra\Console\Command;
use Hydra\Console\Contracts\InputInterface;
use Hydra\Console\Contracts\OutputInterface;
use Hydra\Console\ExitCode;
use Hydra\Console\Option;
use Hydra\Queue\Contracts\QueueInterface;

/** Queues an image lookup for every artist never looked for, or with --missing every artist without one. */
#[AsCommand(
    name: 'soprano:artist-images',
    description: 'Queue an artist image lookup (MusicBrainz, Wikidata, Wikipedia) for artists without one',
)]
final class ArtistImagesCommand extends Command
{
    public function __construct(
        private readonly ArtistRepository $artists,
        private readonly QueueInterface $queue,
    ) {}

    public function options(): array
    {
        return [
            Option::flag('missing', null, 'Also artists looked for before and not found'),
            Option::value('limit', null, 'At most this many artists', '100000'),
        ];
    }

    public function execute(InputInterface $input, OutputInterface $output): ExitCode
    {
        $missing = $input->flag('missing');
        $ids = $this->artists->withoutImage(max(1, (int) $input->option('limit', '100000')), $missing);

        foreach ($ids as $id) {
            $this->queue->push(FindArtistImage::class, ['artist' => $id, 'missing' => $missing]);
        }

        $output->success(sprintf('Queued %d artist image lookup(s).', count($ids)));

        return ExitCode::Success;
    }
}
