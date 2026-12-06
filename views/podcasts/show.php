<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php /** @var array<string, mixed> $show */ ?>
<?php /** @var list<array<string, mixed>> $episodes this page of them, newest first */ ?>
<?php /** @var int|null $next where the next page starts */ ?>
<?php /** @var string|null $problem ListenNotes could not answer: the kept snapshot is shown */ ?>
<?php /** @var string $here */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($show['title']) ?> · Soprano<?php $this->stop() ?>

<header class="lib-head">
    <?= $this->partial('partials/library/cover', ['src' => $show['art'], 'alt' => '', 'size' => 'lg', 'icon' => 'bi-mic']) ?>
    <div class="lib-head-text">
        <p class="lib-kind"><a href="/podcasts">Podcast</a></p>
        <h1 class="lib-title"><?= $this->e($show['title']) ?></h1>
        <p class="lib-meta"><?= $this->e($show['publisher']) ?><?php if ($show['total_episodes'] > 0): ?> · <?= $show['total_episodes'] ?> episodes<?php endif ?></p>
        <div class="lib-actions">
            <?= $this->partial('partials/library/heart', ['action' => "/podcasts/{$show['hash']}/like", 'liked' => $show['liked'], 'label' => $show['title'], 'back' => $here]) ?>
        </div>
    </div>
</header>
<?php if ($show['description'] !== ''): ?>
<?php /* A long one shows three lines, and the rest on asking: a <details>
   opens it without a script. A short one is just said. */ ?>
<?php if (mb_strlen($show['description']) > 240): ?>
<details class="pod-about">
    <summary><span class="pod-about-text"><?= $this->e($show['description']) ?></span><span class="pod-about-more" aria-hidden="true">More</span></summary>
</details>
<?php else: ?>
<p class="pod-about"><?= $this->e($show['description']) ?></p>
<?php endif ?>
<?php endif ?>
<?php if ($problem !== null): ?>
<div class="alert alert-secondary" role="status"><?= $this->e($problem) ?></div>
<?php endif ?>

<?php if ($episodes !== []): ?>
<section class="lib-section" aria-labelledby="episodes">
    <h2 class="lib-h2" id="episodes">Episodes</h2>
    <ol class="pod-episodes">
        <?php foreach ($episodes as $episode): ?>
        <li class="pod-episode">
            <button class="pod-play" type="button" data-play="/player/play/episode/<?= $this->e($episode['id']) ?>" data-track="<?= $this->e($episode['id']) ?>" title="<?= $episode['progress'] !== null ? 'Resume' : 'Play' ?>"><i class="bi bi-play-fill" aria-hidden="true"></i><span class="visually-hidden"><?= $episode['progress'] !== null ? 'Resume' : 'Play' ?> <?= $this->e($episode['title']) ?></span></button>
            <div class="pod-episode-text">
            <span class="pod-episode-title"><?= $this->e($episode['title']) ?></span>
            <span class="lib-card-meta">
                <?= $this->e($episode['published'] ?? '') ?><?php if ($episode['length_sec'] !== null): ?> · <?= $this->e($media->runtime($episode['length_sec'] * 1000)) ?><?php endif ?>
                <?php if ($episode['progress'] !== null): ?> · <?= $episode['progress']['left_min'] ?> min left<?php endif ?>
            </span>
            <?php if ($episode['progress'] !== null): ?>
            <progress class="pod-bar" max="100" value="<?= $episode['progress']['percent'] ?>"><?= $episode['progress']['percent'] ?>%</progress>
            <?php endif ?>
            <?php if ($episode['description'] !== ''): ?>
            <p class="pod-episode-description"><?= $this->e(mb_strimwidth($episode['description'], 0, 280, '…')) ?></p>
            <?php endif ?>
            </div>
        </li>
        <?php endforeach ?>
    </ol>
    <?php if ($next !== null): ?>
    <p class="pod-older"><a class="btn btn-outline-secondary" href="/podcasts/<?= $this->e($show['hash']) ?>?next=<?= $next ?>">Older episodes</a></p>
    <?php endif ?>
</section>
<?php elseif ($problem === null): ?>
<p class="lib-empty">No episodes.</p>
<?php endif ?>
