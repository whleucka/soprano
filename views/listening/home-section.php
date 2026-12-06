<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $slug one of HomeController::SECTIONS */ ?>
<?php /** @var array<string, mixed> $section its rows, as HomeController::section() gives them */ ?>
<?php /* One of home's rows. Two of them keep themselves current while home is
   open (P6e): the player announces a like and a new play on the page, and the
   section asks for itself again (GET /home/{slug}/row) and takes its own
   place. Those two are drawn even when empty, hidden, so the first like or
   play has somewhere to land. */ ?>
<?php $live = \App\Controllers\HomeController::LIVE[$slug] ?? null ?>
<?php $empty = ($section['albums'] ?? $section['tracks'] ?? []) === [] ?>
<?php $icons = ['recently-added' => 'bi-plus-circle', 'recently-played' => 'bi-clock-history', 'top-played-month' => 'bi-calendar3', 'recently-liked' => 'bi-heart-fill', 'top-played' => 'bi-trophy', 'rediscover' => 'bi-arrow-repeat'] ?>
<section class="lib-section" id="home-<?= $this->e($slug) ?>" aria-labelledby="<?= $this->e($slug) ?>"<?= $empty ? ' hidden' : '' ?><?php if ($live !== null): ?> hx-get="/home/<?= $this->e($slug) ?>/row" hx-trigger="<?= $this->e($live) ?> from:body" hx-swap="outerHTML" hx-nonce="<?= $this->e($this->cspNonce()) ?>"<?php endif ?>>
    <?= $this->partial('partials/library/row-head', ['id' => $slug, 'title' => \App\Controllers\HomeController::SECTIONS[$slug], 'icon' => $icons[$slug] ?? 'bi-music-note', 'more' => "/home/{$slug}"]) ?>
    <?php if (!$empty): ?>
    <?= $this->partial('listening/section-body', ['section' => $section, 'back' => '/home', 'row' => true]) ?>
    <?php endif ?>
</section>
