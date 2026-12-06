<?php

declare(strict_types=1);

namespace App\Mixes;

use Hydra\Database\Contracts\ConnectionInterface;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * "Random": the library shuffled. The shuffle is decided by a seed, which
 * the page carries in its address, so the same seed always deals the same
 * order: the page and (in P6) the play that follows it agree without
 * anything kept between requests. Echo kept the seed in the session.
 */
final readonly class RandomPlaylist
{
    public const SIZE = 2500;

    public const MAX_SEED = 2_147_483_647;

    public function __construct(private ConnectionInterface $db) {}

    /** @return list<int> */
    public function deal(int $seed): array
    {
        $ids = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->db->select('SELECT id FROM tracks ORDER BY id'),
        );

        $shuffled = (new Randomizer(new Xoshiro256StarStar($seed)))->shuffleArray($ids);

        return array_slice($shuffled, 0, self::SIZE);
    }

    public static function validSeed(int $seed): bool
    {
        return $seed >= 1 && $seed <= self::MAX_SEED;
    }
}
