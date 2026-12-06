<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\Entities\Playlist|null $playlist null: the link is not (or no longer) live */ ?>
<?php /** @var string $owner */ ?>
<?php /** @var int $tracks */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Invitation · Soprano<?php $this->stop() ?>

<?php if ($playlist === null): ?>
<h1 class="lib-title">This invitation has ended</h1>
<p class="lib-empty">The link was turned off or replaced with a new one. Ask whoever sent it for the current link.</p>
<?php else: ?>
<p class="lib-kind">Invitation</p>
<h1 class="lib-title"><?= $this->e($playlist->name) ?></h1>
<p class="lib-meta"><?= $this->e($owner) ?> asks you to join this playlist: <?= $tracks ?> <?= $tracks === 1 ? 'track' : 'tracks' ?> so far. You can add tracks to it and take them out, and leave whenever you like.</p>
<form class="lib-actions" method="post" action="/invite/<?= $this->e((string) $playlist->inviteToken) ?>">
    <?= $this->csrf() ?>
    <button class="btn btn-primary" type="submit">Join</button>
    <a class="btn btn-outline-secondary" href="/playlists">Not now</a>
</form>
<?php endif ?>
