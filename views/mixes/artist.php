<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\Entities\Artist $artist */ ?>
<?php /** @var list<array<string, mixed>> $tracks this deal */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($artist->name) ?> radio · Soprano<?php $this->stop() ?>
<?php $here = "/artist/{$artist->hash}/radio" ?>

<header class="lib-head">
    <?= $this->partial('partials/library/cover', ['key' => $artist->image, 'alt' => '', 'size' => 'lg', 'icon' => 'bi-broadcast']) ?>
    <div class="lib-head-text">
        <p class="lib-kind">Artist radio</p>
        <h1 class="lib-title"><a href="/artist/<?= $this->e($artist->hash) ?>"><?= $this->e($artist->name) ?></a></h1>
        <p class="lib-meta">Their tracks, then artists like them that you play · <?= count($tracks) ?> tracks</p>
        <div class="lib-actions"><a class="btn btn-sm btn-outline-secondary" href="<?= $this->e($here) ?>"><i class="bi bi-shuffle" aria-hidden="true"></i> Deal again</a></div>
    </div>
</header>
<?php if ($tracks === []): ?>
<p class="lib-empty">There is nothing by <?= $this->e($artist->name) ?> long enough to play.</p>
<?php else: ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => $here, 'showAlbum' => true, 'source' => "radio:{$artist->hash}"]) ?>
<?php endif ?>
