<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $src */ ?>
<?php /** @var string $ref */ ?>
<?php /** @var string $label what is being added */ ?>
<?php /** @var int $count its tracks */ ?>
<?php /** @var list<array{hash: string, name: string, owned: bool, holds: int}> $playlists */ ?>
<?php /** @var string|null $error */ ?>
<?php /** @var string $name */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Add to a playlist · Soprano<?php $this->stop() ?>
<?php $here = '/playlists/add?' . http_build_query(['src' => $src, 'ref' => $ref]) ?>

<p class="lib-kind">Add to a playlist</p>
<h1 class="lib-title"><?= $this->e($label) ?></h1>
<p class="lib-meta"><?= $count ?> <?= $count === 1 ? 'track' : 'tracks' ?></p>

<?php if ($count === 0): ?>
<p class="lib-empty lib-section">There are no tracks to add.</p>
<?php else: ?>
<ul class="pl-pick lib-section">
    <?php foreach ($playlists as $playlist): ?>
    <?php $all = $playlist['holds'] >= $count ?>
    <li>
        <a href="/playlists/<?= $this->e($playlist['hash']) ?>"><?= $this->e($playlist['name']) ?></a>
        <span class="lib-card-meta"><?= $all ? 'has ' . ($count === 1 ? 'it' : 'them all') : ($playlist['holds'] > 0 ? "has {$playlist['holds']} of {$count}" : '') ?></span>
        <form method="post" action="/playlists/<?= $this->e($playlist['hash']) ?>/tracks">
            <?= $this->csrf() ?>
            <input type="hidden" name="src" value="<?= $this->e($src) ?>">
            <input type="hidden" name="ref" value="<?= $this->e($ref) ?>">
            <input type="hidden" name="back" value="<?= $this->e($here) ?>">
            <button class="btn btn-sm <?= $all ? 'btn-outline-secondary' : 'btn-primary' ?>" type="submit"><?= $all ? 'Take off' : 'Add' ?><span class="visually-hidden"> <?= $all ? 'from' : 'to' ?> <?= $this->e($playlist['name']) ?></span></button>
        </form>
    </li>
    <?php endforeach ?>
</ul>
<section class="lib-section" aria-labelledby="new-playlist">
    <h2 class="lib-h2" id="new-playlist">Or a new playlist</h2>
    <?= $this->partial('playlists/name-form', ['action' => '/playlists', 'button' => 'Create with ' . ($count === 1 ? 'it' : "these {$count}"), 'name' => $name, 'error' => $error, 'hidden' => ['src' => $src, 'ref' => $ref]]) ?>
</section>
<?php endif ?>
