<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php /** @var \App\Entities\Artist $artist */ ?>
<?php /** @var array{albums: int, tracks: int, length_ms: int} $stats */ ?>
<?php /** @var list<array{hash: string, title: string, year: ?int, cover: ?string, artist: string, appears_on: bool}> $albums their own albums */ ?>
<?php /** @var list<array{hash: string, title: string, year: ?int, cover: ?string, artist: string, appears_on: bool}> $appearsOn albums by others they are on */ ?>
<?php /** @var list<array<string, mixed>> $top */ ?>
<?php /** @var array<int, int> $plays */ ?>
<?php /** @var bool $liked */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($artist->name) ?> · Soprano<?php $this->stop() ?>
<?php $back = "/artist/{$artist->hash}" ?>

<header class="lib-head">
    <?= $this->partial('partials/library/cover', ['key' => $artist->image, 'alt' => "Picture of {$artist->name}", 'size' => 'lg', 'icon' => 'bi-person']) ?>
    <div class="lib-head-text">
        <p class="lib-kind">Artist</p>
        <h1 class="lib-title"><?= $this->e($artist->name) ?></h1>
        <p class="lib-meta">
            <?= $stats['albums'] ?> <?= $stats['albums'] === 1 ? 'album' : 'albums' ?>
            · <?= $stats['tracks'] ?> <?= $stats['tracks'] === 1 ? 'track' : 'tracks' ?>
            · <?= $this->e($media->runtime($stats['length_ms'])) ?>
        </p>
        <div class="lib-actions">
            <?php if ($stats['tracks'] > 0): ?>
            <?php /* Everything by them, album by album; Top tracks plays from a row. */ ?>
            <button class="btn btn-primary btn-sm" type="button" data-play="/player/play/artist/<?= $this->e($artist->hash) ?>" title="Play"><i class="bi bi-play-fill" aria-hidden="true"></i> <span class="lib-label">Play</span></button>
            <?= $this->partial('partials/library/heart', ['action' => "/artist/{$artist->hash}/like", 'liked' => $liked, 'label' => $artist->name, 'back' => $back]) ?>
            <a class="btn btn-sm btn-outline-secondary" href="/artist/<?= $this->e($artist->hash) ?>/radio" title="Artist radio"><i class="bi bi-broadcast" aria-hidden="true"></i> <span class="lib-label">Artist radio</span></a>
            <a class="btn btn-sm btn-outline-secondary" href="/playlists/add?src=artist&amp;ref=<?= $this->e($artist->hash) ?>" title="Add to playlist"><i class="bi bi-plus-lg" aria-hidden="true"></i> <span class="lib-label">Add to playlist</span></a>
            <?php endif ?>
        </div>
    </div>
</header>

<?php /* Echo's artist page (P6e): their most played tracks, by everyone's
   plays, each with its count; then the albums in a row that scrolls
   sideways, as home's do. */ ?>
<?php if ($top !== []): ?>
<section class="lib-section" aria-labelledby="top-tracks">
    <?= $this->partial('partials/library/row-head', ['id' => 'top-tracks', 'title' => 'Top tracks', 'icon' => 'bi-star-fill']) ?>
    <?= $this->partial('partials/library/tracks', ['tracks' => $top, 'back' => $back, 'albumArtist' => $artist->name, 'showAlbum' => true, 'plays' => $plays, 'source' => "artist:{$artist->hash}", 'playAll' => false]) ?>
</section>
<?php endif ?>

<?php foreach ([['albums', 'Albums', $albums, 'bi-disc'], ['appears-on', 'Appears on', $appearsOn, 'bi-people']] as [$id, $heading, $list, $icon]): ?>
<?php if ($list !== []): ?>
<section class="lib-section" aria-labelledby="<?= $this->e($id) ?>">
    <?= $this->partial('partials/library/row-head', ['id' => $id, 'title' => $heading, 'icon' => $icon]) ?>
    <?php /* Their own albums say the year; ones they appear on, whose they are. */ ?>
    <?= $this->partial('partials/library/albums', ['albums' => $list, 'byArtist' => $id === 'appears-on', 'row' => true]) ?>
</section>
<?php endif ?>
<?php endforeach ?>
