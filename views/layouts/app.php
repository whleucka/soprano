<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\View\Avatars $avatars */ ?>
<?php /** @var \App\View\ThemeResolver $theme */ ?>
<?php $this->extends('layouts/base') ?>
<?php $user = $avatars->user() ?>
<?php /* The listener wears the palette chosen under Settings › Appearance,
   as the admin does. */ ?>
<?php $this->start('theme') ?><?= $theme->current() ?><?php $this->stop() ?>
<?php /** @var \App\View\Sidebar $sidebar */ ?>
<?php $this->start('meta') ?>
<script nonce="<?= $this->e($this->cspNonce()) ?>" src="<?= $this->e($this->asset('/js/shell.js')) ?>" defer></script>
<link rel="stylesheet" href="<?= $this->e($this->asset('/css/player.css')) ?>" />
<?php /* Each player theme is scoped to its name, as the palettes are: the
   shell's data-player-theme picks one. Echo is the first, and the default;
   Settings › Player is where a listener will choose (specs/p6-frontend.md). */ ?>
<?php foreach (glob(dirname(__DIR__, 2) . '/public/css/player-themes/*.css') ?: [] as $file): ?>
<link rel="stylesheet" href="<?= $this->e($this->asset('/css/player-themes/' . basename($file))) ?>" />
<?php endforeach ?>
<?php $this->stop() ?>
<?php /* The listener's shell. A link or form inside #view is boosted: htmx
   fetches the whole page, takes its #view, and swaps only that, with the
   title and the address, so the player below keeps playing. Back and forward
   fetch the page again and take its #view the same way (hx-history-elt);
   htmx 4 keeps no copy of old pages. Without JavaScript, or when a swap is
   refused (shell.js), each is an ordinary page load.

   The boost and its nonce sit on #shell, which is never swapped, so every
   page that arrives in #view inherits this page's nonce: hx-csp refuses an
   element whose nonce does not reach it, and a boosted link has none of its
   own. (Written on #view itself, the nonce would come in with each swap, and
   hx-csp does not rewrite an hx-nonce:inherited in a fragment.) */ ?>
<?php /* The listener's shell: a sidebar, the search
   across the top, the page in a panel, and the player along the foot.

   A link or form inside #view is boosted: htmx fetches the whole page, takes
   its #view, and swaps only that, with the title and the address, so the
   player keeps playing. Back and forward fetch the page again and take its
   #view the same way (hx-history-elt); htmx 4 keeps no copy of old pages.
   Without JavaScript, or when a swap is refused (shell.js), each is an
   ordinary page load. The sidebar and the top bar are in #view, so each page
   draws them fresh: the playlists are current and the page's link is marked.

   The boost, its nonce and the loading bar sit on #shell, which is never
   swapped, so every page that arrives in #view inherits this page's nonce:
   hx-csp refuses an element whose nonce does not reach it, and a boosted link
   has none of its own. (Written on #view itself, the nonce would come in with
   each swap, and hx-csp does not rewrite an hx-nonce:inherited in a fragment.)
   The player bar is in #shell too, outside #view, so its links are boosted
   and following one does not stop the music. */ ?>
<div id="shell" hx-nonce:inherited="<?= $this->e($this->cspNonce()) ?>" hx-boost:inherited="swap:outerSync select:#view target:#view" hx-indicator:inherited="#loading" class="ls" data-player-theme="echo">
<div id="view" hx-history-elt hx-nonce="<?= $this->e($this->cspNonce()) ?>" class="ls-view">
<aside class="ls-side" aria-label="Library">
    <a class="ls-brand" href="/home"><i class="bi bi-music-note-beamed" aria-hidden="true"></i> Soprano</a>
    <nav aria-label="Main">
        <ul class="ls-links">
            <li><a class="ls-link" href="/home"><i class="bi bi-house" aria-hidden="true"></i> <span>Home</span></a></li>
            <li><a class="ls-link" href="/search"><i class="bi bi-search" aria-hidden="true"></i> <span>Search</span></a></li>
            <li><a class="ls-link" href="/radio"><i class="bi bi-broadcast" aria-hidden="true"></i> <span>Radio</span></a></li>
            <li><a class="ls-link" href="/podcasts"><i class="bi bi-mic" aria-hidden="true"></i> <span>Podcasts</span></a></li>
        </ul>
    </nav>
    <?php if ($user !== null): ?>
    <ul class="ls-links" aria-label="Playlists">
        <li><a class="ls-link" href="/playlists"><i class="bi bi-plus-circle" aria-hidden="true"></i> <span>New playlist</span></a></li>
        <li><a class="ls-link" href="/playlists/liked"><i class="bi bi-heart-fill" aria-hidden="true"></i> <span>Liked</span></a></li>
        <li><a class="ls-link" href="/playlists/random"><i class="bi bi-dice-5" aria-hidden="true"></i> <span>Random</span></a></li>
        <?php foreach ($sidebar->playlists() as $playlist): ?>
        <li><a class="ls-link" href="/playlists/<?= $this->e($playlist['hash']) ?>"><i class="bi <?= $playlist['shared'] ? 'bi-people' : 'bi-music-note-list' ?>" aria-hidden="true"></i> <span><?= $this->e($playlist['name']) ?></span></a></li>
        <?php endforeach ?>
    </ul>
    <?php endif ?>
</aside>
<header class="ls-top">
    <form class="ls-search" action="/search" method="get" role="search">
        <i class="bi bi-search" aria-hidden="true"></i>
        <input type="search" name="q" placeholder="What do you want to play?" aria-label="Search" aria-keyshortcuts="/" title="Search (/)" autocomplete="off">
    </form>
    <?php if ($user !== null): ?>
    <div class="dropdown">
        <button class="ls-icon-btn" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="<?= $this->e($user->username) ?>">
            <?php if ($avatars->current() !== null): ?>
            <img class="ls-avatar" src="<?= $this->e($avatars->current()) ?>" alt="">
            <?php else: ?>
            <i class="bi bi-person-circle" aria-hidden="true"></i>
            <?php endif ?>
            <span class="visually-hidden"><?= $this->e($user->username) ?></span>
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
            <li><h6 class="dropdown-header"><?= $this->e($user->username) ?></h6></li>
            <li><a class="dropdown-item" href="/user/<?= $this->e($user->username) ?>">Your profile</a></li>
            <?php /* The admin is another layout, with no #view to swap. It is
               the way in for an admin too: the backend shows each person
               what their role allows, so this menu need not ask. */ ?>
            <li><a class="dropdown-item" href="/admin/settings" hx-boost="false" hx-nonce="<?= $this->e($this->cspNonce()) ?>">Settings</a></li>
            <li class="ls-keys-item"><button class="dropdown-item" type="button" data-shortcuts>Keyboard shortcuts <kbd>?</kbd></button></li>
            <li><hr class="dropdown-divider"></li>
            <li>
                <form method="post" action="/logout" hx-boost="false" hx-nonce="<?= $this->e($this->cspNonce()) ?>">
                    <?= $this->csrf() ?>
                    <button class="dropdown-item" type="submit">Sign out</button>
                </form>
            </li>
        </ul>
    </div>
    <?php endif ?>
</header>
<main class="ls-main">
    <?= $this->section('content') ?>
    <?php /* Back to the top of a long page. Last in the panel and sticky to
       its foot, so it stays in sight over the page as it scrolls: in the
       panel past a phone, over the tabs and the bar on one (player.css).
       shell.js shows it once the page has scrolled a screen. */ ?>
    <div class="ls-to-top">
        <button class="ls-to-top-btn" type="button" data-to-top title="Back to top"><i class="bi bi-arrow-up" aria-hidden="true"></i><span class="visually-hidden">Back to top</span></button>
    </div>
</main>
<?php /* A phone's navigation: the sidebar does not fit. */ ?>
<nav class="ls-tabs-nav" aria-label="Sections">
    <ul class="ls-tabs">
        <li><a href="/home"><i class="bi bi-house" aria-hidden="true"></i> Home</a></li>
        <li><a href="/search"><i class="bi bi-search" aria-hidden="true"></i> Search</a></li>
        <li><a href="/playlists"><i class="bi bi-music-note-list" aria-hidden="true"></i> Playlists</a></li>
        <li><a href="/radio"><i class="bi bi-broadcast" aria-hidden="true"></i> Radio</a></li>
        <li><a href="/podcasts"><i class="bi bi-mic" aria-hidden="true"></i> Podcasts</a></li>
        <li><a href="/queue"><i class="bi bi-list-ol" aria-hidden="true"></i> Queue</a></li>
    </ul>
</nav>
</div>
<?php if ($user !== null): ?>
<?php /* The player's keyboard shortcuts, opened with ? or from the account
   menu (player.js). Keep in step with SHORTCUTS in public/js/player/logic.js. */ ?>
<?php $keys = [
    'Play or pause' => ['Space', 'K'],
    'Next / previous track' => ['N', 'P'],
    'Forward / back 10 seconds' => ['→', '←'],
    'Volume up / down' => ['↑', '↓'],
    'Mute' => ['M'],
    'Like what is playing' => ['L'],
    'Shuffle / repeat' => ['S', 'R'],
    'The queue' => ['Q'],
    'Search' => ['/'],
    'Leave the search box' => ['Esc'],
    'These shortcuts' => ['?'],
] ?>
<dialog id="shortcuts" class="ls-keys" aria-labelledby="shortcuts-title">
    <div class="ls-keys-head">
        <h2 id="shortcuts-title">Keyboard shortcuts</h2>
        <form method="dialog"><button class="ls-keys-close" type="submit" title="Close (Esc)"><i class="bi bi-x-lg" aria-hidden="true"></i><span class="visually-hidden">Close</span></button></form>
    </div>
    <dl>
        <?php foreach ($keys as $does => $presses): ?>
        <div><dt><?= $this->e($does) ?></dt><dd><?php foreach ($presses as $press): ?><kbd><?= $this->e($press) ?></kbd><?php endforeach ?></dd></div>
        <?php endforeach ?>
    </dl>
    <p>Not while typing in a field.</p>
</dialog>
<?php /* The queue beside the page on a wide screen, outside #view so it
   stays open from page to page. Empty until shown: shell.js opens and closes
   it from the sidebar's Queue link, remembers which, and asks it to draw
   itself (soprano:panel) when it opens and after each change to the queue
   while it is open. A phone, and the queue page itself, go without it. */ ?>
<aside id="queue-panel" class="ls-queue" aria-label="Queue" hidden hx-get="/queue/panel" hx-trigger="soprano:panel" hx-swap="innerHTML" hx-nonce="<?= $this->e($this->cspNonce()) ?>"></aside>
<?php /* The player, outside #view so no page swap replaces it: its <audio>
   elements live as long as the page, driven by public/js/player/player.js
   from the JSON the /player routes answer. Hidden until something plays. The
   CSRF token rides here because the module posts with fetch and sendBeacon.
   The data-p and data-act names are what the module looks for; a player
   theme restyles them and leaves them be. Its links start at a real address,
   never '#': htmx boosts links once, when the page loads, and passes over a
   '#', so the player's later address would load a whole page and stop the
   music. */ ?>
<div id="player" class="ls-bar" hidden data-csrf="<?= $this->e($this->csrfToken()) ?>">
    <?php /* Two elements that take turns: the idle one buffers the next
       track, and a crossfade plays both. */ ?>
    <audio data-deck preload="auto"></audio>
    <audio data-deck preload="none"></audio>
    <?php /* Radio and podcasts: audio from other sites, which never goes
       through WebAudio (it would play silent there), so it has its own. */ ?>
    <audio data-remote preload="none"></audio>
    <?php /* A phone opens the bar to the whole screen (player.js): this closes it. */ ?>
    <button class="ls-bar-close" type="button" data-act="collapse" title="Close"><i class="bi bi-chevron-down" aria-hidden="true"></i><span class="visually-hidden">Close what is playing</span></button>
    <div class="ls-bar-now">
        <a class="ls-bar-art" data-p="album" href="/queue" tabindex="-1" aria-hidden="true"><img data-p="cover" alt="" width="64" height="64" hidden></a>
        <button class="ls-btn ls-btn-heart" type="button" data-act="like" aria-pressed="false" aria-keyshortcuts="L" title="Like (L)"><i class="bi bi-heart" aria-hidden="true"></i><span class="visually-hidden">Like</span></button>
        <div class="ls-bar-meta">
            <a class="ls-bar-title" data-p="title" href="/queue"></a>
            <a class="ls-bar-artist" data-p="artist" href="/queue"></a>
        </div>
    </div>
    <div class="ls-bar-controls">
        <button class="ls-btn ls-btn-quiet" type="button" data-act="shuffle" aria-pressed="false" aria-keyshortcuts="S" title="Shuffle (S)"><i class="bi bi-shuffle" aria-hidden="true"></i><span class="visually-hidden">Shuffle</span></button>
        <button class="ls-btn" type="button" data-act="prev" aria-keyshortcuts="P" title="Previous (P)"><i class="bi bi-skip-start-fill" aria-hidden="true"></i><span class="visually-hidden">Previous</span></button>
        <button class="ls-btn ls-btn-play" type="button" data-act="toggle" aria-keyshortcuts="Space K" title="Play (Space)"><i class="bi bi-play-fill" aria-hidden="true"></i><span class="visually-hidden" data-p="toggle-label">Play</span></button>
        <button class="ls-btn" type="button" data-act="next" aria-keyshortcuts="N" title="Next (N)"><i class="bi bi-skip-end-fill" aria-hidden="true"></i><span class="visually-hidden">Next</span></button>
        <button class="ls-btn ls-btn-quiet" type="button" data-act="repeat" aria-pressed="false" aria-keyshortcuts="R" title="Repeat off (R)"><i class="bi bi-repeat" aria-hidden="true"></i><span class="visually-hidden" data-p="repeat-label">Repeat off</span></button>
    </div>
    <div class="ls-bar-seek">
        <span class="ls-time" data-p="elapsed">0:00</span>
        <input class="ls-range ls-range-seek" type="range" data-p="seek" min="0" max="1000" step="1" value="0" aria-label="Seek">
        <span class="ls-time" data-p="length">0:00</span>
    </div>
    <div class="ls-bar-extras">
        <?php /* The queue: on a wide screen it opens and closes the panel beside
           the page (shell.js); narrower, it goes to the queue page. A phone has
           the Queue tab instead, and no extras. */ ?>
        <a class="ls-btn ls-btn-quiet ls-queue-toggle" href="/queue" data-queue-toggle aria-controls="queue-panel" aria-keyshortcuts="Q" title="Queue (Q)"><i class="bi bi-list-ol" aria-hidden="true"></i><span class="visually-hidden">Queue</span></a>
        <i class="bi bi-volume-up ls-time" aria-hidden="true"></i>
        <input class="ls-range ls-range-volume" type="range" data-p="volume" min="0" max="100" step="1" value="100" aria-label="Volume" aria-keyshortcuts="ArrowUp ArrowDown M" title="Volume (↑ ↓, M mutes)">
    </div>
    <?php /* The queue under the open view: the panel's, drawn when it opens. */ ?>
    <div class="ls-bar-queue" id="now-queue" hx-get="/queue/panel" hx-trigger="soprano:panel" hx-swap="innerHTML" hx-nonce="<?= $this->e($this->cspNonce()) ?>"></div>
</div>
<script nonce="<?= $this->e($this->cspNonce()) ?>" type="module" src="<?= $this->e($this->asset('/js/player/player.js')) ?>"></script>
<?php endif ?>
<?php /* Inside #shell, not before it: its rainbow is the player theme's
   --player-loading-* colours, which data-player-theme sets on #shell. Outside
   it they were undefined, the gradient fell to none and the bar never showed. */ ?>
<div id="loading" class="ls-loading" aria-hidden="true"></div>
</div>
