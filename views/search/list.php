<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $heading */ ?>
<?php /** @var string $back */ ?>
<?php /** @var list<array<string, mixed>> $tracks */ ?>
<?php /** @var bool $capped there are more than are listed */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($heading) ?> · Soprano<?php $this->stop() ?>

<p class="lib-kind"><a href="/search">Browse</a></p>
<h1 class="lib-title"><?= $this->e($heading) ?></h1>
<p class="lib-meta"><?= count($tracks) ?> <?= count($tracks) === 1 ? 'track' : 'tracks' ?><?= $capped ? ', the first ' . count($tracks) : '' ?></p>
<?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => $back, 'showAlbum' => true, 'source' => 'browse']) ?>
