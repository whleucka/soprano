<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php /** @var \App\Entities\Playlist $playlist */ ?>
<?php /** @var bool $owned */ ?>
<?php /** @var string $owner */ ?>
<?php /** @var bool $manage may rename, delete and share */ ?>
<?php /** @var bool $member owns or joined it, so may add and take out tracks */ ?>
<?php /** @var list<array<string, mixed>> $tracks the first batch */ ?>
<?php /** @var int $count every track on it, not only this batch */ ?>
<?php /** @var string $playUrl */ ?>
<?php /** @var string|null $more */ ?>
<?php /** @var list<array{user_id: int, username: string, joined_at: string}> $members */ ?>
<?php /** @var string|null $invite the live invite link, to the owner */ ?>
<?php /** @var string|null $error a rename refused */ ?>
<?php /** @var string $name */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($playlist->name) ?> · Soprano<?php $this->stop() ?>
<?php $base = "/playlists/{$playlist->hash}" ?>
<?php /** @var int $length the list's running time, in ms */ ?>

<header class="lib-head">
    <?= $this->partial('partials/library/cover', ['key' => null, 'size' => 'lg', 'icon' => 'bi-music-note-list']) ?>
    <div class="lib-head-text">
        <p class="lib-kind"><a href="/playlists">Playlist</a><?php if ($playlist->isGenerated()): ?> · made for you<?php endif ?></p>
        <h1 class="lib-title"><?= $this->e($playlist->name) ?></h1>
        <p class="lib-meta">
            <?php if (!$owned): ?>By <a href="/user/<?= $this->e($owner) ?>"><?= $this->e($owner) ?></a> · <?php endif ?>
            <?= $this->e($count) ?> <?= $count === 1 ? 'track' : 'tracks' ?>
            · <?= $this->e($media->runtime($length)) ?>
        </p>
        <div class="lib-actions">
            <?php if ($manage): ?>
            <details class="pl-rename"<?= $error !== null ? ' open' : '' ?>>
                <summary class="btn btn-sm btn-outline-secondary">Rename</summary>
                <?= $this->partial('playlists/name-form', ['action' => "{$base}/rename", 'button' => 'Save', 'name' => $name, 'error' => $error]) ?>
            </details>
            <details class="pl-delete">
                <summary class="btn btn-sm btn-outline-danger">Delete</summary>
                <form method="post" action="<?= $this->e("{$base}/delete") ?>">
                    <?= $this->csrf() ?>
                    <p class="form-text">Delete &ldquo;<?= $this->e($playlist->name) ?>&rdquo; for everyone in it? The tracks stay in the library.</p>
                    <button class="btn btn-sm btn-danger" type="submit">Delete playlist</button>
                </form>
            </details>
            <?php elseif ($member && !$owned): ?>
            <form method="post" action="<?= $this->e("{$base}/leave") ?>">
                <?= $this->csrf() ?>
                <button class="btn btn-sm btn-outline-secondary" type="submit">Leave</button>
            </form>
            <?php endif ?>
        </div>
    </div>
</header>

<?php if ($tracks === []): ?>
<p class="lib-empty">No tracks yet. The <i class="bi bi-plus-lg" aria-hidden="true"></i><span class="visually-hidden">add</span> beside any track, album or artist puts them here.</p>
<?php else: ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => $base, 'showAlbum' => true, 'removeFrom' => $member ? $playlist->hash : null, 'source' => "playlist:{$playlist->hash}", 'playUrl' => $playUrl, 'more' => $more]) ?>
<?php if ($count > \App\Player\Listings::MAX_TRACKS): ?>
<p class="lib-empty">The first <?= $this->e(number_format(\App\Player\Listings::MAX_TRACKS)) ?> are listed, as many as play in a row.</p>
<?php endif ?>
<?php endif ?>

<?php if ($manage): ?>
<section class="lib-section" id="sharing" aria-labelledby="sharing-h">
    <h2 class="lib-h2" id="sharing-h">Sharing</h2>
    <form class="mb-3" method="post" action="<?= $this->e("{$base}/public") ?>">
        <?= $this->csrf() ?>
        <input type="hidden" name="public" value="<?= $playlist->public ? '0' : '1' ?>">
        <?php if ($playlist->public): ?>
        <p>On <a href="/user/<?= $this->e($owner) ?>">your profile</a>: anyone signed in can open and play it, not change it.</p>
        <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-eye-slash" aria-hidden="true"></i> Take off my profile</button>
        <?php else: ?>
        <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-person-badge" aria-hidden="true"></i> Show on my profile</button>
        <?php endif ?>
    </form>
    <?php if ($invite !== null): ?>
    <p>Anyone signed in who opens this link can join, and add and take out tracks:</p>
    <p><input class="form-control pl-invite" type="text" readonly value="<?= $this->e($invite) ?>" aria-label="Invite link"></p>
    <div class="lib-actions">
        <form method="post" action="<?= $this->e("{$base}/invite") ?>"><?= $this->csrf() ?><button class="btn btn-sm btn-outline-secondary" type="submit">New link</button></form>
        <form method="post" action="<?= $this->e("{$base}/invite/off") ?>"><?= $this->csrf() ?><button class="btn btn-sm btn-outline-secondary" type="submit">Turn the link off</button></form>
    </div>
    <p class="form-text">A new link stops the old one working. Turning it off keeps who has joined.</p>
    <?php else: ?>
    <form method="post" action="<?= $this->e("{$base}/invite") ?>"><?= $this->csrf() ?><button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-link-45deg" aria-hidden="true"></i> Make an invite link</button></form>
    <?php endif ?>

    <?php if ($members !== []): ?>
    <h3 class="lib-h3">In it with you</h3>
    <ul class="pl-members">
        <?php foreach ($members as $member): ?>
        <li>
            <span><?= $this->e($member['username']) ?></span>
            <form method="post" action="<?= $this->e("{$base}/members/remove") ?>">
                <?= $this->csrf() ?>
                <input type="hidden" name="member" value="<?= $this->e($member['user_id']) ?>">
                <button class="btn btn-sm btn-outline-secondary" type="submit">Remove<span class="visually-hidden"> <?= $this->e($member['username']) ?></span></button>
            </form>
        </li>
        <?php endforeach ?>
    </ul>
    <?php endif ?>
</section>
<?php endif ?>
