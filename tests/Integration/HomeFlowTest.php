<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\HomeController;
use App\Tests\Support\LibraryRows;
use App\Tests\Support\TestApp;
use Hydra\Core\Testing\FrozenClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

/**
 * The front door and a listener's home, on a clock frozen at
 * 2026-12-05 12:00 UTC. Tracks are named after what the test has them do.
 */
#[CoversNothing]
final class HomeFlowTest extends TestCase
{
    private const NOW = '2026-12-05 12:00:00';

    private TestApp $app;

    private LibraryRows $rows;

    private int $me;

    private int $other;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->container()->instance(ClockInterface::class, new FrozenClock(self::NOW . ' UTC'));
        $this->rows = new LibraryRows($this->app->pdo());

        $this->rows->artist(1, 'Band');
        $this->rows->album(1, 1, 'Old Album', 1999);
        $this->rows->album(2, 1, 'New Album', 2024);

        $this->me = $this->app->seed('me');
        $this->other = $this->app->seed('other');
        $this->app->login('me');
    }

    public function test_a_guest_gets_the_front_door_and_a_listener_goes_home(): void
    {
        $this->app->http()->get('/')->assertRedirect('/home');
        $this->app->http()->post('/logout');

        $this->app->http()->get('/')->assertOk()->assertSee('Sign in')->assertDontSee('data-stream');
        $this->app->http()->get('/home')->assertRedirect('/login');
    }

    public function test_an_empty_library_says_how_home_fills_up(): void
    {
        $this->app->pdo()->exec('DELETE FROM albums');

        $this->app->http()->get('/home')->assertOk()->assertSee('Nothing here yet.')->assertDontSee('Recently added');
    }

    public function test_recently_added_is_the_newest_albums_first(): void
    {
        $this->app->http()->get('/home')
            ->assertOk()
            ->assertSee('<title>Home · Soprano</title>')
            ->assertSeeInOrder(['Recently added', 'New Album', 'Old Album'])
            // Nothing played or liked: those sections are there but hidden,
            // so the first play or like has somewhere to land.
            ->assertSee('id="home-recently-played" aria-labelledby="recently-played" hidden')
            ->assertSee('id="home-recently-liked" aria-labelledby="recently-liked" hidden')
            // Sections that do not update themselves are left out.
            ->assertDontSee('id="home-top-played"');
    }

    public function test_a_live_section_asks_for_itself_when_the_player_says_so(): void
    {
        $this->app->http()->get('/home')
            ->assertSee('hx-get="/home/recently-liked/row" hx-trigger="soprano:liked from:body" hx-swap="outerHTML"')
            ->assertSee('hx-get="/home/recently-played/row" hx-trigger="soprano:played from:body" hx-swap="outerHTML"')
            // Nobody else's player tells this page; it looks again every few minutes.
            ->assertSee('id="home-others-played" aria-labelledby="others-played" hidden hx-get="/home/others-played/row" hx-trigger="every 300s" hx-swap="outerHTML"');
    }

    public function test_a_section_s_row_on_its_own_is_what_home_shows(): void
    {
        $this->rows->track(1, 1, 1, 'Just Liked');
        $this->app->pdo()->exec("INSERT INTO track_likes (user_id, track_id) VALUES ({$this->me}, 1)");

        $row = $this->app->http()->get('/home/recently-liked/row')->assertOk();
        $row->assertSee('<section class="lib-section" id="home-recently-liked"')
            ->assertSee('Just Liked')
            ->assertDontSee('<html')
            ->assertDontSee(' hidden');

        $this->app->http()->get('/home/nothing/row')->assertStatus(404);
    }

    public function test_recently_played_is_my_week_and_others_are_playing_is_everyone_else_s(): void
    {
        $this->rows->track(1, 1, 1, 'Mine Twice');
        $this->rows->track(2, 1, 1, 'Theirs Skipped');
        $this->rows->track(3, 1, 1, 'Eight Days Ago');
        $this->rows->track(4, 1, 1, 'Ours Both');
        $this->rows->track(5, 1, 1, 'Gone Account');
        $this->rows->play(1, $this->me, '2026-12-01 10:00:00');
        $this->rows->play(2, $this->other, '2026-12-03 10:00:00', 5_000, 1);
        $this->rows->play(1, $this->me, '2026-12-04 10:00:00');
        $this->rows->play(3, $this->me, '2026-11-27 11:00:00');
        $this->rows->play(3, $this->other, '2026-11-27 11:00:00');
        $this->rows->play(4, $this->other, '2026-12-04 11:00:00');
        $this->rows->play(4, $this->me, '2026-12-04 12:00:00');
        // An account since deleted: its plays keep no user. The latest play
        // of all, as plays come in order.
        $this->app->pdo()->exec("INSERT INTO track_plays (track_id, user_id, ms_played, skipped, created_at) VALUES (5, NULL, 120000, 0, '2026-12-02 10:00:00')");

        $this->app->http()->get('/home')->assertSeeInOrder([
            'Recently played', 'Ours Both', 'Mine Twice',
            // Below my own rows: what the others are on, and who.
            'Others are playing', 'Gone Account', 'Ours Both', '</i> other<', 'Theirs Skipped', '</i> other<',
        ]);

        $mine = $this->app->http()->get('/home/recently-played')
            ->assertSeeInOrder(['Ours Both', 'Mine Twice'])
            ->assertDontSee('Theirs Skipped')
            ->assertDontSee('Gone Account')
            ->assertDontSee('Eight Days Ago')
            ->assertDontSee('lib-track-who')
            ->body();
        $this->assertSame(1, substr_count($mine, '>Mine Twice<'), 'one row per track, at its latest play');

        $this->app->http()->get('/home/others-played')
            ->assertSeeInOrder(['Gone Account', 'Ours Both', 'Theirs Skipped'])
            ->assertDontSee('Mine Twice')
            ->assertDontSee('Eight Days Ago');
    }

    public function test_top_played_counts_my_finished_plays_and_this_month_only_the_last_month(): void
    {
        $this->rows->track(1, 1, 1, 'Old Favourite');
        $this->rows->track(2, 1, 1, 'New Favourite');
        $this->rows->track(3, 1, 1, 'Skipped A Lot');

        foreach (['2026-01-01', '2026-02-01', '2026-03-01'] as $day) {
            $this->rows->play(1, $this->me, "{$day} 10:00:00");
        }

        foreach (['2026-12-01', '2026-12-02'] as $day) {
            $this->rows->play(2, $this->me, "{$day} 10:00:00");
        }

        foreach (range(1, 5) as $i) {
            $this->rows->play(3, $this->me, "2026-12-0{$i} 09:00:00", 2_000, 1);
            $this->rows->play(1, $this->other, "2026-12-0{$i} 09:00:00");
        }

        $top = $this->app->http()->get('/home/top-played')->assertOk()->body();
        $this->assertMatchesRegularExpression('/Old Favourite.*3 plays.*New Favourite.*2 plays/s', $top);
        $this->assertStringNotContainsString('Skipped A Lot', $top);

        $month = $this->app->http()->get('/home/top-played-month')->assertOk()->body();
        $this->assertStringContainsString('New Favourite', $month);
        $this->assertStringNotContainsString('Old Favourite', $month);
    }

    public function test_recently_liked_is_my_likes_newest_first(): void
    {
        $this->rows->track(1, 1, 1, 'Liked Long Ago');
        $this->rows->track(2, 1, 1, 'Liked Today');
        $this->rows->track(3, 1, 1, 'Liked By Them');
        $this->rows->like(1, $this->me, '2025-01-01 00:00:00');
        $this->rows->like(2, $this->me, '2026-12-05 09:00:00');
        $this->rows->like(3, $this->other, '2026-12-05 10:00:00');

        $this->app->http()->get('/home')
            ->assertSeeInOrder(['Recently liked', 'Liked Today', 'Liked Long Ago'])
            ->assertDontSee('Liked By Them');
    }

    public function test_rediscover_is_what_i_played_often_and_have_not_touched_in_thirty_days(): void
    {
        $this->rows->track(1, 1, 1, 'Forgotten Gem');
        $this->rows->track(2, 1, 1, 'Played Twice');
        $this->rows->track(3, 1, 1, 'Skipped Lately');
        $this->rows->track(4, 1, 1, 'Still On Rotation');

        foreach ([1, 3, 4] as $track) {
            foreach (['2026-08-01', '2026-08-02', '2026-08-03'] as $day) {
                $this->rows->play($track, $this->me, "{$day} 10:00:00");
            }
        }

        $this->rows->play(2, $this->me, '2026-08-01 10:00:00');
        $this->rows->play(2, $this->me, '2026-08-02 10:00:00');
        $this->rows->play(3, $this->me, '2026-12-01 10:00:00', 3_000, 1);
        $this->rows->play(4, $this->me, '2026-12-04 10:00:00');

        $this->app->http()->get('/home/rediscover')
            ->assertOk()
            ->assertSee('Forgotten Gem')
            ->assertDontSee('Played Twice')
            ->assertDontSee('Skipped Lately')
            ->assertDontSee('Still On Rotation');
    }

    public function test_home_shows_a_few_and_the_section_page_shows_the_rest(): void
    {
        foreach (range(1, HomeController::ON_HOME + 2) as $i) {
            $this->rows->track($i, 1, 1, sprintf('Liked %02d', $i));
            $this->rows->like($i, $this->me, sprintf('2026-12-01 10:%02d:00', $i));
        }

        $home = $this->app->http()->get('/home')->assertSee('href="/home/recently-liked"')->body();
        $this->assertStringContainsString('Liked 12', $home);
        $this->assertStringNotContainsString('Liked 02', $home);

        $this->app->http()->get('/home/recently-liked')
            ->assertSee('<title>Recently liked · Soprano</title>')
            ->assertSeeInOrder(['Liked 12', 'Liked 02', 'Liked 01']);
    }

    public function test_an_unknown_section_is_a_404(): void
    {
        $this->app->http()->get('/home/everything')->assertStatus(404);
    }
}
