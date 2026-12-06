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
<?php if ($stations !== []): ?>
<section class="lib-section" aria-labelledby="stations">
    <h2 class="lib-h2" id="stations">Stations</h2>
    <?= $this->partial('mixes/cards', ['cards' => array_map(static fn (string $slug, array $s): array => [
        'href' => "/stations/{$slug}", 'title' => $s['name'], 'meta' => $s['blurb'], 'icon' => $s['icon'], 'badge' => $s['now'] ? 'Now' : null,
    ], array_keys($stations), $stations)]) ?>
</section>
<?php endif ?>

<?php if ($mixes !== []): ?>
<section class="lib-section" aria-labelledby="made-for-you">
    <h2 class="lib-h2" id="made-for-you">Made for you</h2>
    <?= $this->partial('mixes/cards', ['cards' => array_map(static fn (array $m): array => [
        'href' => "/playlists/{$m['hash']}", 'title' => $m['name'], 'meta' => $m['tracks'] . ' tracks',
        'cover' => $m['cover'], 'icon' => \App\Mixes\AutoPlaylists::SLOTS[$m['slot']]['icon'] ?? 'bi-music-note-list',
    ], $mixes)]) ?>
</section>
<?php endif ?>

<?php if ($listening !== []): ?>
<section class="lib-section" aria-labelledby="continue-listening">
    <h2 class="lib-h2" id="continue-listening"><a href="/podcasts">Continue listening</a></h2>
    <?= $this->partial('podcasts/progress', ['episodes' => $listening, 'back' => '/home']) ?>
</section>
<?php endif ?>

<?php foreach ($sections as $slug => $section): ?>
<?php if (($section['albums'] ?? $section['tracks'] ?? []) === []): ?>
<?php continue ?>
<?php endif ?>
<?php $any = true ?>
<section class="lib-section" aria-labelledby="<?= $this->e($slug) ?>">
    <h2 class="lib-h2" id="<?= $this->e($slug) ?>"><a href="/home/<?= $this->e($slug) ?>"><?= $this->e(\App\Controllers\HomeController::SECTIONS[$slug]) ?></a></h2>
    <?= $this->partial('listening/section-body', ['section' => $section, 'back' => '/home']) ?>
</section>
<?php endforeach ?>

<?php if ($seeds !== []): ?>
<section class="lib-section" aria-labelledby="artist-radio">
    <h2 class="lib-h2" id="artist-radio">Artist radio</h2>
    <?= $this->partial('mixes/cards', ['cards' => array_map(static fn (array $a): array => [
        'href' => "/artist/{$a['hash']}/radio", 'title' => $a['name'], 'meta' => 'and artists like them', 'cover' => $a['image'], 'icon' => 'bi-broadcast',
    ], $seeds)]) ?>
</section>
<?php endif ?>

<?php if ($radio !== []): ?>
<section class="lib-section" aria-labelledby="favourite-radio">
    <h2 class="lib-h2" id="favourite-radio"><a href="/radio">Favourite radio</a></h2>
    <?= $this->partial('mixes/cards', ['cards' => array_map(static fn (array $r): array => [
        'href' => "/radio#station-{$r['hash']}", 'title' => $r['name'], 'meta' => $r['location'], 'cover' => $r['cover'], 'icon' => 'bi-broadcast-pin',
        'play' => ['url' => "/player/play/radio/{$r['hash']}", 'track' => $r['hash'], 'label' => "Listen to {$r['name']}"],
    ], $radio)]) ?>
</section>
<?php endif ?>

<?php if ($shows !== []): ?>
<section class="lib-section" aria-labelledby="my-podcasts">
    <h2 class="lib-h2" id="my-podcasts"><a href="/podcasts">Your podcasts</a></h2>
    <?= $this->partial('podcasts/shows', ['shows' => $shows]) ?>
</section>
<?php endif ?>

<?php if (!$any): ?>
<p class="lib-empty">Nothing here yet. Once the library has synced and you have played or liked something, it shows up here. <a href="/search">Search</a> or browse to start.</p>
<?php endif ?>
