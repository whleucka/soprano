<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php /** @var string|null $key the cover or picture's key on the public disk */ ?>
<?php /** @var string $alt '' when the words beside it already say what it is: then it is hidden from a screen reader */ ?>
<?php /** @var string $size 'lg' a page's header (125px), 'md' the queue panel (96px), 'sm' a card (its width), 'xs' a search result (2.5rem), 'thumb' a track row (44px) */ ?>
<?php /** @var string|null $src a ready address instead of a key: a podcast's art (Podcasts\Artwork), a station's logo */ ?>
<?php /** @var string|null $icon what stands in for a missing cover, a Bootstrap icon */ ?>
<?php /* Every cover in the app comes through here (P6e review), so a missing
   one looks the same everywhere: a drawn square, keeping a grid's shape. */ ?>
<?php $url = isset($src) ? $src : $media->url($key ?? null) ?>
<?php $alt ??= '' ?>
<?php if ($url !== null): ?>
<img class="lib-cover lib-cover-<?= $this->e($size) ?>" src="<?= $this->e($url) ?>" alt="<?= $this->e($alt) ?>" loading="lazy">
<?php elseif ($alt === ''): ?>
<span class="lib-cover lib-cover-<?= $this->e($size) ?> lib-cover-none" aria-hidden="true"><i class="bi <?= $this->e($icon ?? 'bi-vinyl') ?>"></i></span>
<?php else: ?>
<span class="lib-cover lib-cover-<?= $this->e($size) ?> lib-cover-none" role="img" aria-label="<?= $this->e($alt) ?>"><i class="bi <?= $this->e($icon ?? 'bi-vinyl') ?>" aria-hidden="true"></i></span>
<?php endif ?>
