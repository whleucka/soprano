<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Mixes\Affinity;
use App\Mixes\ArtistRadio;
use App\Mixes\AutoPlaylists;
use App\Mixes\Stations;
use App\Repositories\PreferenceRepository;
use App\Tasks\GenerateMixes;
use App\Tests\Support\LibraryRows;
use App\Tests\Support\TestApp;
use App\View\Timezones;
use Hydra\Core\Testing\FrozenClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Stations, artist radio, the nightly mixes, Random and internet radio, on
 * the sqlite the tests run on: everything that was MariaDB-only in Echo is
 * portable now, so none of it needs the mariadb group.
 *
 * The library, at 2026-12-05 12:00 UTC:
 * - Rock Band (artist 1): "Rock Record", Progressive Rock, 1995, tracks 1-6,
 *   and track 20, a 5-second interlude.
 * - Metal Band (2): "Metal Record", Progressive Metal, 2003, tracks 7-12.
 * - Pop Act (3): "Pop Record", Pop, 2010, tracks 13-18, and track 19 on
 *   "Rock Comp", tagged Rock: one stray track in the seed's family.
 */
#[CoversNothing]
final class MixesFlowTest extends TestCase
{
    private const NOW = '2026-12-05 12:00:00';

    private TestApp $app;

    private LibraryRows $rows;

    private int $listener;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->container()->instance(ClockInterface::class, new FrozenClock(self::NOW));
        $this->app->container()->instance(Randomizer::class, new Randomizer(new Mt19937(11)));

        $this->rows = new LibraryRows($this->app->pdo());
        $this->rows->artist(1, 'Rock Band');
        $this->rows->artist(2, 'Metal Band');
        $this->rows->artist(3, 'Pop Act');
        $this->rows->album(1, 1, 'Rock Record', 1995, 'Progressive Rock');
        $this->rows->album(2, 2, 'Metal Record', 2003, 'Progressive Metal');
        $this->rows->album(3, 3, 'Pop Record', 2010, 'Pop');
        $this->rows->album(4, 3, 'Rock Comp', 2010, 'Rock');

        foreach (range(1, 6) as $n) {
            $this->rows->track($n, 1, 1, "Rock {$n}", $n);
            $this->rows->track($n + 6, 2, 2, "Metal {$n}", $n);
            $this->rows->track($n + 12, 3, 3, "Pop {$n}", $n);
        }

        $this->rows->track(19, 4, 3, 'Pop Goes Rock');
        $this->rows->track(20, 1, 1, 'Interlude', 7, 5_000);
        // Long in the library, so nothing is a fresh arrival unless a test says so.
        $this->app->pdo()->exec("UPDATE tracks SET created_at = '2025-01-01 00:00:00'");

        $this->listener = $this->app->seed('listener');
    }

    public function test_affinity_decays_plays_counts_skips_against_and_adds_likes(): void
    {
        $this->rows->play(1, $this->listener, '2026-12-05 08:00:00');
        $this->rows->play(2, $this->listener, '2026-09-06 08:00:00');
        $this->rows->play(3, $this->listener, '2026-12-05 08:00:00', 3_000, 1);
        $this->rows->play(4, $this->listener, '2026-12-05 08:00:00', null, null);
        $this->rows->like(5, $this->listener, '2026-01-01 00:00:00');

        $taste = $this->app->get(Affinity::class)->of($this->listener);

        $this->assertEqualsWithDelta(1.0, $taste->score(1), 1e-9);
        $this->assertEqualsWithDelta(exp(-1), $taste->score(2), 1e-9, '90 days ago');
        $this->assertEqualsWithDelta(-2.0, $taste->score(3), 1e-9, 'a skip');
        $this->assertEqualsWithDelta(1.0, $taste->score(4), 1e-9, 'no skip recorded counts as played');
        $this->assertEqualsWithDelta(3.0, $taste->score(5), 1e-9);
        $this->assertSame(0.0, $taste->score(6));
        $this->assertSame([1, 2, 3, 4], array_keys($taste->played));
    }

    public function test_artist_radio_starts_with_the_seed_and_stays_in_its_genres(): void
    {
        // The listener likes Metal Band and Pop Act alike.
        foreach ([7, 8, 13, 14, 19] as $track) {
            $this->rows->like($track, $this->listener, '2026-11-01 00:00:00');
        }

        $deal = $this->app->get(ArtistRadio::class)->deal(1, $this->listener);

        $this->assertSame([1, 2, 3, 4, 5, 6], self::sorted(array_slice($deal, 0, 6)), 'the seed first, the interlude left out');
        $neighbours = array_slice($deal, 6);
        $this->assertCount(3, $neighbours, 'three from the one neighbour in the family');
        $this->assertSame([], array_diff($neighbours, range(7, 12)), 'Progressive Metal is in; Pop is not, its one Rock track notwithstanding');
    }

    public function test_artist_radio_seeds_are_the_artists_played_lately(): void
    {
        $this->rows->play(1, $this->listener, '2026-12-01 08:00:00');
        $this->rows->play(13, $this->listener, '2026-12-03 08:00:00');
        $this->rows->play(7, $this->listener, '2026-12-04 08:00:00', 2_000, 1);

        $this->assertSame(['Pop Act', 'Rock Band'], array_column($this->app->get(ArtistRadio::class)->seeds($this->listener), 'name'), 'a skip is not a listen');
    }

    public function test_heavy_rotation_keeps_its_hash_and_goes_when_there_is_too_little(): void
    {
        foreach ([1, 1, 1, 2, 2, 3, 4, 5] as $track) {
            $this->rows->play($track, $this->listener, '2026-11-20 08:00:00');
        }

        $this->rows->play(6, $this->listener, '2026-11-20 09:00:00', 1_000, 1);
        $this->rows->play(20, $this->listener, '2026-11-20 09:00:00');
        $this->rows->play(7, $this->listener, '2026-10-01 08:00:00');

        $mixes = $this->app->get(AutoPlaylists::class);
        $published = $mixes->generate($this->listener);

        $this->assertSame(5, $published['heavy-rotation']);
        // Most played first, then the latest played; the skip, the interlude
        // and the play from October are left out.
        $this->assertSame([1, 2, 5, 4, 3], $this->slot('heavy-rotation'));
        $hash = $this->hashOf('heavy-rotation');

        $mixes->generate($this->listener);
        $this->assertSame($hash, $this->hashOf('heavy-rotation'), 'rebuilt in place');

        $this->app->pdo()->exec('DELETE FROM track_plays WHERE track_id IN (4, 5)');
        $this->assertSame(0, $mixes->generate($this->listener)['heavy-rotation']);
        $this->assertNull($this->hashOf('heavy-rotation'));
    }

    public function test_the_morning_mix_is_the_listeners_morning(): void
    {
        // 15:00 UTC is 08:00 in Edmonton in December: morning there, and
        // afternoon on the server's clock.
        $this->app->get(PreferenceRepository::class)->set($this->listener, Timezones::PREFERENCE, 'America/Edmonton');

        foreach (range(1, 25) as $i) {
            $this->rows->play(7 + $i % 6, $this->listener, sprintf('2026-11-%02d 15:00:00', $i));
        }

        $published = $this->app->get(AutoPlaylists::class)->generate($this->listener);

        $this->assertSame(0, $published['evening-mix']);
        $this->assertGreaterThan(0, $published['morning-mix']);
        $morning = $this->slot('morning-mix');
        $this->assertSame([], array_diff($morning, range(7, 12)), "Metal Band's tracks, and its genre's");
    }

    public function test_the_time_machine_goes_to_the_decades_played(): void
    {
        foreach ([1, 2, 3, 4, 5, 6] as $track) {
            $this->rows->play($track, $this->listener, '2026-01-01 08:00:00');
        }

        $this->app->get(AutoPlaylists::class)->generate($this->listener);

        $this->assertSame([1, 2, 3, 4, 5, 6], self::sorted($this->slot('time-machine')), 'the 1990s, without the interlude');
    }

    public function test_rediscover_and_fresh_arrivals(): void
    {
        // Liked and never played; played three times, last in spring; played
        // three times, but last week.
        foreach ([1, 2, 3, 4, 5] as $track) {
            $this->rows->like($track, $this->listener, '2026-01-01 00:00:00');
        }

        foreach ([7, 7, 7, 8, 8, 8] as $track) {
            $this->rows->play($track, $this->listener, '2026-03-01 08:00:00');
        }

        foreach ([9, 9, 9] as $track) {
            $this->rows->play($track, $this->listener, '2026-11-28 08:00:00');
        }

        $this->app->pdo()->exec("UPDATE tracks SET created_at = '2026-11-25 00:00:00' WHERE id IN (13, 14, 15, 16, 17, 18, 9)");
        $this->rows->play(13, $this->listener, '2026-11-28 08:00:00');
        $this->rows->play(14, $this->listener, '2026-11-28 08:00:00');
        $this->rows->play(14, $this->listener, '2026-11-29 08:00:00');

        $this->app->get(AutoPlaylists::class)->generate($this->listener);

        $rediscover = $this->slot('rediscover');
        $this->assertSame([1, 2, 3, 4, 5], self::sorted(array_slice($rediscover, 0, 5)), 'liked first');
        $this->assertSame([7, 8], self::sorted(array_slice($rediscover, 5)));
        $this->assertSame([18, 17, 16, 15, 13], $this->slot('fresh-arrivals'), 'newest first; played twice or more is not fresh');
        $this->assertNotContains(14, $this->slot('fresh-arrivals'));
    }

    public function test_the_task_builds_for_everyone_who_has_played(): void
    {
        foreach ([1, 2, 3, 4, 5] as $track) {
            $this->rows->play($track, $this->listener, '2026-11-20 08:00:00');
        }

        $other = $this->app->seed('other');
        $this->app->get(GenerateMixes::class)->run();

        $this->assertNotNull($this->hashOf('heavy-rotation'));
        $this->assertSame(0, (int) $this->app->db()->selectOne('SELECT COUNT(*) AS n FROM playlists WHERE user_id = ?', [$other])['n']);
    }

    public function test_a_station_deals_from_its_pool_and_deep_cuts_from_familiar_artists(): void
    {
        // Tracks 1-6 danceable and at a party tempo; 7-12 quiet and slow.
        foreach (range(1, 6) as $track) {
            $this->features($track, danceability: 2.0 + $track / 10, bpm: 124.0, loudness: -6.0);
        }

        foreach (range(7, 12) as $track) {
            $this->features($track, danceability: 0.5, bpm: 80.0, loudness: -25.0);
        }

        $this->features(20, danceability: 3.0, bpm: 124.0, loudness: -6.0);
        $stations = $this->app->get(Stations::class);

        // The top quarter of danceability is tracks 4, 5 and 6.
        $this->assertSame([4, 5, 6], self::sorted($stations->deal('party', $this->listener)));
        $this->assertSame([], $stations->deal('no-such-station', $this->listener));

        $this->rows->play(7, $this->listener, '2026-11-01 08:00:00');
        $this->assertSame([8, 9, 10, 11, 12], self::sorted($stations->deal('deep-cuts', $this->listener)), "Metal Band's unplayed, and no one else's");
        $this->assertArrayHasKey('party', $stations->available(18));
        $this->assertTrue($stations->available(18)['party']['now']);
    }

    public function test_the_home_page_shows_the_rails(): void
    {
        foreach (range(1, 6) as $track) {
            $this->features($track, danceability: 2.0, bpm: 124.0, loudness: -6.0);
            $this->rows->play($track, $this->listener, '2026-11-20 08:00:00');
        }

        $this->app->get(AutoPlaylists::class)->generate($this->listener);
        $this->app->pdo()->exec("INSERT INTO radio_stations (id, hash, name, country, city, province, src) VALUES (1, '" . md5('cjsr') . "', 'CJSR', 'Canada', 'Edmonton', 'AB', 'https://example.invalid/cjsr')");
        $this->app->pdo()->exec("INSERT INTO radio_station_likes (user_id, radio_station_id) VALUES ({$this->listener}, 1)");
        $this->app->login('listener');

        $this->app->http()->get('/home')->assertOk()
            ->assertSeeInOrder(['Stations', 'Made for you', 'Heavy Rotation', 'Artist radio', 'Rock Band', 'Favourite radio', 'CJSR'])
            ->assertSee('/artist/' . md5('artist:Rock Band') . '/radio');
    }

    public function test_the_station_and_artist_radio_pages(): void
    {
        foreach (range(1, 6) as $track) {
            $this->features($track, danceability: 2.0, bpm: 124.0, loudness: -6.0);
        }

        $this->app->login('listener');

        $this->app->http()->get('/stations/deep-cuts')->assertOk()->assertSee('Deep Cuts')->assertSee('Nothing to play here yet');
        $this->app->http()->get('/stations/nope')->assertStatus(404);
        $this->app->http()->get('/artist/' . md5('artist:Rock Band') . '/radio')->assertOk()
            ->assertSee('Artist radio')
            ->assertSee('Rock 1')
            ->assertDontSee('Interlude');
        $this->app->http()->get('/artist/' . md5('nobody') . '/radio')->assertStatus(404);
        $this->app->http()->get('/artist/' . md5('artist:Rock Band'))->assertSee('/artist/' . md5('artist:Rock Band') . '/radio');
    }

    public function test_random_takes_a_seed_and_the_same_seed_deals_the_same(): void
    {
        $this->app->login('listener');

        $redirect = $this->app->http()->get('/playlists/random');
        $redirect->assertStatus(302);
        $this->assertMatchesRegularExpression('#^/playlists/random\?seed=[1-9][0-9]*$#', $redirect->header('Location'));
        $this->app->http()->get('/playlists/random?seed=0')->assertStatus(302);

        $first = $this->app->http()->get('/playlists/random?seed=12345')->assertOk()->assertSee('20 tracks');
        $again = $this->app->http()->get('/playlists/random?seed=12345');
        $this->assertSame($this->titles($first->body()), $this->titles($again->body()));
        $this->assertNotSame($this->titles($first->body()), $this->titles($this->app->http()->get('/playlists/random?seed=54321')->body()));
        $this->app->http()->get('/playlists')->assertSee('/playlists/random');
    }

    public function test_internet_radio_lists_stations_and_likes_them(): void
    {
        $this->app->pdo()->exec("INSERT INTO radio_stations (id, hash, name, country, city, province, src) VALUES
            (1, '" . md5('cjsr') . "', 'CJSR', 'Canada', 'Edmonton', 'AB', 'https://example.invalid/1'),
            (2, '" . md5('kexp') . "', 'KEXP', 'United States', 'Seattle', 'WA', 'https://example.invalid/2'),
            (3, '" . md5('nts') . "', 'NTS', NULL, NULL, NULL, 'https://example.invalid/3')");
        $this->app->login('listener');

        $this->app->http()->get('/radio')->assertOk()->assertSeeInOrder(['Canada', 'CJSR', 'Edmonton, AB', 'United States', 'KEXP', 'Elsewhere', 'NTS'])->assertDontSee('>Liked</h2>');

        $this->app->http()->post('/radio/' . md5('kexp') . '/like', ['back' => '/radio#station-' . md5('kexp')])->assertRedirect('/radio#station-' . md5('kexp'));
        $this->app->http()->get('/radio')->assertSeeInOrder(['>Liked</h2>', 'KEXP', 'Canada', 'CJSR']);
        $this->app->http()->post('/radio/' . md5('kexp') . '/like', [], ['Accept' => 'application/json'])->assertOk()->assertSee('"liked":false');
        $this->app->http()->post('/radio/' . md5('nope') . '/like')->assertStatus(404);
        $this->assertSame(0, (int) $this->app->db()->selectOne('SELECT COUNT(*) AS n FROM radio_station_likes')['n']);
    }

    private function features(int $track, float $danceability, float $bpm, float $loudness): void
    {
        $this->app->pdo()->prepare("INSERT INTO track_features (track_id, bpm, danceability, avg_loudness_db, energy, zcr, dyn_complexity, key_scale, extractor)
                                    VALUES (?, ?, ?, ?, 0.5, 0.1, 3.0, 'major', 'test')")
            ->execute([$track, $bpm, $danceability, $loudness]);
    }

    /** @return list<int> */
    private function slot(string $slot): array
    {
        return array_map(static fn (array $row): int => (int) $row['track_id'], $this->app->db()->select(
            'SELECT pt.track_id FROM playlist_tracks pt JOIN playlists p ON p.id = pt.playlist_id WHERE p.user_id = ? AND p.slot = ? ORDER BY pt.id',
            [$this->listener, $slot],
        ));
    }

    /** @phpstan-impure */
    private function hashOf(string $slot): ?string
    {
        $row = $this->app->db()->selectOne('SELECT hash FROM playlists WHERE user_id = ? AND slot = ?', [$this->listener, $slot]);

        return $row === null ? null : (string) $row['hash'];
    }

    /** @return list<string> */
    private function titles(string $html): array
    {
        preg_match_all('#class="lib-track-name"[^>]*><span class="visually-hidden">Play </span>([^<]+)</button>#', $html, $m);

        return $m[1];
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
