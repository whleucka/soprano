<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\ProfileController;
use App\Repositories\FollowRepository;
use App\Tests\Support\LibraryRows;
use App\Tests\Support\TestApp;
use Hydra\Core\Testing\FrozenClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

/**
 * Profiles, following, and finding people (specs/people.md), on a clock
 * frozen so "recently played" has an edge.
 */
#[CoversClass(ProfileController::class)]
#[CoversClass(FollowRepository::class)]
final class ProfileFlowTest extends TestCase
{
    private const NOW = '2026-12-15 12:00:00';

    private TestApp $app;

    private LibraryRows $rows;

    private int $me;

    private int $kara;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->container()->instance(ClockInterface::class, new FrozenClock(self::NOW . ' UTC'));
        $this->me = $this->app->seed('listener');
        $this->kara = $this->app->seed('kara_b');
        $this->app->login('listener');

        $this->rows = new LibraryRows($this->app->pdo());
        $this->rows->artist(1, 'Big Band');
        $this->rows->album(1, 1, 'Loud Record');
        $this->rows->track(1, 1, 1, 'Kara Plays This');
        $this->rows->track(2, 1, 1, 'Long Ago');
        $this->rows->play(1, $this->kara, '2026-12-14 10:00:00');
        $this->rows->play(1, $this->kara, '2026-12-14 11:00:00');
        // Two months back: in her totals and top lists, not her recent plays.
        $this->rows->play(2, $this->kara, '2026-10-01 10:00:00');
    }

    public function test_a_profile_shows_their_listening_to_anyone_signed_in(): void
    {
        $page = $this->app->http()->get('/user/kara_b')->assertOk()
            ->assertSee('<h1 class="lib-title">kara_b</h1>')
            ->assertSee('0 followers')
            ->assertSee('Follow<span class="visually-hidden"> kara_b</span>')
            ->assertSeeInOrder(['<dt>plays</dt><dd>3</dd>', 'Recently played', 'Kara Plays This', 'Top artists', 'Big Band', '3 plays', 'Top albums', 'Loud Record'])
            ->body();

        $recent = substr($page, (int) strpos($page, 'Recently played'), (int) strpos($page, 'Top artists') - (int) strpos($page, 'Recently played'));
        $this->assertStringNotContainsString('Long Ago', $recent, 'recent is the last month');
        $this->assertSame(1, substr_count($recent, '>Kara Plays This<'), 'one row per track');
    }

    public function test_nobody_by_that_name_is_a_404_and_a_visitor_signs_in_first(): void
    {
        $this->app->http()->get('/user/nobody_here')->assertStatus(404);
        $this->app->http()->get('/user/x')->assertStatus(404);

        $this->app->http()->post('/logout');
        $this->app->http()->get('/user/kara_b')->assertRedirect('/login');
    }

    public function test_follow_and_unfollow_and_the_lists_either_way(): void
    {
        $this->app->http()->post('/user/kara_b/follow', ['follow' => '1', 'back' => '/user/kara_b'])->assertRedirect('/user/kara_b');
        // A second follow changes nothing.
        $this->app->http()->post('/user/kara_b/follow', ['follow' => '1']);

        $this->app->http()->get('/user/kara_b')
            ->assertSee('1 follower<')
            ->assertSee('Following<span class="visually-hidden"> kara_b; press to unfollow</span>');
        $this->app->http()->get('/user/kara_b/followers')->assertOk()->assertSee('listener')->assertSee('(you)');
        $this->app->http()->get('/user/listener/following')->assertOk()->assertSee('href="/user/kara_b"');
        $this->app->http()->get('/user/listener')->assertSee('1 following');

        $this->app->http()->post('/user/kara_b/follow', ['follow' => '0']);
        $this->app->http()->get('/user/kara_b')->assertSee('0 followers');
        $this->app->http()->get('/user/kara_b/followers')->assertSee('Nobody follows kara_b yet.');
    }

    public function test_nobody_follows_themselves(): void
    {
        $this->app->http()->post('/user/listener/follow', ['follow' => '1']);

        $this->assertSame(['followers' => 0, 'following' => 0], $this->app->get(FollowRepository::class)->counts($this->me));
        $this->app->http()->get('/user/listener')->assertDontSee('Follow<span')->assertSee('What others see')->assertSee('href="/wrapped"');
        $this->app->http()->get('/user/kara_b')->assertDontSee('href="/wrapped"');
    }

    public function test_hidden_listening_is_hidden_from_others_on_the_profile_and_home(): void
    {
        $this->app->pdo()->exec("INSERT INTO user_preferences (user_id, name, value) VALUES ({$this->kara}, 'share_listening', '0')");

        $this->app->http()->get('/user/kara_b')->assertOk()
            ->assertSee('<h1 class="lib-title">kara_b</h1>')
            ->assertDontSee('Recently played')
            ->assertDontSee('Kara Plays This')
            ->assertDontSee('Top artists')
            ->assertDontSee('<dt>plays</dt>');
        $this->app->http()->get('/home/others-played')->assertDontSee('Kara Plays This');

        // She still sees her own, and is told what others do not.
        $this->app->http()->post('/logout');
        $this->app->login('kara_b');
        $this->app->http()->get('/user/kara_b')
            ->assertSee('Your listening is hidden')
            ->assertSee('Kara Plays This');
    }

    public function test_the_switch_is_on_the_player_settings_and_on_by_default(): void
    {
        $this->app->http()->get('/admin/settings/player')->assertSee('name="share_listening" value="1" checked');

        $this->app->http()->post('/admin/settings/player', ['repeat' => 'off', 'share_listening' => '0'])->assertOk();

        $this->app->http()->get('/admin/settings/player')->assertDontSee('name="share_listening" value="1" checked');
        $value = $this->app->db()->selectOne("SELECT value FROM user_preferences WHERE user_id = ? AND name = 'share_listening'", [$this->me]);
        $this->assertSame('0', $value['value'] ?? null);
    }

    public function test_search_finds_people_and_takes_an_underscore_as_itself(): void
    {
        $this->app->seed('karaoke');
        $this->app->seed('karaxb');

        $this->app->http()->get('/search?q=KARA')->assertOk()
            ->assertSeeInOrder(['People', 'kara_b', 'karaoke', 'karaxb']);
        $this->app->http()->get('/search?q=kara_b')
            ->assertSee('href="/user/kara_b"')
            ->assertDontSee('href="/user/karaxb"');
    }

    public function test_a_playlist_is_on_its_owner_s_profile_only_when_they_show_it_and_then_read_only(): void
    {
        $hash = str_repeat('a', 32);
        $pdo = $this->app->pdo();
        $pdo->exec("INSERT INTO playlists (id, hash, user_id, name) VALUES (1, '{$hash}', {$this->kara}, 'Road Songs')");
        $pdo->exec('INSERT INTO playlist_tracks (playlist_id, track_id) VALUES (1, 1)');

        $this->app->http()->get('/user/kara_b')->assertDontSee('Road Songs');
        $this->app->http()->get("/playlists/{$hash}")->assertStatus(404);
        // Only the owner says so.
        $this->app->http()->post("/playlists/{$hash}/public", ['public' => '1'])->assertStatus(404);

        $pdo->exec('UPDATE playlists SET public = 1 WHERE id = 1');

        $this->app->http()->get('/user/kara_b')->assertSeeInOrder(['Playlists', 'Road Songs', '1 track']);
        $this->app->http()->get("/playlists/{$hash}")->assertOk()
            ->assertSee('Kara Plays This')
            ->assertDontSee("/playlists/{$hash}/leave")
            ->assertDontSee("/playlists/{$hash}/remove")
            ->assertDontSee('Show on my profile');
        $this->app->http()->post("/playlists/{$hash}/remove", ['track' => md5('track:Kara Plays This')])->assertStatus(403);
        $this->app->http()->post("/playlists/{$hash}/public", ['public' => '0'])->assertStatus(403);
        $this->app->http()->post("/playlists/{$hash}/rename", ['title' => 'Mine Now'])->assertStatus(403);
    }

    public function test_the_owner_shows_and_hides_a_playlist_from_its_page(): void
    {
        $hash = str_repeat('b', 32);
        $this->app->pdo()->exec("INSERT INTO playlists (id, hash, user_id, name) VALUES (1, '{$hash}', {$this->me}, 'Mine')");

        $this->app->http()->get("/playlists/{$hash}")->assertSee('Show on my profile');
        $this->app->http()->get('/user/listener')->assertSee('No playlists on your profile.');

        $this->app->http()->post("/playlists/{$hash}/public", ['public' => '1'])->assertRedirect("/playlists/{$hash}#sharing");
        $this->app->http()->get("/playlists/{$hash}")->assertSee('Take off my profile');
        $this->app->http()->get('/user/listener')->assertSee('Mine');

        $this->app->http()->post("/playlists/{$hash}/public", ['public' => '0']);
        $this->app->http()->get('/user/listener')->assertSee('No playlists on your profile.');
    }

    public function test_a_generated_mix_cannot_be_shown(): void
    {
        $hash = str_repeat('c', 32);
        $pdo = $this->app->pdo();
        $pdo->exec("INSERT INTO playlists (id, hash, user_id, name, slot) VALUES (1, '{$hash}', {$this->kara}, 'Daily Mix', 'daily-1')");
        // Even set by hand, a mix is not opened by a stranger.
        $pdo->exec('UPDATE playlists SET public = 1 WHERE id = 1');

        $this->app->http()->get("/playlists/{$hash}")->assertStatus(404);
        $this->app->http()->get('/user/kara_b')->assertDontSee('Daily Mix');
    }

    public function test_the_menu_leads_to_my_profile_and_home_names_lead_to_theirs(): void
    {
        $this->app->http()->get('/home')->assertSee('href="/user/listener">Your profile</a>');
        $this->app->http()->get('/home/others-played')->assertSee('<a class="lib-track-who" href="/user/kara_b"');
    }
}
