<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\View\Avatars $avatars */ ?>
<?php /** @var \App\View\ThemeResolver $theme */ ?>
<?php $this->extends('layouts/base') ?>
<?php $user = $avatars->user() ?>
<?php /* The listener wears the palette chosen under Settings › Appearance,
   as the admin does. */ ?>
<?php $this->start('theme') ?><?= $theme->current() ?><?php $this->stop() ?>
<?php $this->start('meta') ?>
<script nonce="<?= $this->e($this->cspNonce()) ?>" src="<?= $this->e($this->asset('/js/shell.js')) ?>" defer></script>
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
<div id="shell" hx-nonce:inherited="<?= $this->e($this->cspNonce()) ?>" hx-boost:inherited="swap:outerSync select:#view target:#view">
<div id="view" hx-history-elt hx-nonce="<?= $this->e($this->cspNonce()) ?>">
<nav class="navbar navbar-expand-md app-nav" aria-label="Main">
    <div class="container-xl">
        <a class="navbar-brand app-brand" href="/home">Soprano</a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#app-nav-links" aria-controls="app-nav-links" aria-expanded="false" aria-label="Menu">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="app-nav-links">
            <ul class="navbar-nav me-auto">
                <li class="nav-item"><a class="nav-link" href="/home">Home</a></li>
                <li class="nav-item"><a class="nav-link" href="/search">Search</a></li>
                <li class="nav-item"><a class="nav-link" href="/playlists">Playlists</a></li>
                <li class="nav-item"><a class="nav-link" href="/queue">Queue</a></li>
                <li class="nav-item"><a class="nav-link" href="/radio">Radio</a></li>
                <li class="nav-item"><a class="nav-link" href="/podcasts">Podcasts</a></li>
            </ul>
            <?php if ($user !== null): ?>
            <div class="dropdown">
                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="bi bi-person-circle" aria-hidden="true"></i> <?= $this->e($user->username) ?>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <?php /* The admin is another layout, with no #view to swap. */ ?>
                    <li><a class="dropdown-item" href="/admin/settings" hx-boost="false" hx-nonce="<?= $this->e($this->cspNonce()) ?>">Settings</a></li>
                    <?php if ($user->role === \App\Entities\Role::Admin): ?>
                    <li><a class="dropdown-item" href="/admin" hx-boost="false" hx-nonce="<?= $this->e($this->cspNonce()) ?>">Admin</a></li>
                    <?php endif ?>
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
        </div>
    </div>
</nav>
<div class="container-xl app-body">
    <?= $this->section('content') ?>
</div>
</div>
</div>
<?php if ($user !== null): ?>
<?php /* The player, outside #view so no page swap replaces it: its <audio>
   elements live as long as the page, driven by public/js/player/player.js from the
   JSON the /player routes answer. Hidden until something plays. The CSRF
   token rides here because the module posts with fetch and sendBeacon. */ ?>
<div id="player" class="player-bar" hidden data-csrf="<?= $this->e($this->csrfToken()) ?>">
    <?php /* Two elements that take turns: the idle one buffers the next
       track, and a crossfade plays both (P6c). */ ?>
    <audio data-deck preload="auto"></audio>
    <audio data-deck preload="none"></audio>
    <?php /* Radio and podcasts: audio from other sites, which never goes
       through WebAudio (it would play silent there), so it has its own. */ ?>
    <audio data-remote preload="none"></audio>
    <div class="container-xl player-inner">
        <a class="player-art" data-p="album" href="#" tabindex="-1" aria-hidden="true"><img data-p="cover" alt="" width="48" height="48" hidden></a>
        <div class="player-meta">
            <a class="player-title" data-p="title" href="#"></a>
            <a class="player-artist" data-p="artist" href="#"></a>
        </div>
        <div class="player-controls">
            <button class="btn btn-link player-btn" type="button" data-act="prev" title="Previous"><i class="bi bi-skip-start-fill" aria-hidden="true"></i><span class="visually-hidden">Previous</span></button>
            <button class="btn btn-link player-btn player-toggle" type="button" data-act="toggle" title="Play"><i class="bi bi-play-circle-fill" aria-hidden="true"></i><span class="visually-hidden" data-p="toggle-label">Play</span></button>
            <button class="btn btn-link player-btn" type="button" data-act="next" title="Next"><i class="bi bi-skip-end-fill" aria-hidden="true"></i><span class="visually-hidden">Next</span></button>
        </div>
        <div class="player-seek">
            <span class="player-time" data-p="elapsed">0:00</span>
            <input class="form-range" type="range" data-p="seek" min="0" max="1000" step="1" value="0" aria-label="Seek">
            <span class="player-time" data-p="length">0:00</span>
        </div>
        <button class="btn btn-link player-btn" type="button" data-act="like" aria-pressed="false" title="Like"><i class="bi bi-heart" aria-hidden="true"></i><span class="visually-hidden">Like</span></button>
        <input class="form-range player-volume" type="range" data-p="volume" min="0" max="100" step="1" value="100" aria-label="Volume">
    </div>
</div>
<script nonce="<?= $this->e($this->cspNonce()) ?>" type="module" src="<?= $this->e($this->asset('/js/player/player.js')) ?>"></script>
<?php endif ?>
