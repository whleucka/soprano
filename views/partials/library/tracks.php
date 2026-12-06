<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array{id: int, hash: string, title: string, disc: ?int, number: ?int, length_ms: ?int, artist: string, artist_hash: string, album: string, album_hash: string, cover: ?string, liked: bool}> $tracks */ ?>
<?php /** @var string $back the page the hearts come back to */ ?>
<?php /** @var string|null $albumArtist on an album page: a track by someone else names them */ ?>
<?php /** @var bool $showAlbum a list across albums names each track's album */ ?>
<?php /** @var bool $discs more than one disc: a heading before each */ ?>
<?php /** @var array<int, int> $plays track id => plays, for a most-played list */ ?>
<?php /** @var string|null $removeFrom on a playlist's page: its hash, for each track's remove button */ ?>
<?php /** @var array<int, ?string> $who track id => who played it last, for the household's listening */ ?>
<?php /** @var \App\Player\Listings $listings */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php /** @var string $source what plays from this list count as from (NowPlaying::SOURCE), e.g. "album:{hash}" */ ?>
<?php $albumArtist ??= null ?>
<?php $showAlbum ??= false ?>
<?php $discs ??= false ?>
<?php $plays ??= [] ?>
<?php $who ??= [] ?>
<?php $removeFrom ??= null ?>
<?php $source ??= 'list' ?>
<?php /** @var bool $playAll a Play button over the list; a page with its own leaves it off */ ?>
<?php $playAll ??= true ?>
<?php $disc = null ?>
<?php /* The list is remembered as shown, so each play button plays this list
   from its row (Player\Listings); the player module (public/js/player)
   answers the buttons. */ ?>
<?php $playUrl = $tracks === [] ? null : '/player/play/list/' . $listings->remember($source, array_column($tracks, 'id')) ?>
<?php if ($playUrl !== null && $playAll): ?>
<p class="lib-play-all">
    <button class="btn btn-primary btn-sm" type="button" data-play="<?= $this->e($playUrl) ?>" data-index="0"><i class="bi bi-play-fill" aria-hidden="true"></i> Play</button>
</p>
<?php endif ?>
<?php /* A row, in Echo's shape (P6e): the heart, the cover (or, on an album's
   own page, the number), the title over who made it, the length, and one menu
   for everything else. The cover and the title both play from this row; the
   track's own page moved into the menu. */ ?>
<?php $numbered = !$showAlbum && $plays === [] ?>
<ol class="lib-tracks">
    <?php foreach ($tracks as $i => $track): ?>
    <?php if ($discs && ($track['disc'] ?? 1) !== $disc): $disc = $track['disc'] ?? 1 ?>
    <li class="lib-disc">Disc <?= $this->e($disc) ?></li>
    <?php endif ?>
    <?php $art = $numbered ? null : $media->url($track['cover']) ?>
    <li class="lib-track">
        <?= $this->partial('partials/library/heart', ['action' => "/track/{$track['hash']}/like", 'liked' => $track['liked'], 'label' => $track['title'], 'back' => $back, 'plain' => true, 'track' => $track['hash']]) ?>
        <button class="lib-track-play<?= $numbered ? '' : ' lib-track-thumb' ?>" type="button" data-play="<?= $this->e((string) $playUrl) ?>" data-index="<?= $i ?>" data-track="<?= $this->e($track['hash']) ?>" title="Play" tabindex="-1" aria-hidden="true">
            <?php if ($numbered): ?>
            <span class="lib-track-n"><?= $this->e($track['number'] ?? '') ?></span>
            <?php elseif ($art !== null): ?>
            <img class="lib-track-cover" src="<?= $this->e($art) ?>" alt="" width="44" height="44" loading="lazy">
            <?php else: ?>
            <span class="lib-track-cover lib-track-cover-none"><i class="bi bi-music-note"></i></span>
            <?php endif ?>
            <i class="bi bi-play-fill"></i>
        </button>
        <div class="lib-track-text">
            <button class="lib-track-name" type="button" data-play="<?= $this->e((string) $playUrl) ?>" data-index="<?= $i ?>" data-track="<?= $this->e($track['hash']) ?>"><span class="visually-hidden">Play </span><?= $this->e($track['title']) ?></button>
            <?php if ($albumArtist === null || $track['artist'] !== $albumArtist): ?>
            <span class="lib-track-by"><a href="/artist/<?= $this->e($track['artist_hash']) ?>"><?= $this->e($track['artist']) ?></a><?php if ($showAlbum): ?> · <a href="/album/<?= $this->e($track['album_hash']) ?>"><?= $this->e($track['album']) ?></a><?php endif ?></span>
            <?php elseif ($showAlbum): ?>
            <span class="lib-track-by"><a href="/album/<?= $this->e($track['album_hash']) ?>"><?= $this->e($track['album']) ?></a></span>
            <?php endif ?>
        </div>
        <?php if (($who[$track['id']] ?? null) !== null): ?>
        <span class="lib-track-who" title="Played last by"><i class="bi bi-person" aria-hidden="true"></i> <?= $this->e($who[$track['id']]) ?></span>
        <?php endif ?>
        <?php if (isset($plays[$track['id']])): ?>
        <span class="lib-track-plays" title="<?= $this->e($plays[$track['id']]) ?> <?= $plays[$track['id']] === 1 ? 'play' : 'plays' ?>"><i class="bi bi-play-fill" aria-hidden="true"></i> <?= $this->e($plays[$track['id']]) ?><span class="visually-hidden"> <?= $plays[$track['id']] === 1 ? 'play' : 'plays' ?></span></span>
        <?php endif ?>
        <span class="lib-track-len"><?= $this->e(\App\View\Media::duration($track['length_ms'])) ?></span>
        <div class="dropdown lib-track-menu">
            <button class="lib-track-more" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="More"><i class="bi bi-three-dots-vertical" aria-hidden="true"></i><span class="visually-hidden">More for <?= $this->e($track['title']) ?></span></button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><button class="dropdown-item" type="button" data-queue="add" data-next="1" data-track="<?= $this->e($track['hash']) ?>"><i class="bi bi-arrow-return-right" aria-hidden="true"></i> Play next</button></li>
                <li><button class="dropdown-item" type="button" data-queue="add" data-next="0" data-track="<?= $this->e($track['hash']) ?>"><i class="bi bi-list-ol" aria-hidden="true"></i> Add to queue</button></li>
                <li><a class="dropdown-item" href="/playlists/add?src=track&amp;ref=<?= $this->e($track['hash']) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add to a playlist</a></li>
                <?php if ($removeFrom !== null): ?>
                <li>
                    <form method="post" action="/playlists/<?= $this->e($removeFrom) ?>/remove">
                        <?= $this->csrf() ?>
                        <input type="hidden" name="track" value="<?= $this->e($track['hash']) ?>">
                        <button class="dropdown-item" type="submit"><i class="bi bi-dash-lg" aria-hidden="true"></i> Take off this playlist</button>
                    </form>
                </li>
                <?php endif ?>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="/artist/<?= $this->e($track['artist_hash']) ?>"><i class="bi bi-person" aria-hidden="true"></i> Go to artist</a></li>
                <li><a class="dropdown-item" href="/album/<?= $this->e($track['album_hash']) ?>"><i class="bi bi-disc" aria-hidden="true"></i> Go to album</a></li>
                <li><a class="dropdown-item" href="/track/<?= $this->e($track['hash']) ?>"><i class="bi bi-info-circle" aria-hidden="true"></i> Track details</a></li>
            </ul>
        </div>
    </li>
    <?php endforeach ?>
</ol>
