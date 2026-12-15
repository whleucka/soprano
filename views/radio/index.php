<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, list<array{hash: string, name: string, cover: ?string, location: string, liked: bool}>> $groups heading => stations, liked first */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Radio · Soprano<?php $this->stop() ?>

<h1 class="lib-title">Radio</h1>
<?php if ($groups === []): ?>
<p class="lib-empty">There are no stations.</p>
<?php endif ?>
<?php foreach ($groups as $heading => $stations): ?>
<?php $id = 'radio-' . substr(md5((string) $heading), 0, 8) ?>
<section class="lib-section" aria-labelledby="<?= $this->e($id) ?>">
    <h2 class="lib-h2" id="<?= $this->e($id) ?>"><?= $this->e((string) $heading) ?></h2>
    <?php /* The liked group repeats a station, so only its own country's card carries the anchor. */ ?>
    <?= $this->partial('radio/stations', ['stations' => $stations, 'anchors' => $heading !== 'Liked']) ?>
</section>
<?php endforeach ?>
