<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Repositories\PreferenceRepository;
use App\Tests\Support\LibraryRows;
use App\Tests\Support\TestApp;
use App\View\Timezones;
use Hydra\Core\Testing\FrozenClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

#[CoversNothing]
final class WrappedFlowTest extends TestCase
{
    private TestApp $app;

    private LibraryRows $rows;

    private FrozenClock $clock;

    private int $listener;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->clock = new FrozenClock('2026-12-05 12:00:00');
        $this->app->container()->instance(ClockInterface::class, $this->clock);

        $this->rows = new LibraryRows($this->app->pdo());
        $this->rows->artist(1, 'Nick Cave');
        $this->rows->artist(2, 'Other Artist');
        $this->rows->album(1, 1, 'Murder Ballads', 1996, 'Rock');
        $this->rows->album(2, 2, 'Other Album', 2001, 'Jazz');
        $this->rows->track(1, 1, 1, 'Henry Lee', 1, 240_000);
        $this->rows->track(2, 1, 1, 'Stagger Lee', 2, 300_000);
        $this->rows->track(3, 2, 2, 'Other Song', 1, 180_000);

        $this->listener = $this->app->seed('listener');
        $this->app->get(PreferenceRepository::class)->set($this->listener, Timezones::PREFERENCE, 'America/Halifax');
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->app->http()->get('/wrapped')->assertRedirect('/login');
    }

    public function test_a_year_in_review(): void
    {
        // Halifax is on daylight time from March 8 (UTC-3): 03:30 UTC is
        // 00:30 there, night, and the day after the UTC date's evening. So
        // the plays fall on every day from the 10th to the 13th, after midnight.
        foreach (['2026-03-10 03:30:00', '2026-03-11 03:30:00', '2026-03-12 03:30:00', '2026-03-13 05:00:00'] as $at) {
            $this->rows->play(1, $this->listener, $at, 240_000);
        }

        $this->rows->play(2, $this->listener, '2026-03-12 04:00:00', 300_000);
        $this->rows->play(3, $this->listener, '2026-07-01 16:00:00', 180_000);
        // A skip: not a play, but its 30 seconds were heard.
        $this->rows->play(3, $this->listener, '2026-07-01 16:05:00', 30_000, 1);
        // Last year's, and someone else's: neither counts.
        $this->rows->play(3, $this->listener, '2025-06-01 12:00:00');
        $other = $this->app->seed('other');
        $this->rows->play(3, $other, '2026-05-01 12:00:00');
        $this->rows->like(1, $this->listener, '2026-03-10 12:00:00');
        $this->app->login('listener');

        $this->app->http()->get('/wrapped')->assertOk()
            ->assertSee('2026')
            ->assertSee('6 plays')
            ->assertSee('Night Owl')
            ->assertSeeInOrder(['Your song of the year', 'Henry Lee', '4 plays'])
            ->assertSeeInOrder(['Your March obsession was', 'Nick Cave', '5 plays'])
            ->assertSee('Longest streak: 4 days in a row with music, Mar 10 to Mar 13.')
            ->assertSee('tracks hearted')
            ->assertSeeInOrder(['Top genres', 'Rock', 'Jazz'])
            ->assertSee('is not over yet')
            ->assertSeeInOrder(['All time', '<dt>plays</dt><dd>7</dd>'])
            // The top tracks play as a list, from the row pressed.
            ->assertSeeInOrder(['Top tracks', 'data-play="/player/play/list/', 'data-index="0"', 'data-index="1"']);
        // 4 × 4 min + 5 min + 3 min + the skip's half minute: 24 minutes.
        $this->app->http()->get('/wrapped/2026')->assertSee('24 minutes');
        $this->app->http()->get('/wrapped/2025')->assertOk()->assertSee('1 plays')->assertDontSee('is not over yet');
    }

    public function test_a_listening_age_from_the_release_years_played(): void
    {
        // Murder Ballads is 1996: 18 then is 48 in 2026.
        for ($i = 0; $i < 10; $i++) {
            $this->rows->play(1, $this->listener, sprintf('2026-04-%02d 15:00:00', $i + 1));
        }

        $this->app->login('listener');

        $this->app->http()->get('/wrapped/2026')->assertOk()
            ->assertSee('Your listening age is <strong>48</strong>')
            ->assertSee('Most of your plays came out in 1996, like someone who turned 18 around 1996.');
    }

    public function test_too_few_plays_tell_no_listening_age(): void
    {
        $this->rows->play(1, $this->listener, '2026-04-01 15:00:00');
        $this->app->login('listener');

        $this->app->http()->get('/wrapped/2026')->assertOk()->assertDontSee('listening age');
    }

    public function test_a_history_begun_this_year_starts_the_months_there(): void
    {
        $this->rows->play(1, $this->listener, '2026-09-15 12:00:00');
        $this->app->login('listener');

        $this->app->http()->get('/wrapped/2026')->assertOk()
            ->assertSee('Counting from September 15')
            ->assertDontSee('>August<');
    }

    public function test_an_empty_year_and_years_out_of_range(): void
    {
        $this->app->login('listener');

        $this->app->http()->get('/wrapped/2026')->assertOk()->assertSee('Nothing played in 2026 yet');
        $this->app->http()->get('/wrapped/2027')->assertStatus(404);
        $this->app->http()->get('/wrapped/1999')->assertStatus(404);
        $this->app->http()->get('/wrapped/twenty')->assertStatus(404);
    }

    public function test_a_review_is_cached_until_the_listener_plays_or_hearts_again(): void
    {
        $this->rows->play(1, $this->listener, '2026-03-10 15:00:00');
        $this->app->login('listener');
        $this->app->http()->get('/wrapped/2026')->assertOk()->assertSee('Henry Lee');

        // A rename is not something the key watches: the cached review stands.
        $this->app->pdo()->exec("UPDATE tracks SET title = 'Renamed' WHERE id = 1");
        $this->app->http()->get('/wrapped/2026')->assertSee('Henry Lee')->assertDontSee('Renamed');

        // A play is, and so is a heart.
        $this->rows->play(1, $this->listener, '2026-03-11 15:00:00');
        $this->app->http()->get('/wrapped/2026')->assertSee('Renamed')->assertSee('2 plays')->assertDontSee('tracks hearted');
        $this->rows->like(1, $this->listener, '2026-03-11 16:00:00');
        $this->app->http()->get('/wrapped/2026')->assertSee('tracks hearted');
    }

    public function test_an_ended_year_is_kept_through_new_listening(): void
    {
        $this->rows->play(1, $this->listener, '2025-06-01 12:00:00');
        $this->app->login('listener');
        $this->app->http()->get('/wrapped/2025')->assertOk()->assertSee('Henry Lee');

        $this->app->pdo()->exec("UPDATE tracks SET title = 'Renamed' WHERE id = 1");
        $this->rows->play(2, $this->listener, '2026-03-11 15:00:00');
        $this->app->http()->get('/wrapped/2025')->assertSee('Henry Lee')->assertDontSee('Renamed');
    }

    public function test_home_points_at_the_review_in_the_season(): void
    {
        $this->app->login('listener');

        $this->clock->set('2026-11-30 12:00:00');
        $this->app->http()->get('/home')->assertDontSee('See your year in review');
        $this->clock->set('2026-12-01 12:00:00');
        $this->app->http()->get('/home')->assertSee('/wrapped/2026');
        $this->clock->set('2027-01-10 12:00:00');
        $this->app->http()->get('/home')->assertSee('/wrapped/2026');
    }
}
