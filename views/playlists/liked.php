<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array<string, mixed>> $tracks the first batch */ ?>
<?php /** @var int $count every like listed, not only this batch */ ?>
<?php /** @var string $playUrl */ ?>
<?php /** @var string|null $more */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Liked · Soprano<?php $this->stop() ?>

<header class="lib-head">
    <?= $this->partial('partials/library/cover', ['key' => null, 'size' => 'lg', 'icon' => 'bi-heart-fill']) ?>
    <div class="lib-head-text">
        <p class="lib-kind"><a href="/playlists">Playlist</a></p>
        <h1 class="lib-title">Liked</h1>
        <p class="lib-meta"><?= $this->e($count) ?> <?= $count === 1 ? 'track' : 'tracks' ?>, newest first</p>
    </div>
</header>
<?php if ($tracks === []): ?>
<p class="lib-empty">Nothing liked yet. A heart on any track, album or artist puts it here.</p>
<?php else: ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => '/playlists/liked', 'showAlbum' => true, 'source' => 'liked', 'playUrl' => $playUrl, 'more' => $more]) ?>
<?php endif ?>
