<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\PodcastConfig;
use App\Podcasts\Artwork;
use App\Podcasts\ListenNotes;
use App\Tests\Support\FakeHttp;
use App\Tests\Support\TestApp;
use Hydra\HttpClient\Testing\FakeClient;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;

/**
 * Podcasts through the stack, with ListenNotes scripted by FakeClient: what
 * it is asked, what the pages make of its answers, what is cached, and what
 * the pages say when it cannot answer.
 */
#[CoversNothing]
final class PodcastFlowTest extends TestCase
{
    private const SHOW = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const EPISODE = 'cccccccccccccccccccccccccccccccc';

    private const EPISODE_TWO = 'dddddddddddddddddddddddddddddddd';

    private const ART = 'https://cdn-images-1.listennotes.com/podcasts/show.jpg';

    private TestApp $app;

    private int $listener;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->listener = $this->app->seed('listener');
    }

    public function test_without_a_key_podcast_search_is_off_and_asks_nobody(): void
    {
        $http = $this->listenNotes(null, []);
        $this->app->login('listener');

        $this->app->http()->get('/podcasts')->assertOk()->assertSee('Podcast search is off')->assertDontSee('Search podcasts');
        $this->app->http()->get('/podcasts/search?q=history')->assertStatus(503)->assertSee('Podcast search is off');
        $this->app->http()->get('/podcasts/' . self::SHOW)->assertStatus(503);
        $this->assertSame([], $http->sent());
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->app->http()->get('/podcasts')->assertRedirect('/login');
        $this->app->http()->get('/podcasts/search?q=x')->assertRedirect('/login');
    }

    public function test_a_search_asks_with_the_key_and_a_second_is_answered_from_the_cache(): void
    {
        $http = $this->listenNotes('test-key', [[200, (string) json_encode([
            'total' => 25,
            'next_offset' => 10,
            'results' => [
                self::show(self::SHOW, 'History &amp; Us', '<p>A <b>show</b></p>'),
                self::show(self::OTHER, 'Other Show'),
                ['id' => 'not-a-hash', 'title_original' => 'Broken'],
            ],
        ])]]);
        $this->like(self::OTHER, 'Other Show');
        $this->app->login('listener');

        $page = $this->app->http()->get('/podcasts/search?q=history')->assertOk()
            ->assertSeeInOrder(['History &amp; Us', 'Other Show', '(liked)'])
            ->assertDontSee('Broken')
            ->assertDontSee('cdn-images-1.listennotes.com')
            ->assertSee('/podcasts/art/')
            ->assertSee('/podcasts/search?q=history&amp;offset=10');
        $this->app->http()->get('/podcasts/search?q=history')->assertOk()->assertSee('Other Show');

        $this->assertCount(1, $http->sent(), 'the second search came from the cache');
        $request = $http->sent()[0];
        $this->assertSame('test-key', $request->getHeaderLine('X-ListenAPI-Key'));
        $this->assertStringStartsWith(ListenNotes::BASE . '/search?', (string) $request->getUri());
        parse_str($request->getUri()->getQuery(), $query);
        $this->assertSame(['q' => 'history', 'type' => 'podcast', 'offset' => '0', 'sort_by_date' => '0'], $query);
        $this->assertStringNotContainsString('test-key', $page->body());
    }

    public function test_the_free_plans_thirty_results_end_the_pages(): void
    {
        $this->listenNotes('test-key', [[200, (string) json_encode(['total' => 900, 'next_offset' => 30, 'results' => [self::show(self::SHOW, 'Last Page')]])]]);
        $this->app->login('listener');

        $this->app->http()->get('/podcasts/search?q=x&offset=20')->assertOk()->assertSee('Last Page')->assertDontSee('offset=30');
    }

    public function test_when_listennotes_cannot_answer_the_page_says_why(): void
    {
        $this->listenNotes('test-key', [[429, ''], [401, ''], null, [500, ''], [200, 'not json']]);
        $this->app->login('listener');

        $this->app->http()->get('/podcasts/search?q=a')->assertStatus(503)->assertSee('used up');
        $this->app->http()->get('/podcasts/search?q=b')->assertStatus(503)->assertSee('refused');
        $this->app->http()->get('/podcasts/search?q=c')->assertStatus(503)->assertSee('not answering');
        $this->app->http()->get('/podcasts/search?q=d')->assertStatus(503)->assertSee('not answering');
        $this->app->http()->get('/podcasts/search?q=e')->assertStatus(503)->assertSee('not answering');
    }

    public function test_an_empty_search_goes_back_to_the_podcasts_page(): void
    {
        $http = $this->listenNotes('test-key', []);
        $this->app->login('listener');

        $this->app->http()->get('/podcasts/search?q=%20')->assertRedirect('/podcasts');
        $this->assertSame([], $http->sent());
    }

    public function test_the_podcasts_page_lists_genres_and_best_of_by_genre(): void
    {
        $http = $this->listenNotes('test-key', [
            [200, (string) json_encode(['genres' => [['id' => 133, 'name' => 'Comedy'], ['id' => 125, 'name' => 'Arts']]])],
            [200, (string) json_encode(['name' => 'Comedy', 'has_next' => true, 'next_page_number' => 2, 'podcasts' => [self::show(self::SHOW, 'Funny Show')]])],
        ]);
        $this->app->login('listener');

        $this->app->http()->get('/podcasts')->assertOk()->assertSeeInOrder(['Arts', 'Comedy'])->assertSee('/podcasts/best?genre=133');
        $this->app->http()->get('/podcasts/best?genre=133')->assertOk()
            ->assertSee('Best Comedy podcasts')
            ->assertSee('Funny Show')
            ->assertSee('/podcasts/best?genre=133&amp;page=2');
        $this->assertStringContainsString('genre_id=133', (string) $http->sent()[1]->getUri());
    }

    public function test_a_show_lists_its_episodes_with_progress_and_pages_on(): void
    {
        $this->listenNotes('test-key', [[200, (string) json_encode(self::show(self::SHOW, 'History Show') + [
            'next_episode_pub_date' => 1_700_000_000_000,
            'episodes' => [
                ['id' => self::EPISODE, 'title' => 'Episode One', 'description' => '<p>All about <i>one</i></p>', 'audio_length_sec' => 3600, 'pub_date_ms' => 1_764_892_800_000],
                ['id' => self::EPISODE_TWO, 'title' => 'Episode Two', 'audio_length_sec' => 1200, 'pub_date_ms' => 1_764_806_400_000],
            ],
        ])]]);
        $this->progress(self::EPISODE, 1_800_000, 3600);
        $this->app->login('listener');

        $this->app->http()->get('/podcasts/' . self::SHOW)->assertOk()
            ->assertSee('History Show')
            ->assertSeeInOrder(['Episode One', 'Dec 5, 2025', '1 h 0 min', '30 min left', 'All about one', 'Episode Two', '20 min'])
            ->assertSee('/podcasts/' . self::SHOW . '?next=1700000000000');
    }

    public function test_a_show_that_is_not_there_is_not_found(): void
    {
        $this->listenNotes('test-key', [[404, '']]);
        $this->app->login('listener');

        $this->app->http()->get('/podcasts/' . self::SHOW)->assertStatus(404);
        $this->app->http()->get('/podcasts/not-a-show')->assertStatus(404);
    }

    public function test_liking_keeps_a_snapshot_and_unliking_needs_no_listennotes(): void
    {
        // The show, for the like; then the genres, for the podcasts page.
        $http = $this->listenNotes('test-key', [[200, (string) json_encode(self::show(self::SHOW, 'Kept Show'))], [200, '{"genres": []}']]);
        $this->app->login('listener');

        $this->app->http()->post('/podcasts/' . self::SHOW . '/like', ['back' => '/podcasts/' . self::SHOW])->assertRedirect('/podcasts/' . self::SHOW);
        $this->app->http()->get('/podcasts')->assertSee('Kept Show');
        $this->app->http()->get('/home')->assertSee('Your podcasts')->assertSee('Kept Show');

        $this->app->http()->post('/podcasts/' . self::SHOW . '/like', [], ['Accept' => 'application/json'])->assertOk()->assertSee('"liked":false');
        $this->assertCount(2, $http->sent(), 'the unlike asked nobody');
        $this->app->http()->get('/podcasts')->assertDontSee('Kept Show');
    }

    public function test_liking_a_show_listennotes_cannot_find_is_not_found(): void
    {
        $this->listenNotes('test-key', [[404, '']]);
        $this->app->login('listener');

        $this->app->http()->post('/podcasts/' . self::SHOW . '/like')->assertStatus(404);
        $this->assertSame(0, (int) $this->app->db()->selectOne('SELECT COUNT(*) AS n FROM podcasts')['n']);
    }

    public function test_a_liked_show_still_shows_when_listennotes_is_down(): void
    {
        $this->like(self::SHOW, 'Kept Show');
        $this->listenNotes('test-key', [[503, '']]);
        $this->app->login('listener');

        $this->app->http()->get('/podcasts/' . self::SHOW)->assertStatus(503)->assertSee('Kept Show')->assertSee('not answering')->assertSee('aria-pressed="true"', );
    }

    public function test_continue_listening_on_both_pages_and_dismissing(): void
    {
        $this->listenNotes(null, []);
        $this->progress(self::EPISODE, 600_000, 3600);
        $this->progress(self::EPISODE_TWO, 10_000, 3600);
        $this->app->login('listener');

        $this->app->http()->get('/podcasts')->assertSee('Continue listening')->assertSee('Episode ' . self::EPISODE)->assertSee('50 min left')->assertDontSee('Episode ' . self::EPISODE_TWO);
        $this->app->http()->get('/home')->assertSee('Continue listening')->assertSee('Episode ' . self::EPISODE);

        $this->app->http()->post('/podcasts/progress/' . self::EPISODE . '/dismiss', ['back' => '/home'])->assertRedirect('/home');
        $this->app->http()->get('/home')->assertDontSee('Continue listening');
        $this->app->http()->post('/podcasts/progress/' . self::EPISODE . '/dismiss', ['back' => 'https://evil.example'])->assertRedirect('/podcasts');
    }

    public function test_artwork_comes_through_this_site_and_only_for_a_signed_listennotes_address(): void
    {
        $http = $this->listenNotes('test-key', [[200, self::png()], [200, '<svg xmlns="http://www.w3.org/2000/svg"/>']]);
        $artwork = $this->app->get(Artwork::class);
        $path = (string) $artwork->url(self::ART);
        $this->app->login('listener');

        $this->app->http()->get($path)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->app->http()->get($path)->assertOk();
        $this->assertCount(1, $http->sent(), 'the second came from the cache');
        $this->assertSame(self::ART, (string) $http->sent()[0]->getUri());

        $this->app->http()->get((string) $artwork->url('https://cdn-images-1.listennotes.com/x.svg'))->assertStatus(404);
        $this->app->http()->get($path . 'x')->assertStatus(404);
        $this->app->http()->get('/podcasts/art/' . rtrim(strtr(base64_encode(str_repeat('0', 64) . '.https://evil.example/x.png'), '+/', '-_'), '='))->assertStatus(404);
        $this->assertNull($artwork->url('https://evil.example/x.png'));
        $this->assertNull($artwork->url('http://cdn-images-1.listennotes.com/x.png'));
        $this->assertNull($artwork->url('https://evil.example/listennotes.com/x.png'));
        $this->assertNull($artwork->url('https://listennotes.com.evil.example/x.png'));
        $this->assertNull($artwork->url('https://cdn-images-1.listennotes.com:8443/x.png'));
        $this->assertCount(2, $http->sent(), 'nothing unsigned or off ListenNotes was fetched');
    }

    /**
     * ListenNotes as the container sees it: this key (null for none) and these answers.
     *
     * @param list<array{int, string}|null> $script
     */
    private function listenNotes(?string $key, array $script): FakeClient
    {
        $http = FakeHttp::script($script);
        $this->app->container()->instance(PodcastConfig::class, new PodcastConfig($key));
        $this->app->container()->instance(ClientInterface::class, $http);

        return $http;
    }

    private function like(string $hash, string $title): void
    {
        $this->app->pdo()->prepare('INSERT INTO podcasts (hash, title, publisher, image) VALUES (?, ?, ?, ?)')->execute([$hash, $title, 'Publisher', self::ART]);
        $id = (int) $this->app->pdo()->lastInsertId();
        $this->app->pdo()->prepare('INSERT INTO podcast_likes (user_id, podcast_id) VALUES (?, ?)')->execute([$this->listener, $id]);
    }

    private function progress(string $episode, int $positionMs, int $durationSec): void
    {
        $this->app->pdo()->prepare('INSERT INTO podcast_progress (user_id, episode_id, podcast_hash, podcast_title, episode_title, duration_sec, position_ms) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->listener, $episode, self::SHOW, 'History Show', "Episode {$episode}", $durationSec, $positionMs]);
    }

    /** @return array<string, mixed> */
    private static function show(string $id, string $title, string $description = ''): array
    {
        return ['id' => $id, 'title_original' => $title, 'publisher_original' => 'Publisher', 'description_original' => $description, 'thumbnail' => self::ART, 'total_episodes' => 12];
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
