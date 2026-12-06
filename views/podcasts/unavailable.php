<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $title */ ?>
<?php /** @var string $problem */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($title) ?> · Soprano<?php $this->stop() ?>

<p class="lib-kind"><a href="/podcasts">Podcasts</a></p>
<h1 class="lib-title"><?= $this->e($title) ?></h1>
<div class="alert alert-secondary" role="status"><?= $this->e($problem) ?></div>
<p><a href="/podcasts">Your podcasts and episodes in progress</a></p>
