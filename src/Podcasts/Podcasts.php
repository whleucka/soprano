<?php

declare(strict_types=1);

namespace App\Podcasts;

use App\Library\Identity;
use App\Repositories\PodcastProgressRepository;
use App\Repositories\PodcastRepository;

/**
 * Podcasts as the pages show them: ListenNotes' answers shaped into shows
 * and episodes, each marked with what this listener has done (liked it, got
 * partway through), and every picture pointed at this site (Artwork).
 *
 * ListenNotes' descriptions are HTML; they are reduced to text here, and the
 * page escapes them like anything else.
 */
final readonly class Podcasts
{
    /** ListenNotes' free plan stops a search after this many results. */
    public const SEARCH_LIMIT = 30;

    public function __construct(
        private ListenNotes $api,
        private PodcastRepository $likes,
        private PodcastProgressRepository $progress,
        private Artwork $artwork,
    ) {}

    public function enabled(): bool
    {
        return $this->api->enabled();
    }

    /**
     * @return array{shows: list<array<string, mixed>>, next: ?int, total: int}
     *
     * @throws Unavailable
     */
    public function search(int $userId, string $q, int $offset): array
    {
        $data = $this->api->search($q, $offset);
        $shows = $this->shows(is_array($data['results'] ?? null) ? $data['results'] : [], $userId);
        $total = min((int) ($data['total'] ?? 0), self::SEARCH_LIMIT);
        $next = isset($data['next_offset']) ? (int) $data['next_offset'] : null;

        return ['shows' => $shows, 'next' => $next !== null && $next < $total && $shows !== [] ? $next : null, 'total' => $total];
    }

    /**
     * @return array{shows: list<array<string, mixed>>, next: ?int, genre: ?string}
     *
     * @throws Unavailable
     */
    public function best(int $userId, ?int $genre, int $page): array
    {
        $data = $this->api->best($page, $genre);
        $shows = $this->shows(is_array($data['podcasts'] ?? null) ? $data['podcasts'] : [], $userId);

        return [
            'shows' => $shows,
            'next' => !empty($data['has_next']) && isset($data['next_page_number']) ? (int) $data['next_page_number'] : null,
            'genre' => $genre !== null && is_string($data['name'] ?? null) ? $data['name'] : null,
        ];
    }

    /**
     * The top-level genres, by name.
     *
     * @return list<array{id: int, name: string}>
     *
     * @throws Unavailable
     */
    public function genres(): array
    {
        $genres = [];
        $data = $this->api->genres();

        foreach (is_array($data['genres'] ?? null) ? $data['genres'] : [] as $genre) {
            if (is_array($genre) && isset($genre['id'], $genre['name'])) {
                $genres[] = ['id' => (int) $genre['id'], 'name' => (string) $genre['name']];
            }
        }

        usort($genres, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $genres;
    }

    /**
     * A show, a page of its episodes, and where the next page starts.
     *
     * @return array{show: array<string, mixed>, episodes: list<array<string, mixed>>, next: ?int}|null
     *
     * @throws Unavailable
     */
    public function show(int $userId, string $hash, ?int $next): ?array
    {
        $data = $this->api->podcast($hash, $next);

        if ($data === null || !is_string($data['id'] ?? null)) {
            return null;
        }

        $show = self::podcast($data);
        $show['liked'] = isset($this->likes->likedAmong($userId, [$show['hash']])[$show['hash']]);
        $show['art'] = $this->artwork->url($show['image']);

        $episodes = [];

        foreach (is_array($data['episodes'] ?? null) ? $data['episodes'] : [] as $episode) {
            if (is_array($episode) && is_string($episode['id'] ?? null) && Identity::isHash($episode['id'])) {
                $episodes[] = self::episode($episode);
            }
        }

        $positions = $this->progress->positions($userId, array_column($episodes, 'id'));

        foreach ($episodes as &$episode) {
            $episode['art'] = $this->artwork->url($episode['image'] ?? $show['image']);
            $episode['progress'] = isset($positions[$episode['id']]) ? self::progress($positions[$episode['id']]['position_ms'], $positions[$episode['id']]['duration_sec'] ?? $episode['length_sec']) : null;
        }

        unset($episode);
        $cursor = isset($data['next_episode_pub_date']) ? (int) $data['next_episode_pub_date'] : null;

        return ['show' => $show, 'episodes' => $episodes, 'next' => $episodes === [] || $cursor === 0 ? null : $cursor];
    }

    /**
     * Likes the show or stops liking it. Unliking, or liking a show someone
     * already likes, needs nothing from ListenNotes.
     *
     * @return bool|null whether it is liked now; null: no such show
     *
     * @throws Unavailable
     */
    public function toggleLike(int $userId, string $hash): ?bool
    {
        if ($this->likes->snapshot($hash) !== null) {
            return $this->likes->toggleLike($userId, $hash, null);
        }

        $data = $this->api->podcast($hash);

        if ($data === null || ($data['id'] ?? null) !== $hash) {
            return null;
        }

        return $this->likes->toggleLike($userId, $hash, self::podcast($data));
    }

    /**
     * The listener's liked shows, with their pictures.
     *
     * @return list<array<string, mixed>>
     */
    public function liked(int $userId, int $limit = 100): array
    {
        return array_map(fn (array $show): array => $show + ['art' => $this->artwork->url($show['image'])], $this->likes->liked($userId, $limit));
    }

    /**
     * Shows kept here that match $query, as cards: search's podcasts,
     * which cost no ListenNotes request.
     *
     * @return list<array<string, mixed>>
     */
    public function known(int $userId, string $query, int $limit): array
    {
        $shows = $this->likes->search($query, $limit);
        $liked = $shows === [] ? [] : $this->likes->likedAmong($userId, array_column($shows, 'hash'));

        return array_map(fn (array $show): array => $show + [
            'art' => $this->artwork->url($show['image']),
            'liked' => isset($liked[$show['hash']]),
        ], $shows);
    }

    /**
     * Episodes the listener is partway through, the latest first.
     *
     * @return list<array<string, mixed>>
     */
    public function inProgress(int $userId, int $limit = 12): array
    {
        return array_map(fn (array $row): array => $row + [
            'art' => $this->artwork->url($row['image']),
            'progress' => self::progress($row['position_ms'], $row['duration_sec']),
        ], $this->progress->inProgress($userId, $limit));
    }

    /** The art path for a liked show or progress row, for the views that build their own cards. */
    /**
     * An episode ready to play, and where this listener left it (0: from
     * the start). Starting it puts it in Continue listening.
     *
     * @return array{episode: array{id: string, podcast_hash: string, podcast_title: string, title: string, image: ?string, duration_sec: ?int, audio: string}, resume_ms: int}|null
     *
     * @throws Unavailable
     */
    public function listen(int $userId, string $episodeId): ?array
    {
        return $this->begin($this->api->episode($episodeId), $userId);
    }

    /**
     * "Just listen": an episode ListenNotes picks at random.
     *
     * @return array{episode: array{id: string, podcast_hash: string, podcast_title: string, title: string, image: ?string, duration_sec: ?int, audio: string}, resume_ms: int}|null
     *
     * @throws Unavailable
     */
    public function surprise(int $userId): ?array
    {
        return $this->begin($this->api->justListen(), $userId);
    }

    /**
     * @param array<string, mixed>|null $data
     * @return array{episode: array{id: string, podcast_hash: string, podcast_title: string, title: string, image: ?string, duration_sec: ?int, audio: string}, resume_ms: int}|null
     */
    private function begin(?array $data, int $userId): ?array
    {
        $episode = $data === null ? null : self::listenable($data);

        return $episode === null ? null : ['episode' => $episode, 'resume_ms' => $this->progress->touch($userId, $episode)];
    }

    /**
     * An episode as the player needs it, from /episodes/{id} or /just_listen.
     * Null without an id, a show or audio to play.
     *
     * @param array<string, mixed> $e
     * @return array{id: string, podcast_hash: string, podcast_title: string, title: string, image: ?string, duration_sec: ?int, audio: string}|null
     */
    public static function listenable(array $e): ?array
    {
        $show = is_array($e['podcast'] ?? null) ? $e['podcast'] : [];
        $id = $e['id'] ?? null;
        $showId = $show['id'] ?? null;
        $audio = self::secure($e['audio'] ?? null);

        if (!is_string($id) || !Identity::isHash($id) || !is_string($showId) || !Identity::isHash($showId) || $audio === null) {
            return null;
        }

        $image = $e['thumbnail'] ?? $e['image'] ?? $show['thumbnail'] ?? $show['image'] ?? null;
        $length = (int) ($e['audio_length_sec'] ?? 0);

        return [
            'id' => $id,
            'podcast_hash' => $showId,
            'podcast_title' => self::text($show['title'] ?? $e['podcast_title'] ?? '') ?: 'Untitled',
            'title' => self::text($e['title'] ?? '') ?: 'Untitled episode',
            'image' => is_string($image) && $image !== '' ? $image : null,
            'duration_sec' => $length > 0 ? $length : null,
            'audio' => $audio,
        ];
    }

    /**
     * The audio address over HTTPS, or null. The CSP lets audio come from
     * any HTTPS host and no other scheme, and an http:// file on an HTTPS
     * page is blocked as mixed content anyway; feed hosts nearly all
     * answer both.
     */
    private static function secure(mixed $url): ?string
    {
        if (!is_string($url) || strlen($url) > 2048) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);

        if (!is_string($host) || $host === '' || !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $scheme === 'https' ? $url : 'https' . substr($url, strlen($scheme));
    }

    /**
     * How far through: a percentage and the minutes left, or null for no length to measure by.
     *
     * @return array{percent: int, left_min: int}|null
     */
    public static function progress(int $positionMs, ?int $durationSec): ?array
    {
        if ($durationSec === null || $durationSec <= 0) {
            return null;
        }

        $at = intdiv($positionMs, 1000);

        return [
            'percent' => min(100, (int) round($at / $durationSec * 100)),
            'left_min' => $durationSec > $at ? (int) ceil(($durationSec - $at) / 60) : 0,
        ];
    }

    /**
     * @param array<string, mixed> $r a show as ListenNotes gives it
     * @return array{hash: string, title: string, publisher: string, description: string, image: ?string, total_episodes: int, listennotes_url: ?string}
     */
    public static function podcast(array $r): array
    {
        $image = $r['thumbnail'] ?? $r['image'] ?? null;

        return [
            'hash' => (string) ($r['id'] ?? ''),
            'title' => self::text($r['title_original'] ?? $r['title'] ?? '') ?: 'Untitled',
            'publisher' => self::text($r['publisher_original'] ?? $r['publisher'] ?? ''),
            'description' => self::text($r['description_original'] ?? $r['description'] ?? ''),
            'image' => is_string($image) && $image !== '' ? $image : null,
            'total_episodes' => (int) ($r['total_episodes'] ?? 0),
            'listennotes_url' => is_string($r['listennotes_url'] ?? null) ? $r['listennotes_url'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $e an episode as ListenNotes gives it
     * @return array{id: string, title: string, description: string, image: ?string, length_sec: ?int, published: ?string}
     */
    public static function episode(array $e): array
    {
        $image = $e['thumbnail'] ?? $e['image'] ?? null;
        $length = (int) ($e['audio_length_sec'] ?? 0);
        $published = (int) ($e['pub_date_ms'] ?? 0);

        return [
            'id' => (string) $e['id'],
            'title' => self::text($e['title'] ?? '') ?: 'Untitled episode',
            'description' => self::text($e['description'] ?? ''),
            'image' => is_string($image) && $image !== '' ? $image : null,
            'length_sec' => $length > 0 ? $length : null,
            'published' => $published > 0 ? gmdate('M j, Y', intdiv($published, 1000)) : null,
        ];
    }

    /**
     * @param list<mixed> $results
     * @return list<array<string, mixed>>
     */
    private function shows(array $results, int $userId): array
    {
        $shows = [];

        foreach ($results as $r) {
            if (is_array($r) && is_string($r['id'] ?? null) && Identity::isHash($r['id'])) {
                $shows[] = self::podcast($r);
            }
        }

        $liked = $this->likes->likedAmong($userId, array_column($shows, 'hash'));

        return array_map(fn (array $show): array => $show + [
            'liked' => isset($liked[$show['hash']]),
            'art' => $this->artwork->url($show['image']),
        ], $shows);
    }

    /** HTML to one line of plain text: tags out, entities decoded, whitespace folded. */
    private static function text(mixed $html): string
    {
        if (!is_string($html)) {
            return '';
        }

        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
