<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, list<array{hash: string, name: string, cover: ?string, location: string, liked: bool}>> $groups heading => stations, liked first */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Radio · Soprano<?php $this->stop() ?>

<h1 class="lib-title">Radio</h1>
<?php if ($groups === []): ?>
<p class="lib-empty">There are no stations.</p>
<?php endif ?>
<?php foreach ($groups as $heading => $stations): ?>
<?php $id = 'radio-' . substr(md5((string) $heading), 0, 8) ?>
<section class="lib-section" aria-labelledby="<?= $this->e($id) ?>">
    <h2 class="lib-h2" id="<?= $this->e($id) ?>"><?= $this->e((string) $heading) ?></h2>
    <ul class="radio-list">
        <?php foreach ($stations as $station): ?>
        <?php /* The liked group repeats a station, so only its own country's row carries the anchor. */ ?>
        <li<?= $heading !== 'Liked' ? ' id="station-' . $this->e($station['hash']) . '"' : '' ?>>
            <button class="btn btn-sm btn-outline-secondary radio-play" type="button" data-play="/player/play/radio/<?= $this->e($station['hash']) ?>" data-track="<?= $this->e($station['hash']) ?>" title="Listen"><i class="bi bi-play-fill" aria-hidden="true"></i><span class="visually-hidden">Listen to <?= $this->e($station['name']) ?></span></button>
            <?= $this->partial('partials/library/cover', ['key' => $station['cover'], 'alt' => '', 'size' => 'xs', 'icon' => 'bi-broadcast-pin']) ?>
            <span class="radio-name"><?= $this->e($station['name']) ?><?php if ($station['location'] !== ''): ?> <span class="lib-card-meta"><?= $this->e($station['location']) ?></span><?php endif ?></span>
            <?= $this->partial('partials/library/heart', ['action' => "/radio/{$station['hash']}/like", 'liked' => $station['liked'], 'label' => $station['name'], 'back' => '/radio#station-' . $station['hash']]) ?>
        </li>
        <?php endforeach ?>
    </ul>
</section>
<?php endforeach ?>
