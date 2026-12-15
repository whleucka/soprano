<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $query */ ?>
<?php /** @var list<array{username: string, avatar: ?string, followed: bool, me: bool}> $people */ ?>
<?php /** @var list<array{hash: string, name: string, image: ?string}> $artists */ ?>
<?php /** @var list<array{hash: string, title: string, year: ?int, cover: ?string, artist: string}> $albums */ ?>
<?php /** @var list<array<string, mixed>> $tracks */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($query) ?> · Search · Soprano<?php $this->stop() ?>
<?php $back = '/search?' . http_build_query(['q' => $query]) ?>

<h1 class="visually-hidden">Search results for <?= $this->e($query) ?></h1>
<?= $this->partial('search/form', ['query' => $query]) ?>

<?php if ($people === [] && $artists === [] && $albums === [] && $tracks === []): ?>
<p class="lib-empty lib-section">Nothing matches &ldquo;<?= $this->e($query) ?>&rdquo;.</p>
<?php endif ?>

<?php if ($people !== []): ?>
<section class="lib-section" aria-labelledby="people">
    <h2 class="lib-h2" id="people">People</h2>
    <?= $this->partial('people/cards', ['people' => $people, 'back' => $back]) ?>
</section>
<?php endif ?>

<?php if ($artists !== []): ?>
<section class="lib-section" aria-labelledby="artists">
    <h2 class="lib-h2" id="artists">Artists</h2>
    <ul class="lib-grid">
        <?php foreach ($artists as $artist): ?>
        <li>
            <a class="lib-card" href="/artist/<?= $this->e($artist['hash']) ?>">
                <?= $this->partial('partials/library/cover', ['key' => $artist['image'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-person']) ?>
                <span class="lib-card-title"><?= $this->e($artist['name']) ?></span>
            </a>
        </li>
        <?php endforeach ?>
    </ul>
</section>
<?php endif ?>

<?php if ($albums !== []): ?>
<section class="lib-section" aria-labelledby="albums">
    <h2 class="lib-h2" id="albums">Albums</h2>
    <?= $this->partial('partials/library/albums', ['albums' => $albums]) ?>
</section>
<?php endif ?>

<?php if ($tracks !== []): ?>
<section class="lib-section" aria-labelledby="tracks">
    <h2 class="lib-h2" id="tracks">Tracks</h2>
    <?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => $back, 'showAlbum' => true, 'source' => 'search', 'playOne' => true]) ?>
</section>
<?php endif ?>
