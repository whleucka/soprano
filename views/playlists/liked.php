<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array<string, mixed>> $tracks */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Liked · Soprano<?php $this->stop() ?>

<header class="lib-head">
    <div class="lib-cover lib-cover-lg lib-cover-none" aria-hidden="true"><i class="bi bi-heart-fill"></i></div>
    <div class="lib-head-text">
        <p class="lib-kind"><a href="/playlists">Playlist</a></p>
        <h1 class="lib-title">Liked</h1>
        <p class="lib-meta"><?= count($tracks) ?> <?= count($tracks) === 1 ? 'track' : 'tracks' ?>, newest first</p>
    </div>
</header>
<?php if ($tracks === []): ?>
<p class="lib-empty">Nothing liked yet. A heart on any track, album or artist puts it here.</p>
<?php else: ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => '/playlists/liked', 'showAlbum' => true, 'source' => 'liked']) ?>
<?php endif ?>
