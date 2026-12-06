<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, array<string, mixed>> $sections slug => rows, in page order */ ?>
<?php /** @var array<string, array{name: string, icon: string, blurb: string, now: bool}> $stations the right-now pick first */ ?>
<?php /** @var list<array{hash: string, name: string, slot: string, tracks: int, cover: ?string}> $mixes */ ?>
<?php /** @var list<array{hash: string, name: string, image: ?string}> $seeds artists for artist radio */ ?>
<?php /** @var list<array{hash: string, name: string, cover: ?string, location: string}> $radio liked internet radio */ ?>
<?php /** @var list<array<string, mixed>> $listening podcast episodes in progress */ ?>
<?php /** @var list<array<string, mixed>> $shows liked podcasts */ ?>
<?php /** @var int|null $wrapped the year in review, from December 15 to January 15 */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Home · Soprano<?php $this->stop() ?>
<?php $any = $stations !== [] || $mixes !== [] || $seeds !== [] || $radio !== [] || $listening !== [] || $shows !== [] ?>

<h1 class="visually-hidden">Home</h1>
<?php if ($wrapped !== null): ?>
<p class="alert alert-primary"><i class="bi bi-stars" aria-hidden="true"></i> Your <?= $wrapped ?> in music is ready. <a class="alert-link" href="/wrapped/<?= $wrapped ?>">See your year in review</a></p>
<?php endif ?>
<?php /* Echo's home (P6e): each section one row that scrolls sideways,
   so a little of everything shows at once and the whole of a section is its
   own page. The stations are chips, the right-now pick first. */ ?>
<?php if ($stations !== []): ?>
<section class="lib-section" aria-labelledby="stations">
    <?= $this->partial('partials/library/row-head', ['id' => 'stations', 'title' => 'Stations', 'icon' => 'bi-broadcast']) ?>
    <ul class="lib-row lib-chips">
        <?php foreach ($stations as $slug => $station): ?>
        <li>
            <a class="lib-chip" href="/stations/<?= $this->e($slug) ?>">
                <span class="lib-chip-name"><i class="bi <?= $this->e($station['icon']) ?>" aria-hidden="true"></i> <?= $this->e($station['name']) ?><?php if ($station['now']): ?> <span class="lib-chip-now">now</span><?php endif ?></span>
                <span class="lib-chip-blurb"><?= $this->e($station['blurb']) ?></span>
            </a>
        </li>
        <?php endforeach ?>
    </ul>
</section>
<?php endif ?>

<?php if ($mixes !== []): ?>
<section class="lib-section" aria-labelledby="made-for-you">
    <?= $this->partial('partials/library/row-head', ['id' => 'made-for-you', 'title' => 'Made for you', 'icon' => 'bi-stars']) ?>
    <?= $this->partial('mixes/cards', ['row' => true, 'cards' => array_map(static fn (array $m): array => [
        'href' => "/playlists/{$m['hash']}", 'title' => $m['name'], 'meta' => $m['tracks'] . ' tracks',
        'cover' => $m['cover'], 'icon' => \App\Mixes\AutoPlaylists::SLOTS[$m['slot']]['icon'] ?? 'bi-music-note-list',
    ], $mixes)]) ?>
</section>
<?php endif ?>

<?php if ($listening !== []): ?>
<section class="lib-section" aria-labelledby="continue-listening">
    <?= $this->partial('partials/library/row-head', ['id' => 'continue-listening', 'title' => 'Continue listening', 'icon' => 'bi-mic', 'more' => '/podcasts']) ?>
    <?= $this->partial('podcasts/progress', ['episodes' => $listening, 'back' => '/home']) ?>
</section>
<?php endif ?>

<?php $icons = ['recently-added' => 'bi-plus-circle', 'recently-played' => 'bi-clock-history', 'top-played-month' => 'bi-calendar3', 'recently-liked' => 'bi-heart-fill', 'top-played' => 'bi-trophy', 'rediscover' => 'bi-arrow-repeat'] ?>
<?php foreach ($sections as $slug => $section): ?>
<?php if (($section['albums'] ?? $section['tracks'] ?? []) === []): ?>
<?php continue ?>
<?php endif ?>
<?php $any = true ?>
<section class="lib-section" aria-labelledby="<?= $this->e($slug) ?>">
    <?= $this->partial('partials/library/row-head', ['id' => $slug, 'title' => \App\Controllers\HomeController::SECTIONS[$slug], 'icon' => $icons[$slug] ?? 'bi-music-note', 'more' => "/home/{$slug}"]) ?>
    <?= $this->partial('listening/section-body', ['section' => $section, 'back' => '/home', 'row' => true]) ?>
</section>
<?php endforeach ?>

<?php if ($seeds !== []): ?>
<section class="lib-section" aria-labelledby="artist-radio">
    <?= $this->partial('partials/library/row-head', ['id' => 'artist-radio', 'title' => 'Artist radio', 'icon' => 'bi-broadcast-pin']) ?>
    <?= $this->partial('mixes/cards', ['row' => true, 'round' => true, 'cards' => array_map(static fn (array $a): array => [
        'href' => "/artist/{$a['hash']}/radio", 'title' => $a['name'], 'meta' => 'and artists like them', 'cover' => $a['image'], 'icon' => 'bi-person',
    ], $seeds)]) ?>
</section>
<?php endif ?>

<?php if ($radio !== []): ?>
<section class="lib-section" aria-labelledby="favourite-radio">
    <?= $this->partial('partials/library/row-head', ['id' => 'favourite-radio', 'title' => 'Favourite radio', 'icon' => 'bi-broadcast', 'more' => '/radio']) ?>
    <?= $this->partial('mixes/cards', ['row' => true, 'cards' => array_map(static fn (array $r): array => [
        'href' => "/radio#station-{$r['hash']}", 'title' => $r['name'], 'meta' => $r['location'], 'cover' => $r['cover'], 'icon' => 'bi-broadcast-pin',
        'play' => ['url' => "/player/play/radio/{$r['hash']}", 'track' => $r['hash'], 'label' => "Listen to {$r['name']}"],
    ], $radio)]) ?>
</section>
<?php endif ?>

<?php if ($shows !== []): ?>
<section class="lib-section" aria-labelledby="my-podcasts">
    <?= $this->partial('partials/library/row-head', ['id' => 'my-podcasts', 'title' => 'Your podcasts', 'icon' => 'bi-mic', 'more' => '/podcasts']) ?>
    <?= $this->partial('podcasts/shows', ['shows' => $shows, 'row' => true]) ?>
</section>
<?php endif ?>

<?php if (!$any): ?>
<p class="lib-empty">Nothing here yet. Once the library has synced and you have played or liked something, it shows up here. <a href="/search">Search</a> or browse to start.</p>
<?php endif ?>
