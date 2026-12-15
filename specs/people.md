# People: profiles, following, finding each other

Status: **building**, 2026-12-15. The first feature after the port, so
it is not a phase of `SPEC.md`.

## Why

Soprano has always been one household's library, and since Echo its home page
has shown what everyone else played ("others played"). There has never been a
place for a *person*: who they are, what they listen to, who they follow.
This adds one, and the follow graph that later features (a feed, a
friends' mix, "what X is playing now") can be built on.

## Decisions (2026-12-15, with William)

1. **Visible, with opt-out.** Every signed-in listener can open every
   profile. A switch under Settings › Player, *Show my listening on my
   profile*, is on by default; off, the profile keeps the name, avatar,
   follow counts and playlists the owner chose to show, and drops recently
   played, top artists and albums, and totals. Off also takes the
   listener out of home's "others played", so the switch means one thing
   everywhere. Signed-out visitors see nothing: every route here needs a
   sign-in.
2. **One-way following, no approval.** One tap follows, one unfollows.
   You cannot follow yourself.
3. **People in search, profiles at `/user/{username}`.** Singular, as
   `/album/…` and `/artist/…` are. Usernames are already
   `[A-Za-z0-9_]{3,64}` (MakeUserCommand, the admin form), so they are
   their own URL; a rename moves the profile, which is fine with four
   accounts and no outside links yet.
4. **The profile shows:** totals (plays, hours, likes, playlists, member
   since), recently played, top artists, top albums, the playlists the owner
   shows, follower and following counts, each a list of people.
5. **A playlist shows on its owner's profile only when they say so.** Today
   a playlist is seen by its owner and members only; nobody's playlists
   should turn visible because this shipped. A new `playlists.public` flag,
   off for every playlist that exists, is switched on the playlist's own
   page (*Show on my profile*). A public playlist can be opened and played
   by any listener, read-only: adding tracks, renaming, sharing stay the
   owner's and members'. A playlist stays public when its owner hides their
   listening: playlists are something they made, not their listening.

## Shape

| Piece | Where |
|---|---|
| `follows (follower_id, followed_id, created_at)`, PK on both, index on `followed_id` | migration; `TestSchema`; `AccountDeletion` deletes both sides |
| `playlists.public TINYINT NOT NULL DEFAULT 0` | migration; `TestSchema` |
| `FollowRepository`: `follow`, `unfollow`, `isFollowing`, `counts`, `followers`, `following` | `src/Repositories` |
| `UserRepository::search($query, $limit)` | username `LIKE`, as library search |
| `Profile` (`src/Listening`): a profile's numbers and lists, reusing Wrapped's queries through `Wrapped::profile()` (cached as `allTime()` is) | `src/Listening` |
| `share_listening` preference, read by `ListeningPrivacy` | `src/Listening`; Settings › Player |
| `ProfileController`: `GET /user/{username}`, `POST /user/{username}/follow`, `GET /user/{username}/followers`, `GET /user/{username}/following` | `src/Controllers` |
| People in `/search`, before artists | `SearchController`, `views/search/results.php` |
| "Your profile" in the account menu; "played by" names on home link to profiles | `views/layouts/app.php`, track partials |

A follow is a POST through the boost and the page is drawn again, as a
heart is.

## Not now

A feed of what followed people play; notifications on a new follower;
blocking; a profile's bio or banner; following from the admin. The follow
table is what each of those needs.

## Exit

- Integration tests for every route above, the opt-out (profile and
  home), public playlists (seen, played, not edited by a stranger), and
  account deletion taking the follows with it.
- `composer qa` passes.
