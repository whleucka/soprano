<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Jobs\EncodeTrack;
use App\Jobs\FindArtistImage;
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

        // Tracks 7 and 8 are not in the database, so no artist lookups: only lyrics.
        $app->get(EventDispatcherInterface::class)->dispatch(new TracksAdded([7, 8]));

        $jobs = $app->db()->select('SELECT job, payload FROM jobs WHERE job = ? ORDER BY id', [LookUpLyrics::class]);
        $this->assertCount(2, $jobs);
        $this->assertSame(2, (int) $app->db()->selectOne('SELECT COUNT(*) AS n FROM jobs WHERE job = ?', [EncodeTrack::class])['n']);
        $this->assertSame([['track' => 7], ['track' => 8]], array_map(
            static fn (array $row): mixed => json_decode((string) $row['payload'], true),
            $jobs,
        ));
    }

    public function test_their_artists_get_one_image_lookup_each_once(): void
    {
        $app = TestApp::boot();
        $pdo = $app->pdo();
        $pdo->exec("INSERT INTO artists (id, hash, name) VALUES (1, 'a', 'Various Artists'), (2, 'b', 'Band X'), (3, 'c', 'Old Friend')");
        $pdo->exec("UPDATE artists SET image_checked_at = CURRENT_TIMESTAMP WHERE id = 3");
        $pdo->exec("INSERT INTO albums (id, hash, artist_id, title) VALUES (1, 'x', 1, 'Comp')");
        $pdo->exec("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title)
                    VALUES (1, 't1', 1, 2, 'a', 1, 1, 'audio/mpeg', 'A'), (2, 't2', 1, 2, 'b', 1, 1, 'audio/mpeg', 'B'), (3, 't3', 1, 3, 'c', 1, 1, 'audio/mpeg', 'C')");

        $app->get(EventDispatcherInterface::class)->dispatch(new TracksAdded([1, 2, 3]));

        $artistJobs = array_values(array_filter(
            $app->db()->select('SELECT job, payload FROM jobs ORDER BY id'),
            static fn (array $row): bool => $row['job'] === FindArtistImage::class,
        ));
        $artists = array_map(static fn (array $row): int => (int) json_decode((string) $row['payload'], true)['artist'], $artistJobs);
        sort($artists);
        $this->assertSame([1, 2], $artists, 'the album artist and the performer, once each; not the one already checked');
    }
}
