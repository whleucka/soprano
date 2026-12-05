<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Library\LibrarySync;
use Hydra\Console\Attributes\AsCommand;
use Hydra\Console\Command;
use Hydra\Console\Contracts\InputInterface;
use Hydra\Console\Contracts\OutputInterface;
use Hydra\Console\ExitCode;
use Hydra\Console\Option;

/**
 * The library sync on demand. The scheduler runs the same pass every five
 * minutes (App\Tasks\SyncLibrary); this is for the first import, and for
 * seeing the counts after a change to the library.
 */
#[AsCommand(
    name: 'soprano:sync',
    description: 'Sync the music library: add new files, reread changed ones, remove missing ones',
)]
final class SyncCommand extends Command
{
    public function __construct(private readonly LibrarySync $sync) {}

    public function options(): array
    {
        return [
            Option::flag('covers', null, 'Only read album covers again, for albums with none; no library scan'),
            Option::flag('all', null, 'With --covers, every album, replacing the covers they have'),
        ];
    }

    public function execute(InputInterface $input, OutputInterface $output): ExitCode
    {
        // A full-size folder cover decodes to a large GD bitmap; the web's
        // memory_limit is sized for requests, not for this.
        ini_set('memory_limit', '512M');

        if ($input->flag('covers')) {
            $covers = $this->sync->covers($input->flag('all'));
            $output->success("Covers: checked {$covers['checked']} albums, updated {$covers['updated']}.");

            return ExitCode::Success;
        }

        $result = $this->sync->sync();

        if (!$result->ok()) {
            $output->error((string) $result->error);

            return ExitCode::Failure;
        }

        $output->success("Library synced: {$result->summary()}.");

        if ($result->failed > 0) {
            $output->warning("{$result->failed} file(s) could not be read; the log names each one.");
        }

        return ExitCode::Success;
    }
}
