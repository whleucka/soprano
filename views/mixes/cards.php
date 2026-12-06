<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array{href: string, title: string, meta: string, cover?: ?string, icon: string, badge?: ?string, play?: array{url: string, track: string, label: string}}> $cards */ ?>
<?php /* A grid of cards that each lead to a mix: a station, a made-for-you
   mix, an artist's radio, a radio station. An icon stands in for a missing
   cover. */ ?>
<?php /** @var bool $row one row that scrolls sideways, as on home, rather than a grid */ ?>
<?php $row ??= false ?>
<?php /** @var bool $round round covers, for people (an artist's radio) */ ?>
<?php $round ??= false ?>
<ul class="<?= $row ? 'lib-row' : 'lib-grid' ?><?= $round ? ' lib-round' : '' ?>">
    <?php foreach ($cards as $card): ?>
    <li<?= isset($card['play']) ? ' class="lib-playable"' : '' ?>>
        <a class="lib-card" href="<?= $this->e($card['href']) ?>">
            <?= $this->partial('partials/library/cover', ['key' => $card['cover'] ?? null, 'alt' => '', 'size' => 'sm', 'icon' => $card['icon']]) ?>
            <span class="lib-card-title"><?= $this->e($card['title']) ?><?php if (($card['badge'] ?? null) !== null): ?> <span class="badge text-bg-primary"><?= $this->e($card['badge']) ?></span><?php endif ?></span>
            <span class="lib-card-meta"><?= $this->e($card['meta']) ?></span>
        </a>
        <?php if (isset($card['play'])): ?>
        <?php /* Beside the link, not in it: a button inside a link is not allowed. */ ?>
        <button class="lib-play-mark is-top" type="button" data-play="<?= $this->e($card['play']['url']) ?>" data-track="<?= $this->e($card['play']['track']) ?>" title="<?= $this->e($card['play']['label']) ?>"><i class="bi bi-play-circle-fill" aria-hidden="true"></i><span class="visually-hidden"><?= $this->e($card['play']['label']) ?></span></button>
        <?php endif ?>
    </li>
    <?php endforeach ?>
</ul>
