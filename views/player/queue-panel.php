<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, mixed>|null $remote a station or an episode playing in place of the queue */ ?>
<?php /** @var array<string, mixed>|null $now the track playing, with its list index */ ?>
<?php /** @var list<array<string, mixed>> $upcoming in the order they will play */ ?>
<?php /** @var int $more upcoming tracks past those listed */ ?>
<?php /** @var list<array<string, mixed>> $earlier */ ?>
<?php /** @var bool $shuffle */ ?>
<?php /** @var string $repeat */ ?>
<?php /** @var int $count */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php /* The queue beside the page, Echo's way (P6e): what is playing, large,
   with the queue's own buttons under it, then what comes next. Its buttons
   are the queue page's (data-queue), answered by the player. Earlier tracks
   are left to the page. */ ?>
<?php $repeatLabel = ['off' => 'Repeat off', 'all' => 'Repeat all', 'one' => 'Repeat one'][$repeat] ?? 'Repeat off' ?>
<?php if ($remote !== null): ?>
<?= $this->partial('player/queue-remote', ['remote' => $remote]) ?>
<?php elseif ($now === null): ?>
<p class="qp-empty">Nothing is queued. Play something and it shows here.</p>
<?php else: ?>
<?php $art = $media->url($now['cover']) ?>
<div class="qp-now">
    <a class="qp-now-art" href="/album/<?= $this->e($now['album_hash']) ?>" tabindex="-1" aria-hidden="true">
        <?php if ($art !== null): ?>
        <img src="<?= $this->e($art) ?>" alt="" width="96" height="96">
        <?php else: ?>
        <span class="lib-track-cover-none"><i class="bi bi-music-note"></i></span>
        <?php endif ?>
    </a>
    <div class="qp-now-text">
        <a class="qp-now-title" href="/track/<?= $this->e($now['hash']) ?>"><?= $this->e($now['title']) ?></a>
        <a class="qp-now-by" href="/artist/<?= $this->e($now['artist_hash']) ?>"><?= $this->e($now['artist']) ?></a>
        <a class="qp-now-album" href="/album/<?= $this->e($now['album_hash']) ?>"><?= $this->e($now['album']) ?></a>
    </div>
</div>
<div class="qp-tools">
    <button class="qp-tool" type="button" data-queue="shuffle" aria-pressed="<?= $shuffle ? 'true' : 'false' ?>" title="Shuffle"><i class="bi bi-shuffle" aria-hidden="true"></i><span class="visually-hidden">Shuffle</span></button>
    <button class="qp-tool" type="button" data-queue="repeat" aria-pressed="<?= $repeat !== 'off' ? 'true' : 'false' ?>" title="<?= $this->e($repeatLabel) ?>: off, all, then one"><i class="bi <?= $repeat === 'one' ? 'bi-repeat-1' : 'bi-repeat' ?>" aria-hidden="true"></i><span class="visually-hidden"><?= $this->e($repeatLabel) ?></span></button>
    <?php if ($count > 1): ?>
    <button class="qp-tool qp-tool-danger" type="button" data-queue="clear" title="Clear the rest: keep only the track playing"><i class="bi bi-trash3" aria-hidden="true"></i><span class="visually-hidden">Clear the rest</span></button>
    <?php endif ?>
    <a class="qp-tool qp-tool-page" href="/queue" title="The whole queue, with what played before"><?= $count ?> <?= $count === 1 ? 'track' : 'tracks' ?></a>
</div>
<?php if ($upcoming === []): ?>
<p class="qp-empty"><?= $repeat === 'off' ? 'Nothing after this one.' : 'The queue starts again after this one.' ?></p>
<?php else: ?>
<h2 class="visually-hidden">Up next</h2>
<ol class="lib-tracks qp-list"><?php foreach ($upcoming as $track): ?><?= $this->partial('player/queue-row', ['track' => $track, 'kind' => 'next']) ?><?php endforeach ?></ol>
<?php if ($more > 0): ?><p class="qp-empty">And <?= $more ?> more. <a href="/queue">The whole queue</a></p><?php endif ?>
<?php endif ?>
<?php endif ?>
