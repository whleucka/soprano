<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, mixed> $track a queue card, with its place in the list as `index` */ ?>
<?php /** @var string $kind now, next or earlier */ ?>
<?php /** @var \App\View\Media $media */ ?>
    <?php /* A track row in the shape the lists use (P6e): the cover and the
       title both play it now, a menu goes to what the track is on, and a
       cross takes it off. A phone's tap on the row plays it, so the menu is
       its only way to the artist and the album. No "Play next" or "Add to
       queue": it is in the queue already. */ ?>
    <li class="lib-track q-row q-<?= $this->e($kind) ?>">
        <button class="lib-track-play lib-track-thumb" type="button" data-queue="jump" data-index="<?= $this->e($track['index']) ?>" data-track="<?= $this->e($track['hash']) ?>" title="Play this now" tabindex="-1" aria-hidden="true">
            <?= $this->partial('partials/library/cover', ['key' => $track['cover'], 'size' => 'thumb', 'icon' => 'bi-music-note']) ?>
            <i class="bi bi-play-fill"></i>
        </button>
        <div class="lib-track-text">
            <button class="lib-track-name" type="button" data-queue="jump" data-index="<?= $this->e($track['index']) ?>" data-track="<?= $this->e($track['hash']) ?>"><span class="visually-hidden">Play now: </span><?= $this->e($track['title']) ?></button>
            <span class="lib-track-by"><a href="/artist/<?= $this->e($track['artist_hash']) ?>"><?= $this->e($track['artist']) ?></a> · <a href="/album/<?= $this->e($track['album_hash']) ?>"><?= $this->e($track['album']) ?></a></span>
        </div>
        <span class="lib-track-len"><?= $this->e($media->duration($track['length_ms'])) ?></span>
        <div class="dropdown lib-track-menu">
            <button class="lib-track-more" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="More"><i class="bi bi-three-dots-vertical" aria-hidden="true"></i><span class="visually-hidden">More for <?= $this->e($track['title']) ?></span></button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><a class="dropdown-item" href="/playlists/add?src=track&amp;ref=<?= $this->e($track['hash']) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add to a playlist</a></li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="/artist/<?= $this->e($track['artist_hash']) ?>"><i class="bi bi-person" aria-hidden="true"></i> Go to artist</a></li>
                <li><a class="dropdown-item" href="/album/<?= $this->e($track['album_hash']) ?>"><i class="bi bi-disc" aria-hidden="true"></i> Go to album</a></li>
                <li><a class="dropdown-item" href="/track/<?= $this->e($track['hash']) ?>"><i class="bi bi-info-circle" aria-hidden="true"></i> Track details</a></li>
            </ul>
        </div>
        <?php if ($kind !== 'now'): ?>
        <button class="lib-track-more" type="button" data-queue="remove" data-track="<?= $this->e($track['hash']) ?>" title="Take off the queue"><i class="bi bi-x-lg" aria-hidden="true"></i><span class="visually-hidden">Take <?= $this->e($track['title']) ?> off the queue</span></button>
        <?php else: ?>
        <span class="lib-track-more q-spacer" aria-hidden="true"><i class="bi bi-x-lg"></i></span>
        <?php endif ?>
    </li>
