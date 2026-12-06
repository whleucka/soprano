<?php

declare(strict_types=1);

namespace App\Mixes;

use DateTimeImmutable;
use DateTimeZone;
use Hydra\Database\Contracts\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * How much a listener likes each track, from what they did with it:
 *
 *   affinity = Σ over plays of (skipped ? -2 : +1) × e^(-days ago / 90)
 *            + 3 if they like it
 *
 * Echo's stations and artist radio worked this out in MariaDB (EXP and
 * DATEDIFF in a subquery). Here the database sums each track's plays per day
 * and the decay is applied in PHP, which is the same number to the day and
 * runs on the sqlite the tests use. A play with no skip recorded (one from
 * before skips were tracked) counts as played, as it did in Echo.
 */
final readonly class Affinity
{
    public const DECAY_DAYS = 90.0;

    public const LIKE = 3.0;

    public function __construct(
        private ConnectionInterface $db,
        private ClockInterface $clock,
    ) {}

    public function of(int $userId): Taste
    {
        $today = new DateTimeImmutable($this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'), new DateTimeZone('UTC'));
        $scores = [];
        $played = [];

        $days = $this->db->select(
            'SELECT track_id, SUBSTR(created_at, 1, 10) AS day, SUM(CASE WHEN skipped = 1 THEN -2 ELSE 1 END) AS weight
             FROM track_plays WHERE user_id = ?
             GROUP BY track_id, SUBSTR(created_at, 1, 10)',
            [$userId],
        );

        foreach ($days as $row) {
            $id = (int) $row['track_id'];
            $ago = max(0, (int) $today->diff(new DateTimeImmutable((string) $row['day'], new DateTimeZone('UTC')))->days);
            $scores[$id] = ($scores[$id] ?? 0.0) + (int) $row['weight'] * exp(-$ago / self::DECAY_DAYS);
            $played[$id] = true;
        }

        $liked = [];

        foreach ($this->db->select('SELECT track_id FROM track_likes WHERE user_id = ?', [$userId]) as $row) {
            $id = (int) $row['track_id'];
            $scores[$id] = ($scores[$id] ?? 0.0) + self::LIKE;
            $liked[$id] = true;
        }

        return new Taste($scores, $played, $liked);
    }
}
