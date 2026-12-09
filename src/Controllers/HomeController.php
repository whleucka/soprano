<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\CurrentUser;
use App\Listening\Wrapped;
use App\Mixes\ArtistRadio;
use App\Mixes\AutoPlaylists;
use App\Mixes\Stations;
use App\Podcasts\Podcasts;
use App\Repositories\ListeningRepository;
use App\Repositories\PlaylistRepository;
use App\Repositories\RadioRepository;
use App\Repositories\TrackRepository;
use Hydra\Admin\Contracts\TimezoneInterface;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\Responder;
use Hydra\Seo\SiteMeta;
use Hydra\View\Contracts\ViewInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * The front door, and a listener's home: the stations, the mixes made for
 * them, podcast episodes to carry on with, what was added, played and
 * liked, artist radio, favourite radio and liked podcasts.
 *
 * Echo loaded each home section as its own htmx fragment; here they are one
 * page, and a section with nothing in it is left out. Each section's heading
 * links to the whole of it (`/home/{section}`), where Echo used a "More"
 * search feed.
 */
final class HomeController extends Controller
{
    /** Where a listener lands after signing in, and where `/` sends them. */
    public const PATH = '/home';

    /** Rows per section on the home page, and on a section's own page. */
    public const ON_HOME = 10;

    /**
     * The sections that keep themselves current while home is open, and
     * what has them ask for themselves again (an hx-trigger): the player's
     * announcement (P6e), or a while gone by.
     */
    public const LIVE = [
        'recently-liked' => 'soprano:liked from:body',
        'recently-played' => 'soprano:played from:body',
        // Nobody else's player speaks to this page: it looks again now and
        // then instead, which is soon enough to see what the house is on.
        'others-played' => 'every 300s',
    ];

    public const IN_FULL = 200;

    /** @var array<string, string> slug => heading, in page order */
    public const SECTIONS = [
        'recently-added' => 'Recently added',
        'recently-played' => 'Recently played',
        'top-played-month' => 'Top this month',
        'recently-liked' => 'Recently liked',
        'top-played' => 'Top played',
        'rediscover' => 'Rediscover',
        'others-played' => 'Others are playing',
    ];

    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly ListeningRepository $listening,
        private readonly TrackRepository $tracks,
        private readonly CurrentUser $currentUser,
        private readonly ClockInterface $clock,
        private readonly SiteMeta $site,
        private readonly Stations $stations,
        private readonly ArtistRadio $artistRadio,
        private readonly PlaylistRepository $playlists,
        private readonly RadioRepository $radio,
        private readonly TimezoneInterface $timezone,
        private readonly Podcasts $podcasts,
    ) {
        parent::__construct($respond, $view);
    }

    /** A guest gets the front door; a listener goes home. */
    #[Route('/')]
    public function index(): Response
    {
        if ($this->currentUser->check()) {
            return $this->respond->redirect(self::PATH);
        }

        return $this->render('home', [
            // The one public page, so the one that asks to be indexed and
            // previewed; every page without a Meta is noindex (layouts/base).
            'meta' => $this->site->page('Home', 'Your music library, streamed to your browser.', '/'),
        ]);
    }

    #[Route('/home', middleware: [AuthenticateMiddleware::class])]
    public function home(): Response
    {
        $sections = [];

        foreach (array_keys(self::SECTIONS) as $slug) {
            $sections[$slug] = $this->section($slug, self::ON_HOME);
        }

        $user = $this->currentUser->id();
        $local = $this->clock->now()->setTimezone($this->timezone->zone());
        $hour = (int) $local->format('G');

        return $this->render('listening/home', [
            'sections' => $sections,
            'stations' => $this->stations->available($hour),
            // As mixes/cards draws them.
            'mixes' => array_map(static fn (array $mix): array => [
                'href' => "/playlists/{$mix['hash']}",
                'title' => $mix['name'],
                'meta' => "{$mix['tracks']} tracks",
                'cover' => $mix['cover'],
                'icon' => AutoPlaylists::SLOTS[$mix['slot']]['icon'] ?? 'bi-music-note-list',
            ], $this->playlists->generatedFor($user, array_keys(AutoPlaylists::SLOTS))),
            'seeds' => array_map(static fn (array $artist): array => [
                'href' => "/artist/{$artist['hash']}/radio",
                'title' => $artist['name'],
                'meta' => 'and artists like them',
                'cover' => $artist['image'],
                'icon' => 'bi-person',
            ], $this->artistRadio->seeds($user)),
            'radio' => array_map(static fn (array $station): array => [
                'href' => "/radio#station-{$station['hash']}",
                'title' => $station['name'],
                'meta' => $station['location'],
                'cover' => $station['cover'],
                'icon' => 'bi-broadcast-pin',
                'play' => ['url' => "/player/play/radio/{$station['hash']}", 'track' => $station['hash'], 'label' => "Listen to {$station['name']}"],
            ], $this->radio->liked($user, self::ON_HOME * 2)),
            'listening' => $this->podcasts->inProgress($user, self::ON_HOME),
            'wrapped' => Wrapped::isSeason($local) ? Wrapped::seasonYear($local) : null,
            'shows' => $this->podcasts->liked($user, self::ON_HOME * 2),
        ]);
    }

    /**
     * One section as home shows it, on its own: what a live section asks for
     * when the player announces a change (views/listening/home-section.php).
     */
    #[Route('/home/{section}/row', middleware: [AuthenticateMiddleware::class])]
    public function row(string $section): Response
    {
        if (!isset(self::SECTIONS[$section])) {
            throw new NotFoundException('There is no such section.');
        }

        return $this->render('listening/home-section', [
            'slug' => $section,
            'section' => $this->section($section, self::ON_HOME),
        ], layout: false);
    }

    #[Route('/home/{section}', middleware: [AuthenticateMiddleware::class])]
    public function full(string $section): Response
    {
        if (!isset(self::SECTIONS[$section])) {
            throw new NotFoundException('There is no such section.');
        }

        return $this->render('listening/section', [
            'slug' => $section,
            'heading' => self::SECTIONS[$section],
            'section' => $this->section($section, self::IN_FULL),
        ]);
    }

    /**
     * The skeleton's live-update box on its own, which refetches itself on
     * sse:demo; `./hydra broadcast:demo` checks the SSE stack with it. No page
     * shows it now: P6's live parts replace it, and then it goes.
     */
    #[Route('/stream/demo', middleware: [AuthenticateMiddleware::class])]
    public function demo(): Response
    {
        return $this->render('partials/stream-demo', ['at' => $this->clock->now()], layout: false);
    }

    /**
     * One section's rows: `albums` for recently added, otherwise `tracks`
     * (TrackRepository::rows()), with `plays` per track where it is counted
     * and `who` played it where it is everyone else's.
     *
     * @return array{albums?: list<array<string, mixed>>, tracks?: list<array<string, mixed>>, plays?: array<int, int>, who?: array<int, ?string>}
     */
    private function section(string $slug, int $limit): array
    {
        $user = $this->currentUser->id();
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $ago = static fn (string $modify): string => $now->modify($modify)->format('Y-m-d H:i:s');

        if ($slug === 'recently-added') {
            return ['albums' => $this->listening->recentlyAdded($limit)];
        }

        if ($slug === 'recently-played') {
            return ['tracks' => $this->tracks->rows($this->listening->recentlyPlayed($user, $ago('-1 week'), $limit), $user)];
        }

        if ($slug === 'others-played') {
            $played = $this->listening->othersPlayed($user, $ago('-1 week'), $limit);

            return [
                'tracks' => $this->tracks->rows(array_column($played, 'track_id'), $user),
                'who' => array_column($played, 'username', 'track_id'),
            ];
        }

        if ($slug === 'recently-liked') {
            return ['tracks' => $this->tracks->rows($this->listening->recentlyLiked($user, $limit), $user)];
        }

        $plays = match ($slug) {
            'top-played' => $this->listening->topPlayed($user, null, $limit),
            'top-played-month' => $this->listening->topPlayed($user, $ago('-1 month'), $limit),
            default => $this->listening->rediscover($user, $ago('-30 days'), $limit),
        };

        return ['tracks' => $this->tracks->rows(array_keys($plays), $user), 'plays' => $plays];
    }
}
