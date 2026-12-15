<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\Entities\User $user */ ?>
<?php /** @var string|null $avatar their picture's address */ ?>
<?php /** @var bool $me the profile is the one looking's own */ ?>
<?php /** @var bool $shares they show their listening to others */ ?>
<?php /** @var bool $following the one looking follows them */ ?>
<?php /** @var array{followers: int, following: int} $counts */ ?>
<?php /** @var string $since the month their account was made, "December 2026" */ ?>
<?php /** @var list<array{hash: string, name: string, tracks: int, cover: ?string}> $playlists the ones they show */ ?>
<?php /** @var array{recent: list<array<string, mixed>>, totals: array<string, mixed>, artists: list<array{hash: string, name: string, image: ?string, plays: int}>, albums: list<array{hash: string, title: string, artist: string, cover: ?string, plays: int}>}|null $listening null when they keep it to themselves */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($user->username) ?> · Soprano<?php $this->stop() ?>
<?php $base = "/user/{$user->username}" ?>
<?php $n = static fn (int $v): string => number_format($v) ?>
<?php $plural = static fn (int $v, string $one, string $many): string => number_format($v) . ' ' . ($v === 1 ? $one : $many) ?>

<header class="lib-head ppl-head">
    <span class="ppl-avatar"><?= $this->partial('partials/library/cover', ['src' => $avatar, 'key' => null, 'alt' => "Picture of {$user->username}", 'size' => 'lg', 'icon' => 'bi-person']) ?></span>
    <div class="lib-head-text">
        <p class="lib-kind">Listener</p>
        <h1 class="lib-title"><?= $this->e($user->username) ?></h1>
        <p class="lib-meta">
            <a href="<?= $this->e("{$base}/followers") ?>"><?= $this->e($plural($counts['followers'], 'follower', 'followers')) ?></a>
            · <a href="<?= $this->e("{$base}/following") ?>"><?= $this->e($n($counts['following'])) ?> following</a>
            · Here since <?= $this->e($since) ?>
        </p>
        <div class="lib-actions">
            <?php if ($me): ?>
            <?php /* Wrapped is the owner's alone: no link to it from anyone else's profile. */ ?>
            <a class="btn btn-sm btn-outline-secondary" href="/wrapped"><i class="bi bi-stars" aria-hidden="true"></i> <span class="lib-label">Your year in review</span></a>
            <a class="btn btn-sm btn-outline-secondary" href="/admin/settings/player" hx-boost="false" hx-nonce="<?= $this->e($this->cspNonce()) ?>"><i class="bi bi-gear" aria-hidden="true"></i> <span class="lib-label">What others see</span></a>
            <?php else: ?>
            <?= $this->partial('people/follow', ['username' => $user->username, 'followed' => $following, 'back' => $base]) ?>
            <?php endif ?>
        </div>
    </div>
</header>

<?php if ($me && !$shares): ?>
<p class="lib-section ppl-note"><i class="bi bi-eye-slash" aria-hidden="true"></i> Your listening is hidden: others see your name, who you follow, and the playlists you show. Only you see the rest of this page.</p>
<?php endif ?>

<?php if ($listening !== null): ?>
<?php $t = $listening['totals'] ?>
<?php if ($t['plays'] > 0): ?>
<section class="lib-section" aria-labelledby="totals">
    <h2 class="visually-hidden" id="totals">All time</h2>
    <dl class="wr-stats">
        <div><dt>plays</dt><dd><?= $n($t['plays']) ?></dd></div>
        <div><dt>hours listened</dt><dd><?= $n($t['hours']) ?></dd></div>
        <div><dt>artists</dt><dd><?= $n($t['artists']) ?></dd></div>
        <div><dt>liked tracks</dt><dd><?= $n($t['likes']) ?></dd></div>
    </dl>
</section>
<?php endif ?>

<?php if ($listening['recent'] !== []): ?>
<section class="lib-section" aria-labelledby="recent">
    <?= $this->partial('partials/library/row-head', ['id' => 'recent', 'title' => 'Recently played', 'icon' => 'bi-clock-history']) ?>
    <?= $this->partial('partials/library/tracks', ['tracks' => $listening['recent'], 'back' => $base, 'showAlbum' => true, 'source' => 'profile']) ?>
</section>
<?php endif ?>

<?php if ($listening['artists'] !== []): ?>
<section class="lib-section" aria-labelledby="top-artists">
    <?= $this->partial('partials/library/row-head', ['id' => 'top-artists', 'title' => 'Top artists', 'icon' => 'bi-person']) ?>
    <ul class="lib-row">
        <?php foreach ($listening['artists'] as $artist): ?>
        <li>
            <a class="lib-card" href="/artist/<?= $this->e($artist['hash']) ?>">
                <?= $this->partial('partials/library/cover', ['key' => $artist['image'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-person']) ?>
                <span class="lib-card-title"><?= $this->e($artist['name']) ?></span>
                <span class="lib-card-meta"><?= $this->e($plural($artist['plays'], 'play', 'plays')) ?></span>
            </a>
        </li>
        <?php endforeach ?>
    </ul>
</section>
<?php endif ?>

<?php if ($listening['albums'] !== []): ?>
<section class="lib-section" aria-labelledby="top-albums">
    <?= $this->partial('partials/library/row-head', ['id' => 'top-albums', 'title' => 'Top albums', 'icon' => 'bi-disc']) ?>
    <?= $this->partial('partials/library/albums', ['albums' => $listening['albums'], 'row' => true]) ?>
</section>
<?php endif ?>

<?php if ($t['plays'] === 0 && $listening['recent'] === []): ?>
<p class="lib-empty lib-section"><?= $me ? 'Nothing played yet. What you play shows here.' : $this->e($user->username) . ' has not played anything yet.' ?></p>
<?php endif ?>
<?php endif ?>

<?php if ($playlists !== []): ?>
<section class="lib-section" aria-labelledby="playlists">
    <?= $this->partial('partials/library/row-head', ['id' => 'playlists', 'title' => 'Playlists', 'icon' => 'bi-music-note-list']) ?>
    <ul class="lib-row">
        <?php foreach ($playlists as $playlist): ?>
        <li>
            <a class="lib-card" href="/playlists/<?= $this->e($playlist['hash']) ?>">
                <?= $this->partial('partials/library/cover', ['key' => $playlist['cover'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-music-note-list']) ?>
                <span class="lib-card-title"><?= $this->e($playlist['name']) ?></span>
                <span class="lib-card-meta"><?= $this->e($plural($playlist['tracks'], 'track', 'tracks')) ?></span>
            </a>
        </li>
        <?php endforeach ?>
    </ul>
</section>
<?php elseif ($me): ?>
<p class="lib-empty lib-section">No playlists on your profile. A playlist's <strong>Show on my profile</strong>, under Sharing on its page, puts it here.</p>
<?php endif ?>
