<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The album, artist and track pages, and their hearts, through the stack.
 *
 * The library: Artist One's two-disc album (disc 2 listed first in the
 * table, to prove the order), a compilation by Various Artists with one track
 * by Artist One and one by Guest, and a track by Artist One on Guest's own
 * album.
 */
#[CoversNothing]
final class LibraryFlowTest extends TestCase
{
    private TestApp $app;

    private int $listener;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $pdo = $this->app->pdo();

        $pdo->exec("INSERT INTO artists (id, hash, name, image) VALUES
            (1, '" . md5('one') . "', 'Artist One', NULL),
            (2, '" . md5('va') . "', 'Various Artists', NULL),
            (3, '" . md5('guest') . "', 'Guest', 'artists/guest.jpg')");
        $pdo->exec("INSERT INTO albums (id, hash, artist_id, title, year, cover) VALUES
            (1, '" . md5('double') . "', 1, 'Double', 2001, 'covers/double.jpg'),
            (2, '" . md5('comp') . "', 2, 'Comp', 2010, NULL),
            (3, '" . md5('guests') . "', 3, 'Guest''s Own', 1999, NULL)");

        $insert = $pdo->prepare("INSERT INTO tracks (id, hash, album_id, artist_id, path, file_size, file_mtime, mime_type, title, disc_number, track_number, length_ms)
            VALUES (?, ?, ?, ?, ?, 1, 1, 'audio/mpeg', ?, ?, ?, ?)");

        foreach ([
            [1, 1, 1, 'Second Disc Opener', 2, 1, 61_000],
            [2, 1, 1, 'First', 1, 1, 185_000],
            [3, 1, 1, 'Second', 1, 2, 200_000],
            [4, 2, 1, 'On The Comp', 1, 1, 100_000],
            [5, 2, 3, 'Guest On The Comp', 1, 2, 100_000],
            [6, 3, 1, 'Feature', 1, 1, 100_000],
            [7, 3, 3, 'Guest Alone', 1, 2, 100_000],
        ] as [$id, $album, $artist, $title, $disc, $number, $length]) {
            $insert->execute([$id, md5("track{$id}"), $album, $artist, "t{$id}.mp3", $title, $disc, $number, $length]);
        }

        $this->listener = $this->app->seed('listener');
        $this->app->login('listener');
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        yield 'album' => ['/album/' . md5('double')];
        yield 'artist' => ['/artist/' . md5('one')];
        yield 'track' => ['/track/' . md5('track1')];
    }

    #[DataProvider('pages')]
    public function test_a_guest_is_sent_to_sign_in(string $page): void
    {
        $this->app->http()->post('/logout');

        $this->app->http()->get($page)->assertRedirect('/login');
    }

    public function test_an_unknown_or_malformed_hash_is_a_404(): void
    {
        foreach (['album', 'artist', 'track'] as $kind) {
            $this->app->http()->get("/{$kind}/" . str_repeat('0', 32))->assertStatus(404);
            $this->app->http()->get("/{$kind}/not-a-hash")->assertStatus(404);
            $this->app->http()->post("/{$kind}/" . str_repeat('0', 32) . '/like')->assertStatus(404);
        }
    }

    public function test_an_album_lists_its_tracks_disc_by_disc(): void
    {
        $this->app->http()->get('/album/' . md5('double'))
            ->assertOk()
            ->assertSee('<title>Double · Soprano</title>')
            ->assertSee('href="/artist/' . md5('one') . '"')
            ->assertSee('2001')
            ->assertSee('3 tracks')
            ->assertSee('7 min')
            ->assertSee('/storage/covers/double.jpg')
            ->assertSeeInOrder(['Disc 1', 'First', '3:05', 'Second', 'Disc 2', 'Second Disc Opener', '1:01']);
    }

    public function test_a_compilation_names_who_performs_each_track(): void
    {
        $this->app->http()->get('/album/' . md5('comp'))
            ->assertOk()
            ->assertSeeInOrder(['On The Comp', 'Artist One', 'Guest On The Comp', 'Guest'])
            ->assertDontSee('Disc 1')
            // No cover: the drawn square, labelled.
            ->assertSee('aria-label="Cover of Comp"');
    }

    public function test_an_artist_shows_their_albums_then_the_ones_they_appear_on(): void
    {
        $this->app->http()->get('/artist/' . md5('one'))
            ->assertOk()
            ->assertSee('3 albums')
            ->assertSee('5 tracks')
            ->assertSeeInOrder(['Albums', 'Double', 'Appears on', 'Comp', 'Various Artists', 'Guest&#039;s Own', 'Guest'])
            ->assertDontSee('Most played');
    }

    public function test_most_played_counts_finished_plays_and_not_skips(): void
    {
        $pdo = $this->app->pdo();
        $play = $pdo->prepare('INSERT INTO track_plays (track_id, user_id, ms_played, skipped) VALUES (?, ?, ?, ?)');

        foreach ([[2, 90_000, 0], [2, 90_000, 0], [3, 90_000, 0], [3, 10_000, 1], [3, 5_000, 1], [3, null, null], [7, 90_000, 0]] as [$track, $ms, $skipped]) {
            $play->execute([$track, $this->listener, $ms, $skipped]);
        }

        $this->app->http()->get('/artist/' . md5('one'))
            ->assertSee('Most played')
            ->assertSeeInOrder(['First', '2 plays', 'Second', '1 play'])
            ->assertDontSee('Guest Alone');
    }

    public function test_a_track_shows_its_lyrics_or_says_why_not(): void
    {
        $pdo = $this->app->pdo();
        $pdo->exec("INSERT INTO track_lyrics (track_id, plain, synced) VALUES (1, 'Line <one>' || char(10) || 'Line two', NULL)");
        $pdo->exec("INSERT INTO track_lyrics (track_id, plain, synced) VALUES (2, NULL, '[00:01.00] Only synced' || char(10) || '[00:02.50] words')");
        $pdo->exec('INSERT INTO track_lyrics (track_id, plain, synced) VALUES (3, NULL, NULL)');

        $this->app->http()->get('/track/' . md5('track1'))
            ->assertOk()
            ->assertSee('Line &lt;one&gt;<br />')
            ->assertSee('Double');
        $this->app->http()->get('/track/' . md5('track2'))->assertSee('Only synced<br />')->assertDontSee('[00:01.00]');
        $this->app->http()->get('/track/' . md5('track3'))->assertSee('None found.');
        $this->app->http()->get('/track/' . md5('track4'))->assertSee('Not looked up yet.');
    }

    public function test_a_track_heart_toggles_and_goes_back_where_it_was_clicked(): void
    {
        $album = '/album/' . md5('double');

        $this->app->http()->post('/track/' . md5('track2') . '/like', ['back' => $album])->assertRedirect($album);
        $this->assertSame([2], $this->liked());
        $this->app->http()->get($album)->assertSee('Unlike First');

        $this->app->http()->post('/track/' . md5('track2') . '/like', ['back' => $album])->assertRedirect($album);
        $this->assertSame([], $this->liked());
    }

    public function test_a_heart_never_sends_anyone_off_the_site(): void
    {
        $own = '/track/' . md5('track2');

        foreach (['https://evil.example/', '//evil.example', '/\\evil.example', "/x\r\nLocation: //evil", 'album'] as $back) {
            $this->app->http()->post("{$own}/like", ['back' => $back])->assertRedirect($own);
        }
    }

    public function test_asked_for_json_a_heart_answers_with_its_state(): void
    {
        $response = $this->app->http()->post('/track/' . md5('track2') . '/like', [], ['Accept' => 'application/json']);

        $response->assertOk();
        $this->assertSame(['liked' => true], json_decode($response->body(), true));
    }

    public function test_an_album_heart_fills_the_album_first_then_clears_it(): void
    {
        $this->app->pdo()->exec("INSERT INTO track_likes (user_id, track_id, created_at) VALUES ({$this->listener}, 2, '2020-01-01 00:00:00')");
        $album = '/album/' . md5('double');

        // Part-liked: not full, so the click likes the rest.
        $this->app->http()->get($album)->assertSee('Like Double');
        $this->app->http()->post("{$album}/like")->assertRedirect($album);
        $this->assertSame([1, 2, 3], $this->liked());
        $this->app->http()->get($album)->assertSee('Unlike Double');
        // The like that was there keeps when it was made.
        $this->assertSame('2020-01-01 00:00:00', $this->app->db()->selectOne('SELECT created_at FROM track_likes WHERE track_id = 2')['created_at'] ?? null);

        $this->app->http()->post("{$album}/like");
        $this->assertSame([], $this->liked());
    }

    public function test_an_artist_heart_likes_what_they_perform_and_not_what_they_curate(): void
    {
        $this->app->http()->post('/artist/' . md5('va') . '/like')->assertRedirect('/artist/' . md5('va'));
        $this->assertSame([], $this->liked(), 'Various Artists performs nothing');

        $this->app->http()->post('/artist/' . md5('one') . '/like');
        $this->assertSame([1, 2, 3, 4, 6], $this->liked());
    }

    public function test_one_listener_s_hearts_are_not_another_s(): void
    {
        $other = $this->app->seed('other');
        $this->app->pdo()->exec("INSERT INTO track_likes (user_id, track_id) VALUES ({$other}, 2)");

        $this->app->http()->get('/album/' . md5('double'))->assertSee('Like First')->assertDontSee('Unlike First');

        $this->app->http()->post('/album/' . md5('double') . '/like');
        $this->app->http()->post('/album/' . md5('double') . '/like');

        $this->assertSame([], $this->liked());
        $this->assertSame([2], $this->liked($other));
    }

    public function test_names_are_escaped(): void
    {
        $this->app->pdo()->exec("UPDATE albums SET title = '<script>alert(1)</script>' WHERE id = 1");

        $this->app->http()->get('/album/' . md5('double'))
            ->assertDontSee('<script>alert(1)</script>')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;');
    }

    /** @return list<int> */
    private function liked(?int $userId = null): array
    {
        $rows = $this->app->db()->select('SELECT track_id FROM track_likes WHERE user_id = ? ORDER BY track_id', [$userId ?? $this->listener]);

        return array_map(static fn (array $row): int => (int) $row['track_id'], $rows);
    }
}
