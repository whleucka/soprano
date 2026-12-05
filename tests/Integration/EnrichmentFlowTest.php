<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Jobs\LookUpLyrics;
use App\Library\TracksAdded;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Through the real container: a sync's TracksAdded queues each track's lookups. */
#[CoversNothing]
final class EnrichmentFlowTest extends TestCase
{
    public function test_added_tracks_each_get_a_lyrics_lookup_queued(): void
    {
        $app = TestApp::boot();

        $app->get(EventDispatcherInterface::class)->dispatch(new TracksAdded([7, 8]));

        $jobs = $app->db()->select('SELECT job, payload FROM jobs ORDER BY id');
        $this->assertSame([LookUpLyrics::class, LookUpLyrics::class], array_column($jobs, 'job'));
        $this->assertSame([['track' => 7], ['track' => 8]], array_map(
            static fn (array $row): mixed => json_decode((string) $row['payload'], true),
            $jobs,
        ));
    }
}
