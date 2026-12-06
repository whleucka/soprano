<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, array<string, mixed>> $sections slug => rows, in page order */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Home · Soprano<?php $this->stop() ?>
<?php $any = false ?>

<h1 class="visually-hidden">Home</h1>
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
<?php if (!$any): ?>
<p class="lib-empty">Nothing here yet. Once the library has synced and you have played or liked something, it shows up here. <a href="/search">Search</a> or browse to start.</p>
<?php endif ?>
