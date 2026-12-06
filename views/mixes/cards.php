<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array{href: string, title: string, meta: string, cover?: ?string, icon: string, badge?: ?string}> $cards */ ?>
<?php /* A grid of cards that each lead to a mix: a station, a made-for-you
   mix, an artist's radio, a radio station. An icon stands in for a missing
   cover. */ ?>
<ul class="lib-grid">
    <?php foreach ($cards as $card): ?>
    <li>
        <a class="lib-card" href="<?= $this->e($card['href']) ?>">
            <?= $this->partial('partials/library/cover', ['key' => $card['cover'] ?? null, 'alt' => '', 'size' => 'sm', 'icon' => $card['icon']]) ?>
            <span class="lib-card-title"><?= $this->e($card['title']) ?><?php if (($card['badge'] ?? null) !== null): ?> <span class="badge text-bg-primary"><?= $this->e($card['badge']) ?></span><?php endif ?></span>
            <span class="lib-card-meta"><?= $this->e($card['meta']) ?></span>
        </a>
    </li>
    <?php endforeach ?>
</ul>
