<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, mixed> $track a queue card, with its place in the list as `index` */ ?>
<?php /** @var string $kind now, next or earlier */ ?>
<?php /** @var \App\View\Media $media */ ?>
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
