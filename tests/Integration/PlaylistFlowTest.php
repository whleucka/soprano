<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\PlaylistController;
use App\Tests\Support\LibraryRows;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Playlists through the stack: making one, filling it, sharing it, and who
 * may do what to it.
 *
 * owner owns "Road Trip" (tracks 1 and 2) with a live invite link; member
 * has joined it. stranger has neither, and owns "Private" of their own.
 */
#[CoversNothing]
final class PlaylistFlowTest extends TestCase
{
    private const ROAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const PRIVATE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const TOKEN = 'cccccccccccccccccccccccccccccccc';

    private TestApp $app;

    private int $owner;

    private int $member;

    private int $stranger;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $rows = new LibraryRows($this->app->pdo());
        $rows->artist(1, 'Band');
        $rows->album(1, 1, 'Record');
        $rows->track(1, 1, 1, 'Opener', 1);
        $rows->track(2, 1, 1, 'Middle', 2);
        $rows->track(3, 1, 1, 'Closer', 3);

        $this->owner = $this->app->seed('owner');
        $this->member = $this->app->seed('member');
        $this->stranger = $this->app->seed('stranger');

        $pdo = $this->app->pdo();
        $pdo->prepare('INSERT INTO playlists (id, hash, user_id, name, invite_token) VALUES (1, ?, ?, ?, ?)')
            ->execute([self::ROAD, $this->owner, 'Road Trip', self::TOKEN]);
        $pdo->prepare('INSERT INTO playlists (id, hash, user_id, name) VALUES (2, ?, ?, ?)')
            ->execute([self::PRIVATE, $this->stranger, 'Private']);
        $pdo->exec('INSERT INTO playlist_tracks (playlist_id, track_id) VALUES (1, 2), (1, 1)');
        $pdo->prepare('INSERT INTO playlist_members (playlist_id, user_id) VALUES (1, ?)')->execute([$this->member]);
    }

    public function testAGuestIsSentToSignIn(): void
    {
        $this->app->http()->get('/playlists')->assertRedirect('/login');
        $this->app->http()->get('/playlists/' . self::ROAD)->assertRedirect('/login');
    }

    public function testTheListShowsOwnAndJoinedPlaylistsOnly(): void
    {
        $this->app->login('member');

        $this->app->http()->get('/playlists')->assertOk()
            ->assertSee('Liked')
            ->assertSee('Road Trip')
            ->assertSee('by owner')
            ->assertDontSee('Private');
    }

    public function testAPlaylistListsItsTracksInTheOrderTheyWereAdded(): void
    {
        $this->app->login('owner');

        $this->app->http()->get('/playlists/' . self::ROAD)->assertOk()
            ->assertSeeInOrder(['Road Trip', 'Middle', 'Opener'])
            ->assertDontSee('Closer')
            ->assertSee('Rename')
            ->assertSee('/invite/' . self::TOKEN);
    }

    public function testSomeoneElsesPlaylistIsNotFound(): void
    {
        $this->app->login('stranger');

        $this->app->http()->get('/playlists/' . self::ROAD)->assertStatus(404);
        $this->app->http()->post('/playlists/' . self::ROAD . '/rename', ['title' => 'Mine'])->assertStatus(404);
        $this->app->http()->post('/playlists/' . self::ROAD . '/tracks', ['src' => 'track', 'ref' => md5('track:Closer')])->assertStatus(404);
        $this->app->http()->get('/playlists/not-a-hash')->assertStatus(404);
        self::assertSame('Road Trip', $this->nameOf(1));
    }

    public function testCreatingAPlaylistGoesToIt(): void
    {
        $this->app->login('owner');

        $response = $this->app->http()->post('/playlists', ['title' => '  Night Drive  ']);

        $hash = (string) $this->app->db()->selectOne("SELECT hash FROM playlists WHERE name = 'Night Drive'")['hash'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $hash);
        $response->assertRedirect("/playlists/{$hash}");
    }

    public function testAPlaylistNeedsAName(): void
    {
        $this->app->login('owner');

        $this->app->http()->post('/playlists', ['title' => '   '])->assertStatus(422)->assertSee('Give the playlist a name.');
        $this->app->http()->post('/playlists', ['title' => str_repeat('x', 256)])->assertStatus(422)->assertSee('at most 255');
        self::assertSame(2, $this->rows('playlists'));
    }

    public function testCreatingFromAnAlbumStartsWithItsTracks(): void
    {
        $this->app->login('owner');

        $this->app->http()->post('/playlists', ['title' => 'Whole Record', 'src' => 'album', 'ref' => md5('album:Record')]);

        $id = (int) $this->app->db()->selectOne("SELECT id FROM playlists WHERE name = 'Whole Record'")['id'];
        self::assertSame([1, 2, 3], $this->trackIds($id));
    }

    public function testThePickerSaysWhatEachPlaylistHolds(): void
    {
        $this->app->login('owner');

        $this->app->http()->get('/playlists/add?src=album&ref=' . md5('album:Record'))->assertOk()
            ->assertSee('Record')
            ->assertSee('3 tracks')
            ->assertSee('has 2 of 3');
        $this->app->http()->get('/playlists/add?src=track&ref=' . md5('track:Opener'))->assertOk()->assertSee('has it');
        $this->app->http()->get('/playlists/add?src=album&ref=' . md5('nope'))->assertStatus(404);
        $this->app->http()->get('/playlists/add?src=disk&ref=' . md5('album:Record'))->assertStatus(404);
    }

    public function testAMemberAddsTheRestThenTakesThemAllOff(): void
    {
        $this->app->login('member');
        $album = ['src' => 'album', 'ref' => md5('album:Record')];

        $this->app->http()->post('/playlists/' . self::ROAD . '/tracks', $album + ['back' => '/album/' . md5('album:Record')])
            ->assertRedirect('/album/' . md5('album:Record'));
        self::assertSame([2, 1, 3], $this->trackIds(1), 'held tracks keep their place');

        $this->app->http()->post('/playlists/' . self::ROAD . '/tracks', $album + ['back' => 'https://evil.example/'])
            ->assertRedirect('/playlists/' . self::ROAD);
        self::assertSame([], $this->trackIds(1));
    }

    public function testRemovingOneTrack(): void
    {
        $this->app->login('member');

        $this->app->http()->post('/playlists/' . self::ROAD . '/remove', ['track' => md5('track:Middle')])
            ->assertRedirect('/playlists/' . self::ROAD);
        self::assertSame([1], $this->trackIds(1));
    }

    public function testAMemberMayNotManage(): void
    {
        $this->app->login('member');
        $road = '/playlists/' . self::ROAD;

        $this->app->http()->get($road)->assertOk()->assertSee('By <a href="/user/owner">owner</a>')->assertSee('Leave')->assertDontSee('Rename')->assertDontSee(self::TOKEN);
        $this->app->http()->post("{$road}/rename", ['title' => 'Taken'])->assertStatus(403);
        $this->app->http()->post("{$road}/delete")->assertStatus(403);
        $this->app->http()->post("{$road}/invite")->assertStatus(403);
        $this->app->http()->post("{$road}/invite/off")->assertStatus(403);
        $this->app->http()->post("{$road}/members/remove", ['member' => (string) $this->member])->assertStatus(403);

        self::assertSame('Road Trip', $this->nameOf(1));
        self::assertSame(self::TOKEN, $this->token(1));
        self::assertSame(1, $this->rows('playlist_members'));
    }

    public function testTheOwnerRenames(): void
    {
        $this->app->login('owner');

        $this->app->http()->post('/playlists/' . self::ROAD . '/rename', ['title' => 'Long Way Home'])->assertRedirect('/playlists/' . self::ROAD);
        self::assertSame('Long Way Home', $this->nameOf(1));

        $this->app->http()->post('/playlists/' . self::ROAD . '/rename', ['title' => ''])->assertStatus(422)->assertSee('Give the playlist a name.');
        self::assertSame('Long Way Home', $this->nameOf(1));
    }

    public function testDeletingTakesItsTracksAndMembers(): void
    {
        $this->app->login('owner');

        $this->app->http()->post('/playlists/' . self::ROAD . '/delete')->assertRedirect('/playlists');

        self::assertSame(1, $this->rows('playlists'));
        self::assertSame(0, $this->rows('playlist_tracks'));
        self::assertSame(0, $this->rows('playlist_members'));
    }

    public function testAGeneratedMixCannotBeManaged(): void
    {
        $this->app->pdo()->prepare("INSERT INTO playlists (id, hash, user_id, name, slot) VALUES (3, ?, ?, 'Morning Mix', 'morning-mix')")
            ->execute([md5('mix'), $this->owner]);
        $this->app->login('owner');

        $this->app->http()->get('/playlists/' . md5('mix'))->assertOk()->assertSee('made for you')->assertDontSee('Rename');
        $this->app->http()->post('/playlists/' . md5('mix') . '/delete')->assertStatus(403);
        $this->app->http()->get('/playlists')->assertDontSee('Morning Mix');
    }

    public function testANewLinkReplacesTheOldAndOffKeepsMembers(): void
    {
        $this->app->login('owner');
        $road = '/playlists/' . self::ROAD;

        $this->app->http()->post("{$road}/invite")->assertRedirect("{$road}#sharing");
        $token = $this->token(1);
        self::assertNotNull($token);
        self::assertNotSame(self::TOKEN, $token);

        $this->app->http()->post("{$road}/invite/off")->assertRedirect("{$road}#sharing");
        self::assertNull($this->token(1));
        self::assertSame(1, $this->rows('playlist_members'));
    }

    public function testTheOwnerRemovesAMember(): void
    {
        $this->app->login('owner');

        $this->app->http()->post('/playlists/' . self::ROAD . '/members/remove', ['member' => (string) $this->member]);

        self::assertSame(0, $this->rows('playlist_members'));
    }

    public function testAMemberLeavesButTheOwnerCannot(): void
    {
        $this->app->login('member');
        $this->app->http()->post('/playlists/' . self::ROAD . '/leave')->assertRedirect('/playlists');
        self::assertSame(0, $this->rows('playlist_members'));
        $this->app->http()->get('/playlists/' . self::ROAD)->assertStatus(404);

        $this->app->http()->post('/logout');
        $this->app->login('owner');
        $this->app->http()->post('/playlists/' . self::ROAD . '/leave')->assertStatus(404);
        self::assertSame(2, $this->rows('playlists'));
    }

    public function testAnInviteIsShownThenAccepted(): void
    {
        $this->app->login('stranger');

        $this->app->http()->get('/invite/' . self::TOKEN)->assertOk()
            ->assertSee('Road Trip')
            ->assertSee('owner asks you to join')
            ->assertSee('2 tracks');
        $this->app->http()->post('/invite/' . self::TOKEN)->assertRedirect('/playlists/' . self::ROAD);
        $this->app->http()->post('/invite/' . self::TOKEN)->assertRedirect('/playlists/' . self::ROAD);

        self::assertSame(2, $this->rows('playlist_members'), 'joining twice is joining once');
        $this->app->http()->get('/playlists/' . self::ROAD)->assertOk();
    }

    public function testSomeoneAlreadyInGoesStraightToThePlaylist(): void
    {
        $this->app->login('owner');
        $this->app->http()->get('/invite/' . self::TOKEN)->assertRedirect('/playlists/' . self::ROAD);
        $this->app->http()->post('/invite/' . self::TOKEN)->assertRedirect('/playlists/' . self::ROAD);
        self::assertSame(1, $this->rows('playlist_members'), 'the owner is never a member');

        $this->app->http()->post('/logout');
        $this->app->login('member');
        $this->app->http()->get('/invite/' . self::TOKEN)->assertRedirect('/playlists/' . self::ROAD);
    }

    public function testADeadLinkSaysSo(): void
    {
        $this->app->login('stranger');

        $this->app->http()->get('/invite/' . md5('old'))->assertStatus(404)->assertSee('This invitation has ended');
        $this->app->http()->get('/invite/junk')->assertStatus(404)->assertSee('This invitation has ended');
        $this->app->http()->post('/invite/' . md5('old'))->assertStatus(404);
        self::assertSame(1, $this->rows('playlist_members'));
    }

    public function testAGuestWithAnInviteComesBackToItAfterSigningIn(): void
    {
        $this->app->http()->get('/invite/' . self::TOKEN)->assertRedirect('/login');

        $this->app->login('stranger')->assertRedirect('/invite/' . self::TOKEN);

        $this->app->http()->post('/logout');
        $this->app->login('stranger')->assertRedirect('/home');
    }

    public function testLikedListsTheListenersLikes(): void
    {
        $rows = new LibraryRows($this->app->pdo());
        $rows->like(3, $this->owner, '2026-01-02 00:00:00');
        $rows->like(1, $this->owner, '2026-01-03 00:00:00');
        $rows->like(2, $this->member, '2026-01-03 00:00:00');
        $this->app->login('owner');

        $this->app->http()->get('/playlists/liked')->assertOk()
            ->assertSee('2 tracks')
            ->assertSeeInOrder(['Opener', 'Closer'])
            ->assertDontSee('Middle');
    }

    public function testLikedComesInBatchesFromTheListItWasDrawnWith(): void
    {
        $rows = new LibraryRows($this->app->pdo());
        $total = PlaylistController::BATCH + 30;

        for ($id = 10; $id < 10 + $total; $id++) {
            $rows->track($id, 1, 1, "Song {$id}", $id);
            $rows->like($id, $this->owner, sprintf('2026-02-01 00:%02d:%02d', intdiv($id, 60), $id % 60));
        }

        $this->app->login('owner');
        $page = $this->app->http()->get('/playlists/liked')->assertOk()->assertSee("{$total} tracks")->body();

        self::assertSame(PlaylistController::BATCH, substr_count($page, '<li class="lib-track">'));
        self::assertSame(1, preg_match('#hx-get="(/playlists/liked/more/([0-9a-f]{20})\?from=(\d+))"#', $page, $more));
        self::assertSame((string) PlaylistController::BATCH, $more[3]);
        self::assertStringContainsString('id="tracks-more"', $page);

        // A like since the page was drawn does not shift the batch.
        $rows->like(1, $this->owner, '2026-03-01 00:00:00');

        $batch = $this->app->http()->get(html_entity_decode($more[1]))->assertOk()->body();

        self::assertSame(30, substr_count($batch, '<li class="lib-track">'));
        self::assertStringNotContainsString('<ol', $batch);
        self::assertStringNotContainsString('tracks-more', $batch);
        self::assertStringContainsString('data-play="/player/play/list/' . $more[2] . '" data-index="' . PlaylistController::BATCH . '"', $batch);
        self::assertStringContainsString('Song 10<', $batch);
        self::assertStringNotContainsString('Opener', $batch);

        $this->app->http()->get('/playlists/liked/more/' . str_repeat('a', 20))->assertStatus(404);
        $this->app->http()->get('/playlists/liked/more/junk')->assertStatus(404);
    }

    public function testAnotherListsTokenIsNotABatchOfLiked(): void
    {
        $this->app->login('owner');
        $page = $this->app->http()->get('/playlists/' . self::ROAD)->assertOk()->body();

        self::assertSame(1, preg_match('#/player/play/list/([0-9a-f]{20})#', $page, $token));
        $this->app->http()->get('/playlists/liked/more/' . $token[1])->assertStatus(404);
    }

    public function testAPlaylistComesInBatchesToThoseWhoCanSeeIt(): void
    {
        $rows = new LibraryRows($this->app->pdo());
        $insert = $this->app->pdo()->prepare('INSERT INTO playlist_tracks (playlist_id, track_id) VALUES (1, ?)');

        for ($id = 10; $id < 10 + PlaylistController::BATCH; $id++) {
            $rows->track($id, 1, 1, "Song {$id}", $id);
            $insert->execute([$id]);
        }

        $total = PlaylistController::BATCH + 2;
        $this->app->login('member');
        $page = $this->app->http()->get('/playlists/' . self::ROAD)->assertOk()
            ->assertSee("{$total} tracks")
            ->assertSee('5 h 6 min')
            ->body();

        self::assertSame(PlaylistController::BATCH, substr_count($page, '<li class="lib-track">'));
        self::assertSame(1, preg_match('#hx-get="(/playlists/' . self::ROAD . '/more/([0-9a-f]{20})\?from=(\d+))"#', $page, $more));

        $batch = $this->app->http()->get(html_entity_decode($more[1]))->assertOk()->body();

        self::assertSame(2, substr_count($batch, '<li class="lib-track">'));
        self::assertStringContainsString('data-index="' . PlaylistController::BATCH . '"', $batch);
        self::assertStringContainsString('action="/playlists/' . self::ROAD . '/remove"', $batch);
        self::assertStringNotContainsString('tracks-more', $batch);

        // The listing is the member's, but the playlist no longer is.
        $this->app->pdo()->prepare('DELETE FROM playlist_members WHERE user_id = ?')->execute([$this->member]);
        $this->app->http()->get(html_entity_decode($more[1]))->assertStatus(404);
    }

    public function testLikedsTokenIsNotABatchOfAPlaylist(): void
    {
        (new LibraryRows($this->app->pdo()))->like(1, $this->owner, '2026-01-02 00:00:00');
        $this->app->login('owner');
        $page = $this->app->http()->get('/playlists/liked')->assertOk()->body();

        self::assertSame(1, preg_match('#/player/play/list/([0-9a-f]{20})#', $page, $token));
        $this->app->http()->get('/playlists/' . self::ROAD . '/more/' . $token[1])->assertStatus(404);
        $this->app->http()->get('/playlists/' . self::PRIVATE . '/more/' . $token[1])->assertStatus(404);
    }

    /**
     * The helpers below read the database, which the requests between two
     * calls change: impure, so PHPStan does not take a second call's answer
     * as already known.
     *
     * @phpstan-impure
     * @return list<int>
     */
    private function trackIds(int $playlist): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['track_id'],
            $this->app->db()->select('SELECT track_id FROM playlist_tracks WHERE playlist_id = ? ORDER BY id', [$playlist]),
        );
    }

    /** @phpstan-impure */
    private function nameOf(int $playlist): string
    {
        return (string) $this->app->db()->selectOne('SELECT name FROM playlists WHERE id = ?', [$playlist])['name'];
    }

    /** @phpstan-impure */
    private function token(int $playlist): ?string
    {
        $token = $this->app->db()->selectOne('SELECT invite_token FROM playlists WHERE id = ?', [$playlist])['invite_token'];

        return $token === null ? null : (string) $token;
    }

    /** @phpstan-impure */
    private function rows(string $table): int
    {
        return (int) $this->app->db()->selectOne("SELECT COUNT(*) AS n FROM {$table}")['n'];
    }
}
