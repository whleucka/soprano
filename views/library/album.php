<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php /** @var \App\Entities\Album $album */ ?>
<?php /** @var \App\Entities\Artist|null $artist the album artist */ ?>
<?php /** @var list<array<string, mixed>> $tracks */ ?>
<?php /** @var bool $liked every track liked */ ?>
<?php /** @var int $length */ ?>
<?php /** @var int $discs */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($album->title) ?> · Soprano<?php $this->stop() ?>
<?php $back = "/album/{$album->hash}" ?>

<header class="lib-head">
    <?= $this->partial('partials/library/cover', ['key' => $album->cover, 'alt' => "Cover of {$album->title}", 'size' => 'lg']) ?>
    <div class="lib-head-text">
        <p class="lib-kind">Album</p>
        <h1 class="lib-title"><?= $this->e($album->title) ?></h1>
        <p class="lib-meta">
            <?php if ($artist !== null): ?>
            <a href="/artist/<?= $this->e($artist->hash) ?>"><?= $this->e($artist->name) ?></a>
            <?php endif ?>
            <?php if ($album->year !== null): ?> · <?= $this->e($album->year) ?><?php endif ?>
            · <?= count($tracks) ?> <?= count($tracks) === 1 ? 'track' : 'tracks' ?>
            · <?= $this->e($media->runtime($length)) ?>
        </p>
        <div class="lib-actions">
            <?= $this->partial('partials/library/heart', ['action' => "/album/{$album->hash}/like", 'liked' => $liked, 'label' => $album->title, 'back' => $back]) ?>
            <a class="btn btn-sm btn-outline-secondary" href="/playlists/add?src=album&amp;ref=<?= $this->e($album->hash) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add to playlist</a>
        </div>
    </div>
</header>

<?php if ($tracks === []): ?>
<p class="lib-empty">This album has no tracks left in the library.</p>
<?php else: ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => $back, 'albumArtist' => $artist?->name, 'discs' => $discs > 1, 'source' => "album:{$album->hash}"]) ?>
<?php endif ?>
