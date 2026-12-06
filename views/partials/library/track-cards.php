<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array{id: int, hash: string, title: string, disc: ?int, number: ?int, length_ms: ?int, artist: string, artist_hash: string, album: string, album_hash: string, cover: ?string, liked: bool}> $tracks */ ?>
<?php /** @var array<int, ?string> $who track id => who played it last */ ?>
<?php /** @var array<int, int> $plays track id => plays */ ?>
<?php /** @var string $source what plays from this row count as from */ ?>
<?php /** @var \App\Player\Listings $listings */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php $who ??= [] ?>
<?php $plays ??= [] ?>
<?php /* Tracks as cards in one sideways row, as Echo's home shows them: the
   cover plays the row from that card, and the full list, with each track's
   heart and menu, is the section's own page. */ ?>
<?php $playUrl = $tracks === [] ? null : '/player/play/list/' . $listings->remember($source, array_column($tracks, 'id')) ?>
<ul class="lib-row">
    <?php foreach ($tracks as $i => $track): ?>
    <?php $art = $media->url($track['cover']) ?>
    <li class="lib-tcard">
        <button class="lib-tcard-play" type="button" data-play="<?= $this->e((string) $playUrl) ?>" data-index="<?= $i ?>" data-track="<?= $this->e($track['hash']) ?>">
            <?php if ($art !== null): ?>
            <img class="lib-cover lib-cover-sm" src="<?= $this->e($art) ?>" alt="" loading="lazy">
            <?php else: ?>
            <span class="lib-cover lib-cover-sm lib-cover-none" aria-hidden="true"><i class="bi bi-music-note"></i></span>
            <?php endif ?>
            <i class="bi bi-play-circle-fill lib-tcard-mark" aria-hidden="true"></i>
            <i class="bi bi-volume-up-fill lib-now-mark" aria-hidden="true"></i>
            <span class="lib-card-title"><span class="visually-hidden">Play </span><?= $this->e($track['title']) ?></span>
            <?php if (($who[$track['id']] ?? null) !== null): ?>
            <span class="lib-tcard-tag"><i class="bi bi-clock-history" aria-hidden="true"></i> <?= $this->e($who[$track['id']]) ?></span>
            <?php elseif (isset($plays[$track['id']])): ?>
            <span class="lib-tcard-tag"><?= $this->e($plays[$track['id']]) ?> <?= $plays[$track['id']] === 1 ? 'play' : 'plays' ?></span>
            <?php endif ?>
        </button>
        <a class="lib-card-meta" href="/artist/<?= $this->e($track['artist_hash']) ?>"><?= $this->e($track['artist']) ?></a>
        <a class="lib-card-meta" href="/album/<?= $this->e($track['album_hash']) ?>"><?= $this->e($track['album']) ?></a>
    </li>
    <?php endforeach ?>
</ul>
