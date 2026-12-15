<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\CurrentUser;
use App\Entities\User;
use App\Listening\Wrapped;
use App\Player\PlayerSettings;
use App\Repositories\FollowRepository;
use App\Repositories\ListeningRepository;
use App\Repositories\PlaylistRepository;
use App\Repositories\TrackRepository;
use App\Repositories\UserRepository;
use App\View\Avatars;
use App\View\People;
use DateTimeImmutable;
use DateTimeZone;
use Hydra\Admin\Contracts\TimezoneInterface;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Attributes\RouteGroup;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\ParsedBody;
use Hydra\Http\Responder;
use Hydra\View\Contracts\ViewInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * A listener's profile, and following them (specs/people.md).
 *
 * Anyone signed in may open anyone's profile. What they played, and the
 * numbers and top lists made from it, show unless the listener turned
 * "Show my listening on my profile" off; their own profile shows them
 * everything, and says what others see. The playlists on it are the ones
 * they chose to show, whatever that switch says.
 */
#[RouteGroup(middleware: [AuthenticateMiddleware::class])]
final class ProfileController extends Controller
{
    /** Recently played: the last month, as many as a page shows before it is a chore. */
    public const RECENT = 20;

    public const RECENT_SINCE = '-30 days';

    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly UserRepository $users,
        private readonly FollowRepository $follows,
        private readonly ListeningRepository $listening,
        private readonly TrackRepository $tracks,
        private readonly PlaylistRepository $playlists,
        private readonly PlayerSettings $settings,
        private readonly Wrapped $wrapped,
        private readonly Avatars $avatars,
        private readonly People $people,
        private readonly CurrentUser $currentUser,
        private readonly ClockInterface $clock,
        private readonly TimezoneInterface $timezone,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('/user/{username:[A-Za-z0-9_]{3,64}}')]
    public function show(string $username): Response
    {
        $user = $this->userOrFail($username);
        $me = $this->currentUser->id();
        $shares = $this->settings->sharesListening($user->id);
        // The owner always sees their own; everyone else, only what is shared.
        $listening = $shares || $user->id === $me;
        $zone = $this->timezone->zone();

        return $this->render('people/profile', [
            'user' => $user,
            'avatar' => $this->avatars->of($user),
            'me' => $user->id === $me,
            'shares' => $shares,
            'following' => $this->follows->isFollowing($me, $user->id),
            'counts' => $this->follows->counts($user->id),
            'since' => (new DateTimeImmutable($user->createdAt, new DateTimeZone('UTC')))->setTimezone($zone)->format('F Y'),
            'playlists' => $this->playlists->publicOf($user->id),
            'listening' => $listening ? $this->listening($user, $me, $zone) : null,
        ]);
    }

    /** Follow, or stop: `follow` is "1" or "0", so a second click changes nothing. */
    #[Route('/user/{username:[A-Za-z0-9_]{3,64}}/follow', methods: ['POST'])]
    public function follow(Request $request, string $username): Response
    {
        $user = $this->userOrFail($username);
        $me = $this->currentUser->id();

        if (ParsedBody::fromRequest($request)->string('follow') === '1') {
            $this->follows->follow($me, $user->id);
        } else {
            $this->follows->unfollow($me, $user->id);
        }

        return $this->respond->back($request, "/user/{$user->username}");
    }

    #[Route('/user/{username:[A-Za-z0-9_]{3,64}}/followers')]
    public function followers(string $username): Response
    {
        $user = $this->userOrFail($username);

        return $this->people($user, 'Followers', $this->follows->followers($user->id));
    }

    #[Route('/user/{username:[A-Za-z0-9_]{3,64}}/following')]
    public function following(string $username): Response
    {
        $user = $this->userOrFail($username);

        return $this->people($user, 'Following', $this->follows->following($user->id));
    }

    /** @param list<int> $ids */
    private function people(User $user, string $heading, array $ids): Response
    {
        return $this->render('people/list', [
            'user' => $user,
            'heading' => $heading,
            'people' => $this->people->cards($this->users->byIds($ids), $this->currentUser->id()),
        ]);
    }

    /**
     * What the profile shows of their listening. The track rows are drawn
     * for the one looking: the hearts on them are the viewer's.
     *
     * @return array{recent: list<array<string, mixed>>, totals: array<string, mixed>, artists: list<array<string, mixed>>, albums: list<array<string, mixed>>}
     */
    private function listening(User $user, int $viewer, DateTimeZone $zone): array
    {
        $since = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->modify(self::RECENT_SINCE)->format('Y-m-d H:i:s');
        $profile = $this->wrapped->profile($user->id, $zone);

        return [
            'recent' => $this->tracks->rows($this->listening->recentlyPlayed($user->id, $since, self::RECENT), $viewer),
            'totals' => $profile['totals'],
            'artists' => $profile['artists'],
            'albums' => $profile['albums'],
        ];
    }

    private function userOrFail(string $username): User
    {
        return $this->users->byUsername($username) ?? throw new NotFoundException('There is nobody here by that name.');
    }
}
