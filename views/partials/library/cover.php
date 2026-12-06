<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php /** @var string|null $key the cover or picture's key on the public disk */ ?>
<?php /** @var string $alt */ ?>
<?php /** @var string $size 'lg' on a page's header, 'sm' in a grid */ ?>
<?php /** @var string|null $src a ready address instead of a key: a podcast's art (Podcasts\Artwork) */ ?>
<?php $url = isset($src) ? $src : $media->url($key ?? null) ?>
<?php if ($url !== null): ?>
<img class="lib-cover lib-cover-<?= $this->e($size) ?>" src="<?= $this->e($url) ?>" alt="<?= $this->e($alt) ?>" loading="lazy">
<?php else: ?>
<?php /* No cover: a drawn square, so a grid keeps its shape. The alt text
   is still said, since the square stands where the picture would. */ ?>
<div class="lib-cover lib-cover-<?= $this->e($size) ?> lib-cover-none" role="img" aria-label="<?= $this->e($alt) ?>">
    <i class="bi <?= $this->e($icon ?? 'bi-vinyl') ?>" aria-hidden="true"></i>
</div>
<?php endif ?>
