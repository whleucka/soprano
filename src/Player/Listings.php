<?php

declare(strict_types=1);

namespace App\Player;

use Hydra\Session\Contracts\SessionInterface;

/**
 * The track lists this browser was shown, so a play button plays exactly
 * that list from the row pressed: an album, a playlist, a search, a home row,
 * a station's deal. A station or artist radio is dealt afresh on each visit,
 * and replaying the page's list (not dealing again) is what makes "play from
 * here" start where the listener pointed.
 *
 * One route serves every kind of list (POST /player/play/list/{token}), and a
 * token is only good in the session that was shown the list. The token is a
 * hash of the list, so drawing the same page again adds nothing; the last
 * KEEP lists are kept.
 */
final class Listings
{
    public const KEEP = 12;

    /** A random list is the longest a page draws (RandomPlaylist::SIZE). */
    public const MAX_TRACKS = 2500;

    private const KEY = 'player.listings';

    public function __construct(private readonly SessionInterface $session) {}

    /** Whether $token could be one remember() gave out. */
    public static function isToken(string $token): bool
    {
        return preg_match('/^[0-9a-f]{20}$/D', $token) === 1;
    }

    /**
     * @param list<int> $tracks in the order shown
     * @param string $source what the plays are counted as from (NowPlaying::SOURCE)
     */
    public function remember(string $source, array $tracks): string
    {
        $tracks = array_slice(array_values(array_map(intval(...), $tracks)), 0, self::MAX_TRACKS);
        $token = substr(sha1($source . ':' . implode(',', $tracks)), 0, 20);
        $all = $this->all();
        unset($all[$token]);
        $all[$token] = ['source' => $source, 'tracks' => $tracks];
        $this->session->set(self::KEY, array_slice($all, -self::KEEP, null, true));

        return $token;
    }

    /** @return array{source: string, tracks: list<int>}|null */
    public function find(string $token): ?array
    {
        return $this->all()[$token] ?? null;
    }

    /** @return array<string, array{source: string, tracks: list<int>}> */
    private function all(): array
    {
        $all = $this->session->get(self::KEY);

        return is_array($all) ? $all : [];
    }
}
