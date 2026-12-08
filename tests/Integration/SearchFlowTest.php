<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Library\SearchIndex;
use App\Tests\Support\LibraryRows;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** Search, browse by genre and decade, and the search text behind them. */
#[CoversNothing]
final class SearchFlowTest extends TestCase
{
    private TestApp $app;

    private LibraryRows $rows;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->rows = new LibraryRows($this->app->pdo());

        $this->rows->artist(1, 'Beyoncé');
        $this->rows->artist(2, 'AC/DC');
        $this->rows->artist(3, 'The Back Row');
        $this->rows->album(1, 1, 'Lemonade', 2016, 'R&B');
        $this->rows->album(2, 2, 'Back in Black', 1980, 'Rock');
        $this->rows->album(3, 3, 'Greatest Hits', 1985, 'Rock');
        $this->rows->album(4, 3, 'Untagged', null, '');
        $this->rows->track(1, 1, 1, 'Formation', 1);
        $this->rows->track(2, 2, 2, 'Hells Bells', 1);
        $this->rows->track(3, 2, 2, 'Back in Black', 6);
        $this->rows->track(4, 3, 3, 'Black', 1);
        $this->rows->track(5, 3, 3, 'Blackbird Back Home', 2);
        $this->rows->track(6, 4, 3, '100% Pure', 1);

        $this->app->seed('listener');
        $this->app->login('listener');
    }

    public function test_search_is_for_listeners(): void
    {
        $this->app->http()->post('/logout');

        $this->app->http()->get('/search?q=black')->assertRedirect('/login');
    }

    public function test_results_come_in_artists_albums_and_tracks(): void
    {
        $this->app->http()->get('/search?q=back')
            ->assertOk()
            ->assertSee('value="back"')
            ->assertSeeInOrder(['Artists', 'The Back Row', 'Albums', 'Back in Black', 'Tracks']);
    }

    public function test_a_result_plays_alone_and_only_play_plays_them_all(): void
    {
        // A tapped row goes into the queue as it is (Queue::playOne); the
        // Play button over the list is what replaces the queue with it.
        $this->app->http()->get('/search?q=formation')
            ->assertSee('data-play="/player/play/' . md5('track:Formation') . '" data-index="0" data-source="search"')
            ->assertSee('<button class="btn btn-primary btn-sm" type="button" data-play="/player/play/list/');
    }

    public function test_the_closest_match_comes_first(): void
    {
        // Equal, then starts with, then a word that starts with it, then contains.
        $this->app->http()->get('/search?q=black')
            ->assertSeeInOrder(['Tracks', '>Black<', '>Blackbird Back Home<', '>Back in Black<']);
    }

    public function test_a_band_s_name_finds_their_tracks(): void
    {
        $this->app->http()->get('/search?q=back+row')->assertSee('100% Pure')->assertSee('Blackbird Back Home');
    }

    #[RequiresPhpExtension('intl')]
    public function test_case_accents_and_punctuation_do_not_matter(): void
    {
        foreach (['beyonce', 'BEYONCÉ', 'Beyonce'] as $q) {
            $this->app->http()->get('/search?q=' . rawurlencode($q))->assertSee('href="/artist/' . md5('artist:Beyoncé') . '"');
        }

        foreach (['ac dc', 'AC-DC', 'acdc '] as $q) {
            $response = $this->app->http()->get('/search?q=' . rawurlencode($q));
            $q === 'acdc ' ? $response->assertSee('Nothing matches') : $response->assertSee('Hells Bells');
        }
    }

    public function test_like_wildcards_in_a_query_match_nothing_of_their_own(): void
    {
        $this->app->http()->get('/search?q=%25')->assertOk()->assertSee('Nothing matches');
        $this->app->http()->get('/search?q=_')->assertOk()->assertSee('Nothing matches');
        $this->app->http()->get('/search?q=100%25')->assertSee('100% Pure');
    }

    public function test_a_query_is_escaped_where_it_is_shown(): void
    {
        $this->app->http()->get('/search?q=' . rawurlencode('"><script>x</script>'))
            ->assertOk()
            ->assertDontSee('<script>x</script>')
            ->assertSee('&quot;&gt;&lt;script&gt;');
    }

    public function test_no_query_is_browse_by_genre_and_decade(): void
    {
        $this->app->http()->get('/search')
            ->assertOk()
            ->assertSeeInOrder(['Genres', 'Rock', '2 albums', 'R&amp;B', '1 album', 'Decades', '2010s', '1980s', '2 albums'])
            ->assertSee('href="/search/genre?genre=R%26B"')
            ->assertDontSee('Untagged');
    }

    public function test_a_genre_lists_its_tracks_artist_by_artist(): void
    {
        $this->app->http()->get('/search/genre?genre=Rock')
            ->assertOk()
            ->assertSee('<title>Rock · Soprano</title>')
            ->assertSeeInOrder(['Hells Bells', 'Back in Black', 'Black', 'Blackbird Back Home'])
            ->assertDontSee('Formation');

        $this->app->http()->get('/search/genre?genre=Polka')->assertStatus(404);
        $this->app->http()->get('/search/genre')->assertStatus(404);
    }

    public function test_a_decade_lists_its_tracks_oldest_first(): void
    {
        $this->app->http()->get('/search/decade?decade=1980')
            ->assertOk()
            ->assertSee('The 1980s')
            ->assertSeeInOrder(['Hells Bells', 'Black'])
            ->assertDontSee('Formation');

        foreach (['1985', '198', 'abc', '3000', '1970'] as $decade) {
            $this->app->http()->get("/search/decade?decade={$decade}")->assertStatus(404);
        }
    }

    public function test_rows_written_before_the_search_text_get_it_filled_in(): void
    {
        $pdo = $this->app->pdo();
        $pdo->exec('UPDATE tracks SET search_title = NULL');
        $pdo->exec('UPDATE albums SET search_title = NULL');
        $pdo->exec('UPDATE artists SET search_name = NULL');
        $this->app->http()->get('/search?q=lemonade')->assertSee('Nothing matches');

        $this->assertSame(6 + 4 + 3, $this->app->get(SearchIndex::class)->fill());
        $this->assertSame(0, $this->app->get(SearchIndex::class)->fill(), 'nothing left to fill');

        $this->app->http()->get('/search?q=lemonade')->assertSee('Lemonade');
    }

    #[RequiresPhpExtension('intl')]
    public function test_the_sync_writes_search_text_with_each_row(): void
    {
        $this->app->pdo()->exec('DELETE FROM tracks');
        $this->app->get(\App\Repositories\TrackRepository::class)->create(new \App\Entities\Track(
            hash: md5('new'),
            albumId: 1,
            artistId: 1,
            path: 'new.mp3',
            fileSize: 1,
            fileMtime: 1,
            mimeType: 'audio/mpeg',
            title: 'Crème Brûlée',
            discNumber: null,
            trackNumber: null,
            lengthMs: null,
            bitrate: null,
            genre: null,
            year: null,
            replaygainGain: null,
            replaygainPeak: null,
        ));

        $this->assertSame('creme brulee', $this->app->db()->selectOne('SELECT search_title FROM tracks')['search_title'] ?? null);
    }
}
