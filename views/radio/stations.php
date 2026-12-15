<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array{hash: string, name: string, cover: ?string, location: string, liked: bool}> $stations */ ?>
<?php /** @var string|null $back where a heart comes back to; null for each station's own place on /radio */ ?>
<?php $back ??= null ?>
<?php /** @var bool $anchors each card carries its station's anchor, for that place on /radio */ ?>
<?php $anchors ??= false ?>
<?php /* A grid of logos: the logo plays the station, the
   heart sits in its corner, the name and place beneath. */ ?>
<ul class="lib-grid radio-grid">
    <?php foreach ($stations as $station): ?>
    <li<?= $anchors ? ' id="station-' . $this->e($station['hash']) . '"' : '' ?>>
        <button class="radio-play lib-playable" type="button" data-play="/player/play/radio/<?= $this->e($station['hash']) ?>" data-track="<?= $this->e($station['hash']) ?>" title="Listen">
            <?= $this->partial('partials/library/cover', ['key' => $station['cover'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-broadcast-pin']) ?>
            <i class="bi bi-play-circle-fill lib-play-mark is-right" aria-hidden="true"></i>
            <i class="bi bi-volume-up-fill lib-now-mark" aria-hidden="true"></i>
            <span class="lib-card-title"><span class="visually-hidden">Listen to </span><?= $this->e($station['name']) ?></span>
        </button>
        <?php if ($station['location'] !== ''): ?><span class="lib-card-meta"><i class="bi bi-geo-alt" aria-hidden="true"></i> <?= $this->e($station['location']) ?></span><?php endif ?>
        <div class="radio-heart"><?= $this->partial('partials/library/heart', ['action' => "/radio/{$station['hash']}/like", 'liked' => $station['liked'], 'label' => $station['name'], 'back' => $back ?? '/radio#station-' . $station['hash'], 'plain' => true]) ?></div>
    </li>
    <?php endforeach ?>
</ul>
