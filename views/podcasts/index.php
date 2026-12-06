<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array{id: int, name: string}> $genres */ ?>
<?php /** @var string|null $problem why ListenNotes cannot answer, if it cannot */ ?>
<?php /** @var list<array<string, mixed>> $liked */ ?>
<?php /** @var list<array<string, mixed>> $progress */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Podcasts · Soprano<?php $this->stop() ?>

<h1 class="lib-title">Podcasts</h1>
<?php if ($problem !== null): ?>
<div class="alert alert-secondary" role="status"><?= $this->e($problem) ?></div>
<?php else: ?>
<div class="pod-tools">
    <?= $this->partial('podcasts/search-form', ['query' => '']) ?>
    <?php /* Echo's "just listen": an episode ListenNotes picks at random. */ ?>
    <button class="btn btn-outline-secondary" type="button" data-play="/player/just-listen"><i class="bi bi-shuffle" aria-hidden="true"></i> Just listen</button>
</div>
<section class="lib-section" aria-labelledby="discover">
    <h2 class="lib-h2" id="discover"><a href="/podcasts/best">Best podcasts</a></h2>
    <ul class="pod-genres">
        <?php foreach ($genres as $genre): ?>
        <li><a class="btn btn-sm btn-outline-secondary" href="/podcasts/best?genre=<?= $genre['id'] ?>"><?= $this->e($genre['name']) ?></a></li>
        <?php endforeach ?>
    </ul>
</section>
<?php endif ?>

<?php if ($progress !== []): ?>
<section class="lib-section" aria-labelledby="continue">
    <h2 class="lib-h2" id="continue">Continue listening</h2>
    <?= $this->partial('podcasts/progress', ['episodes' => $progress, 'back' => '/podcasts']) ?>
</section>
<?php endif ?>

<section class="lib-section" aria-labelledby="liked-shows">
    <h2 class="lib-h2" id="liked-shows">Your podcasts</h2>
    <?php if ($liked === []): ?>
    <p class="lib-empty">Shows you like gather here.</p>
    <?php else: ?>
    <?= $this->partial('podcasts/shows', ['shows' => $liked]) ?>
    <?php endif ?>
</section>
