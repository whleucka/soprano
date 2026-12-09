<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php /** @var \App\Entities\Track $track */ ?>
<?php /** @var array{id: int, hash: string, title: string, disc: ?int, number: ?int, length_ms: ?int, artist: string, artist_hash: string, album: string, album_hash: string, cover: ?string, liked: bool} $card */ ?>
<?php /** @var array{plain: ?string, synced: ?string}|null $lyrics null: not looked for yet */ ?>
<?php /** @var bool $liked */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($card['title']) ?> · Soprano<?php $this->stop() ?>
<?php $back = "/track/{$card['hash']}" ?>
<?php /* Plain lyrics read best on a page; synced ones are the player's, and
   are shown here without their timestamps when there are no plain ones. */ ?>
<?php $words = $lyrics['plain'] ?? null ?>
<?php if ($words === null && ($lyrics['synced'] ?? null) !== null): ?>
<?php $words = trim((string) preg_replace('/^\[[0-9:.]+\] ?/m', '', $lyrics['synced'])) ?>
<?php endif ?>

<header class="lib-head">
    <?= $this->partial('partials/library/cover', ['key' => $card['cover'], 'alt' => "Cover of {$card['album']}", 'size' => 'lg']) ?>
    <div class="lib-head-text">
        <p class="lib-kind">Track</p>
        <h1 class="lib-title"><?= $this->e($card['title']) ?></h1>
        <p class="lib-meta">
            <a href="/artist/<?= $this->e($card['artist_hash']) ?>"><?= $this->e($card['artist']) ?></a>
            · <a href="/album/<?= $this->e($card['album_hash']) ?>"><?= $this->e($card['album']) ?></a>
            <?php if ($track->year !== null): ?> · <?= $this->e($track->year) ?><?php endif ?>
            <?php if ($card['length_ms'] !== null): ?> · <?= $this->e($media->duration($card['length_ms'])) ?><?php endif ?>
        </p>
        <div class="lib-actions">
            <?= $this->partial('partials/library/heart', ['action' => "/track/{$card['hash']}/like", 'liked' => $liked, 'label' => $card['title'], 'back' => $back]) ?>
        </div>
    </div>
</header>

<section class="lib-section" aria-labelledby="lyrics">
    <h2 class="lib-h2" id="lyrics">Lyrics</h2>
    <?php if ($words !== null && $words !== ''): ?>
    <div class="lib-lyrics"><?= nl2br($this->e($words)) ?></div>
    <?php elseif ($lyrics === null): ?>
    <p class="lib-empty">Not looked up yet.</p>
    <?php else: ?>
    <p class="lib-empty">None found.</p>
    <?php endif ?>
</section>
