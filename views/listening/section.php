<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $slug */ ?>
<?php /** @var string $heading */ ?>
<?php /** @var array<string, mixed> $section */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($heading) ?> · Soprano<?php $this->stop() ?>

<p class="lib-kind"><a href="/home">Home</a></p>
<h1 class="lib-title"><?= $this->e($heading) ?></h1>
<?php if (($section['albums'] ?? $section['tracks'] ?? []) === []): ?>
<p class="lib-empty">Nothing here yet.</p>
<?php else: ?>
<?= $this->partial('listening/section-body', ['section' => $section, 'back' => "/home/{$slug}"]) ?>
<?php endif ?>
