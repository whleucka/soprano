<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array{hash: string, name: string, owned: bool, owner: string, shared: bool, tracks: int, cover: ?string}> $playlists */ ?>
<?php /** @var int $liked how many tracks "Liked" holds */ ?>
<?php /** @var string|null $error */ ?>
<?php /** @var string $name */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Playlists · Soprano<?php $this->stop() ?>

<h1 class="lib-title">Playlists</h1>
<?= $this->partial('playlists/name-form', ['action' => '/playlists', 'button' => 'New playlist', 'name' => $name, 'error' => $error]) ?>

<ul class="lib-grid lib-section">
    <li>
        <a class="lib-card" href="/playlists/<?= \App\Controllers\PlaylistController::LIKED ?>">
            <div class="lib-cover lib-cover-sm lib-cover-none" aria-hidden="true"><i class="bi bi-heart-fill"></i></div>
            <span class="lib-card-title">Liked</span>
            <span class="lib-card-meta"><?= $liked ?> <?= $liked === 1 ? 'track' : 'tracks' ?></span>
        </a>
    </li>
    <li>
        <a class="lib-card" href="/playlists/<?= \App\Controllers\PlaylistController::RANDOM ?>">
            <div class="lib-cover lib-cover-sm lib-cover-none" aria-hidden="true"><i class="bi bi-dice-6-fill"></i></div>
            <span class="lib-card-title">Random</span>
            <span class="lib-card-meta">The library, shuffled</span>
        </a>
    </li>
    <?php foreach ($playlists as $playlist): ?>
    <li>
        <a class="lib-card" href="/playlists/<?= $this->e($playlist['hash']) ?>">
            <?= $this->partial('partials/library/cover', ['key' => $playlist['cover'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-music-note-list']) ?>
            <span class="lib-card-title"><?= $this->e($playlist['name']) ?></span>
            <span class="lib-card-meta">
                <?= $playlist['tracks'] ?> <?= $playlist['tracks'] === 1 ? 'track' : 'tracks' ?>
                <?php if (!$playlist['owned']): ?> · by <?= $this->e($playlist['owner']) ?><?php elseif ($playlist['shared']): ?> · <i class="bi bi-people" aria-hidden="true"></i><span class="visually-hidden">shared</span><?php endif ?>
            </span>
        </a>
    </li>
    <?php endforeach ?>
</ul>
