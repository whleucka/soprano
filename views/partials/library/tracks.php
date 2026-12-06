<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array{id: int, hash: string, title: string, disc: ?int, number: ?int, length_ms: ?int, artist: string, artist_hash: string, album: string, album_hash: string, liked: bool}> $tracks */ ?>
<?php /** @var string $back the page the hearts come back to */ ?>
<?php /** @var string|null $albumArtist on an album page: a track by someone else names them */ ?>
<?php /** @var bool $showAlbum a list across albums names each track's album */ ?>
<?php /** @var bool $discs more than one disc: a heading before each */ ?>
<?php /** @var array<int, int> $plays track id => plays, for a most-played list */ ?>
<?php /** @var string|null $removeFrom on a playlist's page: its hash, for each track's remove button */ ?>
<?php /** @var array<int, ?string> $who track id => who played it last, for the household's listening */ ?>
<?php /** @var \App\Player\Listings $listings */ ?>
<?php /** @var string $source what plays from this list count as from (NowPlaying::SOURCE), e.g. "album:{hash}" */ ?>
<?php $albumArtist ??= null ?>
<?php $showAlbum ??= false ?>
<?php $discs ??= false ?>
<?php $plays ??= [] ?>
<?php $who ??= [] ?>
<?php $removeFrom ??= null ?>
<?php $source ??= 'list' ?>
<?php $disc = null ?>
<?php /* The list is remembered as shown, so each play button plays this list
   from its row (Player\Listings); the player module (public/js/player)
   answers the buttons. */ ?>
<?php $playUrl = $tracks === [] ? null : '/player/play/list/' . $listings->remember($source, array_column($tracks, 'id')) ?>
<?php if ($playUrl !== null): ?>
<p class="lib-play-all">
    <button class="btn btn-primary btn-sm" type="button" data-play="<?= $this->e($playUrl) ?>" data-index="0"><i class="bi bi-play-fill" aria-hidden="true"></i> Play</button>
</p>
<?php endif ?>
<ol class="lib-tracks">
    <?php foreach ($tracks as $i => $track): ?>
    <?php if ($discs && ($track['disc'] ?? 1) !== $disc): $disc = $track['disc'] ?? 1 ?>
    <li class="lib-disc">Disc <?= $this->e($disc) ?></li>
    <?php endif ?>
    <li class="lib-track">
        <button class="lib-track-play" type="button" data-play="<?= $this->e((string) $playUrl) ?>" data-index="<?= $i ?>" data-track="<?= $this->e($track['hash']) ?>" title="Play from here">
            <span class="lib-track-n"><?= $this->e($showAlbum || $plays !== [] ? $i + 1 : ($track['number'] ?? '')) ?></span>
            <i class="bi bi-play-fill" aria-hidden="true"></i><span class="visually-hidden">Play <?= $this->e($track['title']) ?></span>
        </button>
        <span class="lib-track-title">
            <a href="/track/<?= $this->e($track['hash']) ?>"><?= $this->e($track['title']) ?></a>
            <?php if ($albumArtist === null || $track['artist'] !== $albumArtist): ?>
            <span class="lib-track-by"><a href="/artist/<?= $this->e($track['artist_hash']) ?>"><?= $this->e($track['artist']) ?></a><?php if ($showAlbum): ?> · <a href="/album/<?= $this->e($track['album_hash']) ?>"><?= $this->e($track['album']) ?></a><?php endif ?></span>
            <?php elseif ($showAlbum): ?>
            <span class="lib-track-by"><a href="/album/<?= $this->e($track['album_hash']) ?>"><?= $this->e($track['album']) ?></a></span>
            <?php endif ?>
        </span>
        <?php if (($who[$track['id']] ?? null) !== null): ?>
        <span class="lib-track-who" title="Played last by"><i class="bi bi-person" aria-hidden="true"></i> <?= $this->e($who[$track['id']]) ?></span>
        <?php endif ?>
        <?php if (isset($plays[$track['id']])): ?>
        <span class="lib-track-plays"><?= $this->e($plays[$track['id']]) ?> <?= $plays[$track['id']] === 1 ? 'play' : 'plays' ?></span>
        <?php endif ?>
        <span class="lib-track-len"><?= $this->e(\App\View\Media::duration($track['length_ms'])) ?></span>
        <?= $this->partial('partials/library/heart', ['action' => "/track/{$track['hash']}/like", 'liked' => $track['liked'], 'label' => $track['title'], 'back' => $back]) ?>
        <div class="dropdown">
            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Queue"><i class="bi bi-list-ul" aria-hidden="true"></i><span class="visually-hidden">Queue <?= $this->e($track['title']) ?></span></button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><button class="dropdown-item" type="button" data-queue="add" data-next="1" data-track="<?= $this->e($track['hash']) ?>"><i class="bi bi-arrow-return-right" aria-hidden="true"></i> Play next</button></li>
                <li><button class="dropdown-item" type="button" data-queue="add" data-next="0" data-track="<?= $this->e($track['hash']) ?>"><i class="bi bi-plus-square" aria-hidden="true"></i> Add to queue</button></li>
            </ul>
        </div>
        <a class="btn btn-sm btn-outline-secondary" href="/playlists/add?src=track&amp;ref=<?= $this->e($track['hash']) ?>" title="Add to a playlist"><i class="bi bi-plus-lg" aria-hidden="true"></i><span class="visually-hidden">Add <?= $this->e($track['title']) ?> to a playlist</span></a>
        <?php if ($removeFrom !== null): ?>
        <form method="post" action="/playlists/<?= $this->e($removeFrom) ?>/remove">
            <?= $this->csrf() ?>
            <input type="hidden" name="track" value="<?= $this->e($track['hash']) ?>">
            <button class="btn btn-sm btn-outline-secondary" type="submit" title="Take off this playlist"><i class="bi bi-dash-lg" aria-hidden="true"></i><span class="visually-hidden">Take <?= $this->e($track['title']) ?> off this playlist</span></button>
        </form>
        <?php endif ?>
    </li>
    <?php endforeach ?>
</ol>
