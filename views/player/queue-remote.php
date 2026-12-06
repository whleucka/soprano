<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, mixed> $remote what plays in place of a queue: a station or an episode, as the player shows it */ ?>
<?php /* A station or an episode plays on its own, with no queue around it
   (Player::playRemote): this shows it, Echo's way, in the queue panel, the
   phone's open view and the queue page. */ ?>
<?php
$isRadio = ($remote['type'] ?? '') === 'radio';
$item = (array) ($isRadio ? ($remote['station'] ?? []) : ($remote['episode'] ?? []));
$name = (string) ($isRadio ? ($item['name'] ?? '') : ($item['title'] ?? ''));
$by = (string) ($isRadio ? ($item['location'] ?? '') : ($item['show'] ?? ''));
$home = $isRadio ? '/radio' : '/podcasts/' . (string) ($item['show_hash'] ?? '');
$cover = is_string($item['cover'] ?? null) && $item['cover'] !== '' ? $item['cover'] : null;
?>
<div class="qp-now qp-remote">
    <a class="qp-now-art<?= $isRadio ? ' qp-now-logo' : '' ?>" href="<?= $this->e($home) ?>" tabindex="-1" aria-hidden="true">
        <?php if ($cover !== null): ?>
        <img src="<?= $this->e($cover) ?>" alt="" width="96" height="96">
        <?php else: ?>
        <span class="lib-track-cover-none"><i class="bi <?= $isRadio ? 'bi-broadcast' : 'bi-mic' ?>"></i></span>
        <?php endif ?>
    </a>
    <div class="qp-now-text">
        <span class="qp-remote-kind"><?php if ($isRadio): ?><i class="bi bi-broadcast" aria-hidden="true"></i> Live radio<?php else: ?><i class="bi bi-mic" aria-hidden="true"></i> Podcast<?php endif ?></span>
        <a class="qp-now-title" href="<?= $this->e($home) ?>"><?= $this->e($name) ?></a>
        <?php if ($by !== ''): ?>
        <?php if ($isRadio): ?>
        <span class="qp-now-album"><i class="bi bi-geo-alt" aria-hidden="true"></i> <?= $this->e($by) ?></span>
        <?php else: ?>
        <a class="qp-now-by" href="<?= $this->e($home) ?>"><?= $this->e($by) ?></a>
        <?php endif ?>
        <?php endif ?>
    </div>
</div>
<p class="qp-empty qp-remote-note"><?= $isRadio ? 'A station plays on until you stop it.' : 'An episode plays on its own.' ?> Play a track, an album or a mix to start a queue again.</p>
