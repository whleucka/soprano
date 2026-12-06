<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array{hash: string, title: string, year: ?int, cover: ?string, artist: string}> $albums */ ?>
<?php /** @var bool $byArtist the line under each title names the artist, not the year */ ?>
<?php $byArtist ??= true ?>
<ul class="lib-grid">
    <?php foreach ($albums as $album): ?>
    <li>
        <a class="lib-card" href="/album/<?= $this->e($album['hash']) ?>">
            <?= $this->partial('partials/library/cover', ['key' => $album['cover'], 'alt' => '', 'size' => 'sm']) ?>
            <span class="lib-card-title"><?= $this->e($album['title']) ?></span>
            <span class="lib-card-meta"><?= $this->e($byArtist ? $album['artist'] : ($album['year'] ?? '')) ?></span>
        </a>
    </li>
    <?php endforeach ?>
</ul>
