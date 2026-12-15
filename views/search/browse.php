<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $query */ ?>
<?php /** @var list<array{genre: string, albums: int}> $genres */ ?>
<?php /** @var list<array{decade: int, albums: int}> $decades */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Search · Soprano<?php $this->stop() ?>

<?php /* The search box is the top bar's: this page puts the cursor in it (public/js/shell.js). */ ?>
<h1 class="lib-title">Browse</h1>

<?php foreach ([['genres', 'Genres', $genres], ['decades', 'Decades', $decades]] as [$id, $heading, $list]): ?>
<?php if ($list !== []): ?>
<section class="lib-section" aria-labelledby="<?= $this->e($id) ?>">
    <h2 class="lib-h2" id="<?= $this->e($id) ?>"><?= $this->e($heading) ?></h2>
    <ul class="browse-tiles">
        <?php foreach ($list as $tile): ?>
        <?php $href = isset($tile['genre']) ? '/search/genre?' . http_build_query(['genre' => $tile['genre']]) : "/search/decade?decade={$tile['decade']}" ?>
        <?php $name = isset($tile['genre']) ? $tile['genre'] : "{$tile['decade']}s" ?>
        <?php /* Coloured tiles. A genre keeps its colour from visit to
           visit, so the hue is drawn from its name; the CSP allows no inline
           style, so it is one of twelve classes the player theme colours. */ ?>
        <li>
            <a class="browse-tile tile-hue-<?= crc32($name) % 12 ?>" href="<?= $this->e($href) ?>">
                <span class="browse-tile-name"><?= $this->e($name) ?></span>
                <span class="browse-tile-count"><?= $this->e($tile['albums']) ?> <?= $tile['albums'] === 1 ? 'album' : 'albums' ?></span>
            </a>
        </li>
        <?php endforeach ?>
    </ul>
</section>
<?php endif ?>
<?php endforeach ?>
<?php if ($genres === [] && $decades === []): ?>
<p class="lib-empty">Nothing to browse yet: no album has a genre or a year.</p>
<?php endif ?>
