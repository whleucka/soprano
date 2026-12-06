<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\Entities\Artist $artist */ ?>
<?php /** @var array{albums: int, tracks: int, length_ms: int} $stats */ ?>
<?php /** @var list<array{hash: string, title: string, year: ?int, cover: ?string, artist: string, appears_on: bool}> $albums */ ?>
<?php /** @var list<array<string, mixed>> $top */ ?>
<?php /** @var array<int, int> $plays */ ?>
<?php /** @var bool $liked */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($artist->name) ?> · Soprano<?php $this->stop() ?>
<?php $back = "/artist/{$artist->hash}" ?>
<?php $own = array_values(array_filter($albums, static fn (array $a): bool => !$a['appears_on'])) ?>
<?php $guest = array_values(array_filter($albums, static fn (array $a): bool => $a['appears_on'])) ?>

<header class="lib-head">
    <?= $this->partial('partials/library/cover', ['key' => $artist->image, 'alt' => "Picture of {$artist->name}", 'size' => 'lg', 'icon' => 'bi-person']) ?>
    <div class="lib-head-text">
        <p class="lib-kind">Artist</p>
        <h1 class="lib-title"><?= $this->e($artist->name) ?></h1>
        <p class="lib-meta">
            <?= $stats['albums'] ?> <?= $stats['albums'] === 1 ? 'album' : 'albums' ?>
            · <?= $stats['tracks'] ?> <?= $stats['tracks'] === 1 ? 'track' : 'tracks' ?>
            · <?= $this->e(\App\View\Media::runtime($stats['length_ms'])) ?>
        </p>
        <div class="lib-actions">
            <?php if ($stats['tracks'] > 0): ?>
            <?= $this->partial('partials/library/heart', ['action' => "/artist/{$artist->hash}/like", 'liked' => $liked, 'label' => $artist->name, 'back' => $back]) ?>
            <a class="btn btn-sm btn-outline-secondary" href="/artist/<?= $this->e($artist->hash) ?>/radio"><i class="bi bi-broadcast" aria-hidden="true"></i> Artist radio</a>
            <a class="btn btn-sm btn-outline-secondary" href="/playlists/add?src=artist&amp;ref=<?= $this->e($artist->hash) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add to playlist</a>
            <?php endif ?>
        </div>
    </div>
</header>

<?php if ($top !== []): ?>
<section class="lib-section" aria-labelledby="top-tracks">
    <h2 class="lib-h2" id="top-tracks">Most played</h2>
    <?= $this->partial('partials/library/tracks', ['tracks' => $top, 'back' => $back, 'albumArtist' => $artist->name, 'showAlbum' => true, 'plays' => $plays, 'source' => "artist:{$artist->hash}"]) ?>
</section>
<?php endif ?>

<?php foreach ([['albums', 'Albums', $own], ['appears-on', 'Appears on', $guest]] as [$id, $heading, $list]): ?>
<?php if ($list !== []): ?>
<section class="lib-section" aria-labelledby="<?= $this->e($id) ?>">
    <h2 class="lib-h2" id="<?= $this->e($id) ?>"><?= $this->e($heading) ?></h2>
    <ul class="lib-grid">
        <?php foreach ($list as $album): ?>
        <li>
            <a class="lib-card" href="/album/<?= $this->e($album['hash']) ?>">
                <?= $this->partial('partials/library/cover', ['key' => $album['cover'], 'alt' => '', 'size' => 'sm']) ?>
                <span class="lib-card-title"><?= $this->e($album['title']) ?></span>
                <span class="lib-card-meta"><?= $this->e($album['appears_on'] ? $album['artist'] : ($album['year'] ?? '')) ?></span>
            </a>
        </li>
        <?php endforeach ?>
    </ul>
</section>
<?php endif ?>
<?php endforeach ?>
