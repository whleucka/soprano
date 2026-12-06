<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, mixed>|null $remote a station or an episode playing in place of the queue */ ?>
<?php /** @var array<string, mixed>|null $now the track playing, with its list index */ ?>
<?php /** @var list<array<string, mixed>> $upcoming in the order they will play */ ?>
<?php /** @var int $more upcoming tracks past those listed */ ?>
<?php /** @var list<array<string, mixed>> $earlier played before the current one, nearest first */ ?>
<?php /** @var bool $shuffle */ ?>
<?php /** @var string $repeat */ ?>
<?php /** @var int $count */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Queue · Soprano<?php $this->stop() ?>
<?php $repeatLabel = ['off' => 'Repeat off', 'all' => 'Repeat all', 'one' => 'Repeat one'][$repeat] ?? 'Repeat off' ?>
<?php $row = fn (array $track, string $kind): string => $this->partial('player/queue-row', ['track' => $track, 'kind' => $kind]) ?>

<?php /* The player asks for the list again after every change to the queue
   or to what plays (soprano:queue), and this region swaps in place. */ ?>
<div id="queue-body" hx-get="/queue" hx-trigger="soprano:queue from:body" hx-select="#queue-body" hx-target="#queue-body" hx-swap="outerHTML" hx-nonce="<?= $this->e($this->cspNonce()) ?>">
<header class="lib-head q-head">
    <div class="lib-head-text">
        <h1 class="lib-title">Queue</h1>
        <?php if ($remote === null): ?>
        <p class="lib-meta"><?= $count ?> <?= $count === 1 ? 'track' : 'tracks' ?></p>
        <?php endif ?>
    </div>
    <?php /* A station or an episode has no queue to shuffle or repeat. */ ?>
    <?php if ($remote === null): ?>
    <div class="q-tools">
        <button class="btn btn-sm <?= $shuffle ? 'btn-primary' : 'btn-outline-secondary' ?>" type="button" data-queue="shuffle" aria-pressed="<?= $shuffle ? 'true' : 'false' ?>"><i class="bi bi-shuffle" aria-hidden="true"></i> Shuffle</button>
        <button class="btn btn-sm <?= $repeat !== 'off' ? 'btn-primary' : 'btn-outline-secondary' ?>" type="button" data-queue="repeat" title="Off, all, then one"><i class="bi <?= $repeat === 'one' ? 'bi-repeat-1' : 'bi-repeat' ?>" aria-hidden="true"></i> <?= $this->e($repeatLabel) ?></button>
        <?php if ($count > 1): ?>
        <button class="btn btn-sm btn-outline-secondary" type="button" data-queue="clear" title="Keep only the track playing"><i class="bi bi-x-circle" aria-hidden="true"></i> Clear the rest</button>
        <?php endif ?>
    </div>
    <?php endif ?>
</header>

<?php if ($remote !== null): ?>
<section class="lib-section q-remote" aria-labelledby="q-now">
    <h2 class="lib-h2" id="q-now">Now playing</h2>
    <?= $this->partial('player/queue-remote', ['remote' => $remote]) ?>
</section>
<?php elseif ($now === null): ?>
<p class="lib-empty">Nothing is queued. A play button on any track list starts one, and "Add to queue" on a track adds to it.</p>
<?php else: ?>
<section class="lib-section" aria-labelledby="q-now">
    <h2 class="lib-h2" id="q-now">Now playing</h2>
    <ol class="lib-tracks"><?= $row($now, 'now') ?></ol>
</section>

<section class="lib-section" aria-labelledby="q-next">
    <h2 class="lib-h2" id="q-next">Up next</h2>
    <?php if ($upcoming === []): ?>
    <p class="lib-empty"><?= $repeat === 'off' ? 'Nothing after this one.' : 'The queue starts again after this one.' ?></p>
    <?php else: ?>
    <ol class="lib-tracks"><?php foreach ($upcoming as $track): ?><?= $row($track, 'next') ?><?php endforeach ?></ol>
    <?php if ($more > 0): ?><p class="lib-meta">And <?= $more ?> more.</p><?php endif ?>
    <?php endif ?>
</section>

<?php if ($earlier !== []): ?>
<section class="lib-section" aria-labelledby="q-earlier">
    <h2 class="lib-h2" id="q-earlier">Earlier</h2>
    <ol class="lib-tracks"><?php foreach ($earlier as $track): ?><?= $row($track, 'earlier') ?><?php endforeach ?></ol>
</section>
<?php endif ?>
<?php endif ?>
</div>
