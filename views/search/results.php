<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $query */ ?>
<?php /** @var list<array{username: string, avatar: ?string, followed: bool, me: bool}> $people */ ?>
<?php /** @var list<array{hash: string, name: string, image: ?string}> $artists */ ?>
<?php /** @var list<array{hash: string, title: string, year: ?int, cover: ?string, artist: string}> $albums */ ?>
<?php /** @var list<array{hash: string, name: string, owner: string, owned: bool, tracks: int, cover: ?string}> $playlists */ ?>
<?php /** @var list<array{hash: string, name: string, cover: ?string, location: string, liked: bool}> $stations */ ?>
<?php /** @var list<array<string, mixed>> $podcasts the shows kept here */ ?>
<?php /** @var string|null $allPodcasts ListenNotes' search for the same words; null when podcasts are off */ ?>
<?php /** @var list<array<string, mixed>> $tracks */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($query) ?> · Search · Soprano<?php $this->stop() ?>
<?php $back = '/search?' . http_build_query(['q' => $query]) ?>

<?php /* The search box is the top bar's, which shows the query here (public/js/shell.js). */ ?>
<h1 class="lib-title">Results for &ldquo;<?= $this->e($query) ?>&rdquo;</h1>

<?php if ($people === [] && $artists === [] && $albums === [] && $playlists === [] && $stations === [] && $podcasts === [] && $tracks === []): ?>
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

<?php if ($playlists !== []): ?>
<section class="lib-section" aria-labelledby="playlists">
    <h2 class="lib-h2" id="playlists">Playlists</h2>
    <ul class="lib-grid">
        <?php foreach ($playlists as $playlist): ?>
        <li>
            <a class="lib-card" href="/playlists/<?= $this->e($playlist['hash']) ?>">
                <?= $this->partial('partials/library/cover', ['key' => $playlist['cover'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-music-note-list']) ?>
                <span class="lib-card-title"><?= $this->e($playlist['name']) ?></span>
                <span class="lib-card-meta"><?= $playlist['owned'] ? '' : $this->e($playlist['owner']) . ' · ' ?><?= $this->e($playlist['tracks']) ?> <?= $playlist['tracks'] === 1 ? 'track' : 'tracks' ?></span>
            </a>
        </li>
        <?php endforeach ?>
    </ul>
</section>
<?php endif ?>

<?php if ($stations !== []): ?>
<section class="lib-section" aria-labelledby="stations">
    <h2 class="lib-h2" id="stations">Stations</h2>
    <?= $this->partial('radio/stations', ['stations' => $stations, 'back' => $back]) ?>
</section>
<?php endif ?>

<?php if ($podcasts !== [] || $allPodcasts !== null): ?>
<section class="lib-section" aria-labelledby="podcasts">
    <h2 class="lib-h2" id="podcasts">Podcasts</h2>
    <?php if ($podcasts !== []): ?>
    <?= $this->partial('podcasts/shows', ['shows' => $podcasts]) ?>
    <?php endif ?>
    <?php /* Only a click asks ListenNotes: its plan counts requests, and most searches are for music. */ ?>
    <?php if ($allPodcasts !== null): ?>
    <p class="mt-3"><a class="btn btn-sm btn-outline-secondary" href="<?= $this->e($allPodcasts) ?>"><i class="bi bi-mic" aria-hidden="true"></i> Search all podcasts for &ldquo;<?= $this->e($query) ?>&rdquo;</a></p>
    <?php endif ?>
</section>
<?php endif ?>

<?php if ($tracks !== []): ?>
<section class="lib-section" aria-labelledby="tracks">
    <h2 class="lib-h2" id="tracks">Tracks</h2>
    <?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => $back, 'showAlbum' => true, 'source' => 'search', 'playOne' => true]) ?>
</section>
<?php endif ?>
