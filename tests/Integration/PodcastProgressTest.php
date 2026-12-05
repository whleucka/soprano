<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Repositories\PodcastProgressRepository;
use App\Tests\Support\TestSchema;
use Hydra\Database\PdoConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PodcastProgressRepository::class)]
final class PodcastProgressTest extends TestCase
{
    private const EPISODE = 'aaaabbbbccccddddeeeeffff00001111';

    private PodcastProgressRepository $progress;

    protected function setUp(): void
    {
        $pdo = TestSchema::connect();
        $pdo->exec("INSERT INTO users (id, username, email, password_hash) VALUES (1, 'u', 'u@example.com', 'x')");
        $this->progress = new PodcastProgressRepository(new PdoConnection($pdo));
    }

    /** @return array{id: string, podcast_hash: string, podcast_title: string, title: string, image: ?string, duration_sec: ?int} */
    private static function episode(?int $duration = 3600): array
    {
        return ['id' => self::EPISODE, 'podcast_hash' => str_repeat('p', 32), 'podcast_title' => 'A Show', 'title' => 'Episode 1', 'image' => '', 'duration_sec' => $duration];
    }

    public function test_an_episode_resumes_where_it_was_left(): void
    {
        $this->assertSame(0, $this->progress->touch(1, self::episode()));

        $this->progress->save(1, self::EPISODE, 600_000, null);

        $this->assertSame(600_000, $this->progress->touch(1, self::episode()));
        $shown = $this->progress->inProgress(1);
        $this->assertCount(1, $shown);
        $this->assertSame('Episode 1', $shown[0]['episode_title']);
        $this->assertNull($shown[0]['image'], 'empty is unknown');
    }

    public function test_a_few_seconds_in_is_not_shown_and_a_report_never_makes_a_row(): void
    {
        $this->progress->save(1, self::EPISODE, 600_000, null);
        $this->assertSame([], $this->progress->inProgress(1), 'never started here');

        $this->progress->touch(1, self::episode());
        $this->progress->save(1, self::EPISODE, 10_000, null);
        $this->assertSame([], $this->progress->inProgress(1));
    }

    public function test_reaching_the_outro_finishes_it(): void
    {
        $this->progress->touch(1, self::episode(3600));

        // 5% of an hour is 180 s: at 3,430 s, 170 s are left.
        $this->progress->save(1, self::EPISODE, 3_430_000, null);

        $this->assertSame([], $this->progress->inProgress(1));
        $this->assertSame(0, $this->progress->touch(1, self::episode()), 'finished starts again from the top');
    }

    public function test_the_player_s_duration_decides_when_the_listing_had_none(): void
    {
        $this->progress->touch(1, self::episode(null));
        $this->progress->save(1, self::EPISODE, 590_000, 600_000);

        $this->assertSame([], $this->progress->inProgress(1));
    }

    public function test_a_dismissed_episode_stays_dismissed_while_it_plays(): void
    {
        $this->progress->touch(1, self::episode());
        $this->progress->dismiss(1, self::EPISODE);
        $this->progress->save(1, self::EPISODE, 600_000, null);

        $this->assertSame([], $this->progress->inProgress(1));
    }

    public function test_finished_means_the_last_30_seconds_or_5_percent(): void
    {
        $this->assertTrue(PodcastProgressRepository::finished(571_000, 600));
        $this->assertFalse(PodcastProgressRepository::finished(560_000, 600));
        $this->assertTrue(PodcastProgressRepository::finished(3_420_000, 3600));
        $this->assertFalse(PodcastProgressRepository::finished(5_000_000, null));
    }
}
