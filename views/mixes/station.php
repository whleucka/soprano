<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $slug */ ?>
<?php /** @var array{name: string, icon: string, blurb: string} $station */ ?>
<?php /** @var list<array<string, mixed>> $tracks this deal */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($station['name']) ?> · Soprano<?php $this->stop() ?>
<?php $here = "/stations/{$slug}" ?>

<header class="lib-head">
    <div class="lib-cover lib-cover-lg lib-cover-none" aria-hidden="true"><i class="bi <?= $this->e($station['icon']) ?>"></i></div>
    <div class="lib-head-text">
        <p class="lib-kind">Station</p>
        <h1 class="lib-title"><?= $this->e($station['name']) ?></h1>
        <p class="lib-meta"><?= $this->e($station['blurb']) ?> · <?= count($tracks) ?> tracks, dealt for you</p>
        <div class="lib-actions"><a class="btn btn-sm btn-outline-secondary" href="<?= $this->e($here) ?>"><i class="bi bi-shuffle" aria-hidden="true"></i> Deal again</a></div>
    </div>
</header>
<?php if ($tracks === []): ?>
<p class="lib-empty">Nothing to play here yet. Stations are built from the audio analysis, which works through the library a little each night<?= $slug === 'deep-cuts' ? '; Deep Cuts also needs some artists you have played or liked' : '' ?>.</p>
<?php else: ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => $here, 'showAlbum' => true, 'source' => "station:{$slug}"]) ?>
<?php endif ?>
