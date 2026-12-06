<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tasks\GenerateMixes;
use App\Tasks\PruneLockouts;
use App\Tasks\PruneNotifications;
use App\Tasks\PruneSentMail;
use App\Tasks\PruneSignIns;
use App\Tasks\QueueMissingArtistImages;
use App\Tasks\QueueMissingFeatures;
use App\Tasks\QueueMissingLyrics;
use App\Tasks\QueueMissingStationCovers;
use App\Tasks\RefreshTranscodes;
use App\Tasks\SyncLibrary;
use App\Tests\Support\TestApp;
use Hydra\Core\Testing\FrozenClock;
use Hydra\Queue\Worker;
use Hydra\Scheduler\PruneScheduledRuns;
use Hydra\Scheduler\Runner;
use Hydra\Scheduler\Schedule;
use Hydra\Scheduler\ScheduledTask;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

/** What the scheduler did outlives the tick: every run is a row in scheduled_runs. */
#[CoversNothing]
final class SchedulerFlowTest extends TestCase
{
    private TestApp $app;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
    }

    public function test_runs_lockouts_sent_mail_and_notifications_are_pruned_nightly_and_sign_ins_hourly_ahead_of_the_worker(): void
    {
        $tasks = $this->app->get(Schedule::class)->tasks();

        $this->assertSame(
            [PruneScheduledRuns::class, PruneSignIns::class, PruneLockouts::class, PruneSentMail::class, PruneNotifications::class, Worker::class, SyncLibrary::class, QueueMissingLyrics::class, QueueMissingArtistImages::class, QueueMissingFeatures::class, RefreshTranscodes::class, GenerateMixes::class, QueueMissingStationCovers::class],
            array_map(static fn (ScheduledTask $task): string => $task->class, $tasks),
        );
        $this->assertSame('0 3 * * *', $tasks[0]->expression()->expression);
        $this->assertSame('0 * * * *', $tasks[1]->expression()->expression);
        $this->assertSame('10 3 * * *', $tasks[2]->expression()->expression);
        $this->assertSame('20 3 * * *', $tasks[3]->expression()->expression);
        $this->assertSame('30 3 * * *', $tasks[4]->expression()->expression);
        $this->assertSame('*/5 * * * *', $tasks[6]->expression()->expression);
        $this->assertSame('0 4 * * *', $tasks[7]->expression()->expression);
        $this->assertSame('30 4 * * *', $tasks[8]->expression()->expression);
        $this->assertSame('0 2 * * *', $tasks[9]->expression()->expression);
        $this->assertSame('0 3 * * *', $tasks[10]->expression()->expression);
        $this->assertSame('15 4 * * *', $tasks[11]->expression()->expression);
        $this->assertSame('45 4 * * *', $tasks[12]->expression()->expression);
    }

    public function test_a_tick_records_what_it_ran(): void
    {
        // Off the hour, off 03:00 and off the five-minute library sync, so the
        // worker is the only task due: on the real clock this read two rows
        // one run in sixty.
        $this->app->container()->instance(ClockInterface::class, new FrozenClock('2026-09-29 10:31:00'));

        $this->app->get(Runner::class)->run();

        $rows = $this->app->db()->select('SELECT task, outcome, items, started_at, duration_ms FROM scheduled_runs');

        $this->assertCount(1, $rows);
        $this->assertSame(Worker::class, $rows[0]['task']);
        $this->assertSame('ran', $rows[0]['outcome']);
        $this->assertSame(0, $rows[0]['items']);
        $this->assertIsInt($rows[0]['started_at']);
        $this->assertIsInt($rows[0]['duration_ms']);
    }
}
