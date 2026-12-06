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
    <?php /* Echo's grid of logos (P6e): the logo plays the station, the
       heart sits in its corner, the name and place beneath. */ ?>
    <ul class="lib-grid radio-grid">
        <?php foreach ($stations as $station): ?>
        <?php /* The liked group repeats a station, so only its own country's card carries the anchor. */ ?>
        <li<?= $heading !== 'Liked' ? ' id="station-' . $this->e($station['hash']) . '"' : '' ?>>
            <button class="radio-play lib-playable" type="button" data-play="/player/play/radio/<?= $this->e($station['hash']) ?>" data-track="<?= $this->e($station['hash']) ?>" title="Listen">
                <?= $this->partial('partials/library/cover', ['key' => $station['cover'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-broadcast-pin']) ?>
                <i class="bi bi-play-circle-fill lib-play-mark is-right" aria-hidden="true"></i>
                <i class="bi bi-volume-up-fill lib-now-mark" aria-hidden="true"></i>
                <span class="lib-card-title"><span class="visually-hidden">Listen to </span><?= $this->e($station['name']) ?></span>
            </button>
            <?php if ($station['location'] !== ''): ?><span class="lib-card-meta"><i class="bi bi-geo-alt" aria-hidden="true"></i> <?= $this->e($station['location']) ?></span><?php endif ?>
            <div class="radio-heart"><?= $this->partial('partials/library/heart', ['action' => "/radio/{$station['hash']}/like", 'liked' => $station['liked'], 'label' => $station['name'], 'back' => '/radio#station-' . $station['hash'], 'plain' => true]) ?></div>
        </li>
        <?php endforeach ?>
    </ul>
</section>
<?php endforeach ?>
