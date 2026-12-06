<?php /** @var \App\View\Template $this */ ?>
<?php /** @var int $seed */ ?>
<?php /** @var list<array<string, mixed>> $tracks */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Random · Soprano<?php $this->stop() ?>
<?php $here = "/playlists/random?seed={$seed}" ?>

<header class="lib-head">
    <div class="lib-cover lib-cover-lg lib-cover-none" aria-hidden="true"><i class="bi bi-dice-6-fill"></i></div>
    <div class="lib-head-text">
        <p class="lib-kind"><a href="/playlists">Playlist</a></p>
        <h1 class="lib-title">Random</h1>
        <p class="lib-meta"><?= count($tracks) ?> <?= count($tracks) === 1 ? 'track' : 'tracks' ?> from the whole library</p>
        <div class="lib-actions"><a class="btn btn-sm btn-outline-secondary" href="/playlists/random"><i class="bi bi-shuffle" aria-hidden="true"></i> Shuffle again</a></div>
    </div>
</header>
<?php if ($tracks === []): ?>
<p class="lib-empty">The library is empty.</p>
<?php else: ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => $here, 'showAlbum' => true, 'source' => 'random']) ?>
<?php endif ?>
