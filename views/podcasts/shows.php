<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array<string, mixed>> $shows each with hash, title, publisher and art */ ?>
<?php /** @var bool $row one row that scrolls sideways, as on home, rather than a grid */ ?>
<?php $row ??= false ?>
<ul class="<?= $row ? 'lib-row' : 'lib-grid' ?>">
    <?php foreach ($shows as $show): ?>
    <li>
        <a class="lib-card" href="/podcasts/<?= $this->e($show['hash']) ?>">
            <?= $this->partial('partials/library/cover', ['src' => $show['art'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-mic']) ?>
            <span class="lib-card-title"><?= $this->e($show['title']) ?><?php if ($show['liked'] ?? false): ?> <i class="bi bi-heart-fill" aria-hidden="true"></i><span class="visually-hidden">(liked)</span><?php endif ?></span>
            <span class="lib-card-meta"><?= $this->e($show['publisher']) ?></span>
        </a>
    </li>
    <?php endforeach ?>
</ul>
