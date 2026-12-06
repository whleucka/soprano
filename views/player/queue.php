<?php /** @var \App\View\Template $this */ ?>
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
<?php $row = function (array $track, string $kind) use ($media): string {
    ob_start() ?>
    <?php /* A track row in the shape the lists use (P6e): the cover and the
       title both play it now, and a cross takes it off. */ ?>
    <?php $art = $media->url($track['cover']) ?>
    <li class="lib-track q-row q-<?= $this->e($kind) ?>">
        <button class="lib-track-play lib-track-thumb" type="button" data-queue="jump" data-index="<?= $this->e($track['index']) ?>" data-track="<?= $this->e($track['hash']) ?>" title="Play this now" tabindex="-1" aria-hidden="true">
            <?php if ($art !== null): ?>
            <img class="lib-track-cover" src="<?= $this->e($art) ?>" alt="" width="44" height="44" loading="lazy">
            <?php else: ?>
            <span class="lib-track-cover lib-track-cover-none"><i class="bi bi-music-note"></i></span>
            <?php endif ?>
            <i class="bi bi-play-fill"></i>
        </button>
        <div class="lib-track-text">
            <button class="lib-track-name" type="button" data-queue="jump" data-index="<?= $this->e($track['index']) ?>" data-track="<?= $this->e($track['hash']) ?>"><span class="visually-hidden">Play now: </span><?= $this->e($track['title']) ?></button>
            <span class="lib-track-by"><a href="/artist/<?= $this->e($track['artist_hash']) ?>"><?= $this->e($track['artist']) ?></a> · <a href="/album/<?= $this->e($track['album_hash']) ?>"><?= $this->e($track['album']) ?></a></span>
        </div>
        <span class="lib-track-len"><?= $this->e(\App\View\Media::duration($track['length_ms'])) ?></span>
        <?php if ($kind !== 'now'): ?>
        <button class="lib-track-more" type="button" data-queue="remove" data-track="<?= $this->e($track['hash']) ?>" title="Take off the queue"><i class="bi bi-x-lg" aria-hidden="true"></i><span class="visually-hidden">Take <?= $this->e($track['title']) ?> off the queue</span></button>
        <?php else: ?>
        <span class="lib-track-more q-spacer" aria-hidden="true"><i class="bi bi-x-lg"></i></span>
        <?php endif ?>
    </li>
    <?php return (string) ob_get_clean();
} ?>

<?php /* The player asks for the list again after every change to the queue
   or to what plays (soprano:queue), and this region swaps in place. */ ?>
<div id="queue-body" hx-get="/queue" hx-trigger="soprano:queue from:body" hx-select="#queue-body" hx-target="#queue-body" hx-swap="outerHTML" hx-nonce="<?= $this->e($this->cspNonce()) ?>">
<header class="lib-head q-head">
    <div class="lib-head-text">
        <h1 class="lib-title">Queue</h1>
        <p class="lib-meta"><?= $count ?> <?= $count === 1 ? 'track' : 'tracks' ?></p>
    </div>
    <div class="q-tools">
        <button class="btn btn-sm <?= $shuffle ? 'btn-primary' : 'btn-outline-secondary' ?>" type="button" data-queue="shuffle" aria-pressed="<?= $shuffle ? 'true' : 'false' ?>"><i class="bi bi-shuffle" aria-hidden="true"></i> Shuffle</button>
        <button class="btn btn-sm <?= $repeat !== 'off' ? 'btn-primary' : 'btn-outline-secondary' ?>" type="button" data-queue="repeat" title="Off, all, then one"><i class="bi <?= $repeat === 'one' ? 'bi-repeat-1' : 'bi-repeat' ?>" aria-hidden="true"></i> <?= $this->e($repeatLabel) ?></button>
        <?php if ($count > 1): ?>
        <button class="btn btn-sm btn-outline-secondary" type="button" data-queue="clear" title="Keep only the track playing"><i class="bi bi-x-circle" aria-hidden="true"></i> Clear the rest</button>
        <?php endif ?>
    </div>
</header>

<?php if ($now === null): ?>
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
