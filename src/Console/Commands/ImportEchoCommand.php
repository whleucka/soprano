<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Import\EchoImport;
use App\Import\ImportRefused;
use Hydra\Console\Attributes\AsCommand;
use Hydra\Console\Command;
use Hydra\Console\Contracts\InputInterface;
use Hydra\Console\Contracts\OutputInterface;
use Hydra\Console\ExitCode;
use Hydra\Console\Option;

/**
 * The one-shot import from Echo (App\Import\EchoImport says what it carries). The
 * order on a new install: migrate, soprano:sync, load Echo's dump into its
 * own schema, then this with --dry-run to read the counts, then without.
 */
#[AsCommand(
    name: 'soprano:import-echo',
    description: "Import Echo's listeners, playlists, likes, plays and enrichment from a dump loaded beside this database",
)]
final class ImportEchoCommand extends Command
{
    /** How many of the tracks someone's data pointed at, but the library lacks, are named. */
    private const NAMED = 25;

    public function __construct(private readonly EchoImport $import) {}

    public function options(): array
    {
        return [
            Option::value('from', null, 'The schema Echo\'s dump was loaded into', EchoImport::SCHEMA),
            Option::value('covers', null, "Echo's public/ directory, to copy album covers and artist images from"),
            Option::flag('dry-run', null, 'Do it all and roll it back: the counts, with nothing written'),
            Option::flag('replace', null, 'Delete every account here, and everything theirs, first (a second import)'),
        ];
    }

    public function execute(InputInterface $input, OutputInterface $output): ExitCode
    {
        $covers = $input->option('covers');

        try {
            $report = $this->import->run(
                $input->option('from', EchoImport::SCHEMA),
                $input->flag('replace'),
                $input->flag('dry-run'),
                $covers === '' ? null : $covers,
            );
        } catch (ImportRefused $e) {
            $output->error($e->getMessage());

            return ExitCode::Failure;
        }

        $output->table(['What', 'Count'], array_map(
            static fn (string $what, int $count): array => [$what, (string) $count],
            array_keys($report->counts),
            array_values($report->counts),
        ));

        if ($report->unmatched > 0) {
            $output->warning("{$report->unmatched} of Echo's tracks are not in this library (moved, renamed or gone); " . count($report->missing) . ' of them had plays, likes or playlist places, skipped.');
            $output->listing(array_slice($report->missing, 0, self::NAMED));
        }

        if ($covers === '') {
            $output->note('No --covers: albums the sync found no cover for, and artist images, are left for the nightly jobs to fetch.');
        }

        if ($report->dryRun) {
            $output->success('Dry run: nothing was written.');
        } else {
            $output->success('Imported. Echo\'s listeners sign in with the passwords they had.');
        }

        return ExitCode::Success;
    }
}
