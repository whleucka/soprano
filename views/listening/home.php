<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, array<string, mixed>> $sections slug => rows, in page order */ ?>
<?php /** @var array<string, array{heading: string, icon: string, live: ?string}> $about each section's heading, icon and live trigger (HomeController::SECTIONS) */ ?>
<?php /** @var array<string, array{name: string, icon: string, blurb: string, now: bool}> $stations the right-now pick first */ ?>
<?php /** @var list<array{href: string, title: string, meta: string, cover: ?string, icon: string, play?: array{url: string, track: string, label: string}}> $mixes made-for-you mixes, as mixes/cards draws them */ ?>
<?php /** @var list<array{href: string, title: string, meta: string, cover: ?string, icon: string, play?: array{url: string, track: string, label: string}}> $seeds artists for artist radio, as cards */ ?>
<?php /** @var list<array{href: string, title: string, meta: string, cover: ?string, icon: string, play?: array{url: string, track: string, label: string}}> $radio liked internet radio, as cards */ ?>
<?php /** @var list<array<string, mixed>> $listening podcast episodes in progress */ ?>
<?php /** @var list<array<string, mixed>> $shows liked podcasts */ ?>
<?php /** @var int|null $wrapped the year in review, from December 1 to January 15 */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Home · Soprano<?php $this->stop() ?>
<?php $any = $stations !== [] || $mixes !== [] || $seeds !== [] || $radio !== [] || $listening !== [] || $shows !== [] ?>

<h1 class="visually-hidden">Home</h1>
<?php if ($wrapped !== null): ?>
<p class="alert alert-primary"><i class="bi bi-stars" aria-hidden="true"></i> Your <?= $wrapped ?> in music is ready. <a class="alert-link" href="/wrapped/<?= $wrapped ?>">See your year in review</a></p>
<?php endif ?>
<?php /* Home: each section one row that scrolls sideways,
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
    <?= $this->partial('mixes/cards', ['row' => true, 'cards' => $mixes]) ?>
</section>
<?php endif ?>

<?php if ($listening !== []): ?>
<section class="lib-section" aria-labelledby="continue-listening">
    <?= $this->partial('partials/library/row-head', ['id' => 'continue-listening', 'title' => 'Continue listening', 'icon' => 'bi-mic', 'more' => '/podcasts']) ?>
    <?= $this->partial('podcasts/progress', ['episodes' => $listening, 'back' => '/home']) ?>
</section>
<?php endif ?>

<?php foreach ($sections as $slug => $section): ?>
<?php $empty = ($section['albums'] ?? $section['tracks'] ?? []) === [] ?>
<?php if ($empty && $about[$slug]['live'] === null): ?>
<?php continue ?>
<?php endif ?>
<?php $any = $any || !$empty ?>
<?= $this->partial('listening/home-section', ['slug' => $slug, 'about' => $about[$slug], 'section' => $section]) ?>
<?php endforeach ?>

<?php if ($seeds !== []): ?>
<section class="lib-section" aria-labelledby="artist-radio">
    <?= $this->partial('partials/library/row-head', ['id' => 'artist-radio', 'title' => 'Artist radio', 'icon' => 'bi-broadcast-pin']) ?>
    <?= $this->partial('mixes/cards', ['row' => true, 'round' => true, 'cards' => $seeds]) ?>
</section>
<?php endif ?>

<?php if ($radio !== []): ?>
<section class="lib-section" aria-labelledby="favourite-radio">
    <?= $this->partial('partials/library/row-head', ['id' => 'favourite-radio', 'title' => 'Favourite radio', 'icon' => 'bi-broadcast', 'more' => '/radio']) ?>
    <?= $this->partial('mixes/cards', ['row' => true, 'cards' => $radio]) ?>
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
